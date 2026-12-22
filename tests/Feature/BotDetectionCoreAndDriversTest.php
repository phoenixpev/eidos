<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\BotDetection\BotDecision;
use Eidos\Forms\BotDetection\BotDetectionContext;
use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\BotDetection\BotErrorKind;
use Eidos\Forms\BotDetection\BotFailMode;
use Eidos\Forms\BotDetection\BotLowScorePolicy;
use Eidos\Forms\BotDetection\BotOutcome;
use Eidos\Forms\BotDetection\BotStrategy;
use Eidos\Forms\BotDetection\BotVerificationRequest;
use Eidos\Forms\Contracts\GoogleAccessTokenResolverContract;
use Eidos\Forms\Drivers\BotDetection\BotDetectionManager;
use Eidos\Forms\Drivers\BotDetection\HcaptchaDetector;
use Eidos\Forms\Drivers\BotDetection\HoneypotDetector;
use Eidos\Forms\Drivers\BotDetection\RecaptchaDetector;
use Eidos\Forms\Drivers\BotDetection\TurnstileDetector;
use Eidos\Forms\Exceptions\BotDetectionMisconfiguredException;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Middleware\VerifyBotDetection;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    Cache::store('array')->flush();
});

final class BotCoreGoogleTokenResolver implements GoogleAccessTokenResolverContract
{
    public function token(): string
    {
        return 'oauth_bearer_enterprise_token';
    }
}

final class BotCoreProtectedForm extends AbstractForm
{
    public static int $handleCalls = 0;

    public function id(): string
    {
        return 'bot-core-protected';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/bot-core-protected', 'POST')
            ->botDetection(static function (BotDetectionStack $stack): void {
                $stack->use('fake_primary');
            });
    }

    public function schema(): array
    {
        return [
            TextInput::make('name')->label('Name')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        self::$handleCalls++;

        return $data;
    }
}

final class BotCoreSecretCheckForm extends AbstractForm
{
    public function id(): string
    {
        return 'bot-core-secret-check';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/bot-core-secret-check', 'POST')
            ->botDetection(static function (BotDetectionStack $stack): void {
                $stack
                    ->use('honeypot')
                    ->use('recaptcha', action: 'contact_submit')
                    ->use('recaptcha_ent', action: 'contact_submit')
                    ->use('turnstile', action: 'contact_submit')
                    ->use('hcaptcha')
                    ->stepUp('turnstile');
            });
    }

    public function schema(): array
    {
        return [
            TextInput::make('name')->label('Name')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class BotCoreDisabledForm extends AbstractForm
{
    public function id(): string
    {
        return 'bot-core-disabled';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/bot-core-disabled', 'POST')
            ->withoutBotDetection();
    }

    public function schema(): array
    {
        return [
            TextInput::make('name')->label('Name')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

/**
 * @param  array<string, mixed>  $detectorConfig
 */
function botCoreContext(
    string $formKey = 'bot-core-form',
    ?string $expectedAction = 'submit',
    ?string $contextFingerprint = 'fp_core_default',
    array $detectorConfig = [],
    bool $offlineReplay = false,
    string $endpoint = 'submit',
): BotDetectionContext {
    $request = Request::create('/'.$formKey, 'POST', [], [], [], ['REMOTE_ADDR' => '198.51.100.10']);

    return new BotDetectionContext(
        formKey: $formKey,
        formClass: BotCoreProtectedForm::class,
        endpoint: $endpoint,
        expectedAction: $expectedAction,
        tenantId: null,
        user: null,
        request: $request,
        contextFingerprint: $contextFingerprint,
        detectorConfig: $detectorConfig,
        offlineReplay: $offlineReplay,
    );
}

function botCoreUserRequest(TestUser $user, string $sessionId = 'sess_bot_core'): Request
{
    $request = Request::create('/bot-core-protected', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), $sessionId);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

function botCoreSolvePow(string $nonce, int $difficulty): string
{
    $fullBytes = intdiv($difficulty, 8);
    $remainder = $difficulty % 8;
    $mask = $remainder > 0 ? (0xFF << (8 - $remainder)) & 0xFF : 0;

    for ($candidate = 0; $candidate < 100_000; $candidate++) {
        $proof = (string) $candidate;
        $digest = hash('sha256', $nonce.':'.$proof, true);
        $valid = true;

        for ($i = 0; $i < $fullBytes; $i++) {
            if (ord($digest[$i]) !== 0) {
                $valid = false;
                break;
            }
        }

        if ($valid && $remainder > 0 && (ord($digest[$fullBytes]) & $mask) !== 0) {
            $valid = false;
        }

        if ($valid) {
            return $proof;
        }
    }

    throw new RuntimeException("Unable to solve SHA-256 PoW proof for difficulty {$difficulty}.");
}

it('validates honeypot clean pass, filled trap, timing bounds, PoW proof, and nonce replay/reuse', function (): void {
    $start = CarbonImmutable::parse('2026-12-22 10:00:00 UTC');
    Carbon::setTestNow($start);
    CarbonImmutable::setTestNow($start);

    $cache = Cache::store('array');
    $detector = new HoneypotDetector('honeypot', [
        'min_seconds' => 3,
        'max_seconds' => 120,
        'max_nonce_uses' => 2,
        'js_proof' => [
            'enabled' => true,
            'difficulty' => 4,
        ],
    ], $cache);

    $context = botCoreContext('hp-form', expectedAction: null, contextFingerprint: 'fp_hp_1');
    $descriptor = $detector->clientDescriptor($context);
    $nonce = (string) $descriptor->props['nonce'];
    $validProof = botCoreSolvePow($nonce, 4);

    // Too fast (0s and min - 1s) returns soft failure.
    $tooFastZero = $detector->verify(new BotVerificationRequest([
        'nonce' => $nonce,
        'value' => '',
        'proof' => $validProof,
    ], '198.51.100.10', 'Pest'), $context);
    expect($tooFastZero->outcome)->toBe(BotOutcome::Fail);
    expect($tooFastZero->hard)->toBeFalse();
    expect($tooFastZero->primaryReason())->toBe('honeypot.too_fast');
    expect($tooFastZero->score)->toBe(0.0);

    Carbon::setTestNow($start->addSeconds(2));
    CarbonImmutable::setTestNow($start->addSeconds(2));
    $tooFastBeforeMin = $detector->verify(new BotVerificationRequest([
        'nonce' => $nonce,
        'value' => '',
        'proof' => $validProof,
    ], '198.51.100.10', 'Pest'), $context);
    expect($tooFastBeforeMin->primaryReason())->toBe('honeypot.too_fast');

    // Reusing the same nonce past max_nonce_uses (2) is hard-rejected.
    $reused = $detector->verify(new BotVerificationRequest([
        'nonce' => $nonce,
        'value' => '',
        'proof' => $validProof,
    ], '198.51.100.10', 'Pest'), $context);
    expect($reused->outcome)->toBe(BotOutcome::Fail);
    expect($reused->hard)->toBeTrue();
    expect($reused->primaryReason())->toBe('honeypot.nonce_reused');

    // Fresh nonce: clean submission at exact lower boundary with whitespace decoy and valid SHA-256 PoW passes.
    $singleUseDetector = new HoneypotDetector('honeypot', [
        'min_seconds' => 3,
        'max_seconds' => 120,
        'max_nonce_uses' => 1,
        'js_proof' => ['enabled' => true, 'difficulty' => 4],
    ], $cache);
    $freshNonce = (string) $singleUseDetector->clientDescriptor($context)->props['nonce'];
    $freshProof = botCoreSolvePow($freshNonce, 4);

    Carbon::setTestNow($start->addSeconds(5));
    CarbonImmutable::setTestNow($start->addSeconds(5));
    $pass = $singleUseDetector->verify(new BotVerificationRequest([
        'nonce' => $freshNonce,
        'value' => '   ',
        'proof' => $freshProof,
    ], '198.51.100.10', 'Pest'), $context);
    expect($pass->outcome)->toBe(BotOutcome::Pass);
    expect($pass->score)->toBe(1.0);

    // Single-use replay immediately rejected.
    $replay = $singleUseDetector->verify(new BotVerificationRequest([
        'nonce' => $freshNonce,
        'value' => '',
        'proof' => $freshProof,
    ], '198.51.100.10', 'Pest'), $context);
    expect($replay->outcome)->toBe(BotOutcome::Fail);
    expect($replay->hard)->toBeTrue();
    expect($replay->primaryReason())->toBe('honeypot.nonce_reused');

    // Filled decoy (string and array) hard-fails.
    $filledStrNonce = (string) $singleUseDetector->clientDescriptor($context)->props['nonce'];
    Carbon::setTestNow($start->addSeconds(10));
    CarbonImmutable::setTestNow($start->addSeconds(10));
    $filledStr = $singleUseDetector->verify(new BotVerificationRequest([
        'nonce' => $filledStrNonce,
        'value' => 'https://spam.example',
        'proof' => botCoreSolvePow($filledStrNonce, 4),
    ], '198.51.100.10', 'Pest'), $context);
    expect($filledStr->outcome)->toBe(BotOutcome::Fail);
    expect($filledStr->hard)->toBeTrue();
    expect($filledStr->primaryReason())->toBe('honeypot.filled');

    $filledArrNonce = (string) $singleUseDetector->clientDescriptor($context)->props['nonce'];
    Carbon::setTestNow($start->addSeconds(15));
    CarbonImmutable::setTestNow($start->addSeconds(15));
    $filledArr = $singleUseDetector->verify(new BotVerificationRequest([
        'nonce' => $filledArrNonce,
        'value' => ['bot'],
        'proof' => botCoreSolvePow($filledArrNonce, 4),
    ], '198.51.100.10', 'Pest'), $context);
    expect($filledArr->primaryReason())->toBe('honeypot.filled');

    // Invalid PoW proofs (non-digit, empty, oversized, wrong digest) hard-fail.
    $elapsedOffset = 20;
    $sampleNonce = (string) $singleUseDetector->clientDescriptor($context)->props['nonce'];
    $wrongNumericProof = '0';
    for ($candidate = 0; $candidate < 1000; $candidate++) {
        $probe = (string) $candidate;
        if ((ord(hash('sha256', $sampleNonce.':'.$probe, true)[0]) & 0xF0) !== 0) {
            $wrongNumericProof = $probe;
            break;
        }
    }

    foreach (['', 'abc', str_repeat('1', 17), 'sample'] as $badProof) {
        $nonceToUse = $badProof === 'sample'
            ? $sampleNonce
            : (string) $singleUseDetector->clientDescriptor($context)->props['nonce'];
        $proofToUse = $badProof === 'sample' ? $wrongNumericProof : $badProof;

        Carbon::setTestNow($start->addSeconds($elapsedOffset));
        CarbonImmutable::setTestNow($start->addSeconds($elapsedOffset));
        $elapsedOffset += 5;

        $badVerdict = $singleUseDetector->verify(new BotVerificationRequest([
            'nonce' => $nonceToUse,
            'value' => '',
            'proof' => $proofToUse,
        ], '198.51.100.10', 'Pest'), $context);
        expect($badVerdict->outcome)->toBe(BotOutcome::Fail);
        expect($badVerdict->hard)->toBeTrue();
        expect($badVerdict->primaryReason())->toBe('honeypot.js_proof_invalid');
    }

    // Difficulty 0 requires proof === nonce.
    $diffZero = new HoneypotDetector('honeypot', [
        'min_seconds' => 0,
        'js_proof' => ['enabled' => true, 'difficulty' => 0],
    ], $cache);
    $zNonce = (string) $diffZero->clientDescriptor($context)->props['nonce'];
    expect($diffZero->verify(new BotVerificationRequest(['nonce' => $zNonce, 'value' => '', 'proof' => 'wrong'], null, null), $context)->primaryReason())
        ->toBe('honeypot.js_proof_invalid');
    expect($diffZero->verify(new BotVerificationRequest(['nonce' => $zNonce, 'value' => '', 'proof' => $zNonce], null, null), $context)->outcome)
        ->toBe(BotOutcome::Pass);

    // too_fast => 'challenge' returns Challenge verdict; too_slow returns soft fail; cross-form / cross-fingerprint / invalid nonce hard-fail.
    $challengeDetector = new HoneypotDetector('honeypot', [
        'min_seconds' => 5,
        'max_seconds' => 10,
        'too_fast' => 'challenge',
        'js_proof' => ['enabled' => false],
    ], $cache);
    $cNonce = (string) $challengeDetector->clientDescriptor($context)->props['nonce'];
    $challenged = $challengeDetector->verify(new BotVerificationRequest(['nonce' => $cNonce, 'value' => ''], null, null), $context);
    expect($challenged->outcome)->toBe(BotOutcome::Challenge);
    expect($challenged->primaryReason())->toBe('honeypot.too_fast');
    expect($challenged->score)->toBe(0.2);

    $otherFormCtx = botCoreContext('other-form', expectedAction: null, contextFingerprint: 'fp_hp_1');
    expect($challengeDetector->verify(new BotVerificationRequest(['nonce' => $cNonce, 'value' => ''], null, null), $otherFormCtx)->primaryReason())
        ->toBe('honeypot.nonce_invalid');

    $otherFpCtx = botCoreContext('hp-form', expectedAction: null, contextFingerprint: 'fp_other');
    expect($challengeDetector->verify(new BotVerificationRequest(['nonce' => $cNonce, 'value' => ''], null, null), $otherFpCtx)->primaryReason())
        ->toBe('honeypot.nonce_invalid');

    expect($challengeDetector->verify(new BotVerificationRequest(['nonce' => 'not-encrypted', 'value' => ''], null, null), $context)->primaryReason())
        ->toBe('honeypot.nonce_invalid');

    Carbon::setTestNow($start->addSeconds($elapsedOffset + 15));
    CarbonImmutable::setTestNow($start->addSeconds($elapsedOffset + 15));
    $slowVerdict = $challengeDetector->verify(new BotVerificationRequest(['nonce' => $cNonce, 'value' => ''], null, null), $context);
    expect($slowVerdict->outcome)->toBe(BotOutcome::Fail);
    expect($slowVerdict->hard)->toBeFalse();
    expect($slowVerdict->primaryReason())->toBe('honeypot.too_slow');
});

it('maps reCAPTCHA v3, v2_checkbox, v2_invisible outcomes and descriptors via Http::fake()', function (): void {
    $now = CarbonImmutable::parse('2026-12-22 10:00:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);
    config()->set('app.url', 'https://app.example.test');

    $freshTs = $now->toIso8601String();
    $staleTs = $now->subSeconds(151)->toIso8601String();

    Http::fake([
        'https://www.google.com/recaptcha/api/siteverify' => Http::sequence()
            ->push(['success' => true, 'score' => 0.7, 'action' => 'SUBMIT', 'hostname' => 'app.example.test', 'challenge_ts' => $freshTs, 'extra_future_field' => 'ignored'], 200)
            ->push(['success' => true, 'score' => 0.55, 'action' => 'submit', 'hostname' => 'app.example.test', 'challenge_ts' => $freshTs], 200)
            ->push(['success' => true, 'score' => 0.49, 'action' => 'submit', 'hostname' => 'app.example.test', 'challenge_ts' => $freshTs], 200)
            ->push(['success' => true, 'score' => 0.9, 'action' => 'wrong_action', 'hostname' => 'app.example.test', 'challenge_ts' => $freshTs], 200)
            ->push(['success' => true, 'score' => 0.9, 'action' => 'submit', 'hostname' => 'evil.example', 'challenge_ts' => $freshTs], 200)
            ->push(['success' => true, 'score' => 0.9, 'action' => 'submit', 'hostname' => 'app.example.test', 'challenge_ts' => $staleTs], 200)
            ->push(['success' => true, 'score' => 1.5, 'action' => 'submit', 'hostname' => 'app.example.test', 'challenge_ts' => $freshTs], 200)
            ->push(['success' => false, 'error-codes' => ['timeout-or-duplicate']], 200)
            ->push(['success' => false, 'error-codes' => ['invalid-input-secret']], 200)
            ->push(['success' => false, 'error-codes' => ['quota-exceeded']], 200)
            ->push(['success' => true, 'hostname' => 'app.example.test', 'challenge_ts' => $freshTs], 200)
            ->push(['success' => true, 'score' => 0.1, 'hostname' => 'app.example.test', 'challenge_ts' => $freshTs], 200)
            ->push(['success' => false, 'error-codes' => ['invalid-input-response']], 200),
    ]);

    $ctx = botCoreContext('rc-form', expectedAction: 'submit');
    $req = new BotVerificationRequest(['token' => 'rc_tok'], '198.51.100.10', 'Pest');

    $v3 = new RecaptchaDetector('recaptcha_v3', [
        'version' => 'v3',
        'site_key' => 'rc_site',
        'secret_key' => 'rc_secret',
        'threshold' => 0.5,
        'challenge_threshold' => 0.6,
    ]);

    // Case-insensitive action match + extra unknown JSON field tolerated.
    $pass = $v3->verify($req, $ctx);
    expect($pass->outcome)->toBe(BotOutcome::Pass);
    expect($pass->score)->toBe(0.7);

    $challenge = $v3->verify($req, $ctx);
    expect($challenge->outcome)->toBe(BotOutcome::Challenge);
    expect($challenge->primaryReason())->toBe('recaptcha.low_score');

    $low = $v3->verify($req, $ctx);
    expect($low->outcome)->toBe(BotOutcome::Fail);
    expect($low->hard)->toBeFalse();
    expect($low->primaryReason())->toBe('recaptcha.low_score');

    $actionMismatch = $v3->verify($req, $ctx);
    expect($actionMismatch->outcome)->toBe(BotOutcome::Fail);
    expect($actionMismatch->hard)->toBeTrue();
    expect($actionMismatch->primaryReason())->toBe('recaptcha.action_mismatch');

    $hostMismatch = $v3->verify($req, $ctx);
    expect($hostMismatch->primaryReason())->toBe('recaptcha.hostname_mismatch');
    expect($hostMismatch->hard)->toBeTrue();

    $stale = $v3->verify($req, $ctx);
    expect($stale->primaryReason())->toBe('recaptcha.token_stale');
    expect($stale->hard)->toBeFalse();

    $clamped = $v3->verify($req, $ctx);
    expect($clamped->outcome)->toBe(BotOutcome::Pass);
    expect($clamped->score)->toBe(1.0);

    $expired = $v3->verify($req, $ctx);
    expect($expired->outcome)->toBe(BotOutcome::Fail);
    expect($expired->hard)->toBeTrue();
    expect($expired->primaryReason())->toBe('recaptcha.token_expired');

    $misconfigured = $v3->verify($req, $ctx);
    expect($misconfigured->outcome)->toBe(BotOutcome::Error);
    expect($misconfigured->error)->toBe(BotErrorKind::Misconfigured);

    $overQuota = $v3->verify($req, $ctx);
    expect($overQuota->outcome)->toBe(BotOutcome::Error);
    expect($overQuota->error)->toBe(BotErrorKind::OverQuota);

    // v2_checkbox and v2_invisible descriptors & outcomes.
    $v2Checkbox = new RecaptchaDetector('recaptcha_checkbox', [
        'version' => 'v2_checkbox',
        'site_key' => 'rc_cb_site',
        'secret_key' => 'rc_cb_secret',
    ]);
    $cbDesc = $v2Checkbox->clientDescriptor($ctx);
    expect($cbDesc->props['render']['badge'])->toBe('bottomright');
    expect($cbDesc->props['render']['size'])->toBe('normal');
    $cbPass = $v2Checkbox->verify($req, $ctx);
    expect($cbPass->outcome)->toBe(BotOutcome::Pass);
    expect($cbPass->score)->toBe(0.9);

    $v2Invisible = new RecaptchaDetector('recaptcha_invisible', [
        'version' => 'v2_invisible',
        'site_key' => 'rc_inv_site',
        'secret_key' => 'rc_inv_secret',
        'v2_pass_score' => 0.85,
    ]);
    $invDesc = $v2Invisible->clientDescriptor($ctx);
    expect($invDesc->props['render']['badge'])->toBe('hidden');
    expect($invDesc->props['render']['size'])->toBe('invisible');
    $invPass = $v2Invisible->verify($req, $ctx);
    expect($invPass->outcome)->toBe(BotOutcome::Pass);
    expect($invPass->score)->toBe(0.85);

    $invFail = $v2Invisible->verify($req, $ctx);
    expect($invFail->outcome)->toBe(BotOutcome::Fail);
    expect($invFail->hard)->toBeTrue();
    expect($invFail->primaryReason())->toBe('recaptcha.token_invalid');
});

it('maps reCAPTCHA Enterprise createAssessment outcomes, auth modes, strict JSON parsing, and 0-48h low-confidence grace bounds', function (): void {
    $start = CarbonImmutable::parse('2026-12-22 10:00:00 UTC');
    Carbon::setTestNow($start);
    CarbonImmutable::setTestNow($start);
    config()->set('app.url', 'https://app.example.test');

    $ts = $start->toIso8601String();
    $baseUrl = 'https://recaptchaenterprise.googleapis.com/v1/projects/my-proj/assessments';
    $graceBase = 'https://recaptchaenterprise.googleapis.com/v1/projects/grace-proj/assessments';

    // Invalid Enterprise config guards.
    expect(static fn () => new RecaptchaDetector('ent', [
        'version' => 'enterprise',
        'site_key' => 's',
        'project_id' => 'p',
        'api_key' => 'k',
        'access_token_resolver' => BotCoreGoogleTokenResolver::class,
    ]))->toThrow(BotDetectionMisconfiguredException::class);

    foreach ([-1, 49, 'abc'] as $invalidGrace) {
        expect(static fn () => new RecaptchaDetector('ent', [
            'version' => 'enterprise',
            'site_key' => 's',
            'project_id' => 'p',
            'api_key' => 'k',
            'allow_low_confidence_grace_hours' => $invalidGrace,
        ]))->toThrow(BotDetectionMisconfiguredException::class);
    }

    $lowConfPayload = static fn (CarbonImmutable $at): array => [
        'tokenProperties' => ['valid' => true, 'hostname' => 'app.example.test', 'action' => 'submit', 'createTime' => $at->toIso8601String()],
        'riskAnalysis' => ['score' => 0.1, 'reasons' => ['LOW_CONFIDENCE_SCORE']],
    ];

    Http::fake([
        $baseUrl.'*' => Http::sequence()
            ->push([
                'name' => 'projects/my-proj/assessments/abc123',
                'tokenProperties' => ['valid' => true, 'hostname' => 'app.example.test', 'action' => 'submit', 'createTime' => $ts],
                'riskAnalysis' => ['score' => 0.85, 'reasons' => []],
            ], 200)
            ->push([
                'tokenProperties' => ['valid' => false, 'invalidReason' => 'EXPIRED'],
            ], 200)
            ->push([
                'tokenProperties' => ['valid' => false, 'invalidReason' => 'DUPE'],
            ], 200)
            ->push([
                'tokenProperties' => ['valid' => false, 'invalidReason' => 'KEY_MISMATCH'],
            ], 200)
            ->push([
                'tokenProperties' => ['valid' => false, 'invalidReason' => 'DOMAIN_MISMATCH'],
            ], 200)
            ->push([
                'tokenProperties' => ['valid' => false, 'invalidReason' => 'UNEXPECTED_ACTION'],
            ], 200)
            ->push([
                'tokenProperties' => ['valid' => false, 'invalidReason' => 'MALFORMED'],
            ], 200)
            ->push([
                'tokenProperties' => ['valid' => true, 'hostname' => 'app.example.test', 'action' => 'submit', 'createTime' => $ts],
                'riskAnalysis' => ['challenge' => 'FAILED'],
            ], 200)
            ->push([
                'tokenProperties' => ['valid' => true, 'hostname' => 'app.example.test', 'action' => 'submit', 'createTime' => $ts],
                'riskAnalysis' => ['challenge' => 'PASS'],
            ], 200)
            ->push([], 429)
            ->push([], 500)
            ->push([], 401)
            ->push('<html>not-json</html>', 200, ['Content-Type' => 'text/html'])
            ->push([
                'tokenProperties' => ['valid' => true, 'hostname' => 'app.example.test', 'action' => 'submit', 'createTime' => $ts],
                'riskAnalysis' => ['score' => '0.9'],
            ], 200)
            ->push([
                'tokenProperties' => ['valid' => 'true', 'hostname' => 'app.example.test', 'action' => 'submit', 'createTime' => $ts],
                'riskAnalysis' => ['score' => 0.9],
            ], 200),
        $graceBase.'*' => static fn () => Http::response($lowConfPayload(CarbonImmutable::now()), 200),
    ]);

    $ctx = botCoreContext('ent-form', expectedAction: 'submit');
    $req = new BotVerificationRequest(['token' => 'ent_tok'], '198.51.100.10', 'Pest');

    // OAuth bearer resolver sends Authorization header without ?key=.
    $oauthEnt = new RecaptchaDetector('ent_oauth', [
        'version' => 'enterprise',
        'site_key' => 'ent_site',
        'project_id' => 'my-proj',
        'access_token_resolver' => BotCoreGoogleTokenResolver::class,
    ]);
    $pass = $oauthEnt->verify($req, $ctx);
    expect($pass->outcome)->toBe(BotOutcome::Pass);
    expect($pass->score)->toBe(0.85);
    expect($pass->meta['assessment'])->toBe('projects/my-proj/assessments/abc123');

    Http::assertSent(static fn (HttpClientRequest $r): bool => $r->hasHeader('Authorization', 'Bearer oauth_bearer_enterprise_token')
        && ! str_contains($r->url(), 'key='));

    $apiEnt = new RecaptchaDetector('ent_api', [
        'version' => 'enterprise',
        'site_key' => 'ent_site',
        'project_id' => 'my-proj',
        'api_key' => 'ent_secret_api_key',
    ]);

    expect($apiEnt->verify($req, $ctx)->primaryReason())->toBe('recaptcha.token_expired');
    expect($apiEnt->verify($req, $ctx)->primaryReason())->toBe('recaptcha.token_expired');
    $keyMismatch = $apiEnt->verify($req, $ctx);
    expect($keyMismatch->outcome)->toBe(BotOutcome::Error);
    expect($keyMismatch->error)->toBe(BotErrorKind::Misconfigured);
    expect($keyMismatch->primaryReason())->toBe('recaptcha.key_mismatch');
    expect($apiEnt->verify($req, $ctx)->primaryReason())->toBe('recaptcha.hostname_mismatch');
    expect($apiEnt->verify($req, $ctx)->primaryReason())->toBe('recaptcha.action_mismatch');
    expect($apiEnt->verify($req, $ctx)->primaryReason())->toBe('recaptcha.token_invalid');

    $checkboxEnt = new RecaptchaDetector('ent_cb', [
        'version' => 'enterprise',
        'key_type' => 'checkbox',
        'site_key' => 'ent_cb_site',
        'project_id' => 'my-proj',
        'api_key' => 'ent_secret_api_key',
    ]);
    expect($checkboxEnt->verify($req, $ctx)->primaryReason())->toBe('recaptcha.challenge_failed');
    expect($checkboxEnt->verify($req, $ctx)->outcome)->toBe(BotOutcome::Pass);

    // HTTP status mapping and strict JSON parsing failures.
    expect($apiEnt->verify($req, $ctx)->error)->toBe(BotErrorKind::Unavailable); // 429
    expect($apiEnt->verify($req, $ctx)->error)->toBe(BotErrorKind::Unavailable); // 500
    expect($apiEnt->verify($req, $ctx)->error)->toBe(BotErrorKind::Misconfigured); // 401
    expect($apiEnt->verify($req, $ctx)->error)->toBe(BotErrorKind::Unavailable); // non-JSON HTML
    $stringScore = $apiEnt->verify($req, $ctx);
    expect($stringScore->outcome)->toBe(BotOutcome::Error);
    expect($stringScore->error)->toBe(BotErrorKind::Misconfigured);
    expect($stringScore->primaryReason())->toBe('recaptcha.key_type_mismatch');
    expect($apiEnt->verify($req, $ctx)->primaryReason())->toBe('recaptcha.token_invalid'); // valid: 'true'

    Http::assertSent(static fn (HttpClientRequest $r): bool => str_contains($r->url(), 'key=ent_secret_api_key'));

    // Opt-in 0–48h low-confidence grace bounds.
    // Default (0h) does NOT grant grace.
    $noGrace = new RecaptchaDetector('ent_no_grace', [
        'version' => 'enterprise',
        'site_key' => 's',
        'project_id' => 'grace-proj',
        'api_key' => 'k',
    ]);
    expect($noGrace->verify($req, $ctx)->outcome)->toBe(BotOutcome::Fail);

    // Grace enabled without started_at does NOT grant grace.
    $missingStart = new RecaptchaDetector('ent_missing_start', [
        'version' => 'enterprise',
        'site_key' => 's',
        'project_id' => 'grace-proj',
        'api_key' => 'k',
        'allow_low_confidence_grace_hours' => 48,
    ]);
    expect($missingStart->verify($req, $ctx)->outcome)->toBe(BotOutcome::Fail);

    $graceEnt = new RecaptchaDetector('ent_grace', [
        'version' => 'enterprise',
        'site_key' => 's',
        'project_id' => 'grace-proj',
        'api_key' => 'k',
        'allow_low_confidence_grace_hours' => 48,
        'low_confidence_grace_started_at' => $start->toIso8601String(),
    ]);

    // Before start (-1s): denied.
    Carbon::setTestNow($start->subSecond());
    CarbonImmutable::setTestNow($start->subSecond());
    expect($graceEnt->verify($req, $ctx)->outcome)->toBe(BotOutcome::Fail);

    // At start (0h): allowed with low_confidence reason.
    Carbon::setTestNow($start);
    CarbonImmutable::setTestNow($start);
    $atStart = $graceEnt->verify($req, $ctx);
    expect($atStart->outcome)->toBe(BotOutcome::Pass);
    expect($atStart->reasons)->toContain('recaptcha.low_confidence');
    expect($atStart->reasons)->toContain('recaptcha.google.LOW_CONFIDENCE_SCORE');

    // At exact upper bound (+48h): allowed.
    Carbon::setTestNow($start->addHours(48));
    CarbonImmutable::setTestNow($start->addHours(48));
    expect($graceEnt->verify($req, $ctx)->outcome)->toBe(BotOutcome::Pass);

    // Past upper bound (+48h + 1s): denied.
    Carbon::setTestNow($start->addHours(48)->addSecond());
    CarbonImmutable::setTestNow($start->addHours(48)->addSecond());
    $afterGrace = $graceEnt->verify($req, $ctx);
    expect($afterGrace->outcome)->toBe(BotOutcome::Fail);
    expect($afterGrace->primaryReason())->toBe('recaptcha.low_score');
});

it('retries Turnstile with a reused idempotency_key on transient errors and fails closed on missing or mismatched fields', function (): void {
    $now = CarbonImmutable::parse('2026-12-22 10:00:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);
    config()->set('app.url', 'https://app.example.test');

    $ts = $now->toIso8601String();
    $capturedKeys = [];
    $callIndex = 0;

    $failCases = [
        'missing hostname' => [['success' => true, 'action' => 'submit', 'challenge_ts' => $ts], 'turnstile.hostname_missing', true],
        'mismatched hostname' => [['success' => true, 'hostname' => 'evil.example', 'action' => 'submit', 'challenge_ts' => $ts], 'turnstile.hostname_mismatch', true],
        'missing challenge_ts' => [['success' => true, 'hostname' => 'app.example.test', 'action' => 'submit'], 'turnstile.challenge_ts_missing', true],
        'stale challenge_ts' => [['success' => true, 'hostname' => 'app.example.test', 'action' => 'submit', 'challenge_ts' => $now->subSeconds(331)->toIso8601String()], 'turnstile.token_stale', false],
        'missing action' => [['success' => true, 'hostname' => 'app.example.test', 'challenge_ts' => $ts], 'turnstile.action_missing', true],
        'case-sensitive action mismatch' => [['success' => true, 'hostname' => 'app.example.test', 'action' => 'Submit', 'challenge_ts' => $ts], 'turnstile.action_mismatch', true],
        'non-strict success string' => [['success' => 'true', 'hostname' => 'app.example.test', 'action' => 'submit', 'challenge_ts' => $ts], 'turnstile.token_invalid', true],
    ];

    $responses = [
        Http::response('transient error', 503),
        Http::response([
            'success' => true,
            'hostname' => 'app.example.test',
            'action' => 'submit',
            'challenge_ts' => $ts,
        ], 200),
    ];

    foreach ($failCases as [$responseBody]) {
        $responses[] = Http::response($responseBody, 200);
    }

    $responses[] = Http::response('bad request', 400);
    $responses[] = Http::response(['success' => false, 'error-codes' => ['internal-error']], 200);

    $fakeResponder = static function (HttpClientRequest $request) use (&$capturedKeys, &$callIndex, &$responses) {
        if ($callIndex < 2) {
            $capturedKeys[] = $request['idempotency_key'] ?? null;
        }
        $callIndex++;

        return array_shift($responses) ?? Http::response('unexpected request', 500);
    };

    Http::fake([
        'https://challenges.cloudflare.com/turnstile/v0/siteverify' => $fakeResponder,
    ]);

    $detector = new TurnstileDetector('turnstile', [
        'site_key' => 'ts_site',
        'secret_key' => 'ts_secret',
        'retries' => 2,
    ]);
    $ctx = botCoreContext('ts-form', expectedAction: 'submit');
    $req = new BotVerificationRequest(['token' => 'ts_tok'], '198.51.100.10', 'Pest');

    $pass = $detector->verify($req, $ctx);
    expect($pass->outcome)->toBe(BotOutcome::Pass);
    expect($capturedKeys)->toHaveCount(2);
    expect($capturedKeys[0])->toBeString();
    expect(Str::isUuid((string) $capturedKeys[0]))->toBeTrue();
    expect($capturedKeys[1])->toBe($capturedKeys[0]);

    // Fail-closed matrix when hostname, action, or challenge_ts is missing, stale, or mismatched.
    foreach ($failCases as $label => [, $expectedReason, $expectedHard]) {
        $verdict = $detector->verify($req, $ctx);
        expect($verdict->outcome)->toBe(BotOutcome::Fail, "Case [{$label}] must fail.");
        expect($verdict->hard)->toBe($expectedHard, "Case [{$label}] hard flag mismatch.");
        expect($verdict->primaryReason())->toBe($expectedReason, "Case [{$label}] reason mismatch.");
    }

    // Does not retry on 4xx and maps internal-error to Unavailable.
    $before400 = count(Http::recorded());
    expect($detector->verify($req, $ctx)->error)->toBe(BotErrorKind::Unavailable);
    expect(count(Http::recorded()) - $before400)->toBe(1);

    expect($detector->verify($req, $ctx)->error)->toBe(BotErrorKind::Unavailable);
});

it('normalizes hCaptcha risk scores via 1 - score and fails closed on missing or malformed fields', function (): void {
    $now = CarbonImmutable::parse('2026-12-22 10:00:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);
    config()->set('app.url', 'https://app.example.test');

    $ts = $now->toIso8601String();

    Http::fake([
        'https://api.hcaptcha.com/siteverify' => Http::sequence()
            ->push(['success' => true, 'hostname' => 'app.example.test', 'action' => 'submit', 'challenge_ts' => $ts, 'score' => 0.2, 'score_reason' => ['clean']], 200)
            ->push(['success' => true, 'hostname' => 'app.example.test', 'action' => 'submit', 'challenge_ts' => $ts, 'score' => 0.7], 200)
            ->push(['success' => true, 'hostname' => 'app.example.test', 'action' => 'submit', 'challenge_ts' => $ts, 'score' => 1.5], 200)
            ->push(['success' => true, 'hostname' => 'app.example.test', 'action' => 'submit', 'challenge_ts' => $ts], 200)
            ->push(['success' => true, 'action' => 'submit', 'challenge_ts' => $ts], 200)
            ->push(['success' => true, 'hostname' => 'wrong.example', 'action' => 'submit', 'challenge_ts' => $ts], 200)
            ->push(['success' => true, 'hostname' => 'app.example.test', 'action' => 'submit'], 200)
            ->push(['success' => true, 'hostname' => 'app.example.test', 'challenge_ts' => $ts], 200)
            ->push(['success' => true, 'hostname' => 'app.example.test', 'action' => 'Submit', 'challenge_ts' => $ts], 200)
            ->push(['success' => 'true', 'hostname' => 'app.example.test', 'action' => 'submit', 'challenge_ts' => $ts], 200)
            ->push(['success' => false, 'error-codes' => ['sitekey-secret-mismatch']], 200)
            ->push(['success' => false, 'error-codes' => ['already-seen-response']], 200)
            ->push('<html>bad-json</html>', 200, ['Content-Type' => 'text/html']),
    ]);

    $detector = new HcaptchaDetector('hcaptcha', [
        'site_key' => 'hc_site',
        'secret_key' => 'hc_secret',
    ]);
    $ctx = botCoreContext('hc-form', expectedAction: 'submit');
    $req = new BotVerificationRequest(['token' => 'hc_tok'], '198.51.100.10', 'Pest');

    $lowRisk = $detector->verify($req, $ctx);
    expect($lowRisk->outcome)->toBe(BotOutcome::Pass);
    expect($lowRisk->score)->toEqualWithDelta(0.8, 0.0001);
    expect($lowRisk->meta['score_reason'])->toBe(['clean']);

    $atThreshold = $detector->verify($req, $ctx);
    expect($atThreshold->outcome)->toBe(BotOutcome::Fail);
    expect($atThreshold->hard)->toBeFalse();
    expect($atThreshold->primaryReason())->toBe('hcaptcha.high_risk');
    expect($atThreshold->score)->toEqualWithDelta(0.3, 0.0001);

    $clampedHigh = $detector->verify($req, $ctx);
    expect($clampedHigh->outcome)->toBe(BotOutcome::Fail);
    expect($clampedHigh->score)->toBe(0.0);

    $noScore = $detector->verify($req, $ctx);
    expect($noScore->outcome)->toBe(BotOutcome::Pass);
    expect($noScore->score)->toBeNull();

    expect($detector->verify($req, $ctx)->primaryReason())->toBe('hcaptcha.hostname_missing');
    expect($detector->verify($req, $ctx)->primaryReason())->toBe('hcaptcha.hostname_mismatch');
    expect($detector->verify($req, $ctx)->primaryReason())->toBe('hcaptcha.challenge_ts_missing');
    expect($detector->verify($req, $ctx)->primaryReason())->toBe('hcaptcha.action_missing');
    expect($detector->verify($req, $ctx)->primaryReason())->toBe('hcaptcha.action_mismatch');
    expect($detector->verify($req, $ctx)->primaryReason())->toBe('hcaptcha.token_invalid');

    $misconfigured = $detector->verify($req, $ctx);
    expect($misconfigured->outcome)->toBe(BotOutcome::Error);
    expect($misconfigured->error)->toBe(BotErrorKind::Misconfigured);

    expect($detector->verify($req, $ctx)->primaryReason())->toBe('hcaptcha.token_expired');
    expect($detector->verify($req, $ctx)->error)->toBe(BotErrorKind::Unavailable);
});

it('short-circuits remote HTTP calls when a local detector hard-fails or client error/oversized token is sent', function (): void {
    $start = CarbonImmutable::parse('2026-12-22 10:00:00 UTC');
    Carbon::setTestNow($start);
    CarbonImmutable::setTestNow($start);
    config()->set('app.url', 'https://app.example.test');
    config()->set('form-builder.bot_detection.detectors.honeypot', [
        'driver' => 'honeypot',
        'min_seconds' => 0,
        'max_nonce_uses' => 1,
        'js_proof' => ['enabled' => false],
    ]);
    config()->set('form-builder.bot_detection.detectors.recaptcha', [
        'driver' => 'recaptcha',
        'version' => 'v3',
        'site_key' => 'rc_site',
        'secret_key' => 'rc_secret',
    ]);

    Http::fake([
        '*' => static function (): never {
            throw new ConnectionException('Remote HTTP call must be short-circuited.');
        },
    ]);

    $this->app->forgetScopedInstances();
    $manager = $this->app->make(BotDetectionManager::class);
    // Deliberately declare remote detector BEFORE local detector.
    $stack = $manager->stack(BotDetectionStack::make()->use('recaptcha')->use('honeypot'), 'submit');
    $ctx = botCoreContext('sc-form', expectedAction: 'submit');

    $hpNonce = (string) $manager->detector('honeypot')->clientDescriptor($ctx)->props['nonce'];
    $filledResult = $manager->evaluate($stack, $ctx, [
        'v' => 1,
        'detectors' => [
            'honeypot' => ['nonce' => $hpNonce, 'value' => 'http://bot.example'],
            'recaptcha' => ['token' => 'rc_tok'],
        ],
    ]);
    expect($filledResult->decision)->toBe(BotDecision::Block);
    expect($filledResult->primaryReason())->toBe('honeypot.filled');
    Http::assertNothingSent();

    // Valid honeypot + client_script_blocked also short-circuits before HTTP.
    $cleanNonce = (string) $manager->detector('honeypot')->clientDescriptor($ctx)->props['nonce'];
    $clientErrResult = $manager->evaluate($stack, $ctx, [
        'v' => 1,
        'detectors' => [
            'honeypot' => ['nonce' => $cleanNonce, 'value' => ''],
            'recaptcha' => ['error' => 'script_blocked'],
        ],
    ]);
    expect($clientErrResult->decision)->toBe(BotDecision::Block);
    expect($clientErrResult->primaryReason())->toBe('recaptcha.client_script_blocked');
    expect(BotDetectionGuard::errorCodeFor($clientErrResult))->toBe(FormErrorCode::BotUnavailableClient);
    Http::assertNothingSent();

    // Oversized remote token short-circuits before HTTP.
    $oversizedNonce = (string) $manager->detector('honeypot')->clientDescriptor($ctx)->props['nonce'];
    $oversizedResult = $manager->evaluate($stack, $ctx, [
        'v' => 1,
        'detectors' => [
            'honeypot' => ['nonce' => $oversizedNonce, 'value' => ''],
            'recaptcha' => ['token' => str_repeat('a', 5000)],
        ],
    ]);
    expect($oversizedResult->decision)->toBe(BotDecision::Block);
    expect($oversizedResult->primaryReason())->toBe('recaptcha.token_invalid');
    Http::assertNothingSent();
});

it('skips bot detection on Precognition validation requests while enforcing it on submit', function (): void {
    config()->set('form-builder.bot_detection.detectors.fake_primary', [
        'driver' => 'fake',
    ]);
    Http::fake();

    $this->app->forgetScopedInstances();
    FormBuilder::register(BotCoreProtectedForm::class);
    BotCoreProtectedForm::$handleCalls = 0;

    $guard = $this->app->make(BotDetectionGuard::class);
    $stack = BotDetectionStack::make()->use('fake_primary');
    $skipped = $guard->verify(
        request: Request::create('/validate', 'POST'),
        stack: $stack,
        formKey: 'bot-core-protected',
        formClass: BotCoreProtectedForm::class,
        endpoint: 'submit',
        contextFingerprint: 'fp_prec',
        isPrecognition: true,
    );
    expect($skipped->skipped)->toBeTrue();
    expect($skipped->skipReason)->toBe('precognition');

    // VerifyBotDetection middleware skips on Precognition header.
    $middleware = new VerifyBotDetection($guard);
    $precRequest = Request::create('/submit', 'POST');
    $precRequest->headers->set('Precognition', 'true');
    $mwResp = $middleware->handle($precRequest, static fn (): Response => new Response('ok', 200));
    expect($mwResp->getStatusCode())->toBe(200);

    // /validate route skips bot detection.
    $user = TestUser::query()->create(['name' => 'Prec User', 'email' => 'bot-prec@test.local']);
    $token = (string) BotCoreProtectedForm::make()->toInertiaProps(botCoreUserRequest($user))['contextToken'];

    $this->actingAs($user)
        ->withHeaders([
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'name',
            'X-Form-Context-Token' => $token,
        ])
        ->postJson('/_form-builder/bot-core-protected/validate', [
            'name' => 'Ada',
        ])
        ->assertNoContent()
        ->assertHeader('Precognition-Success', 'true');

    // AbstractForm::submit() with Precognition header MUST still enforce bot detection.
    $submitReq = Request::create('/bot-core-protected', 'POST', ['name' => 'Ada']);
    $submitReq->headers->set('Precognition', 'true');
    $submitReq->headers->set('X-Form-Context-Token', $token);
    $submitReq->setUserResolver(static fn (): TestUser => $user);

    $caught = null;
    try {
        BotCoreProtectedForm::make()->submit($submitReq);
    } catch (FormBuilderException $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(FormBuilderException::class);
    expect($caught?->errorCode)->toBe(FormErrorCode::BotCheckFailed->value);
    expect($caught?->statusCode)->toBe(422);
    expect(BotCoreProtectedForm::$handleCalls)->toBe(0);
    Http::assertNothingSent();
});

it('preserves the idempotency key when submission is blocked by bot detection and allows retry with the same contextToken', function (): void {
    config()->set('form-builder.bot_detection.detectors.fake_primary', [
        'driver' => 'fake',
    ]);
    $this->app->forgetScopedInstances();
    BotCoreProtectedForm::$handleCalls = 0;

    $user = TestUser::query()->create(['name' => 'Idem User', 'email' => 'bot-idem@test.local']);
    $token = (string) BotCoreProtectedForm::make()->toInertiaProps(botCoreUserRequest($user))['contextToken'];

    // 1. Blocked submission throws 422 bot_check_failed without caching an idempotency replay.
    $blockedReq = Request::create('/bot-core-protected', 'POST', [
        'name' => 'Ada',
        BotDetectionGuard::RESERVED_INPUT_KEY => ['v' => 1, 'detectors' => ['fake_primary' => ['token' => 'fake-fail']]],
    ]);
    $blockedReq->headers->set('X-Form-Context-Token', $token);
    $blockedReq->setUserResolver(static fn (): TestUser => $user);

    $caught = null;
    try {
        BotCoreProtectedForm::make()->submit($blockedReq);
    } catch (FormBuilderException $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(FormBuilderException::class);
    expect($caught?->errorCode)->toBe(FormErrorCode::BotCheckFailed->value);
    expect(BotCoreProtectedForm::$handleCalls)->toBe(0);

    // 2. Retrying with the EXACT same contextToken and a passing bot token succeeds.
    $retryReq = Request::create('/bot-core-protected', 'POST', [
        'name' => 'Ada',
        BotDetectionGuard::RESERVED_INPUT_KEY => ['v' => 1, 'detectors' => ['fake_primary' => ['token' => 'fake-pass']]],
    ]);
    $retryReq->headers->set('X-Form-Context-Token', $token);
    $retryReq->setUserResolver(static fn (): TestUser => $user);

    $retryReq->headers->set('Accept', 'application/json');
    $firstSuccess = BotCoreProtectedForm::make()->submit($retryReq);
    expect($firstSuccess)->toBeInstanceOf(JsonResponse::class);
    expect($firstSuccess->getStatusCode())->toBe(200);
    expect(BotCoreProtectedForm::$handleCalls)->toBe(1);

    // 3. Third submit with the same contextToken replays the cached result without re-running handle().
    $replayReq = Request::create('/bot-core-protected', 'POST', [
        'name' => 'Ada',
        BotDetectionGuard::RESERVED_INPUT_KEY => ['v' => 1, 'detectors' => ['fake_primary' => ['token' => 'fake-pass']]],
    ]);
    $replayReq->headers->set('X-Form-Context-Token', $token);
    $replayReq->headers->set('Accept', 'application/json');
    $replayReq->setUserResolver(static fn (): TestUser => $user);

    $replayResp = BotCoreProtectedForm::make()->submit($replayReq);
    expect($replayResp)->toBeInstanceOf(JsonResponse::class);
    expect($replayResp->getStatusCode())->toBe(200);
    expect(BotCoreProtectedForm::$handleCalls)->toBe(1);
});

it('evaluates any_fails vs score_weighted stack strategies and low-score policies accurately', function (): void {
    $this->app->forgetScopedInstances();
    $manager = $this->app->make(BotDetectionManager::class);
    $fake = $manager->fake();
    $ctx = botCoreContext('strategy-form', expectedAction: 'submit');
    $payload = ['v' => 1, 'detectors' => ['det_a' => ['token' => 't'], 'det_b' => ['token' => 't']]];

    // any_fails: one pass + one score-based fail honors onLowScore.
    $fake->pass('det_a', 0.95)->fail('det_b', 'det_b.low_score', hard: false, score: 0.2);

    $anyBlock = $manager->evaluate(
        $manager->stack(BotDetectionStack::make()->use('det_a')->use('det_b')->strategy(BotStrategy::AnyFails)->onLowScore(BotLowScorePolicy::Block), 'submit'),
        $ctx,
        $payload,
    );
    expect($anyBlock->decision)->toBe(BotDecision::Block);
    expect($anyBlock->aggregateScore)->toBeNull();

    $anyFlag = $manager->evaluate(
        $manager->stack(BotDetectionStack::make()->use('det_a')->use('det_b')->strategy(BotStrategy::AnyFails)->onLowScore(BotLowScorePolicy::Flag), 'submit'),
        $ctx,
        $payload,
    );
    expect($anyFlag->decision)->toBe(BotDecision::Allow);
    expect($anyFlag->flagged)->toBeTrue();

    $anyChallenge = $manager->evaluate(
        $manager->stack(BotDetectionStack::make()->use('det_a')->use('det_b')->strategy(BotStrategy::AnyFails)->onLowScore(BotLowScorePolicy::Challenge)->stepUp('step_up'), 'submit'),
        $ctx,
        $payload,
    );
    expect($anyChallenge->decision)->toBe(BotDecision::Challenge);

    // observeOnly wraps Block into Allow + observed=true + recordedDecision=Block.
    $observed = $manager->evaluate(
        $manager->stack(BotDetectionStack::make()->use('det_a')->use('det_b')->strategy(BotStrategy::AnyFails)->onLowScore(BotLowScorePolicy::Block)->observeOnly(), 'submit'),
        $ctx,
        $payload,
    );
    expect($observed->decision)->toBe(BotDecision::Allow);
    expect($observed->observed)->toBeTrue();
    expect($observed->recordedDecision)->toBe(BotDecision::Block);

    // score_weighted: (0.9 * 1.0 + 0.2 * 3.0) / 4.0 = 0.375.
    $fake->reset()->pass('det_a', 0.9)->fail('det_b', 'det_b.low_score', hard: false, score: 0.2);
    $weightedFlag = $manager->evaluate(
        $manager->stack(
            BotDetectionStack::make()
                ->use('det_a', weight: 1.0)
                ->use('det_b', weight: 3.0)
                ->strategy(BotStrategy::ScoreWeighted, blockBelow: 0.3, challengeBelow: 0.5)
                ->onLowScore(BotLowScorePolicy::Flag),
            'submit',
        ),
        $ctx,
        $payload,
    );
    expect($weightedFlag->decision)->toBe(BotDecision::Allow);
    expect($weightedFlag->flagged)->toBeTrue();
    expect($weightedFlag->aggregateScore)->toEqualWithDelta(0.375, 0.0001);

    // Below blockBelow (0.375 < 0.4) always blocks even under onLowScore=flag.
    $weightedBlock = $manager->evaluate(
        $manager->stack(
            BotDetectionStack::make()
                ->use('det_a', weight: 1.0)
                ->use('det_b', weight: 3.0)
                ->strategy(BotStrategy::ScoreWeighted, blockBelow: 0.4, challengeBelow: 0.6)
                ->onLowScore(BotLowScorePolicy::Flag),
            'submit',
        ),
        $ctx,
        $payload,
    );
    expect($weightedBlock->decision)->toBe(BotDecision::Block);
    expect($weightedBlock->flagged)->toBeFalse();

    // Above challengeBelow allows cleanly.
    $fake->reset()->pass('det_a', 0.8)->pass('det_b', 0.7);
    $weightedPass = $manager->evaluate(
        $manager->stack(
            BotDetectionStack::make()
                ->use('det_a', weight: 1.0)
                ->use('det_b', weight: 3.0)
                ->strategy(BotStrategy::ScoreWeighted, blockBelow: 0.3, challengeBelow: 0.5),
            'submit',
        ),
        $ctx,
        $payload,
    );
    expect($weightedPass->decision)->toBe(BotDecision::Allow);
    expect($weightedPass->flagged)->toBeFalse();
    expect($weightedPass->aggregateScore)->toEqualWithDelta(0.725, 0.0001);

    // Non-score soft fail (e.g. token_stale) is NEVER allowed by onLowScore=flag.
    $fake->reset()->pass('det_a', 0.99)->fail('det_b', 'det_b.token_stale', hard: false, score: 0.99);
    $nonScoreSoftFail = $manager->evaluate(
        $manager->stack(
            BotDetectionStack::make()
                ->use('det_a', weight: 1.0)
                ->use('det_b', weight: 1.0)
                ->strategy(BotStrategy::ScoreWeighted, blockBelow: 0.3, challengeBelow: 0.5)
                ->onLowScore(BotLowScorePolicy::Flag),
            'submit',
        ),
        $ctx,
        $payload,
    );
    expect($nonScoreSoftFail->decision)->toBe(BotDecision::Block);

    // Error verdict under fail_mode=open is excluded from weighted score average and sets degraded=true.
    $fake->reset()->pass('det_a', 0.8)->unavailable('det_b');
    $weightedDegraded = $manager->evaluate(
        $manager->stack(
            BotDetectionStack::make()
                ->use('det_a', weight: 1.0)
                ->use('det_b', weight: 10.0)
                ->strategy(BotStrategy::ScoreWeighted, blockBelow: 0.3, challengeBelow: 0.5)
                ->failMode(BotFailMode::Open),
            'submit',
        ),
        $ctx,
        $payload,
    );
    expect($weightedDegraded->decision)->toBe(BotDecision::Allow);
    expect($weightedDegraded->degraded)->toBeTrue();
    expect($weightedDegraded->aggregateScore)->toEqualWithDelta(0.8, 0.0001);
});

it('defaults fail_mode to closed, honors explicit opt-in open, always fails closed on Misconfigured, and hard-fails core.payload_missing', function (): void {
    expect(config('form-builder.bot_detection.fail_mode'))->toBe('closed');

    $this->app->forgetScopedInstances();
    $manager = $this->app->make(BotDetectionManager::class);
    $fake = $manager->fake();
    $ctx = botCoreContext('fail-mode-form', expectedAction: 'submit');
    $payload = ['v' => 1, 'detectors' => ['det_remote' => ['token' => 'tok']]];

    // Default fail_mode=closed blocks on Unavailable without degrading.
    $fake->unavailable('det_remote');
    $closed = $manager->evaluate(
        $manager->stack(BotDetectionStack::make()->use('det_remote'), 'submit'),
        $ctx,
        $payload,
    );
    expect($closed->decision)->toBe(BotDecision::Block);
    expect($closed->degraded)->toBeFalse();
    expect(BotDetectionGuard::errorCodeFor($closed))->toBe(FormErrorCode::BotUnavailable);

    // Explicit opt-in failMode('open') allows and marks degraded=true on Unavailable.
    $open = $manager->evaluate(
        $manager->stack(BotDetectionStack::make()->use('det_remote')->failMode(BotFailMode::Open), 'submit'),
        $ctx,
        $payload,
    );
    expect($open->decision)->toBe(BotDecision::Allow);
    expect($open->degraded)->toBeTrue();

    // Misconfigured ALWAYS fails closed even when BOTH config and stack specify fail_mode=open.
    config()->set('form-builder.bot_detection.fail_mode', 'open');
    $fake->reset()->misconfigured('det_remote', 'det_remote.misconfigured');
    $misconfigured = $manager->evaluate(
        $manager->stack(BotDetectionStack::make()->use('det_remote')->failMode(BotFailMode::Open), 'submit'),
        $ctx,
        $payload,
    );
    expect($misconfigured->decision)->toBe(BotDecision::Block);
    expect($misconfigured->degraded)->toBeFalse();
    expect($misconfigured->verdicts[0]->error)->toBe(BotErrorKind::Misconfigured);

    // core.payload_missing strictly hard-fails even under fail_mode=open.
    $fake->reset()->pass('det_remote');
    $missingEnvelope = $manager->evaluate(
        $manager->stack(BotDetectionStack::make()->use('det_remote')->failMode(BotFailMode::Open), 'submit'),
        $ctx,
        null,
    );
    expect($missingEnvelope->decision)->toBe(BotDecision::Block);
    expect($missingEnvelope->primaryReason())->toBe('core.payload_missing');
    expect($missingEnvelope->verdicts[0]->hard)->toBeTrue();
    expect(BotDetectionGuard::errorDetailsFor($missingEnvelope))->toBe([
        'decision' => 'block',
        'reason' => 'token_required',
    ]);

    $missingSlice = $manager->evaluate(
        $manager->stack(BotDetectionStack::make()->use('det_remote')->failMode(BotFailMode::Open), 'submit'),
        $ctx,
        ['v' => 1, 'detectors' => []],
    );
    expect($missingSlice->decision)->toBe(BotDecision::Block);
    expect($missingSlice->primaryReason())->toBe('core.payload_missing');
    expect($missingSlice->verdicts[0]->hard)->toBeTrue();

    // Malformed envelope and wrong payload version return core.payload_invalid.
    $badVersion = $manager->evaluate(
        $manager->stack(BotDetectionStack::make()->use('det_remote')->failMode(BotFailMode::Open), 'submit'),
        $ctx,
        ['v' => 2, 'detectors' => []],
    );
    expect($badVersion->decision)->toBe(BotDecision::Block);
    expect($badVersion->primaryReason())->toBe('core.payload_invalid');
});

it('honors offlineReplay only when verified via server-side request attribute, never from headers or body', function (): void {
    config()->set('form-builder.bot_detection.detectors.fake_primary', [
        'driver' => 'fake',
    ]);
    $this->app->forgetScopedInstances();
    BotCoreProtectedForm::$handleCalls = 0;

    $user = TestUser::query()->create(['name' => 'Replay User', 'email' => 'bot-replay@test.local']);
    $token = (string) BotCoreProtectedForm::make()->toInertiaProps(botCoreUserRequest($user))['contextToken'];

    // Spoofed headers and body fields must NOT skip bot detection.
    $spoofedReq = Request::create('/bot-core-protected', 'POST', [
        'name' => 'Ada',
        'offlineReplay' => true,
        '_offline_replay' => true,
    ]);
    $spoofedReq->headers->set('X-Form-Context-Token', $token);
    $spoofedReq->headers->set('X-Offline-Replay', 'true');
    $spoofedReq->headers->set('X-Form-Offline-Replay', '1');
    $spoofedReq->attributes->set(VerifyBotDetection::OFFLINE_REPLAY_ATTRIBUTE, 'true'); // non-bool ignored
    $spoofedReq->setUserResolver(static fn (): TestUser => $user);

    $caught = null;
    try {
        BotCoreProtectedForm::make()->submit($spoofedReq);
    } catch (FormBuilderException $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(FormBuilderException::class);
    expect($caught?->errorCode)->toBe(FormErrorCode::BotCheckFailed->value);
    expect(BotCoreProtectedForm::$handleCalls)->toBe(0);

    // Server-set strict boolean attribute skips bot detection cleanly.
    $verifiedReq = Request::create('/bot-core-protected', 'POST', ['name' => 'Ada']);
    $verifiedReq->headers->set('X-Form-Context-Token', $token);
    $verifiedReq->headers->set('Accept', 'application/json');
    $verifiedReq->attributes->set(VerifyBotDetection::OFFLINE_REPLAY_ATTRIBUTE, true);
    $verifiedReq->setUserResolver(static fn (): TestUser => $user);

    $resp = BotCoreProtectedForm::make()->submit($verifiedReq);
    expect($resp)->toBeInstanceOf(JsonResponse::class);
    expect($resp->getStatusCode())->toBe(200);
    expect(BotCoreProtectedForm::$handleCalls)->toBe(1);

    // Guard reports skipReason === 'offline_replay'.
    $guard = $this->app->make(BotDetectionGuard::class);
    $res = $guard->verify(
        request: Request::create('/bot-core-protected', 'POST'),
        stack: BotDetectionStack::make()->use('fake_primary'),
        formKey: 'bot-core-protected',
        formClass: BotCoreProtectedForm::class,
        endpoint: 'submit',
        contextFingerprint: 'fp_replay',
        offlineReplay: true,
    );
    expect($res->skipped)->toBeTrue();
    expect($res->skipReason)->toBe('offline_replay');
});

it('never leaks secrets in serialized schema.botDetection and omits it when disabled', function (): void {
    $secrets = [
        'rc_secret_never_leak_123',
        'ent_api_key_never_leak_456',
        'ts_secret_never_leak_789',
        'hc_secret_never_leak_000',
    ];

    config()->set('form-builder.bot_detection.consent', ['required' => true, 'category' => 'security']);
    config()->set('form-builder.bot_detection.detectors.recaptcha', [
        'driver' => 'recaptcha',
        'version' => 'v3',
        'site_key' => 'rc_public_site_key',
        'secret_key' => $secrets[0],
        'verify_url' => 'https://internal.proxy.example/recaptcha',
        'disclosure' => 'always',
    ]);
    config()->set('form-builder.bot_detection.detectors.recaptcha_ent', [
        'driver' => 'recaptcha',
        'version' => 'enterprise',
        'site_key' => 'rc_ent_public_site_key',
        'project_id' => 'ent-secret-proj',
        'api_key' => $secrets[1],
        'assessment_url' => 'https://internal.proxy.example/v1/projects/{project}/assessments',
    ]);
    config()->set('form-builder.bot_detection.detectors.turnstile', [
        'driver' => 'turnstile',
        'site_key' => 'ts_public_site_key',
        'secret_key' => $secrets[2],
        'verify_url' => 'https://internal.proxy.example/turnstile',
    ]);
    config()->set('form-builder.bot_detection.detectors.hcaptcha', [
        'driver' => 'hcaptcha',
        'site_key' => 'hc_public_site_key',
        'secret_key' => $secrets[3],
        'verify_url' => 'https://internal.proxy.example/hcaptcha',
    ]);

    $this->app->forgetScopedInstances();
    $user = TestUser::query()->create(['name' => 'Secret User', 'email' => 'bot-secret@test.local']);
    $props = BotCoreSecretCheckForm::make()->toInertiaProps(botCoreUserRequest($user));

    expect($props['botDetection'])->toBeArray();
    expect($props['botDetection']['version'])->toBe(1);
    expect($props['botDetection']['verifyEndpoint'])->toBe('/_form-builder/bot-core-secret-check/bot/verify');
    expect($props['botDetection']['disclosure'])->toBeArray();
    expect($props['botDetection']['consent'])->toBe([
        'required' => true,
        'category' => 'security',
        'provider' => 'recaptcha',
    ]);
    expect($props['botDetection']['stepUp']['siteKey'])->toBe('ts_public_site_key');

    $json = json_encode($props['botDetection'], JSON_THROW_ON_ERROR);
    expect($json)->toContain('rc_public_site_key');
    expect($json)->toContain('rc_ent_public_site_key');
    expect($json)->toContain('ts_public_site_key');
    expect($json)->toContain('hc_public_site_key');

    foreach ($secrets as $secret) {
        expect($json)->not->toContain($secret);
    }

    foreach (['secret_key', 'secretKey', 'api_key', 'apiKey', 'verify_url', 'assessment_url', 'access_token_resolver', 'internal.proxy.example', (string) config('app.key')] as $forbidden) {
        expect($json)->not->toContain($forbidden);
    }

    // Form with withoutBotDetection() omits botDetection completely.
    $disabledProps = BotCoreDisabledForm::make()->toInertiaProps(botCoreUserRequest($user));
    expect($disabledProps['botDetection'] ?? null)->toBeNull();
});

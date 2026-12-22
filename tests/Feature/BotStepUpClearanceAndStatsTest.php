<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\BotDetection\BotCircuitBreaker;
use Eidos\Forms\BotDetection\BotClearanceToken;
use Eidos\Forms\BotDetection\BotDecision;
use Eidos\Forms\BotDetection\BotDetectionContext;
use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\BotDetection\BotDetectionResult;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\BotDetection\BotErrorKind;
use Eidos\Forms\BotDetection\BotFailMode;
use Eidos\Forms\BotDetection\BotLowScorePolicy;
use Eidos\Forms\BotDetection\BotStatsRecorder;
use Eidos\Forms\BotDetection\BotStrategy;
use Eidos\Forms\BotDetection\BotVerdict;
use Eidos\Forms\Contracts\SpamDriverContract;
use Eidos\Forms\Drivers\BotDetection\BotDetectionManager;
use Eidos\Forms\Drivers\Spam\HcaptchaSpamDriver;
use Eidos\Forms\Drivers\Spam\HoneypotSpamDriver;
use Eidos\Forms\Drivers\Spam\NullSpamDriver;
use Eidos\Forms\Drivers\Spam\RecaptchaSpamDriver;
use Eidos\Forms\Drivers\Spam\SpamManager;
use Eidos\Forms\Drivers\Spam\TurnstileSpamDriver;
use Eidos\Forms\Events\BotChallengeIssued;
use Eidos\Forms\Events\BotDetected;
use Eidos\Forms\Events\BotDetectionDegraded;
use Eidos\Forms\Events\BotVerdictRecorded;
use Eidos\Forms\Exceptions\BotClearanceRequiredException;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Middleware\VerifyBotDetection;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Security\SpamGuard;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    Cache::store('array')->flush();
});

final class BotClearanceTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'bot-clearance-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/bot-clearance-test', 'POST')
            ->botDetection(static function (BotDetectionStack $stack): void {
                $stack->use('fake_verify');
            });
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class BotLegacySpamCompatForm extends AbstractForm
{
    public static int $handleCalls = 0;

    public function id(): string
    {
        return 'bot-legacy-spam-compat';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/bot-legacy-spam-compat', 'POST')
            ->spamProtection('honeypot', 'fail_closed', [
                'min_fill_seconds' => 1,
                'max_age_seconds' => 300,
            ]);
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

function botStepUpUserRequest(
    TestUser $user,
    string $formPath = '/bot-clearance-test',
    ?string $tenantId = null,
    string $ip = '203.0.113.42',
): Request {
    $request = Request::create($formPath, 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);
    $session = new Store('test', new ArraySessionHandler(120), 'sess_bot_stepup_'.$user->id.'_'.($tenantId ?? 'global'));
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    if ($tenantId !== null) {
        $request->headers->set('X-Tenant-Id', $tenantId);
    }

    return $request;
}

function botStepUpContext(
    string $formKey = 'bot-stats-form',
    string $endpoint = 'submit',
    ?string $expectedAction = 'submit',
    int|string|null $tenantId = null,
    ?TestUser $user = null,
    string $ip = '203.0.113.42',
    ?string $fingerprint = 'fp_stepup_default',
): BotDetectionContext {
    $request = Request::create('/'.$formKey, 'POST', [], [], [], ['REMOTE_ADDR' => $ip]);
    if ($user !== null) {
        $request->setUserResolver(static fn (): TestUser => $user);
    }

    return new BotDetectionContext(
        formKey: $formKey,
        formClass: BotClearanceTestForm::class,
        endpoint: $endpoint,
        expectedAction: $expectedAction,
        tenantId: $tenantId,
        user: $user,
        request: $request,
        contextFingerprint: $fingerprint,
    );
}

it('transitions BotCircuitBreaker through closed, open, half-open trial, re-open, and recovery with fallback degradation', function (): void {
    $start = CarbonImmutable::parse('2026-12-22 12:00:00 UTC');
    Carbon::setTestNow($start);
    CarbonImmutable::setTestNow($start);

    config()->set('form-builder.bot_detection.circuit_breaker', [
        'enabled' => true,
        'failures' => 3,
        'window_seconds' => 60,
        'cooldown_seconds' => 30,
    ]);
    config()->set('form-builder.bot_detection.detectors.cb_remote', [
        'driver' => 'recaptcha',
        'version' => 'v3',
        'site_key' => 'rc_cb_site',
        'secret_key' => 'rc_cb_secret',
    ]);

    Http::fake([
        'https://www.google.com/recaptcha/api/siteverify' => Http::response('boom', 500),
    ]);

    $this->app->forgetScopedInstances();
    $breaker = $this->app->make(BotCircuitBreaker::class);

    expect($breaker->isEnabled())->toBeTrue();
    expect($breaker->isOpen('cb_remote'))->toBeFalse();
    expect($breaker->recordFailure('cb_remote'))->toBeFalse();
    expect($breaker->isOpen('cb_remote'))->toBeFalse();
    expect($breaker->recordFailure('cb_remote'))->toBeFalse();
    expect($breaker->isOpen('cb_remote'))->toBeFalse();
    expect($breaker->recordFailure('cb_remote'))->toBeTrue();
    expect($breaker->isOpen('cb_remote'))->toBeTrue();

    // Open breaker short-circuits remote HTTP in both closed and open fail modes.
    $manager = $this->app->make(BotDetectionManager::class);
    $ctx = botStepUpContext('cb-form');
    $payload = ['v' => 1, 'detectors' => ['cb_remote' => ['token' => 'tok']]];

    $closedRes = $manager->evaluate(
        $manager->stack(BotDetectionStack::make()->use('cb_remote')->failMode(BotFailMode::Closed), 'submit'),
        $ctx,
        $payload,
    );
    expect($closedRes->decision)->toBe(BotDecision::Block);
    expect($closedRes->primaryReason())->toBe('recaptcha.circuit_open');
    expect(BotDetectionGuard::errorCodeFor($closedRes))->toBe(FormErrorCode::BotUnavailable);
    expect(BotDetectionGuard::errorDetailsFor($closedRes, retryAfter: 30))->toBe([
        'decision' => 'block',
        'reason' => 'circuit_open',
        'retryAfter' => 30,
    ]);
    Http::assertNothingSent();

    $openRes = $manager->evaluate(
        $manager->stack(BotDetectionStack::make()->use('cb_remote')->failMode(BotFailMode::Open), 'submit'),
        $ctx,
        $payload,
    );
    expect($openRes->decision)->toBe(BotDecision::Allow);
    expect($openRes->degraded)->toBeTrue();
    expect($openRes->primaryReason())->toBe('recaptcha.circuit_open');
    Http::assertNothingSent();

    // After cooldown expires: exactly one half-open trial call is permitted.
    Carbon::setTestNow($start->addSeconds(30));
    CarbonImmutable::setTestNow($start->addSeconds(30));
    expect($breaker->isOpen('cb_remote'))->toBeFalse();
    expect($breaker->isOpen('cb_remote'))->toBeTrue();

    // Failed half-open trial re-opens immediately.
    expect($breaker->recordFailure('cb_remote'))->toBeTrue();
    expect($breaker->isOpen('cb_remote'))->toBeTrue();

    // After second cooldown, successful trial closes breaker cleanly.
    Carbon::setTestNow($start->addSeconds(60));
    CarbonImmutable::setTestNow($start->addSeconds(60));
    expect($breaker->isOpen('cb_remote'))->toBeFalse();
    $breaker->recordSuccess('cb_remote');
    expect($breaker->isOpen('cb_remote'))->toBeFalse();

    // Disabled circuit breaker never opens or records failures.
    config()->set('form-builder.bot_detection.circuit_breaker.enabled', false);
    expect($breaker->isEnabled())->toBeFalse();
    expect($breaker->recordFailure('cb_remote'))->toBeFalse();
    expect($breaker->isOpen('cb_remote'))->toBeFalse();
});

it('handles step-up adaptive challenge issuance, satisfaction, failure, misconfiguration, and max attempts exhaustion', function (): void {
    Event::fake([
        BotChallengeIssued::class,
        BotVerdictRecorded::class,
        BotDetected::class,
        BotDetectionDegraded::class,
    ]);

    $this->app->forgetScopedInstances();
    $guard = $this->app->make(BotDetectionGuard::class);
    $manager = $guard->manager();
    $fake = $manager->fake();
    $fake->fail('primary_score', 'primary_score.low_score', hard: false, score: 0.25);

    $stack = BotDetectionStack::make()
        ->use('primary_score')
        ->onLowScore(BotLowScorePolicy::Challenge)
        ->stepUp('interactive_stepup', maxAttempts: 3);

    $makeReq = static fn (array $botPayload): Request => Request::create(
        '/stepup-form',
        'POST',
        [BotDetectionGuard::RESERVED_INPUT_KEY => $botPayload],
        [],
        [],
        ['REMOTE_ADDR' => '203.0.113.42'],
    );

    $basePayload = ['v' => 1, 'detectors' => ['primary_score' => ['token' => 'fake-score:0.25']]];

    // Attempts 1, 2, 3 issue Challenge verdicts with incrementing attempt numbers.
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $result = $guard->verify(
            request: $makeReq($basePayload),
            stack: $stack,
            formKey: 'stepup-form',
            formClass: BotClearanceTestForm::class,
            endpoint: 'submit',
            contextFingerprint: 'fp_stepup_exhaust',
        );

        expect($result->decision)->toBe(BotDecision::Challenge);
        expect(BotDetectionGuard::errorCodeFor($result))->toBe(FormErrorCode::BotChallengeRequired);
        $resolved = $manager->stack($stack, 'submit');
        expect(BotDetectionGuard::errorDetailsFor($result, $resolved))->toBe([
            'decision' => 'challenge',
            'reason' => 'primary_score.low_score',
            'stepUp' => 'interactive_stepup',
        ]);
    }

    Event::assertDispatchedTimes(BotChallengeIssued::class, 3);
    Event::assertDispatched(BotChallengeIssued::class, static fn (BotChallengeIssued $event): bool => $event->stepUpDetector === 'interactive_stepup'
        && $event->attempt === 3);

    // Attempt 4 exceeds maxAttempts=3 and blocks with stepup.max_attempts.
    $exhausted = $guard->verify(
        request: $makeReq($basePayload),
        stack: $stack,
        formKey: 'stepup-form',
        formClass: BotClearanceTestForm::class,
        endpoint: 'submit',
        contextFingerprint: 'fp_stepup_exhaust',
    );
    expect($exhausted->decision)->toBe(BotDecision::Block);
    $reasons = [];
    foreach ($exhausted->verdicts as $verdict) {
        $reasons = [...$reasons, ...$verdict->reasons];
    }
    expect($reasons)->toContain('stepup.max_attempts');

    // Satisfaction: valid step-up token flips decision to Allow with steppedUp=true.
    $fake->pass('interactive_stepup', 1.0);
    $satisfied = $guard->verify(
        request: $makeReq([...$basePayload, 'stepUp' => ['name' => 'interactive_stepup', 'token' => 'fake-pass']]),
        stack: $stack,
        formKey: 'stepup-form',
        formClass: BotClearanceTestForm::class,
        endpoint: 'submit',
        contextFingerprint: 'fp_stepup_satisfy',
    );
    expect($satisfied->decision)->toBe(BotDecision::Allow);
    expect($satisfied->steppedUp)->toBeTrue();
    expect($satisfied->flagged)->toBeFalse();

    // Failed step-up token blocks with stepup.failed.
    $fake->fail('interactive_stepup', 'fake.fail', hard: true);
    $stepUpFailed = $guard->verify(
        request: $makeReq([...$basePayload, 'stepUp' => ['name' => 'interactive_stepup', 'token' => 'fake-fail']]),
        stack: $stack,
        formKey: 'stepup-form',
        formClass: BotClearanceTestForm::class,
        endpoint: 'submit',
        contextFingerprint: 'fp_stepup_fail',
    );
    expect($stepUpFailed->decision)->toBe(BotDecision::Block);
    $failReasons = [];
    foreach ($stepUpFailed->verdicts as $verdict) {
        $failReasons = [...$failReasons, ...$verdict->reasons];
    }
    expect($failReasons)->toContain('stepup.failed');

    // Misconfigured step-up detector ALWAYS fails closed even with failMode('open').
    $fake->misconfigured('interactive_stepup', 'interactive_stepup.misconfigured');
    $stepUpMisconf = $guard->verify(
        request: $makeReq([...$basePayload, 'stepUp' => ['name' => 'interactive_stepup', 'token' => 'fake-pass']]),
        stack: $stack->failMode(BotFailMode::Open),
        formKey: 'stepup-form',
        formClass: BotClearanceTestForm::class,
        endpoint: 'submit',
        contextFingerprint: 'fp_stepup_misconf',
    );
    expect($stepUpMisconf->decision)->toBe(BotDecision::Block);
    expect($stepUpMisconf->degraded)->toBeFalse();
});

it('issues clearance tokens from POST /{formKey}/bot/verify and enforces 428 binding for scope, formKey, tenant, expiry, and contextFingerprint', function (): void {
    $start = CarbonImmutable::parse('2026-12-22 12:00:00 UTC');
    Carbon::setTestNow($start);
    CarbonImmutable::setTestNow($start);

    config()->set('form-builder.bot_detection.clearance.ttl_seconds', 300);
    config()->set('form-builder.bot_detection.detectors.fake_verify', [
        'driver' => 'fake',
    ]);

    $this->app->forgetScopedInstances();
    $registry = FormBuilder::register(BotClearanceTestForm::class);
    $registry->resolveTenantUsing(static fn (?Request $request): ?string => $request?->header('X-Tenant-Id'));

    Route::post('/__test-bot-clearance-drafts/{formKey}', static fn (): Response => new Response('drafts-ok', 200))
        ->middleware([VerifyFormContextToken::class, VerifyBotDetection::class.':drafts']);
    Route::post('/__test-bot-clearance-options/{formKey}', static fn (): Response => new Response('options-ok', 200))
        ->middleware([VerifyFormContextToken::class, VerifyBotDetection::class.':options']);

    $user = TestUser::query()->create(['name' => 'Clearance User', 'email' => 'bot-clearance@test.local']);
    $propsA = BotClearanceTestForm::make()->toInertiaProps(botStepUpUserRequest($user, tenantId: 'tenant-a'));
    $tokenA = (string) $propsA['contextToken'];

    // Failing bot token returns 422 bot_check_failed.
    $this->actingAs($user)
        ->withHeaders([
            'X-Tenant-Id' => 'tenant-a',
            'X-Form-Context-Token' => $tokenA,
        ])
        ->postJson('/_form-builder/bot-clearance-test/bot/verify', [
            BotDetectionGuard::RESERVED_INPUT_KEY => ['v' => 1, 'detectors' => ['fake_verify' => ['token' => 'fake-fail']]],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::BotCheckFailed->value);

    // Passing bot token issues a clearance token bound to context + tenant + formKey + clearance scopes.
    $verifyResp = $this->actingAs($user)
        ->withHeaders([
            'X-Tenant-Id' => 'tenant-a',
            'X-Form-Context-Token' => $tokenA,
        ])
        ->postJson('/_form-builder/bot-clearance-test/bot/verify', [
            BotDetectionGuard::RESERVED_INPUT_KEY => ['v' => 1, 'detectors' => ['fake_verify' => ['token' => 'fake-pass']]],
        ])
        ->assertOk()
        ->assertJsonStructure(['clearance', 'expiresAt', 'scopes']);

    expect((string) $verifyResp->headers->get('Cache-Control'))->toContain('no-store');

    $clearance = (string) $verifyResp->json('clearance');
    $scopes = $verifyResp->json('scopes');
    expect($scopes)->toContain('drafts', 'autosave', 'uploads');
    expect($scopes)->not->toContain('submit', 'verify', 'options');

    // Endpoints configured with mode 'off' (options) require no clearance token.
    $this->actingAs($user)
        ->withHeaders([
            'X-Tenant-Id' => 'tenant-a',
            'X-Form-Context-Token' => $tokenA,
        ])
        ->postJson('/__test-bot-clearance-options/bot-clearance-test')
        ->assertOk();

    // Missing X-Form-Bot-Clearance returns 428 bot_clearance_required (missing).
    $this->actingAs($user)
        ->withHeaders([
            'X-Tenant-Id' => 'tenant-a',
            'X-Form-Context-Token' => $tokenA,
        ])
        ->postJson('/__test-bot-clearance-drafts/bot-clearance-test')
        ->assertStatus(428)
        ->assertJsonPath('code', FormErrorCode::BotClearanceRequired->value)
        ->assertJsonPath('details.reason', 'missing');

    // Valid X-Form-Bot-Clearance passes middleware cleanly.
    $this->actingAs($user)
        ->withHeaders([
            'X-Tenant-Id' => 'tenant-a',
            'X-Form-Context-Token' => $tokenA,
            BotClearanceToken::HEADER => $clearance,
        ])
        ->postJson('/__test-bot-clearance-drafts/bot-clearance-test')
        ->assertOk();

    // Tampered token returns 428 invalid.
    $this->actingAs($user)
        ->withHeaders([
            'X-Tenant-Id' => 'tenant-a',
            'X-Form-Context-Token' => $tokenA,
            BotClearanceToken::HEADER => $clearance.'tampered',
        ])
        ->postJson('/__test-bot-clearance-drafts/bot-clearance-test')
        ->assertStatus(428)
        ->assertJsonPath('details.reason', 'invalid');

    // Wrong contextFingerprint returns 428 context_mismatch.
    $propsA2 = BotClearanceTestForm::make()->toInertiaProps(botStepUpUserRequest($user, tenantId: 'tenant-a'));
    $this->actingAs($user)
        ->withHeaders([
            'X-Tenant-Id' => 'tenant-a',
            'X-Form-Context-Token' => (string) $propsA2['contextToken'],
            BotClearanceToken::HEADER => $clearance,
        ])
        ->postJson('/__test-bot-clearance-drafts/bot-clearance-test')
        ->assertStatus(428)
        ->assertJsonPath('details.reason', 'context_mismatch');

    // Direct BotClearanceToken::verify binding matrix: form_mismatch, tenant_mismatch, scope_mismatch, expired.
    $issued = BotClearanceToken::issue(
        formKey: 'form-a',
        tenantId: 'tenant-a',
        contextFingerprint: 'fp_bind_1',
        scopes: ['drafts', ' drafts ', 'autosave'],
        ttlSeconds: 60,
        aggregateScore: 0.85,
    );
    expect($issued['scopes'])->toBe(['drafts', 'autosave']);
    $verified = BotClearanceToken::verify($issued['token'], 'form-a', 'tenant-a', 'fp_bind_1', 'drafts');
    expect($verified['score'])->toBe(0.85);

    $bindingCases = [
        'form_mismatch' => ['form-b', 'tenant-a', 'fp_bind_1', 'drafts'],
        'tenant_mismatch other tenant' => ['form-a', 'tenant-b', 'fp_bind_1', 'drafts'],
        'tenant_mismatch null tenant' => ['form-a', null, 'fp_bind_1', 'drafts'],
        'context_mismatch' => ['form-a', 'tenant-a', 'fp_other', 'drafts'],
        'scope_mismatch' => ['form-a', 'tenant-a', 'fp_bind_1', 'uploads'],
    ];

    foreach ($bindingCases as $label => [$formKey, $tenantId, $fp, $scope]) {
        $expectedReason = explode(' ', $label, 2)[0];
        $caught = null;
        try {
            BotClearanceToken::verify($issued['token'], $formKey, $tenantId, $fp, $scope);
        } catch (BotClearanceRequiredException $exception) {
            $caught = $exception;
        }

        expect($caught)->toBeInstanceOf(BotClearanceRequiredException::class, "Case [{$label}] must throw.");
        expect($caught?->statusCode)->toBe(428);
        expect($caught?->toArray()['details']['reason'] ?? null)->toBe($expectedReason);
    }

    // Expired clearance token rejected with 428 expired.
    Carbon::setTestNow($start->addSeconds(60));
    CarbonImmutable::setTestNow($start->addSeconds(60));
    $expiredErr = null;
    try {
        BotClearanceToken::verify($issued['token'], 'form-a', 'tenant-a', 'fp_bind_1', 'drafts');
    } catch (BotClearanceRequiredException $exception) {
        $expiredErr = $exception;
    }
    expect($expiredErr?->toArray()['details']['reason'] ?? null)->toBe('expired');
});

it('records stats on app termination with upsert semantics and powers bot-stats and prune-bot-stats commands', function (): void {
    $now = CarbonImmutable::parse('2026-12-22 14:20:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    config()->set('form-builder.bot_detection.telemetry.stats', true);
    $this->app->forgetScopedInstances();
    $recorder = $this->app->make(BotStatsRecorder::class);

    $ctx = botStepUpContext('contact-form', endpoint: 'submit', expectedAction: 'contact_submit', tenantId: 'tenant-a');
    $result = new BotDetectionResult(
        decision: BotDecision::Allow,
        verdicts: [BotVerdict::pass('recaptcha', 'recaptcha', score: 0.73, action: 'contact_submit')],
        strategy: BotStrategy::AnyFails,
        endpoint: 'submit',
        aggregateScore: 0.73,
    );

    // Calling record() twice queues terminating callbacks without writing before terminate().
    $recorder->record($result, $ctx, $now);
    $recorder->record($result, $ctx, $now->addMinutes(10));
    expect(DB::table(BotStatsRecorder::DEFAULT_TABLE)->count())->toBe(0);

    $this->app->terminate();

    // Upsert merges identical hourly buckets into count=2 (one detector row + one _stack row).
    expect(DB::table(BotStatsRecorder::DEFAULT_TABLE)->count())->toBe(2);
    $stackRow = DB::table(BotStatsRecorder::DEFAULT_TABLE)
        ->where('detector', BotStatsRecorder::STACK_DETECTOR)
        ->first();
    expect($stackRow)->not->toBeNull();
    expect((int) ($stackRow->count ?? 0))->toBe(2);
    expect((int) ($stackRow->score_bucket ?? -1))->toBe(7);
    expect($stackRow->tenant_id ?? null)->toBe('tenant-a');

    // flushNow() writes immediately (Essentials bucket 0.9 triggers essentials_tier_note=true when only 1/3/7/9 exist).
    $oldResult = new BotDetectionResult(
        decision: BotDecision::Allow,
        verdicts: [BotVerdict::pass('recaptcha', 'recaptcha', score: 0.91, action: 'contact_submit')],
        strategy: BotStrategy::AnyFails,
        endpoint: 'submit',
        aggregateScore: 0.91,
    );
    $recorder->flushNow($oldResult, $ctx, $now->subDays(45));

    $exitCode = Artisan::call('form-builder:bot-stats', [
        'form' => 'contact-form',
        '--since' => '24h',
        '--action' => 'contact_submit',
        '--json' => true,
    ]);
    expect($exitCode)->toBe(0);
    /** @var array<string, mixed> $json */
    $json = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($json['decisions']['allow'] ?? null)->toBe(2);
    expect($json['histogram'][7] ?? null)->toBe(2);
    expect($json['essentials_tier_note'] ?? null)->toBeTrue();

    // Invalid --since returns exit code 1.
    expect(Artisan::call('form-builder:bot-stats', ['--since' => 'invalid']))->toBe(1);

    // Prune older than 30 days removes the 45-day-old bucket and retains today's bucket.
    expect(Artisan::call('form-builder:prune-bot-stats', ['--days' => 30]))->toBe(0);
    expect(DB::table(BotStatsRecorder::DEFAULT_TABLE)->count())->toBe(2);
    expect(Artisan::call('form-builder:prune-bot-stats', ['--days' => -1]))->toBe(1);
});

it('probes remote detectors via form-builder:check-bot-detection command', function (): void {
    config()->set('app.url', 'https://app.example.test');
    config()->set('form-builder.bot_detection.detectors', [
        'honeypot' => ['driver' => 'honeypot'],
        'recaptcha' => [
            'driver' => 'recaptcha',
            'version' => 'v3',
            'site_key' => 'rc_probe_site',
            'secret_key' => 'rc_probe_secret',
        ],
    ]);

    Http::fake([
        'https://www.google.com/recaptcha/api/siteverify' => Http::sequence()
            ->push([
                'success' => false,
                'error-codes' => ['invalid-input-response'],
            ], 200)
            ->push([
                'success' => false,
                'error-codes' => ['invalid-input-secret'],
            ], 200)
            ->push('down', 500),
    ]);

    // Local detector reports success without HTTP calls.
    $this->app->forgetScopedInstances();
    expect(Artisan::call('form-builder:check-bot-detection', ['detector' => 'honeypot']))->toBe(0);
    Http::assertSentCount(0);

    // Provider rejecting dummy probe token means credentials are valid -> exit 0.
    $this->app->forgetScopedInstances();
    expect(Artisan::call('form-builder:check-bot-detection', ['detector' => 'recaptcha']))->toBe(0);

    // Provider reporting invalid-input-secret (Misconfigured) -> exit 1.
    $this->app->forgetScopedInstances();
    expect(Artisan::call('form-builder:check-bot-detection', ['detector' => 'recaptcha']))->toBe(1);

    // Provider returning 500 (Unavailable) -> exit 1.
    $this->app->forgetScopedInstances();
    expect(Artisan::call('form-builder:check-bot-detection', ['detector' => 'recaptcha']))->toBe(1);

    Http::assertSentCount(3);

    // Unknown detector -> exit 1.
    expect(Artisan::call('form-builder:check-bot-detection', ['detector' => 'does_not_exist']))->toBe(1);
});

it('dispatches BotVerdictRecorded, BotDetected, BotChallengeIssued, and BotDetectionDegraded with HKDF ipHash and zero PII or raw tokens', function (): void {
    /** @var list<BotVerdictRecorded> $verdictEvents */
    $verdictEvents = [];
    /** @var list<BotDetected> $detectedEvents */
    $detectedEvents = [];
    /** @var list<BotChallengeIssued> $challengeEvents */
    $challengeEvents = [];
    /** @var list<BotDetectionDegraded> $degradedEvents */
    $degradedEvents = [];

    Event::listen(BotVerdictRecorded::class, static function (BotVerdictRecorded $e) use (&$verdictEvents): void {
        $verdictEvents[] = $e;
    });
    Event::listen(BotDetected::class, static function (BotDetected $e) use (&$detectedEvents): void {
        $detectedEvents[] = $e;
    });
    Event::listen(BotChallengeIssued::class, static function (BotChallengeIssued $e) use (&$challengeEvents): void {
        $challengeEvents[] = $e;
    });
    Event::listen(BotDetectionDegraded::class, static function (BotDetectionDegraded $e) use (&$degradedEvents): void {
        $degradedEvents[] = $e;
    });

    $rawIp = '203.0.113.99';
    $rawToken = 'raw_sensitive_bot_token_xyz_123';
    $user = TestUser::query()->create(['name' => 'Alice Private', 'email' => 'alice-private@example.test']);
    $expectedHash = substr(hash_hmac('sha256', $rawIp, KeyDerivation::deriveKey(KeyDerivation::INFO_IP_HASH)), 0, 32);

    expect(BotDetectionGuard::hashIp($rawIp))->toBe($expectedHash);
    expect($expectedHash)->not->toBe($rawIp);
    expect($expectedHash)->not->toBe(substr(hash('sha256', $rawIp), 0, 32));
    expect($expectedHash)->not->toBe(substr(hash_hmac('sha256', $rawIp, (string) config('app.key')), 0, 32));

    $this->app->forgetScopedInstances();
    $guard = $this->app->make(BotDetectionGuard::class);
    $fake = $guard->manager()->fake();

    $makeReq = static fn (): Request => Request::create(
        '/events-form',
        'POST',
        [BotDetectionGuard::RESERVED_INPUT_KEY => ['v' => 1, 'detectors' => ['det' => ['token' => $rawToken]]]],
        [],
        [],
        ['REMOTE_ADDR' => $rawIp],
    );

    // 1. Block -> BotVerdictRecorded + BotDetected.
    $fake->fail('det', 'det.blocked', hard: true);
    $guard->verify($makeReq(), BotDetectionStack::make()->use('det'), 'events-form', BotClearanceTestForm::class, 'submit', 'fp_ev_1', user: $user);

    // 2. Challenge -> BotVerdictRecorded + BotChallengeIssued.
    $fake->challenge('det', 0.35, 'det.low_score');
    $guard->verify($makeReq(), BotDetectionStack::make()->use('det')->stepUp('step_up'), 'events-form', BotClearanceTestForm::class, 'submit', 'fp_ev_2', user: $user);

    // 3. Remote detector transient failure with failMode('open') trips breaker and emits Unavailable + CircuitOpen degradations.
    $rcSecret = 'rc_event_secret_must_never_leak';
    config()->set('form-builder.bot_detection.circuit_breaker', ['enabled' => true, 'failures' => 1, 'window_seconds' => 60, 'cooldown_seconds' => 30]);
    config()->set('form-builder.bot_detection.detectors.ev_remote', [
        'driver' => 'recaptcha',
        'version' => 'v3',
        'site_key' => 'rc_ev_site',
        'secret_key' => $rcSecret,
    ]);
    Http::fake([
        'https://www.google.com/recaptcha/api/siteverify' => Http::response('boom', 500),
    ]);
    $guard->manager()->clearFake();
    $remoteReq = Request::create(
        '/events-form',
        'POST',
        [BotDetectionGuard::RESERVED_INPUT_KEY => ['v' => 1, 'detectors' => ['ev_remote' => ['token' => $rawToken]]]],
        [],
        [],
        ['REMOTE_ADDR' => $rawIp],
    );
    $guard->verify($remoteReq, BotDetectionStack::make()->use('ev_remote')->failMode(BotFailMode::Open), 'events-form', BotClearanceTestForm::class, 'submit', 'fp_ev_3', user: $user);

    expect($verdictEvents)->toHaveCount(3);
    expect($detectedEvents)->toHaveCount(1);
    expect($challengeEvents)->toHaveCount(1);
    expect($degradedEvents)->toHaveCount(2);
    expect($degradedEvents[0]->kind)->toBe(BotErrorKind::Unavailable);
    expect($degradedEvents[0]->appliedMode)->toBe(BotFailMode::Open);
    expect($degradedEvents[1]->kind)->toBe(BotErrorKind::CircuitOpen);
    expect($degradedEvents[1]->appliedMode)->toBe(BotFailMode::Open);

    $forbiddenValues = [$rawIp, $rawToken, $rcSecret, 'alice-private@example.test', 'Alice Private', (string) config('app.key')];
    $allPayloads = [
        ...array_map(static fn (BotVerdictRecorded $e): array => $e->toArray(), $verdictEvents),
        ...array_map(static fn (BotDetected $e): array => $e->toArray(), $detectedEvents),
        ...array_map(static fn (BotChallengeIssued $e): array => $e->toArray(), $challengeEvents),
        ...array_map(static fn (BotDetectionDegraded $e): array => $e->toArray(), $degradedEvents),
    ];

    foreach ($allPayloads as $payload) {
        $serialized = json_encode($payload, JSON_THROW_ON_ERROR);
        foreach ($forbiddenValues as $forbidden) {
            expect($serialized)->not->toContain($forbidden);
        }
        if (array_key_exists('ip_hash', $payload)) {
            expect($payload['ip_hash'])->toBe($expectedHash);
        }
    }
});

it('preserves deprecated SpamManager, SpamDriverContract, SpamGuard, and spamProtection() backwards compatibility', function (): void {
    expect((new ReflectionClass(SpamManager::class))->getDocComment())->toContain('@deprecated');
    expect((new ReflectionClass(SpamDriverContract::class))->getDocComment())->toContain('@deprecated');
    expect((new ReflectionClass(SpamGuard::class))->getDocComment())->toContain('@deprecated');
    expect((new ReflectionMethod(FormConfig::class, 'spamProtection'))->getDocComment())->toContain('@deprecated');

    $manager = $this->app->make(SpamManager::class);
    expect($manager->driver('null'))->toBeInstanceOf(NullSpamDriver::class);
    expect($manager->driver('honeypot'))->toBeInstanceOf(HoneypotSpamDriver::class);
    expect($manager->driver('turnstile'))->toBeInstanceOf(TurnstileSpamDriver::class);
    expect($manager->driver('hcaptcha'))->toBeInstanceOf(HcaptchaSpamDriver::class);
    expect($manager->driver('recaptcha'))->toBeInstanceOf(RecaptchaSpamDriver::class);

    $start = CarbonImmutable::parse('2026-12-22 12:00:00 UTC');
    Carbon::setTestNow($start);
    CarbonImmutable::setTestNow($start);

    BotLegacySpamCompatForm::$handleCalls = 0;
    $user = TestUser::query()->create(['name' => 'Legacy User', 'email' => 'bot-legacy@test.local']);
    $props = BotLegacySpamCompatForm::make()->toInertiaProps(botStepUpUserRequest($user, '/bot-legacy-spam-compat'));

    expect($props['spam']['drivers'])->toBe(['honeypot']);
    $hpToken = (string) $props['spam']['honeypot']['token'];

    Carbon::setTestNow($start->addSeconds(2));
    CarbonImmutable::setTestNow($start->addSeconds(2));

    // Filled decoy is rejected by legacy SpamGuard.
    $badReq = Request::create('/bot-legacy-spam-compat', 'POST', [
        'name' => 'Ada',
        '_fb_hp_website' => 'https://bot.example',
        '_fb_hp_token' => $hpToken,
    ]);
    $badReq->headers->set('X-Form-Context-Token', (string) $props['contextToken']);
    $badReq->setUserResolver(static fn (): TestUser => $user);

    expect(static fn () => BotLegacySpamCompatForm::make()->submit($badReq))
        ->toThrow(FormValidationException::class);
    expect(BotLegacySpamCompatForm::$handleCalls)->toBe(0);

    // Clean legacy submission succeeds.
    $okReq = Request::create('/bot-legacy-spam-compat', 'POST', [
        'name' => 'Ada',
        '_fb_hp_website' => '',
        '_fb_hp_token' => $hpToken,
    ]);
    $okReq->headers->set('X-Form-Context-Token', (string) $props['contextToken']);
    $okReq->headers->set('Accept', 'application/json');
    $okReq->setUserResolver(static fn (): TestUser => $user);

    $okResp = BotLegacySpamCompatForm::make()->submit($okReq);
    expect($okResp)->toBeInstanceOf(JsonResponse::class);
    expect($okResp->getStatusCode())->toBe(200);
    expect(BotLegacySpamCompatForm::$handleCalls)->toBe(1);
});

it('isolates scoped bot managers, clearance tokens, stats buckets, and distinct detector breakers across tenants on an Octane worker', function (): void {
    config()->set('form-builder.bot_detection.telemetry.stats', true);
    config()->set('form-builder.bot_detection.circuit_breaker', [
        'enabled' => true,
        'failures' => 1,
        'window_seconds' => 60,
        'cooldown_seconds' => 30,
    ]);

    // Request 1: Tenant A.
    $this->app->forgetScopedInstances();
    $managerA = $this->app->make(BotDetectionManager::class);
    $fakeA = $managerA->fake();
    $fakeA->pass('det_a', 0.9);
    $recorderA = $this->app->make(BotStatsRecorder::class);
    $breakerA = $this->app->make(BotCircuitBreaker::class);
    $breakerA->recordFailure('det_tenant_a');

    $clearanceA = BotClearanceToken::issue('iso-form', 'tenant-a', 'fp_iso', ['drafts']);
    $recorderA->flushNow(
        new BotDetectionResult(
            decision: BotDecision::Allow,
            verdicts: [BotVerdict::pass('det_a', 'fake', score: 0.9)],
            strategy: BotStrategy::AnyFails,
            endpoint: 'submit',
            aggregateScore: 0.9,
        ),
        botStepUpContext('iso-form', tenantId: 'tenant-a'),
    );

    // Simulate Octane worker request boundary -> Tenant B.
    $this->app->forgetScopedInstances();
    $managerB = $this->app->make(BotDetectionManager::class);
    expect($managerB)->not->toBe($managerA);
    expect($managerB->isFaking())->toBeFalse();

    $breakerB = $this->app->make(BotCircuitBreaker::class);
    expect($breakerB->isOpen('det_tenant_b'))->toBeFalse();

    // Clearance token issued for tenant-a must be rejected for tenant-b and null tenant.
    $tenantErr = null;
    try {
        BotClearanceToken::verify($clearanceA['token'], 'iso-form', 'tenant-b', 'fp_iso', 'drafts');
    } catch (BotClearanceRequiredException $exception) {
        $tenantErr = $exception;
    }
    expect($tenantErr?->toArray()['details']['reason'] ?? null)->toBe('tenant_mismatch');

    $nullTenantErr = null;
    try {
        BotClearanceToken::verify($clearanceA['token'], 'iso-form', null, 'fp_iso', 'drafts');
    } catch (BotClearanceRequiredException $exception) {
        $nullTenantErr = $exception;
    }
    expect($nullTenantErr?->toArray()['details']['reason'] ?? null)->toBe('tenant_mismatch');

    // Stats rows are isolated per tenant_id with distinct bucket_key values.
    $recorderB = $this->app->make(BotStatsRecorder::class);
    $recorderB->flushNow(
        new BotDetectionResult(
            decision: BotDecision::Block,
            verdicts: [BotVerdict::fail('det_b', 'fake', 'fake.fail', hard: true, score: 0.1)],
            strategy: BotStrategy::AnyFails,
            endpoint: 'submit',
            aggregateScore: 0.1,
        ),
        botStepUpContext('iso-form', tenantId: 'tenant-b'),
    );

    $rowsA = DB::table(BotStatsRecorder::DEFAULT_TABLE)->where('tenant_id', 'tenant-a')->where('detector', BotStatsRecorder::STACK_DETECTOR)->get();
    $rowsB = DB::table(BotStatsRecorder::DEFAULT_TABLE)->where('tenant_id', 'tenant-b')->where('detector', BotStatsRecorder::STACK_DETECTOR)->get();
    expect($rowsA)->toHaveCount(1);
    expect($rowsB)->toHaveCount(1);
    expect($rowsA[0]->bucket_key)->not->toBe($rowsB[0]->bucket_key);
    expect($rowsA[0]->decision)->toBe('allow');
    expect($rowsB[0]->decision)->toBe('block');
});

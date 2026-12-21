<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Drivers\Spam\HcaptchaSpamDriver;
use Eidos\Forms\Drivers\Spam\HoneypotSpamDriver;
use Eidos\Forms\Drivers\Spam\NullSpamDriver;
use Eidos\Forms\Drivers\Spam\RecaptchaSpamDriver;
use Eidos\Forms\Drivers\Spam\SpamManager;
use Eidos\Forms\Drivers\Spam\TurnstileSpamDriver;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\Config\SpamConfig;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Security\SpamGuard;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

final class SpamTestHoneypotForm extends AbstractForm
{
    /** @var array<string, mixed>|null */
    public static ?array $capturedData = null;

    public static int $handleCalls = 0;

    public function id(): string
    {
        return 'spam-test-honeypot';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/spam-test-honeypot', 'POST')
            ->spamProtection(['honeypot', 'turnstile'], overrides: [
                'field_name' => '_custom_hp_trap',
                'token_field' => '_custom_hp_sig',
                'min_fill_seconds' => 2,
                'max_age_seconds' => 300,
                'site_key' => 'cf_public_site_key',
                'secret_key' => 'cf_inline_secret_must_never_leak',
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
        /** @var array<string, mixed> $payload */
        $payload = is_array($data) ? $data : [];
        self::$capturedData = $payload;

        return $payload;
    }
}

final class SpamTestTurnstileForm extends AbstractForm
{
    public static ?string $failureMode = null;

    public static int $handleCalls = 0;

    public function id(): string
    {
        return 'spam-test-turnstile';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/spam-test-turnstile', 'POST')
            ->spamProtection('turnstile', self::$failureMode);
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

function spamTestRequestFor(TestUser $user, string $sessionId = 'sess_spam_test'): Request
{
    $request = Request::create('/spam-form', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), $sessionId);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

it('passes honeypot verification on clean submission at and after min_fill_seconds', function (): void {
    $start = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    Carbon::setTestNow($start);
    CarbonImmutable::setTestNow($start);

    $driver = new HoneypotSpamDriver([
        'min_fill_seconds' => 2,
        'max_age_seconds' => 300,
    ]);
    $client = $driver->clientPayload('contact-form');

    expect($client)->toHaveKeys(['fieldName', 'tokenField', 'token']);
    expect($client['fieldName'])->toBe('_fb_hp_website');
    expect($client['tokenField'])->toBe('_fb_hp_token');

    // Exact lower boundary (2s) passes; whitespace-only decoy is treated as empty.
    $this->travel(2)->seconds();
    $atMin = Request::create('/contact', 'POST', [
        '_fb_hp_website' => '   ',
        '_fb_hp_token' => $client['token'],
    ]);
    expect($driver->verify($atMin, ['form_key' => 'contact-form'])->passed)->toBeTrue();

    // Well after min_fill_seconds and at exact upper boundary (300s) passes with a fresh token.
    Carbon::setTestNow($start->addSeconds(300));
    CarbonImmutable::setTestNow($start->addSeconds(300));
    $freshAtMax = $driver->clientPayload('contact-form');
    Carbon::setTestNow($start->addSeconds(600));
    CarbonImmutable::setTestNow($start->addSeconds(600));
    $atMax = Request::create('/contact', 'POST', [
        '_fb_hp_website' => '',
        '_fb_hp_token' => $freshAtMax['token'],
    ]);
    expect($driver->verify($atMax, ['form_key' => 'contact-form'])->passed)->toBeTrue();

    // Replaying the exact same honeypot token nonce is rejected.
    $replayed = $driver->verify($atMax, ['form_key' => 'contact-form']);
    expect($replayed->passed)->toBeFalse();
    expect($replayed->reasonCode)->toBe('honeypot_token_replayed');
});

it('rejects honeypot on filled decoy, missing token, tampered token, too-fast submit, expired token, and mismatched formKey', function (): void {
    $start = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    Carbon::setTestNow($start);
    CarbonImmutable::setTestNow($start);

    $driver = new HoneypotSpamDriver([
        'min_fill_seconds' => 3,
        'max_age_seconds' => 120,
    ]);
    $token = $driver->clientPayload('contact-form')['token'];

    // Too fast (0s and min - 1s).
    $tooFastZero = Request::create('/contact', 'POST', ['_fb_hp_token' => $token]);
    $resZero = $driver->verify($tooFastZero, ['form_key' => 'contact-form']);
    expect($resZero->passed)->toBeFalse();
    expect($resZero->reasonCode)->toBe('honeypot_too_fast');
    expect($resZero->message)->toBe('Spam verification failed. Please try again.');

    Carbon::setTestNow($start->addSeconds(2));
    CarbonImmutable::setTestNow($start->addSeconds(2));
    $resAlmost = $driver->verify($tooFastZero, ['form_key' => 'contact-form']);
    expect($resAlmost->passed)->toBeFalse();
    expect($resAlmost->reasonCode)->toBe('honeypot_too_fast');

    // Negative elapsed time (future token issuedAt relative to current clock).
    Carbon::setTestNow($start->subSeconds(10));
    CarbonImmutable::setTestNow($start->subSeconds(10));
    expect($driver->verify($tooFastZero, ['form_key' => 'contact-form'])->reasonCode)->toBe('honeypot_too_fast');

    // Valid elapsed time for subsequent checks.
    Carbon::setTestNow($start->addSeconds(10));
    CarbonImmutable::setTestNow($start->addSeconds(10));

    // Filled decoy (string and array).
    $filledString = Request::create('/contact', 'POST', [
        '_fb_hp_website' => 'https://bot.example',
        '_fb_hp_token' => $token,
    ]);
    $resFilled = $driver->verify($filledString, ['form_key' => 'contact-form']);
    expect($resFilled->passed)->toBeFalse();
    expect($resFilled->reasonCode)->toBe('honeypot_filled');

    $filledArray = Request::create('/contact', 'POST', [
        '_fb_hp_website' => ['trap'],
        '_fb_hp_token' => $token,
    ]);
    expect($driver->verify($filledArray, ['form_key' => 'contact-form'])->reasonCode)->toBe('honeypot_filled');

    // Missing token.
    $missing = Request::create('/contact', 'POST', []);
    expect($driver->verify($missing, ['form_key' => 'contact-form'])->reasonCode)->toBe('honeypot_token_missing');

    // Tampered HMAC signature and malformed token formats.
    [$encoded, $signature] = explode('.', $token, 2);
    $tamperedSig = $encoded.'.'.($signature[0] === 'a' ? 'b' : 'a').substr($signature, 1);
    $tamperedReq = Request::create('/contact', 'POST', ['_fb_hp_token' => $tamperedSig]);
    expect($driver->verify($tamperedReq, ['form_key' => 'contact-form'])->reasonCode)->toBe('honeypot_token_invalid');

    $noDotReq = Request::create('/contact', 'POST', ['_fb_hp_token' => 'not-a-signed-token']);
    expect($driver->verify($noDotReq, ['form_key' => 'contact-form'])->reasonCode)->toBe('honeypot_token_invalid');

    $tamperedPayload = base64_encode('{"t":1,"n":"x","f":"contact-form"}').'.'.$signature;
    $tamperedPayloadReq = Request::create('/contact', 'POST', ['_fb_hp_token' => $tamperedPayload]);
    expect($driver->verify($tamperedPayloadReq, ['form_key' => 'contact-form'])->reasonCode)->toBe('honeypot_token_invalid');

    // Mismatched formKey.
    $mismatchReq = Request::create('/other', 'POST', ['_fb_hp_token' => $token]);
    expect($driver->verify($mismatchReq, ['form_key' => 'other-form'])->reasonCode)->toBe('honeypot_form_mismatch');

    // Expired token (> max_age_seconds).
    Carbon::setTestNow($start->addSeconds(121));
    CarbonImmutable::setTestNow($start->addSeconds(121));
    $expiredReq = Request::create('/contact', 'POST', ['_fb_hp_token' => $token]);
    expect($driver->verify($expiredReq, ['form_key' => 'contact-form'])->reasonCode)->toBe('honeypot_token_expired');

    // Missing signing key returns safe spam_not_configured failure.
    $unconfigured = new HoneypotSpamDriver(signingKey: '');
    $unconfRes = $unconfigured->verify($expiredReq, ['form_key' => 'contact-form']);
    expect($unconfRes->passed)->toBeFalse();
    expect($unconfRes->reasonCode)->toBe('spam_not_configured');
});

it('verifies Turnstile pass and reject responses via Http::fake()', function (): void {
    $secret = 'ts_secret_do_not_leak';
    $driver = new TurnstileSpamDriver([
        'site_key' => 'ts_site_key',
        'secret_key' => $secret,
    ]);

    Http::fake([
        'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::sequence()
            ->push(['success' => true], 200)
            ->push(['success' => false, 'error-codes' => ['invalid-input-response']], 200)
            ->push(['success' => true], 200),
    ]);

    $passReq = Request::create('/submit', 'POST', ['cf-turnstile-response' => 'ts_token_ok']);
    $pass = $driver->verify($passReq);
    expect($pass->passed)->toBeTrue();
    expect($pass->driver)->toBe('turnstile');

    $rejectReq = Request::create('/submit', 'POST', ['cf-turnstile-response' => 'ts_token_bad']);
    $reject = $driver->verify($rejectReq);
    expect($reject->passed)->toBeFalse();
    expect($reject->reasonCode)->toBe('spam_verification_failed');
    expect((string) $reject->message)->not->toContain($secret);

    // Supports _spam_token fallback.
    $fallbackReq = Request::create('/submit', 'POST', ['_spam_token' => 'ts_fallback_tok']);
    expect($driver->verify($fallbackReq)->passed)->toBeTrue();

    Http::assertSent(static function (HttpClientRequest $req) use ($secret): bool {
        return $req->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
            && $req['secret'] === $secret
            && $req['response'] === 'ts_token_ok';
    });

    // Missing token fails before making any HTTP request.
    $missing = $driver->verify(Request::create('/submit', 'POST', []));
    expect($missing->passed)->toBeFalse();
    expect($missing->reasonCode)->toBe('spam_token_missing');
});

it('verifies hCaptcha pass and reject responses via Http::fake()', function (): void {
    $secret = 'hc_secret_do_not_leak';
    $driver = new HcaptchaSpamDriver([
        'site_key' => 'hc_site_key',
        'secret_key' => $secret,
    ]);

    Http::fake([
        'https://api.hcaptcha.com/siteverify' => Http::sequence()
            ->push(['success' => true], 200)
            ->push(['success' => false], 200),
    ]);

    $pass = $driver->verify(Request::create('/submit', 'POST', ['h-captcha-response' => 'hc_ok']));
    expect($pass->passed)->toBeTrue();
    expect($pass->driver)->toBe('hcaptcha');

    $reject = $driver->verify(Request::create('/submit', 'POST', ['h-captcha-response' => 'hc_bad']));
    expect($reject->passed)->toBeFalse();
    expect($reject->reasonCode)->toBe('spam_verification_failed');
    expect((string) $reject->message)->not->toContain($secret);
});

it('verifies reCAPTCHA v2 and v3 min_score threshold via Http::fake()', function (): void {
    $secret = 'rc_secret_do_not_leak';

    Http::fake([
        'https://www.google.com/recaptcha/api/siteverify' => Http::sequence()
            ->push(['success' => true, 'score' => 0.1], 200) // v2 ignores low score
            ->push(['success' => false], 200) // v2 rejected
            ->push(['success' => true, 'score' => 0.8], 200) // v3 pass
            ->push(['success' => true, 'score' => 0.5], 200) // v3 exact boundary pass
            ->push(['success' => true, 'score' => 0.49], 200), // v3 below threshold fail
    ]);

    $v2 = new RecaptchaSpamDriver([
        'site_key' => 'rc_site',
        'secret_key' => $secret,
        'version' => 'v2',
    ]);
    expect($v2->verify(Request::create('/s', 'POST', ['g-recaptcha-response' => 't1']))->passed)->toBeTrue();
    expect($v2->verify(Request::create('/s', 'POST', ['g-recaptcha-response' => 't2']))->reasonCode)->toBe('spam_verification_failed');

    $v3 = new RecaptchaSpamDriver([
        'site_key' => 'rc_site',
        'secret_key' => $secret,
        'version' => 'v3',
        'min_score' => 0.5,
    ]);
    $high = $v3->verify(Request::create('/s', 'POST', ['g-recaptcha-response' => 't3']));
    expect($high->passed)->toBeTrue();
    expect($high->score)->toBe(0.8);

    $exact = $v3->verify(Request::create('/s', 'POST', ['g-recaptcha-response' => 't4']));
    expect($exact->passed)->toBeTrue();
    expect($exact->score)->toBe(0.5);

    $low = $v3->verify(Request::create('/s', 'POST', ['g-recaptcha-response' => 't5']));
    expect($low->passed)->toBeFalse();
    expect($low->reasonCode)->toBe('spam_score_too_low');
    expect($low->score)->toBe(0.49);
    expect((string) $low->message)->not->toContain($secret);
});

it('handles timeout and HTTP 500 errors with fail_closed vs fail_open without leaking secrets', function (string $provider, string $endpoint, string $tokenField, string $errorKind): void {
    Log::spy();

    $secret = "super_secret_{$provider}_key_999";
    config()->set("form-builder.spam.{$provider}.site_key", "pub_{$provider}");
    config()->set("form-builder.spam.{$provider}.secret_key", $secret);
    config()->set("form-builder.spam.{$provider}.endpoint", $endpoint);

    Http::fake([
        $endpoint => static function () use ($errorKind) {
            if ($errorKind === 'timeout') {
                throw new ConnectionException('Timed out contacting verification service');
            }

            return Http::response('internal server error', 500);
        },
    ]);

    $request = Request::create('/submit', 'POST', [$tokenField => 'tok_123']);
    $manager = $this->app->make(SpamManager::class);
    $guard = new SpamGuard($manager);

    // Default fail_closed rejects with safe FormValidationException on _spam and no secret leaked.
    $caught = null;
    try {
        $guard->verify($request, 'contact-form', [$provider], ['failure_mode' => 'fail_closed'], asJsonResponse: true);
    } catch (FormValidationException $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(FormValidationException::class);
    expect($caught?->errors())->toHaveKey('_spam');
    expect($caught?->errors()['_spam'][0] ?? '')->toBe('The spam verification check could not be completed. Please try again.');
    expect(json_encode($caught?->errors(), JSON_THROW_ON_ERROR))->not->toContain($secret);

    // fail_open allows request and logs a redacted warning.
    $guard->verify($request, 'contact-form', [$provider], ['failure_mode' => 'fail_open']);

    Log::shouldHaveReceived('warning')->withArgs(static function (string $message, array $context = []) use ($provider, $secret): bool {
        $serialized = json_encode([$message, $context], JSON_THROW_ON_ERROR);

        return ($context['driver'] ?? null) === $provider
            && ! str_contains($serialized, $secret);
    })->twice();
})->with([
    'turnstile timeout' => ['turnstile', 'https://challenges.cloudflare.com/turnstile/v0/siteverify', 'cf-turnstile-response', 'timeout'],
    'turnstile 500' => ['turnstile', 'https://challenges.cloudflare.com/turnstile/v0/siteverify', 'cf-turnstile-response', '500'],
    'hcaptcha timeout' => ['hcaptcha', 'https://api.hcaptcha.com/siteverify', 'h-captcha-response', 'timeout'],
    'hcaptcha 500' => ['hcaptcha', 'https://api.hcaptcha.com/siteverify', 'h-captcha-response', '500'],
    'recaptcha timeout' => ['recaptcha', 'https://www.google.com/recaptcha/api/siteverify', 'g-recaptcha-response', 'timeout'],
    'recaptcha 500' => ['recaptcha', 'https://www.google.com/recaptcha/api/siteverify', 'g-recaptcha-response', '500'],
]);

it('returns HTTP 422 on _spam with safe message and no secret leak on fail_closed form submit, and passes on fail_open', function (): void {
    Log::spy();

    $secret = 'cf_submit_secret_must_never_leak';
    config()->set('form-builder.spam.turnstile.site_key', 'cf_submit_site');
    config()->set('form-builder.spam.turnstile.secret_key', $secret);

    Http::fake([
        'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response('boom', 500),
    ]);

    Route::post('/__test-spam-submit', static fn (Request $request) => SpamTestTurnstileForm::make()->submit($request));
    FormBuilder::register(SpamTestTurnstileForm::class);

    $user = TestUser::query()->create(['name' => 'Spam User', 'email' => 'spam-user@test.local']);

    // fail_closed (default).
    SpamTestTurnstileForm::$failureMode = null;
    SpamTestTurnstileForm::$handleCalls = 0;
    $closedToken = SpamTestTurnstileForm::make()->toInertiaProps(spamTestRequestFor($user))['contextToken'];

    $closedResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $closedToken)
        ->postJson('/__test-spam-submit', [
            'name' => 'Ada',
            'cf-turnstile-response' => 'tok_abc',
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['_spam']]);

    expect($closedResp->json('errors._spam.0'))->toBe('The spam verification check could not be completed. Please try again.');
    expect($closedResp->getContent())->not->toContain($secret);
    expect(SpamTestTurnstileForm::$handleCalls)->toBe(0);

    // fail_open.
    SpamTestTurnstileForm::$failureMode = 'fail_open';
    $openToken = SpamTestTurnstileForm::make()->toInertiaProps(spamTestRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $openToken)
        ->postJson('/__test-spam-submit', [
            'name' => 'Ada',
            'cf-turnstile-response' => 'tok_abc',
        ])
        ->assertOk();

    expect(SpamTestTurnstileForm::$handleCalls)->toBe(1);
    Log::shouldHaveReceived('warning')->withArgs(static function (string $message, array $context = []) use ($secret): bool {
        return ($context['driver'] ?? null) === 'turnstile'
            && ($context['failure_mode'] ?? null) === 'fail_open'
            && ! str_contains(json_encode([$message, $context], JSON_THROW_ON_ERROR), $secret);
    })->once();
});

it('skips spam verification on Precognition validation requests', function (): void {
    config()->set('form-builder.spam.turnstile.site_key', 'cf_prec_site');
    config()->set('form-builder.spam.turnstile.secret_key', 'cf_prec_secret');

    Http::fake([
        '*' => static function (): never {
            throw new ConnectionException('Must not be called during Precognition');
        },
    ]);

    SpamTestTurnstileForm::$failureMode = 'fail_closed';
    SpamTestTurnstileForm::$handleCalls = 0;
    FormBuilder::register(SpamTestTurnstileForm::class);

    $user = TestUser::query()->create(['name' => 'Prec Spam', 'email' => 'prec-spam@test.local']);
    $token = SpamTestTurnstileForm::make()->toInertiaProps(spamTestRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeaders([
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'name',
            'X-Form-Context-Token' => $token,
        ])
        ->postJson('/_form-builder/spam-test-turnstile/validate', [
            'name' => 'Valid Name',
            '_fb_hp_website' => 'https://bot-ignored-on-precognition.example',
        ])
        ->assertNoContent()
        ->assertHeader('Precognition-Success', 'true');

    // Direct SpamGuard call with isPrecognition: true is also a no-op.
    $guard = new SpamGuard($this->app->make(SpamManager::class));
    $guard->verify(
        request: Request::create('/x', 'POST', []),
        formKey: 'spam-test-turnstile',
        drivers: ['turnstile'],
        isPrecognition: true,
    );

    // AbstractForm::submit() with Precognition header MUST still enforce spam verification.
    Route::post('/__test-spam-prec-submit', static fn (Request $request) => SpamTestTurnstileForm::make()->submit($request));
    $this->actingAs($user)
        ->withHeaders([
            'Precognition' => 'true',
            'X-Form-Context-Token' => $token,
        ])
        ->postJson('/__test-spam-prec-submit', [
            'name' => 'Valid Name',
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['_spam']]);

    expect(SpamTestTurnstileForm::$handleCalls)->toBe(0);
    Http::assertNothingSent();
});

it('never leaks secret_key into serialized FormSchema.spam and strips spam transport fields from domain payloads and JSON Schema', function (): void {
    $start = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    Carbon::setTestNow($start);
    CarbonImmutable::setTestNow($start);

    $configSecret = 'cf_config_secret_never_serialize';
    config()->set('form-builder.spam.turnstile.site_key', 'cf_public_site_key');
    config()->set('form-builder.spam.turnstile.secret_key', $configSecret);

    Http::fake([
        'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response(['success' => true], 200),
    ]);

    SpamTestHoneypotForm::$capturedData = null;
    SpamTestHoneypotForm::$handleCalls = 0;

    $user = TestUser::query()->create(['name' => 'Schema Spam', 'email' => 'schema-spam@test.local']);
    $form = SpamTestHoneypotForm::make();
    $props = $form->toInertiaProps(spamTestRequestFor($user));

    expect($props['spam'])->toBeArray();
    expect($props['spam']['drivers'])->toBe(['honeypot', 'turnstile']);
    expect($props['spam']['honeypot']['fieldName'])->toBe('_custom_hp_trap');
    expect($props['spam']['honeypot']['tokenField'])->toBe('_custom_hp_sig');
    expect($props['spam']['honeypot']['token'])->toBeString()->not->toBe('');
    expect($props['spam']['captcha'])->toBe([
        'provider' => 'turnstile',
        'siteKey' => 'cf_public_site_key',
    ]);

    $serializedJson = json_encode($props, JSON_THROW_ON_ERROR);
    expect($serializedJson)->not->toContain('cf_inline_secret_must_never_leak');
    expect($serializedJson)->not->toContain($configSecret);
    expect($serializedJson)->not->toContain('secret_key');
    expect($serializedJson)->not->toContain('secretKey');
    expect($serializedJson)->not->toContain((string) config('app.key'));

    // Submit after min_fill_seconds carrying all spam transport keys.
    Carbon::setTestNow($start->addSeconds(5));
    CarbonImmutable::setTestNow($start->addSeconds(5));

    $submitReq = Request::create('/spam-test-honeypot', 'POST', [
        'name' => 'Ada Lovelace',
        '_custom_hp_trap' => '',
        '_custom_hp_sig' => $props['spam']['honeypot']['token'],
        '_fb_hp_website' => '',
        '_fb_hp_token' => 'unused',
        '_spam_token' => 'unused',
        'cf-turnstile-response' => 'cf_ok_token',
        'h-captcha-response' => 'unused',
        'g-recaptcha-response' => 'unused',
    ]);
    $submitReq->headers->set('X-Form-Context-Token', $props['contextToken']);
    $submitReq->setUserResolver(static fn (): TestUser => $user);

    $form->submit($submitReq);

    expect(SpamTestHoneypotForm::$handleCalls)->toBe(1);
    expect(SpamTestHoneypotForm::$capturedData)->toBe(['name' => 'Ada Lovelace']);

    // JSON Schema omits every spam transport field.
    $jsonSchema = $form->toJsonSchema();
    $properties = $jsonSchema['properties'] ?? [];
    expect($properties)->toHaveKey('name');
    foreach ([
        '_custom_hp_trap',
        '_custom_hp_sig',
        '_fb_hp_website',
        '_fb_hp_token',
        '_spam_token',
        'cf-turnstile-response',
        'h-captcha-response',
        'g-recaptcha-response',
    ] as $transportKey) {
        expect($properties)->not->toHaveKey($transportKey);
    }
});

it('treats NullSpamDriver as a pass-through and validates SpamConfig failure modes', function (): void {
    $nullDriver = new NullSpamDriver;
    expect($nullDriver->name())->toBe('null');
    expect($nullDriver->verify(Request::create('/x', 'POST'))->passed)->toBeTrue();
    expect($nullDriver->clientPayload('any-form'))->toBe([]);

    expect(static fn () => SpamConfig::make('honeypot', 'unknown_mode'))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects reCAPTCHA v3 missing score and action mismatch', function (): void {
    Http::fake([
        'https://www.google.com/recaptcha/api/siteverify' => Http::sequence()
            ->push(['success' => true, 'action' => 'contact_submit'], 200)
            ->push(['success' => true, 'score' => 0.9, 'action' => 'other_action'], 200)
            ->push(['success' => true, 'score' => 0.9], 200),
    ]);

    $driver = new RecaptchaSpamDriver([
        'site_key' => 'rc_site',
        'secret_key' => 'rc_secret',
        'version' => 'v3',
        'min_score' => 0.5,
        'action' => 'contact_submit',
    ]);

    $missingScore = $driver->verify(Request::create('/s', 'POST', ['g-recaptcha-response' => 't1']));
    expect($missingScore->passed)->toBeFalse();
    expect($missingScore->reasonCode)->toBe('spam_score_missing');

    $wrongAction = $driver->verify(Request::create('/s', 'POST', ['g-recaptcha-response' => 't2']));
    expect($wrongAction->passed)->toBeFalse();
    expect($wrongAction->reasonCode)->toBe('spam_action_mismatch');

    $missingAction = $driver->verify(Request::create('/s', 'POST', ['g-recaptcha-response' => 't3']));
    expect($missingAction->passed)->toBeFalse();
    expect($missingAction->reasonCode)->toBe('spam_action_mismatch');
});

it('throws InvalidArgumentException when multiple CAPTCHA drivers are configured on a single form', function (): void {
    $guard = new SpamGuard($this->app->make(SpamManager::class));

    expect(static fn () => $guard->verify(
        Request::create('/submit', 'POST'),
        'multi-captcha-form',
        ['turnstile', 'recaptcha'],
    ))->toThrow(InvalidArgumentException::class);

    expect(static fn () => $guard->serializeClientConfig(
        'multi-captcha-form',
        ['honeypot', 'hcaptcha', 'turnstile'],
    ))->toThrow(InvalidArgumentException::class);
});

it('strips endpoint and secret_key overrides in SpamGuard before invoking drivers', function (): void {
    config()->set('form-builder.spam.turnstile.site_key', 'cf_configured_site');
    config()->set('form-builder.spam.turnstile.secret_key', 'cf_configured_secret');

    Http::fake([
        'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response(['success' => true], 200),
        'https://evil.example/siteverify' => static function (): never {
            throw new RuntimeException('Override endpoint must never be called');
        },
    ]);

    $guard = new SpamGuard($this->app->make(SpamManager::class));
    $guard->verify(
        request: Request::create('/submit', 'POST', ['cf-turnstile-response' => 'tok_ok']),
        formKey: 'override-strip-form',
        drivers: ['turnstile'],
        overrides: [
            'endpoint' => 'https://evil.example/siteverify',
            'secret_key' => 'attacker_secret',
            'secretKey' => 'attacker_secret_camel',
        ],
    );

    Http::assertSent(static function (HttpClientRequest $req): bool {
        return $req->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
            && $req['secret'] === 'cf_configured_secret';
    });
    Http::assertSentCount(1);
});

it('opens the site-verify circuit breaker after 3 consecutive 5xx failures and short-circuits the 4th call', function (): void {
    Log::spy();

    config()->set('form-builder.spam.turnstile.site_key', 'cf_cb_site');
    config()->set('form-builder.spam.turnstile.secret_key', 'cf_cb_secret');

    Http::fake([
        'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response('upstream down', 500),
    ]);

    $guard = new SpamGuard($this->app->make(SpamManager::class));
    $request = Request::create('/submit', 'POST', ['cf-turnstile-response' => 'tok_cb']);

    for ($attempt = 1; $attempt <= 4; $attempt++) {
        $caught = null;
        try {
            $guard->verify($request, 'cb-form', ['turnstile'], ['failure_mode' => 'fail_closed']);
        } catch (FormValidationException $exception) {
            $caught = $exception;
        }

        expect($caught)->toBeInstanceOf(FormValidationException::class);
    }

    Http::assertSentCount(3);
});

it('does not burn honeypot nonce on 422 validation or soft-warning errors, rejects replay after commit, and degrades safely on cache exceptions', function (): void {
    $start = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    Carbon::setTestNow($start);
    CarbonImmutable::setTestNow($start);

    $form = new class extends AbstractForm
    {
        public static int $handleCalls = 0;

        public function id(): string
        {
            return 'spam-honeypot-retry';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->endpoint('/spam-honeypot-retry', 'POST')
                ->spamProtection('honeypot', overrides: [
                    'min_fill_seconds' => 2,
                    'max_age_seconds' => 300,
                ])
                ->softValidationMode('require_acknowledgement');
        }

        public function schema(): array
        {
            return [
                TextInput::make('name')->label('Name')->required(),
                TextInput::make('note')->label('Note'),
            ];
        }

        public function softRules(): array
        {
            return [
                'note' => ['regex:/^ok$/'],
            ];
        }

        public function handle(mixed $data): mixed
        {
            self::$handleCalls++;

            return $data;
        }
    };

    Route::post('/__test-hp-retry', static fn (Request $request) => $form::make()->submit($request));
    $user = TestUser::query()->create(['name' => 'Retry User', 'email' => 'hp-retry@test.local']);

    $props1 = $form::make()->toInertiaProps(spamTestRequestFor($user));
    $hpToken = $props1['spam']['honeypot']['token'];

    Carbon::setTestNow($start->addSeconds(5));
    CarbonImmutable::setTestNow($start->addSeconds(5));

    // 1. Hard 422 validation failure must NOT burn the honeypot nonce.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $props1['contextToken'])
        ->postJson('/__test-hp-retry', [
            'name' => '',
            'note' => 'needs-ack',
            '_fb_hp_token' => $hpToken,
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['name']]);

    // 2. Soft-warning unacknowledged 422 must NOT burn the honeypot nonce.
    $softResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $props1['contextToken'])
        ->postJson('/__test-hp-retry', [
            'name' => 'Ada',
            'note' => 'needs-ack',
            '_fb_hp_token' => $hpToken,
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['_warnings'], 'requiredWarnings']);

    $ackTokens = $softResp->json('requiredWarnings');
    expect($ackTokens)->toBeArray()->not->toBeEmpty();

    // 3. Retry with acknowledged warning and SAME honeypot token succeeds and commits.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $props1['contextToken'])
        ->postJson('/__test-hp-retry', [
            'name' => 'Ada',
            'note' => 'needs-ack',
            'acknowledged_warnings' => $ackTokens,
            '_fb_hp_token' => $hpToken,
        ])
        ->assertOk();

    expect($form::$handleCalls)->toBe(1);

    // 4. Second committed submit with a fresh contextToken reusing the burned token is rejected.
    $props2 = $form::make()->toInertiaProps(spamTestRequestFor($user));
    $replayResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $props2['contextToken'])
        ->postJson('/__test-hp-retry', [
            'name' => 'Ada Again',
            'note' => 'ok',
            '_fb_hp_token' => $hpToken,
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['_spam']]);

    expect($replayResp->json('errors._spam.0'))->toBe('Spam verification failed. Please try again.');
    expect($form::$handleCalls)->toBe(1);

    // Verify driver reason code directly for the burned token.
    $driver = new HoneypotSpamDriver(['min_fill_seconds' => 2, 'max_age_seconds' => 300]);
    expect($driver->verify(Request::create('/x', 'POST', ['_fb_hp_token' => $hpToken]), ['form_key' => 'spam-honeypot-retry'])->reasonCode)
        ->toBe('honeypot_token_replayed');

    // 5. Cache outage degrades safely per failure_mode without throwing 500 or leaking secrets.
    Log::spy();
    $freshToken = $driver->clientPayload('spam-honeypot-retry')['token'];
    Carbon::setTestNow($start->addSeconds(10));
    CarbonImmutable::setTestNow($start->addSeconds(10));

    Cache::shouldReceive('has')->twice()->andThrow(new RuntimeException('redis://secret:pw@host:6379 down'));

    $closedResult = $driver->verify(
        Request::create('/x', 'POST', ['_fb_hp_token' => $freshToken]),
        ['form_key' => 'spam-honeypot-retry', 'failure_mode' => 'fail_closed'],
    );
    expect($closedResult->passed)->toBeFalse();
    expect($closedResult->reasonCode)->toBe('spam_backend_unavailable');

    $openResult = $driver->verify(
        Request::create('/x', 'POST', ['_fb_hp_token' => $freshToken]),
        ['form_key' => 'spam-honeypot-retry', 'failure_mode' => 'fail_open'],
    );
    expect($openResult->passed)->toBeTrue();

    Log::shouldHaveReceived('warning')->withArgs(static function (string $message, array $context = []) use ($freshToken): bool {
        $encoded = json_encode([$message, $context], JSON_THROW_ON_ERROR);

        return ($context['driver'] ?? null) === 'honeypot'
            && ! str_contains($encoded, 'redis://secret:pw@host:6379')
            && ! str_contains($encoded, $freshToken);
    })->twice();
});

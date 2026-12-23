<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Access\FormAccess;
use Eidos\Forms\Contracts\DuplicateLookupContract;
use Eidos\Forms\Drivers\Moderation\OpenAiModerator;
use Eidos\Forms\Drivers\Moderation\PiiModerator;
use Eidos\Forms\Drivers\Moderation\WordlistModerator;
use Eidos\Forms\Drivers\Sms\LogSmsSender;
use Eidos\Forms\Drivers\Sms\SmsManager;
use Eidos\Forms\Drivers\Sms\TwilioSmsSender;
use Eidos\Forms\Duplicates\DuplicateCandidate;
use Eidos\Forms\Duplicates\DuplicateCheck;
use Eidos\Forms\Duplicates\DuplicateGuestBehavior;
use Eidos\Forms\Duplicates\DuplicateQuery;
use Eidos\Forms\Duplicates\Matcher;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Enums\SoftValidationMode;
use Eidos\Forms\Events\ContentFlagged;
use Eidos\Forms\Events\DuplicateSuspected;
use Eidos\Forms\Events\FieldVerificationFailed;
use Eidos\Forms\Events\FieldVerificationLocked;
use Eidos\Forms\Events\FieldVerificationSent;
use Eidos\Forms\Events\FieldVerified;
use Eidos\Forms\Events\FormContextUserMismatch;
use Eidos\Forms\Events\ModerationProviderFailed;
use Eidos\Forms\Events\VerificationSendThrottled;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\RichText;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Jobs\RunSilentDuplicateCheckJob;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Moderation\FieldModerationConfig;
use Eidos\Forms\Moderation\ModerationAction;
use Eidos\Forms\Moderation\ModerationCategory;
use Eidos\Forms\Moderation\ModerationContext;
use Eidos\Forms\Moderation\ModerationInput;
use Eidos\Forms\Moderation\ModerationOutcome;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\PrecognitionResponse;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Validation\FormValidator;
use Eidos\Forms\Verification\Models\FormVerification;
use Eidos\Forms\Verification\Notifications\VerificationCodeNotification;
use Eidos\Forms\Verification\SmsMessage;
use Eidos\Forms\Verification\VerificationChannel;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    Cache::flush();
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    FormBuilder::resolveTenantUsing(null);
    FormBuilder::moderationManager()->clearFake();
    E05OpsCountingLookup::$calls = 0;
    E05OpsCountingLookup::$rows = [];
    E05OpsSilentDupForm::$handledData = [];
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    FormBuilder::resolveTenantUsing(null);
    FormBuilder::moderationManager()->clearFake();
});

final class E05OpsVerificationForm extends AbstractForm
{
    public function id(): string
    {
        return 'e05-ops-verification';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__e05-ops-verify', 'POST')
            ->withoutBotDetection()
            ->idempotency(false)
            ->access(FormAccess::onePerEmail('email')->requireVerification());
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')
                ->label('Email')
                ->email()
                ->required()
                ->verify(VerificationChannel::Email, required: true)
                ->verificationOptions(codeLength: 6, ttlMinutes: 10, maxAttempts: 5, maxSends: 5, cooldowns: [30, 60]),
            TextInput::make('phone')
                ->label('Phone')
                ->tel()
                ->verify(VerificationChannel::Sms, required: false)
                ->verificationAllowedCountries(['GB']),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return ['ok' => true, 'data' => $data];
    }
}

final class E05OpsCountingLookup implements DuplicateLookupContract
{
    public static int $calls = 0;

    /** @var list<DuplicateCandidate> */
    public static array $rows = [];

    /**
     * @return iterable<DuplicateCandidate>
     */
    public function candidates(DuplicateQuery $query): iterable
    {
        self::$calls++;

        return self::$rows;
    }
}

final class E05OpsSilentDupForm extends AbstractForm
{
    /** @var array<string, mixed> */
    public static array $handledData = [];

    public function id(): string
    {
        return 'e05-ops-silent-dup';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__e05-ops-silent-dup', 'POST')
            ->withoutBotDetection()
            ->storeSubmissions(true)
            ->idempotency(false);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')
                ->label('Project Title')
                ->required()
                ->duplicateCheck(
                    DuplicateCheck::eloquent(Project::class, 'title')
                        ->normalizedColumn('internal_code')
                        ->matcher(Matcher::normalized())
                        ->fields(['title'])
                        ->revealTo('projects.view-dupes')
                        ->guestBehavior(DuplicateGuestBehavior::Silent)
                        ->label(static fn (Project $project): string => $project->title),
                ),
        ];
    }

    public function handle(mixed $data): mixed
    {
        /** @var array<string, mixed> $normalized */
        $normalized = is_array($data) ? $data : [];
        self::$handledData = $normalized;

        return ['ok' => true, 'data' => $normalized];
    }
}

final class E05OpsRecoveryForm extends AbstractForm
{
    public function id(): string
    {
        return 'e05-ops-recovery';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__e05-ops-recovery', 'POST')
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
        return ['ok' => true, 'data' => $data];
    }
}

function e05OpsUser(string $email = 'e05-ops@example.test', string $role = 'user'): TestUser
{
    return TestUser::query()->create([
        'name' => 'E05 Ops User',
        'email' => $email,
        'role' => $role,
    ]);
}

function e05OpsRequest(?TestUser $user = null, ?Store $session = null, string $ip = '198.51.100.10'): Request
{
    $request = Request::create('/e05-ops', 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);
    $resolvedSession = $session ?? new Store('test', new ArraySessionHandler(120), 'sess_e05_ops');
    if (! $resolvedSession->isStarted()) {
        $resolvedSession->start();
    }
    $request->setLaravelSession($resolvedSession);

    if ($user !== null) {
        $request->setUserResolver(static fn (): TestUser => $user);
    }

    return $request;
}

it('sends and confirms email and SMS OTPs with HKDF fb-otp-hmac-v1 hashing, cooldown throttling, and zero-PII events', function (): void {
    Event::fake([
        FieldVerificationSent::class,
        FieldVerified::class,
        VerificationSendThrottled::class,
    ]);
    Notification::fake();
    config()->set('form-builder.verification.sms.allowed_countries', ['GB', 'US']);
    $smsFake = FormBuilder::smsManager()->fake();

    FormBuilder::register(E05OpsVerificationForm::class);
    $user = e05OpsUser('otp-flow@example.test');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_otp_flow');
    $session->start();
    $token = E05OpsVerificationForm::make()->toInertiaProps(e05OpsRequest($user, $session))['contextToken'];

    // 1. Email OTP send.
    $emailSend = $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e05-ops-verification/fields/email/verification/send', [
            'value' => 'Alice.Otp@Example.TEST',
        ])
        ->assertStatus(202)
        ->assertJsonPath('status', 'sent')
        ->assertJsonPath('channel', 'email')
        ->assertJsonPath('codeLength', 6)
        ->assertJsonPath('sendsRemaining', 4);

    $emailVerificationId = (string) $emailSend->json('verificationId');
    expect((string) $emailSend->json('targetHint'))->toBe('a•••@example.test');

    $capturedEmailCode = '';
    Notification::assertSentOnDemand(
        VerificationCodeNotification::class,
        static function (VerificationCodeNotification $notification, array $channels, object $notifiable) use (&$capturedEmailCode): bool {
            $capturedEmailCode = $notification->code;

            return in_array('mail', $channels, true)
                && property_exists($notifiable, 'routes')
                && ($notifiable->routes['mail'] ?? null) === 'alice.otp@example.test';
        },
    );
    expect($capturedEmailCode)->toMatch('/^\d{6}\z/');

    $row = FormVerification::query()->findOrFail($emailVerificationId);
    $expectedHmac = hash_hmac('sha256', $capturedEmailCode, KeyDerivation::deriveKey(KeyDerivation::INFO_OTP_HMAC));

    expect($row->code_hash)->toBe($expectedHmac)
        ->and($row->code_hash)->not->toBe($capturedEmailCode)
        ->and($row->code_hash)->not->toBe(hash('sha256', $capturedEmailCode))
        ->and($row->target_hash)->not->toContain('alice.otp@example.test');

    // Immediate resend hits cooldown (429 + Retry-After + VerificationSendThrottled).
    $throttleResponse = $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e05-ops-verification/fields/email/verification/send', [
            'value' => 'alice.otp@example.test',
        ])
        ->assertStatus(429)
        ->assertJsonPath('error', FormErrorCode::RateLimited->value)
        ->assertJsonPath('details.reason', 'cooldown');

    expect($throttleResponse->headers->get('Retry-After'))->not->toBeNull();
    Event::assertDispatched(VerificationSendThrottled::class, static fn (VerificationSendThrottled $event): bool => $event->scope === 'cooldown');

    // Confirm email OTP returns verified token and alreadySubmitted=false.
    $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e05-ops-verification/fields/email/verification/confirm', [
            'verificationId' => $emailVerificationId,
            'code' => $capturedEmailCode,
            'value' => 'alice.otp@example.test',
        ])
        ->assertOk()
        ->assertJsonPath('status', 'verified')
        ->assertJsonPath('alreadySubmitted', false)
        ->assertJsonStructure(['status', 'verificationToken', 'verifiedAt', 'alreadySubmitted']);

    // 2. SMS OTP send and confirm via FakeSmsSender.
    $smsSend = $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e05-ops-verification/fields/phone/verification/send', [
            'value' => '+44 7700 900123',
        ])
        ->assertStatus(202)
        ->assertJsonPath('channel', 'sms')
        ->assertJsonPath('status', 'sent');

    $smsFake->assertSentTo('+447700900123');
    $smsBody = $smsFake->sentTo('+447700900123')[0]->body;
    expect($smsBody)->toContain('@localhost #');

    $smsMatches = [];
    preg_match('/\b(\d{6})\b/', $smsBody, $smsMatches);
    $smsCode = $smsMatches[1] ?? '';
    expect($smsCode)->toMatch('/^\d{6}\z/');

    $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e05-ops-verification/fields/phone/verification/confirm', [
            'verificationId' => (string) $smsSend->json('verificationId'),
            'code' => $smsCode,
        ])
        ->assertOk()
        ->assertJsonPath('status', 'verified');

    // Zero-PII / zero-OTP assertions on verification events.
    Event::assertDispatched(FieldVerificationSent::class, static function (FieldVerificationSent $event) use ($capturedEmailCode, $smsCode): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return ! str_contains($json, 'alice.otp@example.test')
            && ! str_contains($json, '+447700900123')
            && ! str_contains($json, $capturedEmailCode)
            && ! str_contains($json, $smsCode);
    });

    Event::assertDispatched(FieldVerified::class, static function (FieldVerified $event) use ($capturedEmailCode, $smsCode): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return ! str_contains($json, 'alice.otp@example.test')
            && ! str_contains($json, '+447700900123')
            && ! str_contains($json, $capturedEmailCode)
            && ! str_contains($json, $smsCode);
    });
});

it('locks out OTP verification with 423 after 5 failed 422 attempts via atomic CAS and rejects expired codes', function (): void {
    Event::fake([FieldVerificationFailed::class, FieldVerificationLocked::class]);
    Notification::fake();

    FormBuilder::register(E05OpsVerificationForm::class);
    $user = e05OpsUser('otp-lockout@example.test');
    $token = E05OpsVerificationForm::make()->toInertiaProps(e05OpsRequest($user))['contextToken'];

    $send = $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e05-ops-verification/fields/email/verification/send', [
            'value' => 'lockout@example.test',
        ])
        ->assertStatus(202);

    $verificationId = (string) $send->json('verificationId');
    $realCode = '';
    Notification::assertSentOnDemand(
        VerificationCodeNotification::class,
        static function (VerificationCodeNotification $notification) use (&$realCode): bool {
            $realCode = $notification->code;

            return true;
        },
    );
    $wrongCode = $realCode === '000000' ? '999999' : '000000';

    foreach ([4, 3, 2, 1, 0] as $expectedRemaining) {
        $this->actingAs($user)
            ->withHeaders(['X-Form-Context-Token' => $token])
            ->postJson('/_form-builder/e05-ops-verification/fields/email/verification/confirm', [
                'verificationId' => $verificationId,
                'code' => $wrongCode,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', FormErrorCode::VerificationInvalid->value)
            ->assertJsonPath('details.reason', 'code_incorrect')
            ->assertJsonPath('details.attemptsRemaining', $expectedRemaining);
    }

    $row = FormVerification::query()->findOrFail($verificationId);
    expect($row->attempts)->toBe(5)
        ->and($row->verified_at)->toBeNull();

    Event::assertDispatchedTimes(FieldVerificationFailed::class, 5);
    Event::assertDispatched(FieldVerificationLocked::class, static function (FieldVerificationLocked $event) use ($realCode): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return ! str_contains($json, $realCode)
            && ! str_contains($json, 'lockout@example.test');
    });

    // 6th attempt (even with the real code) MUST return 423 attempts_exhausted.
    $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e05-ops-verification/fields/email/verification/confirm', [
            'verificationId' => $verificationId,
            'code' => $realCode,
        ])
        ->assertStatus(423)
        ->assertJsonPath('error', FormErrorCode::VerificationInvalid->value)
        ->assertJsonPath('details.reason', 'attempts_exhausted');

    // Expired OTP returns 422 verification_expired.
    $expiredSend = $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e05-ops-verification/fields/email/verification/send', [
            'value' => 'expire-me@example.test',
        ])
        ->assertStatus(202);

    $this->travel(11)->minutes();
    $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e05-ops-verification/fields/email/verification/confirm', [
            'verificationId' => (string) $expiredSend->json('verificationId'),
            'code' => '123456',
        ])
        ->assertStatus(422)
        ->assertJsonPath('error', FormErrorCode::VerificationExpired->value);
});

it('enforces SMS country allowlist intersection and blocks empty allowlists and premium prefixes', function (): void {
    FormBuilder::smsManager()->fake();
    FormBuilder::register(E05OpsVerificationForm::class);
    $user = e05OpsUser('sms-country@example.test');
    $token = E05OpsVerificationForm::make()->toInertiaProps(e05OpsRequest($user))['contextToken'];

    // 1. Disjoint global ['US', 'CA'] and field ['GB'] yields empty intersection -> refused.
    config()->set('form-builder.verification.sms.allowed_countries', ['US', 'CA']);
    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '198.51.100.21'])
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e05-ops-verification/fields/phone/verification/send', [
            'value' => '+447700900123',
        ])
        ->assertStatus(422)
        ->assertJsonPath('details.reason', 'country_not_allowed');

    // 2. Non-empty intersection ['GB'] allows UK mobile but blocks US number.
    config()->set('form-builder.verification.sms.allowed_countries', ['US', 'GB']);
    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '198.51.100.22'])
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e05-ops-verification/fields/phone/verification/send', [
            'value' => '+14155550100',
        ])
        ->assertStatus(422)
        ->assertJsonPath('details.reason', 'country_not_allowed');

    // 3. Empty global allowlist on a channel with no field restriction refuses all destinations.
    config()->set('form-builder.verification.sms.allowed_countries', []);
    $smsChannel = FormBuilder::verificationManager()->channel(VerificationChannel::Sms->value);
    $unrestrictedPhone = TextInput::make('mobile')->tel();
    expect($smsChannel->validateTarget('+447700900123', $unrestrictedPhone))
        ->toBe('SMS verification is not permitted for this destination country.');

    // 4. Premium-rate prefix blocked even when country is allowed.
    config()->set('form-builder.verification.sms.allowed_countries', ['US']);
    expect($smsChannel->validateTarget('+19005550123', $unrestrictedPhone))
        ->toBe('This phone number type cannot be used for SMS verification.');
});

it('refuses LogSmsSender in production and sends Twilio SMS via Http::fake()', function (): void {
    expect(static fn () => new LogSmsSender(environment: 'production'))
        ->toThrow(RuntimeException::class);

    expect(static fn () => new LogSmsSender(environment: 'prod'))
        ->toThrow(RuntimeException::class);

    $previousEnv = $this->app['env'];
    $this->app['env'] = 'production';
    config()->set('form-builder.verification.sms.driver', 'log');
    try {
        $smsManager = new SmsManager($this->app);
        expect(static fn () => $smsManager->sender('log'))
            ->toThrow(RuntimeException::class);
    } finally {
        $this->app['env'] = $previousEnv;
    }

    Http::fake([
        'https://api.twilio.com/2010-04-01/Accounts/AC_TEST_SID/Messages.json' => Http::response([
            'sid' => 'SM_FAKE_123',
            'status' => 'queued',
        ], 201),
    ]);

    $twilio = new TwilioSmsSender(
        sid: 'AC_TEST_SID',
        token: 'twilio_secret_token',
        from: '+447700900001',
    );
    $result = $twilio->send(new SmsMessage(
        to: '+447700900123',
        body: '123456 is your code.',
        idempotencyKey: 'ver-1:1',
    ));

    expect($result->accepted)->toBeTrue()
        ->and($result->providerMessageId)->toBe('SM_FAKE_123')
        ->and($result->driver)->toBe('twilio');

    Http::assertSent(static function (HttpClientRequest $request): bool {
        return $request->url() === 'https://api.twilio.com/2010-04-01/Accounts/AC_TEST_SID/Messages.json'
            && $request['To'] === '+447700900123'
            && $request['From'] === '+447700900001'
            && $request['Body'] === '123456 is your code.'
            && $request->hasHeader('Authorization');
    });

    expect(static fn () => (new TwilioSmsSender(sid: '', token: 'tok', from: '+14155550100'))->send(new SmsMessage('+14155550101', 'hi', 'k')))
        ->toThrow(RuntimeException::class);
});

it('consumes verification tokens single-use on submit and prunes only stale unconsumed rows', function (): void {
    Notification::fake();
    FormBuilder::register(E05OpsVerificationForm::class);

    $user = e05OpsUser('otp-submit@example.test');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_otp_submit');
    $session->start();
    $form = E05OpsVerificationForm::make();
    $token = $form->toInertiaProps(e05OpsRequest($user, $session))['contextToken'];

    $send = $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e05-ops-verification/fields/email/verification/send', [
            'value' => 'single-use@example.test',
        ])
        ->assertStatus(202);

    $code = '';
    Notification::assertSentOnDemand(
        VerificationCodeNotification::class,
        static function (VerificationCodeNotification $notification) use (&$code): bool {
            $code = $notification->code;

            return true;
        },
    );

    $confirm = $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e05-ops-verification/fields/email/verification/confirm', [
            'verificationId' => (string) $send->json('verificationId'),
            'code' => $code,
        ])
        ->assertOk();

    $verificationToken = (string) $confirm->json('verificationToken');

    // Submit with mismatched email fails.
    $mismatchRequest = Request::create('/__e05-ops-verify', 'POST', [
        'contextToken' => $token,
        'email' => 'different@example.test',
        '_fb_verifications' => ['email' => $verificationToken],
    ]);
    $mismatchRequest->headers->set('Accept', 'application/json');
    $mismatchRequest->setLaravelSession($session);
    $mismatchRequest->setUserResolver(static fn (): TestUser => $user);

    try {
        $form->submit($mismatchRequest);
        $this->fail('Expected mismatched verified email submit to fail.');
    } catch (FormBuilderException $exception) {
        expect($exception->errorCode)->toBe(FormErrorCode::VerificationRequired->value)
            ->and($exception->statusCode)->toBe(422);
    }

    // Valid submit consumes the OTP token once.
    $okRequest = Request::create('/__e05-ops-verify', 'POST', [
        'contextToken' => $token,
        'email' => 'single-use@example.test',
        '_fb_verifications' => ['email' => $verificationToken],
    ]);
    $okRequest->headers->set('Accept', 'application/json');
    $okRequest->setLaravelSession($session);
    $okRequest->setUserResolver(static fn (): TestUser => $user);

    $form->submit($okRequest);

    $verificationRow = FormVerification::query()->findOrFail((string) $send->json('verificationId'));
    expect($verificationRow->consumed_at)->not->toBeNull();

    // Replaying the same verification token must fail with 422 verification_required.
    $replayRequest = Request::create('/__e05-ops-verify', 'POST', [
        'contextToken' => $token,
        'email' => 'single-use@example.test',
        '_fb_verifications' => ['email' => $verificationToken],
    ]);
    $replayRequest->headers->set('Accept', 'application/json');
    $replayRequest->setLaravelSession($session);
    $replayRequest->setUserResolver(static fn (): TestUser => $user);

    try {
        $form->submit($replayRequest);
        $this->fail('Expected replayed verification token to fail.');
    } catch (FormBuilderException $exception) {
        expect($exception->errorCode)->toBe(FormErrorCode::VerificationRequired->value)
            ->and($exception->statusCode)->toBe(422);
    }

    // PruneVerificationsCommand deletes only old unconsumed rows.
    $now = CarbonImmutable::now('UTC');
    $staleUnconsumed = FormVerification::query()->create([
        'form_key' => 'e05-prune',
        'field_path' => 'email',
        'channel' => 'email',
        'target_hash' => str_repeat('1', 64),
        'target_hint' => 's•••@example.test',
        'code_hash' => str_repeat('a', 64),
        'attempts' => 0,
        'max_attempts' => 5,
        'send_count' => 1,
        'last_sent_at' => $now->subHours(48),
        'expires_at' => $now->subHours(47),
        'context_fingerprint' => str_repeat('c', 64),
    ]);
    DB::table('form_verifications')
        ->where('id', $staleUnconsumed->id)
        ->update(['created_at' => $now->subHours(48)->toDateTimeString()]);

    $recentUnconsumed = FormVerification::query()->create([
        'form_key' => 'e05-prune',
        'field_path' => 'email',
        'channel' => 'email',
        'target_hash' => str_repeat('2', 64),
        'target_hint' => 'r•••@example.test',
        'code_hash' => str_repeat('b', 64),
        'attempts' => 0,
        'max_attempts' => 5,
        'send_count' => 1,
        'last_sent_at' => $now->subHour(),
        'expires_at' => $now->addHour(),
        'context_fingerprint' => str_repeat('d', 64),
    ]);

    $this->artisan('form-builder:prune-verifications', ['--hours' => 24])
        ->assertExitCode(0);

    expect(FormVerification::query()->find($staleUnconsumed->id))->toBeNull()
        ->and(FormVerification::query()->find($recentUnconsumed->id))->not->toBeNull()
        ->and(FormVerification::query()->find($verificationRow->id))->not->toBeNull();

    $this->artisan('form-builder:prune-verifications', ['--hours' => 0])
        ->assertExitCode(1);
});

it('normalizes NFKC, case-fold, diacritics, leet, and repeated runs in WordlistModerator and honors Scunthorpe allowlist', function (): void {
    $moderator = new WordlistModerator;
    expect($moderator->isRemote())->toBeFalse();

    $obfuscatedSamples = [
        'This is fuck',
        'This is FuCk',
        'This is ｆｕｃｋ',
        'This is fück',
        'This is sh1t',
        'This is @ss',
        'This is asssss',
        'Please drop dead now',
    ];

    foreach ($obfuscatedSamples as $text) {
        $result = $moderator->moderate(new ModerationInput(
            text: $text,
            fieldPath: 'bio',
            categories: [ModerationCategory::Profanity, ModerationCategory::Harassment],
            locale: 'en',
            formKey: 'e05-mod',
            tenantId: null,
        ));

        expect($result->flags)->not->toBeEmpty("Expected wordlist match for [{$text}].");
    }

    // Scunthorpe safety: innocent words containing profane substrings must produce ZERO flags.
    $scunthorpeResult = $moderator->moderate(new ModerationInput(
        text: 'Scunthorpe classic assessment by Charles Dickens in Essex.',
        fieldPath: 'bio',
        categories: [ModerationCategory::Profanity, ModerationCategory::Harassment],
        locale: 'en',
        formKey: 'e05-mod',
        tenantId: null,
    ));
    expect($scunthorpeResult->flags)->toBe([]);

    // Explicit allowlist suppresses allowed term while still flagging non-allowed terms.
    $allowlisted = new WordlistModerator(allow: ['go to hell']);
    $suppressed = $allowlisted->moderate(new ModerationInput(
        text: 'Please go to hell.',
        fieldPath: 'bio',
        categories: [ModerationCategory::Profanity, ModerationCategory::Harassment],
        locale: 'en',
        formKey: 'e05-mod',
        tenantId: null,
    ));
    expect($suppressed->flags)->toBe([]);

    // Documented config key form-builder.moderation.drivers.wordlist.allowlist must flow into ModerationManager.
    config()->set('form-builder.moderation.drivers.wordlist.allowlist', ['damn']);
    $managerModerator = FormBuilder::moderationManager()->moderator('wordlist');
    $configAllowed = $managerModerator->moderate(new ModerationInput(
        text: 'damn fine morning',
        fieldPath: 'bio',
        categories: [ModerationCategory::Profanity],
        locale: 'en',
        formKey: 'e05-mod',
        tenantId: null,
    ));
    expect($configAllowed->flags)->toBe([]);
});

it('detects all 7 PII types in PiiModerator without echoing raw PII in formatted messages', function (): void {
    $moderator = new PiiModerator(['email', 'phone', 'card', 'iban', 'uk_nino', 'us_ssn', 'ipv4']);
    expect($moderator->isRemote())->toBeFalse();

    $cases = [
        ['jane.doe@example.test', 'email', true],
        ['+44 20 7946 0958', 'phone', true],
        ['4532 0151 1283 0366', 'card', true],
        ['4532 0151 1283 0367', 'card', false], // fails Luhn
        ['GB82WEST12345698765432', 'iban', true],
        ['GB82WEST12345698765433', 'iban', false], // fails mod-97
        ['AB 12 34 56 C', 'uk_nino', true],
        ['ZZ 12 34 56 A', 'uk_nino', false], // invalid prefix
        ['123-45-6789', 'us_ssn', true],
        ['000-45-6789', 'us_ssn', false], // invalid area
        ['203.0.113.42', 'ipv4', true],
        ['999.0.113.42', 'ipv4', false], // invalid octet
    ];

    $service = FormBuilder::moderationService();
    $config = new FieldModerationConfig(
        categories: [ModerationCategory::Pii],
        defaultAction: ModerationAction::Redact,
        using: ['pii'],
    );

    foreach ($cases as [$sample, $expectedLabel, $shouldMatch]) {
        $result = $moderator->moderate(new ModerationInput(
            text: "Note: {$sample}",
            fieldPath: 'notes',
            categories: [ModerationCategory::Pii],
            locale: 'en-GB',
            formKey: 'e05-pii',
            tenantId: null,
        ));

        $labels = array_map(static fn ($flag): ?string => $flag->label, $result->flags);
        if ($shouldMatch) {
            expect($labels)->toContain($expectedLabel);
            $outcome = new ModerationOutcome(
                flags: $result->flags,
                actions: [ModerationCategory::Pii->value => ModerationAction::Redact],
                strongestAction: ModerationAction::Redact,
            );
            $formatted = $service->formatMessage($outcome, ModerationAction::Redact, $config);
            expect($formatted)->not->toContain($sample);
        } else {
            expect($labels)->not->toContain($expectedLabel);
        }
    }
});

it('excludes Health, sensitive, encrypted, redacted, and credential fields from remote OpenAiModerator calls and emits ModerationProviderFailed on error', function (): void {
    Event::fake([ModerationProviderFailed::class]);
    config()->set('form-builder.moderation.drivers.openai.api_key', 'sk-test-e05');
    config()->set('form-builder.moderation.on_error', 'flag');
    config()->set('form-builder.moderation.cache_ttl', 0);

    Http::fake([
        OpenAiModerator::DEFAULT_URL => Http::sequence()
            ->push([
                'results' => [
                    [
                        'flagged' => true,
                        'categories' => [
                            'harassment' => true,
                            'future-unknown-category' => true,
                        ],
                        'category_scores' => [
                            'harassment' => 0.92,
                            'future-unknown-category' => 0.99,
                        ],
                    ],
                ],
            ], 200)
            ->push(['error' => 'upstream down'], 500),
    ]);

    $manager = FormBuilder::moderationManager();
    $context = new ModerationContext(
        formKey: 'e05-remote-mod',
        tenantId: null,
        locale: 'en',
        isPrecognition: false,
        allowRemote: true,
    );
    $remoteConfig = new FieldModerationConfig(
        categories: [ModerationCategory::Harassment, ModerationCategory::Toxicity],
        defaultAction: ModerationAction::Block,
        threshold: 0.7,
        using: ['openai'],
        explicit: true,
    );

    $excludedFields = [
        Textarea::make('diagnosis')->pii(PiiCategory::Health),
        Textarea::make('secret_note')->sensitive(),
        Textarea::make('encrypted_note')->encrypted(),
        Textarea::make('redacted_note')->redacted(),
        Textarea::make('api_key')->pii(PiiCategory::Credential),
        Textarea::make('iban_note')->pii(PiiCategory::Financial),
        Textarea::make('passport_note')->pii(PiiCategory::GovernmentId),
        PasswordInput::make('password'),
    ];

    foreach ($excludedFields as $field) {
        $outcome = $manager->evaluate($field, 'Sensitive payload text', $context, $remoteConfig);
        expect($outcome->hasFlags())->toBeFalse();
    }

    Http::assertNothingSent();

    // Non-excluded plain text field DOES invoke OpenAI once and maps harassment + toxicity.
    $plainField = Textarea::make('bio');
    $plainOutcome = $manager->evaluate($plainField, 'Hostile text sample', $context, $remoteConfig);
    expect($plainOutcome->shouldBlock())->toBeTrue()
        ->and(array_map(static fn ($f): string => $f->category->value, $plainOutcome->flags))
        ->toContain('harassment', 'toxicity');

    Http::assertSentCount(1);

    // Provider 500 error dispatches ModerationProviderFailed (zero raw text / API key) and flags under on_error=flag.
    $errorOutcome = $manager->evaluate($plainField, 'Top-secret user text', $context, $remoteConfig);
    expect($errorOutcome->hasErrors)->toBeTrue()
        ->and($errorOutcome->shouldFlag())->toBeTrue();

    Event::assertDispatched(ModerationProviderFailed::class, static function (ModerationProviderFailed $event): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return $event->moderator === 'openai'
            && $event->reason === 'http_500'
            && ! str_contains($json, 'Top-secret user text')
            && ! str_contains($json, 'sk-test-e05');
    });
});

it('applies warn, block, redact (plain/HTML/Tiptap), and flag moderation outcomes', function (): void {
    Event::fake([ContentFlagged::class]);
    $service = FormBuilder::moderationService();
    $validator = app(FormValidator::class);

    // 1. Block via wordlist.
    $blockField = Textarea::make('comment')
        ->label('Comment')
        ->moderate([ModerationCategory::Profanity], ModerationAction::Block, threshold: 0.7, using: ['wordlist']);
    $blockResult = $validator->validate(
        nodes: [$blockField],
        data: ['comment' => 'What the fuck'],
        formId: 'e05-mod-block',
        isSubmit: true,
        moderationService: $service,
        moderationContext: new ModerationContext(formKey: 'e05-mod-block'),
    );
    expect($blockResult['valid'])->toBeFalse()
        ->and($blockResult['errors'])->toHaveKey('comment');

    // 2. Warn with RequireAcknowledgement populates warnings and requiredWarnings.
    $warnField = Textarea::make('comment')
        ->label('Comment')
        ->moderate([ModerationCategory::Profanity], ModerationAction::Warn, threshold: 0.7, using: ['wordlist'])
        ->moderationWarnMode(SoftValidationMode::RequireAcknowledgement);
    $warnResult = $validator->validate(
        nodes: [$warnField],
        data: ['comment' => 'That is damn rough'],
        formId: 'e05-mod-warn',
        isSubmit: true,
        moderationService: $service,
        moderationContext: new ModerationContext(formKey: 'e05-mod-warn'),
    );
    expect($warnResult['valid'])->toBeTrue()
        ->and($warnResult['warnings'])->toHaveKey('comment')
        ->and($warnResult['requiredWarnings'])->not->toBeEmpty();

    // 3. Redact plain text, HTML, and Tiptap JSON preserving structure.
    $redactField = Textarea::make('notes')
        ->label('Notes')
        ->moderate([ModerationCategory::Pii], ModerationAction::Redact, threshold: 0.5, using: ['pii']);
    $redactResult = $validator->validate(
        nodes: [$redactField],
        data: ['notes' => 'Reach me at jane.doe@example.test please.'],
        formId: 'e05-mod-redact',
        isSubmit: true,
        moderationService: $service,
        moderationContext: new ModerationContext(formKey: 'e05-mod-redact'),
    );
    expect($redactResult['valid'])->toBeTrue()
        ->and($redactResult['data']['notes'])->toBe('Reach me at [removed] please.');

    $richField = RichText::make('body');
    $htmlRedacted = $service->redactValue($richField, '<p>Email <strong>jane@example.test</strong> now.</p>', [[6, 17]], '[removed]');
    expect($htmlRedacted)->toBe('<p>Email <strong>[removed]</strong> now.</p>');

    $tiptapDoc = [
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Call +44 20 7946 0958 today']]],
        ],
    ];
    $tiptapRedacted = $service->redactValue($richField, $tiptapDoc, [[5, 16]], '[removed]');
    expect($tiptapRedacted)->toBeArray()
        ->and($tiptapRedacted['content'][0]['content'][0]['text'])->toBe('Call [removed] today');

    // 4. Flag dispatches ContentFlagged with summary-only flags (zero raw text).
    $fake = FormBuilder::moderationManager()->fake();
    $fake->flag('notes', ModerationCategory::Harassment, 0.9, 'abusive phrase');
    $flagField = Textarea::make('notes')
        ->label('Notes')
        ->moderate([ModerationCategory::Harassment], ModerationAction::Flag, threshold: 0.7, using: ['fake']);
    $outcome = $service->evaluate($flagField, 'Secret flagged text', new ModerationContext(formKey: 'e05-mod-flag', fieldPath: 'notes'));
    $summary = $service->recordFlags('e05-mod-flag', 'tenant-1', '01J00000000000000000000100', ['notes' => $outcome]);

    expect($summary['status'])->toBe('flagged')
        ->and($summary['flags'])->toHaveCount(1);

    Event::assertDispatched(ContentFlagged::class, static function (ContentFlagged $event): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return ! str_contains($json, 'Secret flagged text');
    });
});

it('isolates silent guests with zero Precognition queries, reveals duplicates to staff, and queues RunSilentDuplicateCheckJob post-submit', function (): void {
    Queue::fake();
    Event::fake([DuplicateSuspected::class]);
    Gate::define('projects.view-dupes', static fn (TestUser $user): bool => $user->isAdmin());
    FormBuilder::register(E05OpsSilentDupForm::class);

    $existing = Project::query()->create(['title' => 'Apollo Launch', 'internal_code' => 'apollo launch', 'status' => 'active']);
    $guest = e05OpsUser('dup-guest@example.test', role: 'user');
    $staff = e05OpsUser('dup-staff@example.test', role: 'admin');

    $guestSession = new Store('test', new ArraySessionHandler(120), 'sess_dup_guest');
    $guestSession->start();
    $guestToken = E05OpsSilentDupForm::make()->toInertiaProps(e05OpsRequest($guest, $guestSession))['contextToken'];

    // Silent guest Precognition MUST execute ZERO queries against the projects table.
    DB::flushQueryLog();
    DB::enableQueryLog();
    $guestPrecog = $this->actingAs($guest)
        ->withHeaders([
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'title',
            'X-Form-Context-Token' => $guestToken,
        ])
        ->postJson('/_form-builder/e05-ops-silent-dup/validate', ['title' => 'apollo launch'])
        ->assertNoContent()
        ->assertHeaderMissing(PrecognitionResponse::FEEDBACK_HEADER);

    $projectQueries = array_filter(
        DB::getQueryLog(),
        static fn (array $entry): bool => str_contains(strtolower((string) $entry['query']), 'projects'),
    );
    DB::disableQueryLog();
    expect($projectQueries)->toBe([])
        ->and($guestPrecog->getStatusCode())->toBe(204);

    // Staff with reveal ability receives live match label in Precognition feedback header.
    $staffToken = E05OpsSilentDupForm::make()->toInertiaProps(e05OpsRequest($staff))['contextToken'];
    $staffPrecog = $this->actingAs($staff)
        ->withHeaders([
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'title',
            'X-Form-Context-Token' => $staffToken,
        ])
        ->postJson('/_form-builder/e05-ops-silent-dup/validate', ['title' => 'apollo launch'])
        ->assertNoContent();

    $rawHeader = $staffPrecog->headers->get(PrecognitionResponse::FEEDBACK_HEADER);
    expect($rawHeader)->toBeString();
    $decoded = json_decode((string) base64_decode((string) $rawHeader, true), true, 16, JSON_THROW_ON_ERROR);
    expect(json_encode($decoded['warnings']['title'] ?? [], JSON_THROW_ON_ERROR))->toContain('Apollo Launch');

    // Guest submit dispatches scalar-only RunSilentDuplicateCheckJob afterCommit.
    $form = E05OpsSilentDupForm::make();
    $submitRequest = Request::create('/__e05-ops-silent-dup', 'POST', [
        'contextToken' => $guestToken,
        'title' => 'Apollo Launch',
    ]);
    $submitRequest->headers->set('Accept', 'application/json');
    $submitRequest->setLaravelSession($guestSession);
    $submitRequest->setUserResolver(static fn (): TestUser => $guest);

    $form->submit($submitRequest);

    /** @var RunSilentDuplicateCheckJob|null $dispatchedJob */
    $dispatchedJob = null;
    Queue::assertPushed(RunSilentDuplicateCheckJob::class, static function (RunSilentDuplicateCheckJob $job) use (&$dispatchedJob): bool {
        $dispatchedJob = $job;

        return $job->formKey === 'e05-ops-silent-dup'
            && $job->fieldPath === 'title'
            && $job->values === ['title' => 'apollo launch']
            && $job->afterCommit === true;
    });

    assert($dispatchedJob instanceof RunSilentDuplicateCheckJob);
    $dispatchedJob->handle();

    $stored = $form->lastStoredSubmission();
    assert($stored instanceof FormSubmission);
    $stored->refresh();

    expect($stored->meta['duplicates']['suspected'] ?? null)->toBeTrue()
        ->and($stored->meta['duplicates']['matched_count'] ?? null)->toBe(1);

    Event::assertDispatched(DuplicateSuspected::class, static fn (DuplicateSuspected $event): bool => $event->submissionId === $stored->id && $event->candidates[0]['key'] === $existing->id);
});

it('enforces ignoreKey, max_candidates cap, and blocking keys for jaro_winkler and levenshtein fuzzy matchers', function (): void {
    config()->set('form-builder.duplicates.max_candidates', 3);
    config()->set('form-builder.duplicates.cache_ttl', 0);
    Gate::define('projects.reveal-cap', static fn (TestUser $user): bool => $user->isAdmin());

    $staff = e05OpsUser('dup-cap@example.test', role: 'admin');
    $service = FormBuilder::duplicateDetectionService();

    // 1. max_candidates cap truncates 5 candidates down to 3.
    E05OpsCountingLookup::$rows = [
        new DuplicateCandidate(1, ['title' => 'acme']),
        new DuplicateCandidate(2, ['title' => 'acme']),
        new DuplicateCandidate(3, ['title' => 'acme']),
        new DuplicateCandidate(4, ['title' => 'acme']),
        new DuplicateCandidate(5, ['title' => 'acme']),
    ];
    $cappedCheck = DuplicateCheck::using(E05OpsCountingLookup::class)
        ->fields(['title'])
        ->matcher(Matcher::normalized())
        ->revealTo('projects.reveal-cap');

    $cappedResult = $service->evaluate($cappedCheck, 'e05-cap', 'title', ['title' => 'acme'], null, $staff);
    expect($cappedResult['matched'])->toBeTrue()
        ->and($cappedResult['candidates'])->toHaveCount(3);

    // 2. ignoreKey excludes the edited record itself (normalized lowercase stored for SQLite case-sensitive '=').
    $proj = Project::query()->create(['title' => 'self match', 'internal_code' => 'SM1', 'status' => 'active']);
    $selfCheck = DuplicateCheck::eloquent(Project::class, 'title')
        ->fields(['title'])
        ->matcher(Matcher::normalized())
        ->revealTo('projects.reveal-cap');

    expect($service->evaluate($selfCheck, 'e05-self', 'title', ['title' => 'self match'], null, $staff, ignoreKey: $proj->id)['matched'])->toBeFalse()
        ->and($service->evaluate($selfCheck, 'e05-self', 'title', ['title' => 'self match'], null, $staff)['matched'])->toBeTrue();

    // 3. Fuzzy matchers WITHOUT blocking key never scan the table.
    $unblockedFuzzy = DuplicateCheck::eloquent(Project::class, 'title')
        ->fields(['title'])
        ->matcher(Matcher::fuzzy(0.8, 'jaro_winkler'))
        ->revealTo('projects.reveal-cap');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $unblockedResult = $service->evaluate($unblockedFuzzy, 'e05-fuzzy-unblocked', 'title', ['title' => 'Self Mtch'], null, $staff);
    $unblockedQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($unblockedResult['matched'])->toBeFalse()
        ->and($unblockedQueries)->toBe([]);

    // 4. Blank blocking key value also refuses to scan.
    $blockedJaro = DuplicateCheck::eloquent(Project::class, 'title')
        ->fields(['title'])
        ->matcher(Matcher::fuzzy(0.8, 'jaro_winkler'))
        ->blockingKey(static fn (array $values): array => ['internal_code' => isset($values['title']) && is_string($values['title']) && strlen($values['title']) >= 2 ? 'SM1' : ''])
        ->revealTo('projects.reveal-cap');

    expect($service->evaluate($blockedJaro, 'e05-fuzzy-blank', 'title', ['title' => 'a'], null, $staff)['matched'])->toBeFalse();
    expect($service->evaluate($blockedJaro, 'e05-fuzzy-jaro', 'title', ['title' => 'Self Mtch'], null, $staff)['matched'])->toBeTrue();

    // 5. Levenshtein fuzzy matcher with blocking key matches close spelling.
    $blockedLev = DuplicateCheck::eloquent(Project::class, 'title')
        ->fields(['title'])
        ->matcher(Matcher::fuzzy(0.8, 'levenshtein'))
        ->blockingKey(static fn (): array => ['internal_code' => 'SM1'])
        ->revealTo('projects.reveal-cap');

    expect($service->evaluate($blockedLev, 'e05-fuzzy-lev', 'title', ['title' => 'Self Metch'], null, $staff)['matched'])->toBeTrue()
        ->and($service->evaluate($blockedLev, 'e05-fuzzy-lev', 'title', ['title' => 'Completely Different'], null, $staff)['matched'])->toBeFalse();
});

it('scopes 419 and 401 JSON renderables strictly to X-Form-Builder: 1 and serves session recovery endpoints securely', function (): void {
    Route::post('/__e05-csrf-throw', static function (): never {
        throw new TokenMismatchException('CSRF token mismatch.');
    });
    Route::get('/__e05-auth-throw', static function (): never {
        throw new AuthenticationException('Unauthenticated.');
    });

    // 1. With X-Form-Builder: 1 -> structured 419 and 401 JSON responses with no-store.
    $csrfThrow = $this->withHeaders(['X-Form-Builder' => '1'])
        ->postJson('/__e05-csrf-throw')
        ->assertStatus(419)
        ->assertJsonPath('error', 'csrf_token_mismatch')
        ->assertJsonPath('code', 'csrf_token_mismatch');
    expect((string) $csrfThrow->headers->get('Cache-Control'))->toContain('no-store');

    $authThrow = $this->withHeaders(['X-Form-Builder' => '1'])
        ->getJson('/__e05-auth-throw')
        ->assertStatus(401)
        ->assertJsonPath('error', FormErrorCode::Unauthenticated->value)
        ->assertJsonPath('code', FormErrorCode::Unauthenticated->value);
    expect((string) $authThrow->headers->get('Cache-Control'))->toContain('no-store');

    // 2. Without X-Form-Builder: 1 -> default Laravel responses untouched.
    $plain419 = $this->withoutHeader('X-Form-Builder')->postJson('/__e05-csrf-throw')->assertStatus(419);
    expect($plain419->json('error'))->not->toBe('csrf_token_mismatch');

    $plain401 = $this->withoutHeader('X-Form-Builder')->getJson('/__e05-auth-throw')->assertStatus(401);
    expect($plain401->json('error'))->not->toBe(FormErrorCode::Unauthenticated->value);

    // 3. Session CSRF & keepalive endpoints include X-Form-Session-Expires and no-store.
    FormBuilder::register(E05OpsRecoveryForm::class);
    $user = e05OpsUser('recovery@example.test');
    $token = E05OpsRecoveryForm::make()->toInertiaProps(e05OpsRequest($user))['contextToken'];

    $csrfResp = $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->getJson('/_form-builder/e05-ops-recovery/session/csrf')
        ->assertOk()
        ->assertJsonStructure(['csrfToken', 'expiresAt']);
    expect((string) $csrfResp->headers->get('Cache-Control'))->toContain('no-store')
        ->and($csrfResp->headers->get('X-Form-Session-Expires'))->not->toBeNull();

    $keepaliveResp = $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e05-ops-recovery/session/keepalive')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonStructure(['ok', 'csrfToken', 'expiresAt']);
    expect((string) $keepaliveResp->headers->get('Cache-Control'))->toContain('no-store')
        ->and($keepaliveResp->headers->get('X-Form-Session-Expires'))->not->toBeNull()
        ->and(session()->get('_fb_keepalive_at'))->toBeInt();

    // 4. GET /reauth/start ignores client-supplied redirect targets and rejects external login_url.
    // Clear the guard populated by actingAs() in step 3 so this exercises the guest redirect path.
    $this->app['auth']->forgetGuards();
    config()->set('form-builder.session_recovery.login_url', 'https://evil.example/steal');
    $reauthStart = $this->get('/_form-builder/reauth/start?redirect=https://evil.example&next=//evil.example/x')
        ->assertStatus(302);
    expect((string) $reauthStart->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $reauthStart->headers->get('Location'))->toBe('/login')
        ->and((string) session()->get('url.intended'))->toEndWith('/_form-builder/reauth/complete');

    // 5. GET /reauth/complete emits strict window.location.origin postMessage, zero wildcard '*', and COOP header.
    $reauthComplete = $this->actingAs($user)
        ->get('/_form-builder/reauth/complete')
        ->assertOk()
        ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin-allow-popups')
        ->assertHeader('Referrer-Policy', 'no-referrer');

    $html = (string) $reauthComplete->getContent();
    expect((string) $reauthComplete->headers->get('Cache-Control'))->toContain('no-store')
        ->and($html)->toContain('window.opener.postMessage(payload, window.location.origin)')
        ->and($html)->not->toContain("'*'")
        ->and($html)->not->toContain('"*"')
        ->and($reauthComplete->headers->get('X-Form-Session-Expires'))->not->toBeNull();
});

it('returns 409 context_user_mismatch with event on context/refresh and session/csrf while keeping 403 on validate and lookup', function (): void {
    Event::fake([FormContextUserMismatch::class]);
    FormBuilder::register(E05OpsRecoveryForm::class);

    $userA = e05OpsUser('user-a@example.test');
    $userB = e05OpsUser('user-b@example.test');

    $tokenForA = E05OpsRecoveryForm::make()->toInertiaProps(e05OpsRequest($userA))['contextToken'];

    // POST /context/refresh as User B -> 409 context_user_mismatch.
    $this->actingAs($userB)
        ->withHeaders(['X-Form-Context-Token' => $tokenForA])
        ->postJson('/_form-builder/e05-ops-recovery/context/refresh')
        ->assertStatus(409)
        ->assertJsonPath('error', 'context_user_mismatch')
        ->assertJsonPath('code', 'context_user_mismatch');

    // GET /session/csrf as User B -> 409 context_user_mismatch.
    $this->actingAs($userB)
        ->withHeaders(['X-Form-Context-Token' => $tokenForA])
        ->getJson('/_form-builder/e05-ops-recovery/session/csrf')
        ->assertStatus(409)
        ->assertJsonPath('error', 'context_user_mismatch')
        ->assertJsonPath('code', 'context_user_mismatch');

    Event::assertDispatchedTimes(FormContextUserMismatch::class, 2);
    Event::assertDispatched(FormContextUserMismatch::class, static function (FormContextUserMismatch $event): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return $event->formKey === 'e05-ops-recovery'
            && ! str_contains($json, 'user-a@example.test')
            && ! str_contains($json, 'user-b@example.test');
    });

    // Standard /validate and /lookup keep 403 invalid_context_token.
    $this->actingAs($userB)
        ->withHeaders(['X-Form-Context-Token' => $tokenForA])
        ->postJson('/_form-builder/e05-ops-recovery/validate', ['name' => 'Test'])
        ->assertStatus(403)
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value);

    $this->actingAs($userB)
        ->withHeaders(['X-Form-Context-Token' => $tokenForA])
        ->postJson('/_form-builder/e05-ops-recovery/fields/name/lookup', ['value' => 'Test'])
        ->assertStatus(403)
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value);
});

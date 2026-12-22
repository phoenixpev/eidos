<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Access\FormAccess;
use Eidos\Forms\Access\FormAccessContext;
use Eidos\Forms\Access\FormAccessStatus;
use Eidos\Forms\Access\ImportReport;
use Eidos\Forms\Access\InvitationAccessGate;
use Eidos\Forms\Access\InvitationManager;
use Eidos\Forms\Access\Models\FormInvitation;
use Eidos\Forms\Access\Models\FormSubmissionClaim;
use Eidos\Forms\Access\Notifications\FormInvitationNotification;
use Eidos\Forms\BotDetection\BotDetectionContext;
use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\Events\FormInvitationCreated;
use Eidos\Forms\Events\FormInvitationOpened;
use Eidos\Forms\Events\FormInvitationRedeemed;
use Eidos\Forms\Events\FormInvitationRevoked;
use Eidos\Forms\Events\FormInvitationSent;
use Eidos\Forms\Events\FormUnlocked;
use Eidos\Forms\Events\FormUnlockFailed;
use Eidos\Forms\Events\FormUnlockLockedOut;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Middleware\HandleFormInvitation;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Submissions\SubmissionStore;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    Cache::flush();
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    FormBuilder::resolveTenantUsing(null);
    FormBuilder::botDetectionManager()->clearFake();

    E05AccessPasswordForm::$hashResolver = null;
    E05AccessPasswordForm::$maxAttempts = 3;
    E05AccessPasswordForm::$formWideThreshold = 200;
    E05AccessPasswordForm::$unlockResponse = 'schema';

    E05AccessPasswordBotForm::$hash = null;
    E05AccessPasswordBotForm::$formWideThreshold = 2;
    E05AccessPasswordBotForm::$observeOnly = false;
    E05AccessPasswordBotForm::$skipAlways = false;

    E05AccessInviteForm::$allowResend = true;
    E05AccessInviteForm::$lockPrefilled = true;
    E05AccessInviteForm::$handledData = [];

    E05AccessClaimForm::$requireVerification = false;
    E05AccessClaimForm::$throwInHandle = false;
    E05AccessClaimForm::$handledData = [];
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    FormBuilder::resolveTenantUsing(null);
    FormBuilder::botDetectionManager()->clearFake();
});

final class E05AccessPasswordForm extends AbstractForm
{
    public static ?Closure $hashResolver = null;

    public static int $maxAttempts = 3;

    public static int $formWideThreshold = 200;

    public static string $unlockResponse = 'schema';

    public function id(): string
    {
        return 'e05-access-password';
    }

    public function configure(FormConfig $config): void
    {
        $resolver = self::$hashResolver;
        $hash = $resolver !== null
            ? static fn (): ?string => $resolver()
            : null;

        $gate = FormAccess::password($hash)
            ->lockout(self::$maxAttempts, 900)
            ->formWideThreshold(self::$formWideThreshold, 900)
            ->remember(60)
            ->lockedView('Restricted Area', 'Please enter the shared password.')
            ->unlockResponse(self::$unlockResponse);

        $config
            ->endpoint('/__e05-access-password', 'POST')
            ->withoutBotDetection()
            ->access($gate);
    }

    public function schema(): array
    {
        return [
            TextInput::make('secret_notes')->label('Secret Notes')->required(),
            TextInput::make('ssn_number')->label('SSN Number'),
            TextInput::make('salary_amount')->label('Salary Amount'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return ['ok' => true, 'data' => $data];
    }
}

final class E05AccessPasswordBotForm extends AbstractForm
{
    public static ?string $hash = null;

    public static int $formWideThreshold = 2;

    public static bool $observeOnly = false;

    public static bool $skipAlways = false;

    public function id(): string
    {
        return 'e05-access-password-bot';
    }

    public function configure(FormConfig $config): void
    {
        $gate = FormAccess::password(self::$hash)
            ->lockout(5, 900)
            ->formWideThreshold(self::$formWideThreshold, 900)
            ->unlockResponse('reload');

        $stack = BotDetectionStack::make()
            ->use('fake')
            ->protect(['access_unlock' => 'token']);

        if (self::$observeOnly) {
            $stack->observeOnly(true);
        }

        if (self::$skipAlways) {
            $stack->skipWhen(static fn (BotDetectionContext $context): bool => true);
        }

        $config
            ->endpoint('/__e05-access-password-bot', 'POST')
            ->botDetection($stack)
            ->access($gate);
    }

    public function schema(): array
    {
        return [
            TextInput::make('confidential_code')->label('Confidential Code')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return ['ok' => true, 'data' => $data];
    }
}

final class E05AccessInviteForm extends AbstractForm
{
    public static bool $allowResend = true;

    public static bool $lockPrefilled = true;

    /** @var array<string, mixed> */
    public static array $handledData = [];

    public function id(): string
    {
        return 'e05-access-invite';
    }

    public function configure(FormConfig $config): void
    {
        $gate = FormAccess::invitations()
            ->landingRoute('e05.access.invite.landing')
            ->maxSubmissionsPerInvite(1)
            ->prefill([
                'email' => 'email',
                'name' => 'name',
                'attributes.role' => 'role',
            ])
            ->lockPrefilled(self::$lockPrefilled)
            ->allowSelfServiceResend(self::$allowResend)
            ->lockedView('Invite Only', 'Open your personal invitation link.');

        $config
            ->endpoint('/__e05-access-invite', 'POST')
            ->withoutBotDetection()
            ->storeSubmissions(true)
            ->idempotency(false)
            ->access($gate);
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')->label('Email')->email()->required(),
            TextInput::make('name')->label('Name')->required(),
            TextInput::make('role')->label('Role')->required(),
            TextInput::make('comment')->label('Comment'),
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

final class E05AccessClaimForm extends AbstractForm
{
    public static bool $requireVerification = false;

    public static bool $throwInHandle = false;

    /** @var array<string, mixed> */
    public static array $handledData = [];

    public function id(): string
    {
        return 'e05-access-claim';
    }

    public function configure(FormConfig $config): void
    {
        $constraint = FormAccess::onePerEmail('email');
        if (! self::$requireVerification) {
            $constraint->allowUnverified();
        }

        $config
            ->endpoint('/__e05-access-claim', 'POST')
            ->withoutBotDetection()
            ->storeSubmissions(true)
            ->idempotency(false)
            ->access($constraint);
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')->label('Email')->email()->required(),
            TextInput::make('note')->label('Note'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        if (self::$throwInHandle) {
            throw new RuntimeException('Simulated persistence failure after claim.');
        }

        /** @var array<string, mixed> $normalized */
        $normalized = is_array($data) ? $data : [];
        self::$handledData = $normalized;

        return ['ok' => true, 'data' => $normalized];
    }
}

function e05AccessUser(string $email = 'e05-user@example.test', string $role = 'user'): TestUser
{
    return TestUser::query()->create([
        'name' => 'E05 Access User',
        'email' => $email,
        'role' => $role,
    ]);
}

function e05AccessRequest(?TestUser $user = null, ?Store $session = null, string $ip = '203.0.113.10'): Request
{
    $request = Request::create('/e05-access', 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);
    $resolvedSession = $session ?? new Store('test', new ArraySessionHandler(120), 'sess_e05_access');
    if (! $resolvedSession->isStarted()) {
        $resolvedSession->start();
    }
    $request->setLaravelSession($resolvedSession);

    if ($user !== null) {
        $request->setUserResolver(static fn (): TestUser => $user);
    }

    return $request;
}

function e05AccessRegisterInviteLandingRoute(): void
{
    Route::get('/__e05-invite-landing', static fn (): string => 'invite-landing-ok')
        ->middleware(['web', HandleFormInvitation::class.':'.E05AccessInviteForm::class])
        ->name('e05.access.invite.landing');
}

it('leaks zero field names or structure when password-gated form is locked and enforces locked context token rules', function (): void {
    $hash = Hash::make('correct-horse');
    E05AccessPasswordForm::$hashResolver = static fn (): string => $hash;
    FormBuilder::register(E05AccessPasswordForm::class);

    $user = e05AccessUser('pw-locked@example.test');
    $request = e05AccessRequest($user);
    $schemaToken = FormBuilder::schemaToken(E05AccessPasswordForm::class, null, $request);

    $response = $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $schemaToken])
        ->getJson('/_form-builder/e05-access-password/schema')
        ->assertOk();

    $payload = $response->json();
    $encoded = json_encode($payload, JSON_THROW_ON_ERROR);

    expect($payload['schema'])->toBe([])
        ->and($payload['initialValues'])->toBe([])
        ->and($payload['readOnlyValues'])->toBe([])
        ->and($payload['access']['state'])->toBe('locked')
        ->and($payload['access']['gate'])->toBe('password')
        ->and($payload['access']['reason'])->toBe('password_required')
        ->and($payload['access']['title'])->toBe('Restricted Area')
        ->and($payload['access']['message'])->toBe('Please enter the shared password.')
        ->and($payload['access']['unlockEndpoint'])->toEndWith('/_form-builder/e05-access-password/access/unlock')
        ->and($encoded)->not->toContain('secret_notes')
        ->and($encoded)->not->toContain('Secret Notes')
        ->and($encoded)->not->toContain('ssn_number')
        ->and($encoded)->not->toContain('salary_amount');

    $lockedToken = $payload['contextToken'];
    expect($lockedToken)->toBeString();

    // ContextSigner::verify() defaults allowLocked: false.
    expect(static fn () => ContextSigner::verify($lockedToken, $request, 'e05-access-password'))
        ->toThrow(InvalidContextTokenException::class);

    try {
        ContextSigner::verify($lockedToken, $request, 'e05-access-password');
    } catch (InvalidContextTokenException $exception) {
        expect($exception->errorCode)->toBe(FormErrorCode::AccessLocked->value)
            ->and($exception->statusCode)->toBe(403);
    }

    $verifiedLocked = ContextSigner::verify($lockedToken, $request, 'e05-access-password', allowLocked: true);
    expect($verifiedLocked->locked)->toBeTrue();

    // Standard HTTP endpoints reject locked tokens with 403 access_locked.
    $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $lockedToken])
        ->postJson('/_form-builder/e05-access-password/validate', ['secret_notes' => 'hi'])
        ->assertStatus(403)
        ->assertJsonPath('error', FormErrorCode::AccessLocked->value);

    $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $lockedToken])
        ->postJson('/_form-builder/e05-access-password/fields/secret_notes/lookup', ['value' => 'abc'])
        ->assertStatus(403)
        ->assertJsonPath('error', FormErrorCode::AccessLocked->value);

    // schema_load endpoint still accepts locked tokens.
    $this->actingAs($user)
        ->withHeaders(['X-Form-Context-Token' => $lockedToken])
        ->getJson('/_form-builder/e05-access-password/schema')
        ->assertOk()
        ->assertJsonPath('access.state', 'locked');

    expect(FormAccess::password($hash)->hasValidHashFormat())->toBeTrue()
        ->and(FormAccess::password('plaintext-not-a-hash')->hasValidHashFormat())->toBeFalse()
        ->and(FormAccess::password('')->hasValidHashFormat())->toBeFalse()
        ->and(FormAccess::password(null)->hasValidHashFormat())->toBeFalse()
        ->and(FormAccess::password(static fn (): string => $hash)->hasValidHashFormat())->toBeFalse();
});

it('checks per-IP lockout before Hash::check and emits zero-PII lockout events', function (): void {
    Event::fake([FormUnlockFailed::class, FormUnlockLockedOut::class]);

    $plainPassword = 'ultra-secret-password-42';
    $hash = Hash::make($plainPassword);
    E05AccessPasswordForm::$hashResolver = static fn (): string => $hash;
    E05AccessPasswordForm::$maxAttempts = 3;
    FormBuilder::register(E05AccessPasswordForm::class);

    $user = e05AccessUser('pw-lockout@example.test');
    $request = e05AccessRequest($user, ip: '203.0.113.20');
    $lockedToken = E05AccessPasswordForm::make()->toInertiaProps($request)['contextToken'];

    // First 3 wrong attempts decrement attemptsRemaining and trigger lockout on attempt 3.
    foreach ([2, 1, 0] as $expectedRemaining) {
        $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])
            ->withHeaders(['X-Form-Context-Token' => $lockedToken])
            ->postJson('/_form-builder/e05-access-password/access/unlock', ['password' => 'wrong-pass'])
            ->assertStatus(403)
            ->assertJsonPath('error', FormErrorCode::AccessPasswordInvalid->value)
            ->assertJsonPath('details.attemptsRemaining', $expectedRemaining);
    }

    Event::assertDispatchedTimes(FormUnlockFailed::class, 3);
    Event::assertDispatched(FormUnlockLockedOut::class, static fn (FormUnlockLockedOut $event): bool => $event->scope === 'ip');

    // Attempt 4 (even with the correct password) must return 429 BEFORE invoking Hash::check().
    Hash::shouldReceive('check')->never();

    $lockedOutResponse = $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])
        ->withHeaders(['X-Form-Context-Token' => $lockedToken])
        ->postJson('/_form-builder/e05-access-password/access/unlock', ['password' => $plainPassword])
        ->assertStatus(429)
        ->assertJsonPath('error', FormErrorCode::RateLimited->value)
        ->assertJsonPath('details.reason', 'locked_out');

    expect($lockedOutResponse->headers->get('Retry-After'))->not->toBeNull();

    Event::assertDispatched(FormUnlockFailed::class, static function (FormUnlockFailed $event) use ($plainPassword, $hash): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return ! str_contains($json, 'wrong-pass')
            && ! str_contains($json, $plainPassword)
            && ! str_contains($json, $hash)
            && ! str_contains($json, '203.0.113.20');
    });

    Event::assertDispatched(FormUnlockLockedOut::class, static function (FormUnlockLockedOut $event): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return ! str_contains($json, '203.0.113.20');
    });
});

it('regenerates the session on password unlock, returns unlocked schema, and emits zero-PII FormUnlocked event', function (): void {
    Event::fake([FormUnlocked::class]);

    $plainPassword = 'ultra-secret-password-42';
    $hash = Hash::make($plainPassword);
    E05AccessPasswordForm::$hashResolver = static fn (): string => $hash;
    E05AccessPasswordForm::$maxAttempts = 3;
    FormBuilder::register(E05AccessPasswordForm::class);

    $user = e05AccessUser('pw-unlock@example.test');
    $this->startSession();
    $oldSessionId = session()->getId();

    $request = e05AccessRequest($user, ip: '203.0.113.21');
    $lockedToken = E05AccessPasswordForm::make()->toInertiaProps($request)['contextToken'];

    $unlockResponse = $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.21'])
        ->withHeaders(['X-Form-Context-Token' => $lockedToken])
        ->postJson('/_form-builder/e05-access-password/access/unlock', ['password' => $plainPassword])
        ->assertOk()
        ->assertJsonPath('granted', true)
        ->assertJsonPath('reload', false);

    expect((string) $unlockResponse->headers->get('Cache-Control'))->toContain('no-store')
        ->and($unlockResponse->headers->get('X-Form-Session-Expires'))->not->toBeNull()
        ->and(session()->getId())->not->toBe($oldSessionId)
        ->and(json_encode($unlockResponse->json('schema'), JSON_THROW_ON_ERROR))->toContain('secret_notes');

    Event::assertDispatched(FormUnlocked::class, static function (FormUnlocked $event) use ($plainPassword, $hash): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return $event->gate === 'password'
            && ! str_contains($json, $plainPassword)
            && ! str_contains($json, $hash)
            && ! str_contains($json, '203.0.113.21');
    });
});

it('invalidates active session and headless password grants when the stored hash rotates', function (): void {
    $currentHash = Hash::make('password-v1');
    $gate = FormAccess::password(static function () use (&$currentHash): string {
        return $currentHash;
    })->remember(60);

    $session = new Store('test', new ArraySessionHandler(120), 'sess_rotation');
    $session->start();
    $context = new FormAccessContext(
        formKey: 'e05-rotation-form',
        tenantId: 'tenant-1',
        request: e05AccessRequest(null, $session, '203.0.113.50'),
    );

    $gate->attemptUnlock($context, 'password-v1');
    $headlessGrant = $gate->issueHeadlessGrant($context);

    expect($headlessGrant)->toBeString()
        ->and($gate->resolve($context)->isGranted())->toBeTrue();

    $headlessContext = new FormAccessContext(
        formKey: 'e05-rotation-form',
        tenantId: 'tenant-1',
        request: Request::create('/headless', 'GET'),
        accessGrantHeader: $headlessGrant,
    );
    expect($gate->resolve($headlessContext)->isGranted())->toBeTrue();

    // Rotate password hash: both session grant and headless grant fingerprints must immediately fail.
    $currentHash = Hash::make('password-v2');

    expect($gate->resolve($context)->status)->toBe(FormAccessStatus::Locked)
        ->and($gate->resolve($context)->reason)->toBe('password_required')
        ->and($gate->resolve($headlessContext)->status)->toBe(FormAccessStatus::Locked)
        ->and($gate->resolve($headlessContext)->reason)->toBe('password_required');

    // Cross-form and cross-tenant headless grants must also be rejected.
    $wrongFormContext = new FormAccessContext(
        formKey: 'other-form',
        tenantId: 'tenant-1',
        request: Request::create('/headless', 'GET'),
        accessGrantHeader: $headlessGrant,
    );
    expect($gate->resolve($wrongFormContext)->status)->toBe(FormAccessStatus::Locked);
});

it('escalates to mandatory E04 bot token after form-wide threshold and rejects skipped or observed verdicts', function (): void {
    Event::fake([FormUnlockLockedOut::class]);

    $plainPassword = 'threshold-password';
    $hash = Hash::make($plainPassword);
    E05AccessPasswordBotForm::$hash = $hash;
    E05AccessPasswordBotForm::$formWideThreshold = 2;
    FormBuilder::register(E05AccessPasswordBotForm::class);

    $user = e05AccessUser('pw-bot@example.test');
    $token = E05AccessPasswordBotForm::make()->toInertiaProps(e05AccessRequest($user))['contextToken'];

    $fakeBot = FormBuilder::botDetectionManager()->fake();
    $fakeBot->pass('fake');

    // Trigger 2 failed unlocks from 2 distinct IPs so neither IP is locked out individually.
    foreach (['198.51.100.1', '198.51.100.2'] as $ip) {
        $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->withHeaders(['X-Form-Context-Token' => $token])
            ->postJson('/_form-builder/e05-access-password-bot/access/unlock', ['password' => 'bad-pw'])
            ->assertStatus(403);
    }

    // 1. A skipped bot verdict MUST be rejected with 422 bot_check_failed (token_required).
    E05AccessPasswordBotForm::$skipAlways = true;
    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '198.51.100.3'])
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e05-access-password-bot/access/unlock', ['password' => $plainPassword])
        ->assertStatus(422)
        ->assertJsonPath('error', FormErrorCode::BotCheckFailed->value)
        ->assertJsonPath('details.reason', 'token_required');

    // 2. An observed-only bot verdict MUST be rejected with 422 bot_check_failed (token_required).
    E05AccessPasswordBotForm::$skipAlways = false;
    E05AccessPasswordBotForm::$observeOnly = true;
    $fakeBot->reset()->fail('fake', 'fake.low_score');

    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '198.51.100.4'])
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e05-access-password-bot/access/unlock', [
            'password' => $plainPassword,
            BotDetectionGuard::RESERVED_INPUT_KEY => ['v' => 1, 'detectors' => ['fake' => ['token' => 'fake-pass']]],
        ])
        ->assertStatus(422)
        ->assertJsonPath('error', FormErrorCode::BotCheckFailed->value)
        ->assertJsonPath('details.reason', 'token_required');

    Event::assertDispatched(FormUnlockLockedOut::class, static fn (FormUnlockLockedOut $event): bool => $event->scope === 'form');

    // 3. A genuine non-skipped, non-observed pass allows unlocking.
    E05AccessPasswordBotForm::$observeOnly = false;
    $fakeBot->reset()->pass('fake');

    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '198.51.100.5'])
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e05-access-password-bot/access/unlock', [
            'password' => $plainPassword,
            BotDetectionGuard::RESERVED_INPUT_KEY => ['v' => 1, 'detectors' => ['fake' => ['token' => 'fake-pass']]],
        ])
        ->assertOk()
        ->assertJsonPath('granted', true);
});

it('generates password hashes and rejects empty or mismatched input in form-builder:hash-password', function (): void {
    $this->artisan('form-builder:hash-password')
        ->expectsQuestion('Enter the form access password', '')
        ->expectsOutput('Password must not be empty.')
        ->assertExitCode(1);

    $this->artisan('form-builder:hash-password')
        ->expectsQuestion('Enter the form access password', 'matching-secret')
        ->expectsQuestion('Confirm the form access password', 'different-secret')
        ->expectsOutput('Passwords do not match.')
        ->assertExitCode(1);

    $this->artisan('form-builder:hash-password')
        ->expectsQuestion('Enter the form access password', 's3cr3t-pass!')
        ->expectsQuestion('Confirm the form access password', 's3cr3t-pass!')
        ->expectsOutputToContain('$')
        ->assertExitCode(0);
});

it('stores invitation tokens SHA-256 hashed with encrypted PII and emits zero-PII invitation events', function (): void {
    Event::fake([FormInvitationCreated::class, FormInvitationSent::class]);
    Notification::fake();
    e05AccessRegisterInviteLandingRoute();

    $manager = app(InvitationManager::class)->forForm(
        formKey: 'e05-access-invite',
        tenantId: 'tenant-inv',
        landingRoute: 'e05.access.invite.landing',
    );

    $invitation = $manager->create(
        email: 'Alice.Invitee@Example.TEST',
        name: 'Alice Invitee',
        attributes: ['role' => 'reviewer'],
        maxSubmissions: 1,
    );

    $plainToken = $invitation->plainToken();
    expect($plainToken)->toBeString()
        ->and(strlen((string) $plainToken))->toBe(48)
        ->and($invitation->token_hash)->toBe(hash('sha256', (string) $plainToken))
        ->and($invitation->email)->toBe('alice.invitee@example.test');

    // Raw DB row must not contain plaintext email, name, or token.
    $raw = DB::table('form_invitations')->where('id', $invitation->id)->first();
    expect($raw)->not->toBeNull();
    expect((string) $raw->token_hash)->toBe(hash('sha256', (string) $plainToken))
        ->and((string) $raw->email)->not->toContain('alice.invitee@example.test')
        ->and((string) $raw->name)->not->toContain('Alice Invitee')
        ->and((string) $raw->attributes)->not->toContain('reviewer');

    expect($invitation->toArray())->not->toHaveKeys(['email', 'email_hash', 'name', 'attributes', 'token_hash']);
    expect($manager->findByToken((string) $plainToken)?->id)->toBe($invitation->id)
        ->and($manager->findByToken('wrong-token-value'))->toBeNull();

    $signedUrl = $invitation->url();
    expect($signedUrl)->toBeString()
        ->and((string) $signedUrl)->toContain('invite='.$plainToken)
        ->and((string) $signedUrl)->toContain('signature=');

    $invitation->send();

    Notification::assertSentOnDemand(
        FormInvitationNotification::class,
        static function (FormInvitationNotification $notification, array $channels, object $notifiable): bool {
            return in_array('mail', $channels, true)
                && property_exists($notifiable, 'routes')
                && ($notifiable->routes['mail'] ?? null) === 'alice.invitee@example.test';
        },
    );

    $invitation->refresh();
    expect($invitation->send_count)->toBe(1)
        ->and($invitation->last_sent_at)->not->toBeNull();

    Event::assertDispatched(FormInvitationCreated::class, static function (FormInvitationCreated $event) use ($plainToken): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return ! str_contains($json, 'alice.invitee@example.test')
            && ! str_contains($json, 'Alice Invitee')
            && ! str_contains($json, (string) $plainToken);
    });

    Event::assertDispatched(FormInvitationSent::class, static function (FormInvitationSent $event) use ($plainToken, $signedUrl): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return $event->sendCount === 1
            && ! str_contains($json, 'alice.invitee@example.test')
            && ! str_contains($json, (string) $plainToken)
            && ! str_contains($json, (string) $signedUrl);
    });
});

it('strips invite, signature, and expires query params via 303 redirect in HandleFormInvitation', function (): void {
    Event::fake([FormInvitationOpened::class]);
    e05AccessRegisterInviteLandingRoute();

    $manager = app(InvitationManager::class)->forForm(
        formKey: 'e05-access-invite',
        landingRoute: 'e05.access.invite.landing',
        routeParams: ['ref' => 'newsletter'],
    );

    $invitation = $manager->create(email: 'landing@example.test', name: 'Landing User');
    $signedUrl = (string) $invitation->url();

    $response = $this->get($signedUrl)
        ->assertStatus(303)
        ->assertHeader('Referrer-Policy', 'same-origin');

    $location = (string) $response->headers->get('Location');
    expect($location)->not->toContain('invite=')
        ->and($location)->not->toContain('signature=')
        ->and($location)->not->toContain('expires=')
        ->and($location)->toContain('ref=newsletter');

    $grantKey = FormAccess::sessionGrantKey('e05-access-invite', InvitationAccessGate::GATE_KEY);
    expect(session()->get($grantKey))->toBeArray()
        ->and(session()->get($grantKey)['invitation_id'] ?? null)->toBe($invitation->id);

    $invitation->refresh();
    expect($invitation->status)->toBe(FormInvitation::STATUS_OPENED)
        ->and($invitation->opened_at)->not->toBeNull();

    Event::assertDispatched(FormInvitationOpened::class, static function (FormInvitationOpened $event) use ($invitation): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return $event->invitationId === $invitation->id
            && ! str_contains($json, 'landing@example.test')
            && ! str_contains($json, (string) $invitation->plainToken());
    });

    // Tampered signature redirects 303 stripping query params and flashes invitation_invalid.
    $badUrl = $signedUrl.'tampered';
    $this->flushSession();
    $this->get($badUrl)
        ->assertStatus(303)
        ->assertHeader('Referrer-Policy', 'same-origin');

    expect(session()->get($grantKey))->toBeNull()
        ->and(session()->get(FormAccess::invitationErrorKey('e05-access-invite')))->toBe('invitation_invalid');

    // Request without ?invite passes through untouched.
    $this->get('/__e05-invite-landing?foo=bar')
        ->assertOk()
        ->assertSee('invite-landing-ok');
});

it('redeems max_submissions=1 invitations safely once and rejects expired, revoked, or cross-tenant records', function (): void {
    Event::fake([FormInvitationRedeemed::class, FormInvitationRevoked::class]);

    $manager = app(InvitationManager::class)->forForm(formKey: 'e05-access-invite', tenantId: 'tenant-1');
    $invitation = $manager->create(email: 'single@example.test', maxSubmissions: 1);

    $redeemed = $manager->redeem($invitation->id, 'e05-access-invite', 'tenant-1', '01J00000000000000000000001');
    expect($redeemed->submissions_count)->toBe(1)
        ->and($redeemed->status)->toBe(FormInvitation::STATUS_SUBMITTED)
        ->and($redeemed->last_submission_id)->toBe('01J00000000000000000000001');

    Event::assertDispatched(FormInvitationRedeemed::class, static function (FormInvitationRedeemed $event): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return $event->submissionsCount === 1
            && ! str_contains($json, 'single@example.test');
    });

    // Second redemption must fail with invitation_used.
    try {
        $manager->redeem($invitation->id, 'e05-access-invite', 'tenant-1', '01J00000000000000000000002');
        $this->fail('Expected second redemption to throw FormBuilderException.');
    } catch (FormBuilderException $exception) {
        expect($exception->errorCode)->toBe(FormErrorCode::InvitationInvalid->value)
            ->and($exception->statusCode)->toBe(422)
            ->and($exception->details['reason'] ?? null)->toBe('invitation_used');
    }

    // Cross-tenant redemption must fail with invitation_invalid.
    try {
        $manager->redeem($invitation->id, 'e05-access-invite', 'tenant-other', '01J00000000000000000000003');
        $this->fail('Expected cross-tenant redemption to throw FormBuilderException.');
    } catch (FormBuilderException $exception) {
        expect($exception->details['reason'] ?? null)->toBe('invitation_invalid');
    }

    // Expired invitation rejected.
    $expired = $manager->create(
        email: 'expired@example.test',
        expiresAt: CarbonImmutable::now('UTC')->subMinute(),
    );
    try {
        $manager->redeem($expired->id, 'e05-access-invite', 'tenant-1');
        $this->fail('Expected expired redemption to throw FormBuilderException.');
    } catch (FormBuilderException $exception) {
        expect($exception->details['reason'] ?? null)->toBe('invitation_expired');
    }

    // Revoked invitation rejected and emits zero-PII FormInvitationRevoked.
    $revoked = $manager->create(email: 'revoked@example.test');
    $manager->revoke($revoked);
    expect($revoked->refresh()->isRevoked())->toBeTrue();

    Event::assertDispatched(FormInvitationRevoked::class, static function (FormInvitationRevoked $event) use ($revoked): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return $event->invitationId === $revoked->id
            && ! str_contains($json, 'revoked@example.test');
    });

    try {
        $manager->redeem($revoked->id, 'e05-access-invite', 'tenant-1');
        $this->fail('Expected revoked redemption to throw FormBuilderException.');
    } catch (FormBuilderException $exception) {
        expect($exception->details['reason'] ?? null)->toBe('invitation_revoked');
    }

    // Exact gate method contract check.
    expect(FormAccess::invitations()->shouldLockPrefilled())->toBeFalse()
        ->and(FormAccess::invitations()->lockPrefilled()->shouldLockPrefilled())->toBeTrue();
});

it('overwrites tampered prefilled fields in InvitationManager::applyPrefill and end-to-end session invitation submit', function (): void {
    e05AccessRegisterInviteLandingRoute();
    FormBuilder::register(E05AccessInviteForm::class);

    $manager = app(InvitationManager::class)->forForm(
        formKey: 'e05-access-invite',
        landingRoute: 'e05.access.invite.landing',
    );

    $invitation = $manager->create(
        email: 'prefill@example.test',
        name: 'Locked Name',
        attributes: ['role' => 'reviewer'],
        maxSubmissions: 1,
    );

    // Direct applyPrefill unit check: lockPrefilled=true overwrites tampered fields; false fills only missing.
    $lockedResult = $manager->applyPrefill(
        input: ['email' => 'attacker@evil.test', 'name' => 'Mallory', 'role' => 'admin', 'comment' => 'hi'],
        invitation: $invitation,
        prefillMap: ['email' => 'email', 'name' => 'name', 'attributes.role' => 'role'],
        lockPrefilled: true,
    );
    expect($lockedResult)->toBe([
        'email' => 'prefill@example.test',
        'name' => 'Locked Name',
        'role' => 'reviewer',
        'comment' => 'hi',
    ]);

    $unlockedResult = $manager->applyPrefill(
        input: ['email' => 'custom@example.test'],
        invitation: $invitation,
        prefillMap: ['email' => 'email', 'name' => 'name'],
        lockPrefilled: false,
    );
    expect($unlockedResult)->toBe([
        'email' => 'custom@example.test',
        'name' => 'Locked Name',
    ]);

    // End-to-end session grant flow through SchemaSerializer and AbstractForm::submit().
    $session = new Store('test', new ArraySessionHandler(120), 'sess_inv_submit');
    $session->start();
    $session->put(FormAccess::sessionGrantKey('e05-access-invite', InvitationAccessGate::GATE_KEY), [
        'invitation_id' => $invitation->id,
        'exp' => CarbonImmutable::now('UTC')->addHour()->getTimestamp(),
    ]);

    $user = e05AccessUser('inv-submit-user@example.test');
    $form = E05AccessInviteForm::make();
    $props = $form->toInertiaProps(e05AccessRequest($user, $session));

    expect($props['initialValues']['email'] ?? null)->toBe('prefill@example.test')
        ->and($props['initialValues']['name'] ?? null)->toBe('Locked Name')
        ->and($props['initialValues']['role'] ?? null)->toBe('reviewer');

    $contextToken = $props['contextToken'];
    $payload = ContextSigner::verify($contextToken, e05AccessRequest($user, $session), 'e05-access-invite');
    expect($payload->invitationId)->toBe($invitation->id);

    $submitRequest = Request::create('/__e05-access-invite', 'POST', [
        'contextToken' => $contextToken,
        'email' => 'attacker@evil.test',
        'name' => 'Tampered Name',
        'role' => 'super-admin',
        'comment' => 'Submitted comment',
    ]);
    $submitRequest->headers->set('Accept', 'application/json');
    $submitRequest->setLaravelSession($session);
    $submitRequest->setUserResolver(static fn (): TestUser => $user);

    $form->submit($submitRequest);

    expect(E05AccessInviteForm::$handledData['email'] ?? null)->toBe('prefill@example.test')
        ->and(E05AccessInviteForm::$handledData['name'] ?? null)->toBe('Locked Name')
        ->and(E05AccessInviteForm::$handledData['role'] ?? null)->toBe('reviewer');

    $invitation->refresh();
    expect($invitation->submissions_count)->toBe(1)
        ->and($invitation->status)->toBe(FormInvitation::STATUS_SUBMITTED);
});

it('returns identical 202 responses from invitations/resend regardless of email existence, cooldown, or status', function (): void {
    Notification::fake();
    e05AccessRegisterInviteLandingRoute();
    config()->set('form-builder.access.invitations.resend_cooldown_seconds', 300);
    FormBuilder::register(E05AccessInviteForm::class);

    $manager = app(InvitationManager::class)->forForm(
        formKey: 'e05-access-invite',
        landingRoute: 'e05.access.invite.landing',
    );

    $eligible = $manager->create(email: 'eligible@example.test');
    $originalHash = $eligible->token_hash;

    $revoked = $manager->create(email: 'revoked-resend@example.test');
    $manager->revoke($revoked);

    $user = e05AccessUser('resend-actor@example.test');
    $lockedToken = E05AccessInviteForm::make()->toInertiaProps(e05AccessRequest($user))['contextToken'];

    $responses = [];
    $cases = [
        'eligible@example.test',
        'eligible@example.test', // inside cooldown
        'missing@example.test',
        'revoked-resend@example.test',
        'not-an-email',
    ];

    foreach ($cases as $index => $email) {
        $resp = $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.($index + 1)])
            ->withHeaders(['X-Form-Context-Token' => $lockedToken])
            ->postJson('/_form-builder/e05-access-invite/invitations/resend', ['email' => $email])
            ->assertStatus(202);
        expect((string) $resp->headers->get('Cache-Control'))->toContain('no-store');

        $responses[] = $resp->getContent();
    }

    // All 5 responses must be byte-for-byte identical.
    expect(array_unique($responses))->toHaveCount(1);

    // Only the first eligible send rotated the token hash and dispatched a notification.
    $eligible->refresh();
    expect($eligible->token_hash)->not->toBe($originalHash)
        ->and($eligible->send_count)->toBe(1);

    Notification::assertSentOnDemandTimes(FormInvitationNotification::class, 1);

    // When allowSelfServiceResend is disabled, endpoint returns 403 forbidden.
    // Advance past the 5/min invitation-resend throttle window so the 6th request hits authorization, not 429.
    $this->travel(61)->seconds();
    E05AccessInviteForm::$allowResend = false;
    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '192.0.2.50'])
        ->withHeaders(['X-Form-Context-Token' => $lockedToken])
        ->postJson('/_form-builder/e05-access-invite/invitations/resend', ['email' => 'eligible@example.test'])
        ->assertStatus(403)
        ->assertJsonPath('error', FormErrorCode::Forbidden->value);
});

it('imports invitations from CSV with ImportReport counts, duplicate skipping, and invalid row reporting', function (): void {
    Notification::fake();
    e05AccessRegisterInviteLandingRoute();

    $manager = app(InvitationManager::class)->forForm(
        formKey: 'e05-access-invite',
        landingRoute: 'e05.access.invite.landing',
    );
    $manager->create(email: 'existing@example.test', name: 'Existing User');

    $csvPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'e05_invites_'.uniqid('', true).'.csv';
    $csv = "\xEF\xBB\xBFemail,name,department\n"
        ."first@example.test,First User,Engineering\n"
        ."FIRST@EXAMPLE.TEST,Duplicate Upper,Sales\n"
        ."existing@example.test,Already In Db,Ops\n"
        ."not-valid-email,Bad Row,QA\n"
        ."second@example.test,Second User,Design\n";
    file_put_contents($csvPath, $csv);

    try {
        $report = $manager->import(
            csvPath: $csvPath,
            map: ['email' => 'email', 'name' => 'name', 'department' => 'department'],
            send: true,
        );

        expect($report)->toBeInstanceOf(ImportReport::class)
            ->and($report->created)->toBe(2)
            ->and($report->skippedDuplicates)->toBe(2)
            ->and($report->invalid)->toHaveCount(1)
            ->and($report->invalid[0]['row'])->toBe(5)
            ->and($report->toArray())->toHaveKeys(['created', 'skippedDuplicates', 'invalid']);

        $first = $manager->findByEmail('first@example.test');
        expect($first)->not->toBeNull()
            ->and($first?->getAttribute('attributes'))->toBe(['department' => 'Engineering']);

        Notification::assertSentOnDemandTimes(FormInvitationNotification::class, 2);
    } finally {
        @unlink($csvPath);
    }
});

it('enforces atomic one-per-email and one-per-phone claims, rollback cleanup, and SubmissionDeleted release', function (): void {
    // 1. Direct atomic claims, Gmail canonicalization, phone normalization, and tenant isolation.
    $emailConstraint = FormAccess::onePerEmail('email')->canonicalizeGmail();
    $claim = $emailConstraint->claim('e05-claims', 'tenant-a', 'Alice.Smith+promo@googlemail.com', '01J00000000000000000000010');
    expect($claim)->toBeInstanceOf(FormSubmissionClaim::class)
        ->and($emailConstraint->existsForValue('e05-claims', 'tenant-a', 'alicesmith@gmail.com'))->toBeTrue()
        ->and($emailConstraint->existsForValue('e05-claims', 'tenant-b', 'alicesmith@gmail.com'))->toBeFalse();

    try {
        $emailConstraint->claim('e05-claims', 'tenant-a', 'alicesmith@gmail.com');
        $this->fail('Expected duplicate email claim to throw FormBuilderException.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(422)
            ->and($exception->details['reason'] ?? null)->toBe('already_submitted')
            ->and($exception->details['field'] ?? null)->toBe('email');
    }

    $phoneConstraint = FormAccess::onePerPhone('phone');
    $phoneConstraint->claim('e05-claims', 'tenant-a', '+44 20 7946 0958');
    expect($phoneConstraint->existsForValue('e05-claims', 'tenant-a', '+442079460958'))->toBeTrue();

    // 2. Rollback cleanup when handle() throws during AbstractForm::submit().
    FormBuilder::register(E05AccessClaimForm::class);
    $user = e05AccessUser('claim-user@example.test');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_claim');
    $session->start();

    E05AccessClaimForm::$requireVerification = false;
    E05AccessClaimForm::$throwInHandle = true;

    $form = E05AccessClaimForm::make();
    $token = $form->toInertiaProps(e05AccessRequest($user, $session))['contextToken'];

    $failingRequest = Request::create('/__e05-access-claim', 'POST', [
        'contextToken' => $token,
        'email' => 'rollback@example.test',
        'note' => 'will fail',
    ]);
    $failingRequest->headers->set('Accept', 'application/json');
    $failingRequest->setLaravelSession($session);
    $failingRequest->setUserResolver(static fn (): TestUser => $user);

    expect(static fn () => $form->submit($failingRequest))
        ->toThrow(RuntimeException::class);

    expect(FormSubmissionClaim::query()->where('form_key', 'e05-access-claim')->count())->toBe(0);

    // 3. Successful submit stores claim linked to FormSubmission; deleting via SubmissionStore releases claim.
    E05AccessClaimForm::$throwInHandle = false;
    $okForm = E05AccessClaimForm::make();
    $okToken = $okForm->toInertiaProps(e05AccessRequest($user, $session))['contextToken'];

    $okRequest = Request::create('/__e05-access-claim', 'POST', [
        'contextToken' => $okToken,
        'email' => 'release@example.test',
        'note' => 'first submission',
    ]);
    $okRequest->headers->set('Accept', 'application/json');
    $okRequest->setLaravelSession($session);
    $okRequest->setUserResolver(static fn (): TestUser => $user);

    $okForm->submit($okRequest);

    $stored = $okForm->lastStoredSubmission();
    expect($stored)->toBeInstanceOf(FormSubmission::class);
    assert($stored instanceof FormSubmission);
    expect(FormSubmissionClaim::query()->where('submission_id', $stored->id)->count())->toBe(1);

    app(SubmissionStore::class)->delete($stored);

    expect(FormSubmissionClaim::query()->where('submission_id', $stored->id)->count())->toBe(0);

    // 4. Default requireVerification=true rejects unverified submission with 422 verification_required.
    E05AccessClaimForm::$requireVerification = true;
    $verifiedForm = E05AccessClaimForm::make();
    $verifiedToken = $verifiedForm->toInertiaProps(e05AccessRequest($user, $session))['contextToken'];

    $unverifiedRequest = Request::create('/__e05-access-claim', 'POST', [
        'contextToken' => $verifiedToken,
        'email' => 'unverified@example.test',
        'note' => 'missing otp',
    ]);
    $unverifiedRequest->headers->set('Accept', 'application/json');
    $unverifiedRequest->setLaravelSession($session);
    $unverifiedRequest->setUserResolver(static fn (): TestUser => $user);

    try {
        $verifiedForm->submit($unverifiedRequest);
        $this->fail('Expected unverified one-per-email submit to throw FormBuilderException.');
    } catch (FormBuilderException $exception) {
        expect($exception->errorCode)->toBe(FormErrorCode::VerificationRequired->value)
            ->and($exception->statusCode)->toBe(422);
    }
});

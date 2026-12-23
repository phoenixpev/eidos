<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Eidos\Forms\Actions\ResumeLaterAction;
use Eidos\Forms\Events\GuestResumeConsumed;
use Eidos\Forms\Events\GuestResumeLinkIssued;
use Eidos\Forms\Events\GuestResumeRevoked;
use Eidos\Forms\Exceptions\GuestResumeDriverException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Facades\Privacy;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Notifications\Models\FormNotificationSuppression;
use Eidos\Forms\Notifications\SuppressionList;
use Eidos\Forms\Privacy\Dsr\DsrExportWriter;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\SubjectIndex;
use Eidos\Forms\Privacy\ErasureStrategy;
use Eidos\Forms\Privacy\Resources\GuestResumesPrivacyResource;
use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
use Eidos\Forms\Privacy\Retention\Anonymiser;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Resume\GuestResumeConfig;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Resume\Mail\ResumeLinkMail;
use Eidos\Forms\Resume\Models\FormGuestResume;
use Eidos\Forms\Resume\ResumeToken;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\NullTenantResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

final class E02GrStandardForm extends AbstractForm
{
    public function id(): string
    {
        return 'e02-gr-standard';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/e02-gr-standard', 'POST')
            ->drafts(true, 'database', 30)
            ->autosave(true, 'database')
            ->guestResume(true, ttl: 14, returnUrl: '/apply', askReminderConsent: true)
            ->storeSubmissions(true, guestEmailField: 'email');
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full name'),
            TextInput::make('email')->email()->label('Email'),
            TextInput::make('secret_pin')->redacted()->label('Secret PIN'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E02GrDynamicReturnUrlForm extends AbstractForm
{
    public function id(): string
    {
        return 'e02-gr-dynamic-return';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/e02-gr-dynamic-return', 'POST')
            ->drafts(true, 'database', 30)
            ->guestResume(true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full name'),
            TextInput::make('email')->email()->label('Email'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E02GrSessionDriverForm extends AbstractForm
{
    public function id(): string
    {
        return 'e02-gr-session-driver';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/e02-gr-session-driver', 'POST')
            ->drafts(true, 'session', 30)
            ->guestResume(true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full name'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E02GrDisabledForm extends AbstractForm
{
    public function id(): string
    {
        return 'e02-gr-disabled';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/e02-gr-disabled', 'POST')
            ->drafts(true, 'database', 30)
            ->guestResume(enabled: false);
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full name'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function e02GrConfigureHeaderTenant(): void
{
    FormBuilder::resolveTenantUsing(static function (?Request $request): ?string {
        $tenant = $request?->header('X-Tenant-Id');

        return is_string($tenant) && trim($tenant) !== '' ? trim($tenant) : null;
    });
}

function e02GrSessionId(string $tag): string
{
    return substr(hash('sha256', $tag), 0, 40);
}

/**
 * @return array{cookie: string, sessionId: string, token: string}
 */
function e02GrGuestContext(AbstractForm $form, string $sessionTag, ?string $tenantId = null): array
{
    $sessionId = e02GrSessionId($sessionTag);
    $sessionCookie = (string) config('session.cookie', 'laravel_session');
    $session = app('session')->driver();
    $session->setId($sessionId);
    $session->start();

    $req = Request::create('/test/'.$form->id(), 'GET');
    $req->setLaravelSession($session);
    if ($tenantId !== null) {
        $req->headers->set('X-Tenant-Id', $tenantId);
    }

    $token = (string) $form->toInertiaProps($req)['contextToken'];

    return [
        'cookie' => $sessionCookie,
        'sessionId' => $sessionId,
        'token' => $token,
    ];
}

function e02GrExtractRawToken(string $resumeUrl): string
{
    $path = parse_url($resumeUrl, PHP_URL_PATH);
    expect($path)->toBeString();

    $segments = explode('/', trim((string) $path, '/'));
    $token = end($segments);
    expect($token)->toBeString();
    expect(ResumeToken::parse((string) $token))->not->toBeNull();

    return (string) $token;
}

/**
 * @return array<string, mixed>
 */
function e02GrReadZipJson(string $zipPath, string $entryName): array
{
    $zip = new ZipArchive;
    $opened = $zip->open($zipPath);
    expect($opened)->toBeTrue();

    try {
        $raw = $zip->getFromName($entryName);
        expect($raw)->toBeString();
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    } finally {
        $zip->close();
    }
}

beforeEach(function (): void {
    config()->set('form-builder.guest_resume.enabled', true);
    config()->set('form-builder.guest_resume.min_response_ms', 0);
    config()->set('form-builder.guest_resume.show_link_on_screen', false);
    config()->set('form-builder.guest_resume.confirm_inertia_component', null);
    config()->set('form-builder.guest_resume.invalid_inertia_component', null);
    config()->set('form-builder.security.rate_limits.resume', '100,1');
    config()->set('form-builder.security.rate_limits.resume-consume', '100,1');
    config()->set('form-builder.tenancy.resolver', NullTenantResolver::class);
    config()->set('form-builder.tenancy.strict', false);
    FormBuilder::resolveTenantUsing(null);
    FormBuilder::register(E02GrStandardForm::class);
    FormBuilder::register(E02GrDynamicReturnUrlForm::class);
    FormBuilder::register(E02GrSessionDriverForm::class);
    FormBuilder::register(E02GrDisabledForm::class);
});

afterEach(function (): void {
    FormBuilder::resolveTenantUsing(null);
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

it('creates a database draft owned by guest_resume:{id}, stores only SHA-256 verifier hash, queues ResumeLinkMail, and omits plainUrl from response', function (): void {
    Mail::fake();
    Event::fake();

    $form = E02GrStandardForm::make();
    $ctx = e02GrGuestContext($form, 'e02-gr-create-sess');

    // Even if show_link_on_screen is toggled true, the HTTP 202 JSON omits plainUrl.
    config()->set('form-builder.guest_resume.show_link_on_screen', true);

    $response = $this->withCredentials()
        ->withCookie($ctx['cookie'], $ctx['sessionId'])
        ->withHeader('X-Form-Context-Token', $ctx['token'])
        ->postJson('/_form-builder/e02-gr-standard/resume-links', [
            'email' => 'Alice@Example.com',
            'values' => [
                'full_name' => 'Alice Applicant',
                'secret_pin' => '9999',
            ],
            'returnUrl' => '/ignored-by-form-config',
            'lastActiveStep' => 'step-1',
            'clientTimezone' => 'America/New_York',
            'reminderConsent' => true,
        ]);

    $response->assertStatus(202);
    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    expect($response->headers->get('Referrer-Policy'))->toBe('no-referrer');
    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');

    /** @var array<string, mixed> $body */
    $body = $response->json();
    expect(array_keys($body))->toBe(['message', 'maskedEmail', 'expiresAt']);
    expect($body)->not->toHaveKey('plainUrl');
    expect($body)->not->toHaveKey('token');
    expect($body['maskedEmail'])->toBe('a•••@e•••.com');

    $resume = FormGuestResume::query()->first();
    expect($resume)->toBeInstanceOf(FormGuestResume::class);
    assert($resume instanceof FormGuestResume);

    expect($resume->form_key)->toBe('e02-gr-standard');
    expect($resume->email)->toBe('alice@example.com');
    expect($resume->email_hash)->toBe(GuestResumeService::hashEmail('alice@example.com'));
    expect($resume->return_url)->toBe('/apply');
    expect($resume->client_timezone)->toBe('America/New_York');
    expect($resume->reminder_consent_at)->not->toBeNull();
    expect($resume->sends_count)->toBe(1);
    expect($resume->binding_version)->toBe(0);
    expect(strlen((string) $resume->selector))->toBe(ResumeToken::SELECTOR_LENGTH);
    expect(strlen((string) $resume->verifier_hash))->toBe(64);

    // Raw database columns must encrypt email and never store plaintext email or verifier.
    $rawRow = DB::table('form_guest_resumes')->where('id', $resume->id)->first();
    expect($rawRow)->not->toBeNull();
    assert($rawRow !== null);
    expect((string) $rawRow->email)->not->toContain('alice@example.com');
    expect((string) $rawRow->email)->not->toContain('Alice@Example.com');

    $draftRow = DB::table('form_drafts')->where('id', $resume->draft_id)->first();
    expect($draftRow)->not->toBeNull();
    assert($draftRow !== null);
    expect($draftRow->owner_key)->toBe('guest_resume:'.$resume->id);
    expect($draftRow->form_key)->toBe('e02-gr-standard');

    $capturedMail = null;
    Mail::assertQueued(ResumeLinkMail::class, static function (ResumeLinkMail $mail) use (&$capturedMail): bool {
        $capturedMail = $mail;

        return $mail->hasTo('alice@example.com');
    });

    expect($capturedMail)->toBeInstanceOf(ResumeLinkMail::class);
    assert($capturedMail instanceof ResumeLinkMail);

    $rawToken = e02GrExtractRawToken($capturedMail->resumeUrl);
    $parsed = ResumeToken::parse($rawToken);
    expect($parsed)->not->toBeNull();
    assert($parsed !== null);

    expect($resume->selector)->toBe($parsed['selector']);
    expect($resume->verifier_hash)->toBe(hash('sha256', $parsed['verifier']));
    expect($resume->verifier_hash)->not->toBe($parsed['verifier']);

    $rawRowJson = json_encode($rawRow, JSON_THROW_ON_ERROR);
    expect($rawRowJson)->not->toContain($parsed['verifier']);
    expect($rawRowJson)->not->toContain($rawToken);

    $mailHtml = $capturedMail->render();
    expect($mailHtml)->not->toContain('Alice Applicant');
    expect($mailHtml)->not->toContain('9999');
    expect($capturedMail->headers()->text)->toMatchArray([
        'Auto-Submitted' => 'auto-generated',
        'X-Auto-Response-Suppress' => 'OOF, AutoReply',
    ]);
    expect($capturedMail->__debugInfo()['resumeUrl'])->toBe('[REDACTED]');
    expect((string) $response->getContent())->not->toContain($rawToken);
    expect((string) $response->getContent())->not->toContain('alice@example.com');

    Event::assertDispatched(GuestResumeLinkIssued::class, static function (GuestResumeLinkIssued $event) use ($parsed, $rawToken): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return $event->sendsCount === 1
            && ! str_contains($json, 'alice@example.com')
            && ! str_contains($json, $parsed['selector'])
            && ! str_contains($json, $parsed['verifier'])
            && ! str_contains($json, $rawToken);
    });
});

it('returns byte-identical 202 anti-enumeration responses across new, repeat, rolling-window capped, and suppressed requests', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-22T12:00:00Z'));
    Mail::fake();

    // GuestResumeService::parseSilentEmailLimit() expects "max,minutes" format.
    config()->set('form-builder.guest_resume.silent_email_limit', '2,60');

    $form = E02GrStandardForm::make();
    $ctx = e02GrGuestContext($form, 'e02-gr-anti-enum-sess');
    $endpoint = '/_form-builder/e02-gr-standard/resume-links';
    $payload = [
        'email' => 'alice@example.com',
        'values' => ['full_name' => 'Alice'],
    ];

    // 1. New request (mail #1 queued).
    $first = $this->withCredentials()
        ->withCookie($ctx['cookie'], $ctx['sessionId'])
        ->withHeader('X-Form-Context-Token', $ctx['token'])
        ->postJson($endpoint, $payload);
    $first->assertStatus(202);
    $baselineBody = (string) $first->getContent();
    Mail::assertQueued(ResumeLinkMail::class, 1);

    // 2. Repeat request (mail #2 queued).
    $second = $this->withCredentials()
        ->withCookie($ctx['cookie'], $ctx['sessionId'])
        ->withHeader('X-Form-Context-Token', $ctx['token'])
        ->postJson($endpoint, $payload);
    $second->assertStatus(202);
    expect((string) $second->getContent())->toBe($baselineBody);
    Mail::assertQueued(ResumeLinkMail::class, 2);

    // 3. Rolling-window per-email cap exceeded (no additional mail queued).
    $capped = $this->withCredentials()
        ->withCookie($ctx['cookie'], $ctx['sessionId'])
        ->withHeader('X-Form-Context-Token', $ctx['token'])
        ->postJson($endpoint, $payload);
    $capped->assertStatus(202);
    expect((string) $capped->getContent())->toBe($baselineBody);
    Mail::assertQueued(ResumeLinkMail::class, 2);

    // 4. Hard-suppressed email (clear cache so suppression — not rolling cap — blocks delivery).
    Cache::flush();
    app(SuppressionList::class)->suppress(
        'alice@example.com',
        FormNotificationSuppression::REASON_BOUNCE,
    );

    $suppressed = $this->withCredentials()
        ->withCookie($ctx['cookie'], $ctx['sessionId'])
        ->withHeader('X-Form-Context-Token', $ctx['token'])
        ->postJson($endpoint, $payload);
    $suppressed->assertStatus(202);
    expect((string) $suppressed->getContent())->toBe($baselineBody);
    Mail::assertQueued(ResumeLinkMail::class, 2);

    // Resend endpoint also returns identical 202 body for matched/suppressed/unknown addresses.
    $resendSuppressed = $this->withCredentials()
        ->withCookie($ctx['cookie'], $ctx['sessionId'])
        ->withHeader('X-Form-Context-Token', $ctx['token'])
        ->postJson('/_form-builder/e02-gr-standard/resume-links/resend', ['email' => 'alice@example.com']);
    $resendSuppressed->assertStatus(202);

    $resendUnknown = $this->withCredentials()
        ->withCookie($ctx['cookie'], $ctx['sessionId'])
        ->withHeader('X-Form-Context-Token', $ctx['token'])
        ->postJson('/_form-builder/e02-gr-standard/resume-links/resend', ['email' => 'a-unknown@example.com']);
    $resendUnknown->assertStatus(202);
    expect((string) $resendUnknown->getContent())->toBe((string) $resendSuppressed->getContent());
    Mail::assertQueued(ResumeLinkMail::class, 2);
});

it('exposes side-effect-free GET confirm interstitial in HTML, JSON, and optional Inertia modes with security headers', function (): void {
    Mail::fake();
    config()->set('form-builder.guest_resume.show_link_on_screen', true);

    $issued = app(GuestResumeService::class)->issue(
        form: E02GrStandardForm::make(),
        email: 'scanner@example.com',
        values: ['full_name' => 'Scanner Safe'],
    );
    expect($issued['plainUrl'])->toBeString();
    $rawToken = e02GrExtractRawToken((string) $issued['plainUrl']);
    $resume = $issued['resume'];
    $originalSelector = $resume->selector;
    $originalVerifierHash = $resume->verifier_hash;
    $confirmUrl = "/_form-builder/e02-gr-standard/resume/{$rawToken}";

    // 1. Default self-contained CSRF HTML interstitial.
    $htmlResponse = $this->get($confirmUrl);
    $htmlResponse->assertOk();
    expect((string) $htmlResponse->headers->get('Referrer-Policy'))->toBe('no-referrer');
    expect((string) $htmlResponse->headers->get('Cache-Control'))->toContain('no-store');
    expect((string) $htmlResponse->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    expect((string) $htmlResponse->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');
    expect((string) $htmlResponse->headers->get('Content-Security-Policy'))->toContain("form-action 'self'");
    $html = (string) $htmlResponse->getContent();
    expect($html)->toContain('<form method="POST"');
    expect($html)->toContain('name="_token"');
    expect($html)->toContain('s•••@e•••.com');
    expect($html)->not->toContain('scanner@example.com');

    // 2. JSON negotiation.
    $jsonResponse = $this->getJson($confirmUrl);
    $jsonResponse->assertOk()
        ->assertJsonPath('formKey', 'e02-gr-standard')
        ->assertJsonPath('maskedEmail', 's•••@e•••.com');
    expect((string) $jsonResponse->headers->get('Referrer-Policy'))->toBe('no-referrer');
    expect((string) $jsonResponse->headers->get('Cache-Control'))->toContain('no-store');
    expect((string) $jsonResponse->json('consumeUrl'))->toBe($confirmUrl);
    expect((string) $jsonResponse->getContent())->not->toContain('scanner@example.com');

    // 3. Optional Inertia component rendering when configured.
    config()->set('form-builder.guest_resume.confirm_inertia_component', 'FormBuilder/ResumeConfirm');
    $inertiaResponse = $this->withHeader('X-Inertia', 'true')->get($confirmUrl);
    $inertiaResponse->assertOk()
        ->assertJsonPath('component', 'FormBuilder/ResumeConfirm')
        ->assertJsonPath('props.formKey', 'e02-gr-standard')
        ->assertJsonPath('props.maskedEmail', 's•••@e•••.com')
        ->assertJsonPath('props.consumeUrl', $confirmUrl);
    expect((string) $inertiaResponse->headers->get('Referrer-Policy'))->toBe('no-referrer');
    expect((string) $inertiaResponse->headers->get('Cache-Control'))->toContain('no-store');

    // Verify strictly side-effect-free across all three GET variants.
    $fresh = $resume->fresh();
    expect($fresh)->toBeInstanceOf(FormGuestResume::class);
    assert($fresh instanceof FormGuestResume);
    expect($fresh->selector)->toBe($originalSelector);
    expect($fresh->verifier_hash)->toBe($originalVerifierHash);
    expect($fresh->binding_version)->toBe(0);
    expect($fresh->last_resumed_at)->toBeNull();
});

it('returns 410 with security headers for invalid, wrong-verifier, revoked, and expired resume links', function (): void {
    Mail::fake();
    config()->set('form-builder.guest_resume.show_link_on_screen', true);

    $service = app(GuestResumeService::class);
    $form = E02GrStandardForm::make();

    $active = $service->issue($form, 'active@example.com');
    $activeToken = e02GrExtractRawToken((string) $active['plainUrl']);
    $activeParts = ResumeToken::parse($activeToken);
    assert($activeParts !== null);
    $wrongVerifier = str_repeat('A', ResumeToken::VERIFIER_LENGTH);

    // Wrong verifier with valid selector fails with 410 without consuming token.
    $badVerifierResponse = $this->postJson("/_form-builder/e02-gr-standard/resume/{$activeParts['selector']}.{$wrongVerifier}");
    $badVerifierResponse->assertStatus(410)
        ->assertJsonPath('code', FormErrorCode::InvalidState->value);
    expect((string) $badVerifierResponse->headers->get('Referrer-Policy'))->toBe('no-referrer');
    expect((string) $badVerifierResponse->headers->get('Cache-Control'))->toContain('no-store');
    expect($active['resume']->fresh()?->binding_version)->toBe(0);
    expect($active['resume']->fresh()?->selector)->toBe($activeParts['selector']);

    // Malformed token returns 410 HTML and optional invalid Inertia component.
    $this->get('/_form-builder/e02-gr-standard/resume/not-a-valid-token')
        ->assertStatus(410);

    config()->set('form-builder.guest_resume.invalid_inertia_component', 'FormBuilder/ResumeInvalid');
    $this->get('/_form-builder/e02-gr-standard/resume/not-a-valid-token', ['X-Inertia' => 'true'])
        ->assertStatus(410)
        ->assertJsonPath('component', 'FormBuilder/ResumeInvalid')
        ->assertJsonPath('props.code', FormErrorCode::InvalidState->value);

    // Revoked token returns 410.
    $service->revoke($active['resume'], 'manual');
    $this->postJson("/_form-builder/e02-gr-standard/resume/{$activeToken}")
        ->assertStatus(410)
        ->assertJsonPath('code', FormErrorCode::InvalidState->value);

    // Expired token returns 410.
    $expiring = $service->issue($form, 'expiring@example.com');
    $expiringToken = e02GrExtractRawToken((string) $expiring['plainUrl']);
    $expiring['resume']->expires_at = CarbonImmutable::now('UTC')->subMinute();
    $expiring['resume']->save();

    $this->getJson("/_form-builder/e02-gr-standard/resume/{$expiringToken}")
        ->assertStatus(410)
        ->assertJsonPath('code', FormErrorCode::InvalidState->value);
});

it('atomically consumes token on POST, clears selector and verifier_hash, increments binding_version, binds session, and rejects replay with 410', function (): void {
    Mail::fake();
    Event::fake();
    config()->set('form-builder.guest_resume.show_link_on_screen', true);

    $issued = app(GuestResumeService::class)->issue(
        form: E02GrStandardForm::make(),
        email: 'consume@example.com',
        values: ['full_name' => 'Once Only'],
        configuredReturnUrl: '/apply',
    );
    $rawToken = e02GrExtractRawToken((string) $issued['plainUrl']);
    $resume = $issued['resume'];
    $url = "/_form-builder/e02-gr-standard/resume/{$rawToken}";

    $sessionCookie = (string) config('session.cookie', 'laravel_session');
    $sessionId = e02GrSessionId('e02-gr-consume-sess');
    $session = app('session')->driver();
    $session->setId($sessionId);
    $session->start();

    $first = $this->withCredentials()
        ->withCookie($sessionCookie, $sessionId)
        ->postJson($url);

    $first->assertOk()
        ->assertJsonPath('returnUrl', '/apply')
        ->assertJsonPath('formKey', 'e02-gr-standard')
        ->assertJsonPath('maskedEmail', 'c•••@e•••.com')
        ->assertJsonPath('bindingVersion', 1);
    expect((string) $first->headers->get('Referrer-Policy'))->toBe('no-referrer');
    expect((string) $first->headers->get('Cache-Control'))->toContain('no-store');

    $consumed = $resume->fresh();
    expect($consumed)->toBeInstanceOf(FormGuestResume::class);
    assert($consumed instanceof FormGuestResume);
    expect($consumed->selector)->toBeNull();
    expect($consumed->verifier_hash)->toBeNull();
    expect($consumed->binding_version)->toBe(1);
    expect($consumed->last_resumed_at)->not->toBeNull();

    expect($session->get(GuestResumeService::sessionKey('e02-gr-standard')))->toBe([
        'id' => $resume->id,
        'binding_version' => 1,
    ]);

    // Second POST with the same token fails with 410 and does not increment binding_version.
    $second = $this->withCredentials()
        ->withCookie($sessionCookie, $sessionId)
        ->postJson($url);
    $second->assertStatus(410)
        ->assertJsonPath('code', FormErrorCode::InvalidState->value);
    expect($resume->fresh()?->binding_version)->toBe(1);

    Event::assertDispatched(GuestResumeConsumed::class, static function (GuestResumeConsumed $event) use ($resume): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return $event->resumeId === $resume->id
            && $event->bindingVersion === 1
            && ! str_contains($json, 'consume@example.com');
    });

    // Browser POST redirects to configured returnUrl with security headers.
    $reissued = app(GuestResumeService::class)->issue(
        form: E02GrStandardForm::make(),
        email: 'redirect@example.com',
        configuredReturnUrl: '/apply',
    );
    $redirectToken = e02GrExtractRawToken((string) $reissued['plainUrl']);
    $redirectResponse = $this->post("/_form-builder/e02-gr-standard/resume/{$redirectToken}");
    $redirectResponse->assertRedirect('/apply');
    expect((string) $redirectResponse->headers->get('Referrer-Policy'))->toBe('no-referrer');
    expect((string) $redirectResponse->headers->get('Cache-Control'))->toContain('no-store');
});

it('returns 409 resume_session_superseded on stale draft, autosave, resume-link, and submit requests after rebind on another session', function (): void {
    Mail::fake();
    config()->set('form-builder.guest_resume.show_link_on_screen', true);

    $form = E02GrStandardForm::make();
    $service = app(GuestResumeService::class);

    $issued = $service->issue($form, 'rebind@example.com', ['full_name' => 'Initial']);
    $resume = $issued['resume'];
    $tokenOne = e02GrExtractRawToken((string) $issued['plainUrl']);

    $sessionCookie = (string) config('session.cookie', 'laravel_session');
    $staleCtx = e02GrGuestContext($form, 'e02-gr-stale-sess');
    $staleSessionId = $staleCtx['sessionId'];

    // Consume token #1 on Session A (binding_version -> 1).
    $this->withCredentials()
        ->withCookie($sessionCookie, $staleSessionId)
        ->postJson("/_form-builder/e02-gr-standard/resume/{$tokenOne}")
        ->assertOk()
        ->assertJsonPath('bindingVersion', 1);

    // Re-issue token #2 and consume on Session B (binding_version -> 2).
    $sentCount = $service->resend($form, 'rebind@example.com');
    expect($sentCount)->toBe(1);
    $tokenTwo = '';
    Mail::assertQueued(ResumeLinkMail::class, static function (ResumeLinkMail $mail) use (&$tokenTwo, $tokenOne): bool {
        $candidate = e02GrExtractRawToken($mail->resumeUrl);
        if ($candidate !== $tokenOne) {
            $tokenTwo = $candidate;

            return true;
        }

        return false;
    });
    expect($tokenTwo)->not->toBe('');

    $freshCtx = e02GrGuestContext($form, 'e02-gr-fresh-sess');
    $freshSessionId = $freshCtx['sessionId'];
    $this->withCredentials()
        ->withCookie($sessionCookie, $freshSessionId)
        ->postJson("/_form-builder/e02-gr-standard/resume/{$tokenTwo}")
        ->assertOk()
        ->assertJsonPath('bindingVersion', 2);

    // Re-establish Session A binding in store explicitly at version 1 to simulate stale browser tab.
    $staleSession = app('session')->driver();
    $staleSession->setId($staleSessionId);
    $staleSession->start();
    $staleSession->put(GuestResumeService::sessionKey('e02-gr-standard'), [
        'id' => $resume->id,
        'binding_version' => 1,
    ]);
    $staleSession->save();

    // Draft create/show/delete, autosave store/delete, and resume-link save all return 409 resume_session_superseded.
    $this->withCredentials()
        ->withCookie($staleCtx['cookie'], $staleSessionId)
        ->withHeader('X-Form-Context-Token', $staleCtx['token'])
        ->postJson('/_form-builder/e02-gr-standard/drafts', ['values' => ['full_name' => 'Stale']])
        ->assertStatus(409)
        ->assertJsonPath('error', FormErrorCode::ResumeSessionSuperseded->value)
        ->assertJsonPath('code', FormErrorCode::ResumeSessionSuperseded->value);

    $this->withCredentials()
        ->withCookie($staleCtx['cookie'], $staleSessionId)
        ->withHeader('X-Form-Context-Token', $staleCtx['token'])
        ->getJson("/_form-builder/e02-gr-standard/drafts/{$resume->draft_id}")
        ->assertStatus(409)
        ->assertJsonPath('code', FormErrorCode::ResumeSessionSuperseded->value);

    $this->withCredentials()
        ->withCookie($staleCtx['cookie'], $staleSessionId)
        ->withHeader('X-Form-Context-Token', $staleCtx['token'])
        ->deleteJson("/_form-builder/e02-gr-standard/drafts/{$resume->draft_id}")
        ->assertStatus(409)
        ->assertJsonPath('code', FormErrorCode::ResumeSessionSuperseded->value);

    $this->withCredentials()
        ->withCookie($staleCtx['cookie'], $staleSessionId)
        ->withHeader('X-Form-Context-Token', $staleCtx['token'])
        ->postJson('/_form-builder/e02-gr-standard/autosave', ['values' => ['full_name' => 'Stale']])
        ->assertStatus(409)
        ->assertJsonPath('code', FormErrorCode::ResumeSessionSuperseded->value);

    $this->withCredentials()
        ->withCookie($staleCtx['cookie'], $staleSessionId)
        ->withHeader('X-Form-Context-Token', $staleCtx['token'])
        ->deleteJson('/_form-builder/e02-gr-standard/autosave')
        ->assertStatus(409)
        ->assertJsonPath('code', FormErrorCode::ResumeSessionSuperseded->value);

    $this->withCredentials()
        ->withCookie($staleCtx['cookie'], $staleSessionId)
        ->withHeader('X-Form-Context-Token', $staleCtx['token'])
        ->postJson('/_form-builder/e02-gr-standard/resume-links', ['email' => 'rebind@example.com'])
        ->assertStatus(409)
        ->assertJsonPath('code', FormErrorCode::ResumeSessionSuperseded->value);

    // Form submit from stale Session A returns 409 resume_session_superseded.
    $submitReq = Request::create('/test/e02-gr-standard', 'POST', [
        'full_name' => 'Stale Submit',
        'email' => 'rebind@example.com',
    ]);
    $submitReq->headers->set('Accept', 'application/json');
    $submitReq->headers->set('X-Form-Context-Token', $staleCtx['token']);
    $submitReq->setLaravelSession($staleSession);

    $submitResponse = E02GrStandardForm::make()->submit($submitReq);
    expect($submitResponse)->toBeInstanceOf(JsonResponse::class);
    assert($submitResponse instanceof JsonResponse);
    expect($submitResponse->getStatusCode())->toBe(409);
    /** @var array<string, mixed> $submitPayload */
    $submitPayload = $submitResponse->getData(true);
    expect($submitPayload['error'] ?? null)->toBe(FormErrorCode::ResumeSessionSuperseded->value);
    expect($submitPayload['code'] ?? null)->toBe(FormErrorCode::ResumeSessionSuperseded->value);

    // Active Session B (binding_version === 2) can still save drafts and autosave.
    $freshSession = app('session')->driver();
    $freshSession->setId($freshSessionId);
    $freshSession->start();
    $freshSession->put(GuestResumeService::sessionKey('e02-gr-standard'), [
        'id' => $resume->id,
        'binding_version' => 2,
    ]);
    $freshSession->save();

    $this->withCredentials()
        ->withCookie($freshCtx['cookie'], $freshSessionId)
        ->withHeader('X-Form-Context-Token', $freshCtx['token'])
        ->postJson('/_form-builder/e02-gr-standard/autosave', ['values' => ['full_name' => 'Active']])
        ->assertOk();
});

it('rejects unsafe returnUrl values with 422 validation_failed and enforces GuestResumeConfig validation', function (string $badReturnUrl): void {
    Mail::fake();

    $form = E02GrDynamicReturnUrlForm::make();
    $ctx = e02GrGuestContext($form, 'e02-gr-bad-return-sess');

    $this->withCredentials()
        ->withCookie($ctx['cookie'], $ctx['sessionId'])
        ->withHeader('X-Form-Context-Token', $ctx['token'])
        ->postJson('/_form-builder/e02-gr-dynamic-return/resume-links', [
            'email' => 'guest@example.com',
            'returnUrl' => $badReturnUrl,
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::ValidationFailed->value)
        ->assertJsonStructure(['details' => ['errors' => ['returnUrl']]]);

    expect(FormGuestResume::query()->count())->toBe(0);
    Mail::assertNothingQueued();

    expect(GuestResumeService::isValidReturnUrl($badReturnUrl))->toBeFalse();
    expect(static fn (): GuestResumeConfig => GuestResumeConfig::make(returnUrl: $badReturnUrl))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'protocol relative' => ['//evil.test'],
    'absolute https URL' => ['https://evil.test'],
    'backslash prefix' => ['/\\evil'],
    'newline control char' => ["/ok\nevil"],
    'null byte control char' => ["/ok\x00evil"],
    'exceeds 2048 chars' => ['/'.str_repeat('a', 2048)],
]);

it('revokes guest resume, purges the draft, clears session binding, and dispatches redacted GuestResumeRevoked on successful form submission', function (): void {
    Mail::fake();
    Event::fake([GuestResumeRevoked::class]);
    config()->set('form-builder.guest_resume.show_link_on_screen', true);

    $form = E02GrStandardForm::make();
    $issued = app(GuestResumeService::class)->issue(
        form: $form,
        email: 'submitter@example.com',
        values: ['full_name' => 'Ready To Submit'],
    );
    $resume = $issued['resume'];
    $rawToken = e02GrExtractRawToken((string) $issued['plainUrl']);

    expect(DB::table('form_drafts')->where('owner_key', 'guest_resume:'.$resume->id)->exists())->toBeTrue();

    $ctx = e02GrGuestContext($form, 'e02-gr-submit-revoke-sess');
    $session = app('session')->driver();
    $session->setId($ctx['sessionId']);
    $session->start();

    app(GuestResumeService::class)->consume('e02-gr-standard', $rawToken, tenantId: null, session: $session);
    expect($session->has(GuestResumeService::sessionKey('e02-gr-standard')))->toBeTrue();

    $submitReq = Request::create('/test/e02-gr-standard', 'POST', [
        'full_name' => 'Final Name',
        'email' => 'submitter@example.com',
        'secret_pin' => '4242',
    ]);
    $submitReq->headers->set('Accept', 'application/json');
    $submitReq->headers->set('X-Form-Context-Token', $ctx['token']);
    $submitReq->setLaravelSession($session);

    $form->submit($submitReq);

    $fresh = $resume->fresh();
    expect($fresh)->toBeInstanceOf(FormGuestResume::class);
    assert($fresh instanceof FormGuestResume);
    expect($fresh->revoked_at)->not->toBeNull();
    expect($fresh->selector)->toBeNull();
    expect($fresh->verifier_hash)->toBeNull();

    expect(DB::table('form_drafts')->where('owner_key', 'guest_resume:'.$resume->id)->exists())->toBeFalse();
    expect($session->has(GuestResumeService::sessionKey('e02-gr-standard')))->toBeFalse();

    Event::assertDispatched(GuestResumeRevoked::class, static function (GuestResumeRevoked $event) use ($resume): bool {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return $event->resumeId === $resume->id
            && $event->reason === 'submitted'
            && ! str_contains($json, 'submitter@example.com');
    });
});

it('rejects session draft driver and disabled guestResume forms with 409 guest_resume_unavailable', function (): void {
    Mail::fake();

    $sessionForm = E02GrSessionDriverForm::make();
    $sessionCtx = e02GrGuestContext($sessionForm, 'e02-gr-sess-driver');

    $this->withCredentials()
        ->withCookie($sessionCtx['cookie'], $sessionCtx['sessionId'])
        ->withHeader('X-Form-Context-Token', $sessionCtx['token'])
        ->postJson('/_form-builder/e02-gr-session-driver/resume-links', [
            'email' => 'guest@example.com',
        ])
        ->assertStatus(409)
        ->assertJsonPath('error', FormErrorCode::GuestResumeUnavailable->value)
        ->assertJsonPath('code', FormErrorCode::GuestResumeUnavailable->value);

    $this->withCredentials()
        ->withCookie($sessionCtx['cookie'], $sessionCtx['sessionId'])
        ->withHeader('X-Form-Context-Token', $sessionCtx['token'])
        ->postJson('/_form-builder/e02-gr-session-driver/resume-links/resend', [
            'email' => 'guest@example.com',
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', FormErrorCode::GuestResumeUnavailable->value);

    expect(static fn (): array => app(GuestResumeService::class)->issue($sessionForm, 'guest@example.com'))
        ->toThrow(GuestResumeDriverException::class);

    $disabledForm = E02GrDisabledForm::make();
    $disabledCtx = e02GrGuestContext($disabledForm, 'e02-gr-disabled');

    $this->withCredentials()
        ->withCookie($disabledCtx['cookie'], $disabledCtx['sessionId'])
        ->withHeader('X-Form-Context-Token', $disabledCtx['token'])
        ->postJson('/_form-builder/e02-gr-disabled/resume-links', [
            'email' => 'guest@example.com',
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', FormErrorCode::GuestResumeUnavailable->value);

    Mail::assertNothingQueued();
});

it('supports GuestResumesPrivacyResource locate, export, anonymise, delete, and retention candidates using type:guest_email blind index', function (): void {
    Mail::fake();
    Storage::fake('local');
    e02GrConfigureHeaderTenant();

    $resource = Privacy::subjectResource(GuestResumesPrivacyResource::RESOURCE_NAME);
    expect($resource)->toBeInstanceOf(GuestResumesPrivacyResource::class);
    assert($resource instanceof GuestResumesPrivacyResource);
    expect(Privacy::retainableResource(GuestResumesPrivacyResource::RESOURCE_NAME))->toBeInstanceOf(GuestResumesPrivacyResource::class);

    $service = app(GuestResumeService::class);
    $form = E02GrStandardForm::make();

    $aliceTenantA = $service->issue($form, 'alice@example.com', ['full_name' => 'Alice A'], clientTimezone: 'UTC', tenantId: 'tenant-a')['resume'];
    $aliceTenantB = $service->issue($form, 'alice@example.com', ['full_name' => 'Alice B'], tenantId: 'tenant-b')['resume'];
    $otherTenantA = $service->issue($form, 'other@example.com', ['full_name' => 'Other A'], tenantId: 'tenant-a')['resume'];

    // Uses E01-compatible `type:guest_email:` blind index domain (distinct from SuppressionList `email:`).
    expect($aliceTenantA->email_hash)->toBe(GuestResumeService::hashEmail('ALICE@Example.com'));
    expect($aliceTenantA->email_hash)->not->toBe(SuppressionList::hashEmail('alice@example.com'));

    $identity = SubjectIdentity::make('tenant-a')->email('ALICE@Example.com');
    $matches = $resource->locate($identity, app(SubjectIndex::class))->all();
    expect($matches)->toHaveCount(1);
    expect($matches[0]->recordId)->toBe($aliceTenantA->id);
    expect($matches[0]->matchedBy)->toBe('email_hash');
    expect($matches[0]->role)->toBe('subject');

    // Export omits selector, verifier_hash, and email_hash.
    $writer = new DsrExportWriter(encrypt: false);
    $resource->export($matches[0], $writer);
    $result = $writer->finish('local', 'dsr/guest-resume.zip');
    $exported = e02GrReadZipJson(Storage::disk('local')->path($result['path']), "guest_resumes/{$aliceTenantA->id}.json");

    expect($exported['id'])->toBe($aliceTenantA->id);
    expect($exported['form_key'])->toBe('e02-gr-standard');
    expect($exported['email'])->toBe('alice@example.com');
    expect($exported)->not->toHaveKey('selector');
    expect($exported)->not->toHaveKey('verifier_hash');
    expect($exported)->not->toHaveKey('email_hash');

    // Retention candidates include expired rows scoped by tenant.
    $aliceTenantA->expires_at = CarbonImmutable::now('UTC')->subDay();
    $aliceTenantA->save();
    $candidates = $resource->candidates(
        RetentionPolicy::days(30),
        CarbonImmutable::now('UTC')->subDays(30),
        'tenant-a',
    )->pluck('id')->all();
    expect($candidates)->toBe([$aliceTenantA->id]);

    // Anonymise clears PII and token columns without deleting the row.
    $resource->anonymise($aliceTenantA, AnonymisationPlan::make(Anonymiser::null()));
    $anonymised = $aliceTenantA->fresh();
    expect($anonymised)->toBeInstanceOf(FormGuestResume::class);
    assert($anonymised instanceof FormGuestResume);
    expect($anonymised->email)->toBe('');
    expect($anonymised->email_hash)->toBe('');
    expect($anonymised->return_url)->toBe('');
    expect($anonymised->client_timezone)->toBeNull();
    expect($anonymised->selector)->toBeNull();
    expect($anonymised->verifier_hash)->toBeNull();
    expect($anonymised->revoked_at)->not->toBeNull();

    // Plan and erase delete only the matched tenant-a record.
    $plan = $resource->plan($matches[0], ErasureStrategy::Delete);
    expect($plan->action)->toBe('delete');
    $outcome = $resource->erase($plan);
    expect($outcome->status)->toBe('deleted');

    expect(FormGuestResume::query()->withoutTenantScope()->find($aliceTenantA->id))->toBeNull();
    expect(FormGuestResume::query()->withoutTenantScope()->find($aliceTenantB->id))->not->toBeNull();
    expect(FormGuestResume::query()->withoutTenantScope()->find($otherTenantA->id))->not->toBeNull();
});

it('exposes ResumeLaterAction and GuestResumeConfig schema contract shape', function (): void {
    $action = ResumeLaterAction::make();
    expect($action->getType())->toBe('resume_later');
    expect($action->getName())->toBe('resume_later');
    expect($action->getLabel())->toBe('Save and continue later');

    $config = GuestResumeConfig::make(enabled: true, ttl: '2 weeks', askReminderConsent: false);
    expect($config->resolveTtlDays(30))->toBe(14);
    expect($config->toSchemaArray('/r', '/r/resend', ['maskedEmail' => 'a•••@e•••.com', 'expiresAt' => '2026-12-31T00:00:00Z']))->toBe([
        'enabled' => true,
        'endpoint' => '/r',
        'resendEndpoint' => '/r/resend',
        'bound' => ['maskedEmail' => 'a•••@e•••.com', 'expiresAt' => '2026-12-31T00:00:00Z'],
        'askReminderConsent' => false,
    ]);
});

it('supports reversible SQLite up() and down() migrations on all three E02 stubs', function (string $stubFile, string $table, array $expectedColumns): void {
    $migration = require __DIR__.'/../../database/migrations/'.$stubFile;

    $migration->down();
    expect(Schema::hasTable($table))->toBeFalse();

    $migration->up();
    expect(Schema::hasTable($table))->toBeTrue();
    expect(Schema::hasColumns($table, $expectedColumns))->toBeTrue();

    $migration->down();
    expect(Schema::hasTable($table))->toBeFalse();

    $migration->up();
    expect(Schema::hasTable($table))->toBeTrue();
})->with([
    'form_guest_resumes' => [
        'create_form_guest_resumes_table.php.stub',
        'form_guest_resumes',
        ['id', 'tenant_id', 'form_key', 'draft_id', 'email', 'email_hash', 'return_url', 'selector', 'verifier_hash', 'binding_version', 'expires_at', 'revoked_at'],
    ],
    'form_notification_logs' => [
        'create_form_notification_logs_table.php.stub',
        'form_notification_logs',
        ['id', 'tenant_id', 'submission_id', 'form_key', 'rule_key', 'trigger', 'channel', 'recipient_hash', 'recipient_display', 'category', 'status', 'skip_reason', 'attempts', 'error', 'dedupe_key', 'sent_at'],
    ],
    'form_notification_suppressions' => [
        'create_form_notification_suppressions_table.php.stub',
        'form_notification_suppressions',
        ['id', 'scope_hash', 'tenant_id', 'email_hash', 'scope', 'reason'],
    ],
]);

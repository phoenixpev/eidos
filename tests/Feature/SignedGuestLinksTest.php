<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\TenantResolverContract;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Controllers\GuestFormController;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    FormBuilder::resolveTenantUsing(null);
});

final class GuestLinkTestHeaderResolver implements TenantResolverContract
{
    public function resolve(?Request $request = null): int|string|null
    {
        if ($request === null) {
            return null;
        }

        $header = $request->header('X-Tenant-ID');

        return is_string($header) && $header !== '' ? $header : null;
    }
}

final class GuestLinkTestAllowedForm extends AbstractForm
{
    public static bool $idempotency = true;

    public static bool $throwInHandle = false;

    public static int $handleCalls = 0;

    public function id(): string
    {
        return 'guest-link-test-allowed';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__test-guest-submit', 'POST')
            ->allowGuestLinks(true)
            ->idempotency(self::$idempotency);
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full Name')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        self::$handleCalls++;

        if (self::$throwInHandle) {
            throw new RuntimeException('Simulated failure before guest link consumption.');
        }

        return ['ok' => true, 'data' => $data];
    }
}

final class GuestLinkTestDisabledForm extends AbstractForm
{
    public function id(): string
    {
        return 'guest-link-test-disabled';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__test-guest-disabled', 'POST')
            ->allowGuestLinks(false);
    }

    public function schema(): array
    {
        return [
            TextInput::make('note')->label('Note'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function guestLinkTestExtractToken(string $url, string $formKey): string
{
    $path = (string) parse_url($url, PHP_URL_PATH);
    $prefix = '/_form-builder/guest/'.$formKey.'/';

    expect($path)->toStartWith($prefix);

    return rawurldecode(substr($path, strlen($prefix)));
}

function guestLinkTestSessionRequest(string $url, string $method, string $sessionId, ArraySessionHandler $handler, ?string $tenantId = null): Request
{
    $request = Request::create($url, $method);
    $session = new Store('test', $handler, $sessionId);
    $session->start();
    $request->setLaravelSession($session);

    if ($tenantId !== null) {
        $request->headers->set('X-Tenant-ID', $tenantId);
    }

    return $request;
}

it('issues a valid temporary signed guest URL via FormBuilder::signedGuestUrl() and rejects invalid form classes', function (): void {
    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    FormBuilder::register(GuestLinkTestAllowedForm::class);

    $expires = $now->addMinutes(30);
    $signedUrl = FormBuilder::signedGuestUrl(
        GuestLinkTestAllowedForm::class,
        $expires,
        context: ['tenantId' => 'tenant-a', 'invite' => 'inv_123'],
        singleUse: true,
    );

    expect($signedUrl)->toContain('/_form-builder/guest/guest-link-test-allowed/');
    expect($signedUrl)->toContain('expires=');
    expect($signedUrl)->toContain('signature=');
    expect(URL::hasValidSignature(Request::create($signedUrl)))->toBeTrue();

    $rawToken = guestLinkTestExtractToken($signedUrl, 'guest-link-test-allowed');
    $payload = ContextSigner::verifyGuestToken(
        token: $rawToken,
        request: Request::create($signedUrl),
        expectedFormKey: 'guest-link-test-allowed',
        expectedTenantId: 'tenant-a',
    );

    expect($payload->purpose)->toBe('guest');
    expect($payload->formId)->toBe('guest-link-test-allowed');
    expect($payload->formClass)->toBe(GuestLinkTestAllowedForm::class);
    expect($payload->tenantId)->toBe('tenant-a');
    expect($payload->ownerKey)->toStartWith(ContextSigner::GUEST_LINK_PREFIX);
    expect($payload->expiresAt)->toBe($expires->getTimestamp());
    expect($payload->meta['singleUse'] ?? null)->toBeTrue();
    expect($payload->meta['guestContext'] ?? null)->toBe(['tenantId' => 'tenant-a', 'invite' => 'inv_123']);

    expect(static fn () => FormBuilder::signedGuestUrl(stdClass::class, $expires))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects unopted forms with 403 guest_link_disabled and emits no-referrer and no-store security headers', function (): void {
    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    FormBuilder::register(GuestLinkTestDisabledForm::class);

    $signedUrl = FormBuilder::signedGuestUrl(GuestLinkTestDisabledForm::class, $now->addMinutes(15));

    $response = $this->getJson($signedUrl)
        ->assertForbidden()
        ->assertJsonPath('error', 'guest_link_disabled')
        ->assertHeader('Referrer-Policy', 'no-referrer');

    expect($response->headers->getCacheControlDirective('no-store'))->toBeTrue();
    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

it('rejects tampered signatures, expired URLs, mismatched formKey, invalid tokens, and tenant mismatches with 403', function (): void {
    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    config()->set('form-builder.tenancy.resolver', GuestLinkTestHeaderResolver::class);
    FormBuilder::register(GuestLinkTestAllowedForm::class);
    FormBuilder::register(GuestLinkTestDisabledForm::class);

    $expires = $now->addMinutes(10);
    $signedUrl = FormBuilder::signedGuestUrl(
        GuestLinkTestAllowedForm::class,
        $expires,
        context: ['tenantId' => 'tenant-a'],
    );
    $guestToken = guestLinkTestExtractToken($signedUrl, 'guest-link-test-allowed');

    // 1. Tampered URL signature -> 403 (flip the first hex nibble deterministically).
    $tamperedUrl = str_contains($signedUrl, 'signature=')
        ? preg_replace_callback(
            '/signature=([0-9a-f])([0-9a-f]+)/',
            static fn (array $matches): string => 'signature='.($matches[1] === '0' ? '1' : '0').$matches[2],
            $signedUrl,
        )
        : $signedUrl.'&signature=invalid';
    $this->getJson((string) $tamperedUrl)->assertForbidden();

    // 2. Tenant mismatch -> 403 guest_link_invalid (both wrong tenant and missing tenant).
    $mismatchResp = $this->withHeader('X-Tenant-ID', 'tenant-b')
        ->getJson($signedUrl)
        ->assertForbidden()
        ->assertJsonPath('error', 'guest_link_invalid')
        ->assertHeader('Referrer-Policy', 'no-referrer');
    expect((string) $mismatchResp->headers->get('Cache-Control'))->toContain('no-store');

    $this->withoutHeader('X-Tenant-ID')
        ->getJson($signedUrl)
        ->assertForbidden()
        ->assertJsonPath('error', 'guest_link_invalid');

    // 3. Strict tenancy without tenant header -> 403 invalid_tenant_context.
    config()->set('form-builder.tenancy.strict', true);
    $this->withoutHeader('X-Tenant-ID')
        ->getJson($signedUrl)
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_tenant_context');
    config()->set('form-builder.tenancy.strict', false);

    // 4. Signed URL carrying a purpose='form' token or mismatched formKey -> 403 guest_link_invalid.
    $formToken = ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: GuestLinkTestAllowedForm::class,
        formId: 'guest-link-test-allowed',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: 'tenant-a',
        ownerKey: ContextSigner::GUEST_LINK_PREFIX.'form-token-abuse',
        idempotencyKey: 'idem-guest-abuse',
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now->getTimestamp(),
        expiresAt: $expires->getTimestamp(),
    ));
    $wrongPurposeUrl = URL::temporarySignedRoute('form-builder.guest.show', $expires, [
        'formKey' => 'guest-link-test-allowed',
        'token' => $formToken,
    ]);
    $this->withHeader('X-Tenant-ID', 'tenant-a')
        ->getJson($wrongPurposeUrl)
        ->assertForbidden()
        ->assertJsonPath('error', 'guest_link_invalid');

    $wrongFormKeyUrl = URL::temporarySignedRoute('form-builder.guest.show', $expires, [
        'formKey' => 'guest-link-test-disabled',
        'token' => $guestToken,
    ]);
    $this->withHeader('X-Tenant-ID', 'tenant-a')
        ->getJson($wrongFormKeyUrl)
        ->assertForbidden()
        ->assertJsonPath('error', 'guest_link_invalid');

    // 5. Expired URL -> 403.
    Carbon::setTestNow($expires->addSecond());
    CarbonImmutable::setTestNow($expires->addSecond());
    $this->withHeader('X-Tenant-ID', 'tenant-a')
        ->getJson($signedUrl)
        ->assertForbidden();
});

it('serves valid signed guest URLs with security headers and mints a purpose=form contextToken', function (): void {
    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    config()->set('form-builder.tenancy.resolver', GuestLinkTestHeaderResolver::class);
    FormBuilder::register(GuestLinkTestAllowedForm::class);

    $expires = $now->addMinutes(20);
    $signedUrl = FormBuilder::signedGuestUrl(
        GuestLinkTestAllowedForm::class,
        $expires,
        context: ['tenantId' => 'tenant-a'],
    );

    $sessionCookie = (string) config('session.cookie', 'laravel_session');
    $sessionId = 'guestValidSession00000000000000000000001';
    $this->withCredentials()->withCookie($sessionCookie, $sessionId);
    $this->app['session']->driver()->setId($sessionId);
    $this->app['session']->driver()->start();

    $response = $this->withHeader('X-Tenant-ID', 'tenant-a')
        ->getJson($signedUrl)
        ->assertOk()
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertJsonStructure(['id', 'schema', 'contextToken'])
        ->assertJsonPath('id', 'guest-link-test-allowed');

    expect($response->headers->getCacheControlDirective('no-store'))->toBeTrue();
    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');

    $mintedToken = (string) $response->json('contextToken');
    expect($mintedToken)->not->toBe('');

    $verifyRequest = Request::create('/__test-guest-submit', 'POST');
    $verifyRequest->setLaravelSession($this->app['session']->driver());
    $payload = ContextSigner::verify(
        token: $mintedToken,
        request: $verifyRequest,
        expectedFormKey: 'guest-link-test-allowed',
        allowSchemaLoad: false,
        expectedTenantId: 'tenant-a',
    );

    expect($payload->purpose)->toBe('form');
    expect($payload->ownerKey)->toStartWith(ContextSigner::GUEST_LINK_PREFIX);
    expect($payload->tenantId)->toBe('tenant-a');
    expect($payload->expiresAt)->toBeLessThanOrEqual($expires->getTimestamp());
});

it('never accepts a purpose=guest token directly on ContextSigner::verify(), /schema, /validate, or submit()', function (): void {
    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    FormBuilder::register(GuestLinkTestAllowedForm::class);
    $user = TestUser::query()->create(['name' => 'Auth User', 'email' => 'guest-direct-auth@test.local']);

    $signedUrl = FormBuilder::signedGuestUrl(GuestLinkTestAllowedForm::class, $now->addMinutes(15));
    $guestToken = guestLinkTestExtractToken($signedUrl, 'guest-link-test-allowed');

    $authReq = Request::create('/__test-guest-submit', 'POST', ['full_name' => 'Ada']);
    $authReq->headers->set('X-Form-Context-Token', $guestToken);
    $authReq->setUserResolver(static fn (): TestUser => $user);

    expect(static fn () => ContextSigner::verify($guestToken, $authReq, 'guest-link-test-allowed', allowSchemaLoad: false))
        ->toThrow(InvalidContextTokenException::class);

    expect(static fn () => ContextSigner::verify($guestToken, $authReq, 'guest-link-test-allowed', allowSchemaLoad: true))
        ->toThrow(InvalidContextTokenException::class);

    expect(static fn () => GuestLinkTestAllowedForm::make()->submit($authReq))
        ->toThrow(InvalidContextTokenException::class);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $guestToken)
        ->getJson('/_form-builder/guest-link-test-allowed/schema')
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $guestToken)
        ->postJson('/_form-builder/guest-link-test-allowed/validate', ['full_name' => 'Ada'])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');
});

it('binds minted guest form tokens to the originating session and supports stateless X-Form-Guest-Token fallback', function (): void {
    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    config()->set('form-builder.tenancy.resolver', GuestLinkTestHeaderResolver::class);
    FormBuilder::register(GuestLinkTestAllowedForm::class);
    GuestLinkTestAllowedForm::$idempotency = true;
    GuestLinkTestAllowedForm::$throwInHandle = false;
    GuestLinkTestAllowedForm::$handleCalls = 0;

    $signedUrlA = FormBuilder::signedGuestUrl(
        GuestLinkTestAllowedForm::class,
        $now->addMinutes(15),
        context: ['tenantId' => 'tenant-a'],
    );
    $signedUrlOther = FormBuilder::signedGuestUrl(
        GuestLinkTestAllowedForm::class,
        $now->addMinutes(15),
        context: ['tenantId' => 'tenant-a'],
    );
    $guestTokenA = guestLinkTestExtractToken($signedUrlA, 'guest-link-test-allowed');
    $guestTokenOther = guestLinkTestExtractToken($signedUrlOther, 'guest-link-test-allowed');

    // Use two distinct sessions sharing a single ArraySessionHandler (mirrors production session storage).
    $handler = new ArraySessionHandler(120);
    $sessionIdA = 'guestSessionAlpha00000000000000000000001';
    $sessionIdB = 'guestSessionBravo00000000000000000000002';

    $controller = $this->app->make(GuestFormController::class);
    $getRequestA = guestLinkTestSessionRequest($signedUrlA, 'GET', $sessionIdA, $handler, 'tenant-a');
    $showResponse = $controller->show($getRequestA, 'guest-link-test-allowed', $guestTokenA);
    $getRequestA->session()->save();

    expect($showResponse->getStatusCode())->toBe(200);
    $decoded = json_decode((string) $showResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $mintedFormToken = (string) $decoded['contextToken'];

    // Same session (Session A) verifies and submits cleanly.
    $submitA = guestLinkTestSessionRequest('/__test-guest-submit', 'POST', $sessionIdA, $handler, 'tenant-a');
    $submitA->request->set('full_name', 'Session A Guest');
    $submitA->headers->set('X-Form-Context-Token', $mintedFormToken);

    expect(ContextSigner::verify($mintedFormToken, $submitA, 'guest-link-test-allowed', false, 'tenant-a')->purpose)
        ->toBe('form');
    expect(GuestLinkTestAllowedForm::make()->submit($submitA))->toBe([
        'ok' => true,
        'data' => ['full_name' => 'Session A Guest'],
    ]);
    expect(GuestLinkTestAllowedForm::$handleCalls)->toBe(1);

    // Different session (Session B) cannot replay Session A's minted form token.
    $submitB = guestLinkTestSessionRequest('/__test-guest-submit', 'POST', $sessionIdB, $handler, 'tenant-a');
    $submitB->request->set('full_name', 'Session B Attacker');
    $submitB->headers->set('X-Form-Context-Token', $mintedFormToken);

    expect(static fn () => ContextSigner::verify($mintedFormToken, $submitB, 'guest-link-test-allowed', false, 'tenant-a'))
        ->toThrow(InvalidContextTokenException::class);
    expect(static fn () => GuestLinkTestAllowedForm::make()->submit($submitB))
        ->toThrow(InvalidContextTokenException::class);
    expect(GuestLinkTestAllowedForm::$handleCalls)->toBe(1);

    // Stateless fallback (no session attached to request):
    $statelessMissing = Request::create('/__test-guest-submit', 'POST', ['full_name' => 'Stateless']);
    $statelessMissing->headers->set('X-Tenant-ID', 'tenant-a');
    $statelessMissing->headers->set('X-Form-Context-Token', $mintedFormToken);
    expect(static fn () => ContextSigner::verify($mintedFormToken, $statelessMissing, 'guest-link-test-allowed', false, 'tenant-a'))
        ->toThrow(InvalidContextTokenException::class);

    $statelessWrongGuest = Request::create('/__test-guest-submit', 'POST', ['full_name' => 'Stateless']);
    $statelessWrongGuest->headers->set('X-Tenant-ID', 'tenant-a');
    $statelessWrongGuest->headers->set('X-Form-Context-Token', $mintedFormToken);
    $statelessWrongGuest->headers->set(ContextSigner::GUEST_TOKEN_HEADER, $guestTokenOther);
    expect(static fn () => ContextSigner::verify($mintedFormToken, $statelessWrongGuest, 'guest-link-test-allowed', false, 'tenant-a'))
        ->toThrow(InvalidContextTokenException::class);

    $statelessFormAsHeader = Request::create('/__test-guest-submit', 'POST', ['full_name' => 'Stateless']);
    $statelessFormAsHeader->headers->set('X-Tenant-ID', 'tenant-a');
    $statelessFormAsHeader->headers->set('X-Form-Context-Token', $mintedFormToken);
    $statelessFormAsHeader->headers->set(ContextSigner::GUEST_TOKEN_HEADER, $mintedFormToken);
    expect(static fn () => ContextSigner::verify($mintedFormToken, $statelessFormAsHeader, 'guest-link-test-allowed', false, 'tenant-a'))
        ->toThrow(InvalidContextTokenException::class);

    $statelessWrongTenant = Request::create('/__test-guest-submit', 'POST', ['full_name' => 'Stateless']);
    $statelessWrongTenant->headers->set('X-Tenant-ID', 'tenant-b');
    $statelessWrongTenant->headers->set('X-Form-Context-Token', $mintedFormToken);
    $statelessWrongTenant->headers->set(ContextSigner::GUEST_TOKEN_HEADER, $guestTokenA);
    expect(static fn () => ContextSigner::verify($mintedFormToken, $statelessWrongTenant, 'guest-link-test-allowed', false, 'tenant-b'))
        ->toThrow(InvalidContextTokenException::class);

    // Valid stateless request with a fresh minted form token and matching X-Form-Guest-Token header succeeds.
    $statelessShowResponse = $controller->show(
        guestLinkTestSessionRequest($signedUrlA, 'GET', $sessionIdA, $handler, 'tenant-a'),
        'guest-link-test-allowed',
        $guestTokenA,
    );
    $statelessDecoded = json_decode((string) $statelessShowResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $statelessFormToken = (string) $statelessDecoded['contextToken'];
    expect($statelessFormToken)->not->toBe($mintedFormToken);

    $statelessValid = Request::create('/__test-guest-submit', 'POST', ['full_name' => 'Stateless Guest']);
    $statelessValid->headers->set('X-Tenant-ID', 'tenant-a');
    $statelessValid->headers->set('X-Form-Context-Token', $statelessFormToken);
    $statelessValid->headers->set(ContextSigner::GUEST_TOKEN_HEADER, $guestTokenA);

    expect(ContextSigner::verify($statelessFormToken, $statelessValid, 'guest-link-test-allowed', false, 'tenant-a')->purpose)
        ->toBe('form');
    expect(GuestLinkTestAllowedForm::make()->submit($statelessValid))->toBe([
        'ok' => true,
        'data' => ['full_name' => 'Stateless Guest'],
    ]);
    expect(GuestLinkTestAllowedForm::$handleCalls)->toBe(2);
});

it('consumes singleUse guest links only after commit and returns 410 guest_link_consumed on subsequent GET and POST submit', function (): void {
    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    FormBuilder::register(GuestLinkTestAllowedForm::class);
    Route::post('/__test-guest-submit', static fn (Request $request) => GuestLinkTestAllowedForm::make()->submit($request))
        ->middleware('web');

    GuestLinkTestAllowedForm::$idempotency = true;
    GuestLinkTestAllowedForm::$throwInHandle = false;
    GuestLinkTestAllowedForm::$handleCalls = 0;

    $signedUrl = FormBuilder::signedGuestUrl(
        GuestLinkTestAllowedForm::class,
        $now->addMinutes(15),
        singleUse: true,
    );

    $sessionCookie = (string) config('session.cookie', 'laravel_session');
    $sessionId = 'guestSingleUseSess0000000000000000000001';
    $this->withCredentials()->withCookie($sessionCookie, $sessionId);
    $this->app['session']->driver()->setId($sessionId);
    $this->app['session']->driver()->start();

    // Open two tabs BEFORE first submit -> both GET requests return 200 with distinct contextTokens/idempotencyKeys.
    $tab1Token = (string) $this->getJson($signedUrl)->assertOk()->json('contextToken');
    $tab2Token = (string) $this->getJson($signedUrl)->assertOk()->json('contextToken');
    $tabRollbackToken = (string) $this->getJson($signedUrl)->assertOk()->json('contextToken');
    expect($tab1Token)->not->toBe($tab2Token);

    // Rolled-back submit must NOT consume the single-use guest link.
    GuestLinkTestAllowedForm::$throwInHandle = true;
    $guestToken = guestLinkTestExtractToken($signedUrl, 'guest-link-test-allowed');
    $rollbackReq = Request::create('/__test-guest-submit', 'POST', ['full_name' => 'Rollback Attempt']);
    $rollbackReq->headers->set('X-Form-Context-Token', $tabRollbackToken);
    $rollbackReq->headers->set(ContextSigner::GUEST_TOKEN_HEADER, $guestToken);
    expect(static fn () => GuestLinkTestAllowedForm::make()->submit($rollbackReq))
        ->toThrow(RuntimeException::class);

    GuestLinkTestAllowedForm::$throwInHandle = false;
    $this->getJson($signedUrl)->assertOk();

    // First committing submit succeeds and consumes the link.
    $this->withHeader('X-Form-Context-Token', $tab1Token)
        ->postJson('/__test-guest-submit', ['full_name' => 'First Valid Submit'])
        ->assertOk();
    expect(GuestLinkTestAllowedForm::$handleCalls)->toBe(2);

    // Subsequent GET returns 410 guest_link_consumed with security headers.
    $consumedGet = $this->withoutHeader('X-Form-Context-Token')
        ->getJson($signedUrl)
        ->assertStatus(410)
        ->assertJsonPath('error', 'guest_link_consumed')
        ->assertHeader('Referrer-Policy', 'no-referrer');
    expect((string) $consumedGet->headers->get('Cache-Control'))->toContain('no-store');

    // Subsequent POST submit with a fresh contextToken (tab 2) returns 410 guest_link_consumed.
    $this->withHeader('X-Form-Context-Token', $tab2Token)
        ->postJson('/__test-guest-submit', ['full_name' => 'Second Tab Submit'])
        ->assertStatus(410)
        ->assertJsonPath('error', 'guest_link_consumed');
    expect(GuestLinkTestAllowedForm::$handleCalls)->toBe(2);

    // When idempotency is disabled, replaying the exact same token also returns 410 guest_link_consumed.
    GuestLinkTestAllowedForm::$idempotency = false;
    $signedUrlNoIdem = FormBuilder::signedGuestUrl(
        GuestLinkTestAllowedForm::class,
        $now->addMinutes(15),
        singleUse: true,
    );
    $noIdemToken = (string) $this->withoutHeader('X-Form-Context-Token')
        ->getJson($signedUrlNoIdem)
        ->assertOk()
        ->json('contextToken');

    $this->withHeader('X-Form-Context-Token', $noIdemToken)
        ->postJson('/__test-guest-submit', ['full_name' => 'No Idem First'])
        ->assertOk();
    expect(GuestLinkTestAllowedForm::$handleCalls)->toBe(3);

    $this->withHeader('X-Form-Context-Token', $noIdemToken)
        ->postJson('/__test-guest-submit', ['full_name' => 'No Idem Replay'])
        ->assertStatus(410)
        ->assertJsonPath('error', 'guest_link_consumed');
    expect(GuestLinkTestAllowedForm::$handleCalls)->toBe(3);
});

it('revokes consumed single-use guest tokens on auxiliary endpoints, rejects disabled guest links, forwards guestContext, and enforces pre-commit replay protection', function (): void {
    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    // 1. guestContext is forwarded to $authContext['guestContext'] during GuestFormController@show.
    $contextForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'guest-context-test';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/__test-guest-context', 'POST')->allowGuestLinks(true);
        }

        public function schema(): array
        {
            return [
                TextInput::make('name')->required(),
                TextInput::make('vip_note')
                    ->canSee(static fn (array $ctx): bool => ($ctx['guestContext']['tier'] ?? null) === 'vip'),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };
    FormBuilder::register($contextForm::class);
    FormBuilder::register(GuestLinkTestAllowedForm::class);
    FormBuilder::register(GuestLinkTestDisabledForm::class);
    Route::post('/__test-guest-idemp-replay', static fn (Request $request) => GuestLinkTestAllowedForm::make()->submit($request))
        ->middleware('web');

    $vipUrl = FormBuilder::signedGuestUrl($contextForm::class, $now->addMinutes(15), context: ['tier' => 'vip']);
    $vipResp = $this->getJson($vipUrl)->assertOk();
    $vipNames = array_column($vipResp->json('schema'), 'name');
    expect($vipNames)->toContain('vip_note');

    // 2. Single-use consumed link returns 410 on same-idempotencyKey submit replay AND 403 on auxiliary endpoints.
    GuestLinkTestAllowedForm::$idempotency = true;
    GuestLinkTestAllowedForm::$throwInHandle = false;
    GuestLinkTestAllowedForm::$handleCalls = 0;

    $sessionCookie = (string) config('session.cookie', 'laravel_session');
    $sessionId = 'guestRevokeAuxSess0000000000000000000001';
    $this->withCredentials()->withCookie($sessionCookie, $sessionId);
    $this->app['session']->driver()->setId($sessionId);
    $this->app['session']->driver()->start();

    $singleUseUrl = FormBuilder::signedGuestUrl(GuestLinkTestAllowedForm::class, $now->addMinutes(15), singleUse: true);
    $mintedToken = (string) $this->getJson($singleUseUrl)->assertOk()->json('contextToken');

    $this->withHeader('X-Form-Context-Token', $mintedToken)
        ->postJson('/__test-guest-idemp-replay', ['full_name' => 'First'])
        ->assertOk();
    expect(GuestLinkTestAllowedForm::$handleCalls)->toBe(1);

    // Same contextToken (same idempotencyKey!) MUST return 410 guest_link_consumed, not cached 200 replay!
    $this->withHeader('X-Form-Context-Token', $mintedToken)
        ->postJson('/__test-guest-idemp-replay', ['full_name' => 'Replay'])
        ->assertStatus(410)
        ->assertJsonPath('error', 'guest_link_consumed');
    expect(GuestLinkTestAllowedForm::$handleCalls)->toBe(1);

    // Auxiliary endpoint (/validate and /schema) rejects consumed single-use token with 403.
    $this->withHeader('X-Form-Context-Token', $mintedToken)
        ->postJson('/_form-builder/guest-link-test-allowed/validate', ['full_name' => 'After Consume'])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    $this->withHeader('X-Form-Context-Token', $mintedToken)
        ->getJson('/_form-builder/guest-link-test-allowed/schema')
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    // 3. Forged guest_link:* token targeting a form with allowGuestLinks(false) is rejected by RunFormMiddleware and submit().
    $forgedGuestFormToken = ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: GuestLinkTestDisabledForm::class,
        formId: 'guest-link-test-disabled',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: null,
        ownerKey: ContextSigner::GUEST_LINK_PREFIX.'forged-link-1',
        idempotencyKey: 'idem-forged-disabled',
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now->getTimestamp(),
        expiresAt: $now->addMinutes(15)->getTimestamp(),
    ));
    $this->app['session']->driver()->put(
        ContextSigner::GUEST_SESSION_KEY_PREFIX.'forged-link-1',
        ContextSigner::guestSessionBinding(
            tap(Request::create('/'), fn (Request $r) => $r->setLaravelSession($this->app['session']->driver())),
            ContextSigner::GUEST_LINK_PREFIX.'forged-link-1',
        ),
    );
    $this->app['session']->driver()->save();

    $this->withHeader('X-Form-Context-Token', $forgedGuestFormToken)
        ->postJson('/_form-builder/guest-link-test-disabled/validate', ['note' => 'Nope'])
        ->assertForbidden()
        ->assertJsonPath('error', 'guest_link_disabled');

    Route::post('/__test-guest-disabled-submit', static fn (Request $request) => GuestLinkTestDisabledForm::make()->submit($request))
        ->middleware('web');
    $this->withHeader('X-Form-Context-Token', $forgedGuestFormToken)
        ->postJson('/__test-guest-disabled-submit', ['note' => 'Nope'])
        ->assertForbidden()
        ->assertJsonPath('error', 'guest_link_disabled');
});

it('round-trips guestContext inside minted contextToken across /validate and submit()', function (): void {
    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'guest-context-roundtrip';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/__test-guest-ctx-submit', 'POST')->allowGuestLinks(true);
        }

        public function schema(): array
        {
            return [
                TextInput::make('name')->required(),
                TextInput::make('vip_code')
                    ->required()
                    ->canSee(static fn (array $ctx): bool => ($ctx['guestContext']['tier'] ?? null) === 'vip'),
                TextInput::make('vip_perk')
                    ->canEdit(static fn (array $ctx): bool => ($ctx['guestContext']['tier'] ?? null) === 'vip'),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };
    $formClass = $form::class;
    FormBuilder::register($formClass);

    $sessionCookie = (string) config('session.cookie', 'laravel_session');
    $sessionId = 'guestCtxRoundTripSess0000000000000000001';
    $this->withCredentials()->withCookie($sessionCookie, $sessionId);
    $this->app['session']->driver()->setId($sessionId);
    $this->app['session']->driver()->start();

    $vipUrl = FormBuilder::signedGuestUrl($formClass, $now->addMinutes(15), context: ['tier' => 'vip']);
    $vipShow = $this->getJson($vipUrl)->assertOk();
    $vipToken = (string) $vipShow->json('contextToken');

    $verifyReq = Request::create('/__test-guest-ctx-submit', 'POST');
    $verifyReq->setLaravelSession($this->app['session']->driver());
    $verifiedVip = ContextSigner::verify($vipToken, $verifyReq, 'guest-context-roundtrip', false);
    expect($verifiedVip->meta['guestContext'] ?? null)->toBe(['tier' => 'vip']);

    // /validate enforces guestContext-gated required field.
    $this->withHeader('X-Form-Context-Token', $vipToken)
        ->postJson('/_form-builder/guest-context-roundtrip/validate', [
            'name' => 'VIP Guest',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['vip_code']);

    $this->withHeader('X-Form-Context-Token', $vipToken)
        ->postJson('/_form-builder/guest-context-roundtrip/validate', [
            'name' => 'VIP Guest',
            'vip_code' => 'GOLD-99',
            'vip_perk' => 'Lounge Access',
        ])
        ->assertNoContent();

    // submit() enforces guestContext-gated required field.
    $missingVipSubmit = Request::create('/__test-guest-ctx-submit', 'POST', ['name' => 'VIP Guest']);
    $missingVipSubmit->headers->set('X-Form-Context-Token', $vipToken);
    $missingVipSubmit->setLaravelSession($this->app['session']->driver());
    expect(static fn () => (new $formClass)->submit($missingVipSubmit))
        ->toThrow(FormValidationException::class);

    $validVipSubmit = Request::create('/__test-guest-ctx-submit', 'POST', [
        'name' => 'VIP Guest',
        'vip_code' => 'GOLD-99',
        'vip_perk' => 'Lounge Access',
    ]);
    $validVipSubmit->headers->set('X-Form-Context-Token', $vipToken);
    $validVipSubmit->setLaravelSession($this->app['session']->driver());
    expect((new $formClass)->submit($validVipSubmit))->toBe([
        'name' => 'VIP Guest',
        'vip_code' => 'GOLD-99',
        'vip_perk' => 'Lounge Access',
    ]);

    // Standard (non-VIP) guestContext hides vip_code and makes vip_perk read-only across /validate and submit().
    $stdUrl = FormBuilder::signedGuestUrl($formClass, $now->addMinutes(15), context: ['tier' => 'standard']);
    $stdToken = (string) $this->withoutHeader('X-Form-Context-Token')->getJson($stdUrl)->assertOk()->json('contextToken');

    $this->withHeader('X-Form-Context-Token', $stdToken)
        ->postJson('/_form-builder/guest-context-roundtrip/validate', [
            'name' => 'Standard Guest',
        ])
        ->assertNoContent();

    $stdSubmit = Request::create('/__test-guest-ctx-submit', 'POST', [
        'name' => 'Standard Guest',
        'vip_code' => 'SPOOFED',
        'vip_perk' => 'SPOOFED',
    ]);
    $stdSubmit->headers->set('X-Form-Context-Token', $stdToken);
    $stdSubmit->setLaravelSession($this->app['session']->driver());
    expect((new $formClass)->submit($stdSubmit))->toBe([
        'name' => 'Standard Guest',
    ]);
});

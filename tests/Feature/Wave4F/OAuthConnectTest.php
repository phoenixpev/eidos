<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ConnectionProviderContract;
use Eidos\Forms\Destinations\Connections\ConnectionCredentials;
use Eidos\Forms\Destinations\Connections\ConnectionManager;
use Eidos\Forms\Destinations\Models\FormDestinationConnection;
use Eidos\Forms\Destinations\OAuth\OAuthConnectionService;
use Eidos\Forms\Destinations\OAuth\OAuthPkce;
use Eidos\Forms\Destinations\OAuth\OAuthStatePayload;
use Eidos\Forms\Destinations\OAuth\OAuthStateStore;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;

final class W4FFakeOAuthProvider implements ConnectionProviderContract
{
    public ?string $lastCodeVerifier = null;

    public ?string $lastChallenge = null;

    public bool $throwOnExchange = false;

    public function driver(): string
    {
        return 'fake-oauth';
    }

    public function credentials(FormDestinationConnection $connection): ConnectionCredentials
    {
        return new ConnectionCredentials($connection->id, $this->driver(), 'oauth', $connection->access_token);
    }

    public function refresh(FormDestinationConnection $connection): FormDestinationConnection
    {
        return $connection;
    }

    public function authorizationUrl(array $state): string
    {
        $this->lastChallenge = is_string($state['code_challenge'] ?? null) ? $state['code_challenge'] : null;

        return 'https://oauth.example.test/authorize?'.http_build_query([
            'state' => $state['state'] ?? '',
            'code_challenge' => $state['code_challenge'] ?? '',
            'code_challenge_method' => $state['code_challenge_method'] ?? '',
            'redirect_uri' => $state['redirect_uri'] ?? '',
        ]);
    }

    public function exchangeCode(string $code, array $state): FormDestinationConnection
    {
        $this->lastCodeVerifier = is_string($state['code_verifier'] ?? null) ? $state['code_verifier'] : null;

        if ($this->throwOnExchange) {
            throw new RuntimeException("Provider failed for code={$code} verifier={$this->lastCodeVerifier} secret=super-client-secret");
        }

        /** @var FormDestinationConnection $connection */
        $connection = FormDestinationConnection::query()->create([
            'tenant_id' => $state['tenant_id'] ?? null,
            'key' => (string) ($state['key'] ?? 'conn'),
            'driver' => $this->driver(),
            'source' => 'database',
            'auth_type' => 'oauth',
            'access_token' => 'fresh-access-token',
            'status' => 'active',
        ]);

        return $connection;
    }

    public function revoke(FormDestinationConnection $connection): void {}
}

function w4fMountOAuthAdminRoutes(Router $router): Closure
{
    $original = $router->getRoutes();
    $router->setRoutes(new RouteCollection);
    require __DIR__.'/../../../routes/form-builder.php';
    $router->getRoutes()->refreshNameLookups();
    $router->getRoutes()->refreshActionLookups();

    return static function () use ($router, $original): void {
        $router->setRoutes($original);
        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();
    };
}

beforeEach(function (): void {
    Cache::flush();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 12:00:00 UTC'));
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('generates and verifies RFC 7636 S256 PKCE verifiers and challenges', function (): void {
    $verifier = OAuthPkce::generateVerifier();
    expect(strlen($verifier))->toBeGreaterThanOrEqual(43)
        ->and(strlen($verifier))->toBeLessThanOrEqual(128)
        ->and(OAuthPkce::isValidVerifier($verifier))->toBeTrue();

    $challenge = OAuthPkce::challengeS256($verifier);
    expect($challenge)->not->toContain('=')->not->toContain('+')->not->toContain('/')
        ->and(OAuthPkce::verifyS256($verifier, $challenge))->toBeTrue()
        ->and(OAuthPkce::verifyS256($verifier, 'wrong-challenge'))->toBeFalse()
        ->and(OAuthPkce::verifyS256('short', $challenge))->toBeFalse();

    expect(static fn () => OAuthPkce::generateVerifier(16))->toThrow(InvalidArgumentException::class);
    expect(static fn () => OAuthPkce::generateVerifier(128))->toThrow(InvalidArgumentException::class);
    expect(static fn () => OAuthPkce::challengeS256('too-short'))->toThrow(InvalidArgumentException::class);
});

it('stores encrypted OAuth state single-use via Cache::pull and binds driver, tenant, and user', function (): void {
    $store = app(OAuthStateStore::class);
    $verifier = OAuthPkce::generateVerifier();
    $payload = new OAuthStatePayload(
        driver: 'hubspot',
        tenantScope: 'tenant-a',
        tenantId: 'tenant-a',
        userId: '7',
        key: 'hs-main',
        label: 'HubSpot Main',
        codeVerifier: $verifier,
        nonce: 'nonce-1234',
        expiresAt: CarbonImmutable::now('UTC')->addMinutes(10)->getTimestamp(),
        redirectUri: 'https://app.test/_form-builder/oauth/hubspot/callback',
        scopes: ['crm.objects.contacts.write'],
    );

    $state = $store->store($payload, 10);
    expect(OAuthStateStore::isValidStateFormat($state))->toBeTrue();

    // Cached entry is encrypted and never leaks raw code_verifier.
    $rawCached = Cache::store()->get('fb:oauth-state:'.hash('sha256', $state));
    expect($rawCached)->toBeString()->not->toContain($verifier);

    // First consume succeeds; replay immediately returns null.
    $consumed = $store->consume($state, 'hubspot', 'tenant-a', '7');
    expect($consumed)->not->toBeNull()
        ->and($consumed->codeVerifier)->toBe($verifier);
    expect($store->consume($state, 'hubspot', 'tenant-a', '7'))->toBeNull();

    // Mismatched driver/tenant/user consumes and discards entry so probing cannot replay.
    $wrongDriverState = $store->store($payload, 10);
    expect($store->consume($wrongDriverState, 'salesforce', 'tenant-a', '7'))->toBeNull();
    expect($store->consume($wrongDriverState, 'hubspot', 'tenant-a', '7'))->toBeNull();

    $wrongTenantState = $store->store($payload, 10);
    expect($store->consume($wrongTenantState, 'hubspot', 'tenant-b', '7'))->toBeNull();

    $wrongUserState = $store->store($payload, 10);
    expect($store->consume($wrongUserState, 'hubspot', 'tenant-a', '99'))->toBeNull();

    // Expired state returns null.
    $expired = new OAuthStatePayload(
        driver: 'hubspot',
        tenantScope: '_global',
        tenantId: null,
        userId: '7',
        key: 'hs-main',
        label: null,
        codeVerifier: $verifier,
        nonce: 'nonce-exp',
        expiresAt: CarbonImmutable::now('UTC')->subSecond()->getTimestamp(),
        redirectUri: 'https://app.test/_form-builder/oauth/hubspot/callback',
    );
    $expiredState = $store->store($expired, 1);
    expect($store->consume($expiredState, 'hubspot', null, '7'))->toBeNull();

    // Malformed state fails without throwing.
    expect($store->consume('not-hex', 'hubspot', null, '7'))->toBeNull();

    // discard() removes active state.
    $discarded = $store->store($payload, 10);
    $store->discard($discarded);
    expect($store->consume($discarded, 'hubspot', 'tenant-a', '7'))->toBeNull();
});

it('enforces oauth_disabled, PKCE code exchange, secret scrubbing, and admin authz boundaries', function (): void {
    config()->set('form-builder.admin.enabled', true);
    config()->set('form-builder.integrations.oauth.enabled', false);
    config()->set('form-builder.integrations.oauth.providers.fake-oauth', [
        'client_secret' => 'super-client-secret',
    ]);

    $provider = new W4FFakeOAuthProvider;
    app(ConnectionManager::class)->extend('fake-oauth', static fn (): ConnectionProviderContract => $provider);

    $admin = TestUser::query()->create(['name' => 'Admin', 'email' => 'oauth-admin@test.local']);
    Gate::define('form-builder.integrations.manage', static fn (TestUser $u): bool => $u->id === $admin->id);

    $restore = w4fMountOAuthAdminRoutes(app('router'));

    try {
        // Unauthenticated -> 401.
        $this->postJson('/form-builder/admin/integrations/connections/fake-oauth/authorize', ['key' => 'conn-1'])
            ->assertUnauthorized();

        // Missing ability -> 403 missing_ability.
        $guest = TestUser::query()->create(['name' => 'No Perm', 'email' => 'oauth-guest@test.local']);
        $this->actingAs($guest)
            ->postJson('/form-builder/admin/integrations/connections/fake-oauth/authorize', ['key' => 'conn-1'])
            ->assertForbidden()
            ->assertJsonPath('code', FormErrorCode::MissingAbility->value);

        // Disabled -> 422 oauth_disabled on both authorize and callback.
        $this->actingAs($admin)
            ->postJson('/form-builder/admin/integrations/connections/fake-oauth/authorize', ['key' => 'conn-1'])
            ->assertStatus(422)
            ->assertJsonPath('code', FormErrorCode::OauthDisabled->value);

        $this->actingAs($admin)
            ->getJson('/_form-builder/oauth/fake-oauth/callback?code=abc&state='.str_repeat('a', 64))
            ->assertStatus(422)
            ->assertJsonPath('code', FormErrorCode::OauthDisabled->value);

        // Enable OAuth and complete PKCE flow.
        config()->set('form-builder.integrations.oauth.enabled', true);

        $startRes = $this->actingAs($admin)
            ->postJson('/form-builder/admin/integrations/connections/fake-oauth/authorize', ['key' => 'conn-pkce'])
            ->assertOk()
            ->assertJsonStructure(['redirect_url', 'expires_at']);

        $redirectUrl = (string) $startRes->json('redirect_url');
        parse_str((string) parse_url($redirectUrl, PHP_URL_QUERY), $query);
        $state = (string) ($query['state'] ?? '');
        expect($query['code_challenge_method'] ?? null)->toBe('S256')
            ->and($state)->not->toBe('');

        $this->actingAs($admin)
            ->getJson('/_form-builder/oauth/fake-oauth/callback?code=auth-code-99&state='.$state)
            ->assertOk()
            ->assertJsonPath('data.key', 'conn-pkce')
            ->assertJsonPath('data.driver', 'fake-oauth');

        expect($provider->lastCodeVerifier)->not->toBeNull()
            ->and(OAuthPkce::verifyS256((string) $provider->lastCodeVerifier, (string) $provider->lastChallenge))->toBeTrue();

        // Replaying consumed state fails with 403 forbidden.
        $this->actingAs($admin)
            ->getJson('/_form-builder/oauth/fake-oauth/callback?code=auth-code-99&state='.$state)
            ->assertForbidden()
            ->assertJsonPath('code', FormErrorCode::Forbidden->value);

        // Exchange failure scrubs code, verifier, and client_secret.
        $provider->throwOnExchange = true;
        $service = app(OAuthConnectionService::class);
        $start2 = $service->startAuthorization('fake-oauth', 'conn-fail', null, null, $admin);
        parse_str((string) parse_url($start2['redirect_url'], PHP_URL_QUERY), $query2);

        try {
            $service->handleCallback('fake-oauth', 'secret-auth-code', (string) $query2['state'], null, $admin);
            $this->fail('Expected FormBuilderException token_exchange_failed.');
        } catch (FormBuilderException $exception) {
            expect($exception->errorCode)->toBe(FormErrorCode::TokenExchangeFailed->value)
                ->and($exception->statusCode)->toBe(502)
                ->and($exception->getMessage())->not->toContain('secret-auth-code')
                ->and($exception->getMessage())->not->toContain('super-client-secret');
        }
    } finally {
        $restore();
    }
});

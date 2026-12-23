<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\OAuth;

use Carbon\CarbonImmutable;
use Eidos\Forms\Destinations\Connections\ConnectionManager;
use Eidos\Forms\Destinations\Models\FormDestinationConnection;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\Redactor;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Routing\UrlGenerator;
use RuntimeException;
use SensitiveParameter;
use Throwable;

final class OAuthConnectionService
{
    public const string DEFAULT_REDIRECT_ROUTE = 'form-builder.oauth.callback';

    public const int DEFAULT_STATE_TTL_MINUTES = 10;

    public function __construct(
        private readonly ConnectionManager $connections,
        private readonly OAuthStateStore $stateStore,
        private readonly Container $container,
    ) {}

    public function isEnabled(): bool
    {
        if (! $this->container->bound('config')) {
            return false;
        }

        return $this->container->make('config')->get('form-builder.integrations.oauth.enabled', false) === true;
    }

    /**
     * Initiate a PKCE S256 OAuth authorization flow, storing the encrypted raw code_verifier server-side.
     *
     * @param  list<string>  $scopes
     * @return array{redirect_url: string, expires_at: string}
     *
     * @throws FormBuilderException
     * @throws \InvalidArgumentException
     */
    public function startAuthorization(
        string $driver,
        string $key,
        ?string $label,
        ?string $tenantId,
        Authenticatable $user,
        array $scopes = [],
    ): array {
        if (! $this->isEnabled()) {
            throw new FormBuilderException(
                message: 'OAuth connection flows are disabled.',
                errorCode: FormErrorCode::OauthDisabled->value,
                statusCode: 422,
            );
        }

        $provider = $this->connections->provider($driver);
        $oauthConfig = $this->readDriverOAuthConfig($driver, $key);
        $redirectUri = $this->resolveRedirectUri($driver);
        $ttlMinutes = $this->resolveStateTtlMinutes();
        $expiresAt = CarbonImmutable::now('UTC')->addMinutes($ttlMinutes);

        $codeVerifier = OAuthPkce::generateVerifier();
        $codeChallenge = OAuthPkce::challengeS256($codeVerifier);
        $nonce = bin2hex(random_bytes(16));
        $userId = $this->resolveUserId($user);

        $payload = new OAuthStatePayload(
            driver: $driver,
            tenantScope: OAuthStateStore::tenantScope($tenantId),
            tenantId: $tenantId,
            userId: $userId,
            key: $key,
            label: $label,
            codeVerifier: $codeVerifier,
            nonce: $nonce,
            expiresAt: $expiresAt->getTimestamp(),
            redirectUri: $redirectUri,
            scopes: $scopes,
        );

        $stateToken = $this->stateStore->store($payload, $ttlMinutes);

        $redirectUrl = $provider->authorizationUrl([
            ...$oauthConfig,
            'redirect_uri' => $redirectUri,
            'state' => $stateToken,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => OAuthPkce::METHOD_S256,
            'scopes' => $scopes !== [] ? $scopes : ($oauthConfig['scopes'] ?? []),
        ]);

        return [
            'redirect_url' => $redirectUrl,
            'expires_at' => $expiresAt->toIso8601ZuluString(),
        ];
    }

    /**
     * Atomically consume the single-use state token and exchange the authorization code using
     * the server-stored encrypted raw PKCE code_verifier.
     *
     * @throws FormBuilderException
     */
    public function handleCallback(
        string $driver,
        #[SensitiveParameter] string $code,
        string $state,
        ?string $tenantId,
        Authenticatable $user,
    ): FormDestinationConnection {
        if (! $this->isEnabled()) {
            throw new FormBuilderException(
                message: 'OAuth connection flows are disabled.',
                errorCode: FormErrorCode::OauthDisabled->value,
                statusCode: 422,
            );
        }

        $userId = $this->resolveUserId($user);
        $payload = $this->stateStore->consume($state, $driver, $tenantId, $userId);
        if ($payload === null) {
            throw new FormBuilderException(
                message: 'The OAuth state token is invalid, expired, or does not match the current user or tenant.',
                errorCode: FormErrorCode::Forbidden->value,
                statusCode: 403,
            );
        }

        $provider = $this->connections->provider($driver);
        $oauthConfig = $this->readDriverOAuthConfig($driver, $payload->key);
        $clientSecret = is_string($oauthConfig['client_secret'] ?? null) ? $oauthConfig['client_secret'] : '';
        $scrubValues = [$code, $state, $payload->codeVerifier, $payload->nonce];
        if ($clientSecret !== '') {
            $scrubValues[] = $clientSecret;
        }

        try {
            return $provider->exchangeCode($code, [
                ...$oauthConfig,
                'key' => $payload->key,
                'label' => $payload->label,
                'tenant_id' => $payload->tenantId,
                'redirect_uri' => $payload->redirectUri,
                'code_verifier' => $payload->codeVerifier,
                'scopes' => $payload->scopes !== [] ? $payload->scopes : ($oauthConfig['scopes'] ?? []),
                'connected_by_type' => $user::class,
                'connected_by_id' => $userId,
            ]);
        } catch (FormBuilderException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $safeMessage = mb_substr(Redactor::scrub($exception->getMessage(), $scrubValues), 0, 300, 'UTF-8');

            throw new FormBuilderException(
                message: $safeMessage !== '' ? $safeMessage : 'OAuth token exchange failed.',
                errorCode: FormErrorCode::TokenExchangeFailed->value,
                statusCode: 502,
            );
        }
    }

    public function discardState(string $state): void
    {
        $this->stateStore->discard($state);
    }

    private function resolveRedirectUri(string $driver): string
    {
        $routeName = self::DEFAULT_REDIRECT_ROUTE;
        if ($this->container->bound('config')) {
            $configured = $this->container->make('config')->get('form-builder.integrations.oauth.redirect_route', self::DEFAULT_REDIRECT_ROUTE);
            if (is_string($configured) && trim($configured) !== '') {
                $routeName = trim($configured);
            }
        }

        if ($this->container->bound('router') && $this->container->bound('url')) {
            $router = $this->container->make('router');
            if ($router->has($routeName)) {
                /** @var UrlGenerator $url */
                $url = $this->container->make('url');

                return $url->route($routeName, ['driver' => $driver]);
            }
        }

        throw new RuntimeException("OAuth redirect route [{$routeName}] is not registered.");
    }

    /**
     * @return array<string, mixed>
     */
    private function readDriverOAuthConfig(string $driver, string $key): array
    {
        if (! $this->container->bound('config')) {
            return [];
        }

        $config = $this->container->make('config');
        $driverDefaults = $config->get("form-builder.integrations.oauth.providers.{$driver}", []);
        $connectionConfig = $config->get("form-builder.integrations.connections.{$key}", []);

        $merged = [];
        if (is_array($driverDefaults)) {
            $merged = [...$merged, ...$driverDefaults];
        }
        if (is_array($connectionConfig)) {
            $merged = [...$merged, ...$connectionConfig];
        }

        return $merged;
    }

    private function resolveStateTtlMinutes(): int
    {
        if (! $this->container->bound('config')) {
            return self::DEFAULT_STATE_TTL_MINUTES;
        }

        $raw = $this->container->make('config')->get('form-builder.integrations.oauth.state_ttl_minutes', self::DEFAULT_STATE_TTL_MINUTES);
        $minutes = is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : self::DEFAULT_STATE_TTL_MINUTES);

        return max(1, min(60, $minutes));
    }

    private function resolveUserId(Authenticatable $user): string
    {
        $identifier = $user->getAuthIdentifier();
        if (! is_int($identifier) && ! is_string($identifier)) {
            throw new FormBuilderException(
                message: 'Authenticated user identifier is invalid.',
                errorCode: FormErrorCode::Forbidden->value,
                statusCode: 403,
            );
        }

        $id = trim((string) $identifier);
        if ($id === '') {
            throw new FormBuilderException(
                message: 'Authenticated user identifier is missing.',
                errorCode: FormErrorCode::Forbidden->value,
                statusCode: 403,
            );
        }

        return $id;
    }
}

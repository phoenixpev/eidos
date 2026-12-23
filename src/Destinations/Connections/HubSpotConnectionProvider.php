<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Connections;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ConnectionProviderContract;
use Eidos\Forms\Destinations\DeliveryResponseClassifier;
use Eidos\Forms\Destinations\DestinationHttpClientFactory;
use Eidos\Forms\Destinations\Models\FormDestinationConnection;
use Eidos\Forms\Destinations\OAuth\OAuthPkce;
use Eidos\Forms\Events\DestinationConnectionNeedsReauth;
use Eidos\Forms\Events\DestinationConnectionRefreshed;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use SensitiveParameter;
use Throwable;

final class HubSpotConnectionProvider implements ConnectionProviderContract
{
    public const string AUTHORIZE_URL = 'https://app.hubspot.com/oauth/authorize';

    public const string TOKEN_URL = 'https://api.hubapi.com/oauth/v1/token';

    public const string REVOKE_URL_PREFIX = 'https://api.hubapi.com/oauth/v1/refresh-tokens/';

    /** @var list<string> */
    public const array DEFAULT_SCOPES = ['crm.objects.contacts.write'];

    /** @var list<string> */
    private const array ALLOWED_HOSTS = ['api.hubapi.com'];

    private readonly CacheRepository $cache;

    public function __construct(
        private readonly DestinationHttpClientFactory $httpFactory,
        ?CacheRepository $cache = null,
    ) {
        $this->cache = $cache ?? Cache::store();
    }

    public function driver(): string
    {
        return 'hubspot';
    }

    public function credentials(FormDestinationConnection $connection): ConnectionCredentials
    {
        if ($connection->status === 'revoked') {
            throw new RuntimeException('HubSpot connection has been revoked.');
        }

        if ($connection->auth_type === 'private_app_token') {
            $token = $this->resolvePrivateAppToken($connection);
            if ($token === '') {
                throw new RuntimeException('HubSpot private app token is not configured.');
            }

            return new ConnectionCredentials(
                connectionId: $connection->id,
                driver: $this->driver(),
                authType: 'private_app_token',
                accessToken: $token,
                expiresAt: null,
                meta: is_array($connection->meta) ? $connection->meta : [],
            );
        }

        if ($connection->isTokenExpired(60)) {
            $connection = $this->refresh($connection);
        }

        return new ConnectionCredentials(
            connectionId: $connection->id,
            driver: $this->driver(),
            authType: $connection->auth_type,
            accessToken: $connection->access_token,
            expiresAt: $connection->token_expires_at,
            meta: is_array($connection->meta) ? $connection->meta : [],
        );
    }

    public function refresh(
        FormDestinationConnection $connection,
        bool $force = false,
        #[SensitiveParameter] ?string $rejectedToken = null,
    ): FormDestinationConnection {
        $store = $this->cache->getStore();
        $lockKey = "fb-conn:{$connection->id}:refresh";

        $runRefresh = function () use ($connection, $force, $rejectedToken): FormDestinationConnection {
            /** @var FormDestinationConnection|null $fresh */
            $fresh = FormDestinationConnection::query()->find($connection->id);
            if ($fresh === null) {
                throw new RuntimeException("Connection [{$connection->id}] no longer exists.");
            }

            if ($fresh->auth_type === 'private_app_token') {
                return $fresh;
            }

            if (! $force) {
                if (! $fresh->isTokenExpired(60)) {
                    return $fresh;
                }
            } elseif (
                $rejectedToken !== null
                && $rejectedToken !== ''
                && $fresh->access_token !== $rejectedToken
                && ! $fresh->isTokenExpired(60)
            ) {
                return $fresh;
            }

            return $this->refreshOAuthToken($fresh);
        };

        if ($store instanceof LockProvider) {
            try {
                /** @var FormDestinationConnection $refreshed */
                $refreshed = $store->lock($lockKey, 30)->block(10, $runRefresh);

                return $refreshed;
            } catch (LockTimeoutException $exception) {
                throw new TransientConnectionException(
                    'Timed out waiting for HubSpot connection token refresh lock.',
                    previous: $exception,
                );
            }
        }

        return $runRefresh();
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function authorizationUrl(array $state): string
    {
        $clientId = $this->requireString($state, 'client_id');
        $redirectUri = $this->requireString($state, 'redirect_uri');
        $stateToken = $this->requireString($state, 'state');
        $codeChallenge = $this->requireString($state, 'code_challenge');
        $scopes = $this->resolveScopes($state['scopes'] ?? null);

        $query = http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'scope' => implode(' ', $scopes),
            'state' => $stateToken,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => OAuthPkce::METHOD_S256,
        ], '', '&', PHP_QUERY_RFC3986);

        return self::AUTHORIZE_URL.'?'.$query;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function exchangeCode(#[SensitiveParameter] string $code, array $state): FormDestinationConnection
    {
        $key = $this->requireString($state, 'key');
        $redirectUri = $this->requireString($state, 'redirect_uri');
        $codeVerifier = $this->requireString($state, 'code_verifier');
        $clientId = $this->requireString($state, 'client_id');
        $clientSecret = $this->requireString($state, 'client_secret');

        if (! OAuthPkce::isValidVerifier($codeVerifier)) {
            throw new RuntimeException('Invalid PKCE code verifier supplied for HubSpot token exchange.');
        }

        $tenantId = is_string($state['tenant_id'] ?? null) ? TenantContext::normalize($state['tenant_id']) : null;
        $label = is_string($state['label'] ?? null) && trim($state['label']) !== '' ? trim($state['label']) : null;
        $scopes = $this->resolveScopes($state['scopes'] ?? null);
        $scrubValues = [$code, $codeVerifier, $clientSecret];

        $bundle = $this->httpFactory->create(
            self::TOKEN_URL,
            timeoutSeconds: 10,
            connectTimeoutSeconds: 5,
            options: $this->ssrfOptions(),
        );

        try {
            $response = $bundle['client']->asForm()->post($bundle['safe']['url'], [
                'grant_type' => 'authorization_code',
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'redirect_uri' => $redirectUri,
                'code' => $code,
                'code_verifier' => $codeVerifier,
            ]);
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Transport error during HubSpot OAuth token exchange: '.Redactor::scrub($exception::class, $scrubValues),
            );
        }

        if (! $response->successful()) {
            $scrubbed = mb_substr(Redactor::scrub($response->body(), $scrubValues), 0, 300, 'UTF-8');

            throw new RuntimeException("HubSpot OAuth token exchange failed with HTTP {$response->status()}: {$scrubbed}");
        }

        $data = $response->json();
        $accessToken = is_array($data) && is_string($data['access_token'] ?? null) ? $data['access_token'] : '';
        $refreshToken = is_array($data) && is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null;
        $expiresIn = is_array($data) && is_numeric($data['expires_in'] ?? null) ? max(60, (int) $data['expires_in']) : 1800;

        if ($accessToken === '') {
            throw new RuntimeException('HubSpot OAuth token exchange response did not include an access_token.');
        }

        $meta = [];
        if (is_array($data) && isset($data['hub_id']) && (is_int($data['hub_id']) || is_string($data['hub_id']))) {
            $meta['hub_id'] = (string) $data['hub_id'];
        }

        $scopeHash = ScopeHash::make($tenantId, 'connection', $key, null);

        /** @var FormDestinationConnection $connection */
        $connection = FormDestinationConnection::query()->updateOrCreate(
            ['scope_hash' => $scopeHash],
            [
                'tenant_id' => $tenantId,
                'key' => $key,
                'driver' => $this->driver(),
                'source' => 'database',
                'label' => $label,
                'auth_type' => 'oauth',
                'credentials' => [
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                ],
                'access_token' => $accessToken,
                'refresh_token' => $refreshToken,
                'token_expires_at' => CarbonImmutable::now('UTC')->addSeconds($expiresIn),
                'scopes' => $scopes,
                'meta' => $meta !== [] ? $meta : null,
                'status' => 'active',
                'last_error_code' => null,
                'connected_by_type' => is_string($state['connected_by_type'] ?? null) ? $state['connected_by_type'] : null,
                'connected_by_id' => is_string($state['connected_by_id'] ?? null) ? $state['connected_by_id'] : null,
            ],
        );

        Event::dispatch(new DestinationConnectionRefreshed($connection));

        return $connection;
    }

    public function revoke(FormDestinationConnection $connection): void
    {
        if ($connection->auth_type !== 'oauth') {
            return;
        }

        $refreshToken = $connection->refresh_token;
        if ($refreshToken === null || $refreshToken === '') {
            return;
        }

        try {
            $url = self::REVOKE_URL_PREFIX.rawurlencode($refreshToken);
            $bundle = $this->httpFactory->create(
                $url,
                timeoutSeconds: 10,
                connectTimeoutSeconds: 5,
                options: $this->ssrfOptions(),
            );

            $bundle['client']->delete($bundle['safe']['url']);
        } catch (Throwable) {
            // Revocation is best-effort; local connection state is still marked revoked.
        }
    }

    private function refreshOAuthToken(FormDestinationConnection $connection): FormDestinationConnection
    {
        $config = $this->readConnectionConfig($connection->key);
        $credentials = is_array($connection->credentials) ? $connection->credentials : [];

        $clientId = is_string($credentials['client_id'] ?? null)
            ? $credentials['client_id']
            : (is_string($config['client_id'] ?? null) ? $config['client_id'] : '');
        $clientSecret = is_string($credentials['client_secret'] ?? null)
            ? $credentials['client_secret']
            : (is_string($config['client_secret'] ?? null) ? $config['client_secret'] : '');
        $refreshToken = $connection->refresh_token ?? '';

        if ($clientId === '' || $clientSecret === '' || $refreshToken === '') {
            $connection->status = 'needs_reauth';
            $connection->last_error_code = 'missing_oauth_credentials';
            $connection->save();

            Event::dispatch(new DestinationConnectionNeedsReauth($connection, 'missing_oauth_credentials'));

            throw new RuntimeException('HubSpot OAuth connection is missing required refresh credentials.');
        }

        $bundle = $this->httpFactory->create(
            self::TOKEN_URL,
            timeoutSeconds: 10,
            connectTimeoutSeconds: 5,
            options: $this->ssrfOptions(),
        );

        try {
            $response = $bundle['client']->asForm()->post($bundle['safe']['url'], [
                'grant_type' => 'refresh_token',
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'refresh_token' => $refreshToken,
            ]);
        } catch (Throwable $exception) {
            throw new TransientConnectionException(
                'Transient transport error during HubSpot OAuth token refresh.',
                previous: $exception,
            );
        }

        if (! $response->successful()) {
            $this->handleTokenErrorResponse($connection, $response, [$clientSecret, $refreshToken]);
        }

        $data = $response->json();
        $accessToken = is_array($data) && is_string($data['access_token'] ?? null) ? $data['access_token'] : '';
        $expiresIn = is_array($data) && is_numeric($data['expires_in'] ?? null) ? max(60, (int) $data['expires_in']) : 1800;

        if ($accessToken === '') {
            throw new TransientConnectionException('HubSpot OAuth refresh response did not include an access_token.');
        }

        $connection->access_token = $accessToken;
        if (is_array($data) && is_string($data['refresh_token'] ?? null) && $data['refresh_token'] !== '') {
            $connection->refresh_token = $data['refresh_token'];
        }
        $connection->token_expires_at = CarbonImmutable::now('UTC')->addSeconds($expiresIn);
        $connection->status = 'active';
        $connection->last_error_code = null;
        $connection->save();

        Event::dispatch(new DestinationConnectionRefreshed($connection));

        return $connection;
    }

    /**
     * @param  list<string>  $scrubValues
     */
    private function handleTokenErrorResponse(
        FormDestinationConnection $connection,
        Response $response,
        array $scrubValues,
    ): never {
        $status = $response->status();
        $body = $response->json();
        $rawError = is_array($body) && is_string($body['status'] ?? null)
            ? trim($body['status'])
            : (is_array($body) && is_string($body['error'] ?? null) ? trim($body['error']) : '');
        $errorCode = mb_substr($rawError !== '' ? strtolower($rawError) : 'auth_failed', 0, 64, 'UTF-8');

        $isPermanentAuth = in_array($status, [400, 401, 403], true)
            && in_array($errorCode, ['bad_refresh_token', 'invalid_grant', 'invalid_client', 'unauthorized_client'], true);

        if ($isPermanentAuth) {
            $connection->status = 'needs_reauth';
            $connection->last_error_code = $errorCode;
            $connection->save();

            Event::dispatch(new DestinationConnectionNeedsReauth($connection, $errorCode));

            throw new RuntimeException("HubSpot OAuth token refresh failed with [{$errorCode}].");
        }

        if (in_array($status, [408, 425, 429], true) || $status >= 500) {
            $retryAfter = (new DeliveryResponseClassifier)->parseRetryAfter($response->header('Retry-After'));

            throw new TransientConnectionException(
                "HubSpot OAuth token refresh failed with transient HTTP {$status} [{$errorCode}].",
                retryAfterSeconds: $retryAfter,
            );
        }

        $scrubbed = mb_substr(Redactor::scrub($response->body(), $scrubValues), 0, 200, 'UTF-8');

        throw new RuntimeException("HubSpot OAuth token refresh failed with HTTP {$status} [{$errorCode}]: {$scrubbed}");
    }

    private function resolvePrivateAppToken(FormDestinationConnection $connection): string
    {
        if ($connection->access_token !== null && $connection->access_token !== '') {
            return $connection->access_token;
        }

        $credentials = is_array($connection->credentials) ? $connection->credentials : [];
        if (is_string($credentials['token'] ?? null) && $credentials['token'] !== '') {
            return $credentials['token'];
        }

        $configured = $this->readConnectionConfig($connection->key);

        return is_string($configured['token'] ?? null) ? $configured['token'] : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function readConnectionConfig(string $key): array
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return [];
        }

        $configured = $container->make('config')->get("form-builder.integrations.connections.{$key}", []);

        return is_array($configured) ? $configured : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function ssrfOptions(): array
    {
        return [
            'allow_http' => false,
            'allow_private_networks' => false,
            'allowed_ports' => [443],
            'allowed_hosts' => self::ALLOWED_HOSTS,
        ];
    }

    /**
     * @return list<string>
     */
    private function resolveScopes(mixed $rawScopes): array
    {
        if (! is_array($rawScopes) || $rawScopes === []) {
            return self::DEFAULT_SCOPES;
        }

        $scopes = [];
        foreach ($rawScopes as $scope) {
            if (is_string($scope) && trim($scope) !== '') {
                $scopes[] = trim($scope);
            }
        }

        return $scopes !== [] ? $scopes : self::DEFAULT_SCOPES;
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private function requireString(array $source, string $key): string
    {
        $value = $source[$key] ?? null;
        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException("HubSpot OAuth parameter [{$key}] is required.");
        }

        return trim($value);
    }
}

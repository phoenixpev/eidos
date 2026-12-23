<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Connections;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ConnectionProviderContract;
use Eidos\Forms\Destinations\DeliveryResponseClassifier;
use Eidos\Forms\Destinations\DestinationHttpClientFactory;
use Eidos\Forms\Destinations\Drivers\SalesforceDestinationDriver;
use Eidos\Forms\Destinations\Models\FormDestinationConnection;
use Eidos\Forms\Destinations\OAuth\OAuthPkce;
use Eidos\Forms\Events\DestinationConnectionNeedsReauth;
use Eidos\Forms\Events\DestinationConnectionRefreshed;
use Eidos\Forms\Exceptions\WebhookSecurityException;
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

final class SalesforceConnectionProvider implements ConnectionProviderContract
{
    public const string DEFAULT_AUTH_URL = 'https://login.salesforce.com';

    /** @var list<string> */
    public const array DEFAULT_SCOPES = ['api', 'refresh_token'];

    private readonly CacheRepository $cache;

    public function __construct(
        private readonly DestinationHttpClientFactory $httpFactory,
        ?CacheRepository $cache = null,
    ) {
        $this->cache = $cache ?? Cache::store();
    }

    public function driver(): string
    {
        return 'salesforce';
    }

    public function credentials(FormDestinationConnection $connection): ConnectionCredentials
    {
        if ($connection->status === 'revoked') {
            throw new RuntimeException('Salesforce connection has been revoked.');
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

            return match ($fresh->auth_type) {
                'oauth' => $this->refreshOAuthToken($fresh),
                'jwt_bearer' => $this->refreshJwtBearerToken($fresh),
                default => $this->refreshClientCredentialsToken($fresh),
            };
        };

        if ($store instanceof LockProvider) {
            try {
                /** @var FormDestinationConnection $refreshed */
                $refreshed = $store->lock($lockKey, 30)->block(10, $runRefresh);

                return $refreshed;
            } catch (LockTimeoutException $exception) {
                throw new TransientConnectionException(
                    'Timed out waiting for Salesforce connection token refresh lock.',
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
        $baseUrl = $this->resolveBaseUrl($state['my_domain'] ?? null);

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'scope' => implode(' ', $scopes),
            'state' => $stateToken,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => OAuthPkce::METHOD_S256,
        ], '', '&', PHP_QUERY_RFC3986);

        return $baseUrl.'/services/oauth2/authorize?'.$query;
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
            throw new RuntimeException('Invalid PKCE code verifier supplied for Salesforce token exchange.');
        }

        $tenantId = is_string($state['tenant_id'] ?? null) ? TenantContext::normalize($state['tenant_id']) : null;
        $label = is_string($state['label'] ?? null) && trim($state['label']) !== '' ? trim($state['label']) : null;
        $scopes = $this->resolveScopes($state['scopes'] ?? null);
        $baseUrl = $this->resolveBaseUrl($state['my_domain'] ?? null);
        $tokenUrl = $baseUrl.'/services/oauth2/token';
        $scrubValues = [$code, $codeVerifier, $clientSecret];

        $bundle = $this->httpFactory->create(
            $tokenUrl,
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
                'Transport error during Salesforce OAuth token exchange: '.Redactor::scrub($exception::class, $scrubValues),
            );
        }

        if (! $response->successful()) {
            $scrubbed = mb_substr(Redactor::scrub($response->body(), $scrubValues), 0, 300, 'UTF-8');

            throw new RuntimeException("Salesforce OAuth token exchange failed with HTTP {$response->status()}: {$scrubbed}");
        }

        $data = $response->json();
        $accessToken = is_array($data) && is_string($data['access_token'] ?? null) ? $data['access_token'] : '';
        $refreshToken = is_array($data) && is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null;
        $rawInstanceUrl = is_array($data) && is_string($data['instance_url'] ?? null) ? $data['instance_url'] : '';
        $expiresIn = $this->resolveExpiresIn($data);

        if ($accessToken === '') {
            throw new RuntimeException('Salesforce OAuth token exchange response did not include an access_token.');
        }

        $safeInstanceUrl = $this->validateAndNormalizeInstanceUrl($rawInstanceUrl);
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
                    'my_domain' => $state['my_domain'] ?? null,
                ],
                'access_token' => $accessToken,
                'refresh_token' => $refreshToken,
                'token_expires_at' => CarbonImmutable::now('UTC')->addSeconds($expiresIn),
                'scopes' => $scopes,
                'meta' => [
                    'instance_url' => $safeInstanceUrl,
                ],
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
        $token = $connection->refresh_token ?? $connection->access_token;
        if ($token === null || $token === '') {
            return;
        }

        try {
            $source = $this->mergedSource($connection);
            $baseUrl = $this->resolveBaseUrl($source['my_domain'] ?? null);
            $bundle = $this->httpFactory->create(
                $baseUrl.'/services/oauth2/revoke',
                timeoutSeconds: 10,
                connectTimeoutSeconds: 5,
                options: $this->ssrfOptions(),
            );

            $bundle['client']->asForm()->post($bundle['safe']['url'], ['token' => $token]);
        } catch (Throwable) {
            // Revocation is best-effort; local connection state is still marked revoked.
        }
    }

    /**
     * Build and sign an RS256 JWT bearer assertion for Salesforce using ext-openssl.
     */
    public function buildJwtBearerAssertion(
        string $clientId,
        string $username,
        string $audienceUrl,
        #[SensitiveParameter] string $privateKey,
        ?int $issuedAt = null,
    ): string {
        $now = $issuedAt ?? time();
        $header = self::base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $claims = self::base64UrlEncode(json_encode([
            'iss' => $clientId,
            'sub' => $username,
            'aud' => rtrim($audienceUrl, '/'),
            'exp' => $now + 180,
        ], JSON_THROW_ON_ERROR));

        $signingInput = "{$header}.{$claims}";
        $signature = '';
        $ok = openssl_sign($signingInput, $signature, $privateKey, OPENSSL_ALGO_SHA256);

        if ($ok !== true) {
            throw new RuntimeException('Failed to sign Salesforce JWT bearer assertion with RS256.');
        }

        return $signingInput.'.'.self::base64UrlEncode($signature);
    }

    private function refreshClientCredentialsToken(FormDestinationConnection $connection): FormDestinationConnection
    {
        $source = $this->mergedSource($connection);
        $clientId = is_string($source['client_id'] ?? null) ? trim($source['client_id']) : '';
        $clientSecret = is_string($source['client_secret'] ?? null) ? $source['client_secret'] : '';

        if ($clientId === '' || $clientSecret === '') {
            return $this->markMissingCredentials($connection);
        }

        $baseUrl = $this->resolveBaseUrl($source['my_domain'] ?? null);
        $tokenUrl = $baseUrl.'/services/oauth2/token';

        return $this->exchangeRefreshRequest(
            connection: $connection,
            tokenUrl: $tokenUrl,
            formPayload: [
                'grant_type' => 'client_credentials',
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
            ],
            scrubValues: [$clientSecret],
            flow: 'client_credentials',
        );
    }

    private function refreshJwtBearerToken(FormDestinationConnection $connection): FormDestinationConnection
    {
        $source = $this->mergedSource($connection);
        $clientId = is_string($source['client_id'] ?? null) ? trim($source['client_id']) : '';
        $username = is_string($source['username'] ?? null) ? trim($source['username']) : '';
        $privateKey = is_string($source['private_key'] ?? null) ? str_replace('\n', "\n", $source['private_key']) : '';

        if ($clientId === '' || $username === '' || $privateKey === '') {
            return $this->markMissingCredentials($connection);
        }

        $baseUrl = $this->resolveBaseUrl($source['my_domain'] ?? null);
        $tokenUrl = $baseUrl.'/services/oauth2/token';
        $assertion = $this->buildJwtBearerAssertion($clientId, $username, $baseUrl, $privateKey);

        return $this->exchangeRefreshRequest(
            connection: $connection,
            tokenUrl: $tokenUrl,
            formPayload: [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ],
            scrubValues: [$assertion, $privateKey],
            flow: 'jwt_bearer',
        );
    }

    private function refreshOAuthToken(FormDestinationConnection $connection): FormDestinationConnection
    {
        $source = $this->mergedSource($connection);
        $clientId = is_string($source['client_id'] ?? null) ? trim($source['client_id']) : '';
        $clientSecret = is_string($source['client_secret'] ?? null) ? $source['client_secret'] : '';
        $refreshToken = $connection->refresh_token ?? '';

        if ($clientId === '' || $clientSecret === '' || $refreshToken === '') {
            return $this->markMissingCredentials($connection);
        }

        $baseUrl = $this->resolveBaseUrl($source['my_domain'] ?? null);
        $tokenUrl = $baseUrl.'/services/oauth2/token';

        return $this->exchangeRefreshRequest(
            connection: $connection,
            tokenUrl: $tokenUrl,
            formPayload: [
                'grant_type' => 'refresh_token',
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'refresh_token' => $refreshToken,
            ],
            scrubValues: [$clientSecret, $refreshToken],
            flow: 'oauth',
        );
    }

    /**
     * @param  array<string, string>  $formPayload
     * @param  list<string>  $scrubValues
     */
    private function exchangeRefreshRequest(
        FormDestinationConnection $connection,
        string $tokenUrl,
        array $formPayload,
        array $scrubValues,
        string $flow,
    ): FormDestinationConnection {
        $bundle = $this->httpFactory->create(
            $tokenUrl,
            timeoutSeconds: 10,
            connectTimeoutSeconds: 5,
            options: $this->ssrfOptions(),
        );

        try {
            $response = $bundle['client']->asForm()->post($bundle['safe']['url'], $formPayload);
        } catch (Throwable $exception) {
            throw new TransientConnectionException(
                "Transient transport error during Salesforce {$flow} token exchange.",
                previous: $exception,
            );
        }

        if (! $response->successful()) {
            $this->handleTokenErrorResponse($connection, $response, $flow, $scrubValues);
        }

        $data = $response->json();
        $accessToken = is_array($data) && is_string($data['access_token'] ?? null) ? $data['access_token'] : '';
        if ($accessToken === '') {
            throw new TransientConnectionException("Salesforce {$flow} token response did not include an access_token.");
        }

        $meta = is_array($connection->meta) ? $connection->meta : [];
        if (is_array($data) && is_string($data['instance_url'] ?? null) && trim($data['instance_url']) !== '') {
            $meta['instance_url'] = $this->validateAndNormalizeInstanceUrl($data['instance_url']);
        }

        $connection->access_token = $accessToken;
        if (is_array($data) && is_string($data['refresh_token'] ?? null) && $data['refresh_token'] !== '') {
            $connection->refresh_token = $data['refresh_token'];
        }
        $connection->token_expires_at = CarbonImmutable::now('UTC')->addSeconds($this->resolveExpiresIn($data));
        $connection->meta = $meta;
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
        string $flow,
        array $scrubValues,
    ): never {
        $status = $response->status();
        $body = $response->json();
        $rawError = is_array($body) && is_string($body['error'] ?? null) ? trim($body['error']) : '';
        $errorCode = mb_substr($rawError !== '' ? strtolower($rawError) : 'auth_failed', 0, 64, 'UTF-8');

        $isPermanentAuth = in_array($status, [400, 401, 403], true)
            && in_array($errorCode, ['invalid_grant', 'invalid_client', 'unauthorized_client', 'inactive_user'], true);

        if ($isPermanentAuth) {
            $connection->status = 'needs_reauth';
            $connection->last_error_code = $errorCode;
            $connection->save();

            Event::dispatch(new DestinationConnectionNeedsReauth($connection, $errorCode));

            throw new RuntimeException("Salesforce {$flow} token refresh failed with [{$errorCode}].");
        }

        if (in_array($status, [408, 425, 429], true) || $status >= 500) {
            $retryAfter = (new DeliveryResponseClassifier)->parseRetryAfter($response->header('Retry-After'));

            throw new TransientConnectionException(
                "Salesforce {$flow} token refresh failed with transient HTTP {$status} [{$errorCode}].",
                retryAfterSeconds: $retryAfter,
            );
        }

        $scrubbed = mb_substr(Redactor::scrub($response->body(), $scrubValues), 0, 200, 'UTF-8');

        throw new RuntimeException("Salesforce {$flow} token refresh failed with HTTP {$status} [{$errorCode}]: {$scrubbed}");
    }

    private function markMissingCredentials(FormDestinationConnection $connection): never
    {
        $connection->status = 'needs_reauth';
        $connection->last_error_code = 'missing_oauth_credentials';
        $connection->save();

        Event::dispatch(new DestinationConnectionNeedsReauth($connection, 'missing_oauth_credentials'));

        throw new RuntimeException('Salesforce connection is missing required credentials.');
    }

    private function validateAndNormalizeInstanceUrl(string $rawInstanceUrl): string
    {
        try {
            $safe = SalesforceDestinationDriver::validateInstanceUrl($rawInstanceUrl, $this->httpFactory);

            return rtrim($safe['url'], '/');
        } catch (WebhookSecurityException $exception) {
            throw new RuntimeException('Salesforce returned a disallowed instance_url: '.$exception->getMessage(), previous: $exception);
        }
    }

    private function resolveBaseUrl(mixed $myDomain): string
    {
        if (! is_string($myDomain) || trim($myDomain) === '') {
            return self::DEFAULT_AUTH_URL;
        }

        $candidate = trim($myDomain);
        if (! str_contains($candidate, '://')) {
            $candidate = 'https://'.$candidate;
        }

        return $this->validateAndNormalizeInstanceUrl($candidate);
    }

    /**
     * @return array<string, mixed>
     */
    private function mergedSource(FormDestinationConnection $connection): array
    {
        $config = $this->readConnectionConfig($connection->key);
        $credentials = is_array($connection->credentials) ? $connection->credentials : [];

        return [...$config, ...$credentials];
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
            'allowed_hosts' => SalesforceDestinationDriver::ALLOWED_INSTANCE_HOSTS,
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

    private function resolveExpiresIn(mixed $data): int
    {
        if (is_array($data) && is_numeric($data['expires_in'] ?? null)) {
            return max(60, (int) $data['expires_in']);
        }

        return 3600;
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private function requireString(array $source, string $key): string
    {
        $value = $source[$key] ?? null;
        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException("Salesforce OAuth parameter [{$key}] is required.");
        }

        return trim($value);
    }

    private static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}

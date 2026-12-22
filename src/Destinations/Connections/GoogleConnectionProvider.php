<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Connections;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ConnectionProviderContract;
use Eidos\Forms\Destinations\DeliveryResponseClassifier;
use Eidos\Forms\Destinations\DestinationHttpClientFactory;
use Eidos\Forms\Destinations\Models\FormDestinationConnection;
use Eidos\Forms\Events\DestinationConnectionNeedsReauth;
use Eidos\Forms\Events\DestinationConnectionRefreshed;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Throwable;

final class GoogleConnectionProvider implements ConnectionProviderContract
{
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    public const SHEETS_SCOPE = 'https://www.googleapis.com/auth/spreadsheets';

    private readonly CacheRepository $cache;

    public function __construct(
        private readonly DestinationHttpClientFactory $httpFactory,
        ?CacheRepository $cache = null,
    ) {
        $this->cache = $cache ?? Cache::store();
    }

    public function driver(): string
    {
        return 'google';
    }

    public function credentials(FormDestinationConnection $connection): ConnectionCredentials
    {
        if ($connection->status === 'revoked') {
            throw new RuntimeException('Google connection has been revoked.');
        }

        if ($connection->isTokenExpired(60)) {
            $connection = $this->refresh($connection);
        }

        $meta = is_array($connection->meta) ? $connection->meta : [];

        return new ConnectionCredentials(
            connectionId: $connection->id,
            driver: $this->driver(),
            authType: $connection->auth_type,
            accessToken: $connection->access_token,
            expiresAt: $connection->token_expires_at,
            meta: $meta,
        );
    }

    public function refresh(
        FormDestinationConnection $connection,
        bool $force = false,
        ?string $rejectedToken = null,
    ): FormDestinationConnection {
        $store = $this->cache->getStore();
        $lockKey = "fb-conn:{$connection->id}:refresh";

        $runRefresh = function () use ($connection, $force, $rejectedToken): FormDestinationConnection {
            /** @var FormDestinationConnection|null $fresh */
            $fresh = FormDestinationConnection::query()->find($connection->id);
            if ($fresh === null) {
                throw new RuntimeException("Connection [{$connection->id}] no longer exists.");
            }

            // Double-checked under lock so concurrent workers reuse a refreshed token with a single HTTP call.
            if (! $force) {
                if (! $fresh->isTokenExpired(60)) {
                    return $fresh;
                }
            } elseif ($rejectedToken !== null && $rejectedToken !== '' && $fresh->access_token !== $rejectedToken && ! $fresh->isTokenExpired(60)) {
                return $fresh;
            }

            if ($fresh->auth_type === 'oauth') {
                return $this->refreshOAuthToken($fresh);
            }

            return $this->refreshServiceAccountToken($fresh);
        };

        if ($store instanceof LockProvider) {
            try {
                /** @var FormDestinationConnection $refreshed */
                $refreshed = $store->lock($lockKey, 30)->block(10, $runRefresh);

                return $refreshed;
            } catch (LockTimeoutException $exception) {
                throw new TransientConnectionException(
                    'Timed out waiting for Google connection token refresh lock.',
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
        throw new RuntimeException('Interactive Google OAuth authorization flow is not enabled in this edition.');
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function exchangeCode(string $code, array $state): FormDestinationConnection
    {
        throw new RuntimeException('Interactive Google OAuth code exchange is not enabled in this edition.');
    }

    public function revoke(FormDestinationConnection $connection): void
    {
        $token = $connection->refresh_token ?? $connection->access_token;
        if ($token === null || $token === '') {
            return;
        }

        try {
            $bundle = $this->httpFactory->create(
                self::REVOKE_URL,
                timeoutSeconds: 10,
                connectTimeoutSeconds: 5,
                options: ['allowed_hosts' => ['oauth2.googleapis.com']],
            );

            $bundle['client']->asForm()->post($bundle['safe']['url'], ['token' => $token]);
        } catch (\Throwable) {
            // Revocation is best-effort; local connection state is still marked revoked.
        }
    }

    /**
     * Build and sign an RS256 JWT assertion using ext-openssl (zero external packages).
     *
     * @param  list<string>  $scopes
     */
    public function buildServiceAccountJwt(
        string $clientEmail,
        string $privateKey,
        array $scopes = [self::SHEETS_SCOPE],
        ?int $issuedAt = null,
    ): string {
        $now = $issuedAt ?? time();
        $header = self::base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $claims = self::base64UrlEncode(json_encode([
            'iss' => $clientEmail,
            'scope' => implode(' ', $scopes),
            'aud' => self::TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR));

        $signingInput = "{$header}.{$claims}";
        $signature = '';
        $ok = openssl_sign($signingInput, $signature, $privateKey, OPENSSL_ALGO_SHA256);

        if ($ok !== true) {
            throw new RuntimeException('Failed to sign Google service-account JWT assertion with RS256.');
        }

        return $signingInput.'.'.self::base64UrlEncode($signature);
    }

    private function refreshServiceAccountToken(FormDestinationConnection $connection): FormDestinationConnection
    {
        $sa = $this->resolveServiceAccountCredentials($connection);
        $scopes = is_array($connection->scopes) && $connection->scopes !== []
            ? $connection->scopes
            : [self::SHEETS_SCOPE];

        $assertion = $this->buildServiceAccountJwt($sa['client_email'], $sa['private_key'], $scopes);

        $bundle = $this->httpFactory->create(
            self::TOKEN_URL,
            timeoutSeconds: 10,
            connectTimeoutSeconds: 5,
            options: ['allowed_hosts' => ['oauth2.googleapis.com']],
        );

        try {
            $response = $bundle['client']->asForm()->post($bundle['safe']['url'], [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ]);
        } catch (Throwable $exception) {
            throw new TransientConnectionException(
                'Transient transport error during Google service account token exchange.',
                previous: $exception,
            );
        }

        if (! $response->successful()) {
            $this->handleTokenErrorResponse($connection, $response, 'service account');
        }

        $data = $response->json();
        $accessToken = is_array($data) && is_string($data['access_token'] ?? null) ? $data['access_token'] : '';
        $expiresIn = is_array($data) && is_numeric($data['expires_in'] ?? null) ? max(60, (int) $data['expires_in']) : 3600;

        if ($accessToken === '') {
            throw new TransientConnectionException('Google token response did not include an access_token.');
        }

        $meta = is_array($connection->meta) ? $connection->meta : [];
        $meta['service_account_email'] = $sa['client_email'];

        $connection->access_token = $accessToken;
        $connection->token_expires_at = CarbonImmutable::now('UTC')->addSeconds($expiresIn);
        $connection->meta = $meta;
        $connection->status = 'active';
        $connection->last_error_code = null;
        $connection->save();

        Event::dispatch(new DestinationConnectionRefreshed($connection));

        return $connection;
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

            throw new RuntimeException('Google OAuth connection is missing required refresh credentials.');
        }

        $bundle = $this->httpFactory->create(
            self::TOKEN_URL,
            timeoutSeconds: 10,
            connectTimeoutSeconds: 5,
            options: ['allowed_hosts' => ['oauth2.googleapis.com']],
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
                'Transient transport error during Google OAuth token refresh.',
                previous: $exception,
            );
        }

        if (! $response->successful()) {
            $this->handleTokenErrorResponse($connection, $response, 'OAuth');
        }

        $data = $response->json();
        $accessToken = is_array($data) && is_string($data['access_token'] ?? null) ? $data['access_token'] : '';
        $expiresIn = is_array($data) && is_numeric($data['expires_in'] ?? null) ? max(60, (int) $data['expires_in']) : 3600;

        if ($accessToken === '') {
            throw new TransientConnectionException('Google OAuth refresh response did not include an access_token.');
        }

        $connection->access_token = $accessToken;
        if (is_string($data['refresh_token'] ?? null) && $data['refresh_token'] !== '') {
            $connection->refresh_token = $data['refresh_token'];
        }
        $connection->token_expires_at = CarbonImmutable::now('UTC')->addSeconds($expiresIn);
        $connection->status = 'active';
        $connection->last_error_code = null;
        $connection->save();

        Event::dispatch(new DestinationConnectionRefreshed($connection));

        return $connection;
    }

    private function handleTokenErrorResponse(FormDestinationConnection $connection, Response $response, string $flow): never
    {
        $status = $response->status();
        $body = $response->json();
        $rawError = is_array($body) && is_string($body['error'] ?? null) ? trim($body['error']) : '';
        $errorCode = mb_substr($rawError !== '' ? $rawError : 'auth_failed', 0, 64, 'UTF-8');

        $isPermanentAuth = in_array($status, [400, 401, 403], true)
            && in_array(strtolower($errorCode), ['invalid_grant', 'invalid_client', 'unauthorized_client'], true);

        if ($isPermanentAuth) {
            $connection->status = 'needs_reauth';
            $connection->last_error_code = $errorCode;
            $connection->save();

            Event::dispatch(new DestinationConnectionNeedsReauth($connection, $errorCode));

            throw new RuntimeException("Google {$flow} token refresh failed with [{$errorCode}].");
        }

        if (in_array($status, [408, 425, 429], true) || $status >= 500) {
            $retryAfter = (new DeliveryResponseClassifier)->parseRetryAfter($response->header('Retry-After'));

            throw new TransientConnectionException(
                "Google {$flow} token refresh failed with transient HTTP {$status} [{$errorCode}].",
                retryAfterSeconds: $retryAfter,
            );
        }

        throw new RuntimeException("Google {$flow} token refresh failed with HTTP {$status} [{$errorCode}].");
    }

    /**
     * @return array{client_email: string, private_key: string}
     */
    private function resolveServiceAccountCredentials(FormDestinationConnection $connection): array
    {
        $source = is_array($connection->credentials) && $connection->credentials !== []
            ? $connection->credentials
            : $this->readConnectionConfig($connection->key);

        if (is_string($source['key_file'] ?? null) && $source['key_file'] !== '') {
            $path = $source['key_file'];
            if (! is_file($path) || ! is_readable($path)) {
                throw new RuntimeException("Google service-account key file [{$path}] is not readable.");
            }

            $contents = file_get_contents($path);
            if ($contents === false) {
                throw new RuntimeException("Unable to read Google service-account key file [{$path}].");
            }

            $decoded = json_decode($contents, true);
            if (! is_array($decoded)) {
                throw new RuntimeException('Google service-account key file contains invalid JSON.');
            }

            $source = [...$source, ...$decoded];
        }

        $clientEmail = is_string($source['client_email'] ?? null) ? trim($source['client_email']) : '';
        $privateKey = is_string($source['private_key'] ?? null) ? $source['private_key'] : '';

        if ($clientEmail === '' || $privateKey === '') {
            throw new RuntimeException('Google service-account credentials require client_email and private_key.');
        }

        return [
            'client_email' => $clientEmail,
            'private_key' => str_replace('\n', "\n", $privateKey),
        ];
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

    private static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}

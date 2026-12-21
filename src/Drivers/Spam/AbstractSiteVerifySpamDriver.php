<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Spam;

use Eidos\Forms\Contracts\SpamDriverContract;
use Eidos\Forms\Support\WebhookUrlGuard;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

abstract class AbstractSiteVerifySpamDriver implements SpamDriverContract
{
    protected const FALLBACK_TOKEN_FIELD = '_spam_token';

    protected const DEFAULT_TIMEOUT_SECONDS = 5;

    protected const DEFAULT_CONNECT_TIMEOUT_SECONDS = 3;

    protected const MAX_TOKEN_BYTES = 4096;

    protected const CIRCUIT_BREAKER_THRESHOLD = 3;

    protected const CIRCUIT_BREAKER_OPEN_SECONDS = 20;

    protected const CIRCUIT_BREAKER_WINDOW_SECONDS = 60;

    protected const FAILED_MESSAGE = 'Spam verification failed. Please try again.';

    protected const UNAVAILABLE_MESSAGE = 'The spam verification check could not be completed. Please try again.';

    /** @var array<string, string> */
    protected const BASE_KEY_ALIASES = [
        'siteKey' => 'site_key',
        'secretKey' => 'secret_key',
        'timeoutSeconds' => 'timeout_seconds',
        'connectTimeoutSeconds' => 'connect_timeout_seconds',
        'failureMode' => 'failure_mode',
        'formKey' => 'form_key',
    ];

    /** @var list<string> */
    private const ALLOWLISTED_ERROR_CODES = [
        'invalid-input-secret',
        'missing-input-secret',
        'bad-request',
        'internal-error',
    ];

    /**
     * @param  array<string, mixed>  $defaults
     */
    public function __construct(
        protected readonly array $defaults = [],
        protected readonly ?HttpFactory $http = null,
        protected readonly WebhookUrlGuard $urlGuard = new WebhookUrlGuard,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public function verify(Request $request, array $config = []): SpamVerificationResult
    {
        $effective = $this->mergeConfig($config);
        $failureMode = ($effective['failure_mode'] ?? 'fail_closed') === 'fail_open' ? 'fail_open' : 'fail_closed';
        $formKey = is_string($effective['form_key'] ?? null) && $effective['form_key'] !== ''
            ? $effective['form_key']
            : null;
        $secretKey = $effective['secret_key'] ?? null;

        if (! is_string($secretKey) || trim($secretKey) === '') {
            $this->logWarning('Spam verification driver is missing its secret key.', [
                'driver' => $this->name(),
                'form_key' => $formKey,
                'failure_mode' => $failureMode,
            ]);

            return $failureMode === 'fail_open'
                ? SpamVerificationResult::pass($this->name())
                : SpamVerificationResult::fail($this->name(), 'spam_not_configured', self::UNAVAILABLE_MESSAGE);
        }

        $extracted = $this->extractToken($request);
        if ($extracted['tooLong']) {
            return SpamVerificationResult::fail($this->name(), 'spam_token_invalid', self::FAILED_MESSAGE);
        }

        if ($extracted['token'] === null) {
            return SpamVerificationResult::fail($this->name(), 'spam_token_missing', self::FAILED_MESSAGE);
        }

        $defaultEndpoint = $this->defaultEndpoint();
        $rawEndpoint = $effective['endpoint'] ?? $defaultEndpoint;
        $url = is_string($rawEndpoint) && trim($rawEndpoint) !== '' ? trim($rawEndpoint) : $defaultEndpoint;
        $clientOptions = [
            'allow_redirects' => false,
            'proxy' => '',
        ];

        if ($url !== $defaultEndpoint) {
            try {
                $safe = $this->urlGuard->assertSafe($url, [
                    'allow_http' => false,
                    'allow_private_networks' => false,
                ]);
            } catch (Throwable $exception) {
                $this->logWarning('Spam verification endpoint override failed security validation.', [
                    'driver' => $this->name(),
                    'form_key' => $formKey,
                    'failure_mode' => $failureMode,
                    'exception' => $exception::class,
                ]);

                return $failureMode === 'fail_open'
                    ? SpamVerificationResult::pass($this->name())
                    : SpamVerificationResult::fail($this->name(), 'spam_not_configured', self::UNAVAILABLE_MESSAGE);
            }

            $url = $safe['url'];
            $isIpLiteral = filter_var($safe['host'], FILTER_VALIDATE_IP) !== false;
            if (defined('CURLOPT_PROXY') && defined('CURLOPT_RESOLVE')) {
                $curlOptions = [
                    CURLOPT_PROXY => '',
                ];

                if (! $isIpLiteral) {
                    $formattedHost = str_contains($safe['host'], ':') ? "[{$safe['host']}]" : $safe['host'];
                    $formattedIp = str_contains($safe['pinnedIp'], ':') ? "[{$safe['pinnedIp']}]" : $safe['pinnedIp'];
                    $curlOptions[CURLOPT_RESOLVE] = ["{$formattedHost}:{$safe['port']}:{$formattedIp}"];
                }

                $clientOptions['curl'] = $curlOptions;
            }
        }

        if ($this->isCircuitOpen()) {
            $this->logWarning('Spam verification circuit breaker is open; skipping remote request.', [
                'driver' => $this->name(),
                'form_key' => $formKey,
                'failure_mode' => $failureMode,
            ]);

            return $this->unavailableResult($failureMode);
        }

        $timeout = $this->clampInt($effective['timeout_seconds'] ?? self::DEFAULT_TIMEOUT_SECONDS, 1, 30, self::DEFAULT_TIMEOUT_SECONDS);
        $connectTimeout = min(
            $timeout,
            $this->clampInt($effective['connect_timeout_seconds'] ?? self::DEFAULT_CONNECT_TIMEOUT_SECONDS, 1, 15, self::DEFAULT_CONNECT_TIMEOUT_SECONDS),
        );

        $payload = [
            'secret' => $secretKey,
            'response' => $extracted['token'],
        ];

        $remoteIp = $request->ip();
        if (is_string($remoteIp) && $remoteIp !== '') {
            $payload['remoteip'] = $remoteIp;
        }

        try {
            $response = $this->resolveHttpFactory()
                ->asForm()
                ->withoutRedirecting()
                ->timeout($timeout)
                ->connectTimeout($connectTimeout)
                ->withOptions($clientOptions)
                ->post($url, $payload);
        } catch (Throwable $exception) {
            $this->recordTransientFailure();
            $this->logWarning('Spam verification request failed.', [
                'driver' => $this->name(),
                'form_key' => $formKey,
                'failure_mode' => $failureMode,
                'exception' => $exception::class,
            ]);

            return $this->unavailableResult($failureMode);
        }

        $status = $response->status();
        if (! $response->successful()) {
            if ($status >= 500) {
                $this->recordTransientFailure();
            } else {
                $this->resetCircuitBreaker();
            }

            $this->logWarning('Spam verification endpoint returned a non-2xx response.', [
                'driver' => $this->name(),
                'form_key' => $formKey,
                'failure_mode' => $failureMode,
                'status' => $status,
            ]);

            return $this->unavailableResult($failureMode);
        }

        $data = $response->json();
        if (! is_array($data)) {
            $this->logWarning('Spam verification endpoint returned an invalid response payload.', [
                'driver' => $this->name(),
                'form_key' => $formKey,
                'failure_mode' => $failureMode,
                'status' => $status,
            ]);

            return $this->unavailableResult($failureMode);
        }

        $this->resetCircuitBreaker();

        $configErrors = $this->extractAllowlistedErrorCodes($data);
        if ($configErrors !== []) {
            $this->logWarning('Spam verification provider reported a configuration or server error.', [
                'driver' => $this->name(),
                'form_key' => $formKey,
                'error_codes' => $configErrors,
            ]);
        }

        if (($data['success'] ?? false) !== true) {
            return SpamVerificationResult::fail($this->name(), 'spam_verification_failed', self::FAILED_MESSAGE);
        }

        /** @var array<string, mixed> $data */
        return $this->evaluateProviderPayload($data, $effective);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function clientPayload(string $formKey, array $config = []): array
    {
        $effective = $this->mergeConfig($config);
        $siteKey = $effective['site_key'] ?? '';

        return [
            'provider' => $this->name(),
            'siteKey' => is_string($siteKey) ? $siteKey : '',
        ];
    }

    abstract protected function defaultEndpoint(): string;

    abstract protected function tokenField(): string;

    /**
     * @return array<string, string>
     */
    protected function keyAliases(): array
    {
        return self::BASE_KEY_ALIASES;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $effective
     */
    protected function evaluateProviderPayload(array $data, array $effective): SpamVerificationResult
    {
        return SpamVerificationResult::pass($this->name());
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    protected function mergeConfig(array $config): array
    {
        $base = $this->defaults === []
            ? $this->normalizeConfigKeys($this->readConfigDefaults())
            : $this->normalizeConfigKeys($this->defaults);

        return [...$base, ...$this->normalizeConfigKeys($config)];
    }

    /**
     * @return array{token: string|null, tooLong: bool}
     */
    private function extractToken(Request $request): array
    {
        foreach ([$this->tokenField(), self::FALLBACK_TOKEN_FIELD] as $field) {
            $raw = $request->input($field);
            if (! is_string($raw)) {
                continue;
            }

            if (strlen($raw) > self::MAX_TOKEN_BYTES) {
                return ['token' => null, 'tooLong' => true];
            }

            $trimmed = trim($raw);
            if ($trimmed !== '') {
                return ['token' => $trimmed, 'tooLong' => false];
            }
        }

        return ['token' => null, 'tooLong' => false];
    }

    /**
     * @return array<string, mixed>
     */
    private function readConfigDefaults(): array
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return [];
        }

        $config = $container->make('config');

        $base = [];
        foreach (['failure_mode', 'timeout_seconds', 'connect_timeout_seconds'] as $key) {
            $value = $config->get("form-builder.spam.{$key}");
            if ($value !== null) {
                $base[$key] = $value;
            }
        }

        $provider = $config->get('form-builder.spam.'.$this->name(), []);
        if (! is_array($provider)) {
            return $base;
        }

        /** @var array<string, mixed> $merged */
        $merged = [...$base, ...$provider];

        return $merged;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function normalizeConfigKeys(array $config): array
    {
        $aliases = $this->keyAliases();
        $normalized = [];

        foreach ($config as $key => $value) {
            if (array_key_exists($key, $aliases)) {
                $canonical = $aliases[$key];
                if (! array_key_exists($canonical, $config)) {
                    $normalized[$canonical] = $value;
                }

                continue;
            }

            $normalized[$key] = $value;
        }

        return $normalized;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<string>
     */
    private function extractAllowlistedErrorCodes(array $data): array
    {
        $rawCodes = $data['error-codes'] ?? null;
        if (! is_array($rawCodes)) {
            return [];
        }

        $matched = [];
        foreach ($rawCodes as $code) {
            if (is_string($code) && in_array($code, self::ALLOWLISTED_ERROR_CODES, true) && ! in_array($code, $matched, true)) {
                $matched[] = $code;
            }
        }

        return $matched;
    }

    private function unavailableResult(string $failureMode): SpamVerificationResult
    {
        return $failureMode === 'fail_open'
            ? SpamVerificationResult::pass($this->name())
            : SpamVerificationResult::fail($this->name(), 'spam_verification_unavailable', self::UNAVAILABLE_MESSAGE);
    }

    private function isCircuitOpen(): bool
    {
        $cache = $this->cacheRepository();
        if ($cache === null) {
            return false;
        }

        try {
            return $cache->has($this->circuitOpenKey());
        } catch (Throwable) {
            return false;
        }
    }

    private function recordTransientFailure(): void
    {
        $cache = $this->cacheRepository();
        if ($cache === null) {
            return;
        }

        try {
            $rawCount = $cache->get($this->circuitFailuresKey(), 0);
            $count = is_int($rawCount) ? $rawCount : (is_numeric($rawCount) ? (int) $rawCount : 0);
            $count++;

            if ($count >= self::CIRCUIT_BREAKER_THRESHOLD) {
                $cache->put($this->circuitOpenKey(), 1, self::CIRCUIT_BREAKER_OPEN_SECONDS);
                $cache->forget($this->circuitFailuresKey());

                return;
            }

            $cache->put($this->circuitFailuresKey(), $count, self::CIRCUIT_BREAKER_WINDOW_SECONDS);
        } catch (Throwable) {
            // Circuit breaker cache errors must never break spam verification handling.
        }
    }

    private function resetCircuitBreaker(): void
    {
        $cache = $this->cacheRepository();
        if ($cache === null) {
            return;
        }

        try {
            $cache->forget($this->circuitFailuresKey());
        } catch (Throwable) {
            // Circuit breaker cache errors must never break spam verification handling.
        }
    }

    private function circuitOpenKey(): string
    {
        return 'fb:spam:cb:open:'.$this->name();
    }

    private function circuitFailuresKey(): string
    {
        return 'fb:spam:cb:fails:'.$this->name();
    }

    private function cacheRepository(): ?CacheRepository
    {
        try {
            $container = IlluminateContainer::getInstance();
            if (! $container->bound('cache')) {
                return null;
            }

            $factory = $container->make('cache');
            if ($factory instanceof CacheFactory) {
                return $factory->store();
            }

            if ($factory instanceof CacheRepository) {
                return $factory;
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    private function resolveHttpFactory(): HttpFactory
    {
        if ($this->http !== null) {
            return $this->http;
        }

        $container = IlluminateContainer::getInstance();
        if ($container->bound(HttpFactory::class)) {
            $factory = $container->make(HttpFactory::class);
            if ($factory instanceof HttpFactory) {
                return $factory;
            }
        }

        return new HttpFactory;
    }

    private function clampInt(mixed $value, int $min, int $max, int $default): int
    {
        $int = is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);

        return max($min, min($max, $int));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logWarning(string $message, array $context): void
    {
        try {
            if (IlluminateContainer::getInstance()->bound('log')) {
                Log::warning($message, $context);
            }
        } catch (Throwable) {
            // Logging failure must never break spam verification handling.
        }
    }
}

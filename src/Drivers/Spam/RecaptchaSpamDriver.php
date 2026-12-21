<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Spam;

use Eidos\Forms\Contracts\SpamDriverContract;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class RecaptchaSpamDriver implements SpamDriverContract
{
    private const DEFAULT_ENDPOINT = 'https://www.google.com/recaptcha/api/siteverify';

    private const TOKEN_FIELD = 'g-recaptcha-response';

    private const FALLBACK_TOKEN_FIELD = '_spam_token';

    private const DEFAULT_TIMEOUT_SECONDS = 5;

    private const DEFAULT_CONNECT_TIMEOUT_SECONDS = 3;

    private const DEFAULT_MIN_SCORE = 0.5;

    private const DEFAULT_VERSION = 'v3';

    private const FAILED_MESSAGE = 'Spam verification failed. Please try again.';

    private const UNAVAILABLE_MESSAGE = 'The spam verification check could not be completed. Please try again.';

    /** @var array<string, string> */
    private const KEY_ALIASES = [
        'siteKey' => 'site_key',
        'secretKey' => 'secret_key',
        'timeoutSeconds' => 'timeout_seconds',
        'connectTimeoutSeconds' => 'connect_timeout_seconds',
        'failureMode' => 'failure_mode',
        'minScore' => 'min_score',
    ];

    /**
     * @param  array<string, mixed>  $defaults
     */
    public function __construct(
        private readonly array $defaults = [],
    ) {}

    public function name(): string
    {
        return 'recaptcha';
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function verify(Request $request, array $config = []): SpamVerificationResult
    {
        $effective = $this->mergeConfig($config);
        $failureMode = ($effective['failure_mode'] ?? 'fail_closed') === 'fail_open' ? 'fail_open' : 'fail_closed';
        $secretKey = $effective['secret_key'] ?? null;

        if (! is_string($secretKey) || trim($secretKey) === '') {
            $this->logWarning('Spam verification driver is missing its secret key.', [
                'driver' => $this->name(),
                'failure_mode' => $failureMode,
            ]);

            return $failureMode === 'fail_open'
                ? SpamVerificationResult::pass($this->name())
                : SpamVerificationResult::fail($this->name(), 'spam_not_configured', self::UNAVAILABLE_MESSAGE);
        }

        $token = $this->extractToken($request);
        if ($token === null) {
            return SpamVerificationResult::fail($this->name(), 'spam_token_missing', self::FAILED_MESSAGE);
        }

        $endpoint = $effective['endpoint'] ?? self::DEFAULT_ENDPOINT;
        $url = is_string($endpoint) && trim($endpoint) !== '' ? trim($endpoint) : self::DEFAULT_ENDPOINT;
        $timeout = $this->clampInt($effective['timeout_seconds'] ?? self::DEFAULT_TIMEOUT_SECONDS, 1, 30, self::DEFAULT_TIMEOUT_SECONDS);
        $connectTimeout = $this->clampInt($effective['connect_timeout_seconds'] ?? self::DEFAULT_CONNECT_TIMEOUT_SECONDS, 1, 15, self::DEFAULT_CONNECT_TIMEOUT_SECONDS);
        $version = $this->resolveVersion($effective['version'] ?? self::DEFAULT_VERSION);
        $minScore = $this->resolveMinScore($effective['min_score'] ?? self::DEFAULT_MIN_SCORE);

        $payload = [
            'secret' => $secretKey,
            'response' => $token,
        ];

        $remoteIp = $request->ip();
        if (is_string($remoteIp) && $remoteIp !== '') {
            $payload['remoteip'] = $remoteIp;
        }

        try {
            $response = Http::asForm()
                ->timeout($timeout)
                ->connectTimeout($connectTimeout)
                ->post($url, $payload);
        } catch (Throwable $exception) {
            $this->logWarning('Spam verification request failed.', [
                'driver' => $this->name(),
                'failure_mode' => $failureMode,
                'exception' => $exception::class,
            ]);

            return $failureMode === 'fail_open'
                ? SpamVerificationResult::pass($this->name())
                : SpamVerificationResult::fail($this->name(), 'spam_verification_unavailable', self::UNAVAILABLE_MESSAGE);
        }

        if (! $response->successful()) {
            $this->logWarning('Spam verification endpoint returned a non-2xx response.', [
                'driver' => $this->name(),
                'failure_mode' => $failureMode,
                'status' => $response->status(),
            ]);

            return $failureMode === 'fail_open'
                ? SpamVerificationResult::pass($this->name())
                : SpamVerificationResult::fail($this->name(), 'spam_verification_unavailable', self::UNAVAILABLE_MESSAGE);
        }

        $data = $response->json();
        if (! is_array($data)) {
            $this->logWarning('Spam verification endpoint returned an invalid response payload.', [
                'driver' => $this->name(),
                'failure_mode' => $failureMode,
            ]);

            return $failureMode === 'fail_open'
                ? SpamVerificationResult::pass($this->name())
                : SpamVerificationResult::fail($this->name(), 'spam_verification_unavailable', self::UNAVAILABLE_MESSAGE);
        }

        if (($data['success'] ?? false) !== true) {
            return SpamVerificationResult::fail($this->name(), 'spam_verification_failed', self::FAILED_MESSAGE);
        }

        $rawScore = $data['score'] ?? null;
        $score = (is_int($rawScore) || is_float($rawScore)) && is_finite((float) $rawScore)
            ? (float) $rawScore
            : null;

        if ($version === 'v3' && $score !== null && $score < $minScore) {
            return SpamVerificationResult::fail(
                $this->name(),
                'spam_score_too_low',
                self::FAILED_MESSAGE,
                $score,
            );
        }

        return SpamVerificationResult::pass($this->name(), $score);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{provider: string, siteKey: string, version: 'v2'|'v3', action?: string}
     */
    public function clientPayload(string $formKey, array $config = []): array
    {
        $effective = $this->mergeConfig($config);
        $siteKey = $effective['site_key'] ?? '';
        $version = $this->resolveVersion($effective['version'] ?? self::DEFAULT_VERSION);
        $action = $effective['action'] ?? null;

        $payload = [
            'provider' => $this->name(),
            'siteKey' => is_string($siteKey) ? $siteKey : '',
            'version' => $version,
        ];

        if (is_string($action) && $action !== '') {
            $payload['action'] = $action;
        }

        return $payload;
    }

    private function extractToken(Request $request): ?string
    {
        $primary = $request->input(self::TOKEN_FIELD);
        if (is_string($primary) && trim($primary) !== '') {
            return trim($primary);
        }

        $fallback = $request->input(self::FALLBACK_TOKEN_FIELD);
        if (is_string($fallback) && trim($fallback) !== '') {
            return trim($fallback);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function mergeConfig(array $config): array
    {
        $base = $this->defaults === []
            ? $this->normalizeConfigKeys($this->readConfigDefaults())
            : $this->normalizeConfigKeys($this->defaults);

        return [...$base, ...$this->normalizeConfigKeys($config)];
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
        if (! $config instanceof ConfigRepository) {
            return [];
        }

        $base = [];
        foreach (['failure_mode', 'timeout_seconds', 'connect_timeout_seconds'] as $key) {
            $value = $config->get("form-builder.spam.{$key}");
            if ($value !== null) {
                $base[$key] = $value;
            }
        }

        $provider = $config->get('form-builder.spam.recaptcha', []);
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
        $normalized = [];

        foreach ($config as $key => $value) {
            if (array_key_exists($key, self::KEY_ALIASES)) {
                $canonical = self::KEY_ALIASES[$key];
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
     * @return 'v2'|'v3'
     */
    private function resolveVersion(mixed $value): string
    {
        return $value === 'v2' ? 'v2' : 'v3';
    }

    private function resolveMinScore(mixed $value): float
    {
        if (is_int($value) || is_float($value) || is_numeric($value)) {
            $float = (float) $value;
            if (is_finite($float)) {
                return max(0.0, min(1.0, $float));
            }
        }

        return self::DEFAULT_MIN_SCORE;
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

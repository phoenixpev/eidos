<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\BotDetection;

use Carbon\CarbonImmutable;
use Eidos\Forms\BotDetection\BotClientDescriptor;
use Eidos\Forms\BotDetection\BotDetectionContext;
use Eidos\Forms\BotDetection\BotErrorKind;
use Eidos\Forms\BotDetection\BotVerdict;
use Eidos\Forms\BotDetection\BotVerificationRequest;
use Eidos\Forms\Contracts\ChallengeableBotDetectorContract;
use Eidos\Forms\Exceptions\BotDetectionMisconfiguredException;
use Eidos\Forms\Support\DevToolsGate;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class TurnstileDetector implements ChallengeableBotDetectorContract
{
    private const DEFAULT_VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    private const DEFAULT_SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

    private const DEFAULT_MAX_TOKEN_AGE_SECONDS = 330;

    private const DEFAULT_TIMEOUT_MS = 3000;

    private const DEFAULT_CONNECT_TIMEOUT_MS = 1500;

    private const DEFAULT_RETRIES = 1;

    private const MAX_RETRIES = 3;

    private const ACTION_PATTERN = '/^[A-Za-z0-9_-]{1,32}\z/';

    /** @var list<string> */
    private const MISCONFIGURED_CODES = [
        'missing-input-secret',
        'invalid-input-secret',
        'bad-request',
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly string $name = 'turnstile',
        private readonly array $config = [],
        private readonly ?HttpFactory $http = null,
    ) {
        $this->assertValidConfig($this->config);
        $this->warnIfLocalhostHostnameInProduction($this->config);
    }

    public function name(): string
    {
        return $this->name;
    }

    public function driver(): string
    {
        return 'turnstile';
    }

    public function isLocal(): bool
    {
        return false;
    }

    public function clientDescriptor(BotDetectionContext $context): BotClientDescriptor
    {
        $effective = $this->effectiveConfig($context);
        $siteKey = $this->stringValue($effective['site_key'] ?? null);
        $theme = $this->stringValue($effective['theme'] ?? null, 'auto');
        $appearance = $this->stringValue($effective['appearance'] ?? null, 'interaction-only');

        $props = [
            'siteKey' => $siteKey,
            'scriptSrc' => self::DEFAULT_SCRIPT_URL,
            'render' => [
                'theme' => $theme,
                'appearance' => $appearance,
            ],
            'headless' => false,
        ];

        $actions = [];
        $rawActions = $effective['actions'] ?? null;
        if (is_array($rawActions)) {
            foreach ($rawActions as $endpoint => $action) {
                if (is_string($endpoint) && is_string($action) && trim($action) !== '') {
                    $actions[$endpoint] = trim($action);
                }
            }
        }
        if ($context->expectedAction !== null && $context->expectedAction !== '' && ! array_key_exists('submit', $actions)) {
            $actions['submit'] = $context->expectedAction;
        }
        if ($actions !== []) {
            $props['actions'] = $actions;
        }

        return new BotClientDescriptor($this->name, 'turnstile', $props);
    }

    public function challengeDescriptor(BotDetectionContext $context): BotClientDescriptor
    {
        $base = $this->clientDescriptor($context);

        return new BotClientDescriptor($base->name, $base->driver, [
            ...$base->props,
            'autoResubmit' => true,
        ]);
    }

    public function verify(BotVerificationRequest $request, BotDetectionContext $context): BotVerdict
    {
        $effective = $this->effectiveConfig($context);
        $this->assertValidConfig($effective);

        if ($request->hasOversizedToken()) {
            return BotVerdict::fail($this->name, 'turnstile', 'turnstile.token_invalid', hard: true);
        }

        $token = $request->token();
        if ($token === null) {
            return BotVerdict::fail($this->name, 'turnstile', 'turnstile.token_invalid', hard: true);
        }

        $verifyUrl = $this->stringValue($effective['verify_url'] ?? null, self::DEFAULT_VERIFY_URL);
        $secretKey = $this->stringValue($effective['secret_key'] ?? null);
        $sendRemoteIp = array_key_exists('send_remote_ip', $effective) ? (bool) $effective['send_remote_ip'] : true;
        $retries = min(self::MAX_RETRIES, $this->nonNegativeInt($effective['retries'] ?? null, self::DEFAULT_RETRIES));
        $timeouts = $this->resolveTimeouts($effective);
        $budgetNs = $timeouts['timeoutMs'] * 1_000_000;
        $deadlineNs = hrtime(true) + $budgetNs;
        $retryableStatuses = [502, 503, 504];

        // Reuse the same idempotency_key across retries so Cloudflare deduplicates safely.
        $idempotencyKey = (string) Str::uuid();
        $body = array_filter([
            'secret' => $secretKey,
            'response' => $token,
            'remoteip' => ($sendRemoteIp && $request->remoteIp !== null && $request->remoteIp !== '') ? $request->remoteIp : null,
            'idempotency_key' => $idempotencyKey,
        ], static fn (?string $value): bool => $value !== null);

        $response = null;
        for ($attempt = 0; $attempt <= $retries; $attempt++) {
            $remainingMs = (int) floor(($deadlineNs - hrtime(true)) / 1_000_000);
            if ($attempt > 0 && $remainingMs < 100) {
                break;
            }

            $attemptTimeoutMs = $attempt === 0
                ? $timeouts['timeoutMs']
                : max(100, min($timeouts['timeoutMs'], $remainingMs));
            $attemptConnectTimeoutMs = min($timeouts['connectTimeoutMs'], $attemptTimeoutMs);

            $shouldRetry = false;
            try {
                $candidate = $this->pendingRequest($attemptTimeoutMs, $attemptConnectTimeoutMs)
                    ->asForm()
                    ->acceptJson()
                    ->withoutRedirecting()
                    ->post($verifyUrl, $body);
            } catch (ConnectionException $exception) {
                $candidate = null;
                $message = strtolower($exception->getMessage());
                $isTimeout = str_contains($message, 'timed out') || str_contains($message, 'timeout') || str_contains($message, 'curl error 28');
                $shouldRetry = ! $isTimeout;
            } catch (Throwable) {
                $candidate = null;
                $shouldRetry = false;
            }

            if ($candidate !== null) {
                $status = $candidate->status();
                if ($status < 500 || ! in_array($status, $retryableStatuses, true)) {
                    $response = $candidate;
                    break;
                }

                $response = $candidate;
                $shouldRetry = true;
            }

            if (! $shouldRetry || $attempt >= $retries) {
                break;
            }

            $remainingAfterMs = (int) floor(($deadlineNs - hrtime(true)) / 1_000_000);
            $backoffUs = random_int(50_000, 150_000);
            if ($remainingAfterMs <= (int) ceil($backoffUs / 1000) + 100) {
                break;
            }

            usleep($backoffUs);
        }

        if ($response === null || ! $response->successful()) {
            return BotVerdict::error($this->name, 'turnstile', BotErrorKind::Unavailable, 'turnstile.unavailable');
        }

        $data = $response->json();
        if (! is_array($data)) {
            return BotVerdict::error($this->name, 'turnstile', BotErrorKind::Unavailable, 'turnstile.unavailable');
        }

        $errorCodes = $this->extractErrorCodes($data);

        foreach (self::MISCONFIGURED_CODES as $code) {
            if (in_array($code, $errorCodes, true)) {
                return BotVerdict::error($this->name, 'turnstile', BotErrorKind::Misconfigured, 'turnstile.misconfigured');
            }
        }

        if (in_array('internal-error', $errorCodes, true)) {
            return BotVerdict::error($this->name, 'turnstile', BotErrorKind::Unavailable, 'turnstile.unavailable');
        }

        if (in_array('timeout-or-duplicate', $errorCodes, true)) {
            return BotVerdict::fail($this->name, 'turnstile', 'turnstile.token_expired', hard: true);
        }

        if (
            in_array('missing-input-response', $errorCodes, true)
            || in_array('invalid-input-response', $errorCodes, true)
            || ($data['success'] ?? false) !== true
        ) {
            return BotVerdict::fail($this->name, 'turnstile', 'turnstile.token_invalid', hard: true);
        }

        $hostname = is_string($data['hostname'] ?? null) ? trim($data['hostname']) : null;
        $challengeTs = is_string($data['challenge_ts'] ?? null) ? trim($data['challenge_ts']) : null;
        $actualAction = is_string($data['action'] ?? null) ? trim($data['action']) : null;

        $meta = array_filter([
            'challenge_ts' => ($challengeTs !== null && $challengeTs !== '') ? $challengeTs : null,
            'hostname' => ($hostname !== null && $hostname !== '') ? $hostname : null,
            'action' => ($actualAction !== null && $actualAction !== '') ? $actualAction : null,
        ], static fn (?string $value): bool => $value !== null);

        // Fail closed when required verification fields are missing on success=true.
        $allowedHostnames = $this->resolveAllowedHostnames($effective);
        if ($allowedHostnames !== []) {
            if ($hostname === null || $hostname === '') {
                return BotVerdict::fail($this->name, 'turnstile', 'turnstile.hostname_missing', hard: true, meta: $meta, action: $actualAction);
            }

            if (! in_array(strtolower($hostname), $allowedHostnames, true)) {
                return BotVerdict::fail($this->name, 'turnstile', 'turnstile.hostname_mismatch', hard: true, meta: $meta, action: $actualAction);
            }
        }

        if ($challengeTs === null || $challengeTs === '') {
            return BotVerdict::fail($this->name, 'turnstile', 'turnstile.challenge_ts_missing', hard: true, meta: $meta, action: $actualAction);
        }

        $maxAge = $this->positiveInt($effective['max_token_age_seconds'] ?? null, self::DEFAULT_MAX_TOKEN_AGE_SECONDS);
        if ($this->isTimestampStale($challengeTs, $maxAge)) {
            return BotVerdict::fail($this->name, 'turnstile', 'turnstile.token_stale', hard: false, meta: $meta, action: $actualAction);
        }

        $expectedAction = $context->expectedAction;
        if ($expectedAction !== null && $expectedAction !== '') {
            if ($actualAction === null || $actualAction === '') {
                return BotVerdict::fail($this->name, 'turnstile', 'turnstile.action_missing', hard: true, meta: $meta);
            }

            // Turnstile actions are case-sensitive.
            if (! hash_equals($expectedAction, $actualAction)) {
                return BotVerdict::fail($this->name, 'turnstile', 'turnstile.action_mismatch', hard: true, meta: $meta, action: $actualAction);
            }
        }

        return BotVerdict::pass($this->name, 'turnstile', score: null, meta: $meta, action: $actualAction);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function assertValidConfig(array $config): void
    {
        if ($this->stringValue($config['site_key'] ?? null) === '') {
            throw BotDetectionMisconfiguredException::forDetector($this->name, 'missing site_key');
        }

        if ($this->stringValue($config['secret_key'] ?? null) === '') {
            throw BotDetectionMisconfiguredException::forDetector($this->name, 'missing secret_key');
        }

        $verifyUrl = $this->stringValue($config['verify_url'] ?? null, self::DEFAULT_VERIFY_URL);
        if (! $this->isHttpsUrl($verifyUrl)) {
            throw BotDetectionMisconfiguredException::forDetector($this->name, 'verify_url must use https://');
        }

        $actions = is_array($config['actions'] ?? null) ? $config['actions'] : [];
        foreach ($actions as $action) {
            if (is_string($action) && $action !== '' && preg_match(self::ACTION_PATTERN, $action) !== 1) {
                throw BotDetectionMisconfiguredException::forDetector($this->name, 'configured action contains invalid characters or exceeds 32 chars');
            }
        }

        $singleAction = $this->stringValue($config['action'] ?? null);
        if ($singleAction !== '' && preg_match(self::ACTION_PATTERN, $singleAction) !== 1) {
            throw BotDetectionMisconfiguredException::forDetector($this->name, 'configured action contains invalid characters or exceeds 32 chars');
        }
    }

    /**
     * @param  array<string, mixed>  $effective
     * @return list<string>
     */
    private function resolveAllowedHostnames(array $effective): array
    {
        if (array_key_exists('allowed_hostnames', $effective) && is_array($effective['allowed_hostnames'])) {
            $hostnames = [];
            foreach ($effective['allowed_hostnames'] as $host) {
                if (is_string($host) && trim($host) !== '') {
                    $hostnames[] = strtolower(trim($host));
                }
            }

            return $hostnames;
        }

        $appHost = $this->resolveAppUrlHost();

        return $appHost !== null ? [$appHost] : [];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function warnIfLocalhostHostnameInProduction(array $config): void
    {
        $container = IlluminateContainer::getInstance();
        $env = strtolower(DevToolsGate::currentEnvironment($container));
        if (! in_array($env, DevToolsGate::FORBIDDEN_ENVIRONMENTS, true)) {
            return;
        }

        if (array_key_exists('allowed_hostnames', $config) && is_array($config['allowed_hostnames'])) {
            return;
        }

        $appHost = $this->resolveAppUrlHost();
        if ($appHost === 'localhost' || $appHost === '127.0.0.1') {
            try {
                if ($container->bound('log')) {
                    Log::warning('Bot detector allowed_hostnames resolves to localhost in production.', [
                        'detector' => $this->name,
                        'driver' => 'turnstile',
                        'host' => $appHost,
                    ]);
                }
            } catch (Throwable) {
                // Logging failure must never break detector resolution.
            }
        }
    }

    private function resolveAppUrlHost(): ?string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return null;
        }

        $appUrl = $container->make('config')->get('app.url');
        if (! is_string($appUrl) || trim($appUrl) === '') {
            return null;
        }

        $host = parse_url($appUrl, PHP_URL_HOST);

        return is_string($host) && trim($host) !== '' ? strtolower(trim($host)) : null;
    }

    /**
     * @param  array<string, mixed>  $effective
     * @return array{timeoutMs: int, connectTimeoutMs: int}
     */
    private function resolveTimeouts(array $effective): array
    {
        $container = IlluminateContainer::getInstance();
        $global = $container->bound('config')
            ? $container->make('config')->get('form-builder.bot_detection.http', [])
            : [];
        $globalHttp = is_array($global) ? $global : [];

        $timeoutMs = $this->resolveTimeoutMs($effective, $globalHttp, 'timeout_seconds', 'timeout_ms', self::DEFAULT_TIMEOUT_MS);
        $connectTimeoutMs = $this->resolveTimeoutMs($effective, $globalHttp, 'connect_timeout_seconds', 'connect_timeout_ms', self::DEFAULT_CONNECT_TIMEOUT_MS);

        return [
            'timeoutMs' => $timeoutMs,
            'connectTimeoutMs' => min($timeoutMs, $connectTimeoutMs),
        ];
    }

    /**
     * @param  array<string, mixed>  $effective
     * @param  array<array-key, mixed>  $globalHttp
     */
    private function resolveTimeoutMs(
        array $effective,
        array $globalHttp,
        string $secondsKey,
        string $msKey,
        int $default,
    ): int {
        foreach ([$effective, $globalHttp] as $source) {
            if (array_key_exists($secondsKey, $source) && is_numeric($source[$secondsKey])) {
                $seconds = (float) $source[$secondsKey];
                if (is_finite($seconds) && $seconds > 0.0) {
                    return max(1, (int) round($seconds * 1000));
                }
            }

            if (array_key_exists($msKey, $source) && is_numeric($source[$msKey])) {
                $ms = (int) $source[$msKey];
                if ($ms > 0) {
                    return $ms;
                }
            }
        }

        return $default;
    }

    private function pendingRequest(int $timeoutMs, int $connectTimeoutMs): PendingRequest
    {
        $timeoutSec = max(0.1, $timeoutMs / 1000);
        $connectSec = max(0.1, $connectTimeoutMs / 1000);

        if ($this->http !== null) {
            return $this->http->timeout($timeoutSec)->connectTimeout($connectSec);
        }

        return Http::timeout($timeoutSec)->connectTimeout($connectSec);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<string>
     */
    private function extractErrorCodes(array $data): array
    {
        $raw = $data['error-codes'] ?? null;
        if (! is_array($raw)) {
            return [];
        }

        $codes = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $codes[] = trim($entry);
            }
        }

        return $codes;
    }

    private function isTimestampStale(string $timestamp, int $maxAgeSeconds): bool
    {
        try {
            $parsed = CarbonImmutable::parse($timestamp);
        } catch (Throwable) {
            return true;
        }

        return (CarbonImmutable::now()->getTimestamp() - $parsed->getTimestamp()) > $maxAgeSeconds;
    }

    private function isHttpsUrl(string $url): bool
    {
        if (! str_starts_with(strtolower($url), 'https://')) {
            return false;
        }

        $parts = parse_url($url);

        return is_array($parts)
            && is_string($parts['host'] ?? null)
            && $parts['host'] !== ''
            && ! isset($parts['user'])
            && ! isset($parts['pass']);
    }

    /**
     * @return array<string, mixed>
     */
    private function effectiveConfig(BotDetectionContext $context): array
    {
        return [...$this->config, ...$context->detectorConfig];
    }

    private function stringValue(mixed $value, string $default = ''): string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    private function nonNegativeInt(mixed $value, int $default): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }

        if (is_numeric($value) && (int) $value >= 0) {
            return (int) $value;
        }

        return $default;
    }

    private function positiveInt(mixed $value, int $default): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return $default;
    }
}

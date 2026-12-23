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
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class HcaptchaDetector implements ChallengeableBotDetectorContract
{
    private const DEFAULT_VERIFY_URL = 'https://api.hcaptcha.com/siteverify';

    private const DEFAULT_RISK_THRESHOLD = 0.7;

    private const DEFAULT_MAX_TOKEN_AGE_SECONDS = 150;

    private const DEFAULT_TIMEOUT_MS = 3000;

    private const DEFAULT_CONNECT_TIMEOUT_MS = 1500;

    /** @var list<string> */
    private const MISCONFIGURED_CODES = [
        'missing-input-secret',
        'invalid-input-secret',
        'bad-request',
        'sitekey-secret-mismatch',
    ];

    /** @var list<string> */
    private const EXPIRED_CODES = [
        'expired-input-response',
        'already-seen-response',
        'timeout-or-duplicate',
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly string $name = 'hcaptcha',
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
        return 'hcaptcha';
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
        $size = $this->stringValue($effective['size'] ?? null, 'invisible');
        $language = $this->resolveLanguage($effective['language'] ?? 'auto');

        return new BotClientDescriptor($this->name, 'hcaptcha', [
            'siteKey' => $siteKey,
            'scriptSrc' => 'https://js.hcaptcha.com/1/api.js?render=explicit&hl='.rawurlencode($language),
            'render' => [
                'theme' => $theme,
                'size' => $size,
            ],
            'headless' => false,
        ]);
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
            return BotVerdict::fail($this->name, 'hcaptcha', 'hcaptcha.token_invalid', hard: true);
        }

        $token = $request->token();
        if ($token === null) {
            return BotVerdict::fail($this->name, 'hcaptcha', 'hcaptcha.token_invalid', hard: true);
        }

        $verifyUrl = $this->stringValue($effective['verify_url'] ?? null, self::DEFAULT_VERIFY_URL);
        $secretKey = $this->stringValue($effective['secret_key'] ?? null);
        $siteKey = $this->stringValue($effective['site_key'] ?? null);
        $sendRemoteIp = array_key_exists('send_remote_ip', $effective) ? (bool) $effective['send_remote_ip'] : true;
        $timeouts = $this->resolveTimeouts($effective);

        $body = array_filter([
            'secret' => $secretKey,
            'response' => $token,
            'sitekey' => $siteKey,
            'remoteip' => ($sendRemoteIp && $request->remoteIp !== null && $request->remoteIp !== '') ? $request->remoteIp : null,
        ], static fn (?string $value): bool => $value !== null);

        try {
            $response = $this->pendingRequest($timeouts['timeoutMs'], $timeouts['connectTimeoutMs'])
                ->asForm()
                ->acceptJson()
                ->withoutRedirecting()
                ->post($verifyUrl, $body);
        } catch (Throwable) {
            return BotVerdict::error($this->name, 'hcaptcha', BotErrorKind::Unavailable, 'hcaptcha.unavailable');
        }

        if (! $response->successful()) {
            return BotVerdict::error($this->name, 'hcaptcha', BotErrorKind::Unavailable, 'hcaptcha.unavailable');
        }

        $data = $response->json();
        if (! is_array($data)) {
            return BotVerdict::error($this->name, 'hcaptcha', BotErrorKind::Unavailable, 'hcaptcha.unavailable');
        }

        $errorCodes = $this->extractErrorCodes($data);

        foreach (self::MISCONFIGURED_CODES as $code) {
            if (in_array($code, $errorCodes, true)) {
                return BotVerdict::error($this->name, 'hcaptcha', BotErrorKind::Misconfigured, 'hcaptcha.misconfigured');
            }
        }

        foreach (self::EXPIRED_CODES as $code) {
            if (in_array($code, $errorCodes, true)) {
                return BotVerdict::fail($this->name, 'hcaptcha', 'hcaptcha.token_expired', hard: true);
            }
        }

        if (
            in_array('missing-input-response', $errorCodes, true)
            || in_array('invalid-input-response', $errorCodes, true)
            || ($data['success'] ?? false) !== true
        ) {
            return BotVerdict::fail($this->name, 'hcaptcha', 'hcaptcha.token_invalid', hard: true);
        }

        $hostname = is_string($data['hostname'] ?? null) ? trim($data['hostname']) : null;
        $challengeTs = is_string($data['challenge_ts'] ?? null) ? trim($data['challenge_ts']) : null;
        $actualAction = is_string($data['action'] ?? null) ? trim($data['action']) : null;

        /** @var array<string, mixed> $meta */
        $meta = array_filter([
            'challenge_ts' => ($challengeTs !== null && $challengeTs !== '') ? $challengeTs : null,
            'hostname' => ($hostname !== null && $hostname !== '') ? $hostname : null,
            'action' => ($actualAction !== null && $actualAction !== '') ? $actualAction : null,
        ], static fn (?string $value): bool => $value !== null);

        $rawScoreReasons = $data['score_reason'] ?? null;
        if (is_array($rawScoreReasons)) {
            $scoreReasons = [];
            foreach ($rawScoreReasons as $reason) {
                if (is_string($reason) && trim($reason) !== '') {
                    $scoreReasons[] = trim($reason);
                }
            }
            if ($scoreReasons !== []) {
                $meta['score_reason'] = $scoreReasons;
            }
        }

        // Fail closed when required verification fields are missing on success=true.
        $allowedHostnames = $this->resolveAllowedHostnames($effective);
        if ($allowedHostnames !== []) {
            if ($hostname === null || $hostname === '') {
                return BotVerdict::fail($this->name, 'hcaptcha', 'hcaptcha.hostname_missing', hard: true, meta: $meta, action: $actualAction);
            }

            if (! in_array(strtolower($hostname), $allowedHostnames, true)) {
                return BotVerdict::fail($this->name, 'hcaptcha', 'hcaptcha.hostname_mismatch', hard: true, meta: $meta, action: $actualAction);
            }
        }

        if ($challengeTs === null || $challengeTs === '') {
            return BotVerdict::fail($this->name, 'hcaptcha', 'hcaptcha.challenge_ts_missing', hard: true, meta: $meta, action: $actualAction);
        }

        $maxAge = $this->positiveInt($effective['max_token_age_seconds'] ?? null, self::DEFAULT_MAX_TOKEN_AGE_SECONDS);
        if ($this->isTimestampStale($challengeTs, $maxAge)) {
            return BotVerdict::fail($this->name, 'hcaptcha', 'hcaptcha.token_stale', hard: false, meta: $meta, action: $actualAction);
        }

        $expectedAction = $context->expectedAction;
        if ($expectedAction !== null && $expectedAction !== '') {
            if ($actualAction === null || $actualAction === '') {
                return BotVerdict::fail($this->name, 'hcaptcha', 'hcaptcha.action_missing', hard: true, meta: $meta);
            }

            if (! hash_equals($expectedAction, $actualAction)) {
                return BotVerdict::fail($this->name, 'hcaptcha', 'hcaptcha.action_mismatch', hard: true, meta: $meta, action: $actualAction);
            }
        }

        // hCaptcha Enterprise returns a risk score (higher = riskier); invert to 1 - score.
        if (! array_key_exists('score', $data) || $data['score'] === null) {
            return BotVerdict::pass($this->name, 'hcaptcha', score: null, meta: $meta, action: $actualAction);
        }

        $rawScore = $data['score'];
        if ((! is_int($rawScore) && ! is_float($rawScore)) || ! is_finite((float) $rawScore)) {
            return BotVerdict::error($this->name, 'hcaptcha', BotErrorKind::Misconfigured, 'hcaptcha.misconfigured', meta: $meta);
        }

        $riskScore = max(0.0, min(1.0, (float) $rawScore));
        $normalised = 1.0 - $riskScore;

        $minScore = $this->optionalFloat($effective['min_score'] ?? null)
            ?? $this->optionalFloat($effective['threshold'] ?? null);
        if ($minScore !== null) {
            $isHighRisk = $normalised < max(0.0, min(1.0, $minScore));
        } else {
            $riskThreshold = $this->optionalFloat($effective['risk_threshold'] ?? null) ?? self::DEFAULT_RISK_THRESHOLD;
            $isHighRisk = $riskScore >= max(0.0, min(1.0, $riskThreshold));
        }

        if ($isHighRisk) {
            return BotVerdict::fail(
                $this->name,
                'hcaptcha',
                'hcaptcha.high_risk',
                hard: false,
                score: $normalised,
                meta: $meta,
                action: $actualAction,
            );
        }

        return BotVerdict::pass(
            $this->name,
            'hcaptcha',
            score: $normalised,
            meta: $meta,
            action: $actualAction,
        );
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
                        'driver' => 'hcaptcha',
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

    private function resolveLanguage(mixed $raw): string
    {
        $value = is_string($raw) ? trim($raw) : 'auto';
        if ($value === '' || strtolower($value) === 'auto') {
            $container = IlluminateContainer::getInstance();
            $locale = $container->bound('translator') ? $container->make('translator')->getLocale() : 'en';

            return str_replace('_', '-', $locale);
        }

        return $value;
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

    private function optionalFloat(mixed $value): ?float
    {
        if (is_numeric($value)) {
            $float = (float) $value;

            return is_finite($float) ? $float : null;
        }

        return null;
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

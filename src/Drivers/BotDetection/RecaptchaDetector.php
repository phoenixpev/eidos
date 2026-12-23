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
use Eidos\Forms\Contracts\GoogleAccessTokenResolverContract;
use Eidos\Forms\Exceptions\BotDetectionMisconfiguredException;
use Eidos\Forms\Support\DevToolsGate;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class RecaptchaDetector implements ChallengeableBotDetectorContract
{
    private const DEFAULT_VERIFY_URL = 'https://www.google.com/recaptcha/api/siteverify';

    private const DEFAULT_ASSESSMENT_URL = 'https://recaptchaenterprise.googleapis.com/v1/projects/{project}/assessments';

    private const DEFAULT_DOMAIN = 'www.google.com';

    private const DEFAULT_THRESHOLD = 0.5;

    private const DEFAULT_V2_PASS_SCORE = 0.9;

    private const DEFAULT_MAX_TOKEN_AGE_SECONDS = 150;

    private const DEFAULT_TIMEOUT_MS = 3000;

    private const DEFAULT_CONNECT_TIMEOUT_MS = 1500;

    private const MAX_LOW_CONFIDENCE_GRACE_HOURS = 48;

    private const ACTION_PATTERN = '/^[A-Za-z0-9_\/]{1,100}\z/';

    /** @var list<string> */
    private const ALLOWED_VERSIONS = ['v3', 'v2_checkbox', 'v2_invisible', 'enterprise'];

    /** @var list<string> */
    private const CLASSIC_MISCONFIGURED_CODES = [
        'missing-input-secret',
        'invalid-input-secret',
        'bad-request',
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly string $name = 'recaptcha',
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
        return 'recaptcha';
    }

    public function isLocal(): bool
    {
        return false;
    }

    public function clientDescriptor(BotDetectionContext $context): BotClientDescriptor
    {
        $effective = $this->effectiveConfig($context);
        $version = $this->resolveVersion($effective['version'] ?? 'v3');
        $siteKey = $this->stringValue($effective['site_key'] ?? null);
        $domain = $this->stringValue($effective['domain'] ?? null, self::DEFAULT_DOMAIN);
        $badge = $this->stringValue($effective['badge'] ?? null, $version === 'v2_checkbox' ? 'bottomright' : 'hidden');
        $theme = $this->stringValue($effective['theme'] ?? null, 'auto');
        $size = $this->stringValue($effective['size'] ?? null, $version === 'v2_checkbox' ? 'normal' : 'invisible');
        $isolated = array_key_exists('isolated', $effective) ? (bool) $effective['isolated'] : true;
        $trustedTypes = ($effective['trusted_types'] ?? false) === true;
        $language = $this->resolveLanguage($effective['language'] ?? 'auto');

        $scriptPath = $version === 'enterprise' ? 'enterprise.js' : 'api.js';
        $scriptSrc = "https://{$domain}/recaptcha/{$scriptPath}?render=explicit&hl=".rawurlencode($language);
        if ($trustedTypes) {
            $scriptSrc .= '&trustedtypes=true';
        }

        $props = [
            'version' => $version,
            'siteKey' => $siteKey,
            'scriptSrc' => $scriptSrc,
            'render' => [
                'badge' => $badge,
                'theme' => $theme,
                'size' => $size,
                'isolated' => $isolated,
            ],
            'headless' => false,
        ];

        if ($version === 'enterprise') {
            $props['enterpriseKeyType'] = $this->resolveEnterpriseKeyType($effective['key_type'] ?? 'score');
        }

        $actions = $this->resolveActionsMap($effective, $context->expectedAction);
        if ($actions !== []) {
            $props['actions'] = $actions;
        }

        return new BotClientDescriptor($this->name, 'recaptcha', $props);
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
            return BotVerdict::fail($this->name, 'recaptcha', 'recaptcha.token_invalid', hard: true);
        }

        $token = $request->token();
        if ($token === null) {
            return BotVerdict::fail($this->name, 'recaptcha', 'recaptcha.token_invalid', hard: true);
        }

        $version = $this->resolveVersion($effective['version'] ?? 'v3');
        if ($version === 'enterprise') {
            return $this->verifyEnterprise($token, $request, $context, $effective);
        }

        return $this->verifyClassic($version, $token, $request, $context, $effective);
    }

    /**
     * @param  array<string, mixed>  $effective
     */
    private function verifyClassic(
        string $version,
        string $token,
        BotVerificationRequest $request,
        BotDetectionContext $context,
        array $effective,
    ): BotVerdict {
        $verifyUrl = $this->stringValue($effective['verify_url'] ?? null, self::DEFAULT_VERIFY_URL);
        $secretKey = $this->stringValue($effective['secret_key'] ?? null);
        $sendRemoteIp = array_key_exists('send_remote_ip', $effective) ? (bool) $effective['send_remote_ip'] : true;
        $timeouts = $this->resolveTimeouts($effective);

        $body = array_filter([
            'secret' => $secretKey,
            'response' => $token,
            'remoteip' => ($sendRemoteIp && $request->remoteIp !== null && $request->remoteIp !== '') ? $request->remoteIp : null,
        ], static fn (?string $value): bool => $value !== null);

        try {
            $response = $this->pendingRequest($timeouts['timeoutMs'], $timeouts['connectTimeoutMs'])
                ->asForm()
                ->acceptJson()
                ->withoutRedirecting()
                ->post($verifyUrl, $body);
        } catch (Throwable) {
            return BotVerdict::error($this->name, 'recaptcha', BotErrorKind::Unavailable, 'recaptcha.unavailable');
        }

        if (! $response->successful()) {
            return BotVerdict::error($this->name, 'recaptcha', BotErrorKind::Unavailable, 'recaptcha.unavailable');
        }

        $data = $response->json();
        if (! is_array($data)) {
            return BotVerdict::error($this->name, 'recaptcha', BotErrorKind::Unavailable, 'recaptcha.unavailable');
        }

        $errorCodes = $this->extractErrorCodes($data);

        foreach (self::CLASSIC_MISCONFIGURED_CODES as $code) {
            if (in_array($code, $errorCodes, true)) {
                return BotVerdict::error($this->name, 'recaptcha', BotErrorKind::Misconfigured, 'recaptcha.misconfigured');
            }
        }

        foreach ($errorCodes as $code) {
            if (preg_match('/quota/i', $code) === 1) {
                $this->logOverQuotaOncePerHour();

                return BotVerdict::error($this->name, 'recaptcha', BotErrorKind::OverQuota, 'recaptcha.over_quota');
            }
        }

        if (in_array('timeout-or-duplicate', $errorCodes, true)) {
            return BotVerdict::fail($this->name, 'recaptcha', 'recaptcha.token_expired', hard: true);
        }

        if (
            in_array('missing-input-response', $errorCodes, true)
            || in_array('invalid-input-response', $errorCodes, true)
            || ($data['success'] ?? false) !== true
        ) {
            return BotVerdict::fail($this->name, 'recaptcha', 'recaptcha.token_invalid', hard: true);
        }

        $hostname = is_string($data['hostname'] ?? null) ? trim($data['hostname']) : null;
        $challengeTs = is_string($data['challenge_ts'] ?? null) ? trim($data['challenge_ts']) : null;
        $actualAction = is_string($data['action'] ?? null) ? trim($data['action']) : null;
        $meta = $this->safeClassicMeta($challengeTs, $hostname, $actualAction);

        $allowedHostnames = $this->resolveAllowedHostnames($effective);
        if ($allowedHostnames !== [] && ($hostname === null || $hostname === '' || ! in_array(strtolower($hostname), $allowedHostnames, true))) {
            return BotVerdict::fail($this->name, 'recaptcha', 'recaptcha.hostname_mismatch', hard: true, meta: $meta, action: $actualAction);
        }

        if ($challengeTs === null || $challengeTs === '') {
            return BotVerdict::fail($this->name, 'recaptcha', 'recaptcha.challenge_ts_missing', hard: true, meta: $meta, action: $actualAction);
        }

        $maxAge = $this->positiveInt($effective['max_token_age_seconds'] ?? null, self::DEFAULT_MAX_TOKEN_AGE_SECONDS);
        if ($this->isTimestampStale($challengeTs, $maxAge)) {
            return BotVerdict::fail($this->name, 'recaptcha', 'recaptcha.token_stale', hard: false, meta: $meta, action: $actualAction);
        }

        if ($version === 'v3') {
            $score = $this->extractScore($data['score'] ?? null);
            if ($score === null) {
                return BotVerdict::error($this->name, 'recaptcha', BotErrorKind::Misconfigured, 'recaptcha.key_type_mismatch');
            }

            $expectedAction = $context->expectedAction;
            if ($expectedAction !== null && $expectedAction !== '') {
                if ($actualAction === null || $actualAction === '' || strcasecmp($actualAction, $expectedAction) !== 0) {
                    return BotVerdict::fail($this->name, 'recaptcha', 'recaptcha.action_mismatch', hard: true, score: $score, meta: $meta, action: $actualAction);
                }
            }

            return $this->evaluateScore($score, $expectedAction, $effective, $meta, $actualAction);
        }

        $v2Score = $this->optionalFloat($effective['v2_pass_score'] ?? null) ?? self::DEFAULT_V2_PASS_SCORE;

        return BotVerdict::pass(
            $this->name,
            'recaptcha',
            score: max(0.0, min(1.0, $v2Score)),
            meta: $meta,
            action: $actualAction,
        );
    }

    /**
     * @param  array<string, mixed>  $effective
     */
    private function verifyEnterprise(
        string $token,
        BotVerificationRequest $request,
        BotDetectionContext $context,
        array $effective,
    ): BotVerdict {
        $projectId = $this->stringValue($effective['project_id'] ?? null);
        $siteKey = $this->stringValue($effective['site_key'] ?? null);
        $assessmentTemplate = $this->stringValue($effective['assessment_url'] ?? null, self::DEFAULT_ASSESSMENT_URL);
        $url = str_replace('{project}', rawurlencode($projectId), $assessmentTemplate);
        $apiKey = $this->stringValue($effective['api_key'] ?? null);
        $resolverClass = $this->stringValue($effective['access_token_resolver'] ?? null);
        $keyType = $this->resolveEnterpriseKeyType($effective['key_type'] ?? 'score');
        $sendRemoteIp = array_key_exists('send_remote_ip', $effective) ? (bool) $effective['send_remote_ip'] : true;
        $sendUserAgent = array_key_exists('send_user_agent', $effective) ? (bool) $effective['send_user_agent'] : true;
        $timeouts = $this->resolveTimeouts($effective);

        $event = [
            'token' => $token,
            'siteKey' => $siteKey,
        ];

        if ($context->expectedAction !== null && $context->expectedAction !== '') {
            $event['expectedAction'] = $context->expectedAction;
        }

        if ($sendUserAgent && $request->userAgent !== null && $request->userAgent !== '') {
            $event['userAgent'] = $request->userAgent;
        }

        if ($sendRemoteIp && $request->remoteIp !== null && $request->remoteIp !== '') {
            $event['userIpAddress'] = $request->remoteIp;
        }

        foreach (['ja3' => 'ja3_header', 'ja4' => 'ja4_header'] as $payloadKey => $configKey) {
            $headerName = $this->stringValue($effective[$configKey] ?? null);
            if ($headerName !== '') {
                $headerValue = $context->request->header($headerName);
                if (is_string($headerValue) && trim($headerValue) !== '') {
                    $event[$payloadKey] = trim($headerValue);
                }
            }
        }

        $pending = $this->pendingRequest($timeouts['timeoutMs'], $timeouts['connectTimeoutMs'])
            ->asJson()
            ->acceptJson()
            ->withoutRedirecting();

        if ($resolverClass !== '') {
            try {
                $bearer = $this->resolveAccessToken($resolverClass);
            } catch (BotDetectionMisconfiguredException) {
                return BotVerdict::error($this->name, 'recaptcha', BotErrorKind::Misconfigured, 'recaptcha.misconfigured');
            } catch (Throwable) {
                return BotVerdict::error($this->name, 'recaptcha', BotErrorKind::Unavailable, 'recaptcha.unavailable');
            }

            $pending = $pending->withToken($bearer);
        } else {
            $separator = str_contains($url, '?') ? '&' : '?';
            $url .= $separator.'key='.rawurlencode($apiKey);
        }

        try {
            $response = $pending->post($url, ['event' => $event]);
        } catch (Throwable) {
            return BotVerdict::error($this->name, 'recaptcha', BotErrorKind::Unavailable, 'recaptcha.unavailable');
        }

        $status = $response->status();
        if ($status === 429 || $status >= 500) {
            return BotVerdict::error($this->name, 'recaptcha', BotErrorKind::Unavailable, 'recaptcha.unavailable');
        }

        if (in_array($status, [400, 401, 403], true)) {
            return BotVerdict::error($this->name, 'recaptcha', BotErrorKind::Misconfigured, 'recaptcha.misconfigured');
        }

        if (! $response->successful()) {
            return BotVerdict::error($this->name, 'recaptcha', BotErrorKind::Unavailable, 'recaptcha.unavailable');
        }

        $data = $response->json();
        if (! is_array($data)) {
            return BotVerdict::error($this->name, 'recaptcha', BotErrorKind::Unavailable, 'recaptcha.unavailable');
        }

        $tokenProperties = is_array($data['tokenProperties'] ?? null) ? $data['tokenProperties'] : [];
        $riskAnalysis = is_array($data['riskAnalysis'] ?? null) ? $data['riskAnalysis'] : [];
        $assessmentId = is_string($data['name'] ?? null) ? trim($data['name']) : null;
        $hostname = is_string($tokenProperties['hostname'] ?? null) ? trim($tokenProperties['hostname']) : null;
        $createTime = is_string($tokenProperties['createTime'] ?? null) ? trim($tokenProperties['createTime']) : null;
        $actualAction = is_string($tokenProperties['action'] ?? null) ? trim($tokenProperties['action']) : null;

        $googleReasonsRaw = is_array($riskAnalysis['reasons'] ?? null) ? $riskAnalysis['reasons'] : [];
        $googleReasons = [];
        $prefixedGoogleReasons = [];
        $hasLowConfidence = false;

        foreach ($googleReasonsRaw as $reason) {
            if (! is_string($reason) || trim($reason) === '') {
                continue;
            }

            $normalized = strtoupper(trim($reason));
            $googleReasons[] = $normalized;
            $prefixedGoogleReasons[] = "recaptcha.google.{$normalized}";
            if ($normalized === 'LOW_CONFIDENCE_SCORE') {
                $hasLowConfidence = true;
            }
        }

        $meta = $this->safeEnterpriseMeta($assessmentId, $googleReasons, $createTime, $hostname, $hasLowConfidence);

        if (($tokenProperties['valid'] ?? false) !== true) {
            $invalidReason = is_string($tokenProperties['invalidReason'] ?? null)
                ? strtoupper(trim($tokenProperties['invalidReason']))
                : 'INVALID_REASON_UNSPECIFIED';

            return match ($invalidReason) {
                'EXPIRED', 'DUPE' => BotVerdict::fail($this->name, 'recaptcha', 'recaptcha.token_expired', hard: true, meta: $meta, action: $actualAction),
                'KEY_MISMATCH' => BotVerdict::error($this->name, 'recaptcha', BotErrorKind::Misconfigured, 'recaptcha.key_mismatch', meta: $meta),
                'DOMAIN_MISMATCH' => BotVerdict::fail($this->name, 'recaptcha', 'recaptcha.hostname_mismatch', hard: true, meta: $meta, action: $actualAction),
                'UNEXPECTED_ACTION' => BotVerdict::fail($this->name, 'recaptcha', 'recaptcha.action_mismatch', hard: true, meta: $meta, action: $actualAction),
                default => BotVerdict::fail($this->name, 'recaptcha', 'recaptcha.token_invalid', hard: true, meta: $meta, action: $actualAction),
            };
        }

        $expectedAction = $context->expectedAction;
        if ($expectedAction !== null && $expectedAction !== '') {
            if ($actualAction === null || $actualAction === '' || strcasecmp($actualAction, $expectedAction) !== 0) {
                return BotVerdict::fail($this->name, 'recaptcha', 'recaptcha.action_mismatch', hard: true, meta: $meta, action: $actualAction);
            }
        }

        $allowedHostnames = $this->resolveAllowedHostnames($effective);
        if ($allowedHostnames !== [] && ($hostname === null || $hostname === '' || ! in_array(strtolower($hostname), $allowedHostnames, true))) {
            return BotVerdict::fail($this->name, 'recaptcha', 'recaptcha.hostname_mismatch', hard: true, meta: $meta, action: $actualAction);
        }

        $maxAge = $this->positiveInt($effective['max_token_age_seconds'] ?? null, self::DEFAULT_MAX_TOKEN_AGE_SECONDS);
        if ($createTime === null || $createTime === '') {
            return BotVerdict::fail($this->name, 'recaptcha', 'recaptcha.challenge_ts_missing', hard: true, meta: $meta, action: $actualAction, extraReasons: $prefixedGoogleReasons);
        }

        if ($this->isTimestampStale($createTime, $maxAge)) {
            return BotVerdict::fail($this->name, 'recaptcha', 'recaptcha.token_stale', hard: false, meta: $meta, action: $actualAction, extraReasons: $prefixedGoogleReasons);
        }

        if ($keyType === 'checkbox') {
            $challengeOutcome = is_string($riskAnalysis['challenge'] ?? null)
                ? strtoupper(trim($riskAnalysis['challenge']))
                : '';
            if ($challengeOutcome === 'FAILED') {
                return BotVerdict::fail($this->name, 'recaptcha', 'recaptcha.challenge_failed', hard: true, meta: $meta, action: $actualAction, extraReasons: $prefixedGoogleReasons);
            }

            $checkboxScore = $this->optionalFloat($effective['v2_pass_score'] ?? null) ?? self::DEFAULT_V2_PASS_SCORE;

            return BotVerdict::pass(
                $this->name,
                'recaptcha',
                score: max(0.0, min(1.0, $checkboxScore)),
                reasons: $prefixedGoogleReasons,
                meta: $meta,
                action: $actualAction,
            );
        }

        $score = $this->extractScore($riskAnalysis['score'] ?? null);
        if ($score === null) {
            return BotVerdict::error($this->name, 'recaptcha', BotErrorKind::Misconfigured, 'recaptcha.key_type_mismatch', meta: $meta);
        }

        if ($hasLowConfidence && $this->isInLowConfidenceGraceWindow($effective)) {
            return BotVerdict::pass(
                $this->name,
                'recaptcha',
                score: $score,
                reasons: ['recaptcha.low_confidence', ...$prefixedGoogleReasons],
                meta: $meta,
                action: $actualAction,
            );
        }

        return $this->evaluateScore($score, $expectedAction, $effective, $meta, $actualAction, $prefixedGoogleReasons);
    }

    /**
     * @param  array<string, mixed>  $effective
     * @param  array<string, mixed>  $meta
     * @param  list<string>  $extraReasons
     */
    private function evaluateScore(
        float $score,
        ?string $expectedAction,
        array $effective,
        array $meta,
        ?string $actualAction,
        array $extraReasons = [],
    ): BotVerdict {
        $thresholds = is_array($effective['thresholds'] ?? null) ? $effective['thresholds'] : [];
        $threshold = self::DEFAULT_THRESHOLD;

        if ($expectedAction !== null && array_key_exists($expectedAction, $thresholds)) {
            $parsed = $this->optionalFloat($thresholds[$expectedAction]);
            if ($parsed !== null) {
                $threshold = max(0.0, min(1.0, $parsed));
            }
        } else {
            $parsed = $this->optionalFloat($effective['min_score'] ?? null)
                ?? $this->optionalFloat($effective['threshold'] ?? null);
            if ($parsed !== null) {
                $threshold = max(0.0, min(1.0, $parsed));
            }
        }

        $challengeThreshold = $this->optionalFloat($effective['challenge_threshold'] ?? null);

        if ($score < $threshold) {
            return BotVerdict::fail(
                $this->name,
                'recaptcha',
                'recaptcha.low_score',
                hard: false,
                score: $score,
                meta: $meta,
                action: $actualAction,
                extraReasons: $extraReasons,
            );
        }

        if ($challengeThreshold !== null && $challengeThreshold > $threshold && $score < $challengeThreshold) {
            return BotVerdict::challenge(
                $this->name,
                'recaptcha',
                score: $score,
                reason: 'recaptcha.low_score',
                meta: $meta,
                action: $actualAction,
                extraReasons: $extraReasons,
            );
        }

        return BotVerdict::pass(
            $this->name,
            'recaptcha',
            score: $score,
            reasons: $extraReasons,
            meta: $meta,
            action: $actualAction,
        );
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function assertValidConfig(array $config): void
    {
        $version = $this->resolveVersion($config['version'] ?? 'v3');
        if (! in_array($version, self::ALLOWED_VERSIONS, true)) {
            throw BotDetectionMisconfiguredException::forDetector($this->name, "unsupported reCAPTCHA version [{$version}]");
        }

        $siteKey = $this->stringValue($config['site_key'] ?? null);
        if ($siteKey === '') {
            throw BotDetectionMisconfiguredException::forDetector($this->name, 'missing site_key');
        }

        if ($version === 'enterprise') {
            $projectId = $this->stringValue($config['project_id'] ?? null);
            if ($projectId === '') {
                throw BotDetectionMisconfiguredException::forDetector($this->name, 'missing project_id');
            }

            $apiKey = $this->stringValue($config['api_key'] ?? null);
            $resolver = $this->stringValue($config['access_token_resolver'] ?? null);
            if (($apiKey === '') === ($resolver === '')) {
                throw BotDetectionMisconfiguredException::forDetector(
                    $this->name,
                    'enterprise requires exactly one of api_key or access_token_resolver',
                );
            }

            if ($resolver !== '' && (! class_exists($resolver) || ! is_a($resolver, GoogleAccessTokenResolverContract::class, true))) {
                throw BotDetectionMisconfiguredException::forDetector(
                    $this->name,
                    'access_token_resolver must implement '.GoogleAccessTokenResolverContract::class,
                );
            }

            $assessmentUrl = $this->stringValue($config['assessment_url'] ?? null, self::DEFAULT_ASSESSMENT_URL);
            if (! $this->isHttpsUrl($assessmentUrl)) {
                throw BotDetectionMisconfiguredException::forDetector($this->name, 'assessment_url must use https://');
            }

            $graceHours = $config['allow_low_confidence_grace_hours'] ?? 0;
            if (! is_int($graceHours) && ! (is_string($graceHours) && ctype_digit($graceHours))) {
                throw BotDetectionMisconfiguredException::forDetector(
                    $this->name,
                    'allow_low_confidence_grace_hours must be an integer between 0 and 48',
                );
            }

            $parsedGraceHours = (int) $graceHours;
            if ($parsedGraceHours < 0 || $parsedGraceHours > self::MAX_LOW_CONFIDENCE_GRACE_HOURS) {
                throw BotDetectionMisconfiguredException::forDetector(
                    $this->name,
                    'allow_low_confidence_grace_hours must be between 0 and 48',
                );
            }
        } else {
            $secretKey = $this->stringValue($config['secret_key'] ?? null);
            if ($secretKey === '') {
                throw BotDetectionMisconfiguredException::forDetector($this->name, 'missing secret_key');
            }

            $verifyUrl = $this->stringValue($config['verify_url'] ?? null, self::DEFAULT_VERIFY_URL);
            if (! $this->isHttpsUrl($verifyUrl)) {
                throw BotDetectionMisconfiguredException::forDetector($this->name, 'verify_url must use https://');
            }
        }

        $actions = is_array($config['actions'] ?? null) ? $config['actions'] : [];
        foreach ($actions as $action) {
            if (is_string($action) && $action !== '' && preg_match(self::ACTION_PATTERN, $action) !== 1) {
                throw BotDetectionMisconfiguredException::forDetector($this->name, 'configured action contains invalid characters');
            }
        }

        $singleAction = $this->stringValue($config['action'] ?? null);
        if ($singleAction !== '' && preg_match(self::ACTION_PATTERN, $singleAction) !== 1) {
            throw BotDetectionMisconfiguredException::forDetector($this->name, 'configured action contains invalid characters');
        }
    }

    /**
     * @param  array<string, mixed>  $effective
     */
    private function isInLowConfidenceGraceWindow(array $effective): bool
    {
        $rawHours = $effective['allow_low_confidence_grace_hours'] ?? 0;
        $hours = is_int($rawHours) ? $rawHours : (is_numeric($rawHours) ? (int) $rawHours : 0);
        if ($hours <= 0 || $hours > self::MAX_LOW_CONFIDENCE_GRACE_HOURS) {
            return false;
        }

        $rawStart = $this->stringValue($effective['low_confidence_grace_started_at'] ?? null);
        if ($rawStart === '') {
            return false;
        }

        try {
            $start = CarbonImmutable::parse($rawStart);
        } catch (Throwable) {
            return false;
        }

        $now = CarbonImmutable::now();

        return $now->greaterThanOrEqualTo($start) && $now->lessThanOrEqualTo($start->addHours($hours));
    }

    private function resolveAccessToken(string $resolverClass): string
    {
        $container = IlluminateContainer::getInstance();
        $resolver = $container->make($resolverClass);
        if (! $resolver instanceof GoogleAccessTokenResolverContract) {
            throw BotDetectionMisconfiguredException::forDetector(
                $this->name,
                'access_token_resolver must implement '.GoogleAccessTokenResolverContract::class,
            );
        }

        $token = trim($resolver->token());
        if ($token === '') {
            throw BotDetectionMisconfiguredException::forDetector($this->name, 'access_token_resolver returned an empty token');
        }

        return $token;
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
                        'driver' => 'recaptcha',
                        'host' => $appHost,
                    ]);
                }
            } catch (Throwable) {
                // Logging failure must never break detector resolution.
            }
        }
    }

    private function logOverQuotaOncePerHour(): void
    {
        $container = IlluminateContainer::getInstance();
        try {
            if ($container->bound('cache')) {
                /** @var CacheRepository $cache */
                $cache = $container->make('cache')->store();
                if (! $cache->add("fb:bot:quota_warn:{$this->name}", 1, 3600)) {
                    return;
                }
            }

            if ($container->bound('log')) {
                Log::warning('reCAPTCHA provider reported over-quota condition; ignoring static score.', [
                    'detector' => $this->name,
                    'driver' => 'recaptcha',
                ]);
            }
        } catch (Throwable) {
            // Never break verification for telemetry/logging issues.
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
     * @param  array<string, mixed>  $effective
     * @return array<string, string>
     */
    private function resolveActionsMap(array $effective, ?string $expectedAction): array
    {
        $actions = [];
        $rawActions = $effective['actions'] ?? null;
        if (is_array($rawActions)) {
            foreach ($rawActions as $endpoint => $action) {
                if (is_string($endpoint) && is_string($action) && trim($action) !== '') {
                    $actions[$endpoint] = trim($action);
                }
            }
        }

        if ($expectedAction !== null && $expectedAction !== '' && ! array_key_exists('submit', $actions)) {
            $actions['submit'] = $expectedAction;
        }

        return $actions;
    }

    /**
     * @return array<string, mixed>
     */
    private function safeClassicMeta(?string $challengeTs, ?string $hostname, ?string $action): array
    {
        $meta = [];
        if ($challengeTs !== null && $challengeTs !== '') {
            $meta['challenge_ts'] = $challengeTs;
        }
        if ($hostname !== null && $hostname !== '') {
            $meta['hostname'] = $hostname;
        }
        if ($action !== null && $action !== '') {
            $meta['action'] = $action;
        }

        return $meta;
    }

    /**
     * @param  list<string>  $reasons
     * @return array<string, mixed>
     */
    private function safeEnterpriseMeta(
        ?string $assessmentId,
        array $reasons,
        ?string $createTime,
        ?string $hostname,
        bool $lowConfidence,
    ): array {
        $meta = [];
        if ($assessmentId !== null && $assessmentId !== '') {
            $meta['assessment'] = $assessmentId;
        }
        if ($reasons !== []) {
            $meta['reasons'] = $reasons;
        }
        if ($createTime !== null && $createTime !== '') {
            $meta['createTime'] = $createTime;
        }
        if ($hostname !== null && $hostname !== '') {
            $meta['hostname'] = $hostname;
        }
        if ($lowConfidence) {
            $meta['low_confidence'] = true;
        }

        return $meta;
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

    private function extractScore(mixed $raw): ?float
    {
        if (! is_int($raw) && ! is_float($raw)) {
            return null;
        }

        $float = (float) $raw;
        if (! is_finite($float)) {
            return null;
        }

        return max(0.0, min(1.0, $float));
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

    private function resolveVersion(mixed $raw): string
    {
        return is_string($raw) && trim($raw) !== '' ? strtolower(trim($raw)) : 'v3';
    }

    private function resolveEnterpriseKeyType(mixed $raw): string
    {
        return is_string($raw) && strtolower(trim($raw)) === 'checkbox' ? 'checkbox' : 'score';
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

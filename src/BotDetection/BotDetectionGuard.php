<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Contracts\ChallengeableBotDetectorContract;
use Eidos\Forms\Drivers\BotDetection\BotDetectionManager;
use Eidos\Forms\Events\BotChallengeIssued;
use Eidos\Forms\Events\BotDetected;
use Eidos\Forms\Events\BotDetectionDegraded;
use Eidos\Forms\Events\BotVerdictRecorded;
use Eidos\Forms\Exceptions\BotClearanceRequiredException;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\KeyDerivation;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JsonException;
use Throwable;

final class BotDetectionGuard
{
    public const RESERVED_INPUT_KEY = '_fb_bot';

    public const CLEARANCE_HEADER = BotClearanceToken::HEADER;

    private readonly Container $container;

    private readonly BotStatsRecorder $statsRecorder;

    /** @var (Closure(string, string, string): (BotDetectionStack|null))|null */
    private ?Closure $stackResolver = null;

    public function __construct(
        private readonly BotDetectionManager $manager,
        ?BotStatsRecorder $statsRecorder = null,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->statsRecorder = $statsRecorder ?? new BotStatsRecorder($this->container);
    }

    /**
     * @param  Closure(string, string, string): (BotDetectionStack|null)  $resolver
     */
    public function setStackResolver(Closure $resolver): void
    {
        $this->stackResolver = $resolver;
    }

    public function resolveStackForForm(string $formClass, string $formKey, string $endpoint): ?BotDetectionStack
    {
        if ($this->stackResolver !== null) {
            return ($this->stackResolver)($formClass, $formKey, $endpoint);
        }

        if ($this->isGloballyEnabled() && $this->configRepository()?->get('form-builder.bot_detection.apply_by_default', false) === true) {
            return BotDetectionStack::make();
        }

        return null;
    }

    public function resolveStackForConfig(FormConfig $config): ?BotDetectionStack
    {
        if ($config->isBotDetectionDisabled() || ! $this->isGloballyEnabled()) {
            return null;
        }

        $stack = $config->getBotDetectionStack();
        if ($stack !== null) {
            return $stack;
        }

        if ($this->configRepository()?->get('form-builder.bot_detection.apply_by_default', false) === true) {
            return BotDetectionStack::make();
        }

        return null;
    }

    public function isGloballyEnabled(): bool
    {
        return $this->configRepository()?->get('form-builder.bot_detection.enabled', true) === true;
    }

    public function manager(): BotDetectionManager
    {
        return $this->manager;
    }

    /**
     * @throws BotClearanceRequiredException
     */
    public function verify(
        Request $request,
        BotDetectionStack $stack,
        string $formKey,
        string $formClass,
        string $endpoint,
        ?string $contextFingerprint,
        int|string|null $tenantId = null,
        ?Authenticatable $user = null,
        bool $offlineReplay = false,
        ?int $contextTtlSeconds = null,
        ?string $clearanceHeader = null,
        bool $isPrecognition = false,
    ): BotDetectionResult {
        if ($isPrecognition) {
            return BotDetectionResult::skipped($endpoint, 'precognition');
        }

        if (! $this->isGloballyEnabled()) {
            return BotDetectionResult::disabled($endpoint);
        }

        $resolved = $this->manager->stack($stack, $endpoint);
        if (! $resolved->isEnabled()) {
            return BotDetectionResult::skipped($endpoint, 'mode_off', $resolved->strategy);
        }

        $context = new BotDetectionContext(
            formKey: $formKey,
            formClass: $formClass,
            endpoint: $endpoint,
            expectedAction: null,
            tenantId: $tenantId,
            user: $user,
            request: $request,
            contextFingerprint: $contextFingerprint,
            offlineReplay: $offlineReplay,
            contextTtlSeconds: $contextTtlSeconds,
        );

        $skipReason = $this->manager->evaluateSkipRules($resolved, $context);
        if ($skipReason !== null) {
            return BotDetectionResult::skipped($endpoint, $skipReason, $resolved->strategy);
        }

        $extracted = self::extractRawPayload($request);
        self::stripReservedInput($request);

        if ($resolved->mode === BotProtectionMode::Clearance && (! $extracted['present'] || $extracted['value'] === null)) {
            $token = $clearanceHeader ?? $request->header(self::CLEARANCE_HEADER);
            BotClearanceToken::verify(
                token: is_string($token) ? $token : '',
                expectedFormKey: $formKey,
                expectedTenantId: $tenantId,
                expectedContextFingerprint: $contextFingerprint ?? '',
                endpoint: $endpoint,
            );

            return BotDetectionResult::skipped($endpoint, 'clearance', $resolved->strategy);
        }

        $rawPayload = $extracted['present'] ? $extracted['value'] : null;
        $result = $this->manager->evaluate($resolved, $context, $rawPayload);
        $this->dispatchTelemetry($result, $resolved, $context);

        return $result;
    }

    /**
     * @return array{clearance: string, expiresAt: string, scopes: list<string>}
     */
    public function issueClearance(
        BotDetectionResult $result,
        ResolvedBotStack $stack,
        string $formKey,
        int|string|null $tenantId,
        string $contextFingerprint,
    ): array {
        $issued = BotClearanceToken::issue(
            formKey: $formKey,
            tenantId: $tenantId,
            contextFingerprint: $contextFingerprint,
            scopes: $stack->clearanceScopes(),
            ttlSeconds: $stack->clearanceTtlSeconds,
            aggregateScore: $result->summaryScore(),
        );

        return [
            'clearance' => $issued['token'],
            'expiresAt' => $issued['expiresAt']->toIso8601String(),
            'scopes' => $issued['scopes'],
        ];
    }

    /**
     * Emit the public, secret-free client schema descriptor for botDetection (or null when inactive/skipped).
     *
     * @return array<string, mixed>|null
     */
    public function serializeClientConfig(
        BotDetectionStack $stack,
        BotDetectionContext $context,
        ?string $verifyEndpoint = null,
    ): ?array {
        if (! $this->isGloballyEnabled()) {
            return null;
        }

        $resolved = $this->manager->stack($stack, $context->endpoint);
        if (! $resolved->isEnabled()) {
            return null;
        }

        if ($this->manager->evaluateSkipRules($resolved, $context) !== null) {
            return null;
        }

        $descriptors = [];
        $hasHiddenRecaptchaBadge = false;
        $hasDisclosureAlwaysRecaptcha = false;
        $primaryRemoteProvider = null;

        foreach ($resolved->detectors as $entry) {
            $detector = $this->manager->detector($entry['name']);
            $descriptor = $detector->clientDescriptor($context->withDetector($entry['expectedAction'], $entry['config']));
            if ($descriptor === null) {
                continue;
            }

            $descriptors[] = $descriptor->toArray();

            if ($descriptor->driver === 'recaptcha') {
                $render = is_array($descriptor->props['render'] ?? null) ? $descriptor->props['render'] : [];
                if (($render['badge'] ?? null) === 'hidden') {
                    $hasHiddenRecaptchaBadge = true;
                }
                if (($entry['config']['disclosure'] ?? 'auto') === 'always') {
                    $hasDisclosureAlwaysRecaptcha = true;
                }
            }

            if ($primaryRemoteProvider === null && ! $detector->isLocal()) {
                $primaryRemoteProvider = $descriptor->driver;
            }
        }

        if ($descriptors === []) {
            return null;
        }

        $stepUpDescriptor = null;
        if ($resolved->stepUpDetector !== null) {
            $stepUpDetector = $this->manager->detector($resolved->stepUpDetector);
            if ($stepUpDetector instanceof ChallengeableBotDetectorContract) {
                $rawStepUpConfig = $this->configRepository()?->get("form-builder.bot_detection.detectors.{$resolved->stepUpDetector}", []);
                /** @var array<string, mixed> $stepUpConfig */
                $stepUpConfig = is_array($rawStepUpConfig) ? $rawStepUpConfig : [];
                $stepUpActions = is_array($stepUpConfig['actions'] ?? null) ? $stepUpConfig['actions'] : [];
                $expectedAction = is_string($stepUpActions[$context->endpoint] ?? null) && trim($stepUpActions[$context->endpoint]) !== ''
                    ? trim($stepUpActions[$context->endpoint])
                    : null;
                $descriptor = $stepUpDetector->challengeDescriptor($context->withDetector($expectedAction, $stepUpConfig));
                $stepUpDescriptor = [
                    ...$descriptor->toArray(),
                    'autoResubmit' => $resolved->autoResubmit,
                ];
                if ($primaryRemoteProvider === null && ! $stepUpDetector->isLocal()) {
                    $primaryRemoteProvider = $descriptor->driver;
                }
            }
        }

        $clientConfig = $this->configRepository()?->get('form-builder.bot_detection.client', []);
        $clientSettings = is_array($clientConfig) ? $clientConfig : [];
        $load = is_string($clientSettings['load'] ?? null) && in_array($clientSettings['load'], ['eager', 'interaction', 'submit'], true)
            ? $clientSettings['load']
            : 'interaction';
        $clientTimeoutMs = is_numeric($clientSettings['timeout_ms'] ?? null) && (int) $clientSettings['timeout_ms'] > 0
            ? (int) $clientSettings['timeout_ms']
            : 8000;

        $disclosure = null;
        if ($hasHiddenRecaptchaBadge || $hasDisclosureAlwaysRecaptcha) {
            $disclosure = [
                'key' => 'form-builder::form-builder.bot_detection.disclosure.recaptcha',
                'text' => 'This site is protected by reCAPTCHA and the Google Privacy Policy and Terms of Service apply.',
                'links' => [
                    ['label' => 'Privacy Policy', 'url' => 'https://policies.google.com/privacy'],
                    ['label' => 'Terms of Service', 'url' => 'https://policies.google.com/terms'],
                ],
            ];
        }

        $consent = null;
        $rawConsent = $this->configRepository()?->get('form-builder.bot_detection.consent', []);
        $consentSettings = is_array($rawConsent) ? $rawConsent : [];
        if (($consentSettings['required'] ?? false) === true && $primaryRemoteProvider !== null) {
            $category = is_string($consentSettings['category'] ?? null) && trim($consentSettings['category']) !== ''
                ? trim($consentSettings['category'])
                : 'functional';
            $consent = [
                'required' => true,
                'category' => $category,
                'provider' => $primaryRemoteProvider,
            ];
        }

        $endpointsMap = [];
        foreach ($resolved->endpoints as $endpointName => $mode) {
            $endpointsMap[$endpointName] = $mode->value;
        }

        return [
            'version' => 1,
            'endpoints' => $endpointsMap,
            'verifyEndpoint' => $verifyEndpoint,
            'load' => $load,
            'clientTimeoutMs' => $clientTimeoutMs,
            'detectors' => $descriptors,
            'stepUp' => $stepUpDescriptor,
            'disclosure' => $disclosure,
            'consent' => $consent,
        ];
    }

    public function dispatchTelemetry(
        BotDetectionResult $result,
        ResolvedBotStack $stack,
        BotDetectionContext $context,
    ): void {
        if ($result->skipped) {
            return;
        }

        $occurredAt = CarbonImmutable::now('UTC');
        $ipHash = self::hashIp($context->request->ip());
        $recordedDecision = $result->effectiveRecordedDecision();
        $userId = $context->user?->getAuthIdentifier();
        $normalizedUserId = (is_int($userId) || is_string($userId)) ? $userId : null;
        $events = $this->eventDispatcher();

        foreach ($result->verdicts as $verdict) {
            if ($verdict->outcome === BotOutcome::Error && $verdict->error !== null) {
                $events?->dispatch(new BotDetectionDegraded(
                    formKey: $context->formKey,
                    tenantId: $context->tenantId,
                    detector: $verdict->detector,
                    kind: $verdict->error,
                    appliedMode: $stack->failMode,
                    occurredAt: $occurredAt,
                ));

                if ($verdict->error !== BotErrorKind::CircuitOpen && ($verdict->meta['circuit_opened'] ?? false) === true) {
                    $events?->dispatch(new BotDetectionDegraded(
                        formKey: $context->formKey,
                        tenantId: $context->tenantId,
                        detector: $verdict->detector,
                        kind: BotErrorKind::CircuitOpen,
                        appliedMode: $stack->failMode,
                        occurredAt: $occurredAt,
                    ));
                }
            }
        }

        $events?->dispatch(new BotVerdictRecorded(
            formKey: $context->formKey,
            formClass: $context->formClass,
            tenantId: $context->tenantId,
            endpoint: $result->endpoint,
            decision: $recordedDecision,
            strategy: $result->strategy,
            score: $result->summaryScore(),
            detectors: $result->detectorNames(),
            primaryReason: $result->primaryReason(),
            flagged: $result->flagged,
            degraded: $result->degraded,
            observed: $result->observed,
            steppedUp: $result->steppedUp,
            ipHash: $ipHash,
            occurredAt: $occurredAt,
        ));

        if ($recordedDecision === BotDecision::Block || $result->flagged) {
            $events?->dispatch(new BotDetected(
                formKey: $context->formKey,
                formClass: $context->formClass,
                tenantId: $context->tenantId,
                endpoint: $result->endpoint,
                result: $result,
                userId: $normalizedUserId,
                ipHash: $ipHash,
                occurredAt: $occurredAt,
            ));
        }

        if ($recordedDecision === BotDecision::Challenge) {
            $attempt = $this->readCurrentStepUpAttempt($context->contextFingerprint);
            $events?->dispatch(new BotChallengeIssued(
                formKey: $context->formKey,
                formClass: $context->formClass,
                tenantId: $context->tenantId,
                endpoint: $result->endpoint,
                result: $result,
                userId: $normalizedUserId,
                ipHash: $ipHash,
                occurredAt: $occurredAt,
                stepUpDetector: $stack->stepUpDetector ?? '',
                attempt: $attempt,
            ));
        }

        if ($recordedDecision !== BotDecision::Allow || $result->degraded) {
            $this->logVerdict($result, $context, $recordedDecision, $ipHash);
        }

        $this->statsRecorder->record($result, $context, $occurredAt);
    }

    /**
     * @return array{present: bool, value: mixed}
     */
    public static function extractRawPayload(Request $request): array
    {
        if ($request->isJson()) {
            $jsonData = $request->json()->all();
            if (array_key_exists(self::RESERVED_INPUT_KEY, $jsonData)) {
                return ['present' => true, 'value' => $jsonData[self::RESERVED_INPUT_KEY]];
            }
        }

        $requestData = $request->request->all();
        if (! array_key_exists(self::RESERVED_INPUT_KEY, $requestData)) {
            return ['present' => false, 'value' => null];
        }

        $raw = $requestData[self::RESERVED_INPUT_KEY];
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return ['present' => true, 'value' => null];
            }

            try {
                return [
                    'present' => true,
                    'value' => json_decode($trimmed, true, 16, JSON_THROW_ON_ERROR),
                ];
            } catch (JsonException) {
                return ['present' => true, 'value' => false];
            }
        }

        return ['present' => true, 'value' => $raw];
    }

    public static function stripReservedInput(Request $request): void
    {
        $request->request->remove(self::RESERVED_INPUT_KEY);

        if ($request->isJson()) {
            $request->json()->remove(self::RESERVED_INPUT_KEY);
        }
    }

    /**
     * Derive a 32-char HKDF-SHA256 HMAC of the client IP (never raw IP, never raw APP_KEY).
     */
    public static function hashIp(?string $ip): string
    {
        if ($ip === null || trim($ip) === '') {
            return '';
        }

        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_IP_HASH);

        return substr(hash_hmac('sha256', trim($ip), $key), 0, 32);
    }

    public static function errorCodeFor(BotDetectionResult $result): FormErrorCode
    {
        if ($result->decision === BotDecision::Challenge) {
            return FormErrorCode::BotChallengeRequired;
        }

        foreach ($result->verdicts as $verdict) {
            if ($verdict->isClientError()) {
                return FormErrorCode::BotUnavailableClient;
            }
        }

        foreach ($result->verdicts as $verdict) {
            if (
                $verdict->outcome === BotOutcome::Error
                && in_array($verdict->error, [BotErrorKind::Unavailable, BotErrorKind::CircuitOpen, BotErrorKind::OverQuota], true)
            ) {
                return FormErrorCode::BotUnavailable;
            }
        }

        return FormErrorCode::BotCheckFailed;
    }

    /**
     * @return array<string, mixed>
     */
    public static function errorDetailsFor(BotDetectionResult $result, ?ResolvedBotStack $stack = null, ?int $retryAfter = null): array
    {
        $primary = $result->primaryReason();
        $code = self::errorCodeFor($result);

        $clientPrefixPos = $primary !== null ? strpos($primary, '.client_') : false;

        $reason = match (true) {
            $primary === 'core.payload_missing' => 'token_required',
            $primary !== null && str_ends_with($primary, '.token_expired') => 'token_expired',
            $primary !== null && $clientPrefixPos !== false => substr($primary, $clientPrefixPos + 8),
            $code === FormErrorCode::BotUnavailable && $primary !== null && str_ends_with($primary, '.circuit_open') => 'circuit_open',
            $code === FormErrorCode::BotUnavailable && $primary !== null && str_ends_with($primary, '.over_quota') => 'over_quota',
            $code === FormErrorCode::BotUnavailable => 'unavailable',
            default => $primary ?? 'blocked',
        };

        $details = [
            'decision' => $result->decision->value,
            'reason' => $reason,
        ];

        if ($code === FormErrorCode::BotChallengeRequired && $stack?->stepUpDetector !== null) {
            $details['stepUp'] = $stack->stepUpDetector;
        }

        if ($code === FormErrorCode::BotUnavailable && $retryAfter !== null) {
            $details['retryAfter'] = max(1, $retryAfter);
        }

        return $details;
    }

    public static function localizedMessageFor(FormErrorCode $code, ?string $reason = null): string
    {
        $key = match ($code) {
            FormErrorCode::BotChallengeRequired => 'form-builder::form-builder.bot_detection.challenge_required',
            FormErrorCode::BotUnavailable => 'form-builder::form-builder.bot_detection.unavailable',
            FormErrorCode::BotUnavailableClient => 'form-builder::form-builder.bot_detection.unavailable_client',
            FormErrorCode::BotCheckFailed => match ($reason) {
                'token_required' => 'form-builder::form-builder.bot_detection.token_required',
                'token_expired' => 'form-builder::form-builder.bot_detection.expired',
                default => 'form-builder::form-builder.bot_detection.blocked',
            },
            default => 'form-builder::form-builder.bot_detection.blocked',
        };

        $fallback = match ($code) {
            FormErrorCode::BotChallengeRequired => 'Please confirm you\'re human to continue.',
            FormErrorCode::BotUnavailable => 'Verification is temporarily unavailable. Please try again in a few minutes.',
            FormErrorCode::BotUnavailableClient => 'Verification could not load. Please disable content blockers for this site or try another browser.',
            FormErrorCode::BotCheckFailed => match ($reason) {
                'token_required' => 'Verification is required. Please try submitting again.',
                'token_expired' => 'Verification expired. Please complete it again.',
                default => 'We could not verify your submission. Please try again later.',
            },
            default => 'We could not verify your submission. Please try again later.',
        };

        $translated = trans($key);

        return is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : $fallback;
    }

    private function logVerdict(
        BotDetectionResult $result,
        BotDetectionContext $context,
        BotDecision $recordedDecision,
        string $ipHash,
    ): void {
        try {
            if (! $this->container->bound('log')) {
                return;
            }

            $channel = $this->configRepository()?->get('form-builder.bot_detection.telemetry.log_channel');
            $logContext = [
                'form_key' => $context->formKey,
                'endpoint' => $result->endpoint,
                'decision' => $recordedDecision->value,
                'primary_reason' => $result->primaryReason(),
                'score' => $result->summaryScore(),
                'detectors' => $result->detectorNames(),
                'latency_ms' => $result->totalLatencyMs(),
                'observed' => $result->observed,
                'degraded' => $result->degraded,
                'ip_hash' => $ipHash,
                'tenant_id' => $context->tenantId,
            ];

            $hasMisconfigured = false;
            $hasError = false;
            foreach ($result->verdicts as $verdict) {
                if ($verdict->outcome === BotOutcome::Error) {
                    $hasError = true;
                    if ($verdict->error === BotErrorKind::Misconfigured) {
                        $hasMisconfigured = true;
                    }
                }
            }

            $logger = is_string($channel) && trim($channel) !== ''
                ? Log::channel(trim($channel))
                : null;

            if ($hasMisconfigured) {
                if ($logger !== null) {
                    $logger->error('Bot detection verdict recorded.', $logContext);
                } else {
                    Log::error('Bot detection verdict recorded.', $logContext);
                }
            } elseif ($hasError || $result->degraded) {
                if ($logger !== null) {
                    $logger->warning('Bot detection verdict recorded.', $logContext);
                } else {
                    Log::warning('Bot detection verdict recorded.', $logContext);
                }
            } else {
                if ($logger !== null) {
                    $logger->info('Bot detection verdict recorded.', $logContext);
                } else {
                    Log::info('Bot detection verdict recorded.', $logContext);
                }
            }
        } catch (Throwable) {
            // Logging failures must never break bot detection flow.
        }
    }

    private function readCurrentStepUpAttempt(?string $contextFingerprint): int
    {
        if ($contextFingerprint === null || $contextFingerprint === '') {
            return 1;
        }

        try {
            if (! $this->container->bound('cache')) {
                return 1;
            }

            /** @var CacheRepository $cache */
            $cache = $this->container->make('cache')->store();
            $raw = $cache->get("fb:bot:stepup:{$contextFingerprint}", 1);

            return is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;
        } catch (Throwable) {
            return 1;
        }
    }

    private function eventDispatcher(): ?EventDispatcher
    {
        if (! $this->container->bound(EventDispatcher::class)) {
            return null;
        }

        return $this->container->make(EventDispatcher::class);
    }

    private function configRepository(): ?ConfigRepository
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        return $this->container->make('config');
    }
}

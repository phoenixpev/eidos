<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\BotDetection;

use Closure;
use Eidos\Forms\BotDetection\BotCircuitBreaker;
use Eidos\Forms\BotDetection\BotClientDescriptor;
use Eidos\Forms\BotDetection\BotDecision;
use Eidos\Forms\BotDetection\BotDetectionContext;
use Eidos\Forms\BotDetection\BotDetectionResult;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\BotDetection\BotErrorKind;
use Eidos\Forms\BotDetection\BotFailMode;
use Eidos\Forms\BotDetection\BotLowScorePolicy;
use Eidos\Forms\BotDetection\BotOutcome;
use Eidos\Forms\BotDetection\BotProtectionMode;
use Eidos\Forms\BotDetection\BotSkip;
use Eidos\Forms\BotDetection\BotStrategy;
use Eidos\Forms\BotDetection\BotVerdict;
use Eidos\Forms\BotDetection\BotVerificationRequest;
use Eidos\Forms\BotDetection\ResolvedBotStack;
use Eidos\Forms\Contracts\BotDetectorContract;
use Eidos\Forms\Contracts\BotSkipRuleContract;
use Eidos\Forms\Exceptions\BotDetectionMisconfiguredException;
use Eidos\Forms\Exceptions\BotDetectorNotConfiguredException;
use Eidos\Forms\Support\KeyDerivation;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Manager;
use LogicException;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

final class BotDetectionManager extends Manager
{
    /** @var array<string, string> */
    public const DEFAULT_ENDPOINTS = [
        'submit' => 'token',
        'verify' => 'token',
        'drafts' => 'clearance',
        'autosave' => 'clearance',
        'uploads' => 'clearance',
        'options' => 'off',
        'submission_lookup' => 'token',
        'guest_resume' => 'token',
        'otp_send' => 'token',
        'access_unlock' => 'token',
        'invitation_resend' => 'token',
        'address' => 'clearance',
        'payments' => 'token',
        'capacity_hold' => 'clearance',
        'quiz_attempt' => 'token',
    ];

    /** @var array<string, string> */
    public const DEFAULT_ACTIONS = [
        'submit' => 'submit',
        'verify' => 'form_interact',
        'drafts' => 'save_draft',
        'autosave' => 'autosave',
        'uploads' => 'upload',
        'options' => 'search',
        'submission_lookup' => 'lookup',
        'guest_resume' => 'resume',
        'otp_send' => 'otp_send',
        'access_unlock' => 'unlock',
        'invitation_resend' => 'invitation_resend',
        'address' => 'address',
        'payments' => 'payments',
        'capacity_hold' => 'capacity_hold',
        'quiz_attempt' => 'quiz_attempt',
    ];

    /** @var array<string, BotDetectorContract> */
    private array $detectorCache = [];

    private ?FakeDetector $fakeInstance = null;

    private bool $faking = false;

    private readonly BotCircuitBreaker $circuitBreaker;

    public function __construct(Container $container, ?BotCircuitBreaker $circuitBreaker = null)
    {
        parent::__construct($container);
        $this->circuitBreaker = $circuitBreaker ?? new BotCircuitBreaker($container);
    }

    public function getDefaultDriver(): string
    {
        $defaults = $this->defaultDetectors();

        return $defaults[0] ?? 'honeypot';
    }

    /**
     * @return list<string>
     */
    public function defaultDetectors(): array
    {
        $raw = $this->config->get('form-builder.bot_detection.default', 'honeypot');
        if (is_array($raw)) {
            $list = [];
            foreach ($raw as $entry) {
                if (is_string($entry) && trim($entry) !== '') {
                    $list[] = trim($entry);
                }
            }

            return $list !== [] ? $list : ['honeypot'];
        }

        if (! is_string($raw) || trim($raw) === '') {
            return ['honeypot'];
        }

        $parts = array_values(array_filter(
            array_map(static fn (string $part): string => trim($part), explode(',', $raw)),
            static fn (string $part): bool => $part !== '',
        ));

        return $parts !== [] ? $parts : ['honeypot'];
    }

    /**
     * @param  string|null  $driver
     */
    public function driver($driver = null): BotDetectorContract
    {
        return $this->detector($driver ?? $this->getDefaultDriver());
    }

    public function detector(string $name): BotDetectorContract
    {
        $detectorName = trim($name);
        if ($detectorName === '') {
            throw BotDetectorNotConfiguredException::forDetector($name);
        }

        if ($this->faking && $this->fakeInstance !== null) {
            return $this->fakeInstance->forDetector($detectorName);
        }

        if (isset($this->detectorCache[$detectorName])) {
            return $this->detectorCache[$detectorName];
        }

        $rawConfig = $this->config->get("form-builder.bot_detection.detectors.{$detectorName}");
        if (! is_array($rawConfig)) {
            throw BotDetectorNotConfiguredException::forDetector($detectorName);
        }

        $driverName = $rawConfig['driver'] ?? null;
        if (! is_string($driverName) || trim($driverName) === '') {
            throw BotDetectorNotConfiguredException::forDetector($detectorName);
        }

        $normalizedDriver = trim($driverName);
        /** @var array<string, mixed> $detectorConfig */
        $detectorConfig = $rawConfig;
        $detector = $this->resolveDetectorInstance($normalizedDriver, $detectorConfig, $detectorName);
        $this->detectorCache[$detectorName] = $detector;

        return $detector;
    }

    /**
     * Resolve a BotDetectionStack against global config and endpoint-scoped overrides.
     */
    public function stack(BotDetectionStack $stack, string $endpoint): ResolvedBotStack
    {
        $scoped = $stack->applyEndpointOverrides($endpoint);
        $endpoints = $this->resolveEndpointsMap($scoped);
        $mode = $endpoint === 'verify'
            ? BotProtectionMode::Token
            : ($endpoints[$endpoint] ?? BotProtectionMode::Token);

        $rawStrategy = $this->config->get('form-builder.bot_detection.strategy', BotStrategy::AnyFails->value);
        $strategy = $scoped->getStrategy()
            ?? (is_string($rawStrategy) ? (BotStrategy::tryFrom(strtolower(trim($rawStrategy))) ?? BotStrategy::AnyFails) : BotStrategy::AnyFails);

        $scoreWeighted = $this->readArrayConfig('form-builder.bot_detection.score_weighted');
        $blockBelow = $scoped->getBlockBelow() ?? $this->readFloat($scoreWeighted['block_below'] ?? null, 0.3);
        $challengeBelow = $scoped->getChallengeBelow() ?? $this->readFloat($scoreWeighted['challenge_below'] ?? null, 0.5);

        $rawLowScore = $this->config->get('form-builder.bot_detection.on_low_score', BotLowScorePolicy::Block->value);
        $onLowScore = $scoped->getOnLowScore()
            ?? (is_string($rawLowScore) ? (BotLowScorePolicy::tryFrom(strtolower(trim($rawLowScore))) ?? BotLowScorePolicy::Block) : BotLowScorePolicy::Block);

        // Gate Zero #4: default fail_mode is strictly Closed.
        $rawFailMode = $this->config->get('form-builder.bot_detection.fail_mode', BotFailMode::Closed->value);
        $failMode = $scoped->getFailMode()
            ?? (is_string($rawFailMode) ? (BotFailMode::tryFrom(strtolower(trim($rawFailMode))) ?? BotFailMode::Closed) : BotFailMode::Closed);

        $globalStepUp = $this->config->get('form-builder.bot_detection.step_up');
        $stepUpDetector = $scoped->hasExplicitStepUp()
            ? $scoped->getStepUpDetector()
            : (is_string($globalStepUp) && trim($globalStepUp) !== '' ? trim($globalStepUp) : null);

        $stepUpMaxAttempts = $scoped->getStepUpMaxAttempts()
            ?? $this->positiveInt($this->config->get('form-builder.bot_detection.step_up_max_attempts', 3), 3);

        $autoResubmit = $this->config->get('form-builder.bot_detection.step_up_auto_resubmit', true) !== false;

        $observeOnly = $scoped->getObserveOnly()
            ?? ($this->config->get('form-builder.bot_detection.observe_only', false) === true);

        $skipConfig = $this->readArrayConfig('form-builder.bot_detection.skip');
        $skipAuthenticated = ($skipConfig['authenticated'] ?? false) === true;
        $skipAbilities = $this->stringList($skipConfig['abilities'] ?? []);
        $skipTrustedIps = $this->stringList($skipConfig['trusted_ips'] ?? []);
        $skipRules = [...$this->instantiateGlobalSkipRules($skipConfig['rules'] ?? []), ...$scoped->getSkipRules()];

        $escalation = $this->readArrayConfig('form-builder.bot_detection.escalation');
        $escalationEnabled = ($escalation['enabled'] ?? false) === true;
        $escalationMaxBlocks = $this->positiveInt($escalation['max_blocks'] ?? null, 5);
        $escalationDecaySeconds = $this->positiveInt($escalation['decay_seconds'] ?? null, 600);
        $rawEscalationThen = $escalation['then'] ?? 'challenge';
        $escalationThen = $rawEscalationThen === 'block' ? 'block' : 'challenge';

        $payloadConfig = $this->readArrayConfig('form-builder.bot_detection.payload');
        $maxPayloadBytes = $this->positiveInt($payloadConfig['max_bytes'] ?? null, 8192);
        $maxTokenLength = $this->positiveInt($payloadConfig['max_token_length'] ?? null, 4096);

        $clearanceConfig = $this->readArrayConfig('form-builder.bot_detection.clearance');
        $clearanceTtlSeconds = $this->positiveInt($clearanceConfig['ttl_seconds'] ?? null, 900);

        $rawDetectors = $scoped->getDetectors();
        if (! $scoped->hasExplicitDetectors()) {
            $removed = $scoped->getRemovedDetectors();
            foreach ($this->defaultDetectors() as $defaultName) {
                if (in_array($defaultName, $removed, true)) {
                    continue;
                }

                $rawDetectors[$defaultName] = [
                    'weight' => 1.0,
                    'action' => null,
                    'actions' => [],
                    'config' => [],
                ];
            }
        }

        $resolvedDetectors = [];
        foreach ($rawDetectors as $detectorName => $entry) {
            $globalDetectorConfig = $this->config->get("form-builder.bot_detection.detectors.{$detectorName}");
            if (is_array($globalDetectorConfig)) {
                $rawDriver = $globalDetectorConfig['driver'] ?? null;
                if (! is_string($rawDriver) || trim($rawDriver) === '') {
                    throw BotDetectorNotConfiguredException::forDetector($detectorName);
                }

                $driverName = trim($rawDriver);
                /** @var array<string, mixed> $baseConfig */
                $baseConfig = $globalDetectorConfig;
            } elseif ($this->faking) {
                $driverName = 'fake';
                $baseConfig = ['driver' => 'fake'];
            } else {
                throw BotDetectorNotConfiguredException::forDetector($detectorName);
            }

            $mergedConfig = [...$baseConfig, ...$entry['config']];
            // Let explicit legacy stack overrides replace inherited canonical config keys.
            $legacyAliases = match ($driverName) {
                'recaptcha' => [
                    'threshold' => 'min_score',
                    'timeout_ms' => 'timeout_seconds',
                    'connect_timeout_ms' => 'connect_timeout_seconds',
                ],
                'hcaptcha' => [
                    'threshold' => 'min_score',
                    'risk_threshold' => 'min_score',
                    'timeout_ms' => 'timeout_seconds',
                    'connect_timeout_ms' => 'connect_timeout_seconds',
                ],
                'turnstile' => [
                    'timeout_ms' => 'timeout_seconds',
                    'connect_timeout_ms' => 'connect_timeout_seconds',
                ],
                'honeypot' => [
                    'min_seconds' => 'min_fill_seconds',
                    'max_seconds' => 'max_age_seconds',
                ],
                default => [],
            };
            foreach ($legacyAliases as $legacyKey => $canonicalKey) {
                if (array_key_exists($legacyKey, $entry['config']) && ! array_key_exists($canonicalKey, $entry['config'])) {
                    unset($mergedConfig[$canonicalKey]);
                }
            }
            $globalActions = is_array($baseConfig['actions'] ?? null) ? $baseConfig['actions'] : [];
            $actions = [];
            foreach ($globalActions as $actionEndpoint => $actionValue) {
                if (is_string($actionEndpoint) && is_string($actionValue) && trim($actionValue) !== '') {
                    $actions[$actionEndpoint] = trim($actionValue);
                }
            }
            foreach ($entry['actions'] as $actionEndpoint => $actionValue) {
                $actions[$actionEndpoint] = $actionValue;
            }
            if ($entry['action'] !== null) {
                $actions['submit'] = $entry['action'];
            }

            $expectedAction = $entry['actions'][$endpoint]
                ?? ($endpoint === 'submit' ? $entry['action'] : null)
                ?? ($actions[$endpoint] ?? null)
                ?? (self::DEFAULT_ACTIONS[$endpoint] ?? null);

            if ($actions !== []) {
                $mergedConfig['actions'] = $actions;
            }

            $resolvedDetectors[] = [
                'name' => $detectorName,
                'driver' => $this->faking ? 'fake' : $driverName,
                'weight' => $entry['weight'],
                'expectedAction' => $expectedAction,
                'actions' => $actions,
                'config' => $mergedConfig,
            ];
        }

        return new ResolvedBotStack(
            endpoint: $endpoint,
            mode: $mode,
            detectors: $resolvedDetectors,
            strategy: $strategy,
            blockBelow: $blockBelow,
            challengeBelow: $challengeBelow,
            onLowScore: $onLowScore,
            stepUpDetector: $stepUpDetector,
            stepUpMaxAttempts: $stepUpMaxAttempts,
            failMode: $failMode,
            observeOnly: $observeOnly,
            endpoints: $endpoints,
            skipRules: $skipRules,
            skipAuthenticated: $skipAuthenticated,
            skipAbilities: $skipAbilities,
            skipTrustedIps: $skipTrustedIps,
            escalationEnabled: $escalationEnabled,
            escalationMaxBlocks: $escalationMaxBlocks,
            escalationDecaySeconds: $escalationDecaySeconds,
            escalationThen: $escalationThen,
            maxPayloadBytes: $maxPayloadBytes,
            maxTokenLength: $maxTokenLength,
            clearanceTtlSeconds: $clearanceTtlSeconds,
            hasClosureSkipRule: $scoped->hasClosureSkipRules(),
            autoResubmit: $autoResubmit,
        );
    }

    public function evaluate(ResolvedBotStack $stack, BotDetectionContext $context, mixed $botPayload): BotDetectionResult
    {
        $skipReason = $this->evaluateSkipRules($stack, $context);
        if ($skipReason !== null) {
            return BotDetectionResult::skipped($stack->endpoint, $skipReason, $stack->strategy);
        }

        if ($stack->detectors === []) {
            return new BotDetectionResult(
                decision: BotDecision::Allow,
                verdicts: [],
                strategy: $stack->strategy,
                endpoint: $stack->endpoint,
            );
        }

        $localEntries = [];
        $remoteEntries = [];
        $weights = [];
        $requiresPayload = [];

        foreach ($stack->detectors as $entry) {
            $detector = $this->detector($entry['name']);
            $weights[$entry['name']] = $entry['weight'];
            $requiresPayload[$entry['name']] = $this->detectorRequiresPayload($detector, $entry, $context);

            if ($detector->isLocal()) {
                $localEntries[] = ['entry' => $entry, 'detector' => $detector];
            } else {
                $remoteEntries[] = ['entry' => $entry, 'detector' => $detector];
            }
        }

        $needsAnyPayload = in_array(true, $requiresPayload, true);
        $detectorPayloads = [];
        $rawStepUp = null;
        $precheckFailures = [];

        if ($needsAnyPayload) {
            if ($botPayload === null) {
                foreach ($stack->detectors as $entry) {
                    if ($requiresPayload[$entry['name']]) {
                        $precheckFailures[$entry['name']] = BotVerdict::fail(
                            $entry['name'],
                            $entry['driver'],
                            'core.payload_missing',
                            hard: true,
                        );
                    }
                }
            } elseif (! is_array($botPayload) || ($botPayload['v'] ?? null) !== 1 || ! is_array($botPayload['detectors'] ?? null)) {
                return $this->finalizeResult(
                    decision: BotDecision::Block,
                    verdicts: [BotVerdict::fail('_core', 'core', 'core.payload_invalid', hard: true)],
                    stack: $stack,
                    context: $context,
                    aggregateScore: null,
                    flagged: false,
                    degraded: false,
                    steppedUp: false,
                );
            } else {
                $encoded = json_encode($botPayload);
                if ($encoded === false || strlen($encoded) > $stack->maxPayloadBytes) {
                    return $this->finalizeResult(
                        decision: BotDecision::Block,
                        verdicts: [BotVerdict::fail('_core', 'core', 'core.payload_invalid', hard: true)],
                        stack: $stack,
                        context: $context,
                        aggregateScore: null,
                        flagged: false,
                        degraded: false,
                        steppedUp: false,
                    );
                }

                $detectorPayloads = $botPayload['detectors'];
                $rawStepUp = is_array($botPayload['stepUp'] ?? null) ? $botPayload['stepUp'] : null;

                foreach ($stack->detectors as $entry) {
                    if ($requiresPayload[$entry['name']] && ! is_array($detectorPayloads[$entry['name']] ?? null)) {
                        $precheckFailures[$entry['name']] = BotVerdict::fail(
                            $entry['name'],
                            $entry['driver'],
                            'core.payload_missing',
                            hard: true,
                        );
                    }
                }
            }
        } elseif (is_array($botPayload) && is_array($botPayload['stepUp'] ?? null)) {
            $rawStepUp = $botPayload['stepUp'];
        }

        $verdicts = [];
        $hasHardFail = false;

        // Always execute local detectors first; a hard local failure short-circuits before any remote call.
        foreach ($localEntries as $item) {
            $entry = $item['entry'];
            $detector = $item['detector'];
            $name = $entry['name'];

            if (isset($precheckFailures[$name])) {
                $verdict = $precheckFailures[$name];
            } else {
                $slice = is_array($detectorPayloads[$name] ?? null) ? $detectorPayloads[$name] : [];
                $verdict = $this->runDetector($detector, $entry, $slice, $context, $stack->maxTokenLength);
            }

            $verdicts[] = $verdict;
            if ($verdict->outcome === BotOutcome::Fail && $verdict->hard) {
                $hasHardFail = true;
                break;
            }
        }

        if (! $hasHardFail) {
            foreach ($remoteEntries as $item) {
                $entry = $item['entry'];
                $detector = $item['detector'];
                $name = $entry['name'];

                if (isset($precheckFailures[$name])) {
                    $verdict = $precheckFailures[$name];
                    $verdicts[] = $verdict;
                    if ($verdict->hard) {
                        $hasHardFail = true;
                        break;
                    }

                    continue;
                }

                $slice = is_array($detectorPayloads[$name] ?? null) ? $detectorPayloads[$name] : [];
                $verificationRequest = new BotVerificationRequest(
                    payload: $slice,
                    remoteIp: $context->request->ip(),
                    userAgent: $context->request->userAgent(),
                    maxTokenLength: $stack->maxTokenLength,
                );

                // Client-reported errors and oversized tokens never trigger fail-open or remote calls.
                $clientError = $verificationRequest->clientError();
                if ($clientError !== null && $verificationRequest->token() === null) {
                    $verdicts[] = BotVerdict::fail(
                        $name,
                        $detector->driver(),
                        $detector->driver().".client_{$clientError}",
                        hard: true,
                    );
                    $hasHardFail = true;
                    break;
                }

                if ($verificationRequest->hasOversizedToken()) {
                    $verdicts[] = BotVerdict::fail(
                        $name,
                        $detector->driver(),
                        $detector->driver().'.token_invalid',
                        hard: true,
                    );
                    $hasHardFail = true;
                    break;
                }

                $tenantId = $context->tenantId !== null ? (string) $context->tenantId : null;
                if ($this->circuitBreaker->isOpen($name, $tenantId)) {
                    $verdicts[] = BotVerdict::error(
                        $name,
                        $detector->driver(),
                        BotErrorKind::CircuitOpen,
                        $detector->driver().'.circuit_open',
                    );

                    continue;
                }

                $verdict = $this->runDetector($detector, $entry, $slice, $context, $stack->maxTokenLength);

                if ($verdict->outcome === BotOutcome::Error) {
                    if ($verdict->error === BotErrorKind::Unavailable || $verdict->error === BotErrorKind::OverQuota) {
                        if ($this->circuitBreaker->recordFailure($name, $tenantId)) {
                            $verdict = $verdict->withMeta([...$verdict->meta, 'circuit_opened' => true]);
                        }
                    }
                } elseif ($verdict->outcome !== BotOutcome::Skipped) {
                    $this->circuitBreaker->recordSuccess($name, $tenantId);
                }

                $verdicts[] = $verdict;

                if ($verdict->outcome === BotOutcome::Fail && $verdict->hard) {
                    $hasHardFail = true;
                    break;
                }
            }
        }

        // Misconfiguration is ALWAYS fail-closed regardless of fail_mode.
        foreach ($verdicts as $verdict) {
            if ($verdict->outcome === BotOutcome::Error && $verdict->error === BotErrorKind::Misconfigured) {
                $this->reportException(BotDetectionMisconfiguredException::forDetector(
                    $verdict->detector,
                    $verdict->primaryReason() ?? 'misconfigured',
                ));

                return $this->finalizeResult(
                    decision: BotDecision::Block,
                    verdicts: $verdicts,
                    stack: $stack,
                    context: $context,
                    aggregateScore: null,
                    flagged: false,
                    degraded: false,
                    steppedUp: false,
                );
            }
        }

        if ($hasHardFail) {
            return $this->finalizeResult(
                decision: BotDecision::Block,
                verdicts: $verdicts,
                stack: $stack,
                context: $context,
                aggregateScore: null,
                flagged: false,
                degraded: false,
                steppedUp: false,
            );
        }

        $degraded = false;
        foreach ($verdicts as $verdict) {
            if ($verdict->outcome === BotOutcome::Error) {
                if ($stack->failMode === BotFailMode::Open) {
                    $degraded = true;
                } else {
                    return $this->finalizeResult(
                        decision: BotDecision::Block,
                        verdicts: $verdicts,
                        stack: $stack,
                        context: $context,
                        aggregateScore: null,
                        flagged: false,
                        degraded: false,
                        steppedUp: false,
                    );
                }
            }
        }

        [$decision, $aggregateScore, $flagged] = $this->applyStrategy($stack, $verdicts, $weights);

        // Optional escalation counter (E04 F3).
        if ($stack->escalationEnabled && $decision === BotDecision::Allow) {
            $escalationKey = $this->escalationKey($context);
            if ($escalationKey !== null && RateLimiter::tooManyAttempts($escalationKey, $stack->escalationMaxBlocks)) {
                $decision = ($stack->escalationThen === 'challenge' && $stack->stepUpDetector !== null)
                    ? BotDecision::Challenge
                    : BotDecision::Block;
            }
        }

        $steppedUp = false;
        if (
            $decision === BotDecision::Challenge
            && $rawStepUp !== null
            && $stack->stepUpDetector !== null
            && ($rawStepUp['name'] ?? null) === $stack->stepUpDetector
        ) {
            $currentAttempts = $this->currentStepUpAttempts($context);
            if ($currentAttempts > $stack->stepUpMaxAttempts) {
                $verdicts[] = BotVerdict::fail(
                    $stack->stepUpDetector,
                    'stepup',
                    'stepup.max_attempts',
                    hard: true,
                );
                $decision = BotDecision::Block;
                $flagged = false;
            } else {
                $stepUpResult = $this->evaluateStepUp($stack, $rawStepUp, $context);
                $verdicts[] = $stepUpResult;

                if ($stepUpResult->outcome === BotOutcome::Error && $stepUpResult->error === BotErrorKind::Misconfigured) {
                    $this->reportException(BotDetectionMisconfiguredException::forDetector(
                        $stepUpResult->detector,
                        $stepUpResult->primaryReason() ?? 'misconfigured',
                    ));

                    return $this->finalizeResult(
                        decision: BotDecision::Block,
                        verdicts: $verdicts,
                        stack: $stack,
                        context: $context,
                        aggregateScore: $aggregateScore,
                        flagged: false,
                        degraded: $degraded,
                        steppedUp: false,
                    );
                }

                if ($stepUpResult->outcome === BotOutcome::Error) {
                    if ($stack->failMode === BotFailMode::Open) {
                        $degraded = true;
                        $decision = BotDecision::Allow;
                        $flagged = false;
                    } else {
                        $decision = BotDecision::Block;
                        $flagged = false;
                    }
                } elseif ($stepUpResult->outcome === BotOutcome::Pass) {
                    $decision = BotDecision::Allow;
                    $flagged = false;
                    $steppedUp = true;
                } else {
                    $this->incrementStepUpAttempts($context);
                    $decision = BotDecision::Block;
                    $flagged = false;
                }
            }
        }

        if ($decision === BotDecision::Challenge) {
            $attempts = $this->incrementStepUpAttempts($context);
            if ($attempts > $stack->stepUpMaxAttempts) {
                $verdicts[] = BotVerdict::fail(
                    $stack->stepUpDetector ?? '_stepup',
                    'stepup',
                    'stepup.max_attempts',
                    hard: true,
                );
                $decision = BotDecision::Block;
            }
        }

        if ($stack->escalationEnabled && $decision === BotDecision::Block) {
            $escalationKey = $this->escalationKey($context);
            if ($escalationKey !== null) {
                RateLimiter::hit($escalationKey, $stack->escalationDecaySeconds);
            }
        }

        return $this->finalizeResult(
            decision: $decision,
            verdicts: $verdicts,
            stack: $stack,
            context: $context,
            aggregateScore: $aggregateScore,
            flagged: $flagged,
            degraded: $degraded,
            steppedUp: $steppedUp,
        );
    }

    public function fake(?FakeDetector $fake = null): FakeDetector
    {
        $instance = $fake ?? new FakeDetector(isProgrammaticFake: true);
        $this->fakeInstance = $instance;
        $this->faking = true;
        $this->detectorCache = [];

        return $instance;
    }

    public function isFaking(): bool
    {
        return $this->faking;
    }

    public function clearFake(): void
    {
        $this->faking = false;
        $this->fakeInstance?->reset();
        $this->fakeInstance = null;
        $this->detectorCache = [];
    }

    public function assertVerified(string $detector, ?string $action = null): void
    {
        $this->requireFakeInstance()->assertVerified($detector, $action);
    }

    public function assertNotVerified(string $detector): void
    {
        $this->requireFakeInstance()->assertNotVerified($detector);
    }

    public function assertVerifiedTimes(string $detector, int $times): void
    {
        $this->requireFakeInstance()->assertVerifiedTimes($detector, $times);
    }

    public function circuitBreaker(): BotCircuitBreaker
    {
        return $this->circuitBreaker;
    }

    /**
     * @param  string  $driver
     */
    protected function createDriver($driver): BotDetectorContract
    {
        return $this->detector($driver);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createHoneypotDriver(array $config, string $name = 'honeypot'): HoneypotDetector
    {
        return new HoneypotDetector($name, $config);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createRecaptchaDriver(array $config, string $name = 'recaptcha'): RecaptchaDetector
    {
        return new RecaptchaDetector($name, $config);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createTurnstileDriver(array $config, string $name = 'turnstile'): TurnstileDetector
    {
        return new TurnstileDetector($name, $config);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createHcaptchaDriver(array $config, string $name = 'hcaptcha'): HcaptchaDetector
    {
        return new HcaptchaDetector($name, $config);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createNullDriver(array $config = [], string $name = 'null'): NullDetector
    {
        return new NullDetector($name);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createFakeDriver(array $config = [], string $name = 'fake'): FakeDetector
    {
        return new FakeDetector($name, $config);
    }

    /**
     * @param  array<string, mixed>  $detectorConfig
     */
    private function resolveDetectorInstance(string $driver, array $detectorConfig, string $name): BotDetectorContract
    {
        if (isset($this->customCreators[$driver])) {
            $created = $this->customCreators[$driver]($this->container, $detectorConfig, $name);
            if ($created instanceof BotDetectorContract) {
                return $created;
            }

            if (is_object($created) && is_callable([$created, 'passes'])) {
                $passesCallback = Closure::fromCallable([$created, 'passes']);

                return new class($name, $driver, $passesCallback) implements BotDetectorContract
                {
                    /**
                     * @param  Closure(Request): mixed  $passes
                     */
                    public function __construct(
                        private readonly string $detectorName,
                        private readonly string $driverName,
                        private readonly Closure $passes,
                    ) {}

                    public function name(): string
                    {
                        return $this->detectorName;
                    }

                    public function driver(): string
                    {
                        return $this->driverName;
                    }

                    public function isLocal(): bool
                    {
                        return true;
                    }

                    public function clientDescriptor(BotDetectionContext $context): ?BotClientDescriptor
                    {
                        return null;
                    }

                    public function verify(BotVerificationRequest $request, BotDetectionContext $context): BotVerdict
                    {
                        $passed = (bool) ($this->passes)($context->request);

                        return $passed
                            ? BotVerdict::pass($this->detectorName, $this->driverName)
                            : BotVerdict::fail($this->detectorName, $this->driverName, "{$this->driverName}.legacy_failed", hard: true);
                    }
                };
            }

            throw BotDetectionMisconfiguredException::forDetector(
                $name,
                'custom driver creator must return '.BotDetectorContract::class,
            );
        }

        return match ($driver) {
            'honeypot' => $this->createHoneypotDriver($detectorConfig, $name),
            'recaptcha' => $this->createRecaptchaDriver($detectorConfig, $name),
            'turnstile' => $this->createTurnstileDriver($detectorConfig, $name),
            'hcaptcha' => $this->createHcaptchaDriver($detectorConfig, $name),
            'null' => $this->createNullDriver($detectorConfig, $name),
            'fake' => $this->createFakeDriver($detectorConfig, $name),
            default => throw BotDetectorNotConfiguredException::forDetector($name),
        };
    }

    /**
     * @param  array{name: string, driver: string, weight: float, expectedAction: string|null, actions: array<string, string>, config: array<string, mixed>}  $entry
     * @param  array<string, mixed>  $payload
     */
    private function runDetector(
        BotDetectorContract $detector,
        array $entry,
        array $payload,
        BotDetectionContext $context,
        int $maxTokenLength,
    ): BotVerdict {
        $detectorContext = $context->withDetector($entry['expectedAction'], $entry['config']);
        $request = new BotVerificationRequest(
            payload: $payload,
            remoteIp: $context->request->ip(),
            userAgent: $context->request->userAgent(),
            maxTokenLength: $maxTokenLength,
        );

        $started = hrtime(true);

        try {
            $verdict = $detector->verify($request, $detectorContext);
        } catch (BotDetectionMisconfiguredException) {
            $latencyMs = (int) round((hrtime(true) - $started) / 1_000_000);

            return BotVerdict::error($entry['name'], $detector->driver(), BotErrorKind::Misconfigured, $detector->driver().'.misconfigured', $latencyMs);
        } catch (Throwable $exception) {
            $latencyMs = (int) round((hrtime(true) - $started) / 1_000_000);
            $this->logDetectorException($entry['name'], $detector->driver(), $exception);

            return BotVerdict::error($entry['name'], $detector->driver(), BotErrorKind::Unavailable, $detector->driver().'.unavailable', $latencyMs);
        }

        $latencyMs = (int) round((hrtime(true) - $started) / 1_000_000);

        return $verdict->latencyMs > 0 ? $verdict : $verdict->withLatency($latencyMs);
    }

    /**
     * @param  array{name: string, driver: string, weight: float, expectedAction: string|null, actions: array<string, string>, config: array<string, mixed>}  $entry
     */
    private function detectorRequiresPayload(
        BotDetectorContract $detector,
        array $entry,
        BotDetectionContext $context,
    ): bool {
        if ($detector instanceof NullDetector) {
            return false;
        }

        if ($detector instanceof HoneypotDetector || $detector instanceof FakeDetector || ! $detector->isLocal()) {
            return true;
        }

        return $detector->clientDescriptor($context->withDetector($entry['expectedAction'], $entry['config'])) !== null;
    }

    /**
     * @param  array<string, mixed>  $rawStepUp
     */
    private function evaluateStepUp(
        ResolvedBotStack $stack,
        array $rawStepUp,
        BotDetectionContext $context,
    ): BotVerdict {
        $stepUpName = $stack->stepUpDetector;
        if ($stepUpName === null) {
            return BotVerdict::fail('_stepup', 'stepup', 'stepup.failed', hard: true);
        }

        $detector = $this->detector($stepUpName);
        $request = new BotVerificationRequest(
            payload: $rawStepUp,
            remoteIp: $context->request->ip(),
            userAgent: $context->request->userAgent(),
            maxTokenLength: $stack->maxTokenLength,
        );

        $clientError = $request->clientError();
        if ($clientError !== null && $request->token() === null) {
            return BotVerdict::fail($stepUpName, $detector->driver(), $detector->driver().".client_{$clientError}", hard: true);
        }

        if ($request->hasOversizedToken()) {
            return BotVerdict::fail($stepUpName, $detector->driver(), $detector->driver().'.token_invalid', hard: true);
        }

        $tenantId = $context->tenantId !== null ? (string) $context->tenantId : null;
        if (! $detector->isLocal() && $this->circuitBreaker->isOpen($stepUpName, $tenantId)) {
            return BotVerdict::error($stepUpName, $detector->driver(), BotErrorKind::CircuitOpen, $detector->driver().'.circuit_open');
        }

        $globalConfig = $this->config->get("form-builder.bot_detection.detectors.{$stepUpName}");
        /** @var array<string, mixed> $stepUpConfig */
        $stepUpConfig = is_array($globalConfig) ? $globalConfig : [];
        $actions = is_array($stepUpConfig['actions'] ?? null) ? $stepUpConfig['actions'] : [];
        $expectedAction = is_string($actions[$context->endpoint] ?? null) && trim($actions[$context->endpoint]) !== ''
            ? trim($actions[$context->endpoint])
            : null;

        $verdict = $this->runDetector(
            detector: $detector,
            entry: [
                'name' => $stepUpName,
                'driver' => $detector->driver(),
                'weight' => 1.0,
                'expectedAction' => $expectedAction,
                'actions' => [],
                'config' => $stepUpConfig,
            ],
            payload: $rawStepUp,
            context: $context,
            maxTokenLength: $stack->maxTokenLength,
        );

        if (! $detector->isLocal()) {
            if ($verdict->outcome === BotOutcome::Error && ($verdict->error === BotErrorKind::Unavailable || $verdict->error === BotErrorKind::OverQuota)) {
                if ($this->circuitBreaker->recordFailure($stepUpName, $tenantId)) {
                    $verdict = $verdict->withMeta([...$verdict->meta, 'circuit_opened' => true]);
                }
            } elseif ($verdict->outcome !== BotOutcome::Error && $verdict->outcome !== BotOutcome::Skipped) {
                $this->circuitBreaker->recordSuccess($stepUpName, $tenantId);
            }
        }

        if ($verdict->outcome === BotOutcome::Fail) {
            return BotVerdict::fail(
                $stepUpName,
                $detector->driver(),
                'stepup.failed',
                hard: true,
                score: $verdict->score,
                meta: $verdict->meta,
                action: $verdict->action,
                latencyMs: $verdict->latencyMs,
                extraReasons: $verdict->reasons,
            );
        }

        return $verdict;
    }

    /**
     * @param  list<BotVerdict>  $verdicts
     * @param  array<string, float>  $weights
     * @return array{0: BotDecision, 1: float|null, 2: bool}
     */
    private function applyStrategy(ResolvedBotStack $stack, array $verdicts, array $weights): array
    {
        $hasNonScoreSoftFail = false;
        $hasScoreSoftFail = false;
        $hasChallenge = false;

        foreach ($verdicts as $verdict) {
            if ($verdict->outcome === BotOutcome::Fail) {
                if ($verdict->isScoreBasedFailure()) {
                    $hasScoreSoftFail = true;
                } else {
                    $hasNonScoreSoftFail = true;
                }
            } elseif ($verdict->outcome === BotOutcome::Challenge) {
                $hasChallenge = true;
            }
        }

        if ($stack->strategy === BotStrategy::ScoreWeighted) {
            $weightedSum = 0.0;
            $weightTotal = 0.0;

            foreach ($verdicts as $verdict) {
                if ($verdict->outcome === BotOutcome::Skipped || $verdict->outcome === BotOutcome::Error) {
                    continue;
                }

                $weight = $weights[$verdict->detector] ?? 1.0;
                if ($weight <= 0.0) {
                    continue;
                }

                $score = match ($verdict->outcome) {
                    BotOutcome::Pass => $verdict->score ?? 1.0,
                    BotOutcome::Fail => $verdict->score ?? 0.0,
                    BotOutcome::Challenge => $verdict->score ?? 0.0,
                };

                $weightedSum += $score * $weight;
                $weightTotal += $weight;
            }

            $aggregate = $weightTotal > 0.0 ? $weightedSum / $weightTotal : null;

            // Non-score soft fails (e.g. token_stale) are never allowed by on_low_score=flag.
            if ($hasNonScoreSoftFail) {
                $decision = $stack->stepUpDetector !== null ? BotDecision::Challenge : BotDecision::Block;

                return [$decision, $aggregate, false];
            }

            if ($aggregate !== null) {
                if ($aggregate < $stack->blockBelow) {
                    return [BotDecision::Block, $aggregate, false];
                }

                if ($aggregate < $stack->challengeBelow) {
                    return [$this->decisionForLowScore($stack), $aggregate, $stack->onLowScore === BotLowScorePolicy::Flag];
                }
            }

            if ($hasChallenge) {
                return [$stack->stepUpDetector !== null ? BotDecision::Challenge : BotDecision::Block, $aggregate, false];
            }

            return [BotDecision::Allow, $aggregate, false];
        }

        // any_fails strategy
        if ($hasNonScoreSoftFail) {
            return [$stack->stepUpDetector !== null ? BotDecision::Challenge : BotDecision::Block, null, false];
        }

        if ($hasScoreSoftFail) {
            return [$this->decisionForLowScore($stack), null, $stack->onLowScore === BotLowScorePolicy::Flag];
        }

        if ($hasChallenge) {
            return [$stack->stepUpDetector !== null ? BotDecision::Challenge : BotDecision::Block, null, false];
        }

        return [BotDecision::Allow, null, false];
    }

    private function decisionForLowScore(ResolvedBotStack $stack): BotDecision
    {
        return match ($stack->onLowScore) {
            BotLowScorePolicy::Block => BotDecision::Block,
            BotLowScorePolicy::Challenge => $stack->stepUpDetector !== null ? BotDecision::Challenge : BotDecision::Block,
            BotLowScorePolicy::Flag => BotDecision::Allow,
        };
    }

    /**
     * @param  list<BotVerdict>  $verdicts
     */
    private function finalizeResult(
        BotDecision $decision,
        array $verdicts,
        ResolvedBotStack $stack,
        BotDetectionContext $context,
        ?float $aggregateScore,
        bool $flagged,
        bool $degraded,
        bool $steppedUp,
    ): BotDetectionResult {
        $observed = false;
        $recordedDecision = null;

        if ($stack->observeOnly && $decision !== BotDecision::Allow) {
            $recordedDecision = $decision;
            $decision = BotDecision::Allow;
            $observed = true;
        }

        return new BotDetectionResult(
            decision: $decision,
            verdicts: $verdicts,
            strategy: $stack->strategy,
            endpoint: $context->endpoint,
            aggregateScore: $aggregateScore,
            flagged: $flagged,
            degraded: $degraded,
            observed: $observed,
            skipped: false,
            skipReason: null,
            steppedUp: $steppedUp,
            recordedDecision: $recordedDecision,
        );
    }

    public function evaluateSkipRules(ResolvedBotStack $stack, BotDetectionContext $context): ?string
    {
        // Only trust offlineReplay set after server-side signature/owner verification.
        if ($context->offlineReplay) {
            return 'offline_replay';
        }

        if ($stack->skipTrustedIps !== []) {
            $ip = $context->request->ip();
            if (is_string($ip) && $ip !== '' && IpUtils::checkIp($ip, $stack->skipTrustedIps)) {
                return 'trusted_ip';
            }
        }

        if ($stack->skipAuthenticated && $context->user !== null) {
            return 'authenticated';
        }

        if ($stack->skipAbilities !== [] && $context->user !== null) {
            foreach ($stack->skipAbilities as $ability) {
                if (Gate::forUser($context->user)->allows($ability, $context->formClass)) {
                    return 'ability';
                }
            }
        }

        foreach ($stack->skipRules as $rule) {
            if ($rule->shouldSkip($context)) {
                return BotSkip::reasonFor($rule);
            }
        }

        return null;
    }

    private function currentStepUpAttempts(BotDetectionContext $context): int
    {
        $fingerprint = $context->contextFingerprint;
        if ($fingerprint === null || $fingerprint === '') {
            return 0;
        }

        $cache = $this->cacheRepository();
        if ($cache === null) {
            return 0;
        }

        try {
            $raw = $cache->get("fb:bot:stepup:{$fingerprint}", 0);

            return is_int($raw) ? max(0, $raw) : (is_numeric($raw) ? max(0, (int) $raw) : 0);
        } catch (Throwable) {
            return 0;
        }
    }

    private function incrementStepUpAttempts(BotDetectionContext $context): int
    {
        $fingerprint = $context->contextFingerprint;
        if ($fingerprint === null || $fingerprint === '') {
            return 1;
        }

        $cache = $this->cacheRepository();
        if ($cache === null) {
            return 1;
        }

        $ttl = max(60, $context->contextTtlSeconds ?? 3600);
        $key = "fb:bot:stepup:{$fingerprint}";

        try {
            $cache->add($key, 0, $ttl);
            $incremented = $cache->increment($key);
            if (is_int($incremented)) {
                if ($incremented === 1) {
                    // Guard against TTL loss if the key evicted between add() and increment() on Redis.
                    $cache->put($key, 1, $ttl);
                }

                return $incremented;
            }

            $raw = $cache->get($key, 0);
            $next = (is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : 0)) + 1;
            $cache->put($key, $next, $ttl);

            return $next;
        } catch (Throwable) {
            return 1;
        }
    }

    private function escalationKey(BotDetectionContext $context): ?string
    {
        $ip = $context->request->ip();
        if (! is_string($ip) || trim($ip) === '') {
            return null;
        }

        $ipKey = KeyDerivation::deriveKey(KeyDerivation::INFO_IP_HASH);
        $ipHash = substr(hash_hmac('sha256', trim($ip), $ipKey), 0, 32);

        return "fb-bot-block:{$context->formKey}:{$ipHash}";
    }

    /**
     * @return array<string, BotProtectionMode>
     */
    private function resolveEndpointsMap(BotDetectionStack $stack): array
    {
        $configured = $this->config->get('form-builder.bot_detection.endpoints', []);
        $raw = [...self::DEFAULT_ENDPOINTS, ...(is_array($configured) ? $configured : [])];
        $endpoints = [];

        foreach ($raw as $endpoint => $rawMode) {
            if (! is_string($endpoint) || trim($endpoint) === '') {
                continue;
            }

            if ($rawMode instanceof BotProtectionMode) {
                $endpoints[$endpoint] = $rawMode;
            } elseif (is_string($rawMode)) {
                $parsed = BotProtectionMode::tryFrom(strtolower(trim($rawMode)));
                if ($parsed !== null) {
                    $endpoints[$endpoint] = $parsed;
                }
            }
        }

        foreach ($stack->getEndpointModes() as $endpoint => $mode) {
            $endpoints[$endpoint] = $mode;
        }

        $endpoints['verify'] = BotProtectionMode::Token;

        return $endpoints;
    }

    /**
     * @return list<BotSkipRuleContract>
     */
    private function instantiateGlobalSkipRules(mixed $rawRules): array
    {
        if (! is_array($rawRules)) {
            return [];
        }

        $rules = [];
        foreach ($rawRules as $ruleClass) {
            if ($ruleClass instanceof BotSkipRuleContract) {
                $rules[] = $ruleClass;

                continue;
            }

            if (is_string($ruleClass) && class_exists($ruleClass) && is_a($ruleClass, BotSkipRuleContract::class, true)) {
                $instance = $this->container->make($ruleClass);
                if ($instance instanceof BotSkipRuleContract) {
                    $rules[] = $instance;
                }
            }
        }

        return $rules;
    }

    private function requireFakeInstance(): FakeDetector
    {
        if ($this->fakeInstance === null) {
            throw new LogicException('BotDetection::fake() must be called before making bot detection fake assertions.');
        }

        return $this->fakeInstance;
    }

    /**
     * @return array<string, mixed>
     */
    private function readArrayConfig(string $key): array
    {
        $raw = $this->config->get($key, []);

        /** @var array<string, mixed> $normalized */
        $normalized = is_array($raw) ? $raw : [];

        return $normalized;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $list = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $list[] = trim($entry);
            }
        }

        return $list;
    }

    private function readFloat(mixed $value, float $default): float
    {
        if (is_numeric($value)) {
            $float = (float) $value;
            if (is_finite($float)) {
                return max(0.0, min(1.0, $float));
            }
        }

        return $default;
    }

    private function positiveInt(mixed $value, int $default): int
    {
        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return $default;
    }

    private function cacheRepository(): ?CacheRepository
    {
        try {
            if (! $this->container->bound('cache')) {
                return null;
            }

            return $this->container->make('cache')->store();
        } catch (Throwable) {
            return null;
        }
    }

    private function logDetectorException(string $detector, string $driver, Throwable $exception): void
    {
        try {
            if (! $this->container->bound('log')) {
                return;
            }

            $channel = $this->config->get('form-builder.bot_detection.telemetry.log_channel');
            $logContext = [
                'detector' => $detector,
                'driver' => $driver,
                'exception' => $exception::class,
            ];

            if (is_string($channel) && trim($channel) !== '') {
                Log::channel(trim($channel))->warning('Bot detector threw an unexpected exception.', $logContext);
            } else {
                Log::warning('Bot detector threw an unexpected exception.', $logContext);
            }
        } catch (Throwable) {
            // Logging failures must never mask fail-closed bot decisions.
        }
    }

    private function reportException(Throwable $exception): void
    {
        try {
            if ($this->container->bound(ExceptionHandler::class)) {
                $this->container->make(ExceptionHandler::class)->report($exception);
            }
        } catch (Throwable) {
            // Reporting failures must never mask fail-closed bot decisions.
        }
    }
}

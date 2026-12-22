<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

use Closure;
use Eidos\Forms\Contracts\BotSkipRuleContract;
use InvalidArgumentException;

final class BotDetectionStack
{
    /** @var array<string, array{weight: float, action: string|null, actions: array<string, string>, config: array<string, mixed>}> */
    private array $detectors = [];

    private bool $hasExplicitDetectors = false;

    /** @var list<string> */
    private array $removedDetectors = [];

    private ?BotStrategy $strategy = null;

    private ?float $blockBelow = null;

    private ?float $challengeBelow = null;

    private ?BotLowScorePolicy $onLowScore = null;

    private ?string $stepUpDetector = null;

    private bool $hasExplicitStepUp = false;

    private ?int $stepUpMaxAttempts = null;

    private ?BotFailMode $failMode = null;

    /** @var array<string, BotProtectionMode> */
    private array $endpointModes = [];

    /** @var array<string, list<Closure(self): void>> */
    private array $endpointOverrides = [];

    /** @var list<BotSkipRuleContract> */
    private array $skipRules = [];

    private bool $hasClosureSkipRule = false;

    private ?bool $observeOnly = null;

    public static function make(): self
    {
        return new self;
    }

    /**
     * @param  array<string, string>|null  $actions
     * @param  array<string, mixed>  $config
     */
    public function use(
        string $detector,
        ?float $threshold = null,
        ?string $action = null,
        ?array $actions = null,
        float $weight = 1.0,
        array $config = [],
    ): self {
        $name = trim($detector);
        if ($name === '') {
            throw new InvalidArgumentException('Bot detector name must not be empty.');
        }

        if (! is_finite($weight) || $weight < 0.0) {
            throw new InvalidArgumentException("Bot detector [{$name}] weight must be a finite non-negative number.");
        }

        $mergedConfig = $config;
        if ($threshold !== null) {
            if (! is_finite($threshold) || $threshold < 0.0 || $threshold > 1.0) {
                throw new InvalidArgumentException("Bot detector [{$name}] threshold must be between 0.0 and 1.0.");
            }

            $mergedConfig['threshold'] = $threshold;
        }

        $normalizedActions = [];
        if ($actions !== null) {
            foreach ($actions as $endpoint => $endpointAction) {
                $trimmedEndpoint = trim($endpoint);
                $trimmedAction = trim($endpointAction);
                if ($trimmedEndpoint !== '' && $trimmedAction !== '') {
                    $normalizedActions[$trimmedEndpoint] = $trimmedAction;
                }
            }
        }

        $normalizedAction = $action !== null && trim($action) !== '' ? trim($action) : null;

        $this->hasExplicitDetectors = true;
        $this->removedDetectors = array_values(array_filter(
            $this->removedDetectors,
            static fn (string $removed): bool => $removed !== $name,
        ));

        $this->detectors[$name] = [
            'weight' => $weight,
            'action' => $normalizedAction,
            'actions' => $normalizedActions,
            'config' => $mergedConfig,
        ];

        return $this;
    }

    public function only(string ...$detectors): self
    {
        $this->hasExplicitDetectors = true;
        $kept = [];

        foreach ($detectors as $detector) {
            $name = trim($detector);
            if ($name === '') {
                continue;
            }

            $kept[$name] = $this->detectors[$name] ?? [
                'weight' => 1.0,
                'action' => null,
                'actions' => [],
                'config' => [],
            ];
        }

        $this->detectors = $kept;
        $this->removedDetectors = [];

        return $this;
    }

    public function without(string ...$detectors): self
    {
        foreach ($detectors as $detector) {
            $name = trim($detector);
            if ($name === '') {
                continue;
            }

            unset($this->detectors[$name]);

            if (! in_array($name, $this->removedDetectors, true)) {
                $this->removedDetectors[] = $name;
            }
        }

        return $this;
    }

    public function strategy(
        BotStrategy|string $strategy,
        ?float $blockBelow = null,
        ?float $challengeBelow = null,
    ): self {
        $resolved = $strategy instanceof BotStrategy
            ? $strategy
            : BotStrategy::tryFrom(strtolower(trim($strategy)));

        if ($resolved === null) {
            throw new InvalidArgumentException("Invalid bot detection strategy [{$strategy}].");
        }

        if ($blockBelow !== null && (! is_finite($blockBelow) || $blockBelow < 0.0 || $blockBelow > 1.0)) {
            throw new InvalidArgumentException('Bot detection blockBelow threshold must be between 0.0 and 1.0.');
        }

        if ($challengeBelow !== null && (! is_finite($challengeBelow) || $challengeBelow < 0.0 || $challengeBelow > 1.0)) {
            throw new InvalidArgumentException('Bot detection challengeBelow threshold must be between 0.0 and 1.0.');
        }

        $this->strategy = $resolved;

        if ($blockBelow !== null) {
            $this->blockBelow = $blockBelow;
        }

        if ($challengeBelow !== null) {
            $this->challengeBelow = $challengeBelow;
        }

        return $this;
    }

    public function onLowScore(BotLowScorePolicy|string $policy): self
    {
        $resolved = $policy instanceof BotLowScorePolicy
            ? $policy
            : BotLowScorePolicy::tryFrom(strtolower(trim($policy)));

        if ($resolved === null) {
            throw new InvalidArgumentException("Invalid bot detection low-score policy [{$policy}].");
        }

        $this->onLowScore = $resolved;

        return $this;
    }

    public function stepUp(?string $detector, ?int $maxAttempts = null): self
    {
        $trimmed = $detector !== null ? trim($detector) : null;
        $this->stepUpDetector = ($trimmed !== null && $trimmed !== '') ? $trimmed : null;
        $this->hasExplicitStepUp = true;

        if ($maxAttempts !== null) {
            if ($maxAttempts < 1) {
                throw new InvalidArgumentException('Bot detection step-up max attempts must be at least 1.');
            }

            $this->stepUpMaxAttempts = $maxAttempts;
        }

        return $this;
    }

    public function failMode(BotFailMode|string $mode): self
    {
        $resolved = $mode instanceof BotFailMode
            ? $mode
            : BotFailMode::tryFrom(strtolower(trim($mode)));

        if ($resolved === null) {
            throw new InvalidArgumentException("Invalid bot detection fail mode [{$mode}].");
        }

        $this->failMode = $resolved;

        return $this;
    }

    /**
     * @param  array<string, BotProtectionMode|string>  $modes
     */
    public function protect(array $modes): self
    {
        foreach ($modes as $endpoint => $mode) {
            $trimmedEndpoint = trim($endpoint);
            if ($trimmedEndpoint === '') {
                continue;
            }

            $resolved = $mode instanceof BotProtectionMode
                ? $mode
                : BotProtectionMode::tryFrom(strtolower(trim($mode)));

            if ($resolved === null) {
                throw new InvalidArgumentException("Invalid bot protection mode [{$mode}] for endpoint [{$trimmedEndpoint}].");
            }

            $this->endpointModes[$trimmedEndpoint] = $resolved;
        }

        return $this;
    }

    /**
     * @param  Closure(self): void  $callback
     */
    public function forEndpoint(string $endpoint, Closure $callback): self
    {
        $trimmed = trim($endpoint);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Bot detection endpoint override name must not be empty.');
        }

        $this->endpointOverrides[$trimmed][] = $callback;

        return $this;
    }

    /**
     * @param  BotSkipRuleContract|Closure(BotDetectionContext): bool  ...$rules
     */
    public function skipWhen(BotSkipRuleContract|Closure ...$rules): self
    {
        foreach ($rules as $rule) {
            if ($rule instanceof Closure) {
                $this->skipRules[] = BotSkip::closure($rule);
                $this->hasClosureSkipRule = true;

                continue;
            }

            $this->skipRules[] = $rule;
            if (BotSkip::isClosureRule($rule)) {
                $this->hasClosureSkipRule = true;
            }
        }

        return $this;
    }

    public function observeOnly(bool $observeOnly = true): self
    {
        $this->observeOnly = $observeOnly;

        return $this;
    }

    /**
     * Merge an override stack onto this stack, returning a new instance.
     * Per E04 F3: a later level replaces the detector list when it passes detectors;
     * scalar options and endpoint protect maps override key by key.
     */
    public function merge(self $override): self
    {
        $merged = clone $this;

        if ($override->hasExplicitDetectors) {
            $merged->detectors = $override->detectors;
            $merged->hasExplicitDetectors = true;
        } else {
            foreach ($override->removedDetectors as $removed) {
                unset($merged->detectors[$removed]);
            }
        }

        if ($override->strategy !== null) {
            $merged->strategy = $override->strategy;
        }

        if ($override->blockBelow !== null) {
            $merged->blockBelow = $override->blockBelow;
        }

        if ($override->challengeBelow !== null) {
            $merged->challengeBelow = $override->challengeBelow;
        }

        if ($override->onLowScore !== null) {
            $merged->onLowScore = $override->onLowScore;
        }

        if ($override->hasExplicitStepUp) {
            $merged->stepUpDetector = $override->stepUpDetector;
            $merged->hasExplicitStepUp = true;
        }

        if ($override->stepUpMaxAttempts !== null) {
            $merged->stepUpMaxAttempts = $override->stepUpMaxAttempts;
        }

        if ($override->failMode !== null) {
            $merged->failMode = $override->failMode;
        }

        if ($override->observeOnly !== null) {
            $merged->observeOnly = $override->observeOnly;
        }

        $merged->endpointModes = [...$this->endpointModes, ...$override->endpointModes];

        foreach ($override->endpointOverrides as $endpoint => $callbacks) {
            $merged->endpointOverrides[$endpoint] = [
                ...($this->endpointOverrides[$endpoint] ?? []),
                ...$callbacks,
            ];
        }

        $merged->skipRules = [...$this->skipRules, ...$override->skipRules];
        $merged->hasClosureSkipRule = $this->hasClosureSkipRule || $override->hasClosureSkipRule;

        return $merged;
    }

    public function applyEndpointOverrides(string $endpoint): self
    {
        $callbacks = $this->endpointOverrides[$endpoint] ?? [];
        if ($callbacks === []) {
            return clone $this;
        }

        $clone = clone $this;
        foreach ($callbacks as $callback) {
            $scoped = new self;
            $callback($scoped);
            $clone = $clone->merge($scoped);
        }

        return $clone;
    }

    /**
     * @return array<string, array{weight: float, action: string|null, actions: array<string, string>, config: array<string, mixed>}>
     */
    public function getDetectors(): array
    {
        return $this->detectors;
    }

    /**
     * @return list<string>
     */
    public function getDetectorNames(): array
    {
        return array_keys($this->detectors);
    }

    public function hasExplicitDetectors(): bool
    {
        return $this->hasExplicitDetectors;
    }

    /**
     * @return list<string>
     */
    public function getRemovedDetectors(): array
    {
        return $this->removedDetectors;
    }

    public function getStrategy(): ?BotStrategy
    {
        return $this->strategy;
    }

    public function getBlockBelow(): ?float
    {
        return $this->blockBelow;
    }

    public function getChallengeBelow(): ?float
    {
        return $this->challengeBelow;
    }

    public function getOnLowScore(): ?BotLowScorePolicy
    {
        return $this->onLowScore;
    }

    public function getStepUpDetector(): ?string
    {
        return $this->stepUpDetector;
    }

    public function hasExplicitStepUp(): bool
    {
        return $this->hasExplicitStepUp;
    }

    public function getStepUpMaxAttempts(): ?int
    {
        return $this->stepUpMaxAttempts;
    }

    public function getFailMode(): ?BotFailMode
    {
        return $this->failMode;
    }

    /**
     * @return array<string, BotProtectionMode>
     */
    public function getEndpointModes(): array
    {
        return $this->endpointModes;
    }

    /**
     * @return list<BotSkipRuleContract>
     */
    public function getSkipRules(): array
    {
        return $this->skipRules;
    }

    public function hasClosureSkipRules(): bool
    {
        return $this->hasClosureSkipRule;
    }

    public function getObserveOnly(): ?bool
    {
        return $this->observeOnly;
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

use Eidos\Forms\Contracts\BotSkipRuleContract;

final readonly class ResolvedBotStack
{
    /**
     * @param  list<array{name: string, driver: string, weight: float, expectedAction: string|null, actions: array<string, string>, config: array<string, mixed>}>  $detectors
     * @param  array<string, BotProtectionMode>  $endpoints
     * @param  list<BotSkipRuleContract>  $skipRules
     * @param  list<string>  $skipAbilities
     * @param  list<string>  $skipTrustedIps
     */
    public function __construct(
        public string $endpoint,
        public BotProtectionMode $mode,
        public array $detectors,
        public BotStrategy $strategy = BotStrategy::AnyFails,
        public float $blockBelow = 0.3,
        public float $challengeBelow = 0.5,
        public BotLowScorePolicy $onLowScore = BotLowScorePolicy::Block,
        public ?string $stepUpDetector = null,
        public int $stepUpMaxAttempts = 3,
        public BotFailMode $failMode = BotFailMode::Closed,
        public bool $observeOnly = false,
        public array $endpoints = [],
        public array $skipRules = [],
        public bool $skipAuthenticated = false,
        public array $skipAbilities = [],
        public array $skipTrustedIps = [],
        public bool $escalationEnabled = false,
        public int $escalationMaxBlocks = 5,
        public int $escalationDecaySeconds = 600,
        public string $escalationThen = 'challenge',
        public int $maxPayloadBytes = 8192,
        public int $maxTokenLength = 4096,
        public int $clearanceTtlSeconds = 900,
        public bool $hasClosureSkipRule = false,
        public bool $autoResubmit = true,
    ) {}

    public function isEnabled(): bool
    {
        return $this->mode !== BotProtectionMode::Off && $this->detectors !== [];
    }

    /**
     * @return list<string>
     */
    public function detectorNames(): array
    {
        $names = [];
        foreach ($this->detectors as $detector) {
            $names[] = $detector['name'];
        }

        return $names;
    }

    public function hasDetector(string $name): bool
    {
        foreach ($this->detectors as $detector) {
            if ($detector['name'] === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{name: string, driver: string, weight: float, expectedAction: string|null, actions: array<string, string>, config: array<string, mixed>}|null
     */
    public function detectorEntry(string $name): ?array
    {
        foreach ($this->detectors as $detector) {
            if ($detector['name'] === $name) {
                return $detector;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function clearanceScopes(): array
    {
        $scopes = [];
        foreach ($this->endpoints as $endpoint => $mode) {
            if ($mode === BotProtectionMode::Clearance) {
                $scopes[] = $endpoint;
            }
        }

        return $scopes;
    }
}

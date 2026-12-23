<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Carbon\CarbonImmutable;
use Eidos\Forms\BotDetection\BotDecision;
use Eidos\Forms\BotDetection\BotStrategy;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class BotVerdictRecorded implements ShouldDispatchAfterCommit
{
    /**
     * @param  list<string>  $detectors
     */
    public function __construct(
        public string $formKey,
        public string $formClass,
        public int|string|null $tenantId,
        public string $endpoint,
        public BotDecision $decision,
        public BotStrategy $strategy,
        public ?float $score,
        public array $detectors,
        public ?string $primaryReason,
        public bool $flagged,
        public bool $degraded,
        public bool $observed,
        public bool $steppedUp,
        public string $ipHash,
        public CarbonImmutable $occurredAt,
    ) {}

    /**
     * Return a redacted payload containing zero raw tokens, raw IPs, or PII.
     *
     * @return array{
     *     form_key: string,
     *     form_class: string,
     *     tenant_id: int|string|null,
     *     endpoint: string,
     *     decision: string,
     *     strategy: string,
     *     score: float|null,
     *     detectors: list<string>,
     *     primary_reason: string|null,
     *     flagged: bool,
     *     degraded: bool,
     *     observed: bool,
     *     stepped_up: bool,
     *     ip_hash: string,
     *     occurred_at: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'form_key' => $this->formKey,
            'form_class' => $this->formClass,
            'tenant_id' => $this->tenantId,
            'endpoint' => $this->endpoint,
            'decision' => $this->decision->value,
            'strategy' => $this->strategy->value,
            'score' => $this->score,
            'detectors' => $this->detectors,
            'primary_reason' => $this->primaryReason,
            'flagged' => $this->flagged,
            'degraded' => $this->degraded,
            'observed' => $this->observed,
            'stepped_up' => $this->steppedUp,
            'ip_hash' => $this->ipHash,
            'occurred_at' => $this->occurredAt->toIso8601String(),
        ];
    }
}

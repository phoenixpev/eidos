<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

final readonly class BotDetectionResult
{
    /**
     * @param  list<BotVerdict>  $verdicts
     */
    public function __construct(
        public BotDecision $decision,
        public array $verdicts,
        public BotStrategy $strategy,
        public string $endpoint,
        public ?float $aggregateScore = null,
        public bool $flagged = false,
        public bool $degraded = false,
        public bool $observed = false,
        public bool $skipped = false,
        public ?string $skipReason = null,
        public bool $steppedUp = false,
        public ?BotDecision $recordedDecision = null,
    ) {}

    public static function skipped(
        string $endpoint,
        string $reason,
        BotStrategy $strategy = BotStrategy::AnyFails,
    ): self {
        return new self(
            decision: BotDecision::Allow,
            verdicts: [],
            strategy: $strategy,
            endpoint: $endpoint,
            skipped: true,
            skipReason: $reason,
        );
    }

    public static function disabled(string $endpoint): self
    {
        return self::skipped($endpoint, 'disabled');
    }

    public function allowed(): bool
    {
        return $this->decision === BotDecision::Allow;
    }

    public function effectiveRecordedDecision(): BotDecision
    {
        return $this->recordedDecision ?? $this->decision;
    }

    public function primaryReason(): ?string
    {
        if ($this->skipped) {
            return $this->skipReason;
        }

        foreach ($this->verdicts as $verdict) {
            if ($verdict->outcome !== BotOutcome::Pass) {
                $reason = $verdict->primaryReason();
                if ($reason !== null) {
                    return $reason;
                }
            }
        }

        foreach ($this->verdicts as $verdict) {
            $reason = $verdict->primaryReason();
            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }

    public function scoreFor(string $detector): ?float
    {
        foreach ($this->verdicts as $verdict) {
            if ($verdict->detector === $detector) {
                return $verdict->score;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function detectorNames(): array
    {
        $names = [];
        foreach ($this->verdicts as $verdict) {
            if (! in_array($verdict->detector, $names, true)) {
                $names[] = $verdict->detector;
            }
        }

        return $names;
    }

    public function summaryScore(): ?float
    {
        if ($this->aggregateScore !== null) {
            return $this->aggregateScore;
        }

        foreach ($this->verdicts as $verdict) {
            if ($verdict->score !== null) {
                return $verdict->score;
            }
        }

        return null;
    }

    public function totalLatencyMs(): int
    {
        $total = 0;
        foreach ($this->verdicts as $verdict) {
            $total += $verdict->latencyMs;
        }

        return $total;
    }

    /**
     * Return a safe non-PII summary for form_submissions.meta.bot, events, and telemetry.
     *
     * @return array<string, mixed>
     */
    public function toSummary(): array
    {
        $verdictSummaries = [];
        $assessmentId = null;

        foreach ($this->verdicts as $verdict) {
            $verdictSummaries[] = [
                'detector' => $verdict->detector,
                'driver' => $verdict->driver,
                'outcome' => $verdict->outcome->value,
                'score' => $verdict->score,
                'reasons' => $verdict->reasons,
                'latencyMs' => $verdict->latencyMs,
            ];

            if ($assessmentId === null) {
                $rawAssessment = $verdict->meta['assessment'] ?? null;
                if (is_string($rawAssessment) && $rawAssessment !== '') {
                    $assessmentId = $rawAssessment;
                }
            }
        }

        $summary = [
            'decision' => $this->decision->value,
            'score' => $this->summaryScore(),
            'detectors' => $this->detectorNames(),
            'primary_reason' => $this->primaryReason(),
            'observed' => $this->observed,
            'degraded' => $this->degraded,
            'endpoint' => $this->endpoint,
            'strategy' => $this->strategy->value,
            'flagged' => $this->flagged,
            'skipped' => $this->skipped,
            'steppedUp' => $this->steppedUp,
            'verdicts' => $verdictSummaries,
        ];

        if ($this->skipReason !== null) {
            $summary['skipReason'] = $this->skipReason;
        }

        if ($assessmentId !== null) {
            $summary['assessment_id'] = $assessmentId;
        }

        return $summary;
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Carbon\CarbonImmutable;
use Eidos\Forms\BotDetection\BotErrorKind;
use Eidos\Forms\BotDetection\BotFailMode;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class BotDetectionDegraded implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $formKey,
        public int|string|null $tenantId,
        public string $detector,
        public BotErrorKind $kind,
        public BotFailMode $appliedMode,
        public CarbonImmutable $occurredAt,
    ) {}

    /**
     * Return a redacted payload containing zero raw tokens, raw IPs, or PII.
     *
     * @return array{
     *     form_key: string,
     *     tenant_id: int|string|null,
     *     detector: string,
     *     kind: string,
     *     applied_mode: string,
     *     occurred_at: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'form_key' => $this->formKey,
            'tenant_id' => $this->tenantId,
            'detector' => $this->detector,
            'kind' => $this->kind->value,
            'applied_mode' => $this->appliedMode->value,
            'occurred_at' => $this->occurredAt->toIso8601String(),
        ];
    }
}

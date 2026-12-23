<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Carbon\CarbonImmutable;
use Eidos\Forms\BotDetection\BotDetectionResult;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class BotDetected implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $formKey,
        public string $formClass,
        public int|string|null $tenantId,
        public string $endpoint,
        public BotDetectionResult $result,
        public int|string|null $userId,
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
     *     result: array<string, mixed>,
     *     user_id: int|string|null,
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
            'result' => $this->result->toSummary(),
            'user_id' => $this->userId,
            'ip_hash' => $this->ipHash,
            'occurred_at' => $this->occurredAt->toIso8601String(),
        ];
    }
}

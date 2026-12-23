<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class OfflineSubmissionReplayed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $formKey,
        public ?string $submissionId,
        public ?string $reference,
        public int $tokenIssuedAt,
        public ?CarbonImmutable $clientCapturedAt,
        public int $replayDelaySeconds,
        public int|string|null $tenantId = null,
        public bool $idempotentReplay = false,
    ) {}

    /**
     * @return array<string, int|string|bool|null>
     */
    public function toArray(): array
    {
        return [
            'form_key' => $this->formKey,
            'submission_id' => $this->submissionId,
            'reference' => $this->reference,
            'token_issued_at' => $this->tokenIssuedAt,
            'client_captured_at' => $this->clientCapturedAt?->toIso8601ZuluString(),
            'replay_delay_seconds' => $this->replayDelaySeconds,
            'tenant_id' => $this->tenantId !== null ? (string) $this->tenantId : null,
            'idempotent_replay' => $this->idempotentReplay,
        ];
    }
}

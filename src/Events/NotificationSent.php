<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class NotificationSent implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $logId,
        public string $formKey,
        public ?string $submissionId,
        public string $ruleKey,
        public string $trigger,
        public string $channel,
        public string $category,
        public int $attempts,
        public string $sentAt,
        public ?string $tenantId = null,
    ) {}

    /**
     * Return a redacted, zero-PII payload safe for logs and telemetry.
     *
     * @return array{
     *     log_id: string,
     *     form_key: string,
     *     submission_id: string|null,
     *     rule_key: string,
     *     trigger: string,
     *     channel: string,
     *     category: string,
     *     attempts: int,
     *     sent_at: string,
     *     tenant_id: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'log_id' => $this->logId,
            'form_key' => $this->formKey,
            'submission_id' => $this->submissionId,
            'rule_key' => $this->ruleKey,
            'trigger' => $this->trigger,
            'channel' => $this->channel,
            'category' => $this->category,
            'attempts' => $this->attempts,
            'sent_at' => $this->sentAt,
            'tenant_id' => $this->tenantId,
        ];
    }
}

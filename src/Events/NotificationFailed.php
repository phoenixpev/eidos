<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class NotificationFailed implements ShouldDispatchAfterCommit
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
        public ?string $errorClass = null,
        public ?string $errorCode = null,
        public ?string $tenantId = null,
    ) {}

    /**
     * Return a redacted, zero-PII/zero-secret payload safe for logs and alerting.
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
     *     error_class: string|null,
     *     error_code: string|null,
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
            'error_class' => $this->errorClass,
            'error_code' => $this->errorCode,
            'tenant_id' => $this->tenantId,
        ];
    }
}

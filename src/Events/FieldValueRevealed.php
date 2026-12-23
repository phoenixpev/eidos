<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Eidos\Forms\Privacy\Models\FormFieldAccessLog;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class FieldValueRevealed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormFieldAccessLog $accessLog,
    ) {}

    /**
     * Redacted zero-PII payload (never includes plaintext value, reason, or raw IP).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'access_log_id' => $this->accessLog->id,
            'tenant_id' => $this->accessLog->tenant_id,
            'form_key' => $this->accessLog->form_key,
            'submission_id' => $this->accessLog->submission_id,
            'field_path' => $this->accessLog->field_path,
            'action' => $this->accessLog->action,
            'pii_categories' => $this->accessLog->pii_categories,
            'viewer_type' => $this->accessLog->viewer_type,
            'viewer_id' => $this->accessLog->viewer_id,
        ];
    }
}

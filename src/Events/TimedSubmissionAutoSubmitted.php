<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class TimedSubmissionAutoSubmitted implements ShouldDispatchAfterCommit
{
    /**
     * @param  list<string>  $droppedPaths
     */
    public function __construct(
        public string $timerId,
        public string $formKey,
        public array $droppedPaths = [],
        public bool $finalizedFromAutosave = false,
        public ?string $tenantId = null,
    ) {}

    /**
     * Redacted payload containing dropped field paths only (never values).
     *
     * @return array<string, string|bool|list<string>|null>
     */
    public function toArray(): array
    {
        return [
            'timer_id' => $this->timerId,
            'form_key' => $this->formKey,
            'dropped_paths' => $this->droppedPaths,
            'finalized_from_autosave' => $this->finalizedFromAutosave,
            'tenant_id' => $this->tenantId,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class TimedStepCommitted implements ShouldDispatchAfterCommit
{
    /**
     * @param  list<string>  $committedPaths
     */
    public function __construct(
        public string $timerId,
        public string $formKey,
        public string $scope,
        public array $committedPaths = [],
        public ?string $tenantId = null,
    ) {}

    /**
     * Redacted payload containing committed paths only (never raw step values).
     *
     * @return array<string, string|list<string>|null>
     */
    public function toArray(): array
    {
        return [
            'timer_id' => $this->timerId,
            'form_key' => $this->formKey,
            'scope' => $this->scope,
            'committed_paths' => $this->committedPaths,
            'tenant_id' => $this->tenantId,
        ];
    }
}

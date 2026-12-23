<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DuplicateSuspected implements ShouldDispatchAfterCommit
{
    /**
     * @param  list<array{key: int|string, score: float}>  $candidates
     */
    public function __construct(
        public string $formKey,
        public int|string|null $tenantId,
        public ?string $submissionId,
        public string $field,
        public array $candidates = [],
    ) {}

    /**
     * Return a redacted payload containing zero raw field values, candidate labels, or PII.
     *
     * @return array{
     *     form_key: string,
     *     tenant_id: int|string|null,
     *     submission_id: ?string,
     *     field: string,
     *     candidates: list<array{key: int|string, score: float}>,
     * }
     */
    public function toArray(): array
    {
        $sanitizedCandidates = [];
        foreach ($this->candidates as $candidate) {
            $sanitizedCandidates[] = [
                'key' => $candidate['key'],
                'score' => $candidate['score'],
            ];
        }

        return [
            'form_key' => $this->formKey,
            'tenant_id' => $this->tenantId,
            'submission_id' => $this->submissionId,
            'field' => $this->field,
            'candidates' => $sanitizedCandidates,
        ];
    }
}

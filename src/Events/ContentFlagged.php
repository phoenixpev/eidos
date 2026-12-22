<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class ContentFlagged implements ShouldDispatchAfterCommit
{
    /**
     * @param  list<array{field: string, category: string, score: float, moderator: string}>  $flags
     */
    public function __construct(
        public string $formKey,
        public int|string|null $tenantId,
        public ?string $submissionId = null,
        public array $flags = [],
    ) {}

    /**
     * Return a redacted payload containing zero raw content, matched terms, spans, or PII.
     *
     * @return array{
     *     form_key: string,
     *     tenant_id: int|string|null,
     *     submission_id: ?string,
     *     flags: list<array{field: string, category: string, score: float, moderator: string}>,
     * }
     */
    public function toArray(): array
    {
        $sanitizedFlags = [];
        foreach ($this->flags as $flag) {
            $sanitizedFlags[] = [
                'field' => $flag['field'],
                'category' => $flag['category'],
                'score' => $flag['score'],
                'moderator' => $flag['moderator'],
            ];
        }

        return [
            'form_key' => $this->formKey,
            'tenant_id' => $this->tenantId,
            'submission_id' => $this->submissionId,
            'flags' => $sanitizedFlags,
        ];
    }
}

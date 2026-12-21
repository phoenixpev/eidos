<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

final readonly class FormSubmitted
{
    /**
     * @param  array<string, mixed>  $redactedData  Non-secret payload masked via Redactor.
     */
    public function __construct(
        public string $formId,
        public string $formClass,
        public string $ownerKey,
        public int|string|null $subjectId,
        public string $idempotencyKey,
        public ?string $actionName = null,
        public array $redactedData = [],
        public int|string|null $tenantId = null,
        public ?string $source = null,
        public ?int $durationMs = null,
        public ?string $transport = null,
    ) {}
}

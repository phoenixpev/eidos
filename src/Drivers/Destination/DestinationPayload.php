<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Destination;

final readonly class DestinationPayload
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @param  list<string>  $excludedFields
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $formId,
        public string $formClass,
        public int $formVersion,
        public array $data,
        public array $changes,
        public string $idempotencyKey,
        public string $ownerKey,
        public int|string|null $tenantId = null,
        public ?string $subjectType = null,
        public int|string|null $subjectId = null,
        public ?string $actionName = null,
        public array $excludedFields = [],
        public array $meta = [],
    ) {}
}

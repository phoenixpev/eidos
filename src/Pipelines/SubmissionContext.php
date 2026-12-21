<?php

declare(strict_types=1);

namespace Eidos\Forms\Pipelines;

use Eidos\Forms\Forms\AbstractForm;
use Illuminate\Database\Eloquent\Model;

final class SubmissionContext
{
    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly AbstractForm $form,
        public mixed $data,
        public readonly array $validated,
        public readonly array $changes,
        public ?Model $record,
        public readonly int|string|null $tenantId,
        public readonly string $ownerKey,
        public readonly string $idempotencyKey,
        public readonly ?string $actionName = null,
        public mixed $result = null,
        public array $meta = [],
    ) {}
}

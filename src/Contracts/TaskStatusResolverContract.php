<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Forms\AbstractForm;

interface TaskStatusResolverContract
{
    /**
     * Recompute authoritative task-list statuses from form values and untrusted client claims.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, array{
     *     status?: string,
     *     markedComplete?: bool,
     *     validatedHash?: string|null,
     *     completedAt?: string|null,
     * }>  $claimed
     * @return array<string, array{
     *     status: string,
     *     markedComplete: bool,
     *     validatedHash: string|null,
     *     completedAt: string|null,
     * }>
     */
    public function resolve(AbstractForm $form, array $values, array $claimed): array;
}

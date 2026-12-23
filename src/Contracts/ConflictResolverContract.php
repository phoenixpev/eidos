<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Forms\AbstractForm;
use Illuminate\Database\Eloquent\Model;

interface ConflictResolverContract
{
    /**
     * Compute a three-way field-level diff between client edits (`$mine`), base values, and `$fresh`.
     *
     * @param  array<string, mixed>  $mine
     * @param  array<string, mixed>  $base
     * @return array{
     *     fields: list<array{
     *         path: string,
     *         label: string,
     *         mine: mixed,
     *         theirs: mixed,
     *         base: mixed,
     *         status: string,
     *     }>,
     *     hasConflicts: bool,
     *     autoMerged?: array<string, mixed>,
     * }
     */
    public function diff(AbstractForm $form, Model $fresh, array $mine, array $base): array;

    /**
     * Apply the resolution map (`'mine'` | `'theirs'`) over `$mine` before validation.
     *
     * @param  array<string, mixed>  $mine
     * @param  array<string, 'mine'|'theirs'>  $resolution
     * @return array<string, mixed>
     */
    public function apply(AbstractForm $form, Model $fresh, array $mine, array $resolution): array;
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Forms\AbstractForm;

interface SchemaSnapshotterContract
{
    /**
     * Compile a form's static schema layer without evaluating authorization.
     *
     * @return array{
     *     formKey: string,
     *     formClass: class-string<AbstractForm>,
     *     variant: string,
     *     version: int,
     *     schemaHash: string,
     *     content: array<string, mixed>,
     *     meta: array<string, mixed>,
     * }
     */
    public function snapshot(AbstractForm $form, string $variant = 'default'): array;

    /**
     * Snapshot all declared variants for the given form class, keyed by variant name.
     *
     * @param  class-string<AbstractForm>  $formClass
     * @return array<string, array{
     *     formKey: string,
     *     formClass: class-string<AbstractForm>,
     *     variant: string,
     *     version: int,
     *     schemaHash: string,
     *     content: array<string, mixed>,
     *     meta: array<string, mixed>,
     * }>
     */
    public function snapshotAllVariants(string $formClass): array;
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Access\FormAccessContext;
use Eidos\Forms\Access\FormAccessState;

interface FormAccessGateContract
{
    public function key(): string;

    public function resolve(FormAccessContext $context): FormAccessState;

    /**
     * Public, secret-free descriptor for the locked view.
     *
     * @return array<string, mixed>
     */
    public function lockedDescriptor(FormAccessContext $context): array;
}

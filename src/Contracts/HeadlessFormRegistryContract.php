<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Forms\AbstractForm;

interface HeadlessFormRegistryContract
{
    /**
     * Return all forms enabled for headless transport, keyed by formKey.
     *
     * @return array<string, class-string<AbstractForm>>
     */
    public function all(): array;

    /**
     * Resolve a headless-enabled form class by its formKey, or null when unavailable.
     *
     * @return class-string<AbstractForm>|null
     */
    public function resolve(string $formKey): ?string;
}

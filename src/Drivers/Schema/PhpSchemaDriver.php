<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Schema;

use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\SchemaDriverContract;
use Eidos\Forms\Forms\AbstractForm;

final class PhpSchemaDriver implements SchemaDriverContract
{
    public function name(): string
    {
        return 'php';
    }

    /**
     * @return list<NodeContract>
     */
    public function resolve(AbstractForm $form, int|string|null $tenantId = null): array
    {
        return $form->resolvedSchema();
    }

    public function fingerprint(AbstractForm $form, int|string|null $tenantId = null): string
    {
        return hash('sha256', implode('|', [
            'php',
            $form::class,
            $form->id(),
            'v'.$form->version(),
        ]));
    }
}

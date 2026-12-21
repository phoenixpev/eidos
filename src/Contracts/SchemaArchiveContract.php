<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Schema\History\ArchivedSchema;

interface SchemaArchiveContract
{
    /**
     * Compute the canonical 64-character lowercase hex SHA-256 schema hash for a form.
     */
    public function hash(AbstractForm $form): string;

    /**
     * Ensure the form's static compiled schema is archived immutably and return its hash.
     */
    public function ensure(AbstractForm $form): string;

    /**
     * Retrieve an archived schema version by its 64-character lowercase hex hash.
     */
    public function find(string $schemaHash): ?ArchivedSchema;
}

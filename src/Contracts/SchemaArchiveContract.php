<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Schema\History\ArchivedSchema;

/**
 * Contract for archiving compiled static form schemas and resolving archive snapshot hashes.
 *
 * Schema hash domains (NOT interchangeable):
 * - {@see self::ensure()} / {@see self::hash()} produce the **archive snapshot hash**
 *   (presentation-inclusive). This is the canonical source for all DB `schema_hash` columns
 *   referencing `form_schema_versions`: `form_submissions`, `form_drafts`, `form_autosaves`,
 *   `form_revisions`, and `form_consent_snapshots`.
 * - `SchemaSerializer::computeSchemaHash()` produces the **runtime wire/blueprint drift hash**
 *   (minimal nodes) and MUST NOT be used interchangeably with `form_schema_versions.schema_hash`.
 */
interface SchemaArchiveContract
{
    /**
     * Compute the canonical 64-character lowercase hex SHA-256 archive snapshot hash for a form
     * (presentation-inclusive; matches `form_schema_versions.schema_hash`, NOT `SchemaSerializer::computeSchemaHash()`).
     */
    public function hash(AbstractForm $form): string;

    /**
     * Ensure the form's static compiled schema is archived immutably and return its archive snapshot hash
     * (canonical value for DB `schema_hash` columns referencing `form_schema_versions`).
     */
    public function ensure(AbstractForm $form): string;

    /**
     * Retrieve an archived schema version by its 64-character lowercase hex archive snapshot hash.
     */
    public function find(string $schemaHash): ?ArchivedSchema;
}

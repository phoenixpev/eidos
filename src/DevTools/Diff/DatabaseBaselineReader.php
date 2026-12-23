<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Diff;

use Eidos\Forms\DevTools\Snapshot\SchemaSnapshot;
use Eidos\Forms\Models\FormSchemaVersion;
use Illuminate\Support\Facades\Schema;
use JsonException;
use RuntimeException;

final class DatabaseBaselineReader
{
    public function readLatest(string $formKey, string $formClass, string $variant = 'default'): ?SchemaSnapshot
    {
        $table = (new FormSchemaVersion)->getTable();
        if (! Schema::hasTable($table)) {
            throw new RuntimeException("baseline.database_unavailable: Table [{$table}] does not exist.");
        }

        /** @var FormSchemaVersion|null $record */
        $record = FormSchemaVersion::query()
            ->where('form_key', $formKey)
            ->orderByDesc('form_version')
            ->orderByDesc('id')
            ->first();

        if ($record === null) {
            return null;
        }

        try {
            $decoded = json_decode($record->compiled_schema, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException(
                "Corrupt compiled_schema JSON in [{$table}] for [{$formKey}]: {$exception->getMessage()}",
                previous: $exception,
            );
        }

        if (! is_array($decoded)) {
            throw new RuntimeException("Corrupt compiled_schema payload in [{$table}] for [{$formKey}].");
        }

        /** @var array<string, mixed> $compiled */
        $compiled = $decoded;
        $compiled['formKey'] ??= $record->form_key;
        $compiled['version'] ??= $record->form_version;
        $compiled['schemaHash'] ??= $record->schema_hash;

        return SchemaSnapshot::fromCompiledSchema($compiled, $formClass, $variant);
    }
}

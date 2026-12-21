<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Schema;

use Eidos\Forms\Contracts\SchemaDriverContract;
use Eidos\Forms\FormBuilderRegistry;
use Illuminate\Support\Manager;

final class SchemaManager extends Manager
{
    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.schema.driver', 'php');

        return is_string($driver) && $driver !== '' ? $driver : 'php';
    }

    public function createPhpDriver(): SchemaDriverContract
    {
        return new PhpSchemaDriver;
    }

    public function createDatabaseDriver(): SchemaDriverContract
    {
        $resolver = $this->container->make('db');

        $table = $this->config->get('form-builder.schema.table', 'form_schema_definitions');
        $tableName = is_string($table) && $table !== '' ? $table : 'form_schema_definitions';

        $allowGlobalFallback = $this->config->get('form-builder.schema.allow_global_fallback', true);

        return new DatabaseSchemaDriver(
            connection: $resolver,
            hydrator: $this->resolveHydrator(),
            table: $tableName,
            allowGlobalFallback: $allowGlobalFallback === true,
        );
    }

    private function resolveHydrator(): SchemaDefinitionHydrator
    {
        if ($this->container->bound(SchemaDefinitionHydrator::class)) {
            return $this->container->make(SchemaDefinitionHydrator::class);
        }

        $registry = $this->container->bound(FormBuilderRegistry::class)
            ? $this->container->make(FormBuilderRegistry::class)
            : null;

        return new SchemaDefinitionHydrator(
            registry: $registry,
            allowedRelationships: $this->readStringList('form-builder.schema.allowed_relationships'),
            allowedDisks: $this->readStringList('form-builder.schema.allowed_disks'),
        );
    }

    /**
     * @return list<string>
     */
    private function readStringList(string $key): array
    {
        $raw = $this->config->get($key, []);
        if (! is_array($raw)) {
            return [];
        }

        $items = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $items[] = trim($entry);
            }
        }

        return $items;
    }
}

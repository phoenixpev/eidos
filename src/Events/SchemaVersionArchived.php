<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

final readonly class SchemaVersionArchived
{
    public function __construct(
        public string $schemaHash,
        public string $formKey,
        public int $formVersion,
    ) {}

    /**
     * Return a zero-PII representation safe for logs and telemetry.
     *
     * @return array{schema_hash: string, form_key: string, form_version: int}
     */
    public function toArray(): array
    {
        return [
            'schema_hash' => $this->schemaHash,
            'form_key' => $this->formKey,
            'form_version' => $this->formVersion,
        ];
    }
}

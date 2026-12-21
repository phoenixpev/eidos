<?php

declare(strict_types=1);

namespace Eidos\Forms\Schema\History;

use Carbon\CarbonImmutable;
use Eidos\Forms\Models\FormSchemaVersion;
use RuntimeException;

final readonly class ArchivedSchema
{
    private const GZIP_PREFIX = 'gz:';

    /**
     * @param  array<string, mixed>  $compiledSchema
     */
    public function __construct(
        public int $id,
        public string $schemaHash,
        public ?string $tenantId,
        public string $formKey,
        public ?string $formClass,
        public int $formVersion,
        public string $packageVersion,
        public int $formatVersion,
        public string $locale,
        public array $compiledSchema,
        public int $sizeBytes,
        public CarbonImmutable $firstSeenAt,
    ) {}

    public static function fromModel(FormSchemaVersion $model): self
    {
        $rawSchema = $model->compiled_schema;
        $json = self::decodePayload($rawSchema);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new RuntimeException("Archived schema [{$model->schema_hash}] did not decode to a JSON object.");
        }

        /** @var array<string, mixed> $compiledSchema */
        $compiledSchema = $decoded;
        $firstSeen = $model->first_seen_at ?? CarbonImmutable::now('UTC');

        return new self(
            id: $model->id,
            schemaHash: $model->schema_hash,
            tenantId: $model->tenant_id,
            formKey: $model->form_key,
            formClass: $model->form_class,
            formVersion: $model->form_version,
            packageVersion: $model->package_version,
            formatVersion: $model->format_version,
            locale: $model->locale,
            compiledSchema: $compiledSchema,
            sizeBytes: $model->size_bytes,
            firstSeenAt: $firstSeen,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'schemaHash' => $this->schemaHash,
            'tenantId' => $this->tenantId,
            'formKey' => $this->formKey,
            'formClass' => $this->formClass,
            'formVersion' => $this->formVersion,
            'packageVersion' => $this->packageVersion,
            'formatVersion' => $this->formatVersion,
            'locale' => $this->locale,
            'compiledSchema' => $this->compiledSchema,
            'sizeBytes' => $this->sizeBytes,
            'firstSeenAt' => $this->firstSeenAt->toIso8601String(),
        ];
    }

    private static function decodePayload(string $stored): string
    {
        if (! str_starts_with($stored, self::GZIP_PREFIX)) {
            return $stored;
        }

        $compressed = base64_decode(substr($stored, strlen(self::GZIP_PREFIX)), true);
        if ($compressed === false) {
            throw new RuntimeException('Failed to base64-decode compressed archived schema payload.');
        }

        $decoded = gzdecode($compressed);
        if ($decoded === false) {
            throw new RuntimeException('Failed to gunzip compressed archived schema payload.');
        }

        return $decoded;
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class TemplateStore
{
    private readonly string $table;

    public function __construct(
        private readonly ConnectionResolverInterface $db,
        string $table = 'form_templates',
    ) {
        $this->table = $table !== '' ? $table : 'form_templates';
    }

    public function tableName(): string
    {
        return $this->table;
    }

    /**
     * @return list<object>
     */
    public function listForScope(
        int|string|null $tenantId,
        string $formKey,
        string $ownerKey,
        bool $allowShared,
    ): array {
        $query = $this->applyVisibleScope(
            query: $this->connection()->table($this->table),
            tenantId: $tenantId,
            formKey: $formKey,
            ownerKey: $ownerKey,
            allowShared: $allowShared,
        );

        $collection = $query
            ->orderByDesc('updated_at')
            ->orderByDesc('created_at')
            ->get();

        $rows = [];
        foreach ($collection as $item) {
            $rows[] = $item;
        }

        return $rows;
    }

    public function findVisible(
        string $templateId,
        int|string|null $tenantId,
        string $formKey,
        string $ownerKey,
        bool $allowShared,
    ): ?object {
        if (! Str::isUuid($templateId)) {
            return null;
        }

        return $this->applyVisibleScope(
            query: $this->connection()->table($this->table),
            tenantId: $tenantId,
            formKey: $formKey,
            ownerKey: $ownerKey,
            allowShared: $allowShared,
        )
            ->where('id', $templateId)
            ->first();
    }

    public function countByOwner(int|string|null $tenantId, string $formKey, string $ownerKey): int
    {
        return $this->applyTenantScope($this->connection()->table($this->table), $tenantId)
            ->where('form_key', $formKey)
            ->where('owner_key', $ownerKey)
            ->count();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function create(
        int|string|null $tenantId,
        string $formKey,
        string $ownerKey,
        string $name,
        ?string $description,
        bool $isShared,
        int $version,
        array $payload,
    ): object {
        return $this->insertRow(
            connection: $this->connection(),
            tenantId: $tenantId,
            formKey: $formKey,
            ownerKey: $ownerKey,
            name: $name,
            description: $description,
            isShared: $isShared,
            version: $version,
            payload: $payload,
        );
    }

    /**
     * Atomically verify the owner template quota and insert a new row inside a transaction.
     * Returns null when the owner has already reached $maxPerOwner.
     *
     * @param  array<string, mixed>  $payload
     */
    public function createWithinLimit(
        int|string|null $tenantId,
        string $formKey,
        string $ownerKey,
        string $name,
        ?string $description,
        bool $isShared,
        int $version,
        array $payload,
        int $maxPerOwner,
    ): ?object {
        $limit = max(0, $maxPerOwner);
        $connection = $this->connection();

        /** @var object|null $created */
        $created = $connection->transaction(function () use (
            $connection,
            $tenantId,
            $formKey,
            $ownerKey,
            $name,
            $description,
            $isShared,
            $version,
            $payload,
            $limit,
        ): ?object {
            $existingIds = $this->applyTenantScope($connection->table($this->table), $tenantId)
                ->where('form_key', $formKey)
                ->where('owner_key', $ownerKey)
                ->select('id')
                ->lockForUpdate()
                ->get();

            if ($existingIds->count() >= $limit) {
                return null;
            }

            return $this->insertRow(
                connection: $connection,
                tenantId: $tenantId,
                formKey: $formKey,
                ownerKey: $ownerKey,
                name: $name,
                description: $description,
                isShared: $isShared,
                version: $version,
                payload: $payload,
            );
        });

        return $created;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function insertRow(
        ConnectionInterface $connection,
        int|string|null $tenantId,
        string $formKey,
        string $ownerKey,
        string $name,
        ?string $description,
        bool $isShared,
        int $version,
        array $payload,
    ): object {
        $id = Str::orderedUuid()->toString();
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        $insertRow = [
            'id' => $id,
            'tenant_id' => $tenantId !== null ? (string) $tenantId : null,
            'form_key' => $formKey,
            'owner_key' => $ownerKey,
            'name' => $name,
            'description' => $description,
            'is_shared' => $isShared,
            'version' => $version,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $connection->table($this->table)->insert($insertRow);

        return $connection->table($this->table)->where('id', $id)->first() ?? (object) $insertRow;
    }

    public function deleteOwned(
        string $templateId,
        int|string|null $tenantId,
        string $formKey,
        string $ownerKey,
    ): bool {
        if (! Str::isUuid($templateId)) {
            return false;
        }

        $deleted = $this->applyTenantScope($this->connection()->table($this->table), $tenantId)
            ->where('id', $templateId)
            ->where('form_key', $formKey)
            ->where('owner_key', $ownerKey)
            ->delete();

        return $deleted === 1;
    }

    /**
     * Strip unauthorized paths, excluded-from-draft paths, redacted/encrypted/sensitive/password paths,
     * encryption markers, and unknown keys before persisting a reusable template.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function sanitizeForSave(
        AbstractForm $form,
        array $values,
        SchemaSerializer $serializer,
        ?Request $request,
    ): array {
        $serializer->stripUnauthorizedValues($form, $values, $request);

        $pathsToStrip = [];
        foreach ([...$form->getExcludedFromDraftPaths(), ...$form->getRedactedPaths()] as $path) {
            if ($path !== '' && ! in_array($path, $pathsToStrip, true)) {
                $pathsToStrip[] = $path;
            }
        }

        $withoutSensitive = $pathsToStrip !== []
            ? PathResolver::forgetAtPaths($values, $pathsToStrip)
            : $values;

        $withoutMarkers = FieldEncryption::stripMarkers($withoutSensitive);
        /** @var array<string, mixed> $clean */
        $clean = [];
        if (is_array($withoutMarkers)) {
            foreach ($withoutMarkers as $key => $value) {
                if (is_string($key)) {
                    $clean[$key] = $value;
                }
            }
        }

        $hydrated = $form->hydrateDraftPayload($clean, $form->version());

        if ($pathsToStrip !== []) {
            /** @var array<string, mixed> $final */
            $final = PathResolver::forgetAtPaths($hydrated, $pathsToStrip);

            return $final;
        }

        return $hydrated;
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodePayload(object $row): array
    {
        $raw = self::stringProperty($row, 'payload');
        if ($raw === null || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return [];
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public static function formatIsoUtc(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone('UTC')->format(DateTimeInterface::ATOM);
        }

        if (is_string($value) && $value !== '') {
            return CarbonImmutable::parse($value, 'UTC')->setTimezone('UTC')->format(DateTimeInterface::ATOM);
        }

        return null;
    }

    public static function stringProperty(object $row, string $property): ?string
    {
        if (! property_exists($row, $property)) {
            return null;
        }

        $value = $row->{$property};
        if ($value === null) {
            return null;
        }

        return is_string($value) ? $value : (is_scalar($value) ? (string) $value : null);
    }

    public static function intProperty(object $row, string $property, int $default = 1): int
    {
        if (! property_exists($row, $property)) {
            return $default;
        }

        $value = $row->{$property};

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }

    public static function boolProperty(object $row, string $property): bool
    {
        if (! property_exists($row, $property)) {
            return false;
        }

        return (bool) $row->{$property};
    }

    private function applyVisibleScope(
        Builder $query,
        int|string|null $tenantId,
        string $formKey,
        string $ownerKey,
        bool $allowShared,
    ): Builder {
        $this->applyTenantScope($query, $tenantId)
            ->where('form_key', $formKey);

        if ($allowShared) {
            $query->where(static function (Builder $nested) use ($ownerKey): void {
                $nested->where('owner_key', $ownerKey)
                    ->orWhere('is_shared', true);
            });
        } else {
            $query->where('owner_key', $ownerKey);
        }

        return $query;
    }

    private function applyTenantScope(Builder $query, int|string|null $tenantId): Builder
    {
        if ($tenantId === null) {
            return $query->whereNull('tenant_id');
        }

        return $query->where('tenant_id', (string) $tenantId);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection();
    }
}

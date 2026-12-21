<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\Redactor;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class RevisionStore
{
    private readonly string $table;

    private readonly int $defaultMaxPerSubject;

    public function __construct(
        private readonly ConnectionResolverInterface $db,
        string $table = 'form_revisions',
        int $defaultMaxPerSubject = 100,
    ) {
        $this->table = $table !== '' ? $table : 'form_revisions';
        $this->defaultMaxPerSubject = max(1, $defaultMaxPerSubject);
    }

    public function tableName(): string
    {
        return $this->table;
    }

    /**
     * Record a masked submission revision, deduplicated by idempotency key, and prune excess rows.
     *
     * @param  array<string, mixed>  $persistable
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @param  array<string, mixed>|null  $meta
     */
    public function record(
        AbstractForm $form,
        ContextTokenPayload $payload,
        array $persistable,
        array $changes,
        ?string $actionName = null,
        ?string $actorId = null,
        ?array $meta = null,
    ): object {
        $connection = $this->connection();
        $tenantIdString = $payload->tenantId !== null ? (string) $payload->tenantId : null;
        $formKey = $form->id();
        $boundRecord = $form->getRecord();
        $subjectType = $boundRecord !== null ? $boundRecord::class : $payload->subjectType;
        $rawSubjectKey = $boundRecord?->getKey();
        $subjectIdString = is_int($rawSubjectKey) || is_string($rawSubjectKey)
            ? (string) $rawSubjectKey
            : ($payload->subjectId !== null ? (string) $payload->subjectId : null);

        $redactedPaths = $form->getRedactedPaths();
        $maskedPayload = Redactor::redact($persistable, $redactedPaths);
        $strippedPayload = FieldEncryption::stripMarkers($maskedPayload);
        /** @var array<string, mixed> $safePayload */
        $safePayload = is_array($strippedPayload) ? $strippedPayload : [];
        $safeChanges = self::maskChanges($changes, $redactedPaths);

        $configuredMax = $form->getConfig()->getMaxRevisionsPerSubject();
        $maxPerSubject = max(1, $configuredMax > 0 ? $configuredMax : $this->defaultMaxPerSubject);

        /** @var object $result */
        $result = $connection->transaction(function () use (
            $connection,
            $tenantIdString,
            $formKey,
            $subjectType,
            $subjectIdString,
            $payload,
            $form,
            $actionName,
            $actorId,
            $safePayload,
            $safeChanges,
            $meta,
            $maxPerSubject,
        ): object {
            if ($payload->idempotencyKey !== '') {
                $existing = $this->applyTenantScope($connection->table($this->table), $tenantIdString)
                    ->where('form_key', $formKey)
                    ->where('idempotency_key', $payload->idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            $scopeQuery = $this->applyRevisionScope(
                query: $connection->table($this->table),
                tenantId: $tenantIdString,
                formKey: $formKey,
                subjectType: $subjectType,
                subjectId: $subjectIdString,
                ownerKey: $payload->ownerKey,
            );

            $rawMax = $scopeQuery
                ->select('revision_number')
                ->orderByDesc('revision_number')
                ->limit(1)
                ->lockForUpdate()
                ->value('revision_number');
            $nextRevisionNumber = (is_int($rawMax) ? $rawMax : (is_numeric($rawMax) ? (int) $rawMax : 0)) + 1;

            $id = Str::orderedUuid()->toString();
            $now = CarbonImmutable::now('UTC')->toDateTimeString();

            $insertRow = [
                'id' => $id,
                'tenant_id' => $tenantIdString,
                'form_key' => $formKey,
                'subject_type' => $subjectType,
                'subject_id' => $subjectIdString,
                'owner_key' => $payload->ownerKey,
                'actor_id' => $actorId,
                'revision_number' => $nextRevisionNumber,
                'form_version' => $form->version(),
                'action_name' => $actionName,
                'idempotency_key' => $payload->idempotencyKey !== '' ? $payload->idempotencyKey : null,
                'payload' => json_encode($safePayload, JSON_THROW_ON_ERROR),
                'changes' => json_encode($safeChanges, JSON_THROW_ON_ERROR),
                'meta' => $meta !== null ? json_encode($meta, JSON_THROW_ON_ERROR) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $connection->table($this->table)->insert($insertRow);

            $this->pruneScope(
                connection: $connection,
                tenantId: $tenantIdString,
                formKey: $formKey,
                subjectType: $subjectType,
                subjectId: $subjectIdString,
                ownerKey: $payload->ownerKey,
                maxPerSubject: $maxPerSubject,
            );

            return $connection->table($this->table)->where('id', $id)->first() ?? (object) $insertRow;
        });

        return $result;
    }

    /**
     * @return array{
     *     rows: list<object>,
     *     meta: array{currentPage: int, perPage: int, hasMore: bool, total: int},
     * }
     */
    public function paginateForScope(
        int|string|null $tenantId,
        string $formKey,
        ?string $subjectType,
        int|string|null $subjectId,
        string $ownerKey,
        int $page = 1,
        int $perPage = 20,
    ): array {
        $safePage = max(1, $page);
        $safePerPage = max(1, min(50, $perPage));
        $subjectIdString = $subjectId !== null ? (string) $subjectId : null;

        $baseQuery = $this->applyRevisionScope(
            query: $this->connection()->table($this->table),
            tenantId: $tenantId,
            formKey: $formKey,
            subjectType: $subjectType,
            subjectId: $subjectIdString,
            ownerKey: $ownerKey,
        );

        $total = (clone $baseQuery)->count();
        $collection = $baseQuery
            ->orderByDesc('revision_number')
            ->orderByDesc('created_at')
            ->forPage($safePage, $safePerPage)
            ->get();

        $rows = [];
        foreach ($collection as $item) {
            $rows[] = $item;
        }

        return [
            'rows' => $rows,
            'meta' => [
                'currentPage' => $safePage,
                'perPage' => $safePerPage,
                'hasMore' => ($safePage * $safePerPage) < $total,
                'total' => $total,
            ],
        ];
    }

    public function findScoped(
        string $revisionId,
        int|string|null $tenantId,
        string $formKey,
        ?string $subjectType,
        int|string|null $subjectId,
        string $ownerKey,
    ): ?object {
        if (! Str::isUuid($revisionId)) {
            return null;
        }

        $subjectIdString = $subjectId !== null ? (string) $subjectId : null;

        return $this->applyRevisionScope(
            query: $this->connection()->table($this->table),
            tenantId: $tenantId,
            formKey: $formKey,
            subjectType: $subjectType,
            subjectId: $subjectIdString,
            ownerKey: $ownerKey,
        )
            ->where('id', $revisionId)
            ->first();
    }

    /**
     * Defense-in-depth pruning of unauthorized paths and re-redaction of revision snapshot values on read.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function sanitizeValuesForRead(
        array $values,
        AbstractForm $form,
        SchemaSerializer $serializer,
        ?Request $request,
    ): array {
        $serializer->stripUnauthorizedValues($form, $values, $request);
        $redacted = Redactor::redact($values, $form->getRedactedPaths());
        $stripped = FieldEncryption::stripMarkers($redacted);

        /** @var array<string, mixed> $result */
        $result = is_array($stripped) ? $stripped : [];

        return $result;
    }

    /**
     * Defense-in-depth pruning of unauthorized paths and re-redaction of revision diff entries on read.
     *
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public function sanitizeChangesForRead(
        array $changes,
        AbstractForm $form,
        SchemaSerializer $serializer,
        ?Request $request,
    ): array {
        $unauthorizedPatterns = self::compilePatterns($serializer->getUnauthorizedPaths($form, $request));
        $blockBuilderPatterns = self::compilePatterns($serializer->getBlockBuilderPaths($form, $request));
        $redactedPatterns = self::compilePatterns($form->getRedactedPaths());

        /** @var array<string, array{old: mixed, new: mixed}> $sanitized */
        $sanitized = [];

        foreach ($changes as $path => $entry) {
            $segments = explode('.', $path);
            if ($unauthorizedPatterns !== [] && self::matchesOrUnderAnyPattern($segments, $unauthorizedPatterns)) {
                continue;
            }

            $old = $entry['old'];
            $new = $entry['new'];

            if ($blockBuilderPatterns !== [] && self::matchesExactPattern($segments, $blockBuilderPatterns)) {
                $old = is_array($old) ? $serializer->stripUnauthorizedValueAtPath($form, $path, $old, $request) : $old;
                $new = is_array($new) ? $serializer->stripUnauthorizedValueAtPath($form, $path, $new, $request) : $new;
            } elseif ($unauthorizedPatterns !== []) {
                $old = self::stripNestedMatching($old, $segments, $unauthorizedPatterns);
                $new = self::stripNestedMatching($new, $segments, $unauthorizedPatterns);
            }

            if ($redactedPatterns !== []) {
                $old = self::maskNestedMatching($old, $segments, $redactedPatterns);
                $new = self::maskNestedMatching($new, $segments, $redactedPatterns);
            }

            $sanitized[$path] = [
                'old' => FieldEncryption::stripMarkers($old),
                'new' => FieldEncryption::stripMarkers($new),
            ];
        }

        return $sanitized;
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @param  list<string>  $redactedPaths
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public static function maskChanges(array $changes, array $redactedPaths): array
    {
        if ($redactedPaths === []) {
            return $changes;
        }

        $patterns = self::compilePatterns($redactedPaths);
        if ($patterns === []) {
            return $changes;
        }

        /** @var array<string, array{old: mixed, new: mixed}> $masked */
        $masked = [];
        foreach ($changes as $path => $entry) {
            $segments = explode('.', $path);
            $masked[$path] = [
                'old' => self::maskNestedMatching($entry['old'], $segments, $patterns),
                'new' => self::maskNestedMatching($entry['new'], $segments, $patterns),
            ];
        }

        return $masked;
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeJsonObject(object $row, string $property): array
    {
        $raw = self::stringProperty($row, $property);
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

    /**
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public static function decodeChanges(object $row): array
    {
        $decoded = self::decodeJsonObject($row, 'changes');
        /** @var array<string, array{old: mixed, new: mixed}> $changes */
        $changes = [];

        foreach ($decoded as $path => $entry) {
            if (! is_array($entry) || ! array_key_exists('old', $entry) || ! array_key_exists('new', $entry)) {
                continue;
            }

            $changes[$path] = [
                'old' => $entry['old'],
                'new' => $entry['new'],
            ];
        }

        return $changes;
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

    public static function intProperty(object $row, string $property, int $default = 0): int
    {
        if (! property_exists($row, $property)) {
            return $default;
        }

        $value = $row->{$property};

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }

    private function pruneScope(
        ConnectionInterface $connection,
        ?string $tenantId,
        string $formKey,
        ?string $subjectType,
        ?string $subjectId,
        string $ownerKey,
        int $maxPerSubject,
    ): void {
        $count = $this->applyRevisionScope(
            query: $connection->table($this->table),
            tenantId: $tenantId,
            formKey: $formKey,
            subjectType: $subjectType,
            subjectId: $subjectId,
            ownerKey: $ownerKey,
        )->count();

        $excess = $count - $maxPerSubject;
        if ($excess <= 0) {
            return;
        }

        $ids = [];
        $plucked = $this->applyRevisionScope(
            query: $connection->table($this->table),
            tenantId: $tenantId,
            formKey: $formKey,
            subjectType: $subjectType,
            subjectId: $subjectId,
            ownerKey: $ownerKey,
        )
            ->orderBy('revision_number')
            ->orderBy('created_at')
            ->limit($excess)
            ->pluck('id');

        foreach ($plucked as $id) {
            if (is_string($id) && $id !== '') {
                $ids[] = $id;
            }
        }

        if ($ids !== []) {
            $connection->table($this->table)
                ->whereIn('id', $ids)
                ->delete();
        }
    }

    private function applyRevisionScope(
        Builder $query,
        int|string|null $tenantId,
        string $formKey,
        ?string $subjectType,
        ?string $subjectId,
        string $ownerKey,
    ): Builder {
        $this->applyTenantScope($query, $tenantId)
            ->where('form_key', $formKey);

        if ($subjectId !== null) {
            $query->where('subject_id', $subjectId);
            if ($subjectType !== null) {
                $query->where('subject_type', $subjectType);
            } else {
                $query->whereNull('subject_type');
            }
        } else {
            $query->whereNull('subject_id')
                ->where('owner_key', $ownerKey);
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

    /**
     * @param  list<string>  $paths
     * @return list<list<string>>
     */
    private static function compilePatterns(array $paths): array
    {
        $patterns = [];
        foreach ($paths as $path) {
            $trimmed = trim($path);
            if ($trimmed !== '') {
                $patterns[] = explode('.', $trimmed);
            }
        }

        return $patterns;
    }

    /**
     * @param  list<string>  $segments
     * @param  list<list<string>>  $patterns
     */
    private static function matchesExactPattern(array $segments, array $patterns): bool
    {
        $count = count($segments);

        foreach ($patterns as $pattern) {
            if (count($pattern) !== $count) {
                continue;
            }

            $matched = true;
            foreach ($pattern as $index => $segment) {
                if ($segment !== '*' && $segment !== $segments[$index]) {
                    $matched = false;

                    break;
                }
            }

            if ($matched) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $segments
     * @param  list<list<string>>  $patterns
     */
    private static function matchesOrUnderAnyPattern(array $segments, array $patterns): bool
    {
        $count = count($segments);

        foreach ($patterns as $pattern) {
            if (count($pattern) > $count) {
                continue;
            }

            $matched = true;
            foreach ($pattern as $index => $segment) {
                if ($segment !== '*' && $segment !== $segments[$index]) {
                    $matched = false;

                    break;
                }
            }

            if ($matched) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $currentSegments
     * @param  list<list<string>>  $patterns
     */
    private static function stripNestedMatching(mixed $value, array $currentSegments, array $patterns): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $wasList = array_is_list($value);
        $cleaned = [];
        foreach ($value as $key => $item) {
            $nextSegments = [...$currentSegments, (string) $key];
            if (self::matchesOrUnderAnyPattern($nextSegments, $patterns)) {
                continue;
            }

            $cleaned[$key] = self::stripNestedMatching($item, $nextSegments, $patterns);
        }

        return $wasList ? array_values($cleaned) : $cleaned;
    }

    /**
     * @param  list<string>  $currentSegments
     * @param  list<list<string>>  $patterns
     */
    private static function maskNestedMatching(mixed $value, array $currentSegments, array $patterns): mixed
    {
        if ($value === null) {
            return null;
        }

        if (self::matchesOrUnderAnyPattern($currentSegments, $patterns)) {
            return Redactor::MASK;
        }

        if (! is_array($value)) {
            return $value;
        }

        $masked = [];
        foreach ($value as $key => $item) {
            $masked[$key] = self::maskNestedMatching($item, [...$currentSegments, (string) $key], $patterns);
        }

        return $masked;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection();
    }
}

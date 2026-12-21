<?php

declare(strict_types=1);

namespace Eidos\Forms\Collaboration;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class DraftHandoffStore
{
    private const PRUNE_BATCH_SIZE = 500;

    private readonly string $table;

    public function __construct(
        private readonly ?ConnectionResolverInterface $db = null,
        string $table = 'form_draft_handoffs',
    ) {
        $this->table = $table !== '' ? $table : 'form_draft_handoffs';
    }

    public function tableName(): string
    {
        return $this->table;
    }

    public function hasTable(): bool
    {
        $connection = $this->connection();

        return $connection instanceof Connection
            && $connection->getSchemaBuilder()->hasTable($this->table);
    }

    /**
     * Create a draft handoff token record, persisting only its SHA-256 hash.
     *
     * @return array{record: DraftHandoffRecord, token: string}
     *
     * @throws InvalidArgumentException
     * @throws InvalidTenantContextException
     */
    public function create(
        string $draftId,
        string $formKey,
        string $fromOwnerKey,
        DateTimeInterface $expiresAt,
        ?string $stage = null,
        ?string $toOwnerKey = null,
        ?string $toRole = null,
        int|string|null $tenantId = null,
        ?string $subjectId = null,
    ): array {
        $normalizedTenantId = TenantContext::normalize($tenantId);
        $normalizedDraftId = self::requireNonEmpty($draftId, 'draftId');
        $normalizedFormKey = self::requireNonEmpty($formKey, 'formKey');
        $normalizedFromOwnerKey = self::requireNonEmpty($fromOwnerKey, 'fromOwnerKey');
        $normalizedStage = self::normalizeOptional($stage);
        $normalizedToOwnerKey = self::normalizeOptional($toOwnerKey);
        $normalizedToRole = self::normalizeOptional($toRole);
        $normalizedSubjectId = self::normalizeOptional($subjectId);

        $now = CarbonImmutable::now('UTC');
        $expiresAtUtc = CarbonImmutable::instance($expiresAt)->setTimezone('UTC');
        $id = Str::orderedUuid()->toString();
        $plainToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $plainToken);

        $this->connection()->table($this->table)->insert([
            'id' => $id,
            'tenant_id' => $normalizedTenantId,
            'draft_id' => $normalizedDraftId,
            'form_key' => $normalizedFormKey,
            'subject_id' => $normalizedSubjectId,
            'token_hash' => $tokenHash,
            'stage' => $normalizedStage,
            'from_owner_key' => $normalizedFromOwnerKey,
            'to_owner_key' => $normalizedToOwnerKey,
            'to_role' => $normalizedToRole,
            'expires_at' => $expiresAtUtc->toDateTimeString(),
            'claimed_at' => null,
            'created_at' => $now->toDateTimeString(),
            'updated_at' => $now->toDateTimeString(),
        ]);

        $record = new DraftHandoffRecord(
            id: $id,
            tenantId: $normalizedTenantId,
            draftId: $normalizedDraftId,
            formKey: $normalizedFormKey,
            stage: $normalizedStage,
            fromOwnerKey: $normalizedFromOwnerKey,
            toOwnerKey: $normalizedToOwnerKey,
            toRole: $normalizedToRole,
            expiresAt: $expiresAtUtc->format(DateTimeInterface::ATOM),
            claimedAt: null,
            createdAt: $now->format(DateTimeInterface::ATOM),
            subjectId: $normalizedSubjectId,
        );

        return [
            'record' => $record,
            'token' => $plainToken,
        ];
    }

    /**
     * Find an unexpired handoff record by plaintext token, strictly scoped to tenant and form.
     *
     * @throws InvalidTenantContextException
     */
    public function findByToken(
        string $plainToken,
        string $formKey,
        int|string|null $tenantId = null,
    ): ?DraftHandoffRecord {
        $normalizedFormKey = trim($formKey);
        if ($plainToken === '' || $normalizedFormKey === '') {
            return null;
        }

        $normalizedTenantId = TenantContext::normalize($tenantId);
        $tokenHash = hash('sha256', $plainToken);
        $now = CarbonImmutable::now('UTC');

        $row = $this->applyTenantScope($this->connection()->table($this->table), $normalizedTenantId)
            ->where('form_key', $normalizedFormKey)
            ->where('token_hash', $tokenHash)
            ->where('expires_at', '>', $now->toDateTimeString())
            ->first();

        if ($row === null) {
            return null;
        }

        $storedHash = self::stringProperty($row, 'token_hash');
        if ($storedHash === null || $storedHash === '' || ! hash_equals($storedHash, $tokenHash)) {
            return null;
        }

        $record = $this->hydrateRow($row);
        if ($record->isExpired($now)) {
            return null;
        }

        return $record;
    }

    /**
     * Verify expiration and optional recipient owner/role restrictions on a handoff record.
     *
     * @param  array<int|string, string>  $actorRoles
     */
    public function verifyAccess(
        DraftHandoffRecord $record,
        ?string $actorOwnerKey = null,
        array $actorRoles = [],
    ): bool {
        if ($record->isExpired()) {
            return false;
        }

        if ($record->toOwnerKey !== null && $record->toOwnerKey !== '') {
            if ($actorOwnerKey === null || $actorOwnerKey === '' || ! hash_equals($record->toOwnerKey, $actorOwnerKey)) {
                return false;
            }
        }

        if ($record->toRole !== null && $record->toRole !== '') {
            $hasRole = false;
            foreach ($actorRoles as $role) {
                if ($role !== '' && hash_equals($record->toRole, $role)) {
                    $hasRole = true;

                    break;
                }
            }

            if (! $hasRole) {
                return false;
            }
        }

        return true;
    }

    /**
     * Find an unexpired handoff record by plaintext token and verify recipient restrictions.
     *
     * @param  array<int|string, string>  $actorRoles
     *
     * @throws InvalidTenantContextException
     */
    public function findAndVerify(
        string $plainToken,
        string $formKey,
        int|string|null $tenantId = null,
        ?string $actorOwnerKey = null,
        array $actorRoles = [],
    ): ?DraftHandoffRecord {
        $record = $this->findByToken($plainToken, $formKey, $tenantId);
        if ($record === null) {
            return null;
        }

        return $this->verifyAccess($record, $actorOwnerKey, $actorRoles)
            ? $record
            : null;
    }

    /**
     * Atomically claim an unexpired, unclaimed handoff record.
     *
     * @throws InvalidTenantContextException
     */
    public function markClaimed(string $handoffId, int|string|null $tenantId = null): bool
    {
        if (! Str::isUuid($handoffId)) {
            return false;
        }

        $normalizedTenantId = TenantContext::normalize($tenantId);
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        $affected = $this->applyTenantScope($this->connection()->table($this->table), $normalizedTenantId)
            ->where('id', $handoffId)
            ->whereNull('claimed_at')
            ->where('expires_at', '>', $now)
            ->update([
                'claimed_at' => $now,
                'updated_at' => $now,
            ]);

        return $affected === 1;
    }

    /**
     * Delete expired handoff records in bounded batches.
     */
    public function pruneExpired(?int $maxBatches = null): int
    {
        if ($maxBatches !== null && $maxBatches <= 0) {
            return 0;
        }

        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $connection = $this->connection();
        $totalDeleted = 0;
        $batches = 0;

        while ($maxBatches === null || $batches < $maxBatches) {
            /** @var list<string> $ids */
            $ids = $connection->table($this->table)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', $now)
                ->orderBy('expires_at')
                ->limit(self::PRUNE_BATCH_SIZE)
                ->pluck('id')
                ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
                ->values()
                ->all();

            if ($ids === []) {
                break;
            }

            $deleted = $connection->table($this->table)
                ->whereIn('id', $ids)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', $now)
                ->delete();

            $totalDeleted += $deleted;
            $batches++;

            if (count($ids) < self::PRUNE_BATCH_SIZE) {
                break;
            }
        }

        return $totalDeleted;
    }

    private function hydrateRow(object $row): DraftHandoffRecord
    {
        $epochUtc = CarbonImmutable::createFromTimestamp(0, 'UTC')->format(DateTimeInterface::ATOM);

        return new DraftHandoffRecord(
            id: self::stringProperty($row, 'id') ?? '',
            tenantId: self::stringProperty($row, 'tenant_id'),
            draftId: self::stringProperty($row, 'draft_id') ?? '',
            formKey: self::stringProperty($row, 'form_key') ?? '',
            stage: self::stringProperty($row, 'stage'),
            fromOwnerKey: self::stringProperty($row, 'from_owner_key') ?? '',
            toOwnerKey: self::stringProperty($row, 'to_owner_key'),
            toRole: self::stringProperty($row, 'to_role'),
            expiresAt: self::formatIsoUtc(property_exists($row, 'expires_at') ? $row->expires_at : null) ?? $epochUtc,
            claimedAt: self::formatIsoUtc(property_exists($row, 'claimed_at') ? $row->claimed_at : null),
            createdAt: self::formatIsoUtc(property_exists($row, 'created_at') ? $row->created_at : null) ?? $epochUtc,
            subjectId: self::stringProperty($row, 'subject_id'),
        );
    }

    private function applyTenantScope(Builder $query, ?string $normalizedTenantId): Builder
    {
        if ($normalizedTenantId === null) {
            return $query->whereNull('tenant_id');
        }

        return $query->where('tenant_id', $normalizedTenantId);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db !== null
            ? $this->db->connection()
            : DB::connection();
    }

    private static function requireNonEmpty(string $value, string $field): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new InvalidArgumentException("The [{$field}] value must not be empty.");
        }

        return $trimmed;
    }

    private static function normalizeOptional(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private static function stringProperty(object $row, string $property): ?string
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

    private static function formatIsoUtc(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone('UTC')->format(DateTimeInterface::ATOM);
        }

        if (is_string($value) && $value !== '') {
            return CarbonImmutable::parse($value, 'UTC')->setTimezone('UTC')->format(DateTimeInterface::ATOM);
        }

        return null;
    }
}

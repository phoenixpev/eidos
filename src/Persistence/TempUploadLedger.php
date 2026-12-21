<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Contracts\TempUploadRepositoryContract;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Events\TempUploadExpired;
use Eidos\Forms\Events\TempUploadPromoted;
use Eidos\Forms\Events\TempUploadReceived;
use Eidos\Forms\Events\TempUploadRejected;
use Eidos\Forms\Exceptions\InvalidUploadTransitionException;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Uploads\TempUploadData;
use Eidos\Forms\Uploads\UploadOwner;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PDOException;
use SensitiveParameter;

final class TempUploadLedger implements TempUploadRepositoryContract
{
    private const PRUNE_CHUNK_SIZE = 100;

    /**
     * @var list<string>
     */
    private const PRUNABLE_STATUSES = [
        TempUploadStatus::Uploaded->value,
        TempUploadStatus::Clean->value,
        TempUploadStatus::ScanFailed->value,
        TempUploadStatus::Rejected->value,
        TempUploadStatus::Expired->value,
        TempUploadStatus::Deleted->value,
    ];

    /**
     * @var list<TempUploadStatus>
     */
    private const EXPIRABLE_ON_PRUNE = [
        TempUploadStatus::Uploaded,
        TempUploadStatus::Clean,
        TempUploadStatus::ScanFailed,
    ];

    private readonly Container $container;

    private readonly ?string $configuredTable;

    /**
     * Positive availability cache keyed by "{connection}:{table}" on this instance only.
     *
     * @var array<string, true>
     */
    private array $availableTables = [];

    public function __construct(
        ?Container $container = null,
        ?string $table = null,
        private readonly ?ConnectionResolverInterface $db = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->configuredTable = $table !== null && $table !== '' ? $table : null;
    }

    public function tableName(): string
    {
        if ($this->configuredTable !== null) {
            return $this->configuredTable;
        }

        if ($this->container->bound('config')) {
            $raw = $this->container->make('config')->get('form-builder.uploads.ledger_table', TempUpload::DEFAULT_TABLE);
            if (is_string($raw) && $raw !== '') {
                return $raw;
            }
        }

        return TempUpload::DEFAULT_TABLE;
    }

    public function resetAvailabilityCache(): void
    {
        $this->availableTables = [];
    }

    public function isAvailable(): bool
    {
        $table = $this->tableName();

        try {
            $connection = $this->resolveConnection();
            if ($connection === null) {
                return false;
            }

            $connectionName = $connection instanceof Connection ? $connection->getName() : null;
            $scope = is_string($connectionName) && $connectionName !== '' ? $connectionName : 'default';
            $cacheKey = $scope.':'.$table;

            if (isset($this->availableTables[$cacheKey])) {
                return true;
            }

            $available = $connection instanceof Connection
                ? $connection->getSchemaBuilder()->hasTable($table)
                : Schema::hasTable($table);

            if ($available) {
                $this->availableTables[$cacheKey] = true;
            }

            return $available;
        } catch (QueryException|PDOException) {
            return false;
        }
    }

    public function create(TempUploadData $data): TempUpload
    {
        $upload = $this->newModel();
        $upload->tenant_id = $data->tenantId;
        $upload->token_hash = $data->tokenHash;
        $upload->form_key = $data->formKey;
        $upload->field_path = $data->fieldPath;
        $upload->owner_key_hash = $data->ownerKeyHash;
        $upload->status = $data->status;
        $upload->transport = $data->transport;
        $upload->upload_session_id = $data->uploadSessionId;
        $upload->disk = $data->disk;
        $upload->path = $data->path;
        $upload->original_name = $data->originalName;
        $upload->client_mime = $data->clientMime;
        $upload->detected_mime = $data->detectedMime;
        $upload->extension = $data->extension;
        $upload->size = $data->size;
        $upload->checksum_sha256 = $data->checksumSha256;
        $upload->variant = $data->variant;
        $upload->derived_from_id = $data->derivedFromId;
        $upload->scan_driver = $data->scanDriver;
        $upload->scan_status = $data->scanStatus;
        $upload->scan_signatures = $data->scanSignatures;
        $upload->scan_engine_version = $data->scanEngineVersion;
        $upload->scan_attempts = $data->scanAttempts;
        $upload->scanned_at = $data->scannedAt;
        $upload->quarantine_disk = $data->quarantineDisk;
        $upload->quarantine_path = $data->quarantinePath;
        $upload->promoted_at = $data->promotedAt;
        $upload->meta = $data->meta;
        $upload->expires_at = $data->expiresAt;

        $upload->save();

        if ($upload->status === TempUploadStatus::Processing || $upload->status === TempUploadStatus::Uploaded) {
            $this->dispatchEvent(TempUploadReceived::fromUpload($upload));
        }

        return $upload;
    }

    public function findByToken(#[SensitiveParameter] string $token, UploadOwner $owner): ?TempUpload
    {
        if ($token === '' || $owner->formKey === '' || $owner->fieldPath === '') {
            return null;
        }

        $tokenHash = hash('sha256', $token);

        $query = $this->newQuery()
            ->where('token_hash', $tokenHash)
            ->where('form_key', $owner->formKey)
            ->where('field_path', $owner->fieldPath)
            ->where('owner_key_hash', $owner->ownerKeyHash);

        if ($owner->tenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $owner->tenantId);
        }

        $upload = $query->first();
        if (! $upload instanceof TempUpload) {
            return null;
        }

        if (! $owner->matches($upload) || ! hash_equals($tokenHash, $upload->token_hash)) {
            return null;
        }

        if ($upload->expires_at->isPast()) {
            return null;
        }

        return $upload;
    }

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidUploadTransitionException
     */
    public function transition(TempUpload $upload, TempUploadStatus $to, array $attributes = []): TempUpload
    {
        $from = $upload->status;
        if (! $from->canTransitionTo($to)) {
            throw InvalidUploadTransitionException::cannotTransition($from, $to, $upload->id);
        }

        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $update = $this->normalizeTransitionAttributes($attributes);
        $update['status'] = $to->value;
        $update['updated_at'] = $now;

        if ($to === TempUploadStatus::Promoted && ! array_key_exists('promoted_at', $update)) {
            $update['promoted_at'] = $now;
        }

        if ($from === TempUploadStatus::Promoted && $to === TempUploadStatus::Clean && ! array_key_exists('promoted_at', $update)) {
            $update['promoted_at'] = null;
        }

        $affected = $this->newQuery()
            ->where('id', $upload->id)
            ->where('status', $from->value)
            ->toBase()
            ->update($update);

        if ($affected !== 1) {
            throw InvalidUploadTransitionException::concurrentModification($from, $to, $upload->id);
        }

        $fresh = $this->newQuery()->where('id', $upload->id)->first();
        if (! $fresh instanceof TempUpload) {
            throw InvalidUploadTransitionException::concurrentModification($from, $to, $upload->id);
        }

        if ($to === TempUploadStatus::Rejected) {
            $reason = null;
            if (isset($attributes['meta']) && is_array($attributes['meta'])) {
                $rawReason = $attributes['meta']['reject_reason'] ?? null;
                if (is_string($rawReason) && trim($rawReason) !== '') {
                    $reason = trim($rawReason);
                }
            }

            $this->dispatchEvent(TempUploadRejected::fromUpload($fresh, $reason));
        } elseif ($to === TempUploadStatus::Promoted) {
            $this->dispatchEvent(TempUploadPromoted::fromUpload($fresh));
        } elseif ($to === TempUploadStatus::Expired) {
            $this->dispatchEvent(TempUploadExpired::fromUpload($fresh));
        }

        return $fresh;
    }

    public function pruneExpired(DateTimeInterface $now): int
    {
        $cutoffString = CarbonImmutable::instance($now)->utc()->toDateTimeString();
        $lastId = '';
        $pruned = 0;

        while (true) {
            $query = $this->newQuery()
                ->select(['id', 'tenant_id', 'form_key', 'field_path', 'size', 'detected_mime', 'status'])
                ->whereIn('status', self::PRUNABLE_STATUSES)
                ->where('expires_at', '<=', $cutoffString)
                ->orderBy('id')
                ->limit(self::PRUNE_CHUNK_SIZE);

            if ($lastId !== '') {
                $query->where('id', '>', $lastId);
            }

            $rows = $query->get();
            if ($rows->isEmpty()) {
                break;
            }

            /** @var array<string, list<TempUpload>> $rowsByStatus */
            $rowsByStatus = [];
            foreach ($rows as $row) {
                $lastId = $row->id;
                $rowsByStatus[$row->status->value][] = $row;
            }

            foreach ($rowsByStatus as $statusValue => $statusRows) {
                $statusIds = array_map(static fn (TempUpload $row): string => $row->id, $statusRows);
                $deleted = $this->newQuery()
                    ->whereIn('id', $statusIds)
                    ->where('status', $statusValue)
                    ->where('expires_at', '<=', $cutoffString)
                    ->toBase()
                    ->delete();

                $pruned += $deleted;

                $statusEnum = TempUploadStatus::tryFrom($statusValue);
                if ($deleted <= 0 || $statusEnum === null || ! in_array($statusEnum, self::EXPIRABLE_ON_PRUNE, true)) {
                    continue;
                }

                /** @var array<string, true> $remainingMap */
                $remainingMap = [];
                if ($deleted !== count($statusIds)) {
                    $remaining = $this->newQuery()
                        ->whereIn('id', $statusIds)
                        ->pluck('id');
                    foreach ($remaining as $remainingId) {
                        if (is_string($remainingId)) {
                            $remainingMap[$remainingId] = true;
                        }
                    }
                }

                foreach ($statusRows as $statusRow) {
                    if (isset($remainingMap[$statusRow->id])) {
                        continue;
                    }

                    $this->dispatchEvent(TempUploadExpired::fromUpload($statusRow));
                }
            }

            if ($rows->count() < self::PRUNE_CHUNK_SIZE) {
                break;
            }
        }

        return $pruned;
    }

    public function pruneQuarantined(DateTimeInterface $cutoff): int
    {
        $cutoffString = CarbonImmutable::instance($cutoff)->utc()->toDateTimeString();
        $lastId = '';
        $pruned = 0;

        while (true) {
            $query = $this->newQuery()
                ->select(['id'])
                ->where('status', TempUploadStatus::Quarantined->value)
                ->orderBy('id')
                ->limit(self::PRUNE_CHUNK_SIZE);

            $this->applyQuarantineCutoff($query->getQuery(), $cutoffString);

            if ($lastId !== '') {
                $query->where('id', '>', $lastId);
            }

            $rows = $query->get();
            if ($rows->isEmpty()) {
                break;
            }

            /** @var list<string> $ids */
            $ids = [];
            foreach ($rows as $row) {
                $lastId = $row->id;
                $ids[] = $row->id;
            }

            $deleteQuery = $this->newQuery()
                ->whereIn('id', $ids)
                ->where('status', TempUploadStatus::Quarantined->value)
                ->toBase();

            $this->applyQuarantineCutoff($deleteQuery, $cutoffString);

            $pruned += $deleteQuery->delete();

            if ($rows->count() < self::PRUNE_CHUNK_SIZE) {
                break;
            }
        }

        return $pruned;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function normalizeTransitionAttributes(array $attributes): array
    {
        /** @var array<string, mixed> $normalized */
        $normalized = [];

        foreach ($attributes as $key => $value) {
            switch ($key) {
                case 'upload_session_id':
                case 'client_mime':
                case 'detected_mime':
                case 'extension':
                case 'checksum_sha256':
                case 'derived_from_id':
                case 'scan_driver':
                case 'scan_status':
                case 'scan_engine_version':
                case 'quarantine_disk':
                case 'quarantine_path':
                    if ($value !== null && ! is_string($value)) {
                        throw new InvalidArgumentException("Attribute [{$key}] must be a string or null.");
                    }
                    $normalized[$key] = $value;
                    break;

                case 'transport':
                case 'disk':
                case 'path':
                case 'variant':
                    if (! is_string($value) || trim($value) === '') {
                        throw new InvalidArgumentException("Attribute [{$key}] must be a non-empty string.");
                    }
                    $normalized[$key] = $value;
                    break;

                case 'original_name':
                    if (! is_string($value)) {
                        throw new InvalidArgumentException('Attribute [original_name] must be a string.');
                    }
                    $normalized[$key] = Crypt::encryptString($value);
                    break;

                case 'size':
                case 'scan_attempts':
                    if (! is_int($value) || $value < 0) {
                        throw new InvalidArgumentException("Attribute [{$key}] must be a non-negative integer.");
                    }
                    $normalized[$key] = $value;
                    break;

                case 'scan_signatures':
                    $normalized[$key] = $this->encodeScanSignatures($value);
                    break;

                case 'meta':
                    if ($value !== null && ! is_array($value)) {
                        throw new InvalidArgumentException('Attribute [meta] must be an array or null.');
                    }
                    $normalized[$key] = $value !== null ? json_encode($value, JSON_THROW_ON_ERROR) : null;
                    break;

                case 'scanned_at':
                case 'promoted_at':
                    $normalized[$key] = $this->normalizeTimestamp($key, $value, allowNull: true);
                    break;

                case 'expires_at':
                    $normalized[$key] = $this->normalizeTimestamp($key, $value, allowNull: false);
                    break;

                default:
                    throw new InvalidArgumentException("Attribute [{$key}] cannot be modified via transition().");
            }
        }

        return $normalized;
    }

    private function encodeScanSignatures(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value)) {
            throw new InvalidArgumentException('Attribute [scan_signatures] must be a list of strings or null.');
        }

        $signatures = [];
        foreach ($value as $signature) {
            if (! is_string($signature)) {
                throw new InvalidArgumentException('Attribute [scan_signatures] must contain only strings.');
            }

            $signatures[] = $signature;
        }

        return json_encode($signatures, JSON_THROW_ON_ERROR);
    }

    private function normalizeTimestamp(string $key, mixed $value, bool $allowNull): ?string
    {
        if ($value === null) {
            if ($allowNull) {
                return null;
            }

            throw new InvalidArgumentException("Attribute [{$key}] must not be null.");
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->toDateTimeString();
        }

        if (is_string($value) && trim($value) !== '') {
            return CarbonImmutable::parse($value, 'UTC')->utc()->toDateTimeString();
        }

        throw new InvalidArgumentException("Attribute [{$key}] must be a DateTimeInterface or datetime string.");
    }

    private function applyQuarantineCutoff(QueryBuilder $query, string $cutoffString): void
    {
        $query->where(static function (QueryBuilder $nested) use ($cutoffString): void {
            $nested->where(static function (QueryBuilder $withScanned) use ($cutoffString): void {
                $withScanned->whereNotNull('scanned_at')
                    ->where('scanned_at', '<=', $cutoffString);
            })->orWhere(static function (QueryBuilder $withoutScanned) use ($cutoffString): void {
                $withoutScanned->whereNull('scanned_at')
                    ->where('updated_at', '<=', $cutoffString);
            });
        });
    }

    private function newModel(): TempUpload
    {
        $model = new TempUpload;
        $model->setTable($this->tableName());

        $connection = $this->resolveConnection();
        if ($connection instanceof Connection) {
            $name = $connection->getName();
            if (is_string($name) && $name !== '') {
                $model->setConnection($name);
            }
        }

        return $model;
    }

    /**
     * @return EloquentBuilder<TempUpload>
     */
    private function newQuery(): EloquentBuilder
    {
        return $this->newModel()->newQuery();
    }

    private function resolveConnection(): ?ConnectionInterface
    {
        if ($this->db !== null) {
            return $this->db->connection();
        }

        if (! $this->container->bound('db')) {
            return null;
        }

        return $this->container->make('db')->connection();
    }

    private function dispatchEvent(object $event): void
    {
        if (! $this->container->bound('events')) {
            return;
        }

        $this->container->make('events')->dispatch($event);
    }
}

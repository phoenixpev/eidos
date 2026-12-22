<?php

declare(strict_types=1);

namespace Eidos\Forms\Capacity;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Eidos\Forms\Capacity\Models\FormCapacityClaim;
use Eidos\Forms\Capacity\Models\FormCapacityPool;
use Eidos\Forms\Contracts\CapacityStoreContract;
use Eidos\Forms\Events\CapacityChanged;
use Eidos\Forms\Events\CapacityClaimed;
use Eidos\Forms\Events\CapacityHeld;
use Eidos\Forms\Events\CapacityReleased;
use Eidos\Forms\Events\CapacityWaitlisted;
use Eidos\Forms\Events\CapacityWaitlistPromoted;
use Eidos\Forms\Exceptions\CapacityConnectionMismatchException;
use Eidos\Forms\Exceptions\CapacityExhaustedException;
use Eidos\Forms\Persistence\FormTransactionManager;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Portable SQLite/MySQL/Postgres capacity store using conditional UPDATEs
 * in ascending pool-id order inside FormTransactionManager (no SELECT FOR UPDATE).
 */
final class DatabaseCapacityStore implements CapacityStoreContract
{
    public function __construct(
        private readonly ConfigRepository $config,
        private readonly ?FormTransactionManager $transactions = null,
        private readonly ?ConnectionResolverInterface $db = null,
    ) {}

    /**
     * @param  array<string|int, int|null>  $capacities
     */
    public function syncCapacities(PoolKey $pool, array $capacities): void
    {
        $conn = $this->connection();
        $poolsTable = FormCapacityPool::configuredTable();
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        foreach ($capacities as $optionValue => $capacity) {
            $valueStr = (string) $optionValue;
            $scopeHash = $pool->scopeHash($valueStr);

            $conn->table($poolsTable)->insertOrIgnore([
                'scope_hash' => $scopeHash,
                'tenant_id' => $pool->tenantId,
                'pool_key' => $pool->key,
                'option_value' => $valueStr,
                'capacity' => $capacity,
                'confirmed_count' => 0,
                'held_count' => 0,
                'waitlist_count' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $conn->table($poolsTable)
                ->where('scope_hash', $scopeHash)
                ->update([
                    'capacity' => $capacity,
                    'updated_at' => $now,
                ]);
        }
    }

    /**
     * @param  list<string|int>  $optionValues
     * @return array<string|int, CapacitySnapshot>
     */
    public function snapshot(PoolKey $pool, array $optionValues): array
    {
        $conn = $this->connection();
        $poolsTable = FormCapacityPool::configuredTable();
        $scopeHashes = [];
        foreach ($optionValues as $optionValue) {
            $scopeHashes[(string) $optionValue] = $pool->scopeHash((string) $optionValue);
        }

        if ($scopeHashes === []) {
            return [];
        }

        $rows = $conn->table($poolsTable)
            ->whereIn('scope_hash', array_values($scopeHashes))
            ->get()
            ->keyBy('scope_hash');

        $poolIds = [];
        foreach ($rows as $row) {
            $poolIds[] = (int) $row->id;
        }
        if ($poolIds !== []) {
            $this->releaseExpiredHoldsForPoolIds($poolIds);
            $rows = $conn->table($poolsTable)
                ->whereIn('scope_hash', array_values($scopeHashes))
                ->get()
                ->keyBy('scope_hash');
        }

        $lowThreshold = $this->showRemainingBelow();
        $snapshots = [];

        foreach ($optionValues as $optionValue) {
            $hash = $scopeHashes[(string) $optionValue];
            $row = $rows->get($hash);

            if ($row === null) {
                $snapshots[$optionValue] = CapacitySnapshot::fromCounts(null, 0, 0, 0, $lowThreshold);

                continue;
            }

            $capacity = $row->capacity !== null ? (int) $row->capacity : null;
            $snapshots[$optionValue] = CapacitySnapshot::fromCounts(
                capacity: $capacity,
                confirmed: (int) $row->confirmed_count,
                held: (int) $row->held_count,
                waitlisted: (int) $row->waitlist_count,
                lowThreshold: $lowThreshold,
            );
        }

        return $snapshots;
    }

    public function hold(
        PoolKey $pool,
        string|int $value,
        int $quantity,
        ClaimantRef $claimant,
        CarbonInterface $expiresAt,
    ): CapacityClaim {
        $qty = max(1, $quantity);
        $valueStr = (string) $value;
        $connName = $this->configuredConnectionName();

        /** @var CapacityClaim $claim */
        $claim = $this->runInTransaction(function () use ($pool, $valueStr, $qty, $claimant, $expiresAt): CapacityClaim {
            $conn = $this->connection();
            $poolsTable = FormCapacityPool::configuredTable();
            $claimsTable = FormCapacityClaim::configuredTable();
            $poolId = $this->ensurePool($pool, $valueStr);

            $this->releaseExpiredHoldsForPoolIds([$poolId]);
            $this->releaseActiveHoldForClaimant($poolId, $claimant->ref, 'changed');

            $now = CarbonImmutable::now('UTC')->toDateTimeString();
            $affected = $conn->update(
                "UPDATE {$poolsTable}
                 SET held_count = held_count + ?, updated_at = ?
                 WHERE id = ?
                   AND (capacity IS NULL OR confirmed_count + held_count + ? <= capacity)",
                [$qty, $now, $poolId, $qty],
            );

            if ($affected === 0) {
                throw new CapacityExhaustedException(
                    message: "Option [{$valueStr}] is currently full.",
                    poolKey: $pool->key,
                    optionValue: $valueStr,
                );
            }

            $claimId = (string) Str::ulid();
            $holdToken = $this->generateHoldToken();
            $expiresAtStr = CarbonImmutable::instance($expiresAt)->utc()->toDateTimeString();

            $conn->table($claimsTable)->insert([
                'id' => $claimId,
                'tenant_id' => $pool->tenantId,
                'pool_id' => $poolId,
                'option_value' => $valueStr,
                'claimant_type' => $claimant->type,
                'claimant_ref' => $claimant->ref,
                'submission_id' => $claimant->submissionId,
                'status' => 'held',
                'active' => true,
                'quantity' => $qty,
                'hold_token' => $holdToken,
                'expires_at' => $expiresAtStr,
                'waitlist_position' => null,
                'released_at' => null,
                'release_reason' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->dispatchEvent(new CapacityHeld(
                claimId: $claimId,
                poolKey: $pool->key,
                optionValue: $valueStr,
                quantity: $qty,
                expiresAt: CarbonImmutable::instance($expiresAt)->utc()->toIso8601String(),
                tenantId: $pool->tenantId,
            ));
            $this->dispatchPoolChanged($pool, $poolId, $valueStr);

            return new CapacityClaim(
                id: $claimId,
                poolKey: $pool->key,
                optionValue: $valueStr,
                status: 'held',
                quantity: $qty,
                claimantType: $claimant->type,
                claimantRef: $claimant->ref,
                submissionId: $claimant->submissionId,
                holdToken: $holdToken,
                expiresAt: CarbonImmutable::instance($expiresAt)->utc()->toIso8601String(),
                tenantId: $pool->tenantId,
            );
        }, $connName);

        return $claim;
    }

    public function confirm(
        PoolKey $pool,
        string|int $value,
        int $quantity,
        ClaimantRef $claimant,
        ?string $holdToken = null,
    ): CapacityClaim {
        $results = $this->confirmMany([
            [
                'pool' => $pool,
                'value' => $value,
                'quantity' => max(1, $quantity),
                'holdToken' => $holdToken,
            ],
        ], $claimant);

        return $results[0];
    }

    /**
     * Atomically confirm multiple option claims sorted by ascending pool id to prevent deadlocks.
     *
     * @param  list<array{pool: PoolKey, value: string|int, quantity: int, holdToken?: ?string}>  $items
     * @return list<CapacityClaim>
     *
     * @throws CapacityExhaustedException
     */
    public function confirmMany(array $items, ClaimantRef $claimant): array
    {
        if ($items === []) {
            return [];
        }

        $connName = $this->configuredConnectionName();

        /** @var list<CapacityClaim> $claims */
        $claims = $this->runInTransaction(function () use ($items, $claimant): array {
            /** @var list<array{poolId: int, pool: PoolKey, valueStr: string, quantity: int, holdToken: ?string}> $resolved */
            $resolved = [];
            foreach ($items as $item) {
                $valueStr = (string) $item['value'];
                $poolId = $this->ensurePool($item['pool'], $valueStr);
                $resolved[] = [
                    'poolId' => $poolId,
                    'pool' => $item['pool'],
                    'valueStr' => $valueStr,
                    'quantity' => max(1, $item['quantity']),
                    'holdToken' => $item['holdToken'] ?? null,
                ];
            }

            usort(
                $resolved,
                static fn (array $a, array $b): int => $a['poolId'] <=> $b['poolId'],
            );

            $poolIds = array_values(array_unique(array_column($resolved, 'poolId')));
            $this->releaseExpiredHoldsForPoolIds($poolIds);

            $claims = [];
            foreach ($resolved as $entry) {
                $claims[] = $this->confirmSingleInTransaction(
                    pool: $entry['pool'],
                    poolId: $entry['poolId'],
                    valueStr: $entry['valueStr'],
                    quantity: $entry['quantity'],
                    claimant: $claimant,
                    holdToken: $entry['holdToken'],
                );
            }

            return $claims;
        }, $connName);

        return $claims;
    }

    public function waitlist(
        PoolKey $pool,
        string|int $value,
        int $quantity,
        ClaimantRef $claimant,
    ): CapacityClaim {
        $qty = max(1, $quantity);
        $valueStr = (string) $value;
        $connName = $this->configuredConnectionName();

        /** @var CapacityClaim $claim */
        $claim = $this->runInTransaction(function () use ($pool, $valueStr, $qty, $claimant): CapacityClaim {
            $conn = $this->connection();
            $poolsTable = FormCapacityPool::configuredTable();
            $claimsTable = FormCapacityClaim::configuredTable();
            $poolId = $this->ensurePool($pool, $valueStr);
            $now = CarbonImmutable::now('UTC')->toDateTimeString();

            $maxPosition = $conn->table($claimsTable)
                ->where('pool_id', $poolId)
                ->max('waitlist_position');
            $position = is_numeric($maxPosition) ? ((int) $maxPosition) + 1 : 1;

            $claimId = (string) Str::ulid();
            $conn->table($claimsTable)->insert([
                'id' => $claimId,
                'tenant_id' => $pool->tenantId,
                'pool_id' => $poolId,
                'option_value' => $valueStr,
                'claimant_type' => $claimant->type,
                'claimant_ref' => $claimant->ref,
                'submission_id' => $claimant->submissionId,
                'status' => 'waitlisted',
                'active' => true,
                'quantity' => $qty,
                'hold_token' => null,
                'expires_at' => null,
                'waitlist_position' => $position,
                'released_at' => null,
                'release_reason' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $conn->update(
                "UPDATE {$poolsTable} SET waitlist_count = waitlist_count + ?, updated_at = ? WHERE id = ?",
                [$qty, $now, $poolId],
            );

            $this->dispatchEvent(new CapacityWaitlisted(
                claimId: $claimId,
                poolKey: $pool->key,
                optionValue: $valueStr,
                quantity: $qty,
                waitlistPosition: $position,
                submissionId: $claimant->submissionId,
                tenantId: $pool->tenantId,
            ));
            $this->dispatchPoolChanged($pool, $poolId, $valueStr);

            return new CapacityClaim(
                id: $claimId,
                poolKey: $pool->key,
                optionValue: $valueStr,
                status: 'waitlisted',
                quantity: $qty,
                claimantType: $claimant->type,
                claimantRef: $claimant->ref,
                submissionId: $claimant->submissionId,
                waitlistPosition: $position,
                tenantId: $pool->tenantId,
            );
        }, $connName);

        return $claim;
    }

    public function release(string $claimId, string $reason): void
    {
        $connName = $this->configuredConnectionName();

        $this->runInTransaction(function () use ($claimId, $reason): void {
            $conn = $this->connection();
            $claimsTable = FormCapacityClaim::configuredTable();
            $poolsTable = FormCapacityPool::configuredTable();

            $claimRow = $conn->table($claimsTable)->where('id', $claimId)->first();
            if ($claimRow === null || $claimRow->status === 'released' || $claimRow->active === null) {
                return;
            }

            $now = CarbonImmutable::now('UTC')->toDateTimeString();
            $affected = $conn->table($claimsTable)
                ->where('id', $claimId)
                ->whereNotNull('active')
                ->where('status', $claimRow->status)
                ->update([
                    'status' => 'released',
                    'active' => null,
                    'hold_token' => null,
                    'released_at' => $now,
                    'release_reason' => substr($reason, 0, 32),
                    'updated_at' => $now,
                ]);

            if ($affected !== 1) {
                return;
            }

            $poolId = (int) $claimRow->pool_id;
            $qty = max(1, (int) $claimRow->quantity);
            $previousStatus = (string) $claimRow->status;

            $counterColumn = match ($previousStatus) {
                'held' => 'held_count',
                'confirmed' => 'confirmed_count',
                'waitlisted' => 'waitlist_count',
                default => null,
            };

            if ($counterColumn !== null) {
                $conn->update(
                    "UPDATE {$poolsTable}
                     SET {$counterColumn} = CASE WHEN {$counterColumn} >= ? THEN {$counterColumn} - ? ELSE 0 END,
                         updated_at = ?
                     WHERE id = ?",
                    [$qty, $qty, $now, $poolId],
                );
            }

            $poolRow = $conn->table($poolsTable)->where('id', $poolId)->first();
            if ($poolRow !== null) {
                $pool = new PoolKey((string) $poolRow->pool_key, is_string($poolRow->tenant_id) ? $poolRow->tenant_id : null);
                $this->dispatchEvent(new CapacityReleased(
                    claimId: $claimId,
                    poolKey: $pool->key,
                    optionValue: (string) $claimRow->option_value,
                    quantity: $qty,
                    reason: $reason,
                    tenantId: $pool->tenantId,
                ));

                if ($previousStatus === 'confirmed' && $this->autoPromoteWaitlist()) {
                    $this->promoteWaitlist($pool, (string) $claimRow->option_value);
                }

                $this->dispatchPoolChanged($pool, $poolId, (string) $claimRow->option_value);
            }
        }, $connName);
    }

    public function releaseByHoldToken(string $holdToken, string $expectedClaimantRef, string $reason = 'released'): bool
    {
        if (trim($holdToken) === '') {
            return false;
        }

        $conn = $this->connection();
        $claimsTable = FormCapacityClaim::configuredTable();
        $claimRow = $conn->table($claimsTable)
            ->where('hold_token', $holdToken)
            ->where('status', 'held')
            ->first();

        if ($claimRow === null) {
            return false;
        }

        if (! hash_equals((string) $claimRow->claimant_ref, $expectedClaimantRef)) {
            return false;
        }

        $this->release((string) $claimRow->id, $reason);

        return true;
    }

    public function releaseByClaimantRef(string $claimantRef, string $reason = 'manual', ?string $tenantId = null): int
    {
        $conn = $this->connection();
        $claimsTable = FormCapacityClaim::configuredTable();

        $query = $conn->table($claimsTable)
            ->select(['id'])
            ->where('claimant_ref', $claimantRef)
            ->whereNotNull('active');

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        $claimIds = $query->orderBy('id')->pluck('id')->all();
        $released = 0;

        foreach ($claimIds as $claimId) {
            if (is_string($claimId)) {
                $this->release($claimId, $reason);
                $released++;
            }
        }

        return $released;
    }

    public function releaseBySubmissionId(string $submissionId, string $reason = 'rejected', ?string $tenantId = null): int
    {
        $conn = $this->connection();
        $claimsTable = FormCapacityClaim::configuredTable();

        $query = $conn->table($claimsTable)
            ->select(['id'])
            ->where('submission_id', $submissionId)
            ->whereNotNull('active');

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        $claimIds = $query->orderBy('id')->pluck('id')->all();
        $released = 0;

        foreach ($claimIds as $claimId) {
            if (is_string($claimId)) {
                $this->release($claimId, $reason);
                $released++;
            }
        }

        return $released;
    }

    public function releaseExpiredHolds(?PoolKey $pool = null): int
    {
        $conn = $this->connection();
        $poolsTable = FormCapacityPool::configuredTable();

        $poolIds = null;
        if ($pool !== null) {
            $query = $conn->table($poolsTable)
                ->select(['id'])
                ->where('pool_key', $pool->key);

            if ($pool->tenantId === null) {
                $query->whereNull('tenant_id');
            } else {
                $query->where('tenant_id', $pool->tenantId);
            }

            $poolIds = array_values(array_map(static fn (mixed $id): int => (int) $id, $query->pluck('id')->all()));
            if ($poolIds === []) {
                return 0;
            }
        }

        return $this->releaseExpiredHoldsForPoolIds($poolIds);
    }

    public function promoteWaitlist(PoolKey $pool, string|int $value): ?CapacityClaim
    {
        $valueStr = (string) $value;
        $connName = $this->configuredConnectionName();

        /** @var CapacityClaim|null $promoted */
        $promoted = $this->runInTransaction(function () use ($pool, $valueStr): ?CapacityClaim {
            $conn = $this->connection();
            $poolsTable = FormCapacityPool::configuredTable();
            $claimsTable = FormCapacityClaim::configuredTable();

            $poolRow = $conn->table($poolsTable)
                ->where('scope_hash', $pool->scopeHash($valueStr))
                ->first();

            if ($poolRow === null) {
                return null;
            }

            $poolId = (int) $poolRow->id;
            $candidate = $conn->table($claimsTable)
                ->where('pool_id', $poolId)
                ->where('status', 'waitlisted')
                ->whereNotNull('active')
                ->orderBy('waitlist_position')
                ->orderBy('created_at')
                ->orderBy('id')
                ->first();

            if ($candidate === null) {
                return null;
            }

            $qty = max(1, (int) $candidate->quantity);
            $now = CarbonImmutable::now('UTC')->toDateTimeString();

            $reserved = $conn->update(
                "UPDATE {$poolsTable}
                 SET confirmed_count = confirmed_count + ?,
                     waitlist_count = CASE WHEN waitlist_count >= ? THEN waitlist_count - ? ELSE 0 END,
                     updated_at = ?
                 WHERE id = ?
                   AND (capacity IS NULL OR confirmed_count + held_count + ? <= capacity)",
                [$qty, $qty, $qty, $now, $poolId, $qty],
            );

            if ($reserved === 0) {
                return null;
            }

            $flipped = $conn->table($claimsTable)
                ->where('id', (string) $candidate->id)
                ->where('status', 'waitlisted')
                ->whereNotNull('active')
                ->update([
                    'status' => 'confirmed',
                    'waitlist_position' => null,
                    'updated_at' => $now,
                ]);

            if ($flipped !== 1) {
                // Roll back counter mutation inside this transaction by throwing or explicitly reversing.
                $conn->update(
                    "UPDATE {$poolsTable}
                     SET confirmed_count = CASE WHEN confirmed_count >= ? THEN confirmed_count - ? ELSE 0 END,
                         waitlist_count = waitlist_count + ?,
                         updated_at = ?
                     WHERE id = ?",
                    [$qty, $qty, $qty, $now, $poolId],
                );

                return null;
            }

            $this->dispatchEvent(new CapacityWaitlistPromoted(
                claimId: (string) $candidate->id,
                poolKey: $pool->key,
                optionValue: $valueStr,
                quantity: $qty,
                submissionId: is_string($candidate->submission_id) ? $candidate->submission_id : null,
                tenantId: $pool->tenantId,
            ));
            $this->dispatchPoolChanged($pool, $poolId, $valueStr);

            return new CapacityClaim(
                id: (string) $candidate->id,
                poolKey: $pool->key,
                optionValue: $valueStr,
                status: 'confirmed',
                quantity: $qty,
                claimantType: (string) $candidate->claimant_type,
                claimantRef: (string) $candidate->claimant_ref,
                submissionId: is_string($candidate->submission_id) ? $candidate->submission_id : null,
                tenantId: $pool->tenantId,
            );
        }, $connName);

        return $promoted;
    }

    private function confirmSingleInTransaction(
        PoolKey $pool,
        int $poolId,
        string $valueStr,
        int $quantity,
        ClaimantRef $claimant,
        ?string $holdToken,
    ): CapacityClaim {
        $conn = $this->connection();
        $poolsTable = FormCapacityPool::configuredTable();
        $claimsTable = FormCapacityClaim::configuredTable();
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        // 1a. Attempt to convert an unexpired matching hold token.
        if ($holdToken !== null && trim($holdToken) !== '') {
            $holdRow = $conn->table($claimsTable)
                ->where('hold_token', $holdToken)
                ->where('pool_id', $poolId)
                ->where('status', 'held')
                ->whereNotNull('active')
                ->where('expires_at', '>', $now)
                ->first();

            if ($holdRow !== null) {
                $heldQty = max(1, (int) $holdRow->quantity);
                $diff = $quantity - $heldQty;

                if ($diff > 0) {
                    $poolUpdated = $conn->update(
                        "UPDATE {$poolsTable}
                         SET held_count = CASE WHEN held_count >= ? THEN held_count - ? ELSE 0 END,
                             confirmed_count = confirmed_count + ?,
                             updated_at = ?
                         WHERE id = ?
                           AND (capacity IS NULL OR confirmed_count + held_count + ? <= capacity)",
                        [$heldQty, $heldQty, $quantity, $now, $poolId, $diff],
                    );
                } else {
                    $poolUpdated = $conn->update(
                        "UPDATE {$poolsTable}
                         SET held_count = CASE WHEN held_count >= ? THEN held_count - ? ELSE 0 END,
                             confirmed_count = confirmed_count + ?,
                             updated_at = ?
                         WHERE id = ?",
                        [$heldQty, $heldQty, $quantity, $now, $poolId],
                    );
                }

                if ($poolUpdated === 1) {
                    $converted = $conn->table($claimsTable)
                        ->where('id', (string) $holdRow->id)
                        ->where('status', 'held')
                        ->where('expires_at', '>', $now)
                        ->update([
                            'status' => 'confirmed',
                            'claimant_type' => $claimant->type,
                            'claimant_ref' => $claimant->ref,
                            'submission_id' => $claimant->submissionId,
                            'quantity' => $quantity,
                            'hold_token' => null,
                            'expires_at' => null,
                            'updated_at' => $now,
                        ]);

                    if ($converted === 1) {
                        $claimId = (string) $holdRow->id;
                        $this->dispatchEvent(new CapacityClaimed(
                            claimId: $claimId,
                            poolKey: $pool->key,
                            optionValue: $valueStr,
                            quantity: $quantity,
                            submissionId: $claimant->submissionId,
                            tenantId: $pool->tenantId,
                        ));
                        $this->dispatchPoolChanged($pool, $poolId, $valueStr);

                        return new CapacityClaim(
                            id: $claimId,
                            poolKey: $pool->key,
                            optionValue: $valueStr,
                            status: 'confirmed',
                            quantity: $quantity,
                            claimantType: $claimant->type,
                            claimantRef: $claimant->ref,
                            submissionId: $claimant->submissionId,
                            tenantId: $pool->tenantId,
                        );
                    }
                }
            }
        }

        // 1b. Fresh portable conditional UPDATE claim.
        $affected = $conn->update(
            "UPDATE {$poolsTable}
             SET confirmed_count = confirmed_count + ?, updated_at = ?
             WHERE id = ?
               AND (capacity IS NULL OR confirmed_count + held_count + ? <= capacity)",
            [$quantity, $now, $poolId, $quantity],
        );

        if ($affected === 0) {
            throw new CapacityExhaustedException(
                message: "Option [{$valueStr}] is now full.",
                poolKey: $pool->key,
                optionValue: $valueStr,
            );
        }

        $claimId = (string) Str::ulid();
        $conn->table($claimsTable)->insert([
            'id' => $claimId,
            'tenant_id' => $pool->tenantId,
            'pool_id' => $poolId,
            'option_value' => $valueStr,
            'claimant_type' => $claimant->type,
            'claimant_ref' => $claimant->ref,
            'submission_id' => $claimant->submissionId,
            'status' => 'confirmed',
            'active' => true,
            'quantity' => $quantity,
            'hold_token' => null,
            'expires_at' => null,
            'waitlist_position' => null,
            'released_at' => null,
            'release_reason' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->dispatchEvent(new CapacityClaimed(
            claimId: $claimId,
            poolKey: $pool->key,
            optionValue: $valueStr,
            quantity: $quantity,
            submissionId: $claimant->submissionId,
            tenantId: $pool->tenantId,
        ));
        $this->dispatchPoolChanged($pool, $poolId, $valueStr);

        return new CapacityClaim(
            id: $claimId,
            poolKey: $pool->key,
            optionValue: $valueStr,
            status: 'confirmed',
            quantity: $quantity,
            claimantType: $claimant->type,
            claimantRef: $claimant->ref,
            submissionId: $claimant->submissionId,
            tenantId: $pool->tenantId,
        );
    }

    /**
     * @param  list<int>|null  $poolIds
     */
    private function releaseExpiredHoldsForPoolIds(?array $poolIds): int
    {
        $conn = $this->connection();
        $claimsTable = FormCapacityClaim::configuredTable();
        $poolsTable = FormCapacityPool::configuredTable();
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        $query = $conn->table($claimsTable)
            ->select(['id', 'pool_id', 'option_value', 'quantity', 'tenant_id'])
            ->where('status', 'held')
            ->whereNotNull('active')
            ->where('expires_at', '<=', $now)
            ->orderBy('pool_id')
            ->orderBy('id');

        if ($poolIds !== null && $poolIds !== []) {
            $query->whereIn('pool_id', $poolIds);
        }

        $expiredRows = $query->get();
        $releasedCount = 0;

        foreach ($expiredRows as $row) {
            $updated = $conn->table($claimsTable)
                ->where('id', (string) $row->id)
                ->where('status', 'held')
                ->whereNotNull('active')
                ->where('expires_at', '<=', $now)
                ->update([
                    'status' => 'released',
                    'active' => null,
                    'hold_token' => null,
                    'released_at' => $now,
                    'release_reason' => 'expired',
                    'updated_at' => $now,
                ]);

            if ($updated !== 1) {
                continue;
            }

            $qty = max(1, (int) $row->quantity);
            $poolId = (int) $row->pool_id;
            $conn->update(
                "UPDATE {$poolsTable}
                 SET held_count = CASE WHEN held_count >= ? THEN held_count - ? ELSE 0 END,
                     updated_at = ?
                 WHERE id = ?",
                [$qty, $qty, $now, $poolId],
            );

            $releasedCount++;

            $poolRow = $conn->table($poolsTable)->where('id', $poolId)->first();
            if ($poolRow !== null) {
                $poolKey = (string) $poolRow->pool_key;
                $tenantId = is_string($poolRow->tenant_id) ? $poolRow->tenant_id : null;
                $this->dispatchEvent(new CapacityReleased(
                    claimId: (string) $row->id,
                    poolKey: $poolKey,
                    optionValue: (string) $row->option_value,
                    quantity: $qty,
                    reason: 'expired',
                    tenantId: $tenantId,
                ));
                $this->dispatchPoolChanged(new PoolKey($poolKey, $tenantId), $poolId, (string) $row->option_value);
            }
        }

        return $releasedCount;
    }

    private function releaseActiveHoldForClaimant(int $poolId, string $claimantRef, string $reason): void
    {
        $conn = $this->connection();
        $claimsTable = FormCapacityClaim::configuredTable();
        $existing = $conn->table($claimsTable)
            ->select(['id'])
            ->where('pool_id', $poolId)
            ->where('claimant_ref', $claimantRef)
            ->where('status', 'held')
            ->whereNotNull('active')
            ->pluck('id')
            ->all();

        foreach ($existing as $id) {
            if (is_string($id)) {
                $this->release($id, $reason);
            }
        }
    }

    private function ensurePool(PoolKey $pool, string $optionValue): int
    {
        $conn = $this->connection();
        $poolsTable = FormCapacityPool::configuredTable();
        $scopeHash = $pool->scopeHash($optionValue);

        $row = $conn->table($poolsTable)->where('scope_hash', $scopeHash)->first();
        if ($row !== null && isset($row->id) && is_numeric($row->id)) {
            return (int) $row->id;
        }

        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $conn->table($poolsTable)->insertOrIgnore([
            'scope_hash' => $scopeHash,
            'tenant_id' => $pool->tenantId,
            'pool_key' => $pool->key,
            'option_value' => $optionValue,
            'capacity' => null,
            'confirmed_count' => 0,
            'held_count' => 0,
            'waitlist_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $row = $conn->table($poolsTable)->where('scope_hash', $scopeHash)->first();
        if ($row === null || ! isset($row->id) || ! is_numeric($row->id)) {
            throw new \RuntimeException("Failed to create or locate capacity pool [{$pool->key}:{$optionValue}].");
        }

        return (int) $row->id;
    }

    private function dispatchPoolChanged(PoolKey $pool, int $poolId, string $optionValue): void
    {
        $conn = $this->connection();
        $row = $conn->table(FormCapacityPool::configuredTable())->where('id', $poolId)->first();
        if ($row === null) {
            return;
        }

        $snapshot = CapacitySnapshot::fromCounts(
            capacity: $row->capacity !== null ? (int) $row->capacity : null,
            confirmed: (int) $row->confirmed_count,
            held: (int) $row->held_count,
            waitlisted: (int) $row->waitlist_count,
            lowThreshold: $this->showRemainingBelow(),
        );

        $this->dispatchEvent(new CapacityChanged(
            poolKey: $pool->key,
            optionValue: $optionValue,
            state: $snapshot->state->value,
            remaining: $snapshot->remaining,
            tenantId: $pool->tenantId,
        ));
    }

    private function runInTransaction(\Closure $callback, ?string $connName): mixed
    {
        if ($this->transactions !== null) {
            return $this->transactions->run($callback, $connName);
        }

        return $this->connection()->transaction($callback);
    }

    private function connection(): ConnectionInterface
    {
        $configured = $this->configuredConnectionName();
        $defaultName = $this->defaultConnectionName();

        if ($configured !== null && $configured !== $defaultName) {
            throw new CapacityConnectionMismatchException($configured, $defaultName);
        }

        return $this->db !== null
            ? $this->db->connection($configured)
            : DB::connection($configured);
    }

    private function configuredConnectionName(): ?string
    {
        $raw = $this->config->get('form-builder.capacity.connection');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
    }

    private function defaultConnectionName(): string
    {
        $raw = $this->config->get('database.default', 'sqlite');

        return is_string($raw) && $raw !== '' ? $raw : 'sqlite';
    }

    private function showRemainingBelow(): int
    {
        $raw = $this->config->get('form-builder.capacity.show_remaining_below', 5);

        return is_int($raw) && $raw >= 0 ? $raw : 5;
    }

    private function autoPromoteWaitlist(): bool
    {
        return $this->config->get('form-builder.capacity.auto_promote_waitlist', true) === true;
    }

    private function generateHoldToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function dispatchEvent(object $event): void
    {
        if (function_exists('event')) {
            event($event);
        }
    }
}

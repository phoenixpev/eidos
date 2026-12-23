<?php

declare(strict_types=1);

namespace Eidos\Forms\Capacity;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Eidos\Forms\Contracts\CapacityStoreContract;
use Eidos\Forms\Exceptions\CapacityExhaustedException;
use Illuminate\Support\Str;

/**
 * In-memory capacity store for fast deterministic tests preserving `confirmed + held <= capacity`.
 */
final class FakeCapacityStore implements CapacityStoreContract
{
    /** @var array<string, int|null> */
    private array $capacities = [];

    /** @var array<string, array{id: string, pool: PoolKey, optionValue: string, status: string, quantity: int, claimantType: string, claimantRef: string, submissionId: ?string, holdToken: ?string, expiresAt: ?CarbonImmutable, waitlistPosition: ?int}> */
    private array $claims = [];

    private int $nextWaitlistPosition = 1;

    private int $lowThreshold = 5;

    private bool $autoPromote = true;

    public function seed(PoolKey $pool, string|int $optionValue, ?int $capacity): void
    {
        $this->capacities[$pool->scopeHash((string) $optionValue)] = $capacity;
    }

    public function autoPromoteWaitlist(bool $enabled = true): void
    {
        $this->autoPromote = $enabled;
    }

    /**
     * @param  list<string|int>  $optionValues
     * @return array<string|int, CapacitySnapshot>
     */
    public function snapshot(PoolKey $pool, array $optionValues): array
    {
        $this->releaseExpiredHolds($pool);

        $result = [];
        foreach ($optionValues as $value) {
            $valueStr = (string) $value;
            $hash = $pool->scopeHash($valueStr);
            $counts = $this->countsFor($hash);
            $capacity = array_key_exists($hash, $this->capacities) ? $this->capacities[$hash] : null;

            $result[$value] = CapacitySnapshot::fromCounts(
                capacity: $capacity,
                confirmed: $counts['confirmed'],
                held: $counts['held'],
                waitlisted: $counts['waitlisted'],
                lowThreshold: $this->lowThreshold,
            );
        }

        return $result;
    }

    public function hold(
        PoolKey $pool,
        string|int $value,
        int $quantity,
        ClaimantRef $claimant,
        CarbonInterface $expiresAt,
    ): CapacityClaim {
        $this->releaseExpiredHolds($pool);
        $qty = max(1, $quantity);
        $valueStr = (string) $value;
        $hash = $pool->scopeHash($valueStr);

        foreach ($this->claims as $id => $existing) {
            if (
                $existing['pool']->scopeHash($existing['optionValue']) === $hash
                && $existing['claimantRef'] === $claimant->ref
                && $existing['status'] === 'held'
            ) {
                $this->release($id, 'changed');
            }
        }

        $counts = $this->countsFor($hash);
        $capacity = array_key_exists($hash, $this->capacities) ? $this->capacities[$hash] : null;
        if ($capacity !== null && ($counts['confirmed'] + $counts['held'] + $qty) > $capacity) {
            throw new CapacityExhaustedException("Option [{$valueStr}] is full.", $pool->key, $valueStr);
        }

        $claimId = (string) Str::ulid();
        $holdToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expiry = CarbonImmutable::instance($expiresAt)->utc();

        $this->claims[$claimId] = [
            'id' => $claimId,
            'pool' => $pool,
            'optionValue' => $valueStr,
            'status' => 'held',
            'quantity' => $qty,
            'claimantType' => $claimant->type,
            'claimantRef' => $claimant->ref,
            'submissionId' => $claimant->submissionId,
            'holdToken' => $holdToken,
            'expiresAt' => $expiry,
            'waitlistPosition' => null,
        ];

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
            expiresAt: $expiry->toIso8601String(),
            tenantId: $pool->tenantId,
        );
    }

    public function confirm(
        PoolKey $pool,
        string|int $value,
        int $quantity,
        ClaimantRef $claimant,
        ?string $holdToken = null,
    ): CapacityClaim {
        $this->releaseExpiredHolds($pool);
        $qty = max(1, $quantity);
        $valueStr = (string) $value;
        $hash = $pool->scopeHash($valueStr);
        $capacity = array_key_exists($hash, $this->capacities) ? $this->capacities[$hash] : null;

        if ($holdToken !== null && $holdToken !== '') {
            foreach ($this->claims as $id => $existing) {
                if (
                    $existing['holdToken'] === $holdToken
                    && $existing['pool']->scopeHash($existing['optionValue']) === $hash
                    && $existing['status'] === 'held'
                ) {
                    $counts = $this->countsFor($hash);
                    $netDelta = $qty - $existing['quantity'];
                    if ($capacity !== null && ($counts['confirmed'] + $counts['held'] + $netDelta) > $capacity) {
                        throw new CapacityExhaustedException("Option [{$valueStr}] is full.", $pool->key, $valueStr);
                    }

                    $this->claims[$id]['status'] = 'confirmed';
                    $this->claims[$id]['quantity'] = $qty;
                    $this->claims[$id]['claimantType'] = $claimant->type;
                    $this->claims[$id]['claimantRef'] = $claimant->ref;
                    $this->claims[$id]['submissionId'] = $claimant->submissionId;
                    $this->claims[$id]['holdToken'] = null;
                    $this->claims[$id]['expiresAt'] = null;

                    return new CapacityClaim(
                        id: $id,
                        poolKey: $pool->key,
                        optionValue: $valueStr,
                        status: 'confirmed',
                        quantity: $qty,
                        claimantType: $claimant->type,
                        claimantRef: $claimant->ref,
                        submissionId: $claimant->submissionId,
                        tenantId: $pool->tenantId,
                    );
                }
            }
        }

        $counts = $this->countsFor($hash);
        if ($capacity !== null && ($counts['confirmed'] + $counts['held'] + $qty) > $capacity) {
            throw new CapacityExhaustedException("Option [{$valueStr}] is full.", $pool->key, $valueStr);
        }

        $claimId = (string) Str::ulid();
        $this->claims[$claimId] = [
            'id' => $claimId,
            'pool' => $pool,
            'optionValue' => $valueStr,
            'status' => 'confirmed',
            'quantity' => $qty,
            'claimantType' => $claimant->type,
            'claimantRef' => $claimant->ref,
            'submissionId' => $claimant->submissionId,
            'holdToken' => null,
            'expiresAt' => null,
            'waitlistPosition' => null,
        ];

        return new CapacityClaim(
            id: $claimId,
            poolKey: $pool->key,
            optionValue: $valueStr,
            status: 'confirmed',
            quantity: $qty,
            claimantType: $claimant->type,
            claimantRef: $claimant->ref,
            submissionId: $claimant->submissionId,
            tenantId: $pool->tenantId,
        );
    }

    public function waitlist(
        PoolKey $pool,
        string|int $value,
        int $quantity,
        ClaimantRef $claimant,
    ): CapacityClaim {
        $qty = max(1, $quantity);
        $valueStr = (string) $value;
        $claimId = (string) Str::ulid();
        $position = $this->nextWaitlistPosition++;

        $this->claims[$claimId] = [
            'id' => $claimId,
            'pool' => $pool,
            'optionValue' => $valueStr,
            'status' => 'waitlisted',
            'quantity' => $qty,
            'claimantType' => $claimant->type,
            'claimantRef' => $claimant->ref,
            'submissionId' => $claimant->submissionId,
            'holdToken' => null,
            'expiresAt' => null,
            'waitlistPosition' => $position,
        ];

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
    }

    public function release(string $claimId, string $reason): void
    {
        if (! isset($this->claims[$claimId]) || $this->claims[$claimId]['status'] === 'released') {
            return;
        }

        $previousStatus = $this->claims[$claimId]['status'];
        $pool = $this->claims[$claimId]['pool'];
        $optionValue = $this->claims[$claimId]['optionValue'];

        $this->claims[$claimId]['status'] = 'released';
        $this->claims[$claimId]['holdToken'] = null;
        $this->claims[$claimId]['expiresAt'] = null;

        if ($previousStatus === 'confirmed' && $this->autoPromote) {
            $this->promoteWaitlist($pool, $optionValue);
        }
    }

    public function releaseByHoldToken(string $holdToken, string $expectedClaimantRef, string $reason = 'released'): bool
    {
        foreach ($this->claims as $id => $claim) {
            if (
                $claim['status'] === 'held'
                && $claim['holdToken'] !== null
                && hash_equals($claim['holdToken'], $holdToken)
                && hash_equals($claim['claimantRef'], $expectedClaimantRef)
            ) {
                $this->release($id, $reason);

                return true;
            }
        }

        return false;
    }

    public function releaseByClaimantRef(string $claimantRef, string $reason = 'manual', ?string $tenantId = null): int
    {
        $released = 0;
        foreach ($this->claims as $id => $claim) {
            if ($claim['status'] === 'released' || $claim['claimantRef'] !== $claimantRef) {
                continue;
            }
            if ($tenantId !== null && $claim['pool']->tenantId !== $tenantId) {
                continue;
            }
            $this->release($id, $reason);
            $released++;
        }

        return $released;
    }

    public function releaseBySubmissionId(string $submissionId, string $reason = 'rejected', ?string $tenantId = null): int
    {
        $released = 0;
        foreach ($this->claims as $id => $claim) {
            if ($claim['status'] === 'released' || $claim['submissionId'] !== $submissionId) {
                continue;
            }
            if ($tenantId !== null && $claim['pool']->tenantId !== $tenantId) {
                continue;
            }
            $this->release($id, $reason);
            $released++;
        }

        return $released;
    }

    public function releaseExpiredHolds(?PoolKey $pool = null): int
    {
        $now = CarbonImmutable::now('UTC');
        $released = 0;

        foreach ($this->claims as $id => $claim) {
            if ($claim['status'] !== 'held' || $claim['expiresAt'] === null) {
                continue;
            }
            if ($pool !== null && ($claim['pool']->key !== $pool->key || $claim['pool']->tenantId !== $pool->tenantId)) {
                continue;
            }
            if ($claim['expiresAt']->lessThanOrEqualTo($now)) {
                $this->claims[$id]['status'] = 'released';
                $this->claims[$id]['holdToken'] = null;
                $released++;
            }
        }

        return $released;
    }

    public function promoteWaitlist(PoolKey $pool, string|int $value): ?CapacityClaim
    {
        $valueStr = (string) $value;
        $hash = $pool->scopeHash($valueStr);

        $candidates = array_filter(
            $this->claims,
            static fn (array $claim): bool => $claim['pool']->scopeHash($claim['optionValue']) === $hash
                && $claim['status'] === 'waitlisted',
        );

        if ($candidates === []) {
            return null;
        }

        usort(
            $candidates,
            static fn (array $a, array $b): int => ($a['waitlistPosition'] ?? PHP_INT_MAX) <=> ($b['waitlistPosition'] ?? PHP_INT_MAX),
        );

        $head = $candidates[0];
        $counts = $this->countsFor($hash);
        $capacity = array_key_exists($hash, $this->capacities) ? $this->capacities[$hash] : null;
        if ($capacity !== null && ($counts['confirmed'] + $counts['held'] + $head['quantity']) > $capacity) {
            return null;
        }

        $existing = $this->claims[$head['id']];
        $existing['status'] = 'confirmed';
        $existing['waitlistPosition'] = null;
        $this->claims[$head['id']] = $existing;

        return new CapacityClaim(
            id: $head['id'],
            poolKey: $pool->key,
            optionValue: $valueStr,
            status: 'confirmed',
            quantity: $head['quantity'],
            claimantType: $head['claimantType'],
            claimantRef: $head['claimantRef'],
            submissionId: $head['submissionId'],
            tenantId: $pool->tenantId,
        );
    }

    public function reset(): void
    {
        $this->capacities = [];
        $this->claims = [];
        $this->nextWaitlistPosition = 1;
    }

    /**
     * @return array{confirmed: int, held: int, waitlisted: int}
     */
    private function countsFor(string $scopeHash): array
    {
        $confirmed = 0;
        $held = 0;
        $waitlisted = 0;

        foreach ($this->claims as $claim) {
            if ($claim['pool']->scopeHash($claim['optionValue']) !== $scopeHash) {
                continue;
            }
            if ($claim['status'] === 'confirmed') {
                $confirmed += $claim['quantity'];
            } elseif ($claim['status'] === 'held') {
                $held += $claim['quantity'];
            } elseif ($claim['status'] === 'waitlisted') {
                $waitlisted += $claim['quantity'];
            }
        }

        return [
            'confirmed' => $confirmed,
            'held' => $held,
            'waitlisted' => $waitlisted,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Carbon\CarbonInterface;
use Eidos\Forms\Capacity\CapacityClaim;
use Eidos\Forms\Capacity\CapacitySnapshot;
use Eidos\Forms\Capacity\ClaimantRef;
use Eidos\Forms\Capacity\PoolKey;
use Eidos\Forms\Exceptions\CapacityExhaustedException;

interface CapacityStoreContract
{
    /**
     * @param  list<string|int>  $optionValues
     * @return array<string|int, CapacitySnapshot>
     */
    public function snapshot(PoolKey $pool, array $optionValues): array;

    /**
     * @throws CapacityExhaustedException
     */
    public function hold(
        PoolKey $pool,
        string|int $value,
        int $quantity,
        ClaimantRef $claimant,
        CarbonInterface $expiresAt,
    ): CapacityClaim;

    /**
     * Converts a hold (if token given and valid) or claims fresh.
     *
     * @throws CapacityExhaustedException
     */
    public function confirm(
        PoolKey $pool,
        string|int $value,
        int $quantity,
        ClaimantRef $claimant,
        ?string $holdToken = null,
    ): CapacityClaim;

    public function waitlist(
        PoolKey $pool,
        string|int $value,
        int $quantity,
        ClaimantRef $claimant,
    ): CapacityClaim;

    /**
     * Idempotent release of a claim by ID.
     */
    public function release(string $claimId, string $reason): void;

    public function releaseExpiredHolds(?PoolKey $pool = null): int;

    public function promoteWaitlist(PoolKey $pool, string|int $value): ?CapacityClaim;
}

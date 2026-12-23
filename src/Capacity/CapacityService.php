<?php

declare(strict_types=1);

namespace Eidos\Forms\Capacity;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\CapacityProviderContract;
use Eidos\Forms\Contracts\CapacityStoreContract;
use Eidos\Forms\Exceptions\CapacityExhaustedException;
use Eidos\Forms\Fields\AbstractOptionField;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;

final class CapacityService
{
    public function __construct(
        private readonly CapacityManager $manager,
        private readonly ConfigRepository $config,
        private readonly Container $container,
    ) {}

    public function store(): CapacityStoreContract
    {
        return $this->manager->driver();
    }

    public function poolKeyForField(AbstractOptionField $field, string $formKey, string $fieldPath, ?string $tenantId = null): PoolKey
    {
        $explicit = $field->getCapacityPoolKey();

        return $explicit !== null
            ? new PoolKey($explicit, $tenantId)
            : PoolKey::forField($formKey, $fieldPath, $tenantId);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @return array<string|int, int|null>
     */
    public function resolveCapacities(
        AbstractOptionField $field,
        string $formKey,
        string $fieldPath,
        ?string $tenantId = null,
        array $state = [],
        array $context = [],
    ): array {
        $capacities = $field->getStaticOptionCapacities();

        $provider = $field->getCapacityProvider();
        if ($provider !== null) {
            $instance = is_string($provider)
                ? $this->container->make($provider)
                : $provider;

            if ($instance instanceof CapacityProviderContract) {
                $dynamic = $instance->capacities(new CapacityContext(
                    formKey: $formKey,
                    fieldPath: $fieldPath,
                    tenantId: $tenantId,
                    state: $state,
                    context: $context,
                ));

                foreach ($dynamic as $key => $cap) {
                    $capacities[$key] = $cap;
                }
            }
        }

        return $capacities;
    }

    /**
     * Sync configured capacities (database driver) and return snapshots for the field options.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @return array<string|int, CapacitySnapshot>
     */
    public function snapshotField(
        AbstractOptionField $field,
        string $formKey,
        string $fieldPath,
        ?string $tenantId = null,
        array $state = [],
        array $context = [],
    ): array {
        $pool = $this->poolKeyForField($field, $formKey, $fieldPath, $tenantId);
        $capacities = $this->resolveCapacities($field, $formKey, $fieldPath, $tenantId, $state, $context);
        $store = $this->store();

        if ($store instanceof DatabaseCapacityStore && $capacities !== []) {
            $store->syncCapacities($pool, $capacities);
        } elseif ($store instanceof FakeCapacityStore) {
            foreach ($capacities as $optionValue => $cap) {
                $store->seed($pool, $optionValue, $cap);
            }
        }

        $values = array_keys($capacities);

        return $store->snapshot($pool, $values);
    }

    public function createHold(
        AbstractOptionField $field,
        string $formKey,
        string $fieldPath,
        string|int $optionValue,
        int $quantity,
        ClaimantRef $claimant,
        ?string $tenantId = null,
    ): CapacityClaim {
        $pool = $this->poolKeyForField($field, $formKey, $fieldPath, $tenantId);
        $store = $this->store();
        $capacities = $this->resolveCapacities($field, $formKey, $fieldPath, $tenantId);

        if ($store instanceof DatabaseCapacityStore && $capacities !== []) {
            $store->syncCapacities($pool, $capacities);
        } elseif ($store instanceof FakeCapacityStore) {
            foreach ($capacities as $opt => $cap) {
                $store->seed($pool, $opt, $cap);
            }
        }

        $minutes = $field->getHoldMinutes() ?? $this->defaultHoldMinutes();
        $expiresAt = CarbonImmutable::now('UTC')->addMinutes(max(1, $minutes));

        return $store->hold($pool, $optionValue, max(1, $quantity), $claimant, $expiresAt);
    }

    public function releaseHoldByToken(string $holdToken, string $expectedClaimantRef, string $reason = 'released'): bool
    {
        $store = $this->store();
        if ($store instanceof DatabaseCapacityStore || $store instanceof FakeCapacityStore) {
            return $store->releaseByHoldToken($holdToken, $expectedClaimantRef, $reason);
        }

        return false;
    }

    public function release(string $claimantRef, string $reason = 'manual', ?string $tenantId = null): int
    {
        $store = $this->store();
        if ($store instanceof DatabaseCapacityStore || $store instanceof FakeCapacityStore) {
            return $store->releaseByClaimantRef($claimantRef, $reason, $tenantId);
        }

        return 0;
    }

    public function releaseForSubmission(string $submissionId, string $reason = 'rejected', ?string $tenantId = null): int
    {
        $store = $this->store();
        if ($store instanceof DatabaseCapacityStore || $store instanceof FakeCapacityStore) {
            return $store->releaseBySubmissionId($submissionId, $reason, $tenantId);
        }

        return 0;
    }

    /**
     * Claim all selected option values for a field (supports waitlist fallback when acknowledged).
     *
     * @param  list<string|int>  $selectedValues
     * @param  array<string, string>  $holdTokensByValue
     * @return array{confirmed: list<CapacityClaim>, waitlisted: list<CapacityClaim>}
     *
     * @throws CapacityExhaustedException
     */
    public function claimForField(
        AbstractOptionField $field,
        string $formKey,
        string $fieldPath,
        array $selectedValues,
        int $quantity,
        ClaimantRef $claimant,
        bool $waitlistAcknowledged = false,
        array $holdTokensByValue = [],
        ?string $tenantId = null,
    ): array {
        $pool = $this->poolKeyForField($field, $formKey, $fieldPath, $tenantId);
        $capacities = $this->resolveCapacities($field, $formKey, $fieldPath, $tenantId);
        $store = $this->store();

        if ($store instanceof DatabaseCapacityStore && $capacities !== []) {
            $store->syncCapacities($pool, $capacities);
        } elseif ($store instanceof FakeCapacityStore) {
            foreach ($capacities as $opt => $cap) {
                $store->seed($pool, $opt, $cap);
            }
        }

        $uniqueValues = [];
        foreach ($selectedValues as $val) {
            $valStr = (string) $val;
            if (! array_key_exists($valStr, $uniqueValues) && array_key_exists($valStr, $capacities) && $capacities[$valStr] !== null) {
                $uniqueValues[$valStr] = $val;
            }
        }

        if ($uniqueValues === []) {
            return ['confirmed' => [], 'waitlisted' => []];
        }

        $qty = max(1, $quantity);
        $confirmed = [];
        $waitlisted = [];
        $whenFull = $field->getWhenFullBehavior();
        $maxWaitlist = $field->getMaxWaitlist();

        if ($store instanceof DatabaseCapacityStore && ! $waitlistAcknowledged && $whenFull !== FullBehavior::Waitlist) {
            $batch = [];
            foreach ($uniqueValues as $valStr => $val) {
                $batch[] = [
                    'pool' => $pool,
                    'value' => $val,
                    'quantity' => $qty,
                    'holdToken' => $holdTokensByValue[$valStr] ?? null,
                ];
            }

            return [
                'confirmed' => $store->confirmMany($batch, $claimant),
                'waitlisted' => [],
            ];
        }

        foreach ($uniqueValues as $valStr => $val) {
            try {
                $confirmed[] = $store->confirm($pool, $val, $qty, $claimant, $holdTokensByValue[$valStr] ?? null);
            } catch (CapacityExhaustedException $exception) {
                if ($whenFull !== FullBehavior::Waitlist) {
                    throw $exception;
                }

                $snap = $store->snapshot($pool, [$val])[$val] ?? null;
                $waitlistOpen = $maxWaitlist === null || (($snap->waitlisted ?? 0) + $qty) <= $maxWaitlist;

                if (! $waitlistOpen) {
                    throw new CapacityExhaustedException(
                        message: "Option [{$valStr}] and its waitlist are full.",
                        poolKey: $pool->key,
                        optionValue: $valStr,
                        waitlistAvailable: false,
                        previous: $exception,
                    );
                }

                if (! $waitlistAcknowledged) {
                    throw new CapacityExhaustedException(
                        message: "Option [{$valStr}] is now full. You can join the waitlist.",
                        poolKey: $pool->key,
                        optionValue: $valStr,
                        waitlistAvailable: true,
                        previous: $exception,
                    );
                }

                $waitlisted[] = $store instanceof DatabaseCapacityStore
                    ? $store->waitlist($pool, $val, $qty, $claimant, $maxWaitlist)
                    : $store->waitlist($pool, $val, $qty, $claimant);
            }
        }

        return [
            'confirmed' => $confirmed,
            'waitlisted' => $waitlisted,
        ];
    }

    public function releaseExpiredHolds(?PoolKey $pool = null, ?string $tenantId = null): int
    {
        $store = $this->store();
        if ($store instanceof DatabaseCapacityStore) {
            return $store->releaseExpiredHolds($pool, $tenantId);
        }

        return $store->releaseExpiredHolds($pool);
    }

    public function showRemainingBelow(?AbstractOptionField $field = null): int
    {
        $fieldThreshold = $field?->getShowRemainingBelow();
        if ($fieldThreshold !== null) {
            return $fieldThreshold;
        }

        $configured = $this->config->get('form-builder.capacity.show_remaining_below', 5);

        return is_int($configured) && $configured >= 0 ? $configured : 5;
    }

    private function defaultHoldMinutes(): int
    {
        $configured = $this->config->get('form-builder.capacity.hold_minutes', 10);

        return is_int($configured) && $configured >= 1 ? $configured : 10;
    }
}

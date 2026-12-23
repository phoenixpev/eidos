<?php

declare(strict_types=1);

namespace Eidos\Forms\Facades;

use Closure;
use Eidos\Forms\Capacity\CapacityClaim;
use Eidos\Forms\Capacity\CapacityManager;
use Eidos\Forms\Capacity\CapacityService;
use Eidos\Forms\Capacity\CapacitySnapshot;
use Eidos\Forms\Capacity\ClaimantRef;
use Eidos\Forms\Capacity\FakeCapacityStore;
use Eidos\Forms\Capacity\PoolKey;
use Eidos\Forms\Contracts\CapacityStoreContract;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\FormBuilderRegistry;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;

/**
 * @method static CapacityStoreContract store()
 * @method static PoolKey poolKeyForField(AbstractOptionField $field, string $formKey, string $fieldPath, string|null $tenantId = null)
 * @method static array<string|int, int|null> resolveCapacities(AbstractOptionField $field, string $formKey, string $fieldPath, string|null $tenantId = null, array<string, mixed> $state = [], array<string, mixed> $context = [])
 * @method static array<string|int, CapacitySnapshot> snapshotField(AbstractOptionField $field, string $formKey, string $fieldPath, string|null $tenantId = null, array<string, mixed> $state = [], array<string, mixed> $context = [])
 * @method static CapacityClaim createHold(AbstractOptionField $field, string $formKey, string $fieldPath, string|int $optionValue, int $quantity, ClaimantRef $claimant, string|null $tenantId = null)
 * @method static bool releaseHoldByToken(string $holdToken, string $expectedClaimantRef, string $reason = 'released')
 * @method static int release(string $claimantRef, string $reason = 'manual', string|null $tenantId = null)
 * @method static int releaseForSubmission(string $submissionId, string $reason = 'rejected', string|null $tenantId = null)
 * @method static array{confirmed: list<CapacityClaim>, waitlisted: list<CapacityClaim>} claimForField(AbstractOptionField $field, string $formKey, string $fieldPath, list<string|int> $selectedValues, int $quantity, ClaimantRef $claimant, bool $waitlistAcknowledged = false, array<string, string> $holdTokensByValue = [], string|null $tenantId = null)
 * @method static int releaseExpiredHolds(PoolKey|null $pool = null)
 * @method static int showRemainingBelow(AbstractOptionField|null $field = null)
 *
 * @see CapacityService
 * @see CapacityManager
 */
final class Capacity extends Facade
{
    public static function driver(?string $driver = null): CapacityStoreContract
    {
        return self::manager()->driver($driver);
    }

    public static function fake(?FakeCapacityStore $store = null): FakeCapacityStore
    {
        return self::manager()->fake($store);
    }

    public static function clearFake(): void
    {
        self::manager()->clearFake();
    }

    public static function extend(string $driver, Closure $callback): CapacityManager
    {
        $container = self::getFacadeApplication() ?? Container::getInstance();
        if ($container->bound(FormBuilderRegistry::class)) {
            $container->make(FormBuilderRegistry::class)->registerCapacityDriver($driver, $callback);

            return $container->make(CapacityManager::class);
        }

        $manager = self::manager();
        $manager->extend($driver, $callback);

        return $manager;
    }

    protected static function getFacadeAccessor(): string
    {
        return CapacityService::class;
    }

    private static function manager(): CapacityManager
    {
        $container = self::getFacadeApplication() ?? Container::getInstance();

        return $container->make(CapacityManager::class);
    }
}

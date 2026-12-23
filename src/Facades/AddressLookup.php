<?php

declare(strict_types=1);

namespace Eidos\Forms\Facades;

use Closure;
use Eidos\Forms\Address\Address;
use Eidos\Forms\Address\AddressProviderManager;
use Eidos\Forms\Address\AddressSuggestion;
use Eidos\Forms\Address\FakeAddressProvider;
use Eidos\Forms\Contracts\AddressProviderContract;
use Illuminate\Support\Facades\Facade;

/**
 * @method static AddressProviderContract driver(string|null $driver = null)
 * @method static string getDefaultDriver()
 * @method static AddressProviderManager extend(string $driver, Closure $callback)
 * @method static FakeAddressProvider fake(array<string, Address|AddressSuggestion|array<string, mixed>> $addresses = [])
 * @method static bool isFaking()
 * @method static void clearFake()
 * @method static AddressProviderManager forgetDrivers()
 *
 * @see AddressProviderManager
 */
final class AddressLookup extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return AddressProviderManager::class;
    }
}

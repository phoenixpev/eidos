<?php

declare(strict_types=1);

namespace Eidos\Forms\Facades;

use Closure;
use Eidos\Forms\Contracts\GeocoderContract;
use Eidos\Forms\Geocode\FakeGeocoder;
use Eidos\Forms\Geocode\GeocodeResult;
use Eidos\Forms\Geocode\GeocoderManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static GeocoderContract driver(string|null $driver = null)
 * @method static string getDefaultDriver()
 * @method static GeocoderManager extend(string $driver, Closure $callback)
 * @method static FakeGeocoder fake(list<GeocodeResult>|array<string, list<GeocodeResult>> $forwardFixtures = [], GeocodeResult|null $reverseFixture = null)
 * @method static bool isFaking()
 * @method static void clearFake()
 * @method static GeocoderManager forgetDrivers()
 *
 * @see GeocoderManager
 */
final class Geocoder extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return GeocoderManager::class;
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Facades;

use Closure;
use Eidos\Forms\Contracts\PaymentGatewayContract;
use Eidos\Forms\Payments\FakePaymentGateway;
use Eidos\Forms\Payments\PaymentManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static PaymentGatewayContract driver(string|null $driver = null)
 * @method static string getDefaultDriver()
 * @method static PaymentManager extend(string $driver, Closure $callback)
 * @method static FakePaymentGateway fake(FakePaymentGateway|null $gateway = null)
 * @method static bool isFaking()
 * @method static void clearFake()
 * @method static void assertNoIntentCreated()
 * @method static PaymentManager forgetDrivers()
 *
 * @see PaymentManager
 */
final class Payments extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return PaymentManager::class;
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai;

use Eidos\Forms\Ai\Drivers\FakeAiDriver;
use Eidos\Forms\Ai\Drivers\LaravelAiDriver;
use Eidos\Forms\Ai\Drivers\NullAiDriver;
use Eidos\Forms\Ai\Drivers\PrismAiDriver;
use Eidos\Forms\Contracts\AiDriverContract;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Support\Manager;

final class AiManager extends Manager
{
    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.ai.driver', 'null');

        return is_string($driver) && trim($driver) !== '' ? trim($driver) : 'null';
    }

    public function isConfigured(): bool
    {
        $driverName = $this->getDefaultDriver();
        if ($driverName === 'null' || $driverName === '') {
            return false;
        }

        $driver = $this->driver($driverName);

        return $driver instanceof AiDriverContract && $driver->capabilities() !== [];
    }

    public function createNullDriver(): AiDriverContract
    {
        return new NullAiDriver;
    }

    public function createFakeDriver(): AiDriverContract
    {
        return new FakeAiDriver;
    }

    public function createLaravelAiDriver(): AiDriverContract
    {
        $provider = $this->config->get('form-builder.ai.drivers.laravel_ai.provider');
        $model = $this->config->get('form-builder.ai.drivers.laravel_ai.model');

        return new LaravelAiDriver(
            provider: is_string($provider) && $provider !== '' ? $provider : null,
            model: is_string($model) && $model !== '' ? $model : null,
        );
    }

    public function createPrismDriver(): AiDriverContract
    {
        $provider = $this->config->get('form-builder.ai.drivers.prism.provider');
        $model = $this->config->get('form-builder.ai.drivers.prism.model');

        return new PrismAiDriver(
            provider: is_string($provider) && $provider !== '' ? $provider : null,
            model: is_string($model) && $model !== '' ? $model : null,
        );
    }

    /**
     * Swap the `fake` AI driver into the container-bound AiManager and return it.
     *
     * @param  array<string, mixed>  $responses
     */
    public static function fake(array $responses = []): FakeAiDriver
    {
        $fake = new FakeAiDriver($responses);
        $container = IlluminateContainer::getInstance();

        $manager = $container->bound(self::class)
            ? $container->make(self::class)
            : new self($container);

        $manager->extend('fake', static fn (): AiDriverContract => $fake);
        $manager->forgetDrivers();

        if ($container->bound('config')) {
            $container->make('config')->set('form-builder.ai.driver', 'fake');
        }

        $container->instance(self::class, $manager);

        return $fake;
    }
}

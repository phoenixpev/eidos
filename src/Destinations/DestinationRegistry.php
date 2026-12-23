<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

use Closure;
use Eidos\Forms\Contracts\OutboundDestinationContract;
use Eidos\Forms\Destinations\Drivers\FakeOutboundDestinationDriver;
use Eidos\Forms\Destinations\Drivers\GoogleSheetsDestinationDriver;
use Eidos\Forms\Destinations\Drivers\HubSpotDestinationDriver;
use Eidos\Forms\Destinations\Drivers\OutboundWebhookDriver;
use Eidos\Forms\Destinations\Drivers\SalesforceDestinationDriver;
use Eidos\Forms\Destinations\Drivers\SlackDestinationDriver;
use Eidos\Forms\Destinations\Drivers\TeamsDestinationDriver;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

final class DestinationRegistry
{
    /** @var array<string, OutboundDestinationContract> */
    private array $instances = [];

    /** @var array<string, Closure(Container): OutboundDestinationContract> */
    private array $customCreators = [];

    private ?FakeOutboundDestinationDriver $fakeDriver = null;

    public function __construct(
        private readonly Container $container,
    ) {}

    /**
     * @param  Closure(Container): OutboundDestinationContract  $creator
     */
    public function extend(string $driver, Closure $creator): self
    {
        if (trim($driver) === '') {
            throw new InvalidArgumentException('Destination driver name cannot be empty.');
        }

        $this->customCreators[$driver] = $creator;
        unset($this->instances[$driver]);

        return $this;
    }

    public function driver(string $name): OutboundDestinationContract
    {
        if ($this->fakeDriver !== null) {
            return $this->fakeDriver;
        }

        if (isset($this->instances[$name])) {
            return $this->instances[$name];
        }

        if (isset($this->customCreators[$name])) {
            $instance = ($this->customCreators[$name])($this->container);
            $this->instances[$name] = $instance;

            return $instance;
        }

        $instance = match ($name) {
            'webhook' => $this->container->make(OutboundWebhookDriver::class),
            'slack' => $this->container->make(SlackDestinationDriver::class),
            'teams' => $this->container->make(TeamsDestinationDriver::class),
            'google_sheets' => $this->container->make(GoogleSheetsDestinationDriver::class),
            'hubspot' => $this->container->make(HubSpotDestinationDriver::class),
            'salesforce' => $this->container->make(SalesforceDestinationDriver::class),
            default => throw new InvalidArgumentException("Outbound destination driver [{$name}] is not registered."),
        };

        $this->instances[$name] = $instance;

        return $instance;
    }

    public function has(string $name): bool
    {
        return isset($this->customCreators[$name])
            || in_array($name, ['webhook', 'slack', 'teams', 'google_sheets', 'hubspot', 'salesforce'], true);
    }

    /**
     * Swap all drivers with a recording fake for Form::test() assertions.
     */
    public function fake(?FakeOutboundDestinationDriver $driver = null): FakeOutboundDestinationDriver
    {
        $this->fakeDriver = $driver ?? new FakeOutboundDestinationDriver;

        return $this->fakeDriver;
    }

    public function fakeDriver(): ?FakeOutboundDestinationDriver
    {
        return $this->fakeDriver;
    }

    public function resetFake(): void
    {
        $this->fakeDriver = null;
    }

    /**
     * @return list<string>
     */
    public function registeredDrivers(): array
    {
        return array_values(array_unique([
            'webhook',
            'slack',
            'teams',
            'google_sheets',
            'hubspot',
            'salesforce',
            ...array_keys($this->customCreators),
        ]));
    }
}

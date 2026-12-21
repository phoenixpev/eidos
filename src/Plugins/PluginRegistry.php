<?php

declare(strict_types=1);

namespace Eidos\Forms\Plugins;

use Eidos\Forms\Contracts\FormPluginContract;
use Eidos\Forms\FormBuilderRegistry;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class PluginRegistry
{
    private readonly Container $container;

    /** @var array<string, FormPluginContract> */
    private array $plugins = [];

    /** @var array<string, true> */
    private array $registeredIds = [];

    /** @var array<string, true> */
    private array $bootedIds = [];

    private bool $frozen = false;

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function freeze(): void
    {
        $this->frozen = true;
    }

    public function isFrozen(): bool
    {
        return $this->frozen;
    }

    /**
     * @param  FormPluginContract|class-string<FormPluginContract>  $plugin
     */
    public function register(FormPluginContract|string $plugin): self
    {
        $this->assertNotFrozen();

        $instance = $this->resolvePlugin($plugin);
        $id = $this->validateId($instance->id());

        $existing = $this->plugins[$id] ?? null;
        if ($existing !== null) {
            if ($existing::class === $instance::class) {
                return $this;
            }

            throw new InvalidArgumentException(
                "A form plugin with ID [{$id}] is already registered (existing: ".$existing::class.', incoming: '.$instance::class.').',
            );
        }

        $this->plugins[$id] = $instance;

        return $this;
    }

    /**
     * @return array<string, FormPluginContract>
     */
    public function all(): array
    {
        return $this->plugins;
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->plugins);
    }

    public function get(string $id): ?FormPluginContract
    {
        return $this->plugins[$id] ?? null;
    }

    public function registerAll(FormBuilderRegistry $registry): void
    {
        do {
            $progress = false;

            foreach (array_keys($this->plugins) as $id) {
                if (isset($this->registeredIds[$id])) {
                    continue;
                }

                $this->assertNotFrozen();

                $plugin = $this->plugins[$id];
                $this->registeredIds[$id] = true;
                $progress = true;

                try {
                    $plugin->register($registry);
                } catch (Throwable $exception) {
                    unset($this->registeredIds[$id]);

                    throw $exception;
                }
            }
        } while ($progress);
    }

    public function bootAll(FormBuilderRegistry $registry): void
    {
        do {
            $this->registerAll($registry);
            $progress = false;

            foreach (array_keys($this->plugins) as $id) {
                if (isset($this->bootedIds[$id])) {
                    continue;
                }

                $this->assertNotFrozen();

                $plugin = $this->plugins[$id];
                $this->bootedIds[$id] = true;
                $progress = true;

                try {
                    $plugin->boot($registry);
                } catch (Throwable $exception) {
                    unset($this->bootedIds[$id]);

                    throw $exception;
                }
            }
        } while ($progress);
    }

    private function resolvePlugin(FormPluginContract|string $plugin): FormPluginContract
    {
        if ($plugin instanceof FormPluginContract) {
            return $plugin;
        }

        if ($plugin === '' || ! class_exists($plugin) || ! is_a($plugin, FormPluginContract::class, true)) {
            throw new InvalidArgumentException(
                "Plugin class [{$plugin}] must exist and implement ".FormPluginContract::class.'.',
            );
        }

        $instance = $this->container->make($plugin);
        if (! $instance instanceof FormPluginContract) {
            throw new InvalidArgumentException(
                "Plugin class [{$plugin}] did not resolve to an instance of ".FormPluginContract::class.'.',
            );
        }

        return $instance;
    }

    private function validateId(string $id): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $id) === 1) {
            throw new InvalidArgumentException('Form plugin ID contains invalid control characters.');
        }

        $trimmed = trim($id);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Form plugin ID must be a non-empty string.');
        }

        return $trimmed;
    }

    private function assertNotFrozen(): void
    {
        if ($this->frozen) {
            throw new LogicException('PluginRegistry is frozen after boot and cannot be mutated.');
        }
    }
}

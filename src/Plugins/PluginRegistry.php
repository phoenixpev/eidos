<?php

declare(strict_types=1);

namespace Eidos\Forms\Plugins;

use Eidos\Forms\Contracts\FormPluginContract;
use Eidos\Forms\FormBuilderRegistry;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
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

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * @param  FormPluginContract|class-string<FormPluginContract>  $plugin
     */
    public function register(FormPluginContract|string $plugin): self
    {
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
        foreach ($this->plugins as $id => $plugin) {
            if (isset($this->registeredIds[$id])) {
                continue;
            }

            $this->registeredIds[$id] = true;

            try {
                $plugin->register($registry);
            } catch (Throwable $exception) {
                unset($this->registeredIds[$id]);

                throw $exception;
            }
        }
    }

    public function bootAll(FormBuilderRegistry $registry): void
    {
        foreach ($this->plugins as $id => $plugin) {
            if (isset($this->bootedIds[$id])) {
                continue;
            }

            $this->bootedIds[$id] = true;

            try {
                $plugin->boot($registry);
            } catch (Throwable $exception) {
                unset($this->bootedIds[$id]);

                throw $exception;
            }
        }
    }

    /**
     * @param  FormPluginContract|string  $plugin
     */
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
}

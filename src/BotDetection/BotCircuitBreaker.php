<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Cache\Repository as IlluminateCacheRepository;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Throwable;

final class BotCircuitBreaker
{
    public const DEFAULT_FAILURES = 5;

    public const DEFAULT_WINDOW_SECONDS = 60;

    public const DEFAULT_COOLDOWN_SECONDS = 30;

    private readonly Container $container;

    public function __construct(
        ?Container $container = null,
        private readonly ?CacheRepository $cache = null,
        private readonly ?ConfigRepository $config = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function isEnabled(): bool
    {
        return $this->settings()['enabled'];
    }

    public function isOpen(string $detector, ?string $tenantId = null): bool
    {
        $settings = $this->settings();
        if (! $settings['enabled']) {
            return false;
        }

        $cache = $this->cacheRepository();
        if ($cache === null) {
            return false;
        }

        try {
            $openUntil = $cache->get($this->openKey($detector, $tenantId));
            if ($openUntil === null) {
                return false;
            }

            $now = CarbonImmutable::now()->getTimestamp();
            if (is_int($openUntil) && $now < $openUntil) {
                return true;
            }

            if (is_numeric($openUntil) && $now < (int) $openUntil) {
                return true;
            }

            // Half-open: permit exactly one concurrent trial call.
            return ! $cache->add($this->halfOpenKey($detector, $tenantId), 1, $settings['cooldown_seconds']);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Record a transient provider failure. Returns true when this failure trips the breaker open.
     */
    public function recordFailure(string $detector, ?string $tenantId = null): bool
    {
        $settings = $this->settings();
        if (! $settings['enabled']) {
            return false;
        }

        $cache = $this->cacheRepository();
        if ($cache === null) {
            return false;
        }

        try {
            $now = CarbonImmutable::now()->getTimestamp();
            $openKey = $this->openKey($detector, $tenantId);
            $halfOpenKey = $this->halfOpenKey($detector, $tenantId);
            $failsKey = $this->failsKey($detector, $tenantId);

            // A failed half-open trial re-opens the breaker immediately.
            if ($cache->has($openKey)) {
                $cache->put(
                    $openKey,
                    $now + $settings['cooldown_seconds'],
                    $settings['cooldown_seconds'] + $settings['window_seconds'],
                );
                $cache->forget($halfOpenKey);

                return true;
            }

            $cache->add($failsKey, 0, $settings['window_seconds']);
            $incremented = $cache->increment($failsKey);
            if (is_int($incremented)) {
                $count = $incremented;
                if ($count === 1 && $count < $settings['failures']) {
                    // Guard against TTL loss if the key evicted between add() and increment() on Redis.
                    $cache->put($failsKey, 1, $settings['window_seconds']);
                }
            } else {
                $raw = $cache->get($failsKey, 0);
                $count = (is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : 0)) + 1;
                $cache->put($failsKey, $count, $settings['window_seconds']);
            }

            if ($count >= $settings['failures']) {
                $cache->put(
                    $openKey,
                    $now + $settings['cooldown_seconds'],
                    $settings['cooldown_seconds'] + $settings['window_seconds'],
                );
                $cache->forget($failsKey);
                $cache->forget($halfOpenKey);

                return true;
            }

            return false;
        } catch (Throwable) {
            return false;
        }
    }

    public function recordSuccess(string $detector, ?string $tenantId = null): void
    {
        $cache = $this->cacheRepository();
        if ($cache === null) {
            return;
        }

        $failsKey = $this->failsKey($detector, $tenantId);
        $openKey = $this->openKey($detector, $tenantId);
        $halfOpenKey = $this->halfOpenKey($detector, $tenantId);

        try {
            if ($cache instanceof IlluminateCacheRepository) {
                $existing = $cache->many([$failsKey, $openKey, $halfOpenKey]);
            } else {
                $existing = [
                    $failsKey => $cache->get($failsKey),
                    $openKey => $cache->get($openKey),
                    $halfOpenKey => $cache->get($halfOpenKey),
                ];
            }

            foreach ($existing as $key => $value) {
                if ($value !== null) {
                    $cache->forget($key);
                }
            }
        } catch (Throwable) {
            // Cache failures must never break bot verification handling.
        }
    }

    public function cooldownSeconds(): int
    {
        return $this->settings()['cooldown_seconds'];
    }

    /**
     * @return array{enabled: bool, failures: int, window_seconds: int, cooldown_seconds: int}
     */
    private function settings(): array
    {
        $config = $this->configRepository();
        $raw = $config?->get('form-builder.bot_detection.circuit_breaker', []);
        $settings = is_array($raw) ? $raw : [];

        $enabled = array_key_exists('enabled', $settings) ? (bool) $settings['enabled'] : true;
        $failures = $this->positiveInt($settings['failures'] ?? null, self::DEFAULT_FAILURES);
        $windowSeconds = $this->positiveInt($settings['window_seconds'] ?? null, self::DEFAULT_WINDOW_SECONDS);
        $cooldownSeconds = $this->positiveInt($settings['cooldown_seconds'] ?? null, self::DEFAULT_COOLDOWN_SECONDS);

        return [
            'enabled' => $enabled,
            'failures' => $failures,
            'window_seconds' => $windowSeconds,
            'cooldown_seconds' => $cooldownSeconds,
        ];
    }

    private function positiveInt(mixed $value, int $default): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return $default;
    }

    private function failsKey(string $detector, ?string $tenantId = null): string
    {
        return "fb:bot:cb:{$this->tenantScope($tenantId)}:{$detector}:fails";
    }

    private function openKey(string $detector, ?string $tenantId = null): string
    {
        return "fb:bot:cb:{$this->tenantScope($tenantId)}:{$detector}:open";
    }

    private function halfOpenKey(string $detector, ?string $tenantId = null): string
    {
        return "fb:bot:cb:{$this->tenantScope($tenantId)}:{$detector}:half_open";
    }

    private function tenantScope(?string $tenantId): string
    {
        if ($tenantId === null) {
            return 'global';
        }

        try {
            $segment = TenantContext::pathSegment($tenantId);
        } catch (Throwable) {
            $trimmed = trim($tenantId);

            return $trimmed === '' ? 'global' : 't_'.substr(hash('sha256', $trimmed), 0, 24);
        }

        return $segment ?? 'global';
    }

    private function cacheRepository(): ?CacheRepository
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        try {
            if (! $this->container->bound('cache')) {
                return null;
            }

            $factory = $this->container->make('cache');

            return $factory->store();
        } catch (Throwable) {
            return null;
        }
    }

    private function configRepository(): ?ConfigRepository
    {
        if ($this->config !== null) {
            return $this->config;
        }

        if (! $this->container->bound('config')) {
            return null;
        }

        return $this->container->make('config');
    }
}

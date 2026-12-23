<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\EndpointHealthContract;
use Eidos\Forms\Destinations\Drivers\SalesforceDestinationDriver;
use Eidos\Forms\Destinations\Models\FormDestinationConnection;
use Eidos\Forms\Destinations\Models\FormDestinationEndpoint;
use Eidos\Forms\Events\DestinationEndpointCircuitOpened;
use Eidos\Forms\Events\DestinationEndpointDegraded;
use Eidos\Forms\Events\DestinationEndpointDisabled;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

final class EndpointHealthTracker implements EndpointHealthContract
{
    private readonly CacheRepository $cache;

    public function __construct(
        ?CacheRepository $cache = null,
    ) {
        $this->cache = $cache ?? Cache::store();
    }

    public function admit(FormDestinationEndpoint $endpoint): Admission
    {
        if (! $endpoint->enabled || $endpoint->health === EndpointHealthStatus::Disabled) {
            return Admission::suppress($endpoint->disabled_reason ?? 'disabled');
        }

        $needsSfUsageProbe = null;

        if ($endpoint->connection_id !== null) {
            /** @var FormDestinationConnection|null $connection */
            $connection = $endpoint->relationLoaded('connection')
                ? $endpoint->connection
                : FormDestinationConnection::query()->find($endpoint->connection_id);

            if ($connection !== null) {
                if ($connection->status === 'needs_reauth' || $connection->status === 'revoked') {
                    return Admission::suppress('connection_'.$connection->status);
                }

                $usage = $connection->meta['api_usage'] ?? null;
                if (is_array($usage) && is_numeric($usage['used'] ?? null) && is_numeric($usage['limit'] ?? null)) {
                    $limit = (float) $usage['limit'];
                    $pauseRatio = $this->readFloatConfig(
                        'form-builder.integrations.drivers.salesforce.pause_at_usage_ratio',
                        SalesforceDestinationDriver::DEFAULT_PAUSE_USAGE_RATIO,
                    );
                    if ($limit > 0.0 && ((float) $usage['used'] / $limit) >= $pauseRatio) {
                        if (! $this->isUsagePauseElapsed($usage['updated_at'] ?? null)) {
                            return Admission::defer(SalesforceDestinationDriver::USAGE_PAUSE_SECONDS, 'api_usage_limit');
                        }

                        $needsSfUsageProbe = $connection->id;
                    }
                }
            }
        }

        if ($endpoint->health === EndpointHealthStatus::CircuitOpen) {
            $cooldown = max(1, $this->readIntConfig('form-builder.integrations.health.circuit.cooldown_seconds', 300));
            $probeKey = $this->probeCacheKey($endpoint->id);

            // Grant exactly one probe delivery per cooldown window atomically.
            if (! $this->cache->add($probeKey, '1', $cooldown)) {
                return Admission::defer($cooldown, 'circuit_open');
            }
        }

        if ($needsSfUsageProbe !== null) {
            $sfProbeKey = self::salesforceUsageProbeCacheKey($needsSfUsageProbe);
            if (! $this->cache->add($sfProbeKey, '1', SalesforceDestinationDriver::USAGE_PAUSE_SECONDS)) {
                return Admission::defer(SalesforceDestinationDriver::USAGE_PAUSE_SECONDS, 'api_usage_limit');
            }

            // Signal SalesforceDestinationDriver::attempt() to honor this single admitted half-open probe.
            $this->cache->put(self::salesforceUsageProbePendingKey($needsSfUsageProbe), '1', 60);
        }

        return Admission::allow();
    }

    public function onSuccess(FormDestinationEndpoint $endpoint): void
    {
        $now = CarbonImmutable::now('UTC');

        DB::transaction(function () use ($endpoint, $now): void {
            /** @var FormDestinationEndpoint|null $locked */
            $locked = FormDestinationEndpoint::query()
                ->whereKey($endpoint->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return;
            }

            if ($locked->health === EndpointHealthStatus::Disabled || ! $locked->enabled) {
                $locked->last_success_at = $now;
                $locked->save();

                return;
            }

            $locked->health = EndpointHealthStatus::Healthy;
            $locked->consecutive_failures = 0;
            $locked->failing_since = null;
            $locked->circuit_opened_at = null;
            $locked->last_success_at = $now;
            $locked->save();
        });

        $this->cache->forget($this->probeCacheKey($endpoint->id));
    }

    public function onFailure(FormDestinationEndpoint $endpoint, DeliveryResult $result): void
    {
        $now = CarbonImmutable::now('UTC');
        $eventToDispatch = null;
        $openedCooldown = null;

        DB::transaction(function () use ($endpoint, $result, $now, &$eventToDispatch, &$openedCooldown): void {
            /** @var FormDestinationEndpoint|null $locked */
            $locked = FormDestinationEndpoint::query()
                ->whereKey($endpoint->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return;
            }

            $previousHealth = $locked->health;
            $locked->last_failure_at = $now;

            if ($result->disableEndpoint) {
                $reason = $result->disableReason ?? ($result->errorCode ?? 'disabled_by_failure');
                $locked->enabled = false;
                $locked->health = EndpointHealthStatus::Disabled;
                $locked->disabled_at = $now;
                $locked->disabled_reason = mb_substr($reason, 0, 64, 'UTF-8');
                $locked->save();

                if ($previousHealth !== EndpointHealthStatus::Disabled) {
                    $eventToDispatch = new DestinationEndpointDisabled($locked, $reason);
                }

                return;
            }

            // HTTP 429 rate-limit responses honour Retry-After without incrementing the auto-disable failure streak.
            if ($result->outcome === AttemptOutcome::RateLimited) {
                $locked->save();

                return;
            }

            $locked->consecutive_failures++;
            if ($locked->failing_since === null) {
                $locked->failing_since = $now;
            }

            $autoDisableEnabled = $this->readBoolConfig('form-builder.integrations.health.auto_disable.enabled', true);
            $disableAfter = max(1, $this->readIntConfig('form-builder.integrations.health.auto_disable.after_consecutive_failures', 50));
            $minFailingHours = max(0, $this->readIntConfig('form-builder.integrations.health.auto_disable.min_failing_hours', 24));
            $openAfter = max(1, $this->readIntConfig('form-builder.integrations.health.circuit.open_after', 10));
            $cooldown = max(1, $this->readIntConfig('form-builder.integrations.health.circuit.cooldown_seconds', 300));

            $failingThresholdMet = $locked->failing_since->lessThanOrEqualTo($now->subHours($minFailingHours));

            if ($locked->health === EndpointHealthStatus::Disabled || ! $locked->enabled) {
                $locked->save();

                return;
            }

            if ($autoDisableEnabled && $locked->consecutive_failures >= $disableAfter && $failingThresholdMet) {
                $locked->enabled = false;
                $locked->health = EndpointHealthStatus::Disabled;
                $locked->disabled_at = $now;
                $locked->disabled_reason = 'auto_failures';
                $locked->save();

                $eventToDispatch = new DestinationEndpointDisabled($locked, 'auto_failures');

                return;
            }

            if ($locked->consecutive_failures >= $openAfter) {
                $locked->health = EndpointHealthStatus::CircuitOpen;
                $locked->circuit_opened_at = $now;
                $locked->save();

                $openedCooldown = $cooldown;

                if ($previousHealth !== EndpointHealthStatus::CircuitOpen) {
                    $eventToDispatch = new DestinationEndpointCircuitOpened(
                        $locked,
                        $result->errorCode ?? $result->outcome->value,
                    );
                }

                return;
            }

            $locked->health = EndpointHealthStatus::Degraded;
            $locked->save();

            if ($previousHealth === EndpointHealthStatus::Healthy) {
                $eventToDispatch = new DestinationEndpointDegraded(
                    $locked,
                    $result->errorCode ?? $result->outcome->value,
                );
            }
        });

        if ($openedCooldown !== null) {
            $this->cache->put($this->probeCacheKey($endpoint->id), '1', $openedCooldown);
        }

        if ($eventToDispatch !== null) {
            Event::dispatch($eventToDispatch);
        }
    }

    public function probeCacheKey(string $endpointId): string
    {
        return "fb-probe:{$endpointId}";
    }

    public static function salesforceUsageProbeCacheKey(string $connectionId): string
    {
        return "fb:sf-usage-probe:{$connectionId}";
    }

    public static function salesforceUsageProbePendingKey(string $connectionId): string
    {
        return "fb:sf-usage-probe-pending:{$connectionId}";
    }

    private function isUsagePauseElapsed(mixed $updatedAt): bool
    {
        if (! is_string($updatedAt) || trim($updatedAt) === '') {
            return false;
        }

        try {
            $timestamp = CarbonImmutable::parse($updatedAt, 'UTC')->getTimestamp();
        } catch (\Throwable) {
            return false;
        }

        return (CarbonImmutable::now('UTC')->getTimestamp() - $timestamp) >= SalesforceDestinationDriver::USAGE_PAUSE_SECONDS;
    }

    private function readBoolConfig(string $key, bool $default): bool
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_bool($value) ? $value : $default;
    }

    private function readIntConfig(string $key, int $default): int
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }

    private function readFloatConfig(string $key, float $default): float
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_float($value) || is_int($value) ? (float) $value : (is_numeric($value) ? (float) $value : $default);
    }
}

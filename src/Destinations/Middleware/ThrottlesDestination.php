<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Middleware;

use Closure;
use Eidos\Forms\Destinations\Models\FormDestinationEndpoint;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Cache\RateLimiter;
use Illuminate\Container\Container as IlluminateContainer;

final class ThrottlesDestination
{
    public function __construct(
        private readonly string $deliveryId,
    ) {}

    public function handle(object $job, Closure $next): mixed
    {
        /** @var FormWebhookDelivery|null $delivery */
        $delivery = FormWebhookDelivery::query()->with('endpoint')->find($this->deliveryId);
        if ($delivery === null || $delivery->endpoint === null) {
            return $next($job);
        }

        /** @var FormDestinationEndpoint $endpoint */
        $endpoint = $delivery->endpoint;
        $limit = $this->resolveDriverLimit($endpoint->driver);
        if ($limit === null) {
            return $next($job);
        }

        $container = IlluminateContainer::getInstance();
        /** @var RateLimiter $limiter */
        $limiter = $container->make(RateLimiter::class);

        $tenantScope = TenantContext::normalize($endpoint->tenant_id) ?? '_global';
        $bucket = $endpoint->connection_id ?? $endpoint->id;
        $key = "fb-dest:{$tenantScope}:{$bucket}";

        if ($limiter->tooManyAttempts($key, $limit['max'])) {
            $retryAfter = max(1, $limiter->availableIn($key));
            if (method_exists($job, 'release')) {
                $job->release($retryAfter);
            }

            return null;
        }

        $limiter->hit($key, $limit['per_seconds']);

        return $next($job);
    }

    /**
     * @return array{max: int, per_seconds: int}|null
     */
    private function resolveDriverLimit(string $driver): ?array
    {
        $defaults = match ($driver) {
            'slack' => ['max' => 1, 'per_seconds' => 1],
            'teams' => ['max' => 4, 'per_seconds' => 1],
            'google_sheets' => ['max' => 50, 'per_seconds' => 60],
            default => null,
        };

        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $defaults;
        }

        $configured = $container->make('config')->get("form-builder.integrations.drivers.{$driver}.rate_limit");
        if (! is_array($configured)) {
            return $defaults;
        }

        $max = $configured['max'] ?? ($defaults['max'] ?? null);
        $perSeconds = $configured['per_seconds'] ?? ($defaults['per_seconds'] ?? null);

        if (! is_numeric($max) || ! is_numeric($perSeconds) || (int) $max < 1 || (int) $perSeconds < 1) {
            return $defaults;
        }

        return [
            'max' => (int) $max,
            'per_seconds' => (int) $perSeconds,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

use Carbon\CarbonImmutable;
use Closure;

final readonly class EndpointConfig
{
    /**
     * @param  list<DestinationEvent>  $events
     * @param  list<string>  $exclude
     * @param  list<int>  $retrySchedule
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>|null  $whenAst
     * @param  (Closure(OutgoingDelivery): OutgoingDelivery)|null  $beforeSend
     */
    public function __construct(
        public string $key,
        public string $driver,
        public ?string $url = null,
        public ?string $secret = null,
        public ?string $previousSecret = null,
        public ?CarbonImmutable $previousSecretExpiresAt = null,
        public ?string $connectionKey = null,
        public array $events = [DestinationEvent::SubmissionCreated],
        public bool $includeSensitive = false,
        public array $exclude = [],
        public int $timeoutSeconds = 10,
        public int $connectTimeoutSeconds = 5,
        public int $maxAttempts = 8,
        public array $retrySchedule = [10, 60, 300, 1800, 7200, 21600, 43200],
        public array $headers = [],
        public array $options = [],
        public ?array $whenAst = null,
        public ?Closure $beforeSend = null,
        public string $source = 'config',
        public ?string $label = null,
    ) {}

    public function subscribesTo(DestinationEvent $event): bool
    {
        if ($event === DestinationEvent::EndpointTest) {
            return true;
        }

        return in_array($event, $this->events, true);
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return $this->options[$key] ?? $default;
    }

    public function stringOption(string $key, ?string $default = null): ?string
    {
        $value = $this->options[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : $default;
    }

    public function boolOption(string $key, bool $default = false): bool
    {
        $value = $this->options[$key] ?? null;

        return is_bool($value) ? $value : $default;
    }

    public function intOption(string $key, int $default = 0): int
    {
        $value = $this->options[$key] ?? null;

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }

    /**
     * Return a copy merging overrides (form-level overrides config overrides DB).
     *
     * @param  array<string, mixed>  $optionOverrides
     */
    public function withOverrides(
        ?string $url = null,
        ?string $secret = null,
        ?string $previousSecret = null,
        ?CarbonImmutable $previousSecretExpiresAt = null,
        ?string $connectionKey = null,
        array $optionOverrides = [],
    ): self {
        return new self(
            key: $this->key,
            driver: $this->driver,
            url: $url ?? $this->url,
            secret: $secret ?? $this->secret,
            previousSecret: $previousSecret ?? $this->previousSecret,
            previousSecretExpiresAt: $previousSecretExpiresAt ?? $this->previousSecretExpiresAt,
            connectionKey: $connectionKey ?? $this->connectionKey,
            events: $this->events,
            includeSensitive: $this->includeSensitive,
            exclude: $this->exclude,
            timeoutSeconds: $this->timeoutSeconds,
            connectTimeoutSeconds: $this->connectTimeoutSeconds,
            maxAttempts: $this->maxAttempts,
            retrySchedule: $this->retrySchedule,
            headers: $this->headers,
            options: [...$this->options, ...$optionOverrides],
            whenAst: $this->whenAst,
            beforeSend: $this->beforeSend,
            source: $this->source,
            label: $this->label,
        );
    }
}

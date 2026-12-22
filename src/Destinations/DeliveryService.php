<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\DeliveryLoggerContract;
use Eidos\Forms\Contracts\EndpointHealthContract;
use Eidos\Forms\Destinations\Connections\ConnectionManager;
use Eidos\Forms\Destinations\Models\FormDestinationEndpoint;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Destinations\Models\FormWebhookDeliveryAttempt;
use Eidos\Forms\Events\DestinationDeliveryAttempted;
use Eidos\Forms\Events\DestinationDeliveryFailed;
use Eidos\Forms\Events\DestinationDeliverySucceeded;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Support\Facades\Event;
use Throwable;

final class DeliveryService implements DeliveryLoggerContract
{
    public function __construct(
        private readonly DestinationRegistry $registry,
        private readonly EndpointHealthContract $health,
        private readonly DeliveryResponseClassifier $classifier,
        private readonly DestinationHttpClientFactory $httpFactory,
        private readonly ConnectionManager $connectionManager,
    ) {}

    public function recordAttempt(FormWebhookDelivery $delivery, AttemptRecord $attempt): void
    {
        FormWebhookDeliveryAttempt::query()->create([
            'tenant_id' => $delivery->tenant_id,
            'delivery_id' => $delivery->id,
            'attempt_number' => $attempt->attemptNumber,
            'started_at' => $attempt->startedAt,
            'duration_ms' => $attempt->durationMs,
            'outcome' => $attempt->outcome,
            'http_status' => $attempt->httpStatus,
            'error_code' => $attempt->errorCode,
            'error_message' => $attempt->errorMessage,
            'retry_after_seconds' => $attempt->retryAfterSeconds,
            'response_headers' => $attempt->responseHeaders !== [] ? $attempt->responseHeaders : null,
            'response_excerpt' => $attempt->responseExcerpt,
        ]);
    }

    /**
     * Process one queued delivery job execution.
     *
     * Returns the delay in seconds when the job should be released back onto the queue,
     * or null when the delivery reached a terminal state or was already processed.
     */
    public function process(string $deliveryId): ?int
    {
        /** @var FormWebhookDelivery|null $delivery */
        $delivery = FormWebhookDelivery::query()->with('endpoint')->find($deliveryId);
        if ($delivery === null || $delivery->status->isTerminal() || $delivery->status === DeliveryStatus::InFlight) {
            return null;
        }

        /** @var FormDestinationEndpoint|null $endpoint */
        $endpoint = $delivery->endpoint;
        if ($endpoint === null) {
            $delivery->status = DeliveryStatus::Failed;
            $delivery->last_error_code = 'endpoint_missing';
            $delivery->completed_at = CarbonImmutable::now('UTC');
            $delivery->save();

            return null;
        }

        $admission = $this->health->admit($endpoint);
        if ($admission->isSuppressed()) {
            $delivery->status = DeliveryStatus::Suppressed;
            $delivery->next_attempt_at = null;
            $delivery->completed_at = CarbonImmutable::now('UTC');
            $delivery->save();

            return null;
        }

        if ($admission->isDeferred()) {
            return $admission->deferSeconds;
        }

        $config = $this->hydrateEndpointConfig($endpoint);
        $this->executeAttempt($delivery, $endpoint, $config);

        $delivery->refresh();
        if ($delivery->status === DeliveryStatus::Retrying && $delivery->next_attempt_at !== null) {
            return max(1, $delivery->next_attempt_at->getTimestamp() - CarbonImmutable::now('UTC')->getTimestamp());
        }

        return null;
    }

    /**
     * Execute a single attempt, persist the attempt audit row, update endpoint health, and emit events.
     */
    public function executeAttempt(
        FormWebhookDelivery $delivery,
        FormDestinationEndpoint $endpoint,
        EndpointConfig $config,
        bool $bypassCircuit = false,
    ): AttemptRecord {
        $startedAt = CarbonImmutable::now('UTC');
        $previousUncertain = $delivery->outcome_uncertain;

        $delivery->status = DeliveryStatus::InFlight;
        $delivery->attempt_count++;
        $delivery->last_attempt_at = $startedAt;
        $delivery->save();

        $attemptNumber = $delivery->attempt_count;
        $snapshot = $this->buildSnapshotFromDelivery($delivery);
        $scrubStrings = $this->extractScrubStrings($snapshot);
        $driver = $this->registry->driver($endpoint->driver);

        $credentials = null;
        if ($config->connectionKey !== null && $config->connectionKey !== '') {
            try {
                $credentials = $this->connectionManager->credentialsFor($config->connectionKey, $delivery->tenant_id);
            } catch (Throwable) {
                $credentials = null;
            }
        }

        $context = new DeliveryContext(
            delivery: $delivery,
            endpoint: $config,
            snapshot: $snapshot,
            attemptNumber: $attemptNumber,
            previousOutcomeUncertain: $previousUncertain,
            http: null,
            connection: $credentials,
            httpFactory: $this->httpFactory,
            scrubStrings: $scrubStrings,
        );

        try {
            $result = $driver->attempt($context);
        } catch (Throwable $exception) {
            // Never log raw exception messages — they may echo PII or secrets.
            $result = new DeliveryResult(
                outcome: AttemptOutcome::Unknown,
                latencyMs: max(0, (int) round((CarbonImmutable::now('UTC')->getTimestamp() - $startedAt->getTimestamp()) * 1000)),
                errorCode: 'internal_error',
                errorMessage: $exception::class,
            );
        }

        $attemptRecord = AttemptRecord::fromResult($attemptNumber, $startedAt, $result);
        $this->recordAttempt($delivery, $attemptRecord);

        $completedAt = CarbonImmutable::now('UTC');
        $delivery->last_http_status = $result->httpStatus;
        $delivery->last_latency_ms = max(0, $result->latencyMs);
        $delivery->last_error_code = $result->errorCode !== null ? mb_substr($result->errorCode, 0, 64, 'UTF-8') : null;
        $delivery->last_error_message = $result->errorMessage !== null ? mb_substr($result->errorMessage, 0, 500, 'UTF-8') : null;
        $delivery->outcome_uncertain = $result->outcomeUncertain;

        if ($result->externalId !== null) {
            $delivery->external_id = mb_substr($result->externalId, 0, 255, 'UTF-8');
        }

        if ($result->isSuccess()) {
            $delivery->status = DeliveryStatus::Succeeded;
            $delivery->next_attempt_at = null;
            $delivery->completed_at = $completedAt;
            $delivery->save();

            $this->health->onSuccess($endpoint);

            Event::dispatch(new DestinationDeliveryAttempted($delivery, $attemptRecord));
            Event::dispatch(new DestinationDeliverySucceeded($delivery));

            return $attemptRecord;
        }

        if (! $bypassCircuit || $result->disableEndpoint) {
            $this->health->onFailure($endpoint, $result);
        }

        if (! $result->isRetryable() || $attemptNumber >= $delivery->max_attempts) {
            $delivery->status = DeliveryStatus::Failed;
            $delivery->next_attempt_at = null;
            $delivery->completed_at = $completedAt;
            $delivery->save();

            Event::dispatch(new DestinationDeliveryAttempted($delivery, $attemptRecord));
            Event::dispatch(new DestinationDeliveryFailed($delivery, $result));

            return $attemptRecord;
        }

        $jitter = $this->readFloatConfig('form-builder.integrations.retry.jitter', 0.2);
        $maxDelay = $this->readIntConfig('form-builder.integrations.retry.max_delay_seconds', 43200);
        $delaySeconds = $this->classifier->computeBackoffSeconds(
            attemptNumber: $attemptNumber,
            schedule: $config->retrySchedule,
            jitter: $jitter,
            maxDelaySeconds: $maxDelay,
            retryAfterSeconds: $result->retryAfterSeconds,
        );

        $delivery->status = DeliveryStatus::Retrying;
        $delivery->next_attempt_at = $completedAt->addSeconds($delaySeconds);
        $delivery->save();

        Event::dispatch(new DestinationDeliveryAttempted($delivery, $attemptRecord));

        return $attemptRecord;
    }

    /**
     * Merge form-level overrides, global config, and DB endpoint row into an effective EndpointConfig.
     */
    public function hydrateEndpointConfig(FormDestinationEndpoint $endpoint, ?EndpointConfig $override = null): EndpointConfig
    {
        $dbConfig = is_array($endpoint->config) ? $endpoint->config : [];
        $global = $this->readGlobalEndpointConfig($endpoint->key);

        $url = $override->url
            ?? (is_string($global['url'] ?? null) ? $global['url'] : null)
            ?? $endpoint->url;

        $secret = $override->secret
            ?? (is_string($global['secret'] ?? null) ? $global['secret'] : null)
            ?? $endpoint->secret;

        $previousSecret = $override->previousSecret
            ?? (is_string($global['previous_secret'] ?? null) ? $global['previous_secret'] : null)
            ?? $endpoint->previous_secret;

        $previousExpiresAt = $override?->previousSecretExpiresAt;
        if ($previousExpiresAt === null && is_string($global['previous_secret_expires_at'] ?? null) && $global['previous_secret_expires_at'] !== '') {
            $previousExpiresAt = CarbonImmutable::parse($global['previous_secret_expires_at']);
        }
        $previousExpiresAt ??= $endpoint->previous_secret_expires_at;

        $connectionKey = $override->connectionKey
            ?? (is_string($global['connection'] ?? null) ? $global['connection'] : null)
            ?? (is_string($dbConfig['connection'] ?? null) ? $dbConfig['connection'] : null);

        if ($connectionKey === null && $endpoint->connection_id !== null) {
            $connectionKey = $endpoint->connection?->key;
        }

        $timeout = $override->timeoutSeconds
            ?? $this->intValue($dbConfig['timeout_seconds'] ?? null, $this->readIntConfig('form-builder.integrations.webhooks.timeout_seconds', 10));
        $connectTimeout = $override->connectTimeoutSeconds
            ?? $this->intValue($dbConfig['connect_timeout_seconds'] ?? null, $this->readIntConfig('form-builder.integrations.webhooks.connect_timeout_seconds', 5));
        $maxAttempts = $override->maxAttempts
            ?? $this->intValue($dbConfig['max_attempts'] ?? null, $this->readIntConfig('form-builder.integrations.retry.max_attempts', 8));

        $schedule = $override->retrySchedule ?? $this->readScheduleConfig();
        $headers = $override->headers ?? [];
        $exclude = $override->exclude ?? $this->readStringList($dbConfig['exclude'] ?? []);
        $includeSensitive = $override->includeSensitive ?? (($dbConfig['include_sensitive'] ?? false) === true);

        $events = $override->events ?? $this->parseEvents($dbConfig['events'] ?? ['submission.created']);
        $options = [...$dbConfig, ...($override->options ?? [])];

        return new EndpointConfig(
            key: $endpoint->key,
            driver: $endpoint->driver,
            url: $url,
            secret: $secret,
            previousSecret: $previousSecret,
            previousSecretExpiresAt: $previousExpiresAt,
            connectionKey: $connectionKey,
            events: $events,
            includeSensitive: $includeSensitive,
            exclude: $exclude,
            timeoutSeconds: max(1, $timeout),
            connectTimeoutSeconds: max(1, $connectTimeout),
            maxAttempts: max(1, $maxAttempts),
            retrySchedule: $schedule,
            headers: $headers,
            options: $options,
            whenAst: $override?->whenAst,
            beforeSend: $override?->beforeSend,
            source: $endpoint->source,
            label: $endpoint->label ?? $override?->label,
        );
    }

    private function buildSnapshotFromDelivery(FormWebhookDelivery $delivery): DeliverySnapshot
    {
        $headers = [];
        $rawHeaders = $delivery->getAttribute('request_headers');
        if (is_array($rawHeaders)) {
            foreach ($rawHeaders as $name => $value) {
                if (is_string($name) && is_scalar($value)) {
                    $headers[$name] = (string) $value;
                }
            }
        }

        $body = $delivery->request_body ?? '';
        $files = [];
        $decoded = $body !== '' ? json_decode($body, true) : null;
        if (is_array($decoded) && is_array($decoded['_file_descriptors'] ?? null)) {
            /** @var list<array{field: string, index: int, disk: string, path: string, name: string, mime: string, size: int}> $descriptors */
            $descriptors = array_values(array_filter(
                $decoded['_file_descriptors'],
                static fn (mixed $item): bool => is_array($item) && isset($item['disk'], $item['path']),
            ));
            $files = $descriptors;
        }

        return new DeliverySnapshot(
            method: $delivery->request_method,
            target: $delivery->request_target,
            body: $body,
            headers: $headers,
            files: $files,
        );
    }

    /**
     * @return list<string>
     */
    private function extractScrubStrings(DeliverySnapshot $snapshot): array
    {
        $decoded = $snapshot->decodedBody();
        if ($decoded === []) {
            return [];
        }

        $strings = [];
        $data = $decoded['data'] ?? ($decoded['row'] ?? $decoded);
        $this->collectScrubStrings($data, $strings);

        return array_keys($strings);
    }

    /**
     * @param  array<string, true>  $collected
     */
    private function collectScrubStrings(mixed $value, array &$collected): void
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            if (mb_strlen($trimmed, 'UTF-8') >= 4) {
                $collected[$trimmed] = true;
            }

            return;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                $this->collectScrubStrings($item, $collected);
            }
        }
    }

    /**
     * @return list<DestinationEvent>
     */
    private function parseEvents(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [DestinationEvent::SubmissionCreated];
        }

        $events = [];
        foreach ($raw as $entry) {
            if ($entry instanceof DestinationEvent) {
                $events[] = $entry;
            } elseif (is_string($entry)) {
                $parsed = DestinationEvent::tryFrom($entry);
                if ($parsed !== null) {
                    $events[] = $parsed;
                }
            }
        }

        return $events !== [] ? $events : [DestinationEvent::SubmissionCreated];
    }

    /**
     * @return list<string>
     */
    private function readStringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $item) {
            if (is_string($item) && $item !== '') {
                $result[] = $item;
            }
        }

        return $result;
    }

    /**
     * @return list<int>
     */
    private function readScheduleConfig(): array
    {
        $default = [10, 60, 300, 1800, 7200, 21600, 43200];
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        $configured = $container->make('config')->get('form-builder.integrations.retry.schedule', $default);
        if (! is_array($configured) || $configured === []) {
            return $default;
        }

        $schedule = [];
        foreach ($configured as $entry) {
            if (is_numeric($entry) && (int) $entry > 0) {
                $schedule[] = (int) $entry;
            }
        }

        return $schedule !== [] ? $schedule : $default;
    }

    /**
     * @return array<string, mixed>
     */
    private function readGlobalEndpointConfig(string $key): array
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return [];
        }

        $configured = $container->make('config')->get("form-builder.integrations.endpoints.{$key}", []);

        return is_array($configured) ? $configured : [];
    }

    private function intValue(mixed $value, int $default): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }

    private function readIntConfig(string $key, int $default): int
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        return $this->intValue($container->make('config')->get($key, $default), $default);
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

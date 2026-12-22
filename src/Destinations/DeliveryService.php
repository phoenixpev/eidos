<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\DeliveryLoggerContract;
use Eidos\Forms\Contracts\EndpointHealthContract;
use Eidos\Forms\Destinations\Connections\ConnectionManager;
use Eidos\Forms\Destinations\Connections\TransientConnectionException;
use Eidos\Forms\Destinations\Models\FormDestinationEndpoint;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Destinations\Models\FormWebhookDeliveryAttempt;
use Eidos\Forms\Events\DestinationDeliveryAttempted;
use Eidos\Forms\Events\DestinationDeliveryFailed;
use Eidos\Forms\Events\DestinationDeliverySucceeded;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use RuntimeException;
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

        $storeBody = $this->readBoolConfig('form-builder.integrations.log.store_request_body', true);

        /** @var FormDestinationEndpoint|null $endpoint */
        $endpoint = $delivery->endpoint;
        if ($endpoint === null) {
            $now = CarbonImmutable::now('UTC');
            $attributes = [
                'status' => DeliveryStatus::Failed->value,
                'last_error_code' => 'endpoint_missing',
                'next_attempt_at' => null,
                'completed_at' => $now,
                'updated_at' => $now,
            ];
            if (! $storeBody) {
                $attributes['request_body'] = null;
            }

            FormWebhookDelivery::query()
                ->where('id', $delivery->id)
                ->whereIn('status', [DeliveryStatus::Pending->value, DeliveryStatus::Retrying->value])
                ->update($attributes);

            return null;
        }

        $admission = $this->health->admit($endpoint);
        if ($admission->isSuppressed()) {
            $now = CarbonImmutable::now('UTC');
            $attributes = [
                'status' => DeliveryStatus::Suppressed->value,
                'next_attempt_at' => null,
                'completed_at' => $now,
                'updated_at' => $now,
            ];
            if (! $storeBody) {
                $attributes['request_body'] = null;
            }

            FormWebhookDelivery::query()
                ->where('id', $delivery->id)
                ->whereIn('status', [DeliveryStatus::Pending->value, DeliveryStatus::Retrying->value])
                ->update($attributes);

            return null;
        }

        if ($admission->isDeferred()) {
            $deferSeconds = max(1, $admission->deferSeconds);
            $now = CarbonImmutable::now('UTC');
            $deferred = FormWebhookDelivery::query()
                ->where('id', $delivery->id)
                ->whereIn('status', [DeliveryStatus::Pending->value, DeliveryStatus::Retrying->value])
                ->update([
                    'next_attempt_at' => $now->addSeconds($deferSeconds),
                    'updated_at' => $now,
                ]);

            return $deferred === 1 ? $deferSeconds : null;
        }

        $claimedAt = CarbonImmutable::now('UTC');
        $claimed = FormWebhookDelivery::query()
            ->where('id', $delivery->id)
            ->whereIn('status', [DeliveryStatus::Pending->value, DeliveryStatus::Retrying->value])
            ->update([
                'status' => DeliveryStatus::InFlight->value,
                'attempt_count' => DB::raw('attempt_count + 1'),
                'last_attempt_at' => $claimedAt,
                'updated_at' => $claimedAt,
            ]);

        if ($claimed !== 1) {
            return null;
        }

        $delivery->refresh();
        $config = $this->hydrateEndpointConfig($endpoint);
        $this->executeAttempt($delivery, $endpoint, $config, alreadyClaimed: true);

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
        bool $alreadyClaimed = false,
    ): AttemptRecord {
        $startedAt = CarbonImmutable::now('UTC');
        $startNs = hrtime(true);
        $previousUncertain = $delivery->outcome_uncertain;
        $storeBody = $this->readBoolConfig('form-builder.integrations.log.store_request_body', true);

        if (! $alreadyClaimed) {
            $claimed = FormWebhookDelivery::query()
                ->where('id', $delivery->id)
                ->whereIn('status', [DeliveryStatus::Pending->value, DeliveryStatus::Retrying->value])
                ->update([
                    'status' => DeliveryStatus::InFlight->value,
                    'attempt_count' => DB::raw('attempt_count + 1'),
                    'last_attempt_at' => $startedAt,
                    'updated_at' => $startedAt,
                ]);

            if ($claimed !== 1) {
                throw new RuntimeException("Delivery [{$delivery->id}] could not be claimed for execution.");
            }

            $delivery->refresh();
        }

        $attemptNumber = $delivery->attempt_count;
        $snapshot = $this->buildSnapshotFromDelivery($delivery);
        $scrubStrings = $this->extractScrubStrings($snapshot, $config, $endpoint);
        $driver = $this->registry->driver($endpoint->driver);

        $credentials = null;
        $result = null;
        if ($config->connectionKey !== null && $config->connectionKey !== '') {
            try {
                $credentials = $this->connectionManager->credentialsFor($config->connectionKey, $delivery->tenant_id);
            } catch (Throwable $exception) {
                $this->reportException($exception);
                Log::warning('Destination connection credential resolution failed.', [
                    'delivery_id' => $delivery->id,
                    'endpoint_key' => $endpoint->key,
                    'connection_key' => $config->connectionKey,
                    'exception' => $exception::class,
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                ]);

                $latencyMs = max(0, (int) round((hrtime(true) - $startNs) / 1_000_000));
                if (
                    $exception instanceof TransientConnectionException
                    || $exception instanceof LockTimeoutException
                    || $exception instanceof ConnectionException
                ) {
                    $result = new DeliveryResult(
                        outcome: AttemptOutcome::Retryable,
                        latencyMs: $latencyMs,
                        retryAfterSeconds: $exception instanceof TransientConnectionException ? $exception->retryAfterSeconds : null,
                        errorCode: 'connection_refresh_failed',
                        errorMessage: $exception::class,
                    );
                } else {
                    $result = DeliveryResult::permanent(
                        errorCode: 'auth_failed',
                        errorMessage: $exception::class,
                        latencyMs: $latencyMs,
                    );
                }
            }
        }

        if ($result === null) {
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
                $this->reportException($exception);
                Log::error('Unexpected destination driver exception.', [
                    'delivery_id' => $delivery->id,
                    'endpoint_key' => $endpoint->key,
                    'driver' => $endpoint->driver,
                    'exception' => $exception::class,
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                ]);

                // Never persist raw exception messages — they may echo PII or secrets.
                $result = new DeliveryResult(
                    outcome: AttemptOutcome::Unknown,
                    latencyMs: max(0, (int) round((hrtime(true) - $startNs) / 1_000_000)),
                    errorCode: 'internal_error',
                    errorMessage: $exception::class,
                );
            }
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
            if (! $storeBody) {
                $delivery->request_body = null;
            }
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
            if (! $storeBody) {
                $delivery->request_body = null;
            }
            $delivery->save();

            Event::dispatch(new DestinationDeliveryAttempted($delivery, $attemptRecord));
            Event::dispatch(new DestinationDeliveryFailed($delivery, $result));

            return $attemptRecord;
        }

        $jitter = $this->readJitterConfig('form-builder.integrations.retry.jitter', 0.2);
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
            ?? $override?->stringOption('bot_token')
            ?? (is_string($global['bot_token'] ?? null) ? $global['bot_token'] : null)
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
    private function extractScrubStrings(
        DeliverySnapshot $snapshot,
        EndpointConfig $config,
        FormDestinationEndpoint $endpoint,
    ): array {
        /** @var array<string, true> $strings */
        $strings = [];

        $decoded = $snapshot->decodedBody();
        if ($decoded !== []) {
            $rawData = $decoded['data'] ?? ($decoded['row'] ?? $decoded);
            if (is_array($rawData)) {
                /** @var array<string, mixed> $payloadData */
                $payloadData = $rawData;
                $payloadSnapshot = new DestinationPayloadSnapshot(
                    event: DestinationEvent::SubmissionCreated,
                    formKey: '',
                    formVersion: null,
                    schemaHash: null,
                    data: $payloadData,
                );
                foreach ($payloadSnapshot->submittedStringsForScrubbing() as $item) {
                    $strings[$item] = true;
                }
            }
        }

        foreach ([
            $config->secret,
            $config->previousSecret,
            $config->stringOption('bot_token'),
            $endpoint->secret,
            $endpoint->previous_secret,
            $config->url,
            $endpoint->url,
        ] as $secretOrUrl) {
            if (! is_string($secretOrUrl)) {
                continue;
            }

            $trimmed = trim($secretOrUrl);
            if (mb_strlen($trimmed, 'UTF-8') >= 4) {
                $strings[$trimmed] = true;
            }
        }

        foreach ([$config->url, $endpoint->url] as $url) {
            if (! is_string($url) || trim($url) === '') {
                continue;
            }

            $parts = parse_url($url);
            if (! is_array($parts)) {
                continue;
            }

            if (isset($parts['query'])) {
                $queryParams = [];
                parse_str($parts['query'], $queryParams);
                foreach ($queryParams as $value) {
                    if (is_string($value) && mb_strlen(trim($value), 'UTF-8') >= 4) {
                        $strings[trim($value)] = true;
                    }
                }
            }

            if (isset($parts['path'])) {
                $segments = explode('/', $parts['path']);
                $sensitiveNext = false;
                foreach ($segments as $segment) {
                    if ($segment === '') {
                        continue;
                    }

                    $lower = strtolower($segment);
                    if (in_array($lower, ['webhook', 'webhooks', 'hooks', 'services', 'workflows', 'triggers', 'tokens', 'sig', 'signatures'], true)) {
                        $sensitiveNext = true;

                        continue;
                    }

                    if ($sensitiveNext && ! in_array($lower, ['manual', 'paths', 'invoke'], true) && mb_strlen($segment, 'UTF-8') >= 4) {
                        $strings[$segment] = true;
                    } elseif (strlen($segment) >= 24) {
                        $strings[$segment] = true;
                    }
                }
            }
        }

        return array_keys($strings);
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

        return $this->intValue($container->make('config')->get($key, $default), $default);
    }

    private function readJitterConfig(string $key, float $default): float
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);
        if (is_bool($value)) {
            return $value ? 0.2 : 0.0;
        }

        return is_float($value) || is_int($value) ? (float) $value : (is_numeric($value) ? (float) $value : $default);
    }

    private function reportException(Throwable $exception): void
    {
        try {
            $container = IlluminateContainer::getInstance();
            if ($container->bound(ExceptionHandler::class)) {
                $container->make(ExceptionHandler::class)->report($exception);
            }
        } catch (Throwable) {
            // Reporting failures must never break delivery state transitions.
        }
    }
}

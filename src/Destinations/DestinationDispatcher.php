<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

use Carbon\CarbonImmutable;
use Eidos\Forms\Conditions\ConditionEvaluator;
use Eidos\Forms\Destinations\Models\FormDestinationConnection;
use Eidos\Forms\Destinations\Models\FormDestinationEndpoint;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Events\DestinationDeliveryQueued;
use Eidos\Forms\Events\DestinationDeliveryReplayed;
use Eidos\Forms\Exceptions\InvalidDestinationConfigException;
use Eidos\Forms\Jobs\DeliverDestinationJob;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

final class DestinationDispatcher
{
    private const string SENSITIVE_OPTION_PATTERN = '/(secret|token|password|credential|private_key|api_key|authorization)/i';

    public function __construct(
        private readonly DestinationRegistry $registry,
        private readonly DeliveryService $deliveryService,
        private readonly ConditionEvaluator $conditionEvaluator = new ConditionEvaluator,
    ) {}

    /**
     * Dispatch a payload to a list of configured destinations (after DB commit by default).
     *
     * @param  list<Destination|EndpointConfig>  $destinations
     * @param  list<string>  $sensitivePaths
     * @return list<FormWebhookDelivery>
     */
    public function dispatch(
        array $destinations,
        DestinationPayloadSnapshot $payload,
        array $sensitivePaths = [],
        bool $afterCommit = true,
    ): array {
        if ($destinations === []) {
            return [];
        }

        $configs = [];
        foreach ($destinations as $destination) {
            $configs[] = $destination instanceof Destination ? $destination->toEndpointConfig() : $destination;
        }

        $created = [];
        $callback = function () use ($configs, $payload, $sensitivePaths, &$created): void {
            foreach ($configs as $config) {
                $delivery = $this->enqueueSingle($config, $payload, $sensitivePaths, $payload->triggeredBy);
                if ($delivery !== null) {
                    $created[] = $delivery;
                }
            }
        };

        if ($afterCommit) {
            DB::afterCommit($callback);

            return [];
        }

        $callback();

        return $created;
    }

    /**
     * Dispatch a single destination immediately (or after commit).
     *
     * @param  list<string>  $sensitivePaths
     */
    public function dispatchSingle(
        Destination|EndpointConfig $destination,
        DestinationPayloadSnapshot $payload,
        array $sensitivePaths = [],
        bool $afterCommit = true,
        ?string $triggeredBy = null,
    ): ?FormWebhookDelivery {
        $config = $destination instanceof Destination ? $destination->toEndpointConfig() : $destination;

        if ($afterCommit) {
            DB::afterCommit(function () use ($config, $payload, $sensitivePaths, $triggeredBy): void {
                $this->enqueueSingle($config, $payload, $sensitivePaths, $triggeredBy ?? $payload->triggeredBy);
            });

            return null;
        }

        return $this->enqueueSingle($config, $payload, $sensitivePaths, $triggeredBy ?? $payload->triggeredBy);
    }

    /**
     * Resolve or lazily create the `form_destination_endpoints` row holding health & secret state.
     */
    public function resolveOrCreateEndpoint(EndpointConfig $config, ?string $tenantId): FormDestinationEndpoint
    {
        $normalizedTenant = TenantContext::normalize($tenantId);
        $scopeHash = ScopeHash::make($normalizedTenant, 'endpoint', $config->key, null);

        /** @var FormDestinationEndpoint|null $existing */
        $existing = FormDestinationEndpoint::query()
            ->where('scope_hash', $scopeHash)
            ->first();

        $globalConfig = $this->readGlobalEndpointConfig($config->key);
        $url = $config->url ?? (is_string($globalConfig['url'] ?? null) ? $globalConfig['url'] : null);

        if ($existing !== null) {
            if (
                ($existing->source === 'config' || str_starts_with($existing->key, 'notify.'))
                && $url !== null
                && $url !== ''
                && $url !== $existing->url
            ) {
                $existing->url = $url;
                $existing->url_host = DestinationHttpClientFactory::extractHost($url);
                $existing->save();
            }

            return $existing;
        }

        $secret = $config->secret
            ?? (is_string($globalConfig['secret'] ?? null) ? $globalConfig['secret'] : null)
            ?? $config->stringOption('bot_token')
            ?? (is_string($globalConfig['bot_token'] ?? null) ? $globalConfig['bot_token'] : null);
        $previousSecret = $config->previousSecret ?? (is_string($globalConfig['previous_secret'] ?? null) ? $globalConfig['previous_secret'] : null);
        $previousExpiresAt = $config->previousSecretExpiresAt;
        if ($previousExpiresAt === null && is_string($globalConfig['previous_secret_expires_at'] ?? null) && $globalConfig['previous_secret_expires_at'] !== '') {
            $previousExpiresAt = CarbonImmutable::parse($globalConfig['previous_secret_expires_at']);
        }

        $connectionId = null;
        $connectionKey = $config->connectionKey ?? (is_string($globalConfig['connection'] ?? null) ? $globalConfig['connection'] : null);
        if ($connectionKey !== null && $connectionKey !== '') {
            $connScope = ScopeHash::make($normalizedTenant, 'connection', $connectionKey, null);
            $connectionId = FormDestinationConnection::query()->where('scope_hash', $connScope)->value('id');
            if (! is_string($connectionId)) {
                $connectionId = null;
            }
        }

        try {
            /** @var FormDestinationEndpoint $created */
            $created = FormDestinationEndpoint::query()->create([
                'scope_hash' => $scopeHash,
                'tenant_id' => $normalizedTenant,
                'key' => $config->key,
                'driver' => $config->driver,
                'source' => 'config',
                'label' => $config->label ?? (is_string($globalConfig['label'] ?? null) ? $globalConfig['label'] : null),
                'connection_id' => $connectionId,
                'config' => $this->serializableEndpointOptions($config),
                'url' => $url,
                'url_host' => DestinationHttpClientFactory::extractHost($url),
                'secret' => $secret,
                'previous_secret' => $previousSecret,
                'previous_secret_expires_at' => $previousExpiresAt,
                'enabled' => true,
                'health' => EndpointHealthStatus::Healthy,
                'consecutive_failures' => 0,
            ]);

            return $created;
        } catch (UniqueConstraintViolationException) {
            /** @var FormDestinationEndpoint $raced */
            $raced = FormDestinationEndpoint::query()->where('scope_hash', $scopeHash)->firstOrFail();

            return $raced;
        }
    }

    /**
     * Replay a terminal delivery by creating a new delivery row (`replay_of_id`, incremented `replay_seq`).
     *
     * @throws InvalidDestinationConfigException
     */
    public function replay(
        FormWebhookDelivery $original,
        string $mode = 'same_key',
        bool $useCurrentEndpointConfig = true,
        ?Authenticatable $actor = null,
    ): FormWebhookDelivery {
        if ($mode !== 'same_key' && $mode !== 'new_key') {
            throw new InvalidDestinationConfigException('Replay mode must be [same_key] or [new_key].');
        }

        if (! $useCurrentEndpointConfig) {
            throw new InvalidDestinationConfigException('Replaying with historical endpoint configuration is not supported because URLs are not snapshotted.');
        }

        /** @var FormDestinationEndpoint|null $endpoint */
        $endpoint = $original->endpoint()->first();
        if ($endpoint === null || ! $endpoint->enabled || $endpoint->health === EndpointHealthStatus::Disabled) {
            throw new InvalidDestinationConfigException(
                'Cannot replay delivery while its endpoint is disabled.',
                errorCode: FormErrorCode::EndpointDisabled->value,
                statusCode: 409,
            );
        }

        $body = $original->request_body;
        if ($body === null || $body === '') {
            throw new InvalidDestinationConfigException(
                'Original delivery request body is unavailable for replay.',
                errorCode: FormErrorCode::BodyUnavailable->value,
                statusCode: 409,
            );
        }

        $rootId = $original->replay_of_id ?? $original->id;
        $maxSeq = (int) FormWebhookDelivery::query()
            ->where('id', $rootId)
            ->orWhere('replay_of_id', $rootId)
            ->max('replay_seq');

        $nextSeq = max($original->replay_seq, $maxSeq) + 1;
        $idempotencyKey = $mode === 'new_key'
            ? hash('sha256', $original->idempotency_key.'|replay|'.Str::ulid()->toBase32().'|'.microtime(true))
            : $original->idempotency_key;

        $actorType = $actor !== null ? $actor::class : null;
        $actorId = $actor?->getAuthIdentifier();

        $replay = FormWebhookDelivery::query()->create([
            'tenant_id' => $original->tenant_id,
            'endpoint_id' => $endpoint->id,
            'endpoint_key' => $endpoint->key,
            'driver' => $endpoint->driver,
            'form_key' => $original->form_key,
            'form_version' => $original->form_version,
            'submission_id' => $original->submission_id,
            'submission_reference' => $original->submission_reference,
            'event' => $original->event,
            'idempotency_key' => $idempotencyKey,
            'replay_of_id' => $rootId,
            'replay_seq' => $nextSeq,
            'status' => DeliveryStatus::Pending,
            'attempt_count' => 0,
            'max_attempts' => $original->max_attempts,
            'next_attempt_at' => CarbonImmutable::now('UTC'),
            'request_method' => $original->request_method,
            'request_target' => $endpoint->url !== null
                ? DestinationHttpClientFactory::maskTarget($endpoint->url)
                : $original->request_target,
            'request_headers' => $original->request_headers,
            'request_body' => $body,
            'request_body_sha256' => $original->request_body_sha256,
            'payload_bytes' => $original->payload_bytes,
            'triggered_by' => 'replay',
            'triggered_by_type' => $actorType,
            'triggered_by_id' => is_scalar($actorId) ? (string) $actorId : null,
        ]);

        Event::dispatch(new DestinationDeliveryReplayed($original, $replay, $actor));
        $this->queueJob($replay);

        return $replay;
    }

    /**
     * Cancel a pending or retrying delivery.
     *
     * @throws InvalidDestinationConfigException
     */
    public function cancel(FormWebhookDelivery $delivery): FormWebhookDelivery
    {
        $now = CarbonImmutable::now('UTC');
        $attributes = [
            'status' => DeliveryStatus::Cancelled->value,
            'next_attempt_at' => null,
            'completed_at' => $now,
            'updated_at' => $now,
        ];

        if (! $this->readBoolConfig('form-builder.integrations.log.store_request_body', true)) {
            $attributes['request_body'] = null;
        }

        $updated = FormWebhookDelivery::query()
            ->where('id', $delivery->id)
            ->whereIn('status', [DeliveryStatus::Pending->value, DeliveryStatus::Retrying->value])
            ->update($attributes);

        if ($updated !== 1) {
            throw new InvalidDestinationConfigException(
                "Delivery [{$delivery->id}] in status [{$delivery->status->value}] cannot be cancelled.",
                errorCode: FormErrorCode::NotCancellable->value,
                statusCode: 409,
            );
        }

        return $delivery->fresh() ?? $delivery;
    }

    /**
     * Send a synchronous `endpoint.test` ping (bypasses circuit breaker, respects disabled state).
     *
     * @return array{delivery: FormWebhookDelivery, result: AttemptRecord}
     *
     * @throws InvalidDestinationConfigException
     */
    public function sendTest(FormDestinationEndpoint $endpoint, ?Authenticatable $actor = null): array
    {
        if (! $endpoint->enabled || $endpoint->health === EndpointHealthStatus::Disabled) {
            throw new InvalidDestinationConfigException(
                'Cannot send test ping to a disabled endpoint.',
                errorCode: FormErrorCode::EndpointDisabled->value,
                statusCode: 409,
            );
        }

        $now = CarbonImmutable::now('UTC');
        $payload = new DestinationPayloadSnapshot(
            event: DestinationEvent::EndpointTest,
            formKey: $endpoint->form_key ?? 'endpoint.test',
            formVersion: 1,
            schemaHash: null,
            data: ['ping' => true, 'timestamp' => $now->toIso8601ZuluString()],
            tenantId: $endpoint->tenant_id,
            subjectRef: 'test:'.Str::ulid()->toBase32(),
            subjectRevision: '0',
            occurredAt: $now,
            triggeredBy: 'test',
        );

        $config = $this->deliveryService->hydrateEndpointConfig($endpoint);
        $driver = $this->registry->driver($endpoint->driver);
        $deliveryId = (string) Str::ulid();
        $snapshot = $driver->buildSnapshot($payload->withDeliveryId($deliveryId), $config);

        $actorType = $actor !== null ? $actor::class : null;
        $actorId = $actor?->getAuthIdentifier();

        $delivery = new FormWebhookDelivery;
        $delivery->id = $deliveryId;
        $delivery->fill([
            'tenant_id' => $endpoint->tenant_id,
            'endpoint_id' => $endpoint->id,
            'endpoint_key' => $endpoint->key,
            'driver' => $endpoint->driver,
            'form_key' => $payload->formKey,
            'form_version' => 1,
            'event' => DestinationEvent::EndpointTest->value,
            'idempotency_key' => hash('sha256', $deliveryId.'|test'),
            'replay_seq' => 0,
            'status' => DeliveryStatus::Pending,
            'attempt_count' => 0,
            'max_attempts' => 1,
            'next_attempt_at' => $now,
            'request_method' => $snapshot->method,
            'request_target' => $snapshot->target,
            'request_headers' => $snapshot->redactedHeaders(),
            'request_body' => $snapshot->body,
            'request_body_sha256' => $snapshot->bodySha256(),
            'payload_bytes' => $snapshot->bodyBytes(),
            'triggered_by' => 'test',
            'triggered_by_type' => $actorType,
            'triggered_by_id' => is_scalar($actorId) ? (string) $actorId : null,
        ]);
        $delivery->save();

        $attempt = $this->deliveryService->executeAttempt($delivery, $endpoint, $config, bypassCircuit: true);

        return [
            'delivery' => $delivery->fresh() ?? $delivery,
            'result' => $attempt,
        ];
    }

    /**
     * @param  list<string>  $sensitivePaths
     */
    private function enqueueSingle(
        EndpointConfig $config,
        DestinationPayloadSnapshot $payload,
        array $sensitivePaths,
        string $triggeredBy,
    ): ?FormWebhookDelivery {
        if (! $config->subscribesTo($payload->event)) {
            return null;
        }

        if ($config->whenAst !== null && ! $this->conditionEvaluator->evaluate($config->whenAst, $payload->data)) {
            return null;
        }

        $effectiveConfig = $this->mergeWithGlobalConfig($config);
        $endpoint = $this->resolveOrCreateEndpoint($effectiveConfig, $payload->tenantId);
        $hydratedConfig = $this->deliveryService->hydrateEndpointConfig($endpoint, $effectiveConfig);

        $filteredPayload = $this->applyFieldPolicy($payload, $hydratedConfig, $sensitivePaths);
        $idempotencyKey = $this->computeIdempotencyKey($payload->tenantId, $endpoint->key, $payload);

        $isDisabled = ! $endpoint->enabled || $endpoint->health === EndpointHealthStatus::Disabled;
        if ($isDisabled && $this->readStringConfig('form-builder.integrations.health.auto_disable.suppressed', 'store') === 'drop') {
            $endpoint->increment('suppressed_dropped_count');

            return null;
        }

        $deliveryId = (string) Str::ulid();
        $driver = $this->registry->driver($endpoint->driver);
        $snapshot = $driver->buildSnapshot($filteredPayload->withDeliveryId($deliveryId), $hydratedConfig);
        $storeBody = $this->readBoolConfig('form-builder.integrations.log.store_request_body', true);
        $now = CarbonImmutable::now('UTC');

        $scopeHash = ScopeHash::make(
            TenantContext::normalize($payload->tenantId),
            $endpoint->id,
            $idempotencyKey,
            '0',
        );

        try {
            $delivery = new FormWebhookDelivery;
            $delivery->id = $deliveryId;
            $delivery->fill([
                'scope_hash' => $scopeHash,
                'tenant_id' => TenantContext::normalize($payload->tenantId),
                'endpoint_id' => $endpoint->id,
                'endpoint_key' => $endpoint->key,
                'driver' => $endpoint->driver,
                'form_key' => $payload->formKey,
                'form_version' => $payload->formVersion,
                'submission_id' => $payload->submissionId,
                'submission_reference' => $payload->submissionReference,
                'event' => $payload->event->value,
                'idempotency_key' => $idempotencyKey,
                'replay_seq' => 0,
                'status' => $isDisabled ? DeliveryStatus::Suppressed : DeliveryStatus::Pending,
                'attempt_count' => 0,
                'max_attempts' => max(1, $hydratedConfig->maxAttempts),
                'next_attempt_at' => $isDisabled ? null : $now,
                'completed_at' => $isDisabled ? $now : null,
                'request_method' => $snapshot->method,
                'request_target' => $snapshot->target,
                'request_headers' => $snapshot->redactedHeaders(),
                'request_body' => ($isDisabled && ! $storeBody) ? null : $snapshot->body,
                'request_body_sha256' => $snapshot->bodySha256(),
                'payload_bytes' => $snapshot->bodyBytes(),
                'triggered_by' => $triggeredBy,
            ]);
            $delivery->save();
        } catch (UniqueConstraintViolationException) {
            return null;
        } catch (QueryException $exception) {
            $sqlState = $exception->errorInfo[0] ?? null;
            $driverCode = $exception->errorInfo[1] ?? null;
            if ($sqlState === '23000' || $sqlState === '23505' || in_array($driverCode, [19, 1062], true)) {
                return null;
            }

            throw $exception;
        }

        Event::dispatch(new DestinationDeliveryQueued($delivery));

        if (! $isDisabled) {
            $this->queueJob($delivery);
        }

        return $delivery;
    }

    /**
     * Match a concrete or tracking dot-path against excluded exact, ancestor prefix, or wildcard paths.
     *
     * @param  list<string>  $excludedPaths
     */
    public static function pathMatchesExcluded(string $field, array $excludedPaths): bool
    {
        if ($field === '' || $excludedPaths === []) {
            return false;
        }

        foreach ($excludedPaths as $exclude) {
            if ($exclude === '') {
                continue;
            }

            if ($field === $exclude || str_starts_with($field, $exclude.'.')) {
                return true;
            }

            if (! str_contains($exclude, '*')) {
                continue;
            }

            $normalizedExclude = preg_replace('/\*+/', '*', $exclude) ?? $exclude;
            $pattern = '/\A'.str_replace('\\*', '[^.]+', preg_quote($normalizedExclude, '/')).'(?:\.|\z)/';
            if (preg_match($pattern, $field) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $sensitivePaths
     */
    private function applyFieldPolicy(
        DestinationPayloadSnapshot $payload,
        EndpointConfig $config,
        array $sensitivePaths,
    ): DestinationPayloadSnapshot {
        if ($payload->event === DestinationEvent::SubmissionErased) {
            return $payload->withFilteredData([], [], files: []);
        }

        $toExclude = [];
        if (! $config->includeSensitive) {
            foreach ($sensitivePaths as $path) {
                if ($path !== '' && ! in_array($path, $toExclude, true)) {
                    $toExclude[] = $path;
                }
            }
        }

        foreach ($config->exclude as $path) {
            if ($path !== '' && ! in_array($path, $toExclude, true)) {
                $toExclude[] = $path;
            }
        }

        if ($toExclude === []) {
            return $payload;
        }

        $filteredData = PathResolver::forgetAtPaths($payload->data, $toExclude);
        $filteredFiles = array_values(array_filter(
            $payload->files,
            static fn (array $file): bool => ! self::pathMatchesExcluded($file['field'], $toExclude),
        ));
        $excluded = array_values(array_unique([...$payload->excludedFields, ...$toExclude]));

        return $payload->withFilteredData($filteredData, $excluded, files: $filteredFiles);
    }

    private function computeIdempotencyKey(?string $tenantId, string $endpointKey, DestinationPayloadSnapshot $payload): string
    {
        return hash('sha256', implode('|', [
            TenantContext::normalize($tenantId) ?? '_global',
            $endpointKey,
            $payload->event->value,
            $payload->subjectRef !== '' ? $payload->subjectRef : ($payload->submissionId ?? ''),
            $payload->subjectRevision,
        ]));
    }

    private function mergeWithGlobalConfig(EndpointConfig $config): EndpointConfig
    {
        $global = $this->readGlobalEndpointConfig($config->key);
        if ($global === []) {
            return $config;
        }

        $prevExpires = $config->previousSecretExpiresAt;
        if ($prevExpires === null && is_string($global['previous_secret_expires_at'] ?? null) && $global['previous_secret_expires_at'] !== '') {
            $prevExpires = CarbonImmutable::parse($global['previous_secret_expires_at']);
        }

        return $config->withOverrides(
            url: $config->url ?? (is_string($global['url'] ?? null) ? $global['url'] : null),
            secret: $config->secret
                ?? (is_string($global['secret'] ?? null) ? $global['secret'] : null)
                ?? $config->stringOption('bot_token')
                ?? (is_string($global['bot_token'] ?? null) ? $global['bot_token'] : null),
            previousSecret: $config->previousSecret ?? (is_string($global['previous_secret'] ?? null) ? $global['previous_secret'] : null),
            previousSecretExpiresAt: $prevExpires,
            connectionKey: $config->connectionKey ?? (is_string($global['connection'] ?? null) ? $global['connection'] : null),
        );
    }

    private function queueJob(FormWebhookDelivery $delivery): void
    {
        $job = new DeliverDestinationJob($delivery->id, CarbonImmutable::now('UTC'));

        $connection = $this->readStringConfigOrNull('form-builder.integrations.queue.connection');
        if ($connection !== null) {
            $job->onConnection($connection);
        }

        $queue = $this->readStringConfig('form-builder.integrations.queue.name', 'form-destinations');
        $job->onQueue($queue);

        dispatch($job);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializableEndpointOptions(EndpointConfig $config): array
    {
        $safe = [];
        foreach ($config->options as $key => $value) {
            if (preg_match(self::SENSITIVE_OPTION_PATTERN, $key) === 1) {
                continue;
            }

            if (is_scalar($value) || $value === null) {
                $safe[$key] = $value;

                continue;
            }

            if (in_array($key, ['allowed_hosts', 'blocked_cidrs'], true) && is_array($value)) {
                $safe[$key] = array_values(array_filter(
                    $value,
                    static fn (mixed $item): bool => is_string($item) && trim($item) !== '',
                ));

                continue;
            }

            if ($key === 'allowed_ports' && is_array($value)) {
                $safe[$key] = array_values(array_filter(
                    $value,
                    static fn (mixed $item): bool => is_int($item) && $item >= 1 && $item <= 65535,
                ));
            }
        }

        $safe['events'] = array_map(static fn (DestinationEvent $e): string => $e->value, $config->events);
        $safe['timeout_seconds'] = $config->timeoutSeconds;
        $safe['connect_timeout_seconds'] = $config->connectTimeoutSeconds;
        $safe['max_attempts'] = $config->maxAttempts;
        $safe['include_sensitive'] = $config->includeSensitive;

        if ($config->exclude !== []) {
            $safe['exclude'] = $config->exclude;
        }

        if ($config->connectionKey !== null) {
            $safe['connection'] = $config->connectionKey;
        }

        return $safe;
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

    private function readBoolConfig(string $key, bool $default): bool
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_bool($value) ? $value : $default;
    }

    private function readStringConfig(string $key, string $default): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private function readStringConfigOrNull(string $key): ?string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return null;
        }

        $value = $container->make('config')->get($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}

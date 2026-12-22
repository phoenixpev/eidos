<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Eidos\Forms\Destinations\DestinationDispatcher;
use Eidos\Forms\Destinations\DestinationEvent;
use Eidos\Forms\Destinations\DestinationPayloadSnapshot;
use Eidos\Forms\Destinations\EndpointHealthStatus;
use Eidos\Forms\Destinations\Mapping\DestinationLinter;
use Eidos\Forms\Destinations\Mapping\MappingCompiler;
use Eidos\Forms\Destinations\Mapping\MappingEvaluator;
use Eidos\Forms\Destinations\Models\FormDestinationEndpoint;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Events\DestinationEndpointDisabled;
use Eidos\Forms\Events\DestinationEndpointReenabled;
use Eidos\Forms\Events\DestinationSecretRotated;
use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Exceptions\InvalidConditionException;
use Eidos\Forms\Exceptions\InvalidDestinationConfigException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class IntegrationEndpointController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    private const string SENSITIVE_CONFIG_KEY_PATTERN = '/(secret|token|password|credential|private_key|api_key|authorization)/i';

    public function __construct(
        private readonly DestinationDispatcher $dispatcher,
        private readonly MappingCompiler $mappingCompiler,
        private readonly MappingEvaluator $mappingEvaluator,
        private readonly DestinationLinter $destinationLinter,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'view', 'form-builder.integrations.view');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;

        $validator = $this->validatorFactory->make($request->query(), [
            'driver' => ['nullable', 'string', 'max:50'],
            'form_key' => ['nullable', 'string', 'max:150'],
            'health' => ['nullable', 'string', 'in:healthy,degraded,circuit_open,disabled'],
            'enabled' => ['nullable', 'boolean'],
            'source' => ['nullable', 'string', 'in:config,database'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $query = FormDestinationEndpoint::query()
            ->forTenant($tenantId)
            ->orderBy('key');

        foreach (['driver', 'form_key', 'health', 'source'] as $filter) {
            $value = $request->query($filter);
            if (is_string($value) && trim($value) !== '') {
                $query->where($filter, trim($value));
            }
        }

        if ($request->query->has('enabled')) {
            $query->where('enabled', $request->boolean('enabled'));
        }

        $rawPerPage = $request->query('per_page', 25);
        $perPage = is_numeric($rawPerPage) ? max(1, min(100, (int) $rawPerPage)) : 25;
        $paginator = $query->paginate($perPage);

        $data = [];
        foreach ($paginator->items() as $item) {
            $data[] = $this->serializeSummary($item);
        }

        return new JsonResponse([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function show(Request $request, string $endpoint): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'view', 'form-builder.integrations.view');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;
        $record = $this->findScopedEndpoint($endpoint, $tenantId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        return new JsonResponse([
            'data' => [
                ...$this->serializeSummary($record),
                'formKey' => $record->form_key,
                'connectionId' => $record->connection_id,
                'config' => $this->sanitizeConfig($record->config),
                'failingSince' => $record->failing_since?->setTimezone('UTC')->toIso8601String(),
                'circuitOpenedAt' => $record->circuit_opened_at?->setTimezone('UTC')->toIso8601String(),
                'disabledAt' => $record->disabled_at?->setTimezone('UTC')->toIso8601String(),
                'suppressedDroppedCount' => $record->suppressed_dropped_count,
                'previousSecretExpiresAt' => $record->previous_secret_expires_at?->setTimezone('UTC')->toIso8601String(),
            ],
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function replay(Request $request, string $endpoint): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'replay', 'form-builder.integrations.replay');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;
        $record = $this->findScopedEndpoint($endpoint, $tenantId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        if (! $record->enabled || $record->health === EndpointHealthStatus::Disabled) {
            return new JsonResponse([
                'error' => FormErrorCode::EndpointDisabled->value,
                'code' => FormErrorCode::EndpointDisabled->value,
                'message' => 'Cannot replay deliveries while this endpoint is disabled.',
            ], Response::HTTP_CONFLICT, self::SECURITY_HEADERS);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'delivery_ids' => ['nullable', 'array'],
            'delivery_ids.*' => ['string', 'max:26'],
            'status' => ['nullable', 'string', 'in:failed,suppressed,cancelled,succeeded'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'mode' => ['nullable', 'string', 'in:same_key,new_key'],
            'limit' => ['nullable', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $maxBulk = $this->readPositiveIntConfig('form-builder.integrations.replay.max_bulk', 100);
        $rawLimit = $request->input('limit');
        $explicitLimit = is_numeric($rawLimit) ? (int) $rawLimit : null;
        if ($explicitLimit !== null && $explicitLimit > $maxBulk) {
            return $this->tooManyResponse($maxBulk, $explicitLimit);
        }

        $rawDeliveryIds = $request->input('delivery_ids');
        $deliveryIds = [];
        if (is_array($rawDeliveryIds)) {
            foreach ($rawDeliveryIds as $id) {
                if (is_string($id) && trim($id) !== '') {
                    $deliveryIds[] = trim($id);
                }
            }
            $deliveryIds = array_values(array_unique($deliveryIds));

            if (count($deliveryIds) > $maxBulk) {
                return $this->tooManyResponse($maxBulk, count($deliveryIds));
            }
        }

        $query = FormWebhookDelivery::query()
            ->forTenant($tenantId)
            ->where('endpoint_id', $record->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($deliveryIds !== []) {
            $query->whereIn('id', $deliveryIds);
        } else {
            $rawStatus = $request->input('status');
            $status = is_string($rawStatus) && $rawStatus !== '' ? $rawStatus : 'failed';
            $query->where('status', $status);

            $from = $request->input('from');
            if (is_string($from) && trim($from) !== '') {
                $query->where('created_at', '>=', CarbonImmutable::parse($from));
            }

            $to = $request->input('to');
            if (is_string($to) && trim($to) !== '') {
                $trimmedTo = trim($to);
                $parsedTo = preg_match('/^\d{4}-\d{2}-\d{2}\z/', $trimmedTo) === 1
                    ? CarbonImmutable::parse($trimmedTo)->endOfDay()
                    : CarbonImmutable::parse($trimmedTo);
                $query->where('created_at', '<=', $parsedTo);
            }
        }

        $fetchCap = $explicitLimit ?? $maxBulk;
        $deliveries = $query->limit($fetchCap + 1)->get();
        if ($explicitLimit === null && $deliveries->count() > $maxBulk) {
            return $this->tooManyResponse($maxBulk, $deliveries->count());
        }

        $rawMode = $request->input('mode');
        $mode = is_string($rawMode) && $rawMode !== '' ? $rawMode : 'same_key';

        $replayed = [];
        $skipped = [];
        foreach ($deliveries->take($fetchCap) as $delivery) {
            if (! $delivery->status->isReplayable()) {
                $skipped[] = [
                    'id' => $delivery->id,
                    'errorCode' => FormErrorCode::InvalidState->value,
                ];

                continue;
            }

            try {
                $newDelivery = $this->dispatcher->replay($delivery, $mode, true, $user);
                $replayed[] = $newDelivery->id;
            } catch (InvalidDestinationConfigException $exception) {
                $skipped[] = [
                    'id' => $delivery->id,
                    'errorCode' => $exception->errorCode,
                ];
            }
        }

        return new JsonResponse([
            'data' => [
                'replayed' => $replayed,
                'skipped' => $skipped,
                'count' => count($replayed),
            ],
        ], Response::HTTP_ACCEPTED, self::SECURITY_HEADERS);
    }

    public function test(Request $request, string $endpoint): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'manage', 'form-builder.integrations.manage');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;
        $record = $this->findScopedEndpoint($endpoint, $tenantId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        try {
            $result = $this->dispatcher->sendTest($record, $user);
        } catch (InvalidDestinationConfigException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        return new JsonResponse([
            'data' => [
                'deliveryId' => $result['delivery']->id,
                'status' => $result['delivery']->status->value,
                'outcome' => $result['result']->outcome->value,
                'httpStatus' => $result['result']->httpStatus,
                'latencyMs' => $result['result']->durationMs,
                'errorCode' => $result['result']->errorCode,
                'errorMessage' => $result['result']->errorMessage,
            ],
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function enable(Request $request, string $endpoint): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'manage', 'form-builder.integrations.manage');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;
        $record = $this->findScopedEndpoint($endpoint, $tenantId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        $record->enabled = true;
        $record->health = EndpointHealthStatus::Healthy;
        $record->consecutive_failures = 0;
        $record->failing_since = null;
        $record->circuit_opened_at = null;
        $record->disabled_at = null;
        $record->disabled_reason = null;
        $record->save();

        Event::dispatch(new DestinationEndpointReenabled($record, 'manual'));

        return new JsonResponse([
            'data' => $this->serializeSummary($record),
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function disable(Request $request, string $endpoint): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'manage', 'form-builder.integrations.manage');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;
        $record = $this->findScopedEndpoint($endpoint, $tenantId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'reason' => ['nullable', 'string', 'max:64'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $reason = mb_substr($this->nullableTrimmedString($request->input('reason')) ?? 'manual', 0, 64, 'UTF-8');
        $wasEnabled = $record->enabled && $record->health !== EndpointHealthStatus::Disabled;

        $record->enabled = false;
        $record->health = EndpointHealthStatus::Disabled;
        $record->disabled_at = CarbonImmutable::now('UTC');
        $record->disabled_reason = $reason;
        $record->save();

        if ($wasEnabled) {
            Event::dispatch(new DestinationEndpointDisabled($record, $reason));
        }

        return new JsonResponse([
            'data' => $this->serializeSummary($record),
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function rotateSecret(Request $request, string $endpoint): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'manage', 'form-builder.integrations.manage');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;
        $record = $this->findScopedEndpoint($endpoint, $tenantId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        if ($record->source !== 'database') {
            return new JsonResponse([
                'error' => FormErrorCode::EndpointConfigManaged->value,
                'code' => FormErrorCode::EndpointConfigManaged->value,
                'message' => 'This endpoint is config-managed. Rotate its secret via environment variables.',
            ], Response::HTTP_CONFLICT, self::SECURITY_HEADERS);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'overlap_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $defaultOverlap = $this->readPositiveIntConfig('form-builder.integrations.webhooks.secret_overlap_hours', 24);
        $rawOverlap = $request->input('overlap_hours');
        $overlapHours = max(1, min(168, is_numeric($rawOverlap) ? (int) $rawOverlap : $defaultOverlap));

        $newSecret = 'whsec_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $previousExpiresAt = CarbonImmutable::now('UTC')->addHours($overlapHours);

        $record->previous_secret = $record->secret;
        $record->previous_secret_expires_at = $previousExpiresAt;
        $record->secret = $newSecret;
        $record->save();

        Event::dispatch(new DestinationSecretRotated($record, $previousExpiresAt));

        // Return masked confirmation only; never expose raw signing secrets in HTTP responses.
        return new JsonResponse([
            'data' => [
                'endpoint' => $this->serializeSummary($record),
                'rotated' => true,
                'secretHint' => 'whsec_••••'.substr($newSecret, -4),
                'previousSecretExpiresAt' => $previousExpiresAt->setTimezone('UTC')->toIso8601ZuluString(),
            ],
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function preview(Request $request, string $endpoint): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'view', 'form-builder.integrations.view');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;
        $record = $this->findScopedEndpoint($endpoint, $tenantId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'mapping' => ['required', 'array'],
            'data' => ['nullable', 'array'],
            'meta' => ['nullable', 'array'],
            'skip_empty' => ['nullable', 'boolean'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $mappingSpec = $this->extractStringKeyedArray($request->input('mapping'));
        $diagnostics = $this->destinationLinter->lintSpec($record->key, $mappingSpec);
        $warnings = [];
        foreach ($diagnostics as $diagnostic) {
            if ($diagnostic['severity'] === 'error') {
                return new JsonResponse([
                    'error' => FormErrorCode::InvalidDestinationConfig->value,
                    'code' => FormErrorCode::InvalidDestinationConfig->value,
                    'message' => $diagnostic['message'],
                    'details' => [
                        'rule' => $diagnostic['rule'],
                    ],
                ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
            }

            $warnings[] = $diagnostic['message'];
        }

        try {
            $mapping = $this->mappingCompiler->fromSpec($mappingSpec);
        } catch (InvalidDestinationConfigException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $sampleData = $this->extractStringKeyedArray($request->input('data'));
        $sampleMeta = $this->extractStringKeyedArray($request->input('meta'));
        $snapshot = new DestinationPayloadSnapshot(
            event: DestinationEvent::SubmissionCreated,
            formKey: $record->form_key ?? 'preview',
            formVersion: 1,
            schemaHash: null,
            data: $sampleData,
            tenantId: $tenantId,
            submissionId: 'preview',
            submissionReference: 'PREVIEW',
            submissionStatus: 'preview',
            submittedAt: CarbonImmutable::now('UTC'),
            meta: $sampleMeta,
            occurredAt: CarbonImmutable::now('UTC'),
            triggeredBy: 'preview',
        );

        try {
            $mapped = $this->mappingEvaluator->evaluate(
                mapping: $mapping,
                payload: $snapshot,
                skipEmpty: $request->boolean('skip_empty', true),
            );
        } catch (FormulaException|InvalidConditionException|Throwable $exception) {
            return new JsonResponse([
                'error' => FormErrorCode::InvalidDestinationConfig->value,
                'code' => FormErrorCode::InvalidDestinationConfig->value,
                'message' => 'Failed to evaluate mapping preview.',
                'details' => [
                    'exception' => $exception::class,
                ],
            ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
        }

        return new JsonResponse([
            'mapped' => $mapped === [] ? new stdClass : $mapped,
            'warnings' => $warnings,
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    private function findScopedEndpoint(string $id, ?string $tenantId): ?FormDestinationEndpoint
    {
        $record = FormDestinationEndpoint::query()
            ->forTenant($tenantId)
            ->whereKey($id)
            ->first();

        return $record instanceof FormDestinationEndpoint ? $record : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSummary(FormDestinationEndpoint $endpoint): array
    {
        return [
            'id' => $endpoint->id,
            'key' => $endpoint->key,
            'driver' => $endpoint->driver,
            'label' => $endpoint->label,
            'source' => $endpoint->source,
            'urlHost' => $endpoint->url_host,
            'enabled' => $endpoint->enabled,
            'health' => $endpoint->health->value,
            'consecutiveFailures' => $endpoint->consecutive_failures,
            'lastSuccessAt' => $endpoint->last_success_at?->setTimezone('UTC')->toIso8601String(),
            'lastFailureAt' => $endpoint->last_failure_at?->setTimezone('UTC')->toIso8601String(),
            'disabledReason' => $endpoint->disabled_reason,
            'secretRotationPending' => $endpoint->hasSecretRotationPending(),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $config
     * @return array<string, mixed>
     */
    private function sanitizeConfig(?array $config): array
    {
        if ($config === null) {
            return [];
        }

        $safe = [];
        foreach ($config as $key => $value) {
            if (preg_match(self::SENSITIVE_CONFIG_KEY_PATTERN, $key) === 1) {
                continue;
            }

            $safe[$key] = is_array($value) ? $this->sanitizeNestedConfig($value) : $value;
        }

        return $safe;
    }

    /**
     * @param  array<mixed, mixed>  $values
     * @return array<mixed, mixed>
     */
    private function sanitizeNestedConfig(array $values): array
    {
        $safe = [];
        foreach ($values as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_CONFIG_KEY_PATTERN, $key) === 1) {
                continue;
            }

            $safe[$key] = is_array($value) ? $this->sanitizeNestedConfig($value) : $value;
        }

        return $safe;
    }

    /**
     * @return array{0: Authenticatable, 1: string|null}|JsonResponse
     */
    private function authorizeAndScope(Request $request, string $abilityKey, string $defaultAbility): array|JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return new JsonResponse([
                'error' => FormErrorCode::Unauthenticated->value,
                'code' => FormErrorCode::Unauthenticated->value,
                'message' => 'Authentication is required.',
            ], Response::HTTP_UNAUTHORIZED, self::SECURITY_HEADERS);
        }

        $ability = $this->resolveAbility($abilityKey, $defaultAbility);
        if (! Gate::forUser($user)->allows($ability)) {
            return new JsonResponse([
                'error' => FormErrorCode::MissingAbility->value,
                'code' => FormErrorCode::MissingAbility->value,
                'message' => 'You do not have permission to perform this integration action.',
                'details' => [
                    'ability' => $ability,
                ],
            ], Response::HTTP_FORBIDDEN, self::SECURITY_HEADERS);
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        return [$user, $tenantId];
    }

    private function resolveAbility(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $configured = $this->container->make('config')->get("form-builder.admin.abilities.integrations.{$key}", $default);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : $default;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractStringKeyedArray(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function nullableTrimmedString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function readPositiveIntConfig(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_int($value) && $value >= 1
            ? $value
            : (is_numeric($value) && (int) $value >= 1 ? (int) $value : $default);
    }

    private function tooManyResponse(int $max, int $requested): JsonResponse
    {
        return new JsonResponse([
            'error' => FormErrorCode::TooMany->value,
            'code' => FormErrorCode::TooMany->value,
            'message' => "A maximum of {$max} deliveries may be replayed in a single request.",
            'details' => [
                'max' => $max,
                'requested' => $requested,
            ],
        ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
    }

    /**
     * @param  array<int|string, array<int, string>>  $errors
     */
    private function validationFailedResponse(array $errors): JsonResponse
    {
        return new JsonResponse([
            'error' => FormErrorCode::ValidationFailed->value,
            'code' => FormErrorCode::ValidationFailed->value,
            'message' => 'The given data was invalid.',
            'details' => [
                'errors' => $errors,
            ],
        ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
    }

    private function notFoundResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => FormErrorCode::RecordNotFound->value,
            'code' => FormErrorCode::RecordNotFound->value,
            'message' => 'The requested destination endpoint could not be found.',
        ], Response::HTTP_NOT_FOUND, self::SECURITY_HEADERS);
    }
}

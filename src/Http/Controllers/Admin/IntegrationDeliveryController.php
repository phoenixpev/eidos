<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Eidos\Forms\Destinations\DeliverySnapshot;
use Eidos\Forms\Destinations\DestinationDispatcher;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Destinations\Models\FormWebhookDeliveryAttempt;
use Eidos\Forms\Exceptions\InvalidDestinationConfigException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Exceptions\PrivacyAccessLogException;
use Eidos\Forms\Privacy\Masking\RevealService;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class IntegrationDeliveryController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    /** @var list<string> */
    private const array SAFE_MASKED_ENVELOPE_KEYS = [
        'id',
        'event',
        'payload_version',
        'occurred_at',
        'tenant_id',
        'form',
        'submission',
        'excluded_fields',
        'files',
        'spreadsheet_id',
        'sheet',
        'headers',
        'key_column',
        'value_input',
    ];

    public function __construct(
        private readonly DestinationDispatcher $dispatcher,
        private readonly RevealService $revealService,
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
            'endpoint_key' => ['nullable', 'string', 'max:100'],
            'endpoint_id' => ['nullable', 'string', 'max:26'],
            'driver' => ['nullable', 'string', 'max:50'],
            'form_key' => ['nullable', 'string', 'max:150'],
            'submission_id' => ['nullable', 'string', 'max:26'],
            'submission_reference' => ['nullable', 'string', 'max:64'],
            'event' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'string', 'in:pending,in_flight,retrying,succeeded,failed,suppressed,cancelled'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $query = FormWebhookDelivery::query()
            ->forTenant($tenantId)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        foreach (['endpoint_key', 'endpoint_id', 'driver', 'form_key', 'submission_id', 'submission_reference', 'event', 'status'] as $filter) {
            $value = $request->query($filter);
            if (is_string($value) && trim($value) !== '') {
                $query->where($filter, trim($value));
            }
        }

        $from = $request->query('from');
        if (is_string($from) && trim($from) !== '') {
            $query->where('created_at', '>=', CarbonImmutable::parse($from));
        }

        $to = $request->query('to');
        if (is_string($to) && trim($to) !== '') {
            $trimmedTo = trim($to);
            $parsedTo = preg_match('/^\d{4}-\d{2}-\d{2}\z/', $trimmedTo) === 1
                ? CarbonImmutable::parse($trimmedTo)->endOfDay()
                : CarbonImmutable::parse($trimmedTo);
            $query->where('created_at', '<=', $parsedTo);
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

    public function show(Request $request, string $delivery): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'view', 'form-builder.integrations.view');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;

        $validator = $this->validatorFactory->make($request->query(), [
            'unmasked' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $unmasked = $request->boolean('unmasked');
        if ($unmasked) {
            $manageAbility = $this->resolveAbility('manage', 'form-builder.integrations.manage');
            if (! Gate::forUser($user)->allows($manageAbility)) {
                return new JsonResponse([
                    'error' => FormErrorCode::MissingAbility->value,
                    'code' => FormErrorCode::MissingAbility->value,
                    'message' => 'You do not have permission to view unmasked delivery payloads.',
                    'details' => [
                        'ability' => $manageAbility,
                    ],
                ], Response::HTTP_FORBIDDEN, self::SECURITY_HEADERS);
            }
        }

        $record = FormWebhookDelivery::query()
            ->forTenant($tenantId)
            ->with('attempts')
            ->whereKey($delivery)
            ->first();

        if (! $record instanceof FormWebhookDelivery) {
            return $this->notFoundResponse();
        }

        // Fail-closed: record append-only E06 audit log BEFORE returning any unmasked payload bytes.
        if ($unmasked) {
            $reason = $this->nullableTrimmedString($request->query('reason'))
                ?? "Unmasked delivery inspection ({$record->id})";

            try {
                $this->revealService->recordAccessLog(
                    tenantId: $tenantId,
                    formKey: $record->form_key,
                    submissionId: $record->submission_id,
                    subjectType: null,
                    subjectId: null,
                    fieldPath: null,
                    piiCategories: [],
                    action: 'delivery_unmasked',
                    recordCount: 1,
                    viewer: $user,
                    reason: $reason,
                    ipAddress: $request->ip(),
                    userAgent: $request->userAgent(),
                    requestId: $this->resolveRequestId($request),
                );
            } catch (PrivacyAccessLogException $exception) {
                $this->reportException($exception);

                return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
            }
        }

        $attempts = [];
        $loadedAttempts = $record->getRelation('attempts');
        if (is_iterable($loadedAttempts)) {
            foreach ($loadedAttempts as $attempt) {
                if ($attempt instanceof FormWebhookDeliveryAttempt) {
                    $attempts[] = $this->serializeAttempt($attempt, $unmasked);
                }
            }
        }
        usort($attempts, static fn (array $a, array $b): int => $a['attemptNumber'] <=> $b['attemptNumber']);

        return new JsonResponse([
            'data' => $this->serializeDetail($record, $unmasked),
            'attempts' => $attempts,
            'unmasked' => $unmasked,
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function replay(Request $request, string $delivery): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'replay', 'form-builder.integrations.replay');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;

        $validator = $this->validatorFactory->make($request->all(), [
            'mode' => ['nullable', 'string', 'in:same_key,new_key'],
            'use_current_endpoint_config' => ['nullable', 'boolean'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $record = FormWebhookDelivery::query()
            ->forTenant($tenantId)
            ->whereKey($delivery)
            ->first();

        if (! $record instanceof FormWebhookDelivery) {
            return $this->notFoundResponse();
        }

        if (! $record->status->isReplayable()) {
            return new JsonResponse([
                'error' => FormErrorCode::InvalidState->value,
                'code' => FormErrorCode::InvalidState->value,
                'message' => "Delivery [{$record->id}] in status [{$record->status->value}] cannot be replayed.",
            ], Response::HTTP_CONFLICT, self::SECURITY_HEADERS);
        }

        $rawMode = $request->input('mode');
        $mode = is_string($rawMode) && $rawMode !== '' ? $rawMode : 'same_key';
        $useCurrent = $request->boolean('use_current_endpoint_config', true);

        try {
            $replayed = $this->dispatcher->replay($record, $mode, $useCurrent, $user);
        } catch (InvalidDestinationConfigException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        return new JsonResponse([
            'data' => $this->serializeSummary($replayed),
        ], Response::HTTP_ACCEPTED, self::SECURITY_HEADERS);
    }

    public function cancel(Request $request, string $delivery): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'manage', 'form-builder.integrations.manage');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;

        $record = FormWebhookDelivery::query()
            ->forTenant($tenantId)
            ->whereKey($delivery)
            ->first();

        if (! $record instanceof FormWebhookDelivery) {
            return $this->notFoundResponse();
        }

        if (! $record->status->isCancellable()) {
            return new JsonResponse([
                'error' => FormErrorCode::NotCancellable->value,
                'code' => FormErrorCode::NotCancellable->value,
                'message' => "Delivery [{$record->id}] in status [{$record->status->value}] cannot be cancelled.",
            ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
        }

        try {
            $cancelled = $this->dispatcher->cancel($record);
        } catch (InvalidDestinationConfigException $exception) {
            $status = $exception->errorCode === FormErrorCode::NotCancellable->value
                ? Response::HTTP_UNPROCESSABLE_ENTITY
                : $exception->statusCode;

            return new JsonResponse($exception->toArray(), $status, self::SECURITY_HEADERS);
        }

        return new JsonResponse([
            'data' => $this->serializeSummary($cancelled),
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSummary(FormWebhookDelivery $delivery): array
    {
        return [
            'id' => $delivery->id,
            'endpointKey' => $delivery->endpoint_key,
            'driver' => $delivery->driver,
            'event' => $delivery->event,
            'formKey' => $delivery->form_key,
            'submissionReference' => $delivery->submission_reference,
            'status' => $delivery->status->value,
            'attemptCount' => $delivery->attempt_count,
            'maxAttempts' => $delivery->max_attempts,
            'nextAttemptAt' => $delivery->next_attempt_at?->setTimezone('UTC')->toIso8601String(),
            'lastHttpStatus' => $delivery->last_http_status,
            'lastLatencyMs' => $delivery->last_latency_ms,
            'lastErrorCode' => $delivery->last_error_code,
            'outcomeUncertain' => $delivery->outcome_uncertain,
            'replayOfId' => $delivery->replay_of_id,
            'createdAt' => ($delivery->created_at ?? CarbonImmutable::now('UTC'))->setTimezone('UTC')->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeDetail(FormWebhookDelivery $delivery, bool $unmasked): array
    {
        return [
            ...$this->serializeSummary($delivery),
            'requestMethod' => $delivery->request_method,
            'requestTarget' => $delivery->request_target,
            'requestHeaders' => $this->normalizeHeaders($delivery->request_headers, maskSensitive: ! $unmasked),
            'requestBody' => $this->formatRequestBody($delivery->request_body, $unmasked),
            'externalId' => $delivery->external_id,
            'triggeredBy' => $delivery->triggered_by,
        ];
    }

    /**
     * @return array{
     *     attemptNumber: int,
     *     startedAt: string,
     *     durationMs: int,
     *     outcome: string,
     *     httpStatus: int|null,
     *     errorCode: string|null,
     *     errorMessage: string|null,
     *     retryAfterSeconds: int|null,
     *     responseHeaders: array<string, string>|stdClass,
     *     responseExcerpt: string|null,
     * }
     */
    private function serializeAttempt(FormWebhookDeliveryAttempt $attempt, bool $unmasked): array
    {
        return [
            'attemptNumber' => $attempt->attempt_number,
            'startedAt' => $attempt->started_at->setTimezone('UTC')->toIso8601String(),
            'durationMs' => $attempt->duration_ms,
            'outcome' => $attempt->outcome->value,
            'httpStatus' => $attempt->http_status,
            'errorCode' => $attempt->error_code,
            'errorMessage' => $this->formatAttemptErrorMessage($attempt, $unmasked),
            'retryAfterSeconds' => $attempt->retry_after_seconds,
            'responseHeaders' => $this->normalizeHeaders($attempt->response_headers, maskSensitive: ! $unmasked),
            'responseExcerpt' => $unmasked ? $attempt->response_excerpt : null,
        ];
    }

    private function formatAttemptErrorMessage(FormWebhookDeliveryAttempt $attempt, bool $unmasked): ?string
    {
        if ($unmasked) {
            return $attempt->error_message;
        }

        if ($attempt->error_message === null || $attempt->error_message === '') {
            return null;
        }

        if ($attempt->http_status !== null) {
            return "Delivery failed with HTTP {$attempt->http_status}.";
        }

        if ($attempt->error_code !== null && $attempt->error_code !== '') {
            return "Delivery error ({$attempt->error_code}).";
        }

        return Redactor::MASK;
    }

    private function formatRequestBody(?string $rawBody, bool $unmasked): mixed
    {
        if ($rawBody === null || $rawBody === '') {
            return null;
        }

        $decoded = json_decode($rawBody, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $unmasked ? $rawBody : Redactor::MASK;
        }

        if ($unmasked || ! is_array($decoded)) {
            return $unmasked ? $decoded : Redactor::MASK;
        }

        unset($decoded['_file_descriptors']);

        $masked = [];
        foreach ($decoded as $key => $value) {
            if ($key === 'files' && is_array($value)) {
                $maskedFiles = [];
                foreach ($value as $index => $file) {
                    if (is_array($file)) {
                        foreach (['url', 'name', 'path', 'disk'] as $sensitiveFileKey) {
                            if (array_key_exists($sensitiveFileKey, $file)) {
                                $file[$sensitiveFileKey] = Redactor::MASK;
                            }
                        }
                    }
                    $maskedFiles[$index] = $file;
                }
                $masked[$key] = $maskedFiles;

                continue;
            }

            if (is_string($key) && in_array($key, self::SAFE_MASKED_ENVELOPE_KEYS, true)) {
                $masked[$key] = $value;

                continue;
            }

            $masked[$key] = $this->maskLeafValues($value);
        }

        return $masked;
    }

    private function maskLeafValues(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value === null ? null : Redactor::MASK;
        }

        $masked = [];
        foreach ($value as $key => $entry) {
            $masked[$key] = $this->maskLeafValues($entry);
        }

        return $masked;
    }

    /**
     * @return array<string, string>|stdClass
     */
    private function normalizeHeaders(mixed $rawHeaders, bool $maskSensitive): array|stdClass
    {
        if (! is_array($rawHeaders)) {
            return new stdClass;
        }

        $normalized = [];
        foreach ($rawHeaders as $name => $value) {
            if (! is_string($name) || ! is_scalar($value)) {
                continue;
            }

            $normalized[$name] = ($maskSensitive && DeliverySnapshot::isSensitiveHeader($name))
                ? '****'
                : (string) $value;
        }

        return $normalized === [] ? new stdClass : $normalized;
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

    private function resolveRequestId(Request $request): ?string
    {
        $raw = $request->headers->get('X-Request-Id');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
    }

    private function nullableTrimmedString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function reportException(Throwable $exception): void
    {
        try {
            if ($this->container->bound(ExceptionHandler::class)) {
                $this->container->make(ExceptionHandler::class)->report($exception);
            }
        } catch (Throwable) {
            // Reporting failures must not suppress the fail-closed error response.
        }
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
            'message' => 'The requested delivery could not be found.',
        ], Response::HTTP_NOT_FOUND, self::SECURITY_HEADERS);
    }
}

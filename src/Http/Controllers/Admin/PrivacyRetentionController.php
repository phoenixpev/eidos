<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Admin;

use Eidos\Forms\Exceptions\InvalidPrivacyStateException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Jobs\RunRetentionJob;
use Eidos\Forms\Privacy\Models\FormRetentionRun;
use Eidos\Forms\Privacy\Retention\RetentionRunner;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

final class PrivacyRetentionController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly RetentionRunner $runner,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'view', 'form-builder.privacy.view');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;

        $validator = $this->validatorFactory->make($request->query(), [
            'status' => ['nullable', 'string', 'in:running,completed,partial,failed'],
            'dry_run' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $query = FormRetentionRun::query()
            ->forTenant($tenantId)
            ->orderByDesc('started_at');

        $status = $request->query('status');
        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        if ($request->query->has('dry_run')) {
            $query->where('dry_run', $request->boolean('dry_run'));
        }

        $rawPerPage = $request->query('per_page', 25);
        $perPage = is_numeric($rawPerPage) ? max(1, min(100, (int) $rawPerPage)) : 25;
        $paginator = $query->paginate($perPage);

        $data = [];
        foreach ($paginator->items() as $item) {
            $data[] = $this->serializeRun($item, includeActions: false);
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

    public function show(Request $request, string $run): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'view', 'form-builder.privacy.view');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;

        $record = FormRetentionRun::query()
            ->forTenant($tenantId)
            ->with('actions')
            ->whereKey($run)
            ->first();

        if (! $record instanceof FormRetentionRun) {
            return $this->notFoundResponse();
        }

        return new JsonResponse([
            'data' => $this->serializeRun($record, includeActions: true),
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function preview(Request $request): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'retention', 'form-builder.privacy.retention');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;

        $validator = $this->validatorFactory->make($request->all(), [
            'resource' => ['nullable', 'string', 'max:100'],
            'form_key' => ['nullable', 'string', 'max:191'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $resource = $this->nullableTrimmedString($request->input('resource'));
        $formKey = $this->nullableTrimmedString($request->input('form_key'));

        try {
            $run = $this->runner->run(
                dryRun: true,
                onlyResource: $resource,
                onlyForm: $formKey,
                tenantId: $tenantId,
                singleTenantOnly: true,
                triggeredBy: 'admin',
                actor: $user,
                throwOnLock: true,
            );
        } catch (InvalidPrivacyStateException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        if ($run === null) {
            $conflict = InvalidPrivacyStateException::retentionRunning();

            return new JsonResponse($conflict->toArray(), $conflict->statusCode, self::SECURITY_HEADERS);
        }

        $run->load('actions');

        return new JsonResponse([
            'data' => $this->serializeRun($run, includeActions: true),
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function execute(Request $request): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'retention', 'form-builder.privacy.retention');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;

        if (! $this->isRetentionEnabled()) {
            $disabled = InvalidPrivacyStateException::retentionDisabled();

            return new JsonResponse($disabled->toArray(), $disabled->statusCode, self::SECURITY_HEADERS);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'resource' => ['nullable', 'string', 'max:100'],
            'form_key' => ['nullable', 'string', 'max:191'],
            'chunk' => ['nullable', 'integer', 'min:1', 'max:5000'],
            'max_seconds' => ['nullable', 'integer', 'min:1', 'max:3600'],
            'async' => ['nullable', 'boolean'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $isAsync = $request->boolean('async', false);
        $resource = $this->nullableTrimmedString($request->input('resource'));
        $formKey = $this->nullableTrimmedString($request->input('form_key'));
        $rawChunk = $request->input('chunk');
        $rawMaxSeconds = $request->input('max_seconds');
        $chunkSize = is_numeric($rawChunk) ? max(1, min(5000, (int) $rawChunk)) : null;
        $parsedMaxSeconds = is_numeric($rawMaxSeconds) ? max(1, min(3600, (int) $rawMaxSeconds)) : null;

        if (! $isAsync && $parsedMaxSeconds !== null && $parsedMaxSeconds > 30) {
            return $this->validationFailedResponse([
                'max_seconds' => ['The max seconds field must not be greater than 30 for synchronous execution.'],
            ]);
        }

        if ($isAsync) {
            $job = new RunRetentionJob(
                dryRun: false,
                onlyResource: $resource,
                onlyForm: $formKey,
                tenantId: $tenantId,
                singleTenantOnly: true,
                chunkSize: $chunkSize,
                maxSeconds: $parsedMaxSeconds,
                triggeredBy: 'admin',
                actorType: $user::class,
                actorId: (string) $user->getAuthIdentifier(),
                timeout: $parsedMaxSeconds !== null ? max(60, $parsedMaxSeconds + 60) : 1860,
            );
            $this->container->make(BusDispatcher::class)->dispatch($job);

            return new JsonResponse([
                'data' => [
                    'status' => 'queued',
                    'dry_run' => false,
                    'resource' => $resource,
                    'form_key' => $formKey,
                    'tenant_id' => $tenantId,
                    'chunk' => $chunkSize,
                    'max_seconds' => $parsedMaxSeconds,
                ],
            ], Response::HTTP_ACCEPTED, self::SECURITY_HEADERS);
        }

        $maxSeconds = $parsedMaxSeconds ?? 30;

        try {
            $run = $this->runner->run(
                dryRun: false,
                onlyResource: $resource,
                onlyForm: $formKey,
                tenantId: $tenantId,
                singleTenantOnly: true,
                chunkSize: $chunkSize,
                maxSeconds: $maxSeconds,
                triggeredBy: 'admin',
                actor: $user,
                throwOnLock: true,
            );
        } catch (InvalidPrivacyStateException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        if ($run === null) {
            $conflict = InvalidPrivacyStateException::retentionRunning();

            return new JsonResponse($conflict->toArray(), $conflict->statusCode, self::SECURITY_HEADERS);
        }

        $run->load('actions');

        return new JsonResponse([
            'data' => $this->serializeRun($run, includeActions: true),
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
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
                'message' => 'You do not have permission to perform this privacy action.',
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

    /**
     * @return array<string, mixed>
     */
    private function serializeRun(FormRetentionRun $run, bool $includeActions): array
    {
        $payload = [
            'id' => $run->id,
            'tenant_id' => $run->tenant_id,
            'dry_run' => $run->dry_run,
            'status' => $run->status,
            'triggered_by' => $run->triggered_by,
            'triggered_by_type' => $run->triggered_by_type,
            'triggered_by_id' => $run->triggered_by_id,
            'started_at' => $run->started_at->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
            'totals' => $run->totals,
            'error' => $run->error,
        ];

        if ($includeActions) {
            $actions = [];
            foreach ($run->actions as $action) {
                $actions[] = [
                    'id' => $action->id,
                    'resource' => $action->resource,
                    'form_key' => $action->form_key,
                    'action' => $action->action,
                    'policy_source' => $action->policy_source,
                    'policy_key' => $action->policy_key,
                    'field_paths' => $action->field_paths,
                    'record_count' => $action->record_count,
                    'record_ids' => $action->record_ids,
                    'files_deleted' => $action->files_deleted,
                    'file_errors' => $action->file_errors,
                ];
            }
            $payload['actions'] = $actions;
        }

        return $payload;
    }

    private function resolveAbility(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $configured = $this->container->make('config')->get("form-builder.admin.abilities.privacy.{$key}", $default);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : $default;
    }

    private function isRetentionEnabled(): bool
    {
        if (! $this->container->bound('config')) {
            return false;
        }

        return $this->container->make('config')->get('form-builder.privacy.retention.enabled', false) === true;
    }

    private function nullableTrimmedString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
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
            'message' => 'The requested retention run could not be found.',
        ], Response::HTTP_NOT_FOUND, self::SECURITY_HEADERS);
    }
}

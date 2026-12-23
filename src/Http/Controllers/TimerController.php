<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Events\TimerExpired;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Timers\Models\FormTimedSession;
use Eidos\Forms\Timers\StepTimerConfig;
use Eidos\Forms\Timers\TimerConfig;
use Eidos\Forms\Timers\TimerService;
use Eidos\Forms\Timers\TimerStatus;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TimerController
{
    public function __construct(
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
        private readonly TimerService $timers,
    ) {}

    public function index(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        $tenantId = TenantContext::normalize($context->tenantId);
        $sessionRef = TimerService::sessionRefFromOwnerKey($context->ownerKey);
        $runKey = $this->resolveRunKey($context);
        $authContext = $this->buildAuthContext($request, $form, $context);

        $formTimerConfig = $this->resolveTimerConfig($form);
        $stepConfigs = $this->resolveStepConfigs($form->resolvedSchema(), $authContext);

        $query = FormTimedSession::query()
            ->where('form_key', $context->formId)
            ->where('session_ref', $sessionRef)
            ->where('run_key', $runKey);

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        } else {
            $query->whereNull('tenant_id');
        }

        $now = CarbonImmutable::now('UTC');
        $defaultGrace = $this->defaultGraceSeconds();
        $states = [];

        foreach ($query->orderBy('created_at')->orderBy('id')->get() as $session) {
            $scopeConfig = $session->scope === 'form'
                ? $formTimerConfig
                : ($stepConfigs[$session->scope]['config'] ?? null);

            if ($scopeConfig === null) {
                continue;
            }

            $graceSeconds = $scopeConfig instanceof TimerConfig
                ? $scopeConfig->graceSeconds()
                : ($scopeConfig->grace ?? $defaultGrace);

            if (
                $session->status === TimerStatus::Running->value
                && $session->deadline_at !== null
                && $now->greaterThan($session->deadline_at->addSeconds(max(0, $graceSeconds)))
            ) {
                $nowStr = $now->toDateTimeString();
                $affected = FormTimedSession::query()
                    ->whereKey($session->id)
                    ->where('status', TimerStatus::Running->value)
                    ->update([
                        'status' => TimerStatus::Expired->value,
                        'expired_at' => $nowStr,
                        'updated_at' => $nowStr,
                    ]);

                if ($affected === 1) {
                    $session->status = TimerStatus::Expired->value;
                    $session->expired_at = $now;
                    $session->syncOriginalAttributes(['status', 'expired_at']);

                    if (function_exists('event')) {
                        event(new TimerExpired(
                            timerId: $session->id,
                            formKey: $session->form_key,
                            scope: $session->scope,
                            expiredAt: $now->toIso8601String(),
                            tenantId: $session->tenant_id,
                        ));
                    }
                } else {
                    $session->refresh();
                }
            }

            $states[] = $this->timers->toState($session, $scopeConfig, $formTimerConfig)->toArray();
        }

        return $this->withServerTime(new JsonResponse([
            'timers' => $states,
            'serverNow' => $now->format('Y-m-d\TH:i:s.v\Z'),
        ], 200), $now);
    }

    public function start(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        $validator = $this->validatorFactory->make($request->all(), [
            'scope' => ['required', 'string', 'max:191'],
            'adjustMultiplier' => ['nullable', 'numeric', 'min:1'],
        ]);

        if ($validator->fails()) {
            return $this->withServerTime(new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422));
        }

        $validated = $validator->validated();
        $scope = is_string($validated['scope'] ?? null) ? trim($validated['scope']) : '';
        $adjustMultiplier = null;
        if (array_key_exists('adjustMultiplier', $validated) && $validated['adjustMultiplier'] !== null) {
            if (! is_numeric($validated['adjustMultiplier'])) {
                return $this->errorResponse(FormErrorCode::ValidationFailed->value, 'Invalid timer multiplier.', 422);
            }
            $candidate = (float) $validated['adjustMultiplier'];
            if (! is_finite($candidate)) {
                return $this->errorResponse(FormErrorCode::ValidationFailed->value, 'Timer multiplier must be a finite number.', 422);
            }
            $adjustMultiplier = $candidate;
        }

        $authContext = $this->buildAuthContext($request, $form, $context);
        $formTimerConfig = $this->resolveTimerConfig($form);
        $stepConfigs = $this->resolveStepConfigs($form->resolvedSchema(), $authContext);

        $scopeConfig = $scope === 'form'
            ? $formTimerConfig
            : ($stepConfigs[$scope]['config'] ?? null);

        if ($scopeConfig === null) {
            return $this->errorResponse(
                FormErrorCode::ValidationFailed->value,
                "Unknown timer scope [{$scope}].",
                422,
            );
        }

        $tenantId = TenantContext::normalize($context->tenantId);
        $sessionRef = TimerService::sessionRefFromOwnerKey($context->ownerKey);
        $runKey = $this->resolveRunKey($context);
        $scopeHash = FormTimedSession::makeScopeHash($tenantId, $context->formId, $sessionRef, $runKey, $scope);
        $existing = FormTimedSession::query()->where('scope_hash', $scopeHash)->first();
        $alreadyStarted = $existing !== null && $existing->status !== TimerStatus::Pending->value;

        $parentDeadlineAt = null;
        $parentMultiplier = 1.0;
        if ($scopeConfig instanceof StepTimerConfig) {
            $formScopeHash = FormTimedSession::makeScopeHash($tenantId, $context->formId, $sessionRef, $runKey, 'form');
            $parentSession = FormTimedSession::query()->where('scope_hash', $formScopeHash)->first();
            $parentDeadlineAt = $parentSession?->deadline_at;
            if ($parentSession !== null && is_finite($parentSession->multiplier) && $parentSession->multiplier >= 1.0) {
                $parentMultiplier = $parentSession->multiplier;
            }
        }

        $multiplier = match (true) {
            $scopeConfig instanceof TimerConfig => $this->resolveUserMultiplier($scopeConfig, $request),
            $formTimerConfig !== null => max($this->resolveUserMultiplier($formTimerConfig, $request), $parentMultiplier),
            default => $parentMultiplier,
        };

        try {
            if ($scopeConfig instanceof StepTimerConfig) {
                $scopeConfig->assertWcag221Compliance($formTimerConfig);
            }

            $session = $this->timers->start(
                formKey: $context->formId,
                formVersion: $context->version,
                sessionRef: $sessionRef,
                runKey: $runKey,
                scope: $scope,
                durationSeconds: $scopeConfig->durationSeconds,
                timerConfig: $scopeConfig,
                multiplier: $multiplier,
                adjustMultiplier: $adjustMultiplier,
                tenantId: $tenantId,
                quizAttemptId: $context->attemptId,
                availableUntil: $this->resolveAvailableUntil($form),
                parentDeadlineAt: $parentDeadlineAt,
                parentConfig: $formTimerConfig,
            );
        } catch (FormBuilderException $exception) {
            return $this->withServerTime(new JsonResponse($exception->toArray(), $exception->statusCode));
        }

        $statusCode = $alreadyStarted ? 200 : 201;

        return $this->withServerTime(
            new JsonResponse($this->timers->toState($session, $scopeConfig, $formTimerConfig)->toArray(), $statusCode),
        );
    }

    public function pause(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        $timerId = $this->validateTimerId($request);
        if ($timerId instanceof JsonResponse) {
            return $timerId;
        }

        [$context, $form] = $resolved;
        $session = $this->findOwnedSession($timerId, $context);
        if ($session === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound->value, 'Timer not found.', 404);
        }

        $formTimerConfig = $this->resolveTimerConfig($form);
        if ($session->scope !== 'form' || $formTimerConfig === null) {
            return $this->errorResponse(FormErrorCode::PauseLimit->value, 'This timer cannot be paused.', 409);
        }

        try {
            $updated = $this->timers->pause($session, $formTimerConfig);
        } catch (FormBuilderException $exception) {
            return $this->withServerTime(new JsonResponse($exception->toArray(), $exception->statusCode));
        }

        return $this->withServerTime(new JsonResponse($this->timers->toState($updated, $formTimerConfig)->toArray(), 200));
    }

    public function resume(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        $timerId = $this->validateTimerId($request);
        if ($timerId instanceof JsonResponse) {
            return $timerId;
        }

        [$context, $form] = $resolved;
        $session = $this->findOwnedSession($timerId, $context);
        if ($session === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound->value, 'Timer not found.', 404);
        }

        $formTimerConfig = $this->resolveTimerConfig($form);
        if ($session->scope !== 'form' || $formTimerConfig === null) {
            return $this->errorResponse(FormErrorCode::NotPaused->value, 'This timer cannot be resumed.', 409);
        }

        try {
            $updated = $this->timers->resume($session, $formTimerConfig, $this->resolveAvailableUntil($form));
        } catch (FormBuilderException $exception) {
            return $this->withServerTime(new JsonResponse($exception->toArray(), $exception->statusCode));
        }

        return $this->withServerTime(new JsonResponse($this->timers->toState($updated, $formTimerConfig)->toArray(), 200));
    }

    public function extend(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        $timerId = $this->validateTimerId($request);
        if ($timerId instanceof JsonResponse) {
            return $timerId;
        }

        [$context, $form] = $resolved;
        $session = $this->findOwnedSession($timerId, $context);
        if ($session === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound->value, 'Timer not found.', 404);
        }

        $formTimerConfig = $this->resolveTimerConfig($form);
        $scopeConfig = $session->scope === 'form'
            ? $formTimerConfig
            : (str_starts_with($session->scope, 'step:')
                ? ($this->resolveStepConfigs($form->resolvedSchema(), $this->buildAuthContext($request, $form, $context))[$session->scope]['config'] ?? null)
                : null);

        if ($scopeConfig === null) {
            return $this->errorResponse(FormErrorCode::ExtensionsExhausted->value, 'This timer cannot be extended.', 409);
        }

        try {
            $updated = $this->timers->extend(
                session: $session,
                timerConfig: $scopeConfig,
                availableUntil: $this->resolveAvailableUntil($form),
                parentConfig: $formTimerConfig,
            );
        } catch (FormBuilderException $exception) {
            return $this->withServerTime(new JsonResponse($exception->toArray(), $exception->statusCode));
        }

        return $this->withServerTime(new JsonResponse($this->timers->toState($updated, $scopeConfig, $formTimerConfig)->toArray(), 200));
    }

    public function commitStep(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'timerId' => ['required', 'string', 'max:64'],
            'values' => ['present', 'array'],
        ]);

        if ($validator->fails()) {
            return $this->withServerTime(new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422));
        }

        $validated = $validator->validated();
        $timerId = is_string($validated['timerId'] ?? null) ? trim($validated['timerId']) : '';
        /** @var array<string, mixed> $values */
        $values = [];
        if (isset($validated['values']) && is_array($validated['values'])) {
            foreach ($validated['values'] as $key => $val) {
                $values[(string) $key] = $val;
            }
        }

        [$context, $form] = $resolved;
        $session = $this->findOwnedSession($timerId, $context);
        if ($session === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound->value, 'Timer not found.', 404);
        }

        $authContext = $this->buildAuthContext($request, $form, $context);
        $stepConfigs = $this->resolveStepConfigs($form->resolvedSchema(), $authContext);
        $stepEntry = $stepConfigs[$session->scope] ?? null;

        if ($stepEntry === null) {
            return $this->errorResponse(
                FormErrorCode::ValidationFailed->value,
                'The specified timer does not correspond to a timed step.',
                422,
            );
        }

        $formTimerConfig = $this->resolveTimerConfig($form);

        try {
            $updated = $this->timers->commitStep(
                session: $session,
                values: $values,
                allowedStepFields: $stepEntry['fields'],
                stepConfig: $stepEntry['config'],
                parentConfig: $formTimerConfig,
            );
        } catch (FormBuilderException $exception) {
            return $this->withServerTime(new JsonResponse($exception->toArray(), $exception->statusCode));
        }

        $now = CarbonImmutable::now('UTC');

        return $this->withServerTime(new JsonResponse([
            'committedAt' => $now->toIso8601String(),
            'timer' => $this->timers->toState($updated, $stepEntry['config'], $formTimerConfig)->toArray(),
        ], 200), $now);
    }

    private function validateTimerId(Request $request): string|JsonResponse
    {
        $validator = $this->validatorFactory->make($request->all(), [
            'timerId' => ['required', 'string', 'max:64'],
        ]);

        if ($validator->fails()) {
            return $this->withServerTime(new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422));
        }

        $raw = $validator->validated()['timerId'] ?? '';

        return is_string($raw) ? trim($raw) : '';
    }

    private function findOwnedSession(string $timerId, ContextTokenPayload $context): ?FormTimedSession
    {
        $tenantId = TenantContext::normalize($context->tenantId);
        $sessionRef = TimerService::sessionRefFromOwnerKey($context->ownerKey);
        $runKey = $this->resolveRunKey($context);

        $query = FormTimedSession::query()
            ->whereKey($timerId)
            ->where('form_key', $context->formId)
            ->where('session_ref', $sessionRef)
            ->where('run_key', $runKey);

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        } else {
            $query->whereNull('tenant_id');
        }

        return $query->first();
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return array<string, array{config: StepTimerConfig, fields: list<string>}>
     */
    private function resolveStepConfigs(array $nodes, array $authContext): array
    {
        /** @var array<string, array{config: StepTimerConfig, fields: list<string>}> $steps */
        $steps = [];
        $this->walkSteps($nodes, $authContext, null, false, false, $steps);

        return $steps;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, array{config: StepTimerConfig, fields: list<string>}>  $steps
     */
    private function walkSteps(
        array $nodes,
        array $authContext,
        ?string $prefix,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        array &$steps,
    ): void {
        foreach ($nodes as $node) {
            $cannotSee = $ancestorCannotSee || ! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext);

            if (! $node instanceof ContainerContract) {
                continue;
            }

            $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);

            if ($node instanceof Step && $node->getTimeLimit() !== null && ! $cannotSee) {
                /** @var list<string> $fields */
                $fields = [];
                $this->collectEditableStepFields($node->getChildren(), $authContext, $prefix, false, $cannotEdit, $fields);
                $steps['step:'.$node->getName()] = [
                    'config' => $node->getTimeLimit(),
                    'fields' => array_values(array_unique($fields)),
                ];
            }

            $groupPrefix = $node->getPrefix();
            $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                : $prefix;

            $this->walkSteps($node->getChildren(), $authContext, $nextPrefix, $cannotSee, $cannotEdit, $steps);
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $fields
     */
    private function collectEditableStepFields(
        array $nodes,
        array $authContext,
        ?string $prefix,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        array &$fields,
    ): void {
        foreach ($nodes as $node) {
            $cannotSee = $ancestorCannotSee || ! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext);

            if ($node instanceof ContainerContract) {
                $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);

                if ($node instanceof BlockBuilder) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                    $dataKey = $node->getDataKey();

                    foreach ($node->getBlocks() as $block) {
                        $this->collectEditableStepFields(
                            nodes: $block->getSchema(),
                            authContext: $authContext,
                            prefix: "{$containerPath}.{$block->getType()}.{$dataKey}",
                            ancestorCannotSee: $cannotSee || ! $block->canBeSeen($authContext),
                            ancestorCannotEdit: $cannotEdit,
                            fields: $fields,
                        );
                    }

                    continue;
                }

                if ($node instanceof Repeater) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                    if (! $cannotSee && ! $cannotEdit && $containerPath !== '') {
                        $fields[] = $containerPath;
                    }
                    $this->collectEditableStepFields(
                        nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                        authContext: $authContext,
                        prefix: $containerPath,
                        ancestorCannotSee: $cannotSee,
                        ancestorCannotEdit: $cannotEdit,
                        fields: $fields,
                    );

                    continue;
                }

                $groupPrefix = $node->getPrefix();
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectEditableStepFields(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    prefix: $nextPrefix,
                    ancestorCannotSee: $cannotSee,
                    ancestorCannotEdit: $cannotEdit,
                    fields: $fields,
                );

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);
            if ($cannotSee || $cannotEdit) {
                continue;
            }

            $trackingPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            if ($trackingPath !== '') {
                $fields[] = $trackingPath;
            }
        }
    }

    private function resolveTimerConfig(AbstractForm $form): ?TimerConfig
    {
        $config = $form->getConfig();
        $resolved = $this->invokeConfigGetter($config, ['getTimerConfig', 'getTimeLimit']);

        return $resolved instanceof TimerConfig ? $resolved : null;
    }

    /**
     * @param  list<string>  $methods
     */
    private function invokeConfigGetter(object $config, array $methods): mixed
    {
        foreach ($methods as $method) {
            $callable = [$config, $method];
            if (is_callable($callable)) {
                return call_user_func($callable);
            }
        }

        return null;
    }

    private function resolveRunKey(ContextTokenPayload $context): string
    {
        return $context->attemptId !== null && $context->attemptId !== ''
            ? $context->attemptId
            : $context->idempotencyKey;
    }

    private function resolveAvailableUntil(AbstractForm $form): ?CarbonImmutable
    {
        $closesAt = $form->getConfig()->getAvailabilityConfig()?->closesAt;

        return $closesAt !== null ? CarbonImmutable::instance($closesAt)->utc() : null;
    }

    private function resolveUserMultiplier(TimerConfig $config, Request $request): float
    {
        if ($config->multiplierUsing === null) {
            return 1.0;
        }

        $value = ($config->multiplierUsing)($request->user());
        if (! is_numeric($value)) {
            return 1.0;
        }

        $multiplier = (float) $value;

        return is_finite($multiplier) && $multiplier >= 1.0 ? $multiplier : 1.0;
    }

    private function defaultGraceSeconds(): int
    {
        $raw = config('form-builder.timers.grace_seconds', 30);

        return is_int($raw) && $raw >= 0 ? $raw : 30;
    }

    /**
     * @return array{0: ContextTokenPayload, 1: AbstractForm}|null
     */
    private function resolveContextAndForm(Request $request): ?array
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload) {
            return null;
        }

        $form = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);
        if (! $form instanceof AbstractForm) {
            $resolved = $this->container->make($context->formClass);
            if (! $resolved instanceof AbstractForm) {
                return null;
            }

            $form = $resolved;
        }

        if (
            $form->getRecord() === null
            && $context->subjectType !== null
            && $context->subjectId !== null
            && class_exists($context->subjectType)
            && is_subclass_of($context->subjectType, Model::class)
        ) {
            /** @var class-string<Model> $subjectClass */
            $subjectClass = $context->subjectType;
            $record = $subjectClass::query()->find($context->subjectId);
            if ($record instanceof Model) {
                $form->forRecord($record);
            }
        }

        return [$context, $form];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAuthContext(Request $request, AbstractForm $form, ContextTokenPayload $context): array
    {
        return [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
            'tenantId' => $context->tenantId,
        ];
    }

    private function invalidContextResponse(): JsonResponse
    {
        return $this->errorResponse(
            InvalidContextTokenException::ERROR_CODE,
            'The form context token is invalid or has expired.',
            InvalidContextTokenException::STATUS_CODE,
        );
    }

    private function errorResponse(string $code, string $message, int $status): JsonResponse
    {
        return $this->withServerTime(new JsonResponse([
            'error' => $code,
            'code' => $code,
            'message' => $message,
        ], $status));
    }

    private function withServerTime(JsonResponse $response, ?CarbonImmutable $now = null): JsonResponse
    {
        $timestamp = ($now ?? CarbonImmutable::now('UTC'))->format('Y-m-d\TH:i:s.v\Z');
        $response->headers->set('X-Form-Server-Time', $timestamp);

        return $response;
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Submissions;

use Carbon\CarbonImmutable;
use Eidos\Forms\Events\Submissions\SubmissionEdited;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Exceptions\OptimisticLockException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Schema\History\HistoricalSchemaResolver;
use Eidos\Forms\Schema\History\SchemaArchive;
use Eidos\Forms\Submissions\EditGrant;
use Eidos\Forms\Submissions\SubmissionIndexer;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\StateDiffer;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Workflows\SubmissionWorkflow;
use Eidos\Forms\Workflows\WorkflowEngine;
use Eidos\Forms\Workflows\WorkflowException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Inertia;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

final class SubmissionEditController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly FormBuilderRegistry $registry,
        private readonly HistoricalSchemaResolver $historicalResolver,
        private readonly SubmissionIndexer $indexer,
        private readonly WorkflowEngine $workflowEngine,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function view(Request $request, string $formKey, string $submission): Response
    {
        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $record = $this->findScopedSubmission($formKey, $submission, $tenantId);
        if ($record === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested submission could not be found.', 404);
        }

        $user = $request->user();
        $isOwner = EditGrant::isAuthenticatedOwner($record, $user);
        if (! $isOwner && ! EditGrant::verifySignature($request, $record)) {
            return $this->errorResponse(FormErrorCode::EditLinkInvalid, 'This link has expired.', 403);
        }

        $form = $this->registry->hasForm($formKey) ? $this->registry->resolve($formKey) : null;
        $historical = $this->historicalResolver->forSubmission($record, $isOwner ? $user : null, $form);

        $props = [
            'submission' => [
                'id' => $record->id,
                'reference' => $record->reference,
                'mode' => 'view',
                'editableUntil' => $record->editable_until?->toIso8601String(),
                'lockVersion' => $record->lock_version,
                'status' => $record->status,
                'reviewRound' => $record->workflow_round,
            ],
            'form' => [
                'nodes' => $historical['nodes'],
                'values' => $historical['values'],
                'historical' => $historical['meta'],
                'conditionAsts' => $historical['conditionAsts'],
                'formulaAsts' => $historical['formulaAsts'],
            ],
        ];

        if ($this->wantsJsonOnly($request) || ! class_exists(Inertia::class)) {
            return new JsonResponse($props, 200, self::SECURITY_HEADERS);
        }

        $response = Inertia::render('FormBuilder/Submission/View', $props)->toResponse($request);
        $response->headers->add(self::SECURITY_HEADERS);

        return $response;
    }

    public function edit(Request $request, string $formKey, string $submission): Response
    {
        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $record = $this->findScopedSubmission($formKey, $submission, $tenantId);
        if ($record === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested submission could not be found.', 404);
        }

        $user = $request->user();
        $isOwner = EditGrant::isAuthenticatedOwner($record, $user);
        if (! $isOwner && ! EditGrant::verifySignature($request, $record)) {
            return $this->errorResponse(FormErrorCode::EditLinkInvalid, 'This link has expired.', 403);
        }

        if (! $this->registry->hasForm($formKey)) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'The requested form could not be found.', 404);
        }

        $form = $this->registry->resolve($formKey);
        $allowedStatuses = $this->resolveAllowedEditStatuses($form);
        $hasActiveEnvelope = $this->hasActiveSigningEnvelope($record);

        $grant = EditGrant::fromSubmission($record, guest: ! $isOwner, viewer: $user);
        try {
            $grant->assertValidFor($record, $allowedStatuses, $hasActiveEnvelope);
        } catch (FormBuilderException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $now = CarbonImmutable::now('UTC')->getTimestamp();
        $ttlExpiry = min(
            $grant->expiresAt,
            $now + ($this->readPositiveIntConfig('form-builder.security.context_ttl_minutes', 240) * 60),
        );

        $token = ContextSigner::issue(new ContextTokenPayload(
            v: 1,
            purpose: 'form',
            formClass: $form::class,
            formId: $formKey,
            version: $form->version(),
            subjectType: $record->subject_type,
            subjectId: $record->subject_id,
            tenantId: $tenantId,
            ownerKey: ContextSigner::resolveOwnerKey($request),
            idempotencyKey: Str::orderedUuid()->toString(),
            optimisticLockHash: null,
            allowedProviders: [],
            allowedUploads: [],
            issuedAt: $now,
            expiresAt: $ttlExpiry,
            meta: ['mode' => 'submission_edit'],
            submissionId: $record->id,
            editGrant: $record->edit_token_version,
        ));

        $props = [
            'submission' => [
                'id' => $record->id,
                'reference' => $record->reference,
                'mode' => 'edit',
                'editableUntil' => $record->editable_until?->toIso8601String(),
                'lockVersion' => $record->lock_version,
                'status' => $record->status,
                'reviewRound' => $record->workflow_round,
            ],
            'contextToken' => $token,
            'values' => $record->values($isOwner ? $user : null),
        ];

        $page = $this->resolveEditPage($form);

        if ($this->wantsJsonOnly($request) || ! class_exists(Inertia::class)) {
            return new JsonResponse($props, 200, self::SECURITY_HEADERS);
        }

        $response = Inertia::render($page, $props)->toResponse($request);
        $response->headers->add(self::SECURITY_HEADERS);

        return $response;
    }

    public function update(Request $request, string $formKey, string $submission): Response
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload) {
            return $this->errorResponse(FormErrorCode::InvalidContextToken, 'The form context token is invalid or has expired.', 403);
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $record = $this->findScopedSubmission($formKey, $submission, $tenantId);
        if ($record === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested submission could not be found.', 404);
        }

        $user = $request->user();
        try {
            $grant = EditGrant::fromContextToken($context, $record, $user);
        } catch (FormBuilderException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        if (! $this->registry->hasForm($formKey)) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'The requested form could not be found.', 404);
        }

        $form = $this->registry->resolve($formKey);
        $allowedStatuses = $this->resolveAllowedEditStatuses($form);

        $validator = $this->validatorFactory->make($request->all(), [
            'lockVersion' => ['required', 'integer', 'min:0'],
            'values' => ['required', 'array'],
        ]);
        if ($validator->fails()) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The given data was invalid.',
                'details' => ['errors' => $validator->errors()->toArray()],
            ], 422, self::SECURITY_HEADERS);
        }

        $expectedLockVersion = $request->integer('lockVersion');
        /** @var array<string, mixed> $submittedValues */
        $submittedValues = is_array($request->input('values')) ? $request->input('values') : [];
        $hasActiveEnvelope = $this->hasActiveSigningEnvelope($record);

        try {
            $grant->assertValidFor($record, $allowedStatuses, $hasActiveEnvelope);
        } catch (FormBuilderException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $isGuest = $user === null;
        $nodes = $form->resolvedSchema();
        $authContext = [
            'user' => $user,
            'record' => null,
            'form' => $form,
            'request' => $request,
        ];
        $capabilities = CapabilityAllowlistCollector::collect($nodes, $authContext);
        $protectedPaths = [];
        foreach ($capabilities['fieldEditability'] as $path => $editable) {
            if (! $editable) {
                $protectedPaths[] = $path;
            }
        }
        if ($isGuest) {
            $guestEmailField = $form->getConfig()->getSubmissionConfig()?->guestEmailField;
            if (is_string($guestEmailField) && $guestEmailField !== '' && ! in_array($guestEmailField, $protectedPaths, true)) {
                $protectedPaths[] = $guestEmailField;
            }
        }

        $connection = $record->getConnection();
        $redactedPaths = $form->getRedactedPaths();
        $archive = new SchemaArchive($this->container);
        $newSchemaHash = $archive->ensure($form);
        $now = CarbonImmutable::now('UTC');

        try {
            /** @var array{submission: FormSubmission, changes: array<string, array{old: mixed, new: mixed}>, wasChangesRequested: bool} $result */
            $result = $connection->transaction(function () use (
                $record,
                $form,
                $nodes,
                $submittedValues,
                $protectedPaths,
                $redactedPaths,
                $expectedLockVersion,
                $allowedStatuses,
                $grant,
                $context,
                $newSchemaHash,
                $user,
                $now,
            ): array {
                $locked = FormSubmission::query()
                    ->withoutGlobalScope('tenant')
                    ->whereKey($record->id)
                    ->lockForUpdate()
                    ->first();

                if (! $locked instanceof FormSubmission) {
                    throw new FormBuilderException('The requested submission could not be found.', FormErrorCode::RecordNotFound->value, 404);
                }

                $grant->assertValidFor($locked, $allowedStatuses, $this->hasActiveSigningEnvelope($locked), $now);

                if ($locked->lock_version !== $expectedLockVersion) {
                    throw new OptimisticLockException(
                        currentUpdatedAt: $locked->updated_at?->utc()->toIso8601String(),
                        context: ['submission_id' => $locked->id, 'current_lock_version' => $locked->lock_version],
                    );
                }

                $rawOld = $locked->getAttribute('payload');
                /** @var array<string, mixed> $oldPayload */
                $oldPayload = is_array($rawOld) ? $rawOld : [];

                // Preserve untouched canSee(false)/canEdit(false) fields and locked guestEmailField.
                $mergedPayload = $oldPayload;
                foreach ($submittedValues as $key => $value) {
                    $mergedPayload[$key] = $value;
                }
                foreach ($protectedPaths as $protectedPath) {
                    if (PathResolver::exists($oldPayload, $protectedPath)) {
                        PathResolver::set($mergedPayload, $protectedPath, PathResolver::get($oldPayload, $protectedPath));
                    } else {
                        PathResolver::forget($mergedPayload, $protectedPath);
                    }
                }

                $changes = StateDiffer::diff($oldPayload, $mergedPayload, $redactedPaths);

                if ($this->readBoolConfig('form-builder.submissions.edit.revisions', true)) {
                    $this->writeRevisionSnapshot($locked, $oldPayload, $changes, $context, $user, $now);
                }

                $indexResult = $this->indexer->buildIndex($nodes, $mergedPayload);
                $wasChangesRequested = $locked->status === 'changes_requested';

                $locked->forceFill([
                    'payload' => $mergedPayload,
                    'form_version' => $form->version(),
                    'schema_hash' => $newSchemaHash,
                    'index_data' => $indexResult['index_data'],
                    'search_text' => $indexResult['search_text'],
                    'edit_count' => $locked->edit_count + 1,
                    'last_edited_at' => $now,
                    'lock_version' => $locked->lock_version + 1,
                ])->save();

                return [
                    'submission' => $locked,
                    'changes' => $changes,
                    'wasChangesRequested' => $wasChangesRequested,
                ];
            });
        } catch (FormBuilderException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $updated = $result['submission'];
        $changes = $result['changes'];
        $workflow = $this->resolveWorkflow($form);

        if ($result['wasChangesRequested'] && $workflow !== null && $workflow->findTransition('resubmit') !== null) {
            try {
                $updated = $this->workflowEngine->apply(
                    submission: $updated,
                    transitionName: 'resubmit',
                    workflow: $workflow,
                    actor: $user,
                    expectedLockVersion: $updated->lock_version,
                    editGrant: $grant,
                    meta: ['changed_fields' => array_keys($changes)],
                );
            } catch (WorkflowException|OptimisticLockException) {
                $this->workflowEngine->recordSystemTransition($updated, 'edited', meta: ['changed_fields' => array_keys($changes)]);
            }
        } else {
            $this->workflowEngine->recordSystemTransition($updated, 'edited', meta: ['changed_fields' => array_keys($changes)]);
        }

        $this->invokeHandleEdit($form, $updated, $changes);

        if ($this->container->bound(Dispatcher::class)) {
            $dispatcher = $this->container->make(Dispatcher::class);
            $dispatch = static function () use ($dispatcher, $updated, $changes, $user): void {
                $dispatcher->dispatch(new SubmissionEdited($updated, $changes, $user));
            };
            if ($connection->transactionLevel() > 0) {
                $connection->afterCommit($dispatch);
            } else {
                $dispatch();
            }
        }

        if ($this->wantsJsonOnly($request)) {
            return new JsonResponse([
                'submission' => [
                    'reference' => $updated->reference,
                    'editableUntil' => $updated->editable_until?->toIso8601String(),
                    'lockVersion' => $updated->lock_version,
                    'status' => $updated->status,
                ],
            ], 200, self::SECURITY_HEADERS);
        }

        $target = $this->container->bound('router') && $this->container->make('router')->has('form-builder.submissions.view')
            ? EditGrant::issueSignedViewUrl($updated, CarbonImmutable::now('UTC')->addDays(30))
            : '/';

        return new RedirectResponse($target, 303, self::SECURITY_HEADERS);
    }

    public function withdraw(Request $request, string $formKey, string $submission): Response
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload) {
            return $this->errorResponse(FormErrorCode::InvalidContextToken, 'The form context token is invalid or has expired.', 403);
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $record = $this->findScopedSubmission($formKey, $submission, $tenantId);
        if ($record === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested submission could not be found.', 404);
        }

        $user = $request->user();
        $isOwner = EditGrant::isAuthenticatedOwner($record, $user);
        $grant = null;

        if (! $isOwner) {
            try {
                $grant = EditGrant::fromContextToken($context, $record, $user);
            } catch (FormBuilderException $exception) {
                return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
            }
        }

        if (! $this->registry->hasForm($formKey)) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'The requested form could not be found.', 404);
        }

        $form = $this->registry->resolve($formKey);
        $workflow = $this->resolveWorkflow($form);
        if ($workflow === null) {
            return $this->errorResponse(FormErrorCode::TransitionNotAllowed, 'No workflow is configured for this form.', 422);
        }

        $rawComment = $request->input('comment');
        $comment = is_string($rawComment) ? $rawComment : null;
        $rawLock = $request->input('lockVersion');
        $lockVersion = is_int($rawLock) ? $rawLock : (is_numeric($rawLock) ? (int) $rawLock : null);

        try {
            $updated = $this->workflowEngine->apply(
                submission: $record,
                transitionName: 'withdraw',
                workflow: $workflow,
                actor: $user,
                comment: $comment,
                expectedLockVersion: $lockVersion,
                editGrant: $grant,
            );
        } catch (OptimisticLockException|WorkflowException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        if ($this->wantsJsonOnly($request)) {
            return new JsonResponse([
                'submission' => [
                    'reference' => $updated->reference,
                    'status' => $updated->status,
                    'lockVersion' => $updated->lock_version,
                ],
            ], 200, self::SECURITY_HEADERS);
        }

        $target = $this->container->bound('router') && $this->container->make('router')->has('form-builder.submissions.view')
            ? EditGrant::issueSignedViewUrl($updated, CarbonImmutable::now('UTC')->addDays(30))
            : '/';

        return new RedirectResponse($target, 303, self::SECURITY_HEADERS);
    }

    /**
     * @param  array<string, mixed>  $oldPayload
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     */
    private function writeRevisionSnapshot(
        FormSubmission $submission,
        array $oldPayload,
        array $changes,
        ContextTokenPayload $context,
        ?Authenticatable $actor,
        CarbonImmutable $now,
    ): void {
        $table = $this->readStringConfig('form-builder.revisions.table', 'form_revisions');
        $connection = $submission->getConnection();
        $schema = $connection->getSchemaBuilder();
        if (! $schema->hasTable($table)) {
            return;
        }

        $hasSubmissionId = $schema->hasColumn($table, 'submission_id');
        $maxQuery = $connection->table($table)->where('form_key', $submission->form_key);
        if ($hasSubmissionId) {
            $maxQuery->where('submission_id', $submission->id);
        } elseif ($submission->subject_id !== null) {
            $maxQuery->where('subject_id', $submission->subject_id);
        }
        $rawMax = $maxQuery->max('revision_number');
        $nextRevision = (is_int($rawMax) ? $rawMax : (is_numeric($rawMax) ? (int) $rawMax : 0)) + 1;

        $safePayload = FieldEncryption::stripMarkers($oldPayload);
        $actorId = $actor?->getAuthIdentifier();

        $row = [
            'id' => Str::orderedUuid()->toString(),
            'tenant_id' => $submission->tenant_id,
            'form_key' => $submission->form_key,
            'subject_type' => $submission->subject_type,
            'subject_id' => $submission->subject_id,
            'owner_key' => $context->ownerKey,
            'actor_id' => is_int($actorId) || is_string($actorId) ? (string) $actorId : null,
            'revision_number' => $nextRevision,
            'form_version' => $submission->form_version,
            'action_name' => 'submission_edit',
            'idempotency_key' => $context->idempotencyKey !== '' ? $context->idempotencyKey : null,
            'payload' => json_encode(is_array($safePayload) ? $safePayload : [], JSON_THROW_ON_ERROR),
            'changes' => json_encode($changes, JSON_THROW_ON_ERROR),
            'meta' => json_encode(['round' => $submission->workflow_round], JSON_THROW_ON_ERROR),
            'created_at' => $now->toDateTimeString(),
            'updated_at' => $now->toDateTimeString(),
        ];

        if ($hasSubmissionId) {
            $row['submission_id'] = $submission->id;
        }
        if ($schema->hasColumn($table, 'schema_hash')) {
            $row['schema_hash'] = $submission->schema_hash;
        }

        $connection->table($table)->insert($row);
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     */
    private function invokeHandleEdit(AbstractForm $form, FormSubmission $submission, array $changes): void
    {
        if (! method_exists($form, 'handleEdit')) {
            return;
        }

        $method = new ReflectionMethod($form, 'handleEdit');
        $rawPayload = $submission->getAttribute('payload');
        $values = is_array($rawPayload) ? $rawPayload : [];
        $method->invoke($form, $values, $submission, $changes);
    }

    private function hasActiveSigningEnvelope(FormSubmission $submission): bool
    {
        $table = $this->readStringConfig('form-builder.signing.envelopes_table', 'form_signing_envelopes');
        if (! Schema::connection($submission->getConnectionName())->hasTable($table)) {
            return false;
        }

        return DB::connection($submission->getConnectionName())
            ->table($table)
            ->where('submission_id', $submission->id)
            ->whereIn('status', ['pending', 'in_progress'])
            ->exists();
    }

    /**
     * @return list<string>
     */
    private function resolveAllowedEditStatuses(AbstractForm $form): array
    {
        return $this->resolveAllowedEditStatusesFromConfig($form->getConfig());
    }

    /**
     * @return list<string>
     */
    private function resolveAllowedEditStatusesFromConfig(object $config): array
    {
        if (method_exists($config, 'getEditWindowStatuses')) {
            $raw = $config->getEditWindowStatuses();
            if (is_array($raw) && $raw !== []) {
                $statuses = [];
                foreach ($raw as $status) {
                    if (is_string($status) && trim($status) !== '') {
                        $statuses[] = trim($status);
                    }
                }
                if ($statuses !== []) {
                    return $statuses;
                }
            }
        }

        return ['submitted', 'changes_requested'];
    }

    private function resolveEditPage(AbstractForm $form): string
    {
        return $this->resolveEditPageFromConfig($form->getConfig());
    }

    private function resolveEditPageFromConfig(object $config): string
    {
        if (method_exists($config, 'getEditPage')) {
            $page = $config->getEditPage();
            if (is_string($page) && trim($page) !== '') {
                return trim($page);
            }
        }

        return 'FormBuilder/Submission/Edit';
    }

    private function resolveWorkflow(AbstractForm $form): ?SubmissionWorkflow
    {
        return $this->resolveWorkflowFromConfig($form->getConfig());
    }

    private function resolveWorkflowFromConfig(object $config): ?SubmissionWorkflow
    {
        if (method_exists($config, 'getWorkflow')) {
            $workflow = $config->getWorkflow();

            return $workflow instanceof SubmissionWorkflow ? $workflow : null;
        }

        return null;
    }

    private function findScopedSubmission(string $formKey, string $submissionId, ?string $tenantId): ?FormSubmission
    {
        $query = FormSubmission::query()
            ->withoutGlobalScope('tenant')
            ->where('form_key', $formKey)
            ->whereKey($submissionId);

        if ($tenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $tenantId);
        }

        $record = $query->first();

        return $record instanceof FormSubmission ? $record : null;
    }

    private function wantsJsonOnly(Request $request): bool
    {
        return $request->expectsJson() && ! $request->headers->has('X-Inertia');
    }

    private function readStringConfig(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $raw = $this->container->make('config')->get($key, $default);

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : $default;
    }

    private function readBoolConfig(string $key, bool $default): bool
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        return (bool) $this->container->make('config')->get($key, $default);
    }

    private function readPositiveIntConfig(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $raw = $this->container->make('config')->get($key, $default);

        return is_int($raw) && $raw >= 1 ? $raw : (is_numeric($raw) && (int) $raw >= 1 ? (int) $raw : $default);
    }

    private function errorResponse(FormErrorCode $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'error' => $code->value,
            'code' => $code->value,
            'message' => $message,
        ], $status, self::SECURITY_HEADERS);
    }
}

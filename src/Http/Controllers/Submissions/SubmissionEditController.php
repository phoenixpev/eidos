<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Submissions;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Events\Submissions\SubmissionEdited;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Exceptions\InvalidUploadTokenException;
use Eidos\Forms\Exceptions\OptimisticLockException;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Persistence\TempUploadStore;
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
use Eidos\Forms\Validation\FormValidator;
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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Inertia;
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
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];
        /** @var list<string> $extraProtectedPaths */
        $extraProtectedPaths = [];
        if ($isGuest) {
            $guestEmailField = $form->getConfig()->getSubmissionConfig()?->guestEmailField;
            if (is_string($guestEmailField) && $guestEmailField !== '') {
                $extraProtectedPaths[] = $guestEmailField;
            }
        }

        $expandedSubmitted = $this->expandSubmittedValues($submittedValues);

        $connection = $record->getConnection();
        $redactedPaths = $form->getRedactedPaths();
        $archive = new SchemaArchive($this->container);
        $newSchemaHash = $archive->ensure($form);
        $now = CarbonImmutable::now('UTC');

        // Pre-resolve schema metadata outside the locked transaction (PERF-6).
        $envelopesTable = $this->resolveEnvelopesTable();
        $hasEnvelopesTable = Schema::connection($record->getConnectionName())->hasTable($envelopesTable);
        $writeRevisions = $this->readBoolConfig('form-builder.submissions.edit.revisions', true);
        $revisionsTable = $this->readStringConfig('form-builder.revisions.table', 'form_revisions');
        $schemaBuilder = $connection->getSchemaBuilder();
        $hasRevisionsTable = $writeRevisions && $schemaBuilder->hasTable($revisionsTable);
        $hasRevisionSubmissionId = $hasRevisionsTable && $schemaBuilder->hasColumn($revisionsTable, 'submission_id');
        $hasRevisionSchemaHash = $hasRevisionsTable && $schemaBuilder->hasColumn($revisionsTable, 'schema_hash');

        try {
            /** @var array{submission: FormSubmission, changes: array<string, array{old: mixed, new: mixed}>, wasChangesRequested: bool} $result */
            $result = $connection->transaction(function () use (
                $record,
                $form,
                $nodes,
                $expandedSubmitted,
                $extraProtectedPaths,
                $authContext,
                $redactedPaths,
                $expectedLockVersion,
                $allowedStatuses,
                $grant,
                $context,
                $newSchemaHash,
                $tenantId,
                $now,
                $envelopesTable,
                $hasEnvelopesTable,
                $revisionsTable,
                $hasRevisionsTable,
                $hasRevisionSubmissionId,
                $hasRevisionSchemaHash,
            ): array {
                $locked = FormSubmission::query()
                    ->withoutGlobalScope('tenant')
                    ->whereKey($record->id)
                    ->lockForUpdate()
                    ->first();

                if (! $locked instanceof FormSubmission) {
                    throw new FormBuilderException('The requested submission could not be found.', FormErrorCode::RecordNotFound->value, 404);
                }

                $grant->assertValidFor(
                    $locked,
                    $allowedStatuses,
                    $this->hasActiveSigningEnvelope($locked, $envelopesTable, $hasEnvelopesTable),
                    $now,
                );

                if ($locked->lock_version !== $expectedLockVersion) {
                    throw OptimisticLockException::forVersionMismatch($locked);
                }

                $rawOld = $locked->getAttribute('payload');
                /** @var array<string, mixed> $oldPayload */
                $oldPayload = is_array($rawOld) ? $rawOld : [];

                // Strictly allowlist FileUpload/ImageUpload values (verified tmp_<uuid> or exact existing value).
                $this->verifySubmittedUploadOwnership(
                    nodes: $nodes,
                    oldData: $oldPayload,
                    submittedData: $expandedSubmitted,
                    authContext: $authContext,
                    extraProtectedPaths: $extraProtectedPaths,
                    formId: $form->id(),
                    ownerKey: $context->ownerKey,
                    tenantId: $tenantId,
                    prefix: null,
                    trackingPrefix: null,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: false,
                );

                // Deep-merge only declared editable paths, keeping sibling keys and
                // wildcard-aware canSee(false)/canEdit(false)/readonly/disabled fields intact.
                $candidatePayload = $oldPayload;
                $firstPassRoot = $this->narrowStringKeyedArray(array_replace($oldPayload, $expandedSubmitted));
                $this->mergeEditableNodes(
                    nodes: $nodes,
                    oldData: $oldPayload,
                    submittedData: $expandedSubmitted,
                    mergedData: $candidatePayload,
                    rootValues: $firstPassRoot,
                    authContext: $authContext,
                    extraProtectedPaths: $extraProtectedPaths,
                    prefix: null,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: false,
                    preserveHiddenBlockRows: false,
                );

                $formValidator = $this->container->bound(FormValidator::class)
                    ? $this->container->make(FormValidator::class)
                    : new FormValidator(container: $this->container);

                $candidatePayload = $this->narrowStringKeyedArray($candidatePayload);

                $validation = $formValidator->validate(
                    nodes: $nodes,
                    data: $candidatePayload,
                    formId: $form->id(),
                    formMessages: $form->messages(),
                    originalState: $oldPayload,
                    context: $authContext,
                    bailByDefault: $form->getConfig()->bailsByDefault(),
                    isSubmit: true,
                    computedVariables: $form->getConfig()->getComputedVariables(),
                    today: CarbonImmutable::now($form->getConfig()->getTimezone())->toDateString(),
                    formSoftRules: $form->softRules(),
                    formSoftMessages: $form->softMessages(),
                    formActionableMessages: $form->actionableMessages(),
                    softValidationMode: $form->getConfig()->getSoftValidationMode(),
                );

                if (! $validation['valid']) {
                    throw new FormBuilderException(
                        'The given data was invalid.',
                        FormErrorCode::ValidationFailed->value,
                        422,
                        details: ['errors' => $validation['errors']],
                    );
                }

                // Re-apply allowlisted editable deep-merge from sanitized/validated output onto $oldPayload
                // so removed historical keys and protected sibling/wildcard fields are preserved verbatim.
                $mergedPayload = $oldPayload;
                $validatedRoot = $this->narrowStringKeyedArray($validation['data']);
                $this->mergeEditableNodes(
                    nodes: $nodes,
                    oldData: $oldPayload,
                    submittedData: $validation['data'],
                    mergedData: $mergedPayload,
                    rootValues: $validatedRoot,
                    authContext: $authContext,
                    extraProtectedPaths: $extraProtectedPaths,
                    prefix: null,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: false,
                    preserveHiddenBlockRows: true,
                );

                $normalizedMergedPayload = $this->narrowStringKeyedArray($mergedPayload);
                $this->pruneExcludedValues($nodes, $normalizedMergedPayload, $normalizedMergedPayload, null);

                $changes = StateDiffer::diff($oldPayload, $normalizedMergedPayload, $redactedPaths);

                if ($hasRevisionsTable) {
                    $this->writeRevisionSnapshot(
                        submission: $locked,
                        oldPayload: $oldPayload,
                        changes: $changes,
                        context: $context,
                        actor: $authContext['user'] instanceof Authenticatable ? $authContext['user'] : null,
                        now: $now,
                        table: $revisionsTable,
                        hasSubmissionId: $hasRevisionSubmissionId,
                        hasSchemaHash: $hasRevisionSchemaHash,
                    );
                }

                $indexResult = $this->indexer->buildIndex($nodes, $normalizedMergedPayload);
                $wasChangesRequested = $locked->status === 'changes_requested';

                $locked->forceFill([
                    'payload' => $normalizedMergedPayload,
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
            } catch (WorkflowException|OptimisticLockException $exception) {
                if ($this->container->bound('log')) {
                    Log::error('form_builder.submission_edit.resubmit_failed', [
                        'submission_id' => $updated->id,
                        'form_key' => $formKey,
                        'error_code' => $exception->errorCode,
                        'exception' => $exception::class,
                    ]);
                }

                return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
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
     * Expand safe dotted keys into nested arrays while preserving already-nested arrays.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    private function expandSubmittedValues(array $values): array
    {
        $forbidden = ['__proto__', 'constructor', 'prototype'];
        /** @var array<string, mixed> $expanded */
        $expanded = [];

        foreach ($values as $key => $value) {
            if (! is_string($key) || $key === '') {
                continue;
            }

            if (! str_contains($key, '.')) {
                if (in_array($key, $forbidden, true)) {
                    continue;
                }
                $expanded[$key] = $value;

                continue;
            }

            $segments = explode('.', $key);
            $unsafe = false;
            foreach ($segments as $segment) {
                if ($segment === '' || in_array($segment, $forbidden, true)) {
                    $unsafe = true;

                    break;
                }
            }
            if ($unsafe) {
                continue;
            }

            PathResolver::set($expanded, $key, $value);
        }

        return $expanded;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    private function narrowStringKeyedArray(array $data): array
    {
        $narrowed = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $narrowed[$key] = $value;
            }
        }

        return $narrowed;
    }

    /**
     * Deep-merge only declared editable schema paths from `$submittedData` onto `$mergedData`
     * (seeded from `$oldData`), enforcing wildcard-aware protection for Repeaters and BlockBuilders.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<int|string, mixed>  $oldData
     * @param  array<int|string, mixed>  $submittedData
     * @param  array<int|string, mixed>  $mergedData
     * @param  array<string, mixed>  $rootValues
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $extraProtectedPaths
     */
    private function mergeEditableNodes(
        array $nodes,
        array $oldData,
        array $submittedData,
        array &$mergedData,
        array $rootValues,
        array $authContext,
        array $extraProtectedPaths,
        ?string $prefix,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        bool $preserveHiddenBlockRows = true,
    ): void {
        foreach ($nodes as $node) {
            $cannotSee = $ancestorCannotSee || ! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext);
            $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);

            if ($node instanceof BlockBuilder) {
                $name = $node->getName();
                $fullPath = CapabilityAllowlistCollector::joinPath($prefix, $name);
                if ($cannotSee || $cannotEdit || $this->isProtectedPath($fullPath, $extraProtectedPaths)) {
                    continue;
                }

                if (! array_key_exists($name, $submittedData) || ! is_array($submittedData[$name])) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                $oldRows = isset($oldData[$name]) && is_array($oldData[$name]) ? $oldData[$name] : [];

                // Identify hidden (canSee=false) existing block rows BEFORE iterating submitted rows (SEC-017).
                /** @var array<int|string, array<array-key, mixed>> $hiddenOldRows */
                $hiddenOldRows = [];
                foreach ($oldRows as $idx => $oldRow) {
                    if (! is_array($oldRow)) {
                        continue;
                    }
                    $oldBlockType = isset($oldRow[$typeKey]) && is_string($oldRow[$typeKey]) ? $oldRow[$typeKey] : null;
                    if ($oldBlockType === null) {
                        continue;
                    }
                    $oldBlock = $node->getBlock($oldBlockType);
                    if ($oldBlock !== null && ! $oldBlock->canBeSeen($authContext)) {
                        $hiddenOldRows[$idx] = $oldRow;
                    }
                }

                /** @var array<int|string, true> $carriedHiddenIndices */
                $carriedHiddenIndices = [];
                $newRows = [];

                foreach ($submittedData[$name] as $idx => $subRow) {
                    if (! is_array($subRow)) {
                        continue;
                    }

                    $blockType = isset($subRow[$typeKey]) && is_string($subRow[$typeKey]) ? $subRow[$typeKey] : null;
                    if ($blockType === null || $blockType === '') {
                        continue;
                    }

                    $oldRow = isset($oldRows[$idx]) && is_array($oldRows[$idx]) ? $oldRows[$idx] : [];
                    $block = $node->getBlock($blockType);
                    if ($block === null || ! $block->canBeSeen($authContext)) {
                        if ($oldRow !== [] && ($oldRow[$typeKey] ?? null) === $blockType) {
                            $newRows[] = $oldRow;
                            if (array_key_exists($idx, $hiddenOldRows)) {
                                $carriedHiddenIndices[$idx] = true;
                            }
                        }

                        continue;
                    }

                    $sameTypeAsOld = ($oldRow[$typeKey] ?? null) === $blockType;
                    $oldBlockData = $sameTypeAsOld && isset($oldRow[$dataKey]) && is_array($oldRow[$dataKey])
                        ? $oldRow[$dataKey]
                        : [];
                    $subBlockData = isset($subRow[$dataKey]) && is_array($subRow[$dataKey])
                        ? $subRow[$dataKey]
                        : [];
                    $mergedBlockData = $oldBlockData;

                    $this->mergeEditableNodes(
                        nodes: $block->getSchema(),
                        oldData: $oldBlockData,
                        submittedData: $subBlockData,
                        mergedData: $mergedBlockData,
                        rootValues: $rootValues,
                        authContext: $authContext,
                        extraProtectedPaths: $extraProtectedPaths,
                        prefix: "{$fullPath}.{$blockType}.{$dataKey}",
                        ancestorCannotSee: false,
                        ancestorCannotEdit: false,
                        preserveHiddenBlockRows: $preserveHiddenBlockRows,
                    );

                    // Never copy a hidden/different-type old row's array into a visible block replacement (SEC-017).
                    $rowOut = $sameTypeAsOld ? $oldRow : [];
                    $rowOut[$typeKey] = $blockType;
                    $rowOut[$dataKey] = $mergedBlockData;
                    $newRows[] = $rowOut;
                }

                // Unconditionally preserve every hidden old row not already carried verbatim into $newRows (SEC-017).
                if ($preserveHiddenBlockRows) {
                    foreach ($hiddenOldRows as $idx => $hiddenRow) {
                        if (! isset($carriedHiddenIndices[$idx])) {
                            $newRows[] = $hiddenRow;
                        }
                    }
                }

                $mergedData[$name] = $newRows;

                continue;
            }

            if ($node instanceof Repeater) {
                $name = $node->getName();
                $fullPath = CapabilityAllowlistCollector::joinPath($prefix, $name);
                if ($cannotSee || $cannotEdit || $this->isProtectedPath($fullPath, $extraProtectedPaths)) {
                    continue;
                }

                if (! array_key_exists($name, $submittedData) || ! is_array($submittedData[$name])) {
                    continue;
                }

                $oldRows = isset($oldData[$name]) && is_array($oldData[$name]) ? $oldData[$name] : [];
                $newRows = [];
                $rowSchema = [...$node->getChildren(), ...$node->getPivotSchema()];

                foreach ($submittedData[$name] as $idx => $subRow) {
                    if (! is_array($subRow)) {
                        continue;
                    }

                    $oldRow = isset($oldRows[$idx]) && is_array($oldRows[$idx]) ? $oldRows[$idx] : [];
                    $mergedRow = $oldRow;

                    $this->mergeEditableNodes(
                        nodes: $rowSchema,
                        oldData: $oldRow,
                        submittedData: $subRow,
                        mergedData: $mergedRow,
                        rootValues: $rootValues,
                        authContext: $authContext,
                        extraProtectedPaths: $extraProtectedPaths,
                        prefix: "{$fullPath}.*",
                        ancestorCannotSee: false,
                        ancestorCannotEdit: false,
                        preserveHiddenBlockRows: $preserveHiddenBlockRows,
                    );

                    $newRows[] = $mergedRow;
                }

                $mergedData[$name] = $newRows;

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                if ($groupPrefix !== null && $groupPrefix !== '') {
                    $fullPath = CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix);
                    if ($cannotSee || $cannotEdit || $this->isProtectedPath($fullPath, $extraProtectedPaths)) {
                        continue;
                    }

                    if (! array_key_exists($groupPrefix, $submittedData) || ! is_array($submittedData[$groupPrefix])) {
                        continue;
                    }

                    $oldChild = isset($oldData[$groupPrefix]) && is_array($oldData[$groupPrefix]) ? $oldData[$groupPrefix] : [];
                    $mergedChild = $oldChild;

                    $this->mergeEditableNodes(
                        nodes: $node->getChildren(),
                        oldData: $oldChild,
                        submittedData: $submittedData[$groupPrefix],
                        mergedData: $mergedChild,
                        rootValues: $rootValues,
                        authContext: $authContext,
                        extraProtectedPaths: $extraProtectedPaths,
                        prefix: $fullPath,
                        ancestorCannotSee: false,
                        ancestorCannotEdit: false,
                        preserveHiddenBlockRows: $preserveHiddenBlockRows,
                    );

                    $mergedData[$groupPrefix] = $mergedChild;

                    continue;
                }

                if ($cannotSee || $cannotEdit) {
                    continue;
                }

                $this->mergeEditableNodes(
                    nodes: $node->getChildren(),
                    oldData: $oldData,
                    submittedData: $submittedData,
                    mergedData: $mergedData,
                    rootValues: $rootValues,
                    authContext: $authContext,
                    extraProtectedPaths: $extraProtectedPaths,
                    prefix: $prefix,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: false,
                    preserveHiddenBlockRows: $preserveHiddenBlockRows,
                );

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $name = $node->getName();
            $fullPath = CapabilityAllowlistCollector::joinPath($prefix, $name);
            $isReadonly = method_exists($node, 'isReadonly') && $node->isReadonly();
            $isDisabled = method_exists($node, 'isDisabled') && $node->isDisabled();
            $excludedFromStore = $node instanceof PasswordInput
                || (method_exists($node, 'isExcludedFromSubmissionStore') && $node->isExcludedFromSubmissionStore() === true)
                || ! $node->shouldSave($rootValues);

            if ($cannotSee || $cannotEdit || $isReadonly || $isDisabled || $excludedFromStore || $this->isProtectedPath($fullPath, $extraProtectedPaths)) {
                continue;
            }

            if (array_key_exists($name, $submittedData)) {
                $mergedData[$name] = $submittedData[$name];
            }
        }
    }

    /**
     * Prune PasswordInput, explicitly excluded fields, and shouldSave(false) values before persistence (SEC-016).
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $rootValues
     * @param  array<string, mixed>  $targetValues
     */
    private function pruneExcludedValues(
        array $nodes,
        array $rootValues,
        array &$targetValues,
        ?string $prefix,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $rows = PathResolver::get($targetValues, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();

                foreach ($rows as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $rowType = $row[$typeKey] ?? null;
                    if (! is_string($rowType)) {
                        continue;
                    }

                    $block = $node->getBlock($rowType);
                    $rowData = $row[$dataKey] ?? null;
                    if ($block === null || ! is_array($rowData)) {
                        continue;
                    }

                    /** @var array<string, mixed> $rowData */
                    $this->pruneExcludedValues($block->getSchema(), $rootValues, $rowData, null);
                    $row[$dataKey] = $rowData;
                    $rows[$rowIndex] = $row;
                }

                PathResolver::set($targetValues, $containerPath, $rows);

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $rows = PathResolver::get($targetValues, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $repeaterChildren = [...$node->getChildren(), ...$node->getPivotSchema()];

                foreach ($rows as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $row */
                    $this->pruneExcludedValues($repeaterChildren, $rootValues, $row, null);
                    $rows[$rowIndex] = $row;
                }

                PathResolver::set($targetValues, $containerPath, $rows);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->pruneExcludedValues($node->getChildren(), $rootValues, $targetValues, $nextPrefix);

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            if ($path === '') {
                continue;
            }

            $excludedByFlag = method_exists($node, 'isExcludedFromSubmissionStore')
                && $node->isExcludedFromSubmissionStore() === true;

            if (
                $node instanceof PasswordInput
                || $excludedByFlag
                || ! $node->shouldSave($rootValues)
            ) {
                if (str_contains($path, '*')) {
                    $targetValues = PathResolver::forgetAtPaths($targetValues, [$path]);
                } else {
                    PathResolver::forget($targetValues, $path);
                }
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<int|string, mixed>  $oldData
     * @param  array<int|string, mixed>  $submittedData
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $extraProtectedPaths
     */
    private function verifySubmittedUploadOwnership(
        array $nodes,
        array $oldData,
        array $submittedData,
        array $authContext,
        array $extraProtectedPaths,
        string $formId,
        string $ownerKey,
        ?string $tenantId,
        ?string $prefix,
        ?string $trackingPrefix,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
    ): void {
        foreach ($nodes as $node) {
            $cannotSee = $ancestorCannotSee || ! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext);
            $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);

            if ($node instanceof BlockBuilder) {
                $name = $node->getName();
                $fullPath = CapabilityAllowlistCollector::joinPath($prefix, $name);
                $nextTracking = CapabilityAllowlistCollector::joinPath($trackingPrefix, $name);
                if ($cannotSee || $cannotEdit || $this->isProtectedPath($fullPath, $extraProtectedPaths)) {
                    continue;
                }
                if (! isset($submittedData[$name]) || ! is_array($submittedData[$name])) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                $oldRows = isset($oldData[$name]) && is_array($oldData[$name]) ? $oldData[$name] : [];

                foreach ($submittedData[$name] as $idx => $subRow) {
                    if (! is_array($subRow)) {
                        continue;
                    }
                    $blockType = isset($subRow[$typeKey]) && is_string($subRow[$typeKey]) ? $subRow[$typeKey] : null;
                    if ($blockType === null) {
                        continue;
                    }
                    $block = $node->getBlock($blockType);
                    if ($block === null || ! $block->canBeSeen($authContext)) {
                        continue;
                    }
                    $oldRow = isset($oldRows[$idx]) && is_array($oldRows[$idx]) && ($oldRows[$idx][$typeKey] ?? null) === $blockType
                        ? $oldRows[$idx]
                        : [];
                    $oldBlockData = isset($oldRow[$dataKey]) && is_array($oldRow[$dataKey]) ? $oldRow[$dataKey] : [];
                    $subBlockData = isset($subRow[$dataKey]) && is_array($subRow[$dataKey]) ? $subRow[$dataKey] : [];

                    $this->verifySubmittedUploadOwnership(
                        nodes: $block->getSchema(),
                        oldData: $oldBlockData,
                        submittedData: $subBlockData,
                        authContext: $authContext,
                        extraProtectedPaths: $extraProtectedPaths,
                        formId: $formId,
                        ownerKey: $ownerKey,
                        tenantId: $tenantId,
                        prefix: "{$fullPath}.*.{$dataKey}",
                        trackingPrefix: "{$nextTracking}.{$blockType}.{$dataKey}",
                        ancestorCannotSee: false,
                        ancestorCannotEdit: false,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $name = $node->getName();
                $fullPath = CapabilityAllowlistCollector::joinPath($prefix, $name);
                $nextTracking = CapabilityAllowlistCollector::joinPath($trackingPrefix, $name);
                if ($cannotSee || $cannotEdit || $this->isProtectedPath($fullPath, $extraProtectedPaths)) {
                    continue;
                }
                if (! isset($submittedData[$name]) || ! is_array($submittedData[$name])) {
                    continue;
                }

                $oldRows = isset($oldData[$name]) && is_array($oldData[$name]) ? $oldData[$name] : [];
                $rowSchema = [...$node->getChildren(), ...$node->getPivotSchema()];

                foreach ($submittedData[$name] as $idx => $subRow) {
                    if (! is_array($subRow)) {
                        continue;
                    }
                    $oldRow = isset($oldRows[$idx]) && is_array($oldRows[$idx]) ? $oldRows[$idx] : [];

                    $this->verifySubmittedUploadOwnership(
                        nodes: $rowSchema,
                        oldData: $oldRow,
                        submittedData: $subRow,
                        authContext: $authContext,
                        extraProtectedPaths: $extraProtectedPaths,
                        formId: $formId,
                        ownerKey: $ownerKey,
                        tenantId: $tenantId,
                        prefix: "{$fullPath}.*",
                        trackingPrefix: $nextTracking,
                        ancestorCannotSee: false,
                        ancestorCannotEdit: false,
                    );
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                if ($groupPrefix !== null && $groupPrefix !== '') {
                    $fullPath = CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix);
                    $nextTracking = CapabilityAllowlistCollector::joinPath($trackingPrefix, $groupPrefix);
                    if ($cannotSee || $cannotEdit || $this->isProtectedPath($fullPath, $extraProtectedPaths)) {
                        continue;
                    }
                    if (! isset($submittedData[$groupPrefix]) || ! is_array($submittedData[$groupPrefix])) {
                        continue;
                    }
                    $oldChild = isset($oldData[$groupPrefix]) && is_array($oldData[$groupPrefix]) ? $oldData[$groupPrefix] : [];

                    $this->verifySubmittedUploadOwnership(
                        nodes: $node->getChildren(),
                        oldData: $oldChild,
                        submittedData: $submittedData[$groupPrefix],
                        authContext: $authContext,
                        extraProtectedPaths: $extraProtectedPaths,
                        formId: $formId,
                        ownerKey: $ownerKey,
                        tenantId: $tenantId,
                        prefix: $fullPath,
                        trackingPrefix: $nextTracking,
                        ancestorCannotSee: false,
                        ancestorCannotEdit: false,
                    );

                    continue;
                }

                if ($cannotSee || $cannotEdit) {
                    continue;
                }

                $this->verifySubmittedUploadOwnership(
                    nodes: $node->getChildren(),
                    oldData: $oldData,
                    submittedData: $submittedData,
                    authContext: $authContext,
                    extraProtectedPaths: $extraProtectedPaths,
                    formId: $formId,
                    ownerKey: $ownerKey,
                    tenantId: $tenantId,
                    prefix: $prefix,
                    trackingPrefix: $trackingPrefix,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: false,
                );

                continue;
            }

            if (! $node instanceof FileUpload) {
                continue;
            }

            $name = $node->getName();
            $fullPath = CapabilityAllowlistCollector::joinPath($prefix, $name);
            $fieldTracking = CapabilityAllowlistCollector::joinPath($trackingPrefix, $name);
            if ($cannotSee || $cannotEdit || $node->isReadonly() || $node->isDisabled() || $this->isProtectedPath($fullPath, $extraProtectedPaths)) {
                continue;
            }

            if (! array_key_exists($name, $submittedData)) {
                continue;
            }

            $tokensToVerify = [];
            $this->collectStrictSubmittedUploadTokens(
                value: $submittedData[$name],
                existingValue: $oldData[$name] ?? null,
                multiple: $node->isMultiple(),
                fieldPath: $fullPath,
                tokens: $tokensToVerify,
            );
            $tokensToVerify = array_values(array_unique($tokensToVerify));

            if ($tokensToVerify === []) {
                continue;
            }

            $tempUploads = $this->container->bound(TempUploadStore::class)
                ? $this->container->make(TempUploadStore::class)
                : new TempUploadStore($this->container);

            foreach ($tokensToVerify as $token) {
                try {
                    $meta = $tempUploads->find($token, $ownerKey, $formId, $tenantId);
                } catch (InvalidUploadTokenException) {
                    throw new FormBuilderException(
                        'The uploaded file token is invalid or does not belong to this session.',
                        FormErrorCode::ValidationFailed->value,
                        422,
                        details: ['errors' => [$fullPath => ['The uploaded file token is invalid or expired.']]],
                    );
                }

                $storedField = is_string($meta['fieldPath'] ?? null) ? $meta['fieldPath'] : '';
                if ($storedField === '' || (! hash_equals($fieldTracking, $storedField) && ! hash_equals($fullPath, $storedField))) {
                    throw new FormBuilderException(
                        'The uploaded file does not match this field.',
                        FormErrorCode::ValidationFailed->value,
                        422,
                        details: ['errors' => [$fullPath => ['The uploaded file does not match this field.']]],
                    );
                }
            }
        }
    }

    /**
     * Strictly allowlist every non-null/non-empty value for a FileUpload/ImageUpload field (SEC-014):
     * only verified `tmp_<uuid>` strings (or `['token' => 'tmp_<uuid>']` without `disk`/`path` keys)
     * or exact verbatim matches against `$existingValue` are permitted.
     *
     * @param  list<string>  $tokens
     */
    private function collectStrictSubmittedUploadTokens(
        mixed $value,
        mixed $existingValue,
        bool $multiple,
        string $fieldPath,
        array &$tokens,
    ): void {
        if ($value === null || $value === '' || $value === []) {
            return;
        }

        if ($this->uploadValuesMatchVerbatim($value, $existingValue)) {
            return;
        }

        $existingEntries = $multiple && is_array($existingValue) && array_is_list($existingValue)
            ? $existingValue
            : [];

        if ($multiple && is_array($value) && array_is_list($value)) {
            foreach ($value as $entry) {
                if ($entry === null || $entry === '' || $entry === []) {
                    continue;
                }

                if ($this->matchesAnyUploadEntryVerbatim($entry, $existingEntries)) {
                    continue;
                }

                $tokens[] = $this->extractStrictUploadTokenOrFail($entry, $fieldPath);
            }

            return;
        }

        if ($this->matchesAnyUploadEntryVerbatim($value, $existingEntries)) {
            return;
        }

        $tokens[] = $this->extractStrictUploadTokenOrFail($value, $fieldPath);
    }

    private function extractStrictUploadTokenOrFail(mixed $entry, string $fieldPath): string
    {
        if (is_string($entry)) {
            if (preg_match('/\Atmp_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $entry) === 1) {
                return $entry;
            }

            throw $this->invalidUploadReferenceException($fieldPath);
        }

        if (is_array($entry) && ! array_is_list($entry)) {
            foreach (array_keys($entry) as $key) {
                $normalizedKey = strtolower((string) $key);
                if (in_array($normalizedKey, ['disk', 'path', 'storedpath', 'stored_path'], true)) {
                    throw $this->invalidUploadReferenceException($fieldPath);
                }
            }

            $token = $entry['token'] ?? null;
            if (is_string($token) && preg_match('/\Atmp_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $token) === 1) {
                return $token;
            }
        }

        throw $this->invalidUploadReferenceException($fieldPath);
    }

    /**
     * @param  list<mixed>  $existingEntries
     */
    private function matchesAnyUploadEntryVerbatim(mixed $candidate, array $existingEntries): bool
    {
        foreach ($existingEntries as $existing) {
            if ($this->uploadValuesMatchVerbatim($candidate, $existing)) {
                return true;
            }
        }

        return false;
    }

    private function uploadValuesMatchVerbatim(mixed $candidate, mixed $existing): bool
    {
        if (! is_array($candidate) || ! is_array($existing)) {
            return $candidate === $existing;
        }

        if (count($candidate) !== count($existing)) {
            return false;
        }

        foreach ($candidate as $key => $value) {
            if (! array_key_exists($key, $existing)) {
                return false;
            }

            if (! $this->uploadValuesMatchVerbatim($value, $existing[$key])) {
                return false;
            }
        }

        return true;
    }

    private function invalidUploadReferenceException(string $fieldPath): FormBuilderException
    {
        return new FormBuilderException(
            'Only verified temporary upload tokens or unchanged existing files may be submitted.',
            FormErrorCode::ValidationFailed->value,
            422,
            details: ['errors' => [$fieldPath => ['Invalid file reference submitted.']]],
        );
    }

    /**
     * @param  list<string>  $protectedPaths
     */
    private function isProtectedPath(string $path, array $protectedPaths): bool
    {
        if ($path === '' || $protectedPaths === []) {
            return false;
        }

        $normalized = preg_replace('/\.\d+(?=\.|\z)/', '.*', $path) ?? $path;
        $stripped = preg_replace('/\.\*(?=\.|\z)/', '', $normalized) ?? $normalized;

        foreach ($protectedPaths as $protected) {
            if ($protected === $path || $protected === $normalized || $protected === $stripped) {
                return true;
            }
        }

        return false;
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
        string $table,
        bool $hasSubmissionId,
        bool $hasSchemaHash,
    ): void {
        $connection = $submission->getConnection();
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
        if ($hasSchemaHash) {
            $row['schema_hash'] = $submission->schema_hash;
        }

        $connection->table($table)->insert($row);
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     */
    private function invokeHandleEdit(AbstractForm $form, FormSubmission $submission, array $changes): void
    {
        $rawPayload = $submission->getAttribute('payload');
        /** @var array<string, mixed> $values */
        $values = is_array($rawPayload) ? $rawPayload : [];
        $form->handleEdit($values, $submission, $changes);
    }

    private function resolveEnvelopesTable(): string
    {
        $fallback = $this->readStringConfig('form-builder.signing.envelopes_table', 'form_signing_envelopes');

        return $this->readStringConfig('form-builder.signing.tables.envelopes', $fallback);
    }

    private function hasActiveSigningEnvelope(
        FormSubmission $submission,
        ?string $table = null,
        ?bool $tableExists = null,
    ): bool {
        $resolvedTable = $table ?? $this->resolveEnvelopesTable();
        $exists = $tableExists ?? Schema::connection($submission->getConnectionName())->hasTable($resolvedTable);
        if (! $exists) {
            return false;
        }

        return DB::connection($submission->getConnectionName())
            ->table($resolvedTable)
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

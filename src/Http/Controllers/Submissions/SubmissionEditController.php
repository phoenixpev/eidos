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
                    throw OptimisticLockException::forVersionMismatch($locked);
                }

                $rawOld = $locked->getAttribute('payload');
                /** @var array<string, mixed> $oldPayload */
                $oldPayload = is_array($rawOld) ? $rawOld : [];

                // Verify temp upload ownership for any newly submitted FileUpload tokens.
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
                $this->mergeEditableNodes(
                    nodes: $nodes,
                    oldData: $oldPayload,
                    submittedData: $expandedSubmitted,
                    mergedData: $candidatePayload,
                    authContext: $authContext,
                    extraProtectedPaths: $extraProtectedPaths,
                    prefix: null,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: false,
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
                $this->mergeEditableNodes(
                    nodes: $nodes,
                    oldData: $oldPayload,
                    submittedData: $validation['data'],
                    mergedData: $mergedPayload,
                    authContext: $authContext,
                    extraProtectedPaths: $extraProtectedPaths,
                    prefix: null,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: false,
                );

                $normalizedMergedPayload = $this->narrowStringKeyedArray($mergedPayload);

                $changes = StateDiffer::diff($oldPayload, $normalizedMergedPayload, $redactedPaths);

                if ($this->readBoolConfig('form-builder.submissions.edit.revisions', true)) {
                    $this->writeRevisionSnapshot($locked, $oldPayload, $changes, $context, $authContext['user'] instanceof Authenticatable ? $authContext['user'] : null, $now);
                }

                $indexResult = $this->indexer->buildIndex($nodes, $normalizedMergedPayload);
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
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $extraProtectedPaths
     */
    private function mergeEditableNodes(
        array $nodes,
        array $oldData,
        array $submittedData,
        array &$mergedData,
        array $authContext,
        array $extraProtectedPaths,
        ?string $prefix,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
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
                        }

                        continue;
                    }

                    $oldBlockData = isset($oldRow[$dataKey]) && is_array($oldRow[$dataKey]) && ($oldRow[$typeKey] ?? null) === $blockType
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
                        authContext: $authContext,
                        extraProtectedPaths: $extraProtectedPaths,
                        prefix: "{$fullPath}.{$blockType}.{$dataKey}",
                        ancestorCannotSee: false,
                        ancestorCannotEdit: false,
                    );

                    $rowOut = $oldRow;
                    $rowOut[$typeKey] = $blockType;
                    $rowOut[$dataKey] = $mergedBlockData;
                    $newRows[] = $rowOut;
                }

                // Preserve any hidden block rows that existed in the stored submission.
                foreach ($oldRows as $idx => $oldRow) {
                    if (! is_array($oldRow) || array_key_exists($idx, $submittedData[$name])) {
                        continue;
                    }
                    $oldBlockType = isset($oldRow[$typeKey]) && is_string($oldRow[$typeKey]) ? $oldRow[$typeKey] : null;
                    if ($oldBlockType === null) {
                        continue;
                    }
                    $block = $node->getBlock($oldBlockType);
                    if ($block !== null && ! $block->canBeSeen($authContext)) {
                        $newRows[] = $oldRow;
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
                        authContext: $authContext,
                        extraProtectedPaths: $extraProtectedPaths,
                        prefix: "{$fullPath}.*",
                        ancestorCannotSee: false,
                        ancestorCannotEdit: false,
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
                        authContext: $authContext,
                        extraProtectedPaths: $extraProtectedPaths,
                        prefix: $fullPath,
                        ancestorCannotSee: false,
                        ancestorCannotEdit: false,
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
                    authContext: $authContext,
                    extraProtectedPaths: $extraProtectedPaths,
                    prefix: $prefix,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: false,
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

            if ($cannotSee || $cannotEdit || $isReadonly || $isDisabled || $this->isProtectedPath($fullPath, $extraProtectedPaths)) {
                continue;
            }

            if (array_key_exists($name, $submittedData)) {
                $mergedData[$name] = $submittedData[$name];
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

            $newTokens = [];
            $existingTokens = [];
            $this->extractTempUploadTokens($submittedData[$name], $newTokens);
            $this->extractTempUploadTokens($oldData[$name] ?? null, $existingTokens);
            $existingLookup = array_fill_keys($existingTokens, true);

            $tokensToVerify = array_values(array_filter(
                array_unique($newTokens),
                static fn (string $token): bool => ! isset($existingLookup[$token]),
            ));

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
                if ($storedField !== '' && $storedField !== $fieldTracking && $storedField !== $fullPath) {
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
     * @param  list<string>  $tokens
     */
    private function extractTempUploadTokens(mixed $value, array &$tokens): void
    {
        if (is_string($value)) {
            if (preg_match('/\Atmp_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value) === 1) {
                $tokens[] = $value;
            }

            return;
        }

        if (is_array($value)) {
            if (isset($value['token']) && is_string($value['token'])) {
                $this->extractTempUploadTokens($value['token'], $tokens);
            }

            foreach ($value as $entry) {
                if (is_string($entry) || is_array($entry)) {
                    $this->extractTempUploadTokens($entry, $tokens);
                }
            }
        }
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
        $rawPayload = $submission->getAttribute('payload');
        /** @var array<string, mixed> $values */
        $values = is_array($rawPayload) ? $rawPayload : [];
        $form->handleEdit($values, $submission, $changes);
    }

    private function hasActiveSigningEnvelope(FormSubmission $submission): bool
    {
        $fallback = $this->readStringConfig('form-builder.signing.envelopes_table', 'form_signing_envelopes');
        $table = $this->readStringConfig('form-builder.signing.tables.envelopes', $fallback);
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

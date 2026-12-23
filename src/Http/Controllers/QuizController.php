<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Exceptions\QuizAttemptException;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\RankingField;
use Eidos\Forms\Fields\TreeSelect;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\QuestionPool;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Quiz\Models\FormQuizAttempt;
use Eidos\Forms\Quiz\QuestionKey;
use Eidos\Forms\Quiz\QuestionPoolDrawer;
use Eidos\Forms\Quiz\QuizConfig;
use Eidos\Forms\Quiz\QuizFeedback;
use Eidos\Forms\Quiz\QuizGrader;
use Eidos\Forms\Quiz\QuizOutcome;
use Eidos\Forms\Quiz\QuizQuestionResult;
use Eidos\Forms\Quiz\QuizResult;
use Eidos\Forms\Quiz\QuizResultView;
use Eidos\Forms\Quiz\QuizService;
use Eidos\Forms\Randomization\RandomizationConfig;
use Eidos\Forms\Randomization\RandomizerService;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\SchemaHasher;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class QuizController
{
    public function __construct(
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
        private readonly QuizService $quizService,
        private readonly QuizGrader $quizGrader,
        private readonly QuestionPoolDrawer $poolDrawer,
        private readonly RandomizerService $randomizer,
        private readonly Gate $gate,
        private readonly TenantContext $tenantContext,
    ) {}

    public function storeAttempt(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        $quizConfig = $this->resolveQuizConfig($form);
        if ($quizConfig === null) {
            return $this->errorResponse(
                FormErrorCode::ValidationFailed->value,
                'Quiz mode is not enabled for this form.',
                422,
            );
        }

        $tenantId = TenantContext::normalize($context->tenantId);
        $user = $request->user();
        $userMorph = $user instanceof Model ? $user->getMorphClass() : ($user instanceof Authenticatable ? $user::class : null);
        $userId = $user instanceof Authenticatable ? $user->getAuthIdentifier() : null;
        $normalizedUserId = is_int($userId) || is_string($userId) ? $userId : null;
        $verifiedEmail = $this->extractVerifiedEmail($context);

        try {
            $respondentKey = $this->quizService->resolveRespondentKey(
                scope: $quizConfig->attemptScope,
                ownerKey: $context->ownerKey,
                userMorph: $userMorph,
                userId: $normalizedUserId,
                verifiedEmail: $verifiedEmail,
            );
        } catch (QuizAttemptException $exception) {
            return $this->quizExceptionResponse($exception);
        }

        $seed = $this->resolveInitialSeed($form, $context, $userMorph, $normalizedUserId);
        $authContext = $this->buildAuthContext($request, $form, $context);
        $schemaNodes = $form->resolvedSchema();
        $drawnQuestions = $this->collectDrawnQuestionPaths($schemaNodes, $authContext, $seed);
        $schemaHash = $context->schemaHash !== null && $context->schemaHash !== ''
            ? $context->schemaHash
            : $this->computeSchemaHash($schemaNodes, $authContext);

        try {
            $attempt = $this->quizService->startOrResumeAttempt(
                config: $quizConfig,
                formKey: $context->formId,
                formClass: $context->formClass,
                formVersion: $context->version,
                schemaHash: $schemaHash,
                respondentKey: $respondentKey,
                drawnQuestions: $drawnQuestions,
                tenantId: $tenantId,
                respondentType: $userMorph,
                respondentId: $normalizedUserId,
                seed: $seed,
            );
        } catch (QuizAttemptException $exception) {
            return $this->quizExceptionResponse($exception);
        }

        $updatedPayload = new ContextTokenPayload(
            v: $context->v,
            purpose: $context->purpose,
            formClass: $context->formClass,
            formId: $context->formId,
            version: $context->version,
            subjectType: $context->subjectType,
            subjectId: $context->subjectId,
            tenantId: $context->tenantId,
            ownerKey: $context->ownerKey,
            idempotencyKey: $context->idempotencyKey,
            optimisticLockHash: $context->optimisticLockHash,
            allowedProviders: $context->allowedProviders,
            allowedUploads: $context->allowedUploads,
            issuedAt: $context->issuedAt,
            expiresAt: $context->expiresAt,
            meta: $context->meta,
            allowedLookups: $context->allowedLookups,
            allowedCreateForms: $context->allowedCreateForms,
            tokenId: $context->tokenId,
            schemaHash: $context->schemaHash,
            tz: $context->tz,
            submissionId: $context->submissionId,
            editGrant: $context->editGrant,
            offlineUntil: $context->offlineUntil,
            offlineMulti: $context->offlineMulti,
            authHash: $context->authHash,
            invitationId: $context->invitationId,
            locked: $context->locked,
            seed: (string) $attempt->seed,
            attemptId: $attempt->id,
            vars: $context->vars,
            varsHash: $context->varsHash,
        );

        $newToken = ContextSigner::issue($updatedPayload);
        $request->attributes->set(VerifyFormContextToken::CONTEXT_ATTRIBUTE, $updatedPayload);
        $inertiaProps = $form->toInertiaProps($request);
        $schema = $inertiaProps['schema'] ?? $inertiaProps;

        return $this->withServerTime(new JsonResponse([
            'attemptId' => $attempt->id,
            'attemptNumber' => $attempt->attempt_number,
            'contextToken' => $newToken,
            'schema' => $schema,
        ], 201));
    }

    public function check(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        $quizConfig = $this->resolveQuizConfig($form);
        if ($quizConfig === null) {
            return $this->errorResponse(
                FormErrorCode::ValidationFailed->value,
                'Quiz mode is not enabled for this form.',
                422,
            );
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'question' => ['required', 'string', 'max:191'],
            'answer' => ['present'],
            'state' => ['nullable', 'array'],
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
        $questionPath = is_string($validated['question'] ?? null) ? trim($validated['question']) : '';
        $answer = $validated['answer'] ?? null;
        /** @var array<string, mixed> $state */
        $state = isset($validated['state']) && is_array($validated['state']) ? $validated['state'] : [];
        if (! array_key_exists($questionPath, $state)) {
            $state[$questionPath] = $answer;
        }

        $tenantId = TenantContext::normalize($context->tenantId);
        $attempt = $this->resolveAttemptForCheck($request, $context, $quizConfig, $tenantId);
        if ($attempt === null) {
            return $this->errorResponse(
                FormErrorCode::RecordNotFound->value,
                'No active quiz attempt was found.',
                404,
            );
        }

        $authContext = $this->buildAuthContext($request, $form, $context);
        $fields = $this->collectQuestionEntries($form->resolvedSchema(), $authContext, requireEditable: true);
        $entry = $fields[$questionPath] ?? null;

        if ($entry === null) {
            return $this->errorResponse(
                FormErrorCode::ValidationFailed->value,
                'The specified question is not available for checking.',
                422,
            );
        }

        $externalKeys = $this->quizService->resolveExternalKeys(
            config: $quizConfig,
            formKey: $context->formId,
            attempt: $attempt,
            tenantId: $tenantId,
            context: $authContext,
        );
        $questionKey = $externalKeys[$questionPath] ?? $this->extractQuestionKey($entry['field']);

        if ($questionKey === null || $questionKey->ungraded) {
            return $this->errorResponse(
                FormErrorCode::ValidationFailed->value,
                'The specified question is not graded.',
                422,
            );
        }

        $kind = $this->resolveQuestionKind($entry['field']);
        $correctAnswerLabels = $this->resolveOptionLabels($entry['field'], $questionKey->correct);

        try {
            $result = $this->quizService->checkAnswer(
                attempt: $attempt,
                config: $quizConfig,
                questionPath: $questionPath,
                answer: $answer,
                key: $questionKey,
                state: $state,
                kind: $kind,
                correctAnswerLabels: $correctAnswerLabels,
            );
        } catch (QuizAttemptException $exception) {
            return $this->quizExceptionResponse($exception);
        }

        return $this->withServerTime(new JsonResponse($result, 200));
    }

    public function result(Request $request, string $formKey, string $attemptId): JsonResponse
    {
        try {
            $resolvedTenant = $this->tenantContext->resolve($request);
        } catch (InvalidTenantContextException) {
            return $this->errorResponse(
                FormErrorCode::InvalidTenantContext->value,
                'Invalid tenant context.',
                403,
            );
        }

        $normalizedTenant = TenantContext::normalize($resolvedTenant);
        $query = FormQuizAttempt::query()
            ->whereKey($attemptId)
            ->where('form_key', $formKey);

        if ($normalizedTenant !== null) {
            $query->where('tenant_id', $normalizedTenant);
        } else {
            $query->whereNull('tenant_id');
        }

        $attempt = $query->first();
        if ($attempt === null) {
            return $this->errorResponse(
                FormErrorCode::RecordNotFound->value,
                'Quiz attempt not found.',
                404,
            );
        }

        if (! $this->isAuthorizedToViewResult($request, $formKey, $resolvedTenant, $attempt)) {
            return $this->errorResponse(
                FormErrorCode::Forbidden->value,
                'You are not authorized to view this quiz result.',
                403,
            );
        }

        // Never leak answer keys, explanations, feedback, or partial grades for unsubmitted attempts.
        if (! in_array($attempt->status, ['submitted', 'graded', 'expired'], true)) {
            return $this->errorResponse(
                FormErrorCode::InvalidState->value,
                'This quiz attempt has not been submitted yet.',
                409,
            );
        }

        $quizResult = $this->buildStoredQuizResult($request, $attempt);

        return $this->withServerTime(new JsonResponse($quizResult->toArray(), 200));
    }

    /**
     * Authenticate result reads via X-Form-Context-Token owner, valid signed URL, or Gate ability.
     */
    private function isAuthorizedToViewResult(
        Request $request,
        string $formKey,
        int|string|null $expectedTenantId,
        FormQuizAttempt $attempt,
    ): bool {
        $headerToken = $request->header('X-Form-Context-Token');
        if (is_string($headerToken) && trim($headerToken) !== '') {
            try {
                $context = ContextSigner::verify(
                    token: trim($headerToken),
                    request: $request,
                    expectedFormKey: $formKey,
                    expectedTenantId: $expectedTenantId,
                );
            } catch (InvalidContextTokenException) {
                return false;
            }

            if ($context->attemptId !== null && hash_equals($context->attemptId, $attempt->id)) {
                return true;
            }

            if (hash_equals($attempt->respondent_key, $context->ownerKey)) {
                return true;
            }

            $verifiedEmail = $this->extractVerifiedEmail($context);
            if ($verifiedEmail !== null) {
                $emailKey = 'email:'.hash('sha256', mb_strtolower(trim($verifiedEmail), 'UTF-8'));
                if (hash_equals($attempt->respondent_key, $emailKey)) {
                    return true;
                }
            }
        } elseif ($request->hasValidSignature()) {
            return true;
        }

        $user = $request->user();
        if ($user instanceof Authenticatable) {
            if ($this->gate->forUser($user)->allows('form-builder.viewQuizResults', $attempt)) {
                return true;
            }

            if (is_string($headerToken) && trim($headerToken) !== '' && $this->matchesAuthenticatedUser($attempt, $user)) {
                return true;
            }
        }

        return false;
    }

    private function matchesAuthenticatedUser(FormQuizAttempt $attempt, Authenticatable $user): bool
    {
        $userId = $user->getAuthIdentifier();
        if (! is_int($userId) && ! is_string($userId)) {
            return false;
        }

        $userMorph = $user instanceof Model ? $user->getMorphClass() : $user::class;

        return $attempt->respondent_type === $userMorph
            && $attempt->respondent_id === (string) $userId;
    }

    private function buildStoredQuizResult(Request $request, FormQuizAttempt $attempt): QuizResult
    {
        $form = $this->resolveFormByClass($attempt->form_class);
        $quizConfig = $form !== null ? $this->resolveQuizConfig($form) : null;

        $attemptsRemaining = $quizConfig !== null
            ? $this->quizService->attemptsRemaining($attempt, $quizConfig)
            : null;

        $revealed = $quizConfig !== null && $this->quizGrader->shouldReveal(
            config: $quizConfig,
            isCheck: false,
            isSubmitted: true,
            passed: $attempt->passed,
            attemptsRemaining: $attemptsRemaining,
        );

        $showPoints = $quizConfig !== null ? $quizConfig->showPoints : true;
        $view = $quizConfig !== null ? $quizConfig->resultView : QuizResultView::ScoreOnly;

        $authContext = [
            'user' => $request->user(),
            'record' => $form?->getRecord(),
            'form' => $form,
            'request' => $request,
            'tenantId' => $attempt->tenant_id,
        ];

        $fieldEntries = $form !== null
            ? $this->collectQuestionEntries($form->resolvedSchema(), $authContext, requireEditable: false)
            : [];

        $externalKeys = $quizConfig !== null
            ? $this->quizService->resolveExternalKeys(
                config: $quizConfig,
                formKey: $attempt->form_key,
                attempt: $attempt,
                tenantId: $attempt->tenant_id,
                context: $authContext,
            )
            : [];

        $storedResults = $attempt->question_results ?? [];
        /** @var array<string, array{name: string, label: string, raw: float, max: float}> $sectionTotals */
        $sectionTotals = [];
        /** @var list<QuizQuestionResult> $questions */
        $questions = [];

        foreach ($storedResults as $path => $summary) {
            $awarded = $summary['awarded'];
            $max = $summary['max'];
            $outcome = QuizOutcome::tryFrom($summary['outcome']) ?? QuizOutcome::Unanswered;

            $entry = $fieldEntries[$path] ?? null;
            $label = $entry !== null ? $entry['label'] : $path;
            $key = $externalKeys[$path] ?? ($entry !== null ? $this->extractQuestionKey($entry['field']) : null);

            if ($entry !== null && $entry['section'] !== null && $entry['section'] !== '') {
                $sectionName = $entry['section'];
                if (! isset($sectionTotals[$sectionName])) {
                    $sectionTotals[$sectionName] = [
                        'name' => $sectionName,
                        'label' => $entry['sectionLabel'] ?? $sectionName,
                        'raw' => 0.0,
                        'max' => 0.0,
                    ];
                }
                $sectionTotals[$sectionName]['raw'] = round($sectionTotals[$sectionName]['raw'] + $awarded, 2);
                $sectionTotals[$sectionName]['max'] = round($sectionTotals[$sectionName]['max'] + $max, 2);
            }

            $feedback = ($quizConfig !== null && $quizConfig->feedback !== QuizFeedback::None && $key !== null)
                ? $key->feedbackFor($outcome)
                : null;
            $correctLabels = ($revealed && $entry !== null && $key !== null)
                ? $this->resolveOptionLabels($entry['field'], $key->correct)
                : null;

            $questions[] = new QuizQuestionResult(
                question: $path,
                label: $label,
                outcome: $outcome,
                awarded: $awarded,
                max: $max,
                yourAnswerLabels: [],
                feedback: $feedback,
                explanation: $revealed ? $key?->explanation : null,
                hasCorrectAnswer: $revealed && $key !== null && $key->correct !== null,
                correctAnswer: $revealed ? $key?->correct : null,
                correctAnswerLabels: $correctLabels,
            );
        }

        $retryAvailableAt = null;
        if ($quizConfig !== null && $quizConfig->retryAfter !== null && ($attemptsRemaining === null || $attemptsRemaining > 0)) {
            $finishedAt = $attempt->submitted_at ?? $attempt->graded_at ?? $attempt->updated_at;
            if ($finishedAt !== null) {
                $retryAvailableAt = $finishedAt->utc()->add($quizConfig->retryAfter)->toIso8601String();
            }
        }

        return new QuizResult(
            attemptId: $attempt->id,
            attemptNumber: $attempt->attempt_number,
            attemptsRemaining: $attemptsRemaining,
            retryAvailableAt: $retryAvailableAt,
            scoreRaw: $attempt->score_raw ?? 0.0,
            scoreMax: $attempt->score_max ?? 0.0,
            scorePercent: $attempt->score_percent ?? 0.0,
            passMark: $quizConfig?->passMark,
            passed: $attempt->passed,
            revealed: $revealed,
            view: $view,
            sections: array_values($sectionTotals),
            questions: $questions,
            showPoints: $showPoints,
        );
    }

    private function resolveAttemptForCheck(
        Request $request,
        ContextTokenPayload $context,
        QuizConfig $quizConfig,
        ?string $tenantId,
    ): ?FormQuizAttempt {
        if ($context->attemptId !== null && $context->attemptId !== '') {
            $query = FormQuizAttempt::query()
                ->whereKey($context->attemptId)
                ->where('form_key', $context->formId);

            if ($tenantId !== null) {
                $query->where('tenant_id', $tenantId);
            } else {
                $query->whereNull('tenant_id');
            }

            return $query->first();
        }

        $user = $request->user();
        $userMorph = $user instanceof Model ? $user->getMorphClass() : ($user instanceof Authenticatable ? $user::class : null);
        $userId = $user instanceof Authenticatable ? $user->getAuthIdentifier() : null;
        $normalizedUserId = is_int($userId) || is_string($userId) ? $userId : null;

        try {
            $respondentKey = $this->quizService->resolveRespondentKey(
                scope: $quizConfig->attemptScope,
                ownerKey: $context->ownerKey,
                userMorph: $userMorph,
                userId: $normalizedUserId,
                verifiedEmail: $this->extractVerifiedEmail($context),
            );
        } catch (QuizAttemptException) {
            return null;
        }

        $query = FormQuizAttempt::query()
            ->where('form_key', $context->formId)
            ->where('respondent_key', $respondentKey)
            ->orderByDesc('attempt_number');

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        } else {
            $query->whereNull('tenant_id');
        }

        return $query->first();
    }

    private function resolveInitialSeed(
        AbstractForm $form,
        ContextTokenPayload $context,
        ?string $userMorph,
        string|int|null $userId,
    ): int {
        if ($context->seed !== null && is_numeric($context->seed) && (int) $context->seed >= 0) {
            return (int) $context->seed;
        }

        $randomizationConfig = $this->resolveRandomizationConfig($form);
        if ($randomizationConfig !== null) {
            $appKey = config('app.key');
            $seed = $this->randomizer->resolveSeed(
                config: $randomizationConfig,
                formKey: $context->formId,
                userMorph: $userMorph,
                userId: $userId,
                appKey: is_string($appKey) ? $appKey : null,
            );
            if ($seed !== null) {
                return $seed;
            }
        }

        return random_int(1, 4_294_967_295);
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return list<string>
     */
    private function collectDrawnQuestionPaths(array $nodes, array $authContext, int $seed): array
    {
        /** @var list<string> $paths */
        $paths = [];
        $this->walkDrawnPaths($nodes, $authContext, $seed, null, $paths);

        return array_values(array_unique($paths));
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $paths
     */
    private function walkDrawnPaths(array $nodes, array $authContext, int $seed, ?string $prefix, array &$paths): void
    {
        foreach ($nodes as $node) {
            if (! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext)) {
                continue;
            }

            if ($node instanceof QuestionPool) {
                $drawn = $this->poolDrawer->draw($node, $seed);
                $this->walkDrawnPaths($drawn, $authContext, $seed, $prefix, $paths);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->walkDrawnPaths($node->getChildren(), $authContext, $seed, $nextPrefix, $paths);

                continue;
            }

            if ($node instanceof FieldContract) {
                $trackingPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($trackingPath !== '') {
                    $paths[] = $trackingPath;
                }
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return array<string, array{field: FieldContract, label: string, section: string|null, sectionLabel: string|null}>
     */
    private function collectQuestionEntries(array $nodes, array $authContext, bool $requireEditable): array
    {
        /** @var array<string, array{field: FieldContract, label: string, section: string|null, sectionLabel: string|null}> $entries */
        $entries = [];
        $this->walkQuestionEntries($nodes, $authContext, null, null, null, false, false, $requireEditable, $entries);

        return $entries;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, array{field: FieldContract, label: string, section: string|null, sectionLabel: string|null}>  $entries
     */
    private function walkQuestionEntries(
        array $nodes,
        array $authContext,
        ?string $prefix,
        ?string $section,
        ?string $sectionLabel,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        bool $requireEditable,
        array &$entries,
    ): void {
        foreach ($nodes as $node) {
            $cannotSee = $ancestorCannotSee || ! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext);

            if ($node instanceof ContainerContract) {
                $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);
                $nextSection = $section;
                $nextSectionLabel = $sectionLabel;

                if ($node instanceof Section || $node instanceof Step || $node instanceof QuestionPool) {
                    $nextSection = $node->getName();
                    $nextSectionLabel = $node->getLabel() ?? $node->getName();
                }

                if ($node instanceof BlockBuilder) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                    $dataKey = $node->getDataKey();

                    foreach ($node->getBlocks() as $block) {
                        $this->walkQuestionEntries(
                            nodes: $block->getSchema(),
                            authContext: $authContext,
                            prefix: "{$containerPath}.{$block->getType()}.{$dataKey}",
                            section: $nextSection,
                            sectionLabel: $nextSectionLabel,
                            ancestorCannotSee: $cannotSee || ! $block->canBeSeen($authContext),
                            ancestorCannotEdit: $cannotEdit,
                            requireEditable: $requireEditable,
                            entries: $entries,
                        );
                    }

                    continue;
                }

                if ($node instanceof Repeater) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                    $this->walkQuestionEntries(
                        nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                        authContext: $authContext,
                        prefix: $containerPath,
                        section: $nextSection,
                        sectionLabel: $nextSectionLabel,
                        ancestorCannotSee: $cannotSee,
                        ancestorCannotEdit: $cannotEdit,
                        requireEditable: $requireEditable,
                        entries: $entries,
                    );

                    continue;
                }

                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->walkQuestionEntries(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    prefix: $nextPrefix,
                    section: $nextSection,
                    sectionLabel: $nextSectionLabel,
                    ancestorCannotSee: $cannotSee,
                    ancestorCannotEdit: $cannotEdit,
                    requireEditable: $requireEditable,
                    entries: $entries,
                );

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);
            if ($cannotSee || ($requireEditable && $cannotEdit)) {
                continue;
            }

            $trackingPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            if ($trackingPath === '') {
                continue;
            }

            $label = $node instanceof AbstractField ? $node->getLabel() : $node->getName();
            $entries[$trackingPath] = [
                'field' => $node,
                'label' => $label,
                'section' => $section,
                'sectionLabel' => $sectionLabel,
            ];
        }
    }

    private function extractQuestionKey(FieldContract $field): ?QuestionKey
    {
        if (! $field instanceof AbstractOptionField && ! $field instanceof MatrixField) {
            return null;
        }

        if ($field instanceof AbstractOptionField && ! $field->hasCorrectAnswer()) {
            $correctOptions = $field->getCorrectOptionValues();
            if ($correctOptions !== []) {
                $isMulti = $field instanceof CheckboxGroup
                    || $field instanceof MultiSelect
                    || ($field instanceof TreeSelect && $field->isMultiple());
                $override = $isMulti ? $correctOptions : $correctOptions[0];

                return $field->toQuestionKey($override, useOverride: true);
            }
        }

        return $field->toQuestionKey();
    }

    private function resolveQuestionKind(FieldContract $field): string
    {
        if ($field instanceof RankingField) {
            return 'ranking';
        }

        if ($field instanceof MatrixField) {
            return 'matrix';
        }

        if (
            $field instanceof CheckboxGroup
            || $field instanceof MultiSelect
            || ($field instanceof TreeSelect && $field->isMultiple())
        ) {
            return 'multi';
        }

        return 'single';
    }

    /**
     * @return list<string>|null
     */
    private function resolveOptionLabels(FieldContract $field, mixed $correct): ?array
    {
        if (! $field instanceof AbstractOptionField || $correct === null) {
            return null;
        }

        $labelMap = [];
        foreach ($field->getOptions() as $option) {
            $labelMap[(string) $option->value] = $option->label;
        }

        $values = is_array($correct) ? array_values($correct) : [$correct];
        $labels = [];
        foreach ($values as $value) {
            if (is_int($value) || is_string($value)) {
                $labels[] = $labelMap[(string) $value] ?? (string) $value;
            }
        }

        return $labels;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     */
    private function computeSchemaHash(array $nodes, array $authContext): string
    {
        $serialized = array_map(
            static fn (NodeContract $node): array => $node->toArray($authContext),
            $nodes,
        );

        return SchemaHasher::hashCanonical($serialized);
    }

    private function resolveQuizConfig(AbstractForm $form): ?QuizConfig
    {
        $resolved = $this->invokeConfigGetter($form->getConfig(), ['getQuizConfig', 'getQuiz']);

        return $resolved instanceof QuizConfig ? $resolved : null;
    }

    private function resolveRandomizationConfig(AbstractForm $form): ?RandomizationConfig
    {
        $resolved = $this->invokeConfigGetter($form->getConfig(), ['getRandomizationConfig', 'getRandomization']);

        return $resolved instanceof RandomizationConfig ? $resolved : null;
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

    private function extractVerifiedEmail(ContextTokenPayload $context): ?string
    {
        $raw = $context->meta['verifiedEmail'] ?? $context->meta['email'] ?? null;

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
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
            $resolved = $this->resolveFormByClass($context->formClass);
            if ($resolved === null) {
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

    private function resolveFormByClass(string $formClass): ?AbstractForm
    {
        if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
            return null;
        }

        $resolved = $this->container->make($formClass);

        return $resolved instanceof AbstractForm ? $resolved : null;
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

    private function quizExceptionResponse(QuizAttemptException $exception): JsonResponse
    {
        $payload = $exception->toArray();
        if ($exception->errorCode === FormErrorCode::AlreadyChecked->value && isset($exception->details['result'])) {
            $payload['result'] = $exception->details['result'];
        }
        if ($exception->retryAvailableAt !== null) {
            $payload['retryAvailableAt'] = $exception->retryAvailableAt;
        }

        return $this->withServerTime(new JsonResponse($payload, $exception->statusCode));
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

<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Collaboration\ReviewCommentRecord;
use Eidos\Forms\Collaboration\ReviewCommentStore;
use Eidos\Forms\Collaboration\ReviewLockEnforcer;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FeatureFlagGate;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use stdClass;

final class ReviewCommentController
{
    public function __construct(
        private readonly ReviewCommentStore $reviews,
        private readonly DraftManager $drafts,
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
        private readonly ConnectionResolverInterface $db,
    ) {}

    public function index(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        $recordError = $this->ensureRecordBound($context, $form);
        if ($recordError !== null) {
            return $recordError;
        }

        $authContext = $this->buildAuthContext($request, $form, $context);
        $serializer = $this->container->make(SchemaSerializer::class);
        $effective = $serializer->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $authContext,
            tenantId: $context->tenantId,
            resolveTenant: false,
        );
        $config = $effective['config'];
        if (! $config->reviewsEnabled()) {
            return $this->forbiddenResponse();
        }

        $queryInput = $this->mergeDefaultTarget($request->query(), $context);
        $validator = $this->validatorFactory->make($queryInput, [
            'targetType' => ['required', 'string', Rule::in(ReviewCommentStore::ALLOWED_TARGET_TYPES)],
            'targetId' => ['required', 'string', 'max:120'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $validated = $validator->validated();
        $targetType = is_string($validated['targetType']) ? $validated['targetType'] : '';
        $targetId = is_string($validated['targetId']) ? trim($validated['targetId']) : '';

        $canReview = $config->canReview($authContext);

        $accessError = $this->verifyTargetAccess($context, $form, $targetType, $targetId, $canReview, $config->getDraftDriver());
        if ($accessError !== null) {
            return $accessError;
        }

        $grouped = $this->reviews->listGrouped(
            formKey: $context->formId,
            targetType: $targetType,
            targetId: $targetId,
            tenantId: $context->tenantId,
        );

        $unauthorizedPaths = $serializer->getUnauthorizedPathsWithEffective($effective, $authContext);
        $filtered = SchemaSerializer::filterReviewCommentsByPaths($grouped, $unauthorizedPaths);

        /** @var array<string, list<array<string, mixed>>> $serialized */
        $serialized = [];
        foreach ($filtered as $fieldPath => $comments) {
            $items = [];
            foreach ($comments as $comment) {
                $items[] = $comment->toClientArray();
            }
            if ($items !== []) {
                $serialized[$fieldPath] = $items;
            }
        }

        return new JsonResponse([
            'data' => $serialized === [] ? new stdClass : $serialized,
        ], 200);
    }

    public function store(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        $recordError = $this->ensureRecordBound($context, $form);
        if ($recordError !== null) {
            return $recordError;
        }

        $authContext = $this->buildAuthContext($request, $form, $context);
        $serializer = $this->container->make(SchemaSerializer::class);
        $effective = $serializer->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $authContext,
            tenantId: $context->tenantId,
            resolveTenant: false,
        );
        $config = $effective['config'];
        if (! $config->reviewsEnabled()) {
            return $this->forbiddenResponse();
        }

        if (! $config->canReview($authContext)) {
            return $this->forbiddenResponse();
        }

        $payloadInput = $this->mergeDefaultTarget($request->all(), $context);
        $requestedStatus = array_key_exists('status', $payloadInput) ? $payloadInput['status'] : 'comment';
        $requiresBody = ! is_string($requestedStatus)
            || ! in_array($requestedStatus, ReviewCommentStore::ALLOWED_STATUSES, true)
            || $requestedStatus === 'comment';

        $bodyRules = $requiresBody
            ? [
                'required',
                'string',
                'max:'.ReviewCommentStore::MAX_BODY_LENGTH,
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && trim($value) === '') {
                        $fail('The review comment body must not be empty.');
                    }
                },
            ]
            : ['nullable', 'string', 'max:'.ReviewCommentStore::MAX_BODY_LENGTH];

        $validator = $this->validatorFactory->make($payloadInput, [
            'targetType' => ['required', 'string', Rule::in(ReviewCommentStore::ALLOWED_TARGET_TYPES)],
            'targetId' => [
                'required',
                'string',
                'max:120',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && trim($value) === '') {
                        $fail('The targetId field must not be empty.');
                    }
                },
            ],
            'fieldPath' => [
                'required',
                'string',
                'max:'.ReviewCommentStore::MAX_FIELD_PATH_LENGTH,
                'not_regex:/[\x00-\x1F\x7F]/',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value)) {
                        return;
                    }
                    $trimmed = trim($value);
                    if ($trimmed === '') {
                        $fail('The review comment payload is invalid.');

                        return;
                    }
                    foreach (explode('.', $trimmed) as $segment) {
                        if (in_array($segment, ReviewCommentStore::FORBIDDEN_PATH_SEGMENTS, true)) {
                            $fail('The review comment payload is invalid.');

                            return;
                        }
                    }
                },
            ],
            'body' => $bodyRules,
            'status' => ['sometimes', 'string', Rule::in(ReviewCommentStore::ALLOWED_STATUSES)],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $validated = $validator->validated();
        $targetType = is_string($validated['targetType']) ? $validated['targetType'] : '';
        $targetId = is_string($validated['targetId']) ? trim($validated['targetId']) : '';
        $fieldPath = is_string($validated['fieldPath']) ? trim($validated['fieldPath']) : '';
        $body = isset($validated['body']) && is_string($validated['body']) ? trim($validated['body']) : '';
        $status = isset($validated['status']) && is_string($validated['status']) ? $validated['status'] : 'comment';

        $accessError = $this->verifyTargetAccess($context, $form, $targetType, $targetId, canReview: true, draftDriverOverride: $config->getDraftDriver());
        if ($accessError !== null) {
            return $accessError;
        }

        $record = $this->reviews->create(
            formKey: $context->formId,
            targetType: $targetType,
            targetId: $targetId,
            fieldPath: $fieldPath,
            authorKey: $context->ownerKey,
            authorName: $this->resolveAuthorName($request),
            body: $body,
            status: $status,
            tenantId: $context->tenantId,
        );

        $locks = $this->resolveFilteredLocks(
            context: $context,
            targetType: $targetType,
            targetId: $targetId,
            serializer: $serializer,
            effective: $effective,
            authContext: $authContext,
        );

        return new JsonResponse([
            'comment' => $record->toClientArray(),
            'lockedFields' => $locks['lockedFields'],
            'flaggedFields' => $locks['flaggedFields'],
            'reviews' => [
                'lockedFields' => $locks['lockedFields'],
                'flaggedFields' => $locks['flaggedFields'],
            ],
        ], 201);
    }

    public function update(Request $request, string $formKey, string $commentId): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        $recordError = $this->ensureRecordBound($context, $form);
        if ($recordError !== null) {
            return $recordError;
        }

        $authContext = $this->buildAuthContext($request, $form, $context);
        $serializer = $this->container->make(SchemaSerializer::class);
        $effective = $serializer->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $authContext,
            tenantId: $context->tenantId,
            resolveTenant: false,
        );
        $config = $effective['config'];
        if (! $config->reviewsEnabled()) {
            return $this->forbiddenResponse();
        }

        if (! $config->canReview($authContext)) {
            return $this->forbiddenResponse();
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'status' => ['required', 'string', Rule::in(ReviewCommentStore::ALLOWED_STATUSES)],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $validated = $validator->validated();
        $status = is_string($validated['status']) ? $validated['status'] : '';

        $existing = $this->reviews->find($commentId, $context->formId, $context->tenantId);
        if ($existing === null) {
            return $this->commentNotFoundResponse();
        }

        $accessError = $this->verifyTargetAccess($context, $form, $existing->targetType, $existing->targetId, canReview: true, draftDriverOverride: $config->getDraftDriver());
        if ($accessError !== null) {
            return $accessError;
        }

        if ($existing->status !== $status) {
            $allowedNext = ReviewCommentStore::ALLOWED_TRANSITIONS[$existing->status] ?? [];
            if (! in_array($status, $allowedNext, true)) {
                return new JsonResponse([
                    'message' => 'The requested review status transition is not allowed.',
                    'errors' => ['status' => ['The requested review status transition is not allowed.']],
                ], 422);
            }
        }

        try {
            $updated = $this->reviews->updateStatus(
                id: $commentId,
                formKey: $context->formId,
                status: $status,
                actorKey: $context->ownerKey,
                tenantId: $context->tenantId,
            );
        } catch (InvalidArgumentException) {
            return new JsonResponse([
                'message' => 'The requested review status transition is not allowed.',
                'errors' => ['status' => ['The requested review status transition is not allowed.']],
            ], 422);
        }

        if (! $updated instanceof ReviewCommentRecord) {
            return $this->commentNotFoundResponse();
        }

        $locks = $this->resolveFilteredLocks(
            context: $context,
            targetType: $updated->targetType,
            targetId: $updated->targetId,
            serializer: $serializer,
            effective: $effective,
            authContext: $authContext,
        );

        return new JsonResponse([
            'comment' => $updated->toClientArray(),
            'lockedFields' => $locks['lockedFields'],
            'flaggedFields' => $locks['flaggedFields'],
            'reviews' => [
                'lockedFields' => $locks['lockedFields'],
                'flaggedFields' => $locks['flaggedFields'],
            ],
        ], 200);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function mergeDefaultTarget(array $input, ContextTokenPayload $context): array
    {
        $default = $this->deriveDefaultTarget($context);
        if ($default === null) {
            return $input;
        }

        $hasTargetType = array_key_exists('targetType', $input) && $input['targetType'] !== null;
        $hasTargetId = array_key_exists('targetId', $input) && $input['targetId'] !== null;

        if (! $hasTargetType && ! $hasTargetId) {
            $input['targetType'] = $default['type'];
            $input['targetId'] = $default['id'];

            return $input;
        }

        if ($hasTargetType && ! $hasTargetId && $input['targetType'] === $default['type']) {
            $input['targetId'] = $default['id'];
        }

        return $input;
    }

    /**
     * @return array{type: 'draft'|'record', id: string}|null
     */
    private function deriveDefaultTarget(ContextTokenPayload $context): ?array
    {
        $handoffDraftId = isset($context->meta['handoffDraftId']) && is_string($context->meta['handoffDraftId']) && trim($context->meta['handoffDraftId']) !== ''
            ? trim($context->meta['handoffDraftId'])
            : null;
        if ($handoffDraftId !== null) {
            return ['type' => 'draft', 'id' => $handoffDraftId];
        }

        $activeDraftId = isset($context->meta['activeDraftId']) && is_string($context->meta['activeDraftId']) && trim($context->meta['activeDraftId']) !== ''
            ? trim($context->meta['activeDraftId'])
            : null;
        if ($activeDraftId !== null) {
            return ['type' => 'draft', 'id' => $activeDraftId];
        }

        if ($context->subjectId !== null && trim((string) $context->subjectId) !== '') {
            return ['type' => 'record', 'id' => trim((string) $context->subjectId)];
        }

        return null;
    }

    /**
     * @param  array{
     *     rawNodes: list<NodeContract>,
     *     nodes: list<NodeContract>,
     *     config: FormConfig,
     *     version: int,
     *     driverFingerprint: string,
     *     prunedPaths: list<string>,
     *     featureGate: FeatureFlagGate|null,
     *     featureScope: mixed,
     * }  $effective
     * @param  array<string, mixed>  $authContext
     * @return array{lockedFields: list<string>, flaggedFields: list<string>}
     */
    private function resolveFilteredLocks(
        ContextTokenPayload $context,
        string $targetType,
        string $targetId,
        SchemaSerializer $serializer,
        array $effective,
        array $authContext,
    ): array {
        $grouped = $this->reviews->listGrouped(
            formKey: $context->formId,
            targetType: $targetType,
            targetId: $targetId,
            tenantId: $context->tenantId,
        );

        $unauthorizedPaths = $serializer->getUnauthorizedPathsWithEffective($effective, $authContext);
        $filtered = SchemaSerializer::filterReviewCommentsByPaths($grouped, $unauthorizedPaths);

        return ReviewLockEnforcer::resolveLocks(
            $filtered,
            $effective['config']->locksApprovedOnChangesRequested(),
        );
    }

    private function ensureRecordBound(ContextTokenPayload $context, AbstractForm $form): ?JsonResponse
    {
        if ($form->getRecord() !== null) {
            return null;
        }

        if ($context->subjectType === null || $context->subjectId === null) {
            return null;
        }

        if (! class_exists($context->subjectType) || ! is_subclass_of($context->subjectType, Model::class)) {
            return $this->recordNotFoundResponse();
        }

        /** @var class-string<Model> $subjectClass */
        $subjectClass = $context->subjectType;
        $record = $subjectClass::query()->find($context->subjectId);
        if (! $record instanceof Model) {
            return $this->recordNotFoundResponse();
        }

        $form->forRecord($record);

        return null;
    }

    private function verifyTargetAccess(
        ContextTokenPayload $context,
        AbstractForm $form,
        string $targetType,
        string $targetId,
        bool $canReview,
        ?string $draftDriverOverride = null,
    ): ?JsonResponse {
        if ($targetType === 'draft') {
            $draftOwner = $this->findDraftOwnerKey($form, $context, $targetId, $draftDriverOverride);
            if ($draftOwner === null) {
                return $this->draftNotFoundResponse();
            }

            $handoffDraftId = isset($context->meta['handoffDraftId']) && is_string($context->meta['handoffDraftId'])
                ? $context->meta['handoffDraftId']
                : null;

            $isOwner = hash_equals($draftOwner, $context->ownerKey);
            $isHandoffRecipient = $handoffDraftId !== null && hash_equals($handoffDraftId, $targetId);

            if (! $isOwner && ! $isHandoffRecipient && ! $canReview) {
                return $this->forbiddenResponse();
            }

            return null;
        }

        if ($context->subjectId === null || ! hash_equals((string) $context->subjectId, $targetId)) {
            return $this->forbiddenResponse();
        }

        return null;
    }

    private function findDraftOwnerKey(AbstractForm $form, ContextTokenPayload $context, string $targetId, ?string $driverOverride = null): ?string
    {
        $driverName = $driverOverride ?? $form->getConfig()->getDraftDriver();

        if ($driverName === 'database') {
            if (! Str::isUuid($targetId)) {
                return null;
            }

            $normalizedTenant = TenantContext::normalize($context->tenantId);
            $now = CarbonImmutable::now('UTC')->toDateTimeString();

            $query = $this->db->connection()->table($this->draftsTableName())
                ->where('id', $targetId)
                ->where('form_key', $context->formId)
                ->where(static function ($nested) use ($now): void {
                    $nested->whereNull('expires_at')
                        ->orWhere('expires_at', '>', $now);
                });

            if ($normalizedTenant === null) {
                $query->whereNull('tenant_id');
            } else {
                $query->where('tenant_id', $normalizedTenant);
            }

            $ownerKey = $query->value('owner_key');

            return is_string($ownerKey) && $ownerKey !== '' ? $ownerKey : null;
        }

        /** @var DraftDriverContract $driver */
        $driver = $this->drafts->driver($driverName);
        $draftKey = new DraftKey(
            formKey: $context->formId,
            ownerKey: $context->ownerKey,
            subjectId: $context->subjectId,
            tenantId: $context->tenantId,
        );
        $record = $driver->find($draftKey, $targetId);

        return $record?->ownerKey;
    }

    private function resolveAuthorName(Request $request): string
    {
        $user = $request->user();

        return is_object($user) ? $this->extractDisplayName($user) : 'Reviewer';
    }

    private function extractDisplayName(object $user): string
    {
        $rawName = null;
        if ($user instanceof Model) {
            $rawName = $user->getAttribute('name');
        } else {
            $vars = get_object_vars($user);
            $rawName = $vars['name'] ?? null;
        }

        if (is_string($rawName) && trim($rawName) !== '') {
            return mb_substr(trim($rawName), 0, 120, 'UTF-8');
        }

        return 'Reviewer';
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAuthContext(Request $request, AbstractForm $form, ContextTokenPayload $context): array
    {
        $authContext = [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        $handoffStage = isset($context->meta['handoffStage']) && is_string($context->meta['handoffStage']) && trim($context->meta['handoffStage']) !== ''
            ? trim($context->meta['handoffStage'])
            : null;
        if ($handoffStage !== null) {
            $authContext['stage'] = $handoffStage;
        }
        if (isset($context->meta['guestContext']) && is_array($context->meta['guestContext'])) {
            $authContext['guestContext'] = $context->meta['guestContext'];
        }

        return $authContext;
    }

    private function draftsTableName(): string
    {
        if (! $this->container->bound('config')) {
            return 'form_drafts';
        }

        $raw = $this->container->make('config')->get('form-builder.drafts.table', 'form_drafts');

        return is_string($raw) && $raw !== '' ? $raw : 'form_drafts';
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

        return [$context, $form];
    }

    private function invalidContextResponse(): JsonResponse
    {
        return $this->errorResponse(
            InvalidContextTokenException::ERROR_CODE,
            'form-builder::form-builder.errors.invalid_context_token',
            'The form context token is invalid or has expired.',
            InvalidContextTokenException::STATUS_CODE,
        );
    }

    private function forbiddenResponse(): JsonResponse
    {
        return $this->errorResponse(
            'review_forbidden',
            'form-builder::form-builder.errors.review_forbidden',
            'You are not allowed to review this form.',
            403,
        );
    }

    private function recordNotFoundResponse(): JsonResponse
    {
        return $this->errorResponse(
            'record_not_found',
            'form-builder::form-builder.errors.record_not_found',
            'The requested record could not be found.',
            404,
        );
    }

    private function draftNotFoundResponse(): JsonResponse
    {
        return $this->errorResponse(
            'draft_not_found',
            'form-builder::form-builder.errors.draft_not_found',
            'The requested draft could not be found.',
            404,
        );
    }

    private function commentNotFoundResponse(): JsonResponse
    {
        return $this->errorResponse(
            'review_not_found',
            'form-builder::form-builder.errors.review_not_found',
            'The requested review comment could not be found.',
            404,
        );
    }

    private function errorResponse(string $code, string $translationKey, string $fallback, int $status): JsonResponse
    {
        $translated = trans($translationKey);
        $message = is_string($translated) && $translated !== $translationKey ? $translated : $fallback;

        return new JsonResponse([
            'error' => $code,
            'message' => $message,
        ], $status);
    }
}

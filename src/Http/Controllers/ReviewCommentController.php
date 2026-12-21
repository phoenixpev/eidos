<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Collaboration\ReviewCommentRecord;
use Eidos\Forms\Collaboration\ReviewCommentStore;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Support\ContextTokenPayload;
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
        $config = $form->getConfig();
        if (! $config->reviewsEnabled()) {
            return $this->forbiddenResponse();
        }

        $validator = $this->validatorFactory->make($request->query(), [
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

        $authContext = $this->buildAuthContext($request, $form);
        $canReview = $config->canReview($authContext);

        $accessError = $this->verifyTargetAccess($context, $form, $targetType, $targetId, $canReview);
        if ($accessError !== null) {
            return $accessError;
        }

        $grouped = $this->reviews->listGrouped(
            formKey: $context->formId,
            targetType: $targetType,
            targetId: $targetId,
            tenantId: $context->tenantId,
        );

        /** @var array<string, list<array<string, mixed>>> $serialized */
        $serialized = [];
        foreach ($grouped as $fieldPath => $comments) {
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
        $config = $form->getConfig();
        if (! $config->reviewsEnabled()) {
            return $this->forbiddenResponse();
        }

        $authContext = $this->buildAuthContext($request, $form);
        if (! $config->canReview($authContext)) {
            return $this->forbiddenResponse();
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'targetType' => ['required', 'string', Rule::in(ReviewCommentStore::ALLOWED_TARGET_TYPES)],
            'targetId' => ['required', 'string', 'max:120'],
            'fieldPath' => ['required', 'string', 'max:'.ReviewCommentStore::MAX_FIELD_PATH_LENGTH],
            'body' => ['required', 'string', 'max:'.ReviewCommentStore::MAX_BODY_LENGTH],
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
        $body = is_string($validated['body']) ? trim($validated['body']) : '';
        $status = isset($validated['status']) && is_string($validated['status']) ? $validated['status'] : 'comment';

        $accessError = $this->verifyTargetAccess($context, $form, $targetType, $targetId, canReview: true);
        if ($accessError !== null) {
            return $accessError;
        }

        try {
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
        } catch (InvalidArgumentException $exception) {
            return new JsonResponse([
                'message' => $exception->getMessage(),
                'errors' => ['review' => [$exception->getMessage()]],
            ], 422);
        }

        return new JsonResponse([
            'comment' => $record->toClientArray(),
        ], 201);
    }

    public function update(Request $request, string $formKey, string $commentId): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        $config = $form->getConfig();
        if (! $config->reviewsEnabled()) {
            return $this->forbiddenResponse();
        }

        $authContext = $this->buildAuthContext($request, $form);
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

        $accessError = $this->verifyTargetAccess($context, $form, $existing->targetType, $existing->targetId, canReview: true);
        if ($accessError !== null) {
            return $accessError;
        }

        try {
            $updated = $this->reviews->updateStatus(
                id: $commentId,
                formKey: $context->formId,
                status: $status,
                actorKey: $context->ownerKey,
                tenantId: $context->tenantId,
            );
        } catch (InvalidArgumentException $exception) {
            return new JsonResponse([
                'message' => $exception->getMessage(),
                'errors' => ['status' => [$exception->getMessage()]],
            ], 422);
        }

        if (! $updated instanceof ReviewCommentRecord) {
            return $this->commentNotFoundResponse();
        }

        return new JsonResponse([
            'comment' => $updated->toClientArray(),
        ], 200);
    }

    private function verifyTargetAccess(
        ContextTokenPayload $context,
        AbstractForm $form,
        string $targetType,
        string $targetId,
        bool $canReview,
    ): ?JsonResponse {
        if ($targetType === 'draft') {
            $draftOwner = $this->findDraftOwnerKey($form, $context, $targetId);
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

        if ($context->subjectId !== null && ! hash_equals((string) $context->subjectId, $targetId)) {
            return $this->forbiddenResponse();
        }

        if ($context->subjectId === null && ! $canReview) {
            return $this->forbiddenResponse();
        }

        return null;
    }

    private function findDraftOwnerKey(AbstractForm $form, ContextTokenPayload $context, string $targetId): ?string
    {
        $driverName = $form->getConfig()->getDraftDriver();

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
    private function buildAuthContext(Request $request, AbstractForm $form): array
    {
        return [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];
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
        return new JsonResponse([
            'error' => 'review_not_found',
            'message' => 'The requested review comment could not be found.',
        ], 404);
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

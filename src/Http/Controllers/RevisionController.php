<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Persistence\RevisionStore;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextTokenPayload;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RevisionController
{
    public function __construct(
        private readonly RevisionStore $revisions,
        private readonly Container $container,
    ) {}

    public function index(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        if (! $form->getConfig()->revisionsEnabled()) {
            return $this->disabledResponse();
        }

        $page = max(1, $request->integer('page', 1));
        $perPage = max(1, min(50, $request->integer('perPage', 20)));

        $result = $this->revisions->paginateForScope(
            tenantId: $context->tenantId,
            formKey: $context->formId,
            subjectType: $context->subjectType,
            subjectId: $context->subjectId,
            ownerKey: $context->ownerKey,
            page: $page,
            perPage: $perPage,
        );

        $serializer = $this->container->make(SchemaSerializer::class);
        $data = [];

        foreach ($result['rows'] as $row) {
            $changes = $this->revisions->sanitizeChangesForRead(
                RevisionStore::decodeChanges($row),
                $form,
                $serializer,
                $request,
            );

            $data[] = [
                'id' => RevisionStore::stringProperty($row, 'id') ?? '',
                'revisionNumber' => RevisionStore::intProperty($row, 'revision_number', 1),
                'formVersion' => RevisionStore::intProperty($row, 'form_version', 1),
                'actionName' => RevisionStore::stringProperty($row, 'action_name'),
                'actorId' => RevisionStore::stringProperty($row, 'actor_id'),
                'changes' => $changes === [] ? new \stdClass : $changes,
                'createdAt' => RevisionStore::formatIsoUtc(property_exists($row, 'created_at') ? $row->created_at : null),
            ];
        }

        return new JsonResponse([
            'data' => $data,
            'meta' => $result['meta'],
        ], 200);
    }

    public function show(Request $request, string $formKey, string $revisionId): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        if (! $form->getConfig()->revisionsEnabled()) {
            return $this->disabledResponse();
        }

        $row = $this->revisions->findScoped(
            revisionId: $revisionId,
            tenantId: $context->tenantId,
            formKey: $context->formId,
            subjectType: $context->subjectType,
            subjectId: $context->subjectId,
            ownerKey: $context->ownerKey,
        );

        if ($row === null) {
            return $this->notFoundResponse();
        }

        $serializer = $this->container->make(SchemaSerializer::class);
        $values = $this->revisions->sanitizeValuesForRead(
            RevisionStore::decodeJsonObject($row, 'payload'),
            $form,
            $serializer,
            $request,
        );
        $changes = $this->revisions->sanitizeChangesForRead(
            RevisionStore::decodeChanges($row),
            $form,
            $serializer,
            $request,
        );

        return new JsonResponse([
            'revision' => [
                'id' => RevisionStore::stringProperty($row, 'id') ?? '',
                'revisionNumber' => RevisionStore::intProperty($row, 'revision_number', 1),
                'formVersion' => RevisionStore::intProperty($row, 'form_version', 1),
                'actionName' => RevisionStore::stringProperty($row, 'action_name'),
                'actorId' => RevisionStore::stringProperty($row, 'actor_id'),
                'values' => $values === [] ? new \stdClass : $values,
                'changes' => $changes === [] ? new \stdClass : $changes,
                'createdAt' => RevisionStore::formatIsoUtc(property_exists($row, 'created_at') ? $row->created_at : null),
            ],
        ], 200);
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

    private function disabledResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => 'revisions_disabled',
            'message' => $this->translatedMessage(
                'form-builder::form-builder.errors.revisions_disabled',
                'Revisions are not enabled for this form.',
            ),
        ], 403);
    }

    private function notFoundResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => 'revision_not_found',
            'message' => $this->translatedMessage(
                'form-builder::form-builder.errors.revision_not_found',
                'The requested revision could not be found.',
            ),
        ], 404);
    }

    private function invalidContextResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => InvalidContextTokenException::ERROR_CODE,
            'message' => 'The form context token is invalid or has expired.',
        ], InvalidContextTokenException::STATUS_CODE);
    }

    private function translatedMessage(string $key, string $fallback): string
    {
        $translated = trans($key);

        return is_string($translated) && $translated !== $key ? $translated : $fallback;
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Persistence\TemplateStore;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class TemplateController
{
    public function __construct(
        private readonly TemplateStore $templates,
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
    ) {}

    public function index(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        $config = $form->getConfig();
        if (! $config->templatesEnabled()) {
            return $this->disabledResponse();
        }

        $rows = $this->templates->listForScope(
            tenantId: $context->tenantId,
            formKey: $context->formId,
            ownerKey: $context->ownerKey,
            allowShared: $config->templatesAllowShared(),
        );

        $data = [];
        foreach ($rows as $row) {
            $data[] = [
                'id' => TemplateStore::stringProperty($row, 'id') ?? '',
                'name' => TemplateStore::stringProperty($row, 'name') ?? '',
                'description' => TemplateStore::stringProperty($row, 'description'),
                'isShared' => TemplateStore::boolProperty($row, 'is_shared'),
                'isOwner' => TemplateStore::stringProperty($row, 'owner_key') === $context->ownerKey,
                'version' => TemplateStore::intProperty($row, 'version', 1),
                'updatedAt' => TemplateStore::formatIsoUtc(property_exists($row, 'updated_at') ? $row->updated_at : null),
            ];
        }

        return new JsonResponse(['data' => $data], 200);
    }

    public function store(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        $config = $form->getConfig();
        if (! $config->templatesEnabled()) {
            return $this->disabledResponse();
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'name' => ['required', 'string', 'min:1', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'isShared' => ['sometimes', 'boolean'],
            'values' => ['present', 'array'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $validated = $validator->validated();
        $isShared = isset($validated['isShared']) && (bool) $validated['isShared'];
        if ($isShared && ! $config->templatesAllowShared()) {
            $message = $this->translatedMessage(
                'form-builder::form-builder.errors.templates_shared_disabled',
                'Shared templates are not enabled for this form.',
            );

            return new JsonResponse([
                'message' => $message,
                'errors' => ['isShared' => [$message]],
            ], 422);
        }

        $maxPerOwner = $config->getMaxTemplatesPerOwner();
        $currentCount = $this->templates->countByOwner($context->tenantId, $context->formId, $context->ownerKey);
        if ($currentCount >= $maxPerOwner) {
            $translated = trans('form-builder::form-builder.errors.templates_limit_reached', ['max' => (string) $maxPerOwner]);
            $message = is_string($translated) && $translated !== 'form-builder::form-builder.errors.templates_limit_reached'
                ? $translated
                : "Maximum number of templates ({$maxPerOwner}) reached for this form.";

            return new JsonResponse([
                'message' => $message,
                'errors' => ['name' => [$message]],
            ], 422);
        }

        /** @var array<string, mixed> $values */
        $values = [];
        if (isset($validated['values']) && is_array($validated['values'])) {
            foreach ($validated['values'] as $key => $val) {
                if (is_string($key)) {
                    $values[$key] = $val;
                }
            }
        }

        $name = is_string($validated['name'] ?? null) ? $validated['name'] : '';
        $description = isset($validated['description']) && is_string($validated['description'])
            ? $validated['description']
            : null;

        $serializer = $this->container->make(SchemaSerializer::class);
        $cleanValues = $this->templates->sanitizeForSave($form, $values, $serializer, $request);

        $row = $this->templates->create(
            tenantId: $context->tenantId,
            formKey: $context->formId,
            ownerKey: $context->ownerKey,
            name: $name,
            description: $description,
            isShared: $isShared,
            version: $form->version(),
            payload: $cleanValues,
        );

        return new JsonResponse([
            'template' => [
                'id' => TemplateStore::stringProperty($row, 'id') ?? '',
                'name' => TemplateStore::stringProperty($row, 'name') ?? '',
                'description' => TemplateStore::stringProperty($row, 'description'),
                'isShared' => TemplateStore::boolProperty($row, 'is_shared'),
                'isOwner' => true,
                'version' => TemplateStore::intProperty($row, 'version', $form->version()),
                'values' => $cleanValues === [] ? new \stdClass : $cleanValues,
                'createdAt' => TemplateStore::formatIsoUtc(property_exists($row, 'created_at') ? $row->created_at : null),
                'updatedAt' => TemplateStore::formatIsoUtc(property_exists($row, 'updated_at') ? $row->updated_at : null),
            ],
        ], 201);
    }

    public function show(Request $request, string $formKey, string $templateId): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        $config = $form->getConfig();
        if (! $config->templatesEnabled()) {
            return $this->disabledResponse();
        }

        $row = $this->templates->findVisible(
            templateId: $templateId,
            tenantId: $context->tenantId,
            formKey: $context->formId,
            ownerKey: $context->ownerKey,
            allowShared: $config->templatesAllowShared(),
        );

        if ($row === null) {
            return $this->notFoundResponse();
        }

        $stored = TemplateStore::decodePayload($row);
        $version = TemplateStore::intProperty($row, 'version', 1);
        $hydrated = $form->hydrateDraftPayload($stored, $version);

        $serializer = $this->container->make(SchemaSerializer::class);
        $serializer->stripUnauthorizedValues($form, $hydrated, $request);

        $sensitivePaths = [];
        foreach ([...$form->getExcludedFromDraftPaths(), ...$form->getRedactedPaths()] as $path) {
            if ($path !== '' && ! in_array($path, $sensitivePaths, true)) {
                $sensitivePaths[] = $path;
            }
        }
        if ($sensitivePaths !== []) {
            /** @var array<string, mixed> $cleaned */
            $cleaned = PathResolver::forgetAtPaths($hydrated, $sensitivePaths);
            $hydrated = $cleaned;
        }

        return new JsonResponse([
            'template' => [
                'id' => TemplateStore::stringProperty($row, 'id') ?? '',
                'name' => TemplateStore::stringProperty($row, 'name') ?? '',
                'description' => TemplateStore::stringProperty($row, 'description'),
                'isShared' => TemplateStore::boolProperty($row, 'is_shared'),
                'isOwner' => TemplateStore::stringProperty($row, 'owner_key') === $context->ownerKey,
                'version' => $version,
                'values' => $hydrated === [] ? new \stdClass : $hydrated,
                'createdAt' => TemplateStore::formatIsoUtc(property_exists($row, 'created_at') ? $row->created_at : null),
                'updatedAt' => TemplateStore::formatIsoUtc(property_exists($row, 'updated_at') ? $row->updated_at : null),
            ],
        ], 200);
    }

    public function destroy(Request $request, string $formKey, string $templateId): Response
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        if (! $form->getConfig()->templatesEnabled()) {
            return $this->disabledResponse();
        }

        $deleted = $this->templates->deleteOwned(
            templateId: $templateId,
            tenantId: $context->tenantId,
            formKey: $context->formId,
            ownerKey: $context->ownerKey,
        );

        if (! $deleted) {
            return $this->notFoundResponse();
        }

        return new Response('', 204);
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
            'error' => 'templates_disabled',
            'message' => $this->translatedMessage(
                'form-builder::form-builder.errors.templates_disabled',
                'Templates are not enabled for this form.',
            ),
        ], 403);
    }

    private function notFoundResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => 'template_not_found',
            'message' => $this->translatedMessage(
                'form-builder::form-builder.errors.template_not_found',
                'The requested template could not be found.',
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

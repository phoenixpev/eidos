<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\FilterPresets\FilterPresetDefinition;
use Eidos\Forms\FilterPresets\FilterPresetRepository;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Models\FormFilterPreset;
use Eidos\Forms\Policies\FilterPresetPolicy;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class FilterPresetController
{
    public function __construct(
        private readonly Container $container,
        private readonly FilterPresetRepository $repository,
        private readonly FilterPresetPolicy $policy,
        private readonly ValidatorFactory $validatorFactory,
    ) {}

    public function index(Request $request, string $formKey): JsonResponse
    {
        if (! $this->isFilterPresetsEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Filter presets are disabled.', Response::HTTP_NOT_FOUND);
        }

        $resolved = $this->requireAuthenticatedContext($request, $formKey);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$context, $form, $user] = $resolved;
        $systemPresets = $this->resolveSystemPresets($form->getConfig());

        $presets = $this->repository->listForForm(
            formKey: $formKey,
            user: $user,
            tenantId: $context->tenantId,
            systemPresets: $systemPresets,
            currentSchemaHash: $context->schemaHash,
        );

        $defaultRef = $this->repository->resolveEffectiveDefault(
            formKey: $formKey,
            user: $user,
            tenantId: $context->tenantId,
            systemPresets: $systemPresets,
        );

        return new JsonResponse([
            'data' => $presets->values()->all(),
            'defaultRef' => $defaultRef,
        ], Response::HTTP_OK, ['Cache-Control' => 'no-store']);
    }

    public function store(Request $request, string $formKey): JsonResponse
    {
        if (! $this->isFilterPresetsEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Filter presets are disabled.', Response::HTTP_NOT_FOUND);
        }

        $resolved = $this->requireAuthenticatedContext($request, $formKey);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$context, $form, $user] = $resolved;

        $validator = $this->validatorFactory->make($request->all(), [
            'name' => ['required', 'string', 'max:'.FilterPresetRepository::MAX_NAME_LENGTH],
            'visibility' => ['sometimes', 'string', 'in:private,shared'],
            'values' => ['required', 'array'],
        ]);

        if ($validator->fails()) {
            return $this->validationErrorResponse($validator->errors()->toArray());
        }

        $visibility = $request->input('visibility', FormFilterPreset::VISIBILITY_PRIVATE);
        $isShared = $visibility === FormFilterPreset::VISIBILITY_SHARED;

        if ($isShared && ! $this->isSharedAllowed($form->getConfig())) {
            return $this->errorResponse(
                FormErrorCode::Forbidden,
                'Shared filter presets are not enabled for this form.',
                Response::HTTP_FORBIDDEN,
            );
        }

        /** @var array<string, mixed> $rawValues */
        $rawValues = is_array($request->input('values')) ? $request->input('values') : [];

        try {
            $sanitized = $this->repository->sanitizeValues($form, $rawValues, [
                'user' => $user,
                'request' => $request,
                'form' => $form,
            ]);

            [$ownerType, $ownerId] = FilterPresetRepository::extractOwner($user);
            $preset = $this->repository->save([
                'formKey' => $formKey,
                'ownerType' => $ownerType,
                'ownerId' => $ownerId,
                'tenantId' => $context->tenantId,
                'name' => (string) $request->input('name'),
                'values' => $sanitized,
                'isShared' => $isShared,
                'schemaHash' => $context->schemaHash,
            ]);
        } catch (ValidationException $exception) {
            return $this->validationErrorResponse($exception->errors());
        }

        return new JsonResponse([
            'preset' => $preset,
        ], Response::HTTP_CREATED, ['Cache-Control' => 'no-store']);
    }

    public function update(Request $request, string $formKey, string $preset): JsonResponse
    {
        if (! $this->isFilterPresetsEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Filter presets are disabled.', Response::HTTP_NOT_FOUND);
        }

        $resolved = $this->requireAuthenticatedContext($request, $formKey);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$context, $form, $user] = $resolved;
        $model = $this->findScopedPreset($preset, $formKey, $context->tenantId);
        if (! $model instanceof FormFilterPreset) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'Filter preset not found.', Response::HTTP_NOT_FOUND);
        }

        if (! $this->policy->update($user, $model)) {
            return $this->errorResponse(FormErrorCode::Forbidden, 'You are not allowed to update this filter preset.', Response::HTTP_FORBIDDEN);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'name' => ['sometimes', 'string', 'max:'.FilterPresetRepository::MAX_NAME_LENGTH],
            'visibility' => ['sometimes', 'string', 'in:private,shared'],
            'values' => ['sometimes', 'array'],
        ]);

        if ($validator->fails()) {
            return $this->validationErrorResponse($validator->errors()->toArray());
        }

        $nextVisibility = $request->has('visibility')
            ? (string) $request->input('visibility')
            : $model->visibility;
        $isShared = $nextVisibility === FormFilterPreset::VISIBILITY_SHARED;

        if ($isShared && ! $this->isSharedAllowed($form->getConfig())) {
            return $this->errorResponse(
                FormErrorCode::Forbidden,
                'Shared filter presets are not enabled for this form.',
                Response::HTTP_FORBIDDEN,
            );
        }

        try {
            $values = $model->values;
            if ($request->has('values')) {
                /** @var array<string, mixed> $rawValues */
                $rawValues = is_array($request->input('values')) ? $request->input('values') : [];
                $values = $this->repository->sanitizeValues($form, $rawValues, [
                    'user' => $user,
                    'request' => $request,
                    'form' => $form,
                ]);
            }

            $saved = $this->repository->save([
                'id' => $model->id,
                'formKey' => $formKey,
                'ownerType' => $model->owner_type,
                'ownerId' => $model->owner_id,
                'tenantId' => $context->tenantId,
                'name' => $request->has('name') ? (string) $request->input('name') : $model->name,
                'values' => $values,
                'isShared' => $isShared,
                'schemaHash' => $context->schemaHash ?? $model->schema_hash,
            ]);
        } catch (ValidationException $exception) {
            return $this->validationErrorResponse($exception->errors());
        }

        return new JsonResponse([
            'preset' => $saved,
        ], Response::HTTP_OK, ['Cache-Control' => 'no-store']);
    }

    public function destroy(Request $request, string $formKey, string $preset): Response
    {
        if (! $this->isFilterPresetsEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Filter presets are disabled.', Response::HTTP_NOT_FOUND);
        }

        $resolved = $this->requireAuthenticatedContext($request, $formKey);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$context, , $user] = $resolved;
        $model = $this->findScopedPreset($preset, $formKey, $context->tenantId);
        if (! $model instanceof FormFilterPreset) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'Filter preset not found.', Response::HTTP_NOT_FOUND);
        }

        if (! $this->policy->delete($user, $model)) {
            return $this->errorResponse(FormErrorCode::Forbidden, 'You are not allowed to delete this filter preset.', Response::HTTP_FORBIDDEN);
        }

        $this->repository->delete($model->id);

        return new HttpResponse('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store']);
    }

    public function setDefault(Request $request, string $formKey): Response
    {
        if (! $this->isFilterPresetsEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Filter presets are disabled.', Response::HTTP_NOT_FOUND);
        }

        $resolved = $this->requireAuthenticatedContext($request, $formKey);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$context, $form, $user] = $resolved;

        $validator = $this->validatorFactory->make($request->all(), [
            'presetRef' => ['present', 'nullable', 'string', 'max:'.FilterPresetRepository::MAX_PRESET_REF_LENGTH],
        ]);

        if ($validator->fails()) {
            return $this->validationErrorResponse($validator->errors()->toArray());
        }

        $rawRef = $request->input('presetRef');
        $presetRef = is_string($rawRef) && trim($rawRef) !== '' ? trim($rawRef) : null;

        if ($presetRef !== null) {
            if (str_starts_with($presetRef, 'system:')) {
                $known = false;
                foreach ($this->resolveSystemPresets($form->getConfig()) as $def) {
                    if (hash_equals($def->getRef(), $presetRef)) {
                        $known = true;

                        break;
                    }
                }
                if (! $known) {
                    return $this->errorResponse(FormErrorCode::RecordNotFound, 'Unknown system filter preset.', Response::HTTP_NOT_FOUND);
                }
            } else {
                $model = $this->findScopedPreset($presetRef, $formKey, $context->tenantId);
                if (! $model instanceof FormFilterPreset || ! $this->policy->view($user, $model)) {
                    return $this->errorResponse(FormErrorCode::RecordNotFound, 'Filter preset not found.', Response::HTTP_NOT_FOUND);
                }
            }
        }

        $this->repository->setDefault($formKey, $user, $presetRef, $context->tenantId);

        return new HttpResponse('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store']);
    }

    /**
     * @return array{0: ContextTokenPayload, 1: AbstractForm, 2: Authenticatable}|JsonResponse
     */
    private function requireAuthenticatedContext(Request $request, string $formKey): array|JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->errorResponse(
                FormErrorCode::Unauthenticated,
                'Authentication is required to manage filter presets.',
                Response::HTTP_UNAUTHORIZED,
            );
        }

        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload || ! hash_equals($context->formId, $formKey)) {
            return $this->errorResponse(
                FormErrorCode::InvalidContextToken,
                'The form context token is invalid or has expired.',
                Response::HTTP_FORBIDDEN,
            );
        }

        $form = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);
        if (! $form instanceof AbstractForm) {
            $resolved = $this->container->make($context->formClass);
            if (! $resolved instanceof AbstractForm) {
                return $this->errorResponse(
                    FormErrorCode::InvalidContextToken,
                    'The form context token references an invalid form class.',
                    Response::HTTP_FORBIDDEN,
                );
            }

            $form = $resolved;
        }

        return [$context, $form, $user];
    }

    private function findScopedPreset(string $presetId, string $formKey, int|string|null $tenantId): ?FormFilterPreset
    {
        $normalizedTenant = TenantContext::normalize($tenantId);
        $query = FormFilterPreset::query()
            ->whereKey($presetId)
            ->where('form_key', $formKey);

        if ($normalizedTenant !== null) {
            $query->where('tenant_id', $normalizedTenant);
        } else {
            $query->whereNull('tenant_id');
        }

        $preset = $query->first();

        return $preset instanceof FormFilterPreset ? $preset : null;
    }

    /**
     * @return list<FilterPresetDefinition>
     */
    private function resolveSystemPresets(object $config): array
    {
        if (! method_exists($config, 'getSystemFilterPresets')) {
            return [];
        }

        $raw = $config->getSystemFilterPresets();
        if (! is_array($raw)) {
            return [];
        }

        $presets = [];
        foreach ($raw as $entry) {
            if ($entry instanceof FilterPresetDefinition) {
                $presets[] = $entry;
            }
        }

        return $presets;
    }

    private function isFilterPresetsEnabled(): bool
    {
        return $this->container->bound('config')
            && $this->container->make('config')->get('form-builder.filter_presets.enabled', false) === true;
    }

    private function isSharedAllowed(object $config): bool
    {
        if (method_exists($config, 'allowsSharedFilterPresets')) {
            $allowed = $config->allowsSharedFilterPresets();
            if (is_bool($allowed)) {
                return $allowed;
            }
        }

        if (! $this->container->bound('config')) {
            return true;
        }

        return $this->container->make('config')->get('form-builder.filter_presets.allow_shared', true) === true;
    }

    /**
     * @param  array<int|string, array<int, string>>  $errors
     */
    private function validationErrorResponse(array $errors): JsonResponse
    {
        return new JsonResponse([
            'message' => 'The given data was invalid.',
            'code' => FormErrorCode::ValidationFailed->value,
            'errors' => $errors,
        ], Response::HTTP_UNPROCESSABLE_ENTITY, ['Cache-Control' => 'no-store']);
    }

    private function errorResponse(FormErrorCode $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'message' => $message,
            'code' => $code->value,
        ], $status, ['Cache-Control' => 'no-store']);
    }
}

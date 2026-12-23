<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Dev;

use Eidos\Forms\DevTools\Preview\FormPreviewer;
use Eidos\Forms\DevTools\Preview\PreviewRegistry;
use Eidos\Forms\DevTools\Preview\PreviewTarget;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\DevToolsGate;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PreviewAsController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly Container $container,
        private readonly FormPreviewer $previewer,
        private readonly PreviewRegistry $previewRegistry,
        private readonly FormBuilderRegistry $formRegistry,
        private readonly ValidatorFactory $validatorFactory,
        private readonly TenantContext $tenantContext,
        private readonly ConfigRepository $config,
        private readonly ?Gate $gate = null,
    ) {}

    public function preview(Request $request, string $formKey): JsonResponse
    {
        if (! $this->isPreviewEnabled()) {
            return new JsonResponse(['message' => 'Not found.'], 404, self::SECURITY_HEADERS);
        }

        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload) {
            return $this->error(
                FormErrorCode::InvalidContextToken,
                'The form context token is invalid or has expired.',
                403,
            );
        }

        $viewer = $request->user();
        if (! $this->isViewerAuthorized($viewer instanceof Authenticatable ? $viewer : null)) {
            return $this->error(
                FormErrorCode::PreviewForbidden,
                'You are not authorized to use Preview as subject.',
                403,
            );
        }

        if (! $this->formRegistry->hasForm($formKey)) {
            return $this->error(FormErrorCode::FormNotFound, 'Form not found.', 404);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'persona' => ['nullable', 'string', 'max:100'],
            'subjectId' => ['nullable', 'string', 'max:191'],
            'values' => ['nullable', 'array'],
        ]);

        if ($validator->fails()) {
            return $this->error(
                FormErrorCode::PreviewInvalidTarget,
                'Invalid preview target payload.',
                422,
                ['errors' => $validator->errors()->toArray()],
            );
        }

        $persona = $request->input('persona');
        $subjectId = $request->input('subjectId');
        $hasPersona = is_string($persona) && trim($persona) !== '';
        $hasSubjectId = is_string($subjectId) && trim($subjectId) !== '';

        // Require strictly one of persona or subjectId.
        if ($hasPersona === $hasSubjectId) {
            return $this->error(
                FormErrorCode::PreviewInvalidTarget,
                'Specify exactly one of persona or subjectId.',
                422,
            );
        }

        if ($hasPersona) {
            $personaKey = trim((string) $persona);
            if ($personaKey !== 'guest' && ! $this->previewRegistry->hasPersona($personaKey)) {
                return $this->error(
                    FormErrorCode::PreviewSubjectNotFound,
                    "Preview persona [{$personaKey}] is not registered.",
                    404,
                );
            }

            $subject = $personaKey === 'guest' ? null : $this->previewRegistry->resolvePersona($personaKey);
            $target = new PreviewTarget(kind: 'persona', key: $personaKey, label: ucfirst($personaKey));
        } else {
            if ($this->config->get('form-builder.dev_tooling.preview_as.allow_real_users', true) !== true) {
                return $this->error(
                    FormErrorCode::PreviewForbidden,
                    'Previewing as real users is disabled.',
                    403,
                );
            }

            $id = trim((string) $subjectId);
            $subject = $this->previewRegistry->resolveSubject($id);
            if ($subject === null) {
                return $this->error(
                    FormErrorCode::PreviewSubjectNotFound,
                    'Preview subject was not found.',
                    404,
                );
            }

            $viewerTenant = $this->tenantContext->resolveNormalized($request, enforceStrict: false);
            if ($viewerTenant !== null && ! $this->subjectMatchesTenant($subject, $viewerTenant)) {
                return $this->error(
                    FormErrorCode::PreviewForbidden,
                    'Cannot preview as a subject belonging to another tenant.',
                    403,
                );
            }

            $target = new PreviewTarget(kind: 'subject', key: $id, label: "User #{$id}");
        }

        /** @var array<string, mixed> $values */
        $values = is_array($request->input('values')) ? $request->input('values') : [];
        $form = $this->formRegistry->resolve($formKey);

        $result = $this->previewer->preview(
            form: $form,
            subject: $subject,
            values: $values,
            target: $target,
            request: $request,
            viewer: $viewer instanceof Authenticatable ? $viewer : null,
            ownerKey: $context->ownerKey,
        );

        return new JsonResponse($result->toArray(), 200, self::SECURITY_HEADERS);
    }

    public function subjects(Request $request, string $formKey): JsonResponse
    {
        if (! $this->isPreviewEnabled()) {
            return new JsonResponse(['message' => 'Not found.'], 404, self::SECURITY_HEADERS);
        }

        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload) {
            return $this->error(
                FormErrorCode::InvalidContextToken,
                'The form context token is invalid or has expired.',
                403,
            );
        }

        $viewer = $request->user();
        if (! $this->isViewerAuthorized($viewer instanceof Authenticatable ? $viewer : null)) {
            return $this->error(
                FormErrorCode::PreviewForbidden,
                'You are not authorized to search preview subjects.',
                403,
            );
        }

        if (! $this->formRegistry->hasForm($formKey)) {
            return $this->error(FormErrorCode::FormNotFound, 'Form not found.', 404);
        }

        if ($this->config->get('form-builder.dev_tooling.preview_as.allow_real_users', true) !== true) {
            return $this->error(
                FormErrorCode::PreviewForbidden,
                'Previewing as real users is disabled.',
                403,
            );
        }

        if (! $this->previewRegistry->hasSubjectSearcher()) {
            return $this->error(
                FormErrorCode::PreviewSearchUnavailable,
                'No preview subject search resolver is registered.',
                404,
            );
        }

        $search = $request->query('search', '');
        $searchText = is_string($search) ? mb_substr(trim($search), 0, 120, 'UTF-8') : '';
        $pageRaw = $request->query('page', 1);
        $page = is_numeric($pageRaw) ? max(1, (int) $pageRaw) : 1;

        $found = $this->previewRegistry->searchSubjects($searchText, $page);

        return new JsonResponse([
            'data' => $found['data'],
            'meta' => [
                'has_more' => $found['has_more'],
            ],
        ], 200, self::SECURITY_HEADERS);
    }

    /**
     * Hard-block production regardless of config flags.
     */
    private function isPreviewEnabled(): bool
    {
        $env = DevToolsGate::currentEnvironment($this->container);
        if ($env === '' || in_array(strtolower($env), DevToolsGate::FORBIDDEN_ENVIRONMENTS, true)) {
            return false;
        }

        if (! DevToolsGate::isInspectorEnabled($this->container)) {
            return false;
        }

        if ($this->config->get('form-builder.dev_tooling.preview_as.enabled', false) !== true) {
            return false;
        }

        $rawEnvs = $this->config->get('form-builder.dev_tooling.preview_as.environments', DevToolsGate::DEFAULT_ENVIRONMENTS);
        if (! is_array($rawEnvs)) {
            return false;
        }

        foreach ($rawEnvs as $allowed) {
            if (! is_string($allowed)) {
                continue;
            }
            $trimmed = trim($allowed);
            if ($trimmed === '' || in_array(strtolower($trimmed), DevToolsGate::FORBIDDEN_ENVIRONMENTS, true)) {
                continue;
            }
            if ($trimmed === $env) {
                return true;
            }
        }

        return false;
    }

    private function isViewerAuthorized(?Authenticatable $viewer): bool
    {
        if ($viewer === null || $this->gate === null) {
            return false;
        }

        $ability = $this->config->get('form-builder.dev_tooling.preview_as.ability', 'viewFormBuilderPreviewAs');
        if (! is_string($ability) || trim($ability) === '') {
            return false;
        }

        return $this->gate->forUser($viewer)->allows(trim($ability));
    }

    private function subjectMatchesTenant(Authenticatable $subject, string $viewerTenant): bool
    {
        if (method_exists($subject, 'getTenantId')) {
            $subjectTenant = $subject->getTenantId();

            return is_scalar($subjectTenant) && hash_equals($viewerTenant, (string) $subjectTenant);
        }

        if (method_exists($subject, 'getAttribute')) {
            $subjectTenant = $subject->getAttribute('tenant_id');
            if ($subjectTenant === null) {
                return false;
            }

            return is_scalar($subjectTenant) && hash_equals($viewerTenant, (string) $subjectTenant);
        }

        if (property_exists($subject, 'tenant_id')) {
            $subjectTenant = $subject->tenant_id;

            return is_scalar($subjectTenant) && hash_equals($viewerTenant, (string) $subjectTenant);
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function error(FormErrorCode $code, string $message, int $status, array $details = []): JsonResponse
    {
        $payload = [
            'message' => $message,
            'code' => $code->value,
        ];

        if ($details !== []) {
            $payload['details'] = $details;
        }

        return new JsonResponse($payload, $status, self::SECURITY_HEADERS);
    }
}

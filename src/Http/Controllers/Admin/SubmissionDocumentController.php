<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Admin;

use Eidos\Forms\Documents\DocumentGenerator;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormGeneratedDocument;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class SubmissionDocumentController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly DocumentGenerator $documents,
        private readonly FormBuilderRegistry $registry,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function download(Request $request, string $formKey, string $submission, string $document): Response
    {
        if (! $this->isDocumentsEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Documents are disabled.', Response::HTTP_NOT_FOUND);
        }

        $authorized = $this->authorizeAndScope($request, 'view', 'form-builder.inbox.view');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;

        $submissionModel = $this->findScopedSubmission($formKey, $submission, $tenantId);
        if ($submissionModel === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested submission could not be found.', Response::HTTP_NOT_FOUND);
        }

        $docModel = FormGeneratedDocument::query()
            ->forTenant($tenantId)
            ->where('submission_id', $submissionModel->id)
            ->whereKey($document)
            ->first();

        if (! $docModel instanceof FormGeneratedDocument) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested document could not be found.', Response::HTTP_NOT_FOUND);
        }

        if (! $docModel->isCompleted()) {
            return $this->errorResponse(
                FormErrorCode::DocumentNotReady,
                'This document is not ready for download yet.',
                Response::HTTP_CONFLICT,
            );
        }

        $disk = $docModel->disk ?? 'local';
        $path = $docModel->path ?? '';
        $storage = Storage::disk($disk);
        if (! $storage->exists($path)) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The stored document file could not be found.', Response::HTTP_NOT_FOUND);
        }

        $stream = $storage->readStream($path);
        if (! is_resource($stream)) {
            return $this->errorResponse(FormErrorCode::ServerError, 'Unable to read stored document file.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $safeFilename = $this->sanitizeDownloadFilename($docModel->filename);

        return new StreamedResponse(
            static function () use ($stream): void {
                try {
                    fpassthru($stream);
                } finally {
                    fclose($stream);
                }
            },
            Response::HTTP_OK,
            [
                ...self::SECURITY_HEADERS,
                'Content-Type' => $docModel->mime !== '' ? $docModel->mime : 'application/octet-stream',
                'Content-Disposition' => 'attachment; filename="'.$safeFilename.'"',
            ],
        );
    }

    public function regenerate(Request $request, string $formKey, string $submission, string $templateKey): JsonResponse
    {
        if (! $this->isDocumentsEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Documents are disabled.', Response::HTTP_NOT_FOUND);
        }

        $authorized = $this->authorizeAndScope($request, 'manage', 'form-builder.inbox.manage');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;

        $submissionModel = $this->findScopedSubmission($formKey, $submission, $tenantId);
        if ($submissionModel === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested submission could not be found.', Response::HTTP_NOT_FOUND);
        }

        $form = $this->resolveForm($submissionModel, $formKey);
        if ($form === null) {
            return $this->errorResponse(FormErrorCode::ValidationFailed, 'The form definition for this submission is unavailable.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $template = $this->documents->resolveTemplate($form, $templateKey);
        if ($template === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested document template is not configured on this form.', Response::HTTP_NOT_FOUND);
        }

        $document = $this->documents->enqueue($submissionModel, $template);

        return new JsonResponse([
            'document' => $document->toSummaryArray(label: $template->getLabel()),
        ], Response::HTTP_ACCEPTED, self::SECURITY_HEADERS);
    }

    private function findScopedSubmission(string $formKey, string $submissionId, ?string $tenantId): ?FormSubmission
    {
        $record = FormSubmission::query()
            ->forTenant($tenantId)
            ->where('form_key', $formKey)
            ->whereKey($submissionId)
            ->first();

        return $record instanceof FormSubmission ? $record : null;
    }

    private function resolveForm(FormSubmission $submission, string $formKey): ?AbstractForm
    {
        try {
            if ($submission->form_class !== null && $submission->form_class !== '') {
                return $submission->form();
            }

            if ($this->registry->hasForm($formKey)) {
                return $this->registry->resolve($formKey);
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    private function sanitizeDownloadFilename(string $filename): string
    {
        $clean = preg_replace('/[^\x20-\x7E]+|["\\\\\/;\r\n]+/', '-', $filename);
        $trimmed = is_string($clean) ? trim($clean, ' .-') : '';

        return $trimmed !== '' ? $trimmed : 'document';
    }

    /**
     * @return array{0: Authenticatable, 1: string|null}|JsonResponse
     */
    private function authorizeAndScope(Request $request, string $abilityKey, string $defaultAbility): array|JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->errorResponse(FormErrorCode::Unauthenticated, 'Authentication is required.', Response::HTTP_UNAUTHORIZED);
        }

        $ability = $this->resolveAbility($abilityKey, $defaultAbility);
        if (! Gate::forUser($user)->allows($ability)) {
            return new JsonResponse([
                'error' => FormErrorCode::MissingAbility->value,
                'code' => FormErrorCode::MissingAbility->value,
                'message' => 'You do not have permission to perform this inbox action.',
                'details' => ['ability' => $ability],
            ], Response::HTTP_FORBIDDEN, self::SECURITY_HEADERS);
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        return [$user, $tenantId];
    }

    private function isDocumentsEnabled(): bool
    {
        return $this->container->bound('config')
            && $this->container->make('config')->get('form-builder.documents.enabled', false) === true;
    }

    private function resolveAbility(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $configured = $this->container->make('config')->get("form-builder.admin.abilities.inbox.{$key}", $default);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : $default;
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

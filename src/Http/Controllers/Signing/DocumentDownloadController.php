<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Signing;

use Eidos\Forms\Documents\DocumentGenerator;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormGeneratedDocument;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Serves temporary-signed submitter document downloads scoped to `form_key`, `tenant_id`,
 * `status = 'completed'`, and `DocumentTemplate::isDownloadableBySubmitter()`.
 */
final class DocumentDownloadController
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

    public function __invoke(Request $request, string $formKey, string $document): Response
    {
        if (! $this->container->bound('config') || $this->container->make('config')->get('form-builder.documents.enabled', false) !== true) {
            return new JsonResponse([
                'error' => FormErrorCode::FormNotFound->value,
                'code' => FormErrorCode::FormNotFound->value,
                'message' => 'Document downloads are disabled.',
            ], Response::HTTP_NOT_FOUND, self::SECURITY_HEADERS);
        }

        if (! $request->hasValidSignature()) {
            return $this->forbiddenResponse();
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException) {
            return $this->forbiddenResponse();
        }

        $docModel = FormGeneratedDocument::query()
            ->forTenant($tenantId)
            ->whereKey($document)
            ->first();

        if (! $docModel instanceof FormGeneratedDocument || $docModel->submission_id === null) {
            return $this->forbiddenResponse();
        }

        if ($docModel->status !== FormGeneratedDocument::STATUS_COMPLETED || ! $docModel->isCompleted()) {
            return $this->forbiddenResponse();
        }

        $submission = FormSubmission::query()
            ->forTenant($tenantId)
            ->where('form_key', $formKey)
            ->whereKey($docModel->submission_id)
            ->first();

        if (! $submission instanceof FormSubmission) {
            return $this->forbiddenResponse();
        }

        $form = $this->resolveForm($submission, $formKey);
        if ($form === null) {
            return $this->forbiddenResponse();
        }

        $template = $this->documents->resolveTemplate($form, $docModel->template_key);
        if ($template === null || ! $template->isDownloadableBySubmitter()) {
            return $this->forbiddenResponse();
        }

        $storage = Storage::disk($docModel->disk ?? 'local');
        $path = $docModel->path ?? '';
        if (! $storage->exists($path)) {
            return new JsonResponse([
                'error' => FormErrorCode::RecordNotFound->value,
                'code' => FormErrorCode::RecordNotFound->value,
                'message' => 'The requested document could not be found.',
            ], Response::HTTP_NOT_FOUND, self::SECURITY_HEADERS);
        }

        $stream = $storage->readStream($path);
        if (! is_resource($stream)) {
            return new JsonResponse([
                'error' => FormErrorCode::ServerError->value,
                'code' => FormErrorCode::ServerError->value,
                'message' => 'Unable to read the requested document.',
            ], Response::HTTP_INTERNAL_SERVER_ERROR, self::SECURITY_HEADERS);
        }

        $safeFilename = preg_replace('/[^\x20-\x7E]+|["\\\\\/;\r\n]+/', '-', $docModel->filename) ?: 'document';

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

    private function forbiddenResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => FormErrorCode::Forbidden->value,
            'code' => FormErrorCode::Forbidden->value,
            'message' => 'This download link is invalid or has expired.',
        ], Response::HTTP_FORBIDDEN, self::SECURITY_HEADERS);
    }
}

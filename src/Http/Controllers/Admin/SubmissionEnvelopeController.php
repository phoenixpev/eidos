<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Admin;

use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormGeneratedDocument;
use Eidos\Forms\Models\FormSigningEnvelope;
use Eidos\Forms\Models\FormSigningSigner;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Signing\DeclinePolicy;
use Eidos\Forms\Signing\EnvelopeService;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class SubmissionEnvelopeController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly EnvelopeService $envelopes,
        private readonly FormBuilderRegistry $registry,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function index(Request $request, string $formKey, string $submission): JsonResponse
    {
        if (! $this->isSigningEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Signing is disabled.', Response::HTTP_NOT_FOUND);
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

        $form = $this->resolveForm($submissionModel, $formKey);

        $rows = FormSigningEnvelope::query()
            ->forTenant($tenantId)
            ->where('submission_id', $submissionModel->id)
            ->with('signers')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $data = [];
        foreach ($rows as $row) {
            $data[] = $this->formatEnvelopeSummary($row, $form, $formKey, $submissionModel->id);
        }

        return new JsonResponse(['data' => $data], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function void(Request $request, string $formKey, string $submission, string $envelope): JsonResponse
    {
        if (! $this->isSigningEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Signing is disabled.', Response::HTTP_NOT_FOUND);
        }

        $authorized = $this->authorizeAndScope($request, 'transition', 'form-builder.inbox.transition');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;

        $submissionModel = $this->findScopedSubmission($formKey, $submission, $tenantId);
        if ($submissionModel === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested submission could not be found.', Response::HTTP_NOT_FOUND);
        }

        $envelopeModel = FormSigningEnvelope::query()
            ->forTenant($tenantId)
            ->where('submission_id', $submissionModel->id)
            ->whereKey($envelope)
            ->first();

        if (! $envelopeModel instanceof FormSigningEnvelope) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested signing envelope could not be found.', Response::HTTP_NOT_FOUND);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'A valid void reason is required.',
                'details' => ['errors' => $validator->errors()->toArray()],
            ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
        }

        try {
            $voided = $this->envelopes->void(
                envelope: $envelopeModel,
                reason: $request->string('reason')->toString(),
                actor: $user,
                ip: $request->ip(),
                userAgent: $request->userAgent(),
            );
        } catch (FormBuilderException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $voided->load('signers');
        $form = $this->resolveForm($submissionModel, $formKey);

        return new JsonResponse([
            'envelope' => $this->formatEnvelopeSummary($voided, $form, $formKey, $submissionModel->id),
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function resend(Request $request, string $formKey, string $submission, string $envelope, string $signer): JsonResponse
    {
        if (! $this->isSigningEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Signing is disabled.', Response::HTTP_NOT_FOUND);
        }

        $authorized = $this->authorizeAndScope($request, 'transition', 'form-builder.inbox.transition');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;

        $submissionModel = $this->findScopedSubmission($formKey, $submission, $tenantId);
        if ($submissionModel === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested submission could not be found.', Response::HTTP_NOT_FOUND);
        }

        $signerModel = $this->findScopedSigner($submissionModel->id, $envelope, $signer, $tenantId);
        if ($signerModel === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested signer could not be found.', Response::HTTP_NOT_FOUND);
        }

        try {
            $this->envelopes->resend($signerModel, $user);
        } catch (FormBuilderException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        return new JsonResponse(['status' => 'queued'], Response::HTTP_ACCEPTED, self::SECURITY_HEADERS);
    }

    public function reassign(Request $request, string $formKey, string $submission, string $envelope, string $signer): JsonResponse
    {
        if (! $this->isSigningEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Signing is disabled.', Response::HTTP_NOT_FOUND);
        }

        $authorized = $this->authorizeAndScope($request, 'transition', 'form-builder.inbox.transition');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;

        $submissionModel = $this->findScopedSubmission($formKey, $submission, $tenantId);
        if ($submissionModel === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested submission could not be found.', Response::HTTP_NOT_FOUND);
        }

        $signerModel = $this->findScopedSigner($submissionModel->id, $envelope, $signer, $tenantId);
        if ($signerModel === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested signer could not be found.', Response::HTTP_NOT_FOUND);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'email' => ['required', 'string', 'email', 'max:320'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'A valid signer name and email are required.',
                'details' => ['errors' => $validator->errors()->toArray()],
            ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
        }

        try {
            $updatedEnvelope = $this->envelopes->reassign(
                signer: $signerModel,
                email: $request->string('email')->toString(),
                name: $request->string('name')->toString(),
                actor: $user,
            );
        } catch (FormBuilderException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $updatedEnvelope->load('signers');
        $form = $this->resolveForm($submissionModel, $formKey);

        return new JsonResponse([
            'envelope' => $this->formatEnvelopeSummary($updatedEnvelope, $form, $formKey, $submissionModel->id),
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function certificate(Request $request, string $formKey, string $submission, string $envelope): Response
    {
        if (! $this->isSigningEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Signing is disabled.', Response::HTTP_NOT_FOUND);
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

        $envelopeModel = FormSigningEnvelope::query()
            ->forTenant($tenantId)
            ->where('submission_id', $submissionModel->id)
            ->whereKey($envelope)
            ->first();

        if (! $envelopeModel instanceof FormSigningEnvelope) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested signing envelope could not be found.', Response::HTTP_NOT_FOUND);
        }

        $certificateId = $envelopeModel->certificate_document_id;
        if ($certificateId === null || $certificateId === '') {
            return $this->errorResponse(
                FormErrorCode::DocumentNotReady,
                'The completion certificate is not ready yet.',
                Response::HTTP_CONFLICT,
            );
        }

        $doc = FormGeneratedDocument::query()
            ->forTenant($tenantId)
            ->whereKey($certificateId)
            ->first();

        if (! $doc instanceof FormGeneratedDocument || ! $doc->isCompleted()) {
            return $this->errorResponse(
                FormErrorCode::DocumentNotReady,
                'The completion certificate is not ready yet.',
                Response::HTTP_CONFLICT,
            );
        }

        $storage = Storage::disk($doc->disk ?? 'local');
        $path = $doc->path ?? '';
        if (! $storage->exists($path)) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The completion certificate file could not be found.', Response::HTTP_NOT_FOUND);
        }

        $stream = $storage->readStream($path);
        if (! is_resource($stream)) {
            return $this->errorResponse(FormErrorCode::ServerError, 'Unable to read completion certificate.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $safeFilename = preg_replace('/[^\x20-\x7E]+|["\\\\\/;\r\n]+/', '-', $doc->filename) ?: 'certificate.pdf';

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
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$safeFilename.'"',
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function formatEnvelopeSummary(
        FormSigningEnvelope $envelope,
        ?AbstractForm $form,
        string $formKey,
        string $submissionId,
    ): array {
        $definition = $form !== null ? $this->envelopes->resolveEnvelopeDefinition($form, $envelope->baseEnvelopeKey()) : null;
        $allowReassignOnDeclined = $definition?->getDeclinePolicy() === DeclinePolicy::NotifyOwner
            && ! str_contains($envelope->envelope_key, FormSigningEnvelope::CLOSED_MARKER);

        $certificateUrl = null;
        if ($envelope->certificate_document_id !== null && $this->container->bound('router') && $this->container->make('router')->has('form-builder.admin.envelopes.certificate')) {
            $certificateUrl = URL::route('form-builder.admin.envelopes.certificate', [
                'formKey' => $formKey,
                'submission' => $submissionId,
                'envelope' => $envelope->id,
            ]);
        }

        $finalDocUrl = null;
        if ($envelope->final_document_id !== null && $this->container->bound('router') && $this->container->make('router')->has('form-builder.admin.documents.download')) {
            $finalDocUrl = URL::route('form-builder.admin.documents.download', [
                'formKey' => $formKey,
                'submission' => $submissionId,
                'document' => $envelope->final_document_id,
            ]);
        }

        return $envelope->toSummaryArray(
            label: $definition?->getLabel(),
            roleLabels: $definition?->getRoleLabels() ?? [],
            certificateUrl: $certificateUrl,
            finalDocumentUrl: $finalDocUrl,
            allowReassignOnDeclined: $allowReassignOnDeclined,
        );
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

    private function findScopedSigner(string $submissionId, string $envelopeId, string $signerId, ?string $tenantId): ?FormSigningSigner
    {
        $envelopeExists = FormSigningEnvelope::query()
            ->forTenant($tenantId)
            ->where('submission_id', $submissionId)
            ->whereKey($envelopeId)
            ->exists();

        if (! $envelopeExists) {
            return null;
        }

        $signer = FormSigningSigner::query()
            ->forTenant($tenantId)
            ->where('envelope_id', $envelopeId)
            ->whereKey($signerId)
            ->first();

        return $signer instanceof FormSigningSigner ? $signer : null;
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

    private function isSigningEnabled(): bool
    {
        return $this->container->bound('config')
            && $this->container->make('config')->get('form-builder.signing.enabled', false) === true;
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

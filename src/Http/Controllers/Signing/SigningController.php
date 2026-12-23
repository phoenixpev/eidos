<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Signing;

use Carbon\CarbonImmutable;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Models\FormGeneratedDocument;
use Eidos\Forms\Models\FormSigningEnvelope;
use Eidos\Forms\Models\FormSigningSigner;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Signing\EnvelopeService;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Workflows\Resolvers\AbilityApproverResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Inertia\Inertia;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class SigningController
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
        private readonly SchemaSerializer $serializer,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    /**
     * Scanner-safe GET `/sign/{token}` interstitial — NEVER mutates state.
     */
    public function start(Request $request, string $formKey, #[SensitiveParameter] string $token): Response
    {
        if (! $this->isSigningEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Signing is disabled.', Response::HTTP_NOT_FOUND);
        }

        $tenantId = $this->resolveTenantOrNull($request);
        $preview = $this->envelopes->previewToken($formKey, $token, $tenantId);

        $envelopeLabel = 'Document to sign';
        $senderLabel = Str::headline($formKey);
        if ($preview !== null) {
            $form = $this->resolveFormBySubmission($preview['envelope']->submission_id, $formKey, $tenantId);
            $definition = $form !== null ? $this->envelopes->resolveEnvelopeDefinition($form, $preview['envelope']->baseEnvelopeKey()) : null;
            $envelopeLabel = $definition?->getLabel() ?? $preview['envelope']->baseEnvelopeKey();
        }

        $response = Inertia::render('FormBuilder/Signing/Start', [
            'formKey' => $formKey,
            'envelopeLabel' => $envelopeLabel,
            'senderLabel' => $senderLabel,
        ])->toResponse($request);

        return $this->applySecurityHeaders($response);
    }

    /**
     * POST `/sign/{token}` — validates token, records `viewed` once, binds session selector, redirects 303.
     */
    public function open(Request $request, string $formKey, #[SensitiveParameter] string $token): Response
    {
        if (! $this->isSigningEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Signing is disabled.', Response::HTTP_NOT_FOUND);
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException) {
            return $this->unavailableRedirect($request, 'invalid');
        }

        $outcome = $this->envelopes->openSession($formKey, $token, $tenantId, $request);
        if (! $outcome['ok'] || ! $outcome['signer'] instanceof FormSigningSigner) {
            return $this->unavailableRedirect($request, $outcome['reason'] ?? 'invalid');
        }

        $url = $this->container->bound('router') && $this->container->make('router')->has('form-builder.signing.show')
            ? URL::route('form-builder.signing.show', ['formKey' => $formKey, 'signer' => $outcome['signer']->id])
            : '/'.$this->routePrefix().'/'.rawurlencode($formKey).'/signing/'.rawurlencode($outcome['signer']->id);

        return $this->applySecurityHeaders(new RedirectResponse($url, Response::HTTP_SEE_OTHER));
    }

    /**
     * GET `/signing/{signer}` — renders signing session with read-only submission view, document URL,
     * signer sub-form, and context token carrying `envelopeId`, `signerId`, and `contentHash`.
     */
    public function show(Request $request, string $formKey, string $signer): Response
    {
        if (! $this->isSigningEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Signing is disabled.', Response::HTTP_NOT_FOUND);
        }

        $resolved = $this->resolveAuthorizedSession($request, $formKey, $signer);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$envelope, $signerModel, $submission, $form] = $resolved;
        $definition = $form !== null ? $this->envelopes->resolveEnvelopeDefinition($form, $envelope->baseEnvelopeKey()) : null;

        $documentUrl = null;
        if ($envelope->frozen_document_id !== null && $this->container->bound('router') && $this->container->make('router')->has('form-builder.signing.document')) {
            $documentUrl = URL::route('form-builder.signing.document', ['formKey' => $formKey, 'signer' => $signerModel->id]);
        }

        $contextToken = null;
        $submissionView = null;
        $signerForm = null;

        if ($form !== null) {
            $previousMode = $form->getConfig()->getMode();
            $form->mode(FormMode::View);
            try {
                $submissionView = $this->serializer->serialize($form, request: $request, encryptHistory: false);
            } finally {
                $form->mode($previousMode);
            }

            $issuedAt = CarbonImmutable::now('UTC')->getTimestamp();
            $ttlMinutes = max(5, (int) $this->readIntConfig('form-builder.security.context_ttl_minutes', 240));
            $expiresAt = min(
                $issuedAt + ($ttlMinutes * 60),
                $envelope->expires_at->getTimestamp(),
            );

            $payload = new ContextTokenPayload(
                v: 1,
                purpose: 'form',
                formClass: $form::class,
                formId: $form->id(),
                version: $form->version(),
                subjectType: $submission->subject_type,
                subjectId: $submission->subject_id,
                tenantId: $submission->tenant_id,
                ownerKey: ContextSigner::resolveOwnerKey($request),
                idempotencyKey: (string) Str::ulid(),
                optimisticLockHash: null,
                allowedProviders: [],
                allowedUploads: [],
                issuedAt: $issuedAt,
                expiresAt: $expiresAt,
                schemaHash: $submission->schema_hash !== '' ? $submission->schema_hash : null,
                submissionId: $submission->id,
                envelopeId: $envelope->id,
                signerId: $signerModel->id,
                contentHash: $envelope->content_hash,
            );
            $contextToken = ContextSigner::issue($payload);
            $signerForm = ['contextToken' => $contextToken, 'role' => $signerModel->role];
        }

        $signerName = '';
        try {
            $rawName = $signerModel->getAttribute('name');
            $signerName = is_string($rawName) ? $rawName : '';
        } catch (Throwable) {
            $signerName = '';
        }

        $response = Inertia::render('FormBuilder/Signing/Sign', [
            'signing' => [
                'envelope' => [
                    'label' => $definition?->getLabel() ?? $envelope->baseEnvelopeKey(),
                    'expiresAt' => $envelope->expires_at->setTimezone('UTC')->toIso8601String(),
                    'contentHash' => $envelope->content_hash,
                ],
                'signer' => [
                    'role' => $signerModel->role,
                    'label' => $definition?->getRoleLabels()[$signerModel->role] ?? $signerModel->role,
                    'name' => $signerName,
                ],
                'documentUrl' => $documentUrl,
                'submissionView' => $submissionView,
                'signerForm' => $signerForm,
                'contextToken' => $contextToken,
                'consentText' => $this->envelopes->resolveConsentText(),
                'declineReasonRequired' => $definition?->isDeclineReasonRequired() ?? false,
            ],
        ])->toResponse($request);

        return $this->applySecurityHeaders($response);
    }

    /**
     * GET `/signing/{signer}/document` — streams the frozen unsigned PDF inline for session-bound signers.
     */
    public function document(Request $request, string $formKey, string $signer): Response
    {
        if (! $this->isSigningEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Signing is disabled.', Response::HTTP_NOT_FOUND);
        }

        $resolved = $this->resolveAuthorizedSession($request, $formKey, $signer);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$envelope] = $resolved;
        $frozenId = $envelope->frozen_document_id;
        if ($frozenId === null || $frozenId === '') {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'No document is attached to this signing request.', Response::HTTP_NOT_FOUND);
        }

        $doc = FormGeneratedDocument::query()
            ->forTenant($envelope->tenant_id)
            ->whereKey($frozenId)
            ->first();

        if (! $doc instanceof FormGeneratedDocument || ! $doc->isCompleted()) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The signing document could not be found.', Response::HTTP_NOT_FOUND);
        }

        $storage = Storage::disk($doc->disk ?? 'local');
        $path = $doc->path ?? '';
        if (! $storage->exists($path)) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The signing document file is missing.', Response::HTTP_NOT_FOUND);
        }

        $stream = $storage->readStream($path);
        if (! is_resource($stream)) {
            return $this->errorResponse(FormErrorCode::ServerError, 'Unable to read signing document.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $safeFilename = preg_replace('/[^\x20-\x7E]+|["\\\\\/;\r\n]+/', '-', $doc->filename) ?: 'document.pdf';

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
                'Content-Disposition' => 'inline; filename="'.$safeFilename.'"',
            ],
        );
    }

    /**
     * POST `/signing/{signer}` — verifies context token claims, consent, and signs under envelope lock.
     */
    public function sign(Request $request, string $formKey, string $signer): Response
    {
        if (! $this->isSigningEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Signing is disabled.', Response::HTTP_NOT_FOUND);
        }

        $resolved = $this->resolveAuthorizedSession($request, $formKey, $signer);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$envelope, $signerModel, , $form] = $resolved;
        if ($form === null) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'The form definition for this signing request is unavailable.', Response::HTTP_NOT_FOUND);
        }

        $context = $this->verifyContextClaims($request, $envelope, $signerModel);
        if ($context instanceof JsonResponse) {
            return $context;
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'values' => ['nullable', 'array'],
            'consent' => ['required', 'boolean'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The submitted signing payload is invalid.',
                'details' => ['errors' => $validator->errors()->toArray()],
            ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
        }

        if (! $request->boolean('consent')) {
            return $this->errorResponse(
                FormErrorCode::ConsentRequired,
                'You must accept the electronic signature consent statement before signing.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $rawValues = $request->input('values', []);
        /** @var array<string, mixed> $values */
        $values = is_array($rawValues) ? $rawValues : [];

        try {
            $this->envelopes->sign(
                signer: $signerModel,
                form: $form,
                values: $values,
                consent: true,
                expectedContentHash: $context->contentHash ?? '',
                request: $request,
                otpVerified: $request->attributes->get('form_builder_signer_otp_verified', false) === true,
            );
        } catch (FormBuilderException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $response = Inertia::render('FormBuilder/Signing/Done', [
            'formKey' => $formKey,
            'envelopeKey' => $envelope->baseEnvelopeKey(),
        ])->toResponse($request);

        return $this->applySecurityHeaders($response);
    }

    /**
     * POST `/signing/{signer}/decline` — verifies context token claims and declines under envelope lock.
     */
    public function decline(Request $request, string $formKey, string $signer): Response
    {
        if (! $this->isSigningEnabled()) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Signing is disabled.', Response::HTTP_NOT_FOUND);
        }

        $resolved = $this->resolveAuthorizedSession($request, $formKey, $signer);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$envelope, $signerModel, , $form] = $resolved;
        if ($form === null) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'The form definition for this signing request is unavailable.', Response::HTTP_NOT_FOUND);
        }

        $context = $this->verifyContextClaims($request, $envelope, $signerModel);
        if ($context instanceof JsonResponse) {
            return $context;
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The decline reason must not exceed 2000 characters.',
                'details' => ['errors' => $validator->errors()->toArray()],
            ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
        }

        $rawReason = $request->input('reason');
        $reason = is_string($rawReason) ? $rawReason : null;

        try {
            $this->envelopes->decline(
                signer: $signerModel,
                form: $form,
                reason: $reason,
                expectedContentHash: $context->contentHash ?? '',
                request: $request,
                otpVerified: $request->attributes->get('form_builder_signer_otp_verified', false) === true,
            );
        } catch (FormBuilderException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $response = Inertia::render('FormBuilder/Signing/Declined', [
            'formKey' => $formKey,
            'envelopeKey' => $envelope->baseEnvelopeKey(),
        ])->toResponse($request);

        return $this->applySecurityHeaders($response);
    }

    /**
     * @return array{0: FormSigningEnvelope, 1: FormSigningSigner, 2: FormSubmission, 3: AbstractForm|null}|JsonResponse
     */
    private function resolveAuthorizedSession(Request $request, string $formKey, string $signerId): array|JsonResponse
    {
        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException) {
            return $this->errorResponse(FormErrorCode::InvalidTenantContext, 'Invalid tenant context.', Response::HTTP_FORBIDDEN);
        }

        $signer = FormSigningSigner::query()
            ->forTenant($tenantId)
            ->whereKey($signerId)
            ->first();

        if (! $signer instanceof FormSigningSigner) {
            return $this->errorResponse(FormErrorCode::Forbidden, 'You are not authorized to access this signing session.', Response::HTTP_FORBIDDEN);
        }

        if (! $request->hasSession()) {
            return $this->errorResponse(FormErrorCode::Forbidden, 'A valid signing session is required.', Response::HTTP_FORBIDDEN);
        }

        $sessionSelector = $request->session()->get(EnvelopeService::sessionKey($signer->id));
        if (! is_string($sessionSelector) || ! is_string($signer->selector) || ! hash_equals($signer->selector, $sessionSelector)) {
            return $this->errorResponse(FormErrorCode::Forbidden, 'This signing session is invalid or has expired.', Response::HTTP_FORBIDDEN);
        }

        if ($signer->user_type !== null && $signer->user_id !== null) {
            $user = $request->user();
            if (! $user instanceof Authenticatable) {
                return $this->errorResponse(FormErrorCode::Unauthenticated, 'Authentication is required to sign this document.', Response::HTTP_UNAUTHORIZED);
            }

            $identity = AbilityApproverResolver::actorIdentity($user);
            if (! hash_equals($signer->user_type, $identity['type']) || ! hash_equals($signer->user_id, $identity['id'])) {
                return $this->errorResponse(FormErrorCode::Forbidden, 'You are not authorized to sign as this recipient.', Response::HTTP_FORBIDDEN);
            }
        }

        $envelope = FormSigningEnvelope::query()
            ->forTenant($tenantId)
            ->whereKey($signer->envelope_id)
            ->first();

        if (! $envelope instanceof FormSigningEnvelope) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested signing envelope could not be found.', Response::HTTP_NOT_FOUND);
        }

        $submission = FormSubmission::query()
            ->forTenant($tenantId)
            ->where('form_key', $formKey)
            ->whereKey($envelope->submission_id)
            ->first();

        if (! $submission instanceof FormSubmission) {
            return $this->errorResponse(FormErrorCode::Forbidden, 'You are not authorized to access this signing session.', Response::HTTP_FORBIDDEN);
        }

        $form = $this->resolveForm($submission, $formKey);

        return [$envelope, $signer, $submission, $form];
    }

    private function verifyContextClaims(
        Request $request,
        FormSigningEnvelope $envelope,
        FormSigningSigner $signer,
    ): ContextTokenPayload|JsonResponse {
        $payload = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $payload instanceof ContextTokenPayload) {
            return $this->errorResponse(FormErrorCode::InvalidContextToken, 'A valid form context token is required.', Response::HTTP_FORBIDDEN);
        }

        if (
            $payload->envelopeId !== $envelope->id
            || $payload->signerId !== $signer->id
            || ! is_string($payload->contentHash)
            || $payload->contentHash === ''
        ) {
            return $this->errorResponse(FormErrorCode::InvalidContextToken, 'The context token does not match this signing session.', Response::HTTP_FORBIDDEN);
        }

        return $payload;
    }

    private function unavailableRedirect(Request $request, string $reason): Response
    {
        $response = Inertia::render('FormBuilder/Signing/Unavailable', [
            'reason' => $reason,
        ])->toResponse($request);

        return $this->applySecurityHeaders($response);
    }

    private function resolveTenantOrNull(Request $request): ?string
    {
        try {
            return ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request, enforceStrict: false);
        } catch (InvalidTenantContextException) {
            return null;
        }
    }

    private function resolveFormBySubmission(string $submissionId, string $formKey, ?string $tenantId): ?AbstractForm
    {
        $submission = FormSubmission::query()
            ->forTenant($tenantId)
            ->where('form_key', $formKey)
            ->whereKey($submissionId)
            ->first();

        return $submission instanceof FormSubmission ? $this->resolveForm($submission, $formKey) : null;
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

    private function isSigningEnabled(): bool
    {
        return $this->container->bound('config')
            && $this->container->make('config')->get('form-builder.signing.enabled', false) === true;
    }

    private function routePrefix(): string
    {
        if (! $this->container->bound('config')) {
            return '_form-builder';
        }

        $prefix = $this->container->make('config')->get('form-builder.route_prefix', '_form-builder');

        return is_string($prefix) ? trim($prefix, '/') : '_form-builder';
    }

    private function readIntConfig(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $raw = $this->container->make('config')->get($key, $default);

        return is_numeric($raw) ? (int) $raw : $default;
    }

    private function applySecurityHeaders(Response $response): Response
    {
        foreach (self::SECURITY_HEADERS as $header => $value) {
            $response->headers->set($header, $value);
        }

        return $response;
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

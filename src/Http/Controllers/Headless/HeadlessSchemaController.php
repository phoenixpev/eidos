<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Headless;

use Carbon\CarbonImmutable;
use Eidos\Forms\Exceptions\FormClosedException;
use Eidos\Forms\Headless\HeadlessErrorResponse;
use Eidos\Forms\Headless\HeadlessLinks;
use Eidos\Forms\Headless\HeadlessRequestGuard;
use Eidos\Forms\Headless\HeadlessSchemaFormat;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class HeadlessSchemaController
{
    public function __construct(
        private readonly HeadlessRequestGuard $guard,
        private readonly SchemaSerializer $serializer,
    ) {}

    public function show(Request $request, string $formKey): JsonResponse
    {
        $prepared = $this->guard->prepare(
            request: $request,
            formKey: $formKey,
            requireContextToken: false,
            checkPayloadSize: false,
        );

        if ($prepared instanceof JsonResponse) {
            return $prepared;
        }

        $form = $prepared['form'];
        $headlessConfig = $prepared['headlessConfig'];
        $schemaFormat = $prepared['schemaFormat'];
        $tenantId = $prepared['tenantId'];
        $user = $prepared['user'];
        $config = $this->guard->resolveConfig();

        $subjectParam = $request->query('subject');
        if (is_string($subjectParam) && trim($subjectParam) !== '') {
            if ($headlessConfig->subjectResolver === null) {
                return HeadlessErrorResponse::make(
                    FormErrorCode::RecordNotFound,
                    'Subject resolution is not configured for this form.',
                    404,
                    schemaFormat: $schemaFormat,
                );
            }

            try {
                $subject = ($headlessConfig->subjectResolver)($request, trim($subjectParam));
            } catch (ModelNotFoundException) {
                return HeadlessErrorResponse::make(
                    FormErrorCode::RecordNotFound,
                    'The requested record could not be found.',
                    404,
                    schemaFormat: $schemaFormat,
                );
            } catch (HttpExceptionInterface $exception) {
                $status = $exception->getStatusCode();
                $code = $status === 403 ? FormErrorCode::Forbidden : FormErrorCode::RecordNotFound;

                return HeadlessErrorResponse::make(
                    $code,
                    $status === 403 ? 'You are not authorized to access this record.' : 'The requested record could not be found.',
                    $status,
                    schemaFormat: $schemaFormat,
                );
            } catch (Throwable) {
                return HeadlessErrorResponse::make(
                    FormErrorCode::Forbidden,
                    'You are not authorized to access this record.',
                    403,
                    schemaFormat: $schemaFormat,
                );
            }

            if (! $subject instanceof Model) {
                return HeadlessErrorResponse::make(
                    FormErrorCode::RecordNotFound,
                    'The requested record could not be found.',
                    404,
                    schemaFormat: $schemaFormat,
                );
            }

            $form->forRecord($subject);
        }

        $draftParam = $request->query('draft');
        $activeDraftId = is_string($draftParam) && trim($draftParam) !== '' && $form->getConfig()->draftsEnabled()
            ? trim($draftParam)
            : null;

        $ephemeralGuestRequest = $request;
        $mintedGuestTokenId = null;
        if ($headlessConfig->guest && $user === null && ! $request->hasSession()) {
            $mintedGuestTokenId = (string) Str::uuid();
            $ephemeralGuestRequest = $request->duplicate();
            $ephemeralGuestRequest->setLaravelSession(
                new Store('fb_headless_ephemeral', new ArraySessionHandler(1), $mintedGuestTokenId),
            );
        }

        try {
            $serialized = $this->serializer->serialize(
                form: $form,
                request: $ephemeralGuestRequest,
                activeDraftId: $activeDraftId,
                encryptHistory: false,
            );
        } catch (FormClosedException $exception) {
            return HeadlessErrorResponse::make(
                FormErrorCode::FormClosed,
                $exception->getMessage() !== '' ? $exception->getMessage() : 'This form is currently closed.',
                410,
                schemaFormat: $schemaFormat,
            );
        }

        $links = HeadlessLinks::forForm(
            formKey: $formKey,
            includeDrafts: $form->getConfig()->draftsEnabled(),
            config: $config,
        );

        $serialized['schemaFormat'] = $schemaFormat;
        $serialized['endpoint'] = [
            'url' => $links['submit'],
            'method' => 'POST',
        ];
        if (isset($serialized['validation']) && is_array($serialized['validation'])) {
            $serialized['validation']['endpoint'] = $links['validate'];
        } else {
            $serialized['validation'] = ['endpoint' => $links['validate']];
        }
        $serialized['contextRefreshEndpoint'] = $links['refresh'];

        // Re-issue contextToken with headless TTL and stateless guest owner binding when no session exists.
        $ttlMinutes = $this->guard->resolveContextTtlMinutes();
        $now = CarbonImmutable::now('UTC')->getTimestamp();
        $existingToken = is_string($serialized['contextToken'] ?? null) ? $serialized['contextToken'] : null;

        if ($existingToken !== null && $existingToken !== '') {
            $basePayload = $this->extractTokenPayloadOrNull($existingToken, $formKey, $tenantId, $ephemeralGuestRequest);
            if ($basePayload !== null) {
                $tokenId = $mintedGuestTokenId ?? $basePayload->tokenId ?? (string) Str::uuid();
                $ownerKey = ($headlessConfig->guest && $user === null)
                    ? HeadlessRequestGuard::GUEST_OWNER_PREFIX.$tokenId
                    : $basePayload->ownerKey;

                $headlessPayload = new ContextTokenPayload(
                    v: 1,
                    purpose: 'form',
                    formClass: $basePayload->formClass,
                    formId: $basePayload->formId,
                    version: $basePayload->version,
                    subjectType: $basePayload->subjectType,
                    subjectId: $basePayload->subjectId,
                    tenantId: $basePayload->tenantId,
                    ownerKey: $ownerKey,
                    idempotencyKey: $basePayload->idempotencyKey,
                    optimisticLockHash: $basePayload->optimisticLockHash,
                    allowedProviders: $basePayload->allowedProviders,
                    allowedUploads: $basePayload->allowedUploads,
                    issuedAt: $now,
                    expiresAt: $now + ($ttlMinutes * 60),
                    meta: [...$basePayload->meta, 'transport' => 'headless'],
                    allowedLookups: $basePayload->allowedLookups,
                    allowedCreateForms: $basePayload->allowedCreateForms,
                    tokenId: $tokenId,
                    schemaHash: $basePayload->schemaHash,
                    tz: $basePayload->tz,
                    submissionId: $basePayload->submissionId,
                    editGrant: $basePayload->editGrant,
                    offlineUntil: $basePayload->offlineUntil,
                    offlineMulti: $basePayload->offlineMulti,
                    authHash: $basePayload->authHash ?? ContextSigner::computeAuthHash($request),
                    invitationId: $basePayload->invitationId,
                    locked: $basePayload->locked,
                    seed: $basePayload->seed,
                    attemptId: $basePayload->attemptId,
                    vars: $basePayload->vars,
                    varsHash: $basePayload->varsHash,
                    envelopeId: $basePayload->envelopeId,
                    signerId: $basePayload->signerId,
                    contentHash: $basePayload->contentHash,
                    experiments: $basePayload->experiments,
                );

                $serialized['contextToken'] = ContextSigner::issue($headlessPayload);
            }
        }

        return new JsonResponse(
            [
                'schemaFormat' => $schemaFormat,
                'form' => $serialized,
                'links' => $links,
            ],
            200,
            [
                HeadlessSchemaFormat::HEADER => (string) $schemaFormat,
                'Cache-Control' => 'no-store',
                'Pragma' => 'no-cache',
            ],
        );
    }

    private function extractTokenPayloadOrNull(
        string $token,
        string $formKey,
        int|string|null $tenantId,
        Request $request,
    ): ?ContextTokenPayload {
        try {
            return ContextSigner::verify(
                token: $token,
                request: $request,
                expectedFormKey: $formKey,
                allowSchemaLoad: true,
                expectedTenantId: $tenantId,
                allowLocked: true,
            );
        } catch (Throwable) {
            return null;
        }
    }
}

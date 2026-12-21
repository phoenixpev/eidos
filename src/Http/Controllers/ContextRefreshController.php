<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;

final class ContextRefreshController
{
    public function __construct(
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function __invoke(Request $request, string $formKey): Response
    {
        if ($request->hasSession()) {
            $session = $request->session();
            if ($session instanceof Store) {
                // Keep flash data from a concurrent 302 submit intact for the follow-up GET.
                $session->reflash();
            }
        }

        $now = Carbon::now()->getTimestamp();

        try {
            $expectedTenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolve($request);
        } catch (InvalidTenantContextException) {
            return $this->errorResponse(
                errorCode: InvalidTenantContextException::ERROR_CODE,
                translationKey: 'form-builder::form-builder.errors.invalid_tenant_context',
                fallback: 'A valid tenant context is required for this form.',
                status: InvalidTenantContextException::STATUS_CODE,
                now: $now,
            );
        }

        $token = $this->extractToken($request);
        if ($token === '') {
            return $this->invalidContextResponse($now);
        }

        $candidate = $this->peekPayload($token);
        if ($candidate === null) {
            return $this->invalidContextResponse($now);
        }

        if ($candidate->purpose === 'preview' && hash_equals($formKey, $candidate->formId)) {
            return $this->errorResponse(
                errorCode: FormErrorCode::PreviewTokenReadOnly->value,
                translationKey: 'form-builder::form-builder.errors.preview_token_read_only',
                fallback: 'Preview tokens are read-only and cannot access this endpoint.',
                status: Response::HTTP_FORBIDDEN,
                now: $now,
            );
        }

        $expectedFormClass = $this->resolveExpectedFormClass($formKey, $candidate);
        if ($expectedFormClass === null) {
            return $this->invalidContextResponse($now);
        }

        try {
            $expectedOwnerKey = str_starts_with($candidate->ownerKey, ContextSigner::GUEST_LINK_PREFIX)
                ? $candidate->ownerKey
                : ContextSigner::resolveOwnerKey($request);

            $payload = ContextSigner::verifyForRefresh(
                token: $token,
                expectedFormClass: $expectedFormClass,
                expectedFormId: $formKey,
                expectedOwnerKey: $expectedOwnerKey,
                expectedTenantId: $expectedTenantId,
                graceMinutes: $this->refreshGraceMinutes(),
                request: $request,
            );
        } catch (InvalidContextTokenException $exception) {
            if ($exception->getMessage() === 'This guest link has already been used.') {
                return $this->errorResponse(
                    errorCode: FormErrorCode::GuestLinkConsumed->value,
                    translationKey: 'form-builder::form-builder.errors.guest_link_consumed',
                    fallback: 'This guest link has already been used.',
                    status: Response::HTTP_GONE,
                    now: $now,
                );
            }

            return $this->invalidContextResponse($now);
        }

        $form = $this->container->make($payload->formClass);
        if (! $form instanceof AbstractForm) {
            return $this->invalidContextResponse($now);
        }

        if (
            str_starts_with($payload->ownerKey, ContextSigner::GUEST_LINK_PREFIX)
            && ! $form->getConfig()->allowsGuestLinks()
        ) {
            return $this->errorResponse(
                errorCode: 'guest_link_disabled',
                translationKey: 'form-builder::form-builder.errors.guest_link_disabled',
                fallback: 'Guest links are not enabled for this form.',
                status: Response::HTTP_FORBIDDEN,
                now: $now,
            );
        }

        if ($payload->subjectType !== null && $payload->subjectId !== null) {
            if (! class_exists($payload->subjectType) || ! is_subclass_of($payload->subjectType, Model::class)) {
                return $this->recordNotFoundResponse($now);
            }

            /** @var class-string<Model> $subjectClass */
            $subjectClass = $payload->subjectType;
            $record = $subjectClass::query()->find($payload->subjectId);
            if (! $record instanceof Model) {
                return $this->recordNotFoundResponse($now);
            }

            $form->forRecord($record);
        }

        $request->attributes->set(VerifyFormContextToken::CONTEXT_ATTRIBUTE, $payload);
        $request->attributes->set(RunFormMiddleware::FORM_ATTRIBUTE, $form);

        // Execute form-level middleware after verifyForRefresh(), because RunFormMiddleware requires a pre-verified token.
        $middleware = RunFormMiddleware::resolveAliases($form->getEffectiveMiddleware(), $this->container);
        $refresh = function (Request $req) use ($form, $payload, $now): Response {
            $expiresAt = $now + ($this->contextTtlMinutes() * 60);
            if (isset($payload->meta['guestExpiresAt']) && is_int($payload->meta['guestExpiresAt'])) {
                if ($payload->meta['guestExpiresAt'] < $now) {
                    return $this->invalidContextResponse($now);
                }

                $expiresAt = min($expiresAt, $payload->meta['guestExpiresAt']);
            }

            $serializer = $this->container->make(SchemaSerializer::class);
            $hashes = $serializer->computeHashes($form, $req);

            $newToken = ContextSigner::issue(new ContextTokenPayload(
                v: 1,
                purpose: $payload->purpose,
                formClass: $payload->formClass,
                formId: $payload->formId,
                version: $payload->version,
                subjectType: $payload->subjectType,
                subjectId: $payload->subjectId,
                tenantId: $payload->tenantId,
                ownerKey: $payload->ownerKey,
                idempotencyKey: $payload->idempotencyKey,
                optimisticLockHash: $payload->optimisticLockHash,
                allowedProviders: $payload->allowedProviders,
                allowedUploads: $payload->allowedUploads,
                issuedAt: $now,
                expiresAt: $expiresAt,
                meta: $payload->meta,
                allowedLookups: $payload->allowedLookups,
                allowedCreateForms: $payload->allowedCreateForms,
                tokenId: $payload->tokenId,
                schemaHash: $hashes['schemaHash'],
                tz: $payload->tz,
                submissionId: $payload->submissionId,
                editGrant: $payload->editGrant,
                offlineUntil: $payload->offlineUntil,
                offlineMulti: $payload->offlineMulti,
                authHash: $payload->authHash,
                invitationId: $payload->invitationId,
                locked: $payload->locked,
                seed: $payload->seed,
                attemptId: $payload->attemptId,
                vars: $payload->vars,
                varsHash: $payload->varsHash,
            ));

            return new JsonResponse([
                'contextToken' => $newToken,
                'expiresAt' => $expiresAt,
                'schemaHash' => $hashes['schemaHash'],
            ], Response::HTTP_OK, $this->responseHeaders($now));
        };

        if ($middleware === []) {
            return $refresh($request);
        }

        /** @var Response $response */
        $response = (new Pipeline($this->container))
            ->send($request)
            ->through($middleware)
            ->then($refresh);

        return $response;
    }

    private function extractToken(Request $request): string
    {
        $headerToken = $request->header('X-Form-Context-Token');
        if (is_string($headerToken) && trim($headerToken) !== '') {
            return trim($headerToken);
        }

        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            $bodyToken = $request->isJson()
                ? $request->json('contextToken', $request->json('_contextToken'))
                : $request->post('contextToken', $request->post('_contextToken'));
            if (is_string($bodyToken) && trim($bodyToken) !== '') {
                return trim($bodyToken);
            }
        }

        return '';
    }

    private function peekPayload(string $token): ?ContextTokenPayload
    {
        try {
            $json = Crypt::decryptString($token);
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }

        if (! is_array($decoded) || ($decoded['v'] ?? null) !== 1) {
            return null;
        }

        try {
            return ContextTokenPayload::fromArray($decoded);
        } catch (InvalidContextTokenException) {
            return null;
        }
    }

    /**
     * @return class-string<AbstractForm>|null
     */
    private function resolveExpectedFormClass(string $formKey, ContextTokenPayload $candidate): ?string
    {
        if ($this->container->bound(FormBuilderRegistry::class)) {
            $forms = $this->container->make(FormBuilderRegistry::class)->all();
            if (array_key_exists($formKey, $forms)) {
                return $forms[$formKey];
            }
        }

        if (class_exists($candidate->formClass) && is_subclass_of($candidate->formClass, AbstractForm::class)) {
            return $candidate->formClass;
        }

        return null;
    }

    private function refreshGraceMinutes(): int
    {
        $config = $this->container->bound('config') ? $this->container->make('config') : null;
        $raw = $config instanceof ConfigRepository
            ? $config->get('form-builder.security.refresh_grace_minutes', 60)
            : 60;

        return is_int($raw)
            ? max(0, $raw)
            : (is_numeric($raw) ? max(0, (int) $raw) : 60);
    }

    private function contextTtlMinutes(): int
    {
        $config = $this->container->bound('config') ? $this->container->make('config') : null;
        $raw = $config instanceof ConfigRepository
            ? $config->get('form-builder.security.context_ttl_minutes', 240)
            : 240;

        return is_int($raw) && $raw > 0
            ? $raw
            : (is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 240);
    }

    /**
     * @return array<string, string>
     */
    private function responseHeaders(int $now): array
    {
        return [
            'X-Form-Server-Time' => CarbonImmutable::createFromTimestampUTC($now)->toIso8601ZuluString(),
            'Cache-Control' => 'no-store',
        ];
    }

    private function invalidContextResponse(int $now): JsonResponse
    {
        return $this->errorResponse(
            errorCode: InvalidContextTokenException::ERROR_CODE,
            translationKey: 'form-builder::form-builder.errors.invalid_context_token',
            fallback: 'The form context token is invalid or has expired.',
            status: InvalidContextTokenException::STATUS_CODE,
            now: $now,
        );
    }

    private function recordNotFoundResponse(int $now): JsonResponse
    {
        return $this->errorResponse(
            errorCode: FormErrorCode::RecordNotFound->value,
            translationKey: 'form-builder::form-builder.errors.record_not_found',
            fallback: 'The requested record could not be found.',
            status: Response::HTTP_NOT_FOUND,
            now: $now,
        );
    }

    private function errorResponse(
        string $errorCode,
        string $translationKey,
        string $fallback,
        int $status,
        int $now,
    ): JsonResponse {
        $translated = trans($translationKey);
        $message = is_string($translated) && $translated !== $translationKey ? $translated : $fallback;

        return new JsonResponse([
            'error' => $errorCode,
            'code' => $errorCode,
            'message' => $message,
        ], $status, $this->responseHeaders($now));
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Middleware;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormUploadSession;
use Eidos\Forms\Offline\OfflineSubmissionService;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Response;

final class VerifyFormContextToken
{
    public const CONTEXT_ATTRIBUTE = 'form_builder_context';

    /** @var list<string> */
    private const array PREVIEW_ALLOWED_ROUTES = [
        'form-builder.schema',
        'form-builder.validate',
        'form-builder.options',
        'form-builder.dev.preview-as',
    ];

    /** @var list<string> */
    private const array OFFLINE_REPLAY_UPLOAD_ROUTES = [
        'form-builder.uploads.store',
        'form-builder.headless.uploads.store',
    ];

    public function __construct(
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $purpose = 'form'): Response
    {
        $formKey = $request->route('formKey');
        if (! is_string($formKey) || $formKey === '') {
            return $this->invalidContextResponse();
        }

        try {
            $expectedTenantId = ($this->tenantContext ?? new TenantContext)->resolve($request);
        } catch (InvalidTenantContextException) {
            return $this->invalidTenantContextResponse();
        }

        $token = $this->extractToken($request);
        $allowSchemaLoad = $purpose === 'schema_load';
        $allowLocked = $purpose === 'allow_locked';

        try {
            if ($purpose === 'refresh') {
                $payload = ContextSigner::verifyForRefreshWithResolvers(
                    token: $token,
                    expectedFormId: $formKey,
                    expectedFormClassResolver: fn (ContextTokenPayload $candidate): ?string => $this->resolveExpectedFormClass($formKey, $candidate),
                    expectedOwnerKeyResolver: static fn (ContextTokenPayload $candidate): string => (
                        str_starts_with($candidate->ownerKey, ContextSigner::GUEST_LINK_PREFIX)
                        || str_starts_with($candidate->ownerKey, ContextSigner::HEADLESS_GUEST_PREFIX)
                        || str_starts_with($candidate->ownerKey, ContextSigner::EMBED_OWNER_PREFIX)
                    )
                        ? $candidate->ownerKey
                        : ContextSigner::resolveOwnerKey($request),
                    expectedTenantId: $expectedTenantId,
                    graceMinutes: $this->refreshGraceMinutes(),
                    request: $request,
                    reportPreviewReadOnly: true,
                );
            } elseif ($purpose === 'resumable_existing') {
                $payload = ContextSigner::verifyForResumableExisting(
                    token: $token,
                    request: $request,
                    expectedFormKey: $formKey,
                    expectedTenantId: $expectedTenantId,
                );

                if (
                    $payload->expiresAt < CarbonImmutable::now('UTC')->getTimestamp()
                    && ! $this->matchesExistingResumableSession($request, $formKey, $payload)
                ) {
                    return $this->contextExpiredResponse();
                }
            } else {
                $payload = ContextSigner::verify(
                    token: $token,
                    request: $request,
                    expectedFormKey: $formKey,
                    allowSchemaLoad: $allowSchemaLoad,
                    expectedTenantId: $expectedTenantId,
                    allowPreview: true,
                    allowLocked: $allowLocked,
                );
            }
        } catch (InvalidContextTokenException $exception) {
            if (
                $purpose === 'form'
                && $token !== ''
                && $exception->errorCode === InvalidContextTokenException::ERROR_CODE
                && $this->isOfflineReplayUploadRequest($request)
            ) {
                $container = IlluminateContainer::getInstance();
                if ($container->bound(OfflineSubmissionService::class)) {
                    try {
                        $payload = $container->make(OfflineSubmissionService::class)->verifyGraceToken(
                            request: $request,
                            formKey: $formKey,
                            enforcePayloadSize: false,
                        );
                    } catch (FormBuilderException $offlineException) {
                        return new JsonResponse($offlineException->toArray(), $offlineException->statusCode);
                    }
                } else {
                    return $this->invalidContextResponse();
                }
            } elseif ($exception->errorCode === 'context_user_mismatch') {
                return $this->userMismatchResponse();
            } elseif ($exception->errorCode === FormErrorCode::AccessLocked->value) {
                return $this->accessLockedResponse();
            } elseif ($exception->errorCode === FormErrorCode::ContextTokenExpired->value) {
                return $this->contextExpiredResponse();
            } elseif ($exception->errorCode === FormErrorCode::PreviewTokenReadOnly->value) {
                return $this->previewReadOnlyResponse();
            } else {
                return $this->invalidContextResponse();
            }
        }

        if ($payload->purpose === 'preview') {
            $route = $request->route();
            $routeName = $route instanceof Route ? $route->getName() : null;
            if (! is_string($routeName) || ! in_array($routeName, self::PREVIEW_ALLOWED_ROUTES, true)) {
                return $this->previewReadOnlyResponse();
            }
        }

        $request->attributes->set(self::CONTEXT_ATTRIBUTE, $payload);

        $response = $next($request);

        if (! $response->headers->has('X-Form-Server-Time')) {
            $response->headers->set('X-Form-Server-Time', CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.v\Z'));
        }

        if ($request->hasSession() && ! $response->headers->has('X-Form-Session-Expires')) {
            $response->headers->set('X-Form-Session-Expires', $this->sessionExpiresAtIso());
        }

        return $response;
    }

    private function isOfflineReplayUploadRequest(Request $request): bool
    {
        $route = $request->route();
        $routeName = $route instanceof Route ? $route->getName() : null;
        if (! is_string($routeName) || ! in_array($routeName, self::OFFLINE_REPLAY_UPLOAD_ROUTES, true)) {
            return false;
        }

        if ($request->header(OfflineSubmissionService::REPLAY_HEADER) !== '1') {
            return false;
        }

        $container = IlluminateContainer::getInstance();
        $config = $container->bound('config') ? $container->make('config') : null;

        return $config instanceof ConfigRepository
            && $config->get('form-builder.integrations.offline.enabled', false) === true;
    }

    private function extractToken(Request $request): string
    {
        $headerToken = $request->header('X-Form-Context-Token');
        if (is_string($headerToken) && trim($headerToken) !== '') {
            return trim($headerToken);
        }

        $headlessToken = $request->header('X-Form-Context');
        if (is_string($headlessToken) && trim($headlessToken) !== '') {
            return trim($headlessToken);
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

    private function invalidContextResponse(): JsonResponse
    {
        $key = 'form-builder::form-builder.errors.invalid_context_token';
        $translated = trans($key);
        $message = is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : 'The form context token is invalid or has expired.';

        return new JsonResponse([
            'error' => InvalidContextTokenException::ERROR_CODE,
            'code' => InvalidContextTokenException::ERROR_CODE,
            'message' => $message,
        ], InvalidContextTokenException::STATUS_CODE);
    }

    private function invalidTenantContextResponse(): JsonResponse
    {
        $key = 'form-builder::form-builder.errors.invalid_tenant_context';
        $translated = trans($key);
        $message = is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : 'A valid tenant context is required for this form.';

        return new JsonResponse([
            'error' => InvalidTenantContextException::ERROR_CODE,
            'code' => InvalidTenantContextException::ERROR_CODE,
            'message' => $message,
        ], InvalidTenantContextException::STATUS_CODE);
    }

    private function previewReadOnlyResponse(): JsonResponse
    {
        $key = 'form-builder::form-builder.errors.preview_token_read_only';
        $translated = trans($key);
        $message = is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : 'Preview tokens are read-only and cannot access this endpoint.';

        return new JsonResponse([
            'error' => FormErrorCode::PreviewTokenReadOnly->value,
            'code' => FormErrorCode::PreviewTokenReadOnly->value,
            'message' => $message,
        ], Response::HTTP_FORBIDDEN);
    }

    private function userMismatchResponse(): JsonResponse
    {
        $key = 'form-builder::form-builder.errors.context_user_mismatch';
        $translated = trans($key);
        $message = is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : 'Your account changed while this form was open. Please reload before continuing.';

        return new JsonResponse([
            'error' => 'context_user_mismatch',
            'code' => 'context_user_mismatch',
            'message' => $message,
        ], Response::HTTP_CONFLICT);
    }

    private function accessLockedResponse(): JsonResponse
    {
        $key = 'form-builder::form-builder.errors.access_locked';
        $translated = trans($key);
        $message = is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : 'This form is currently locked.';

        return new JsonResponse([
            'error' => FormErrorCode::AccessLocked->value,
            'code' => FormErrorCode::AccessLocked->value,
            'message' => $message,
        ], Response::HTTP_FORBIDDEN);
    }

    private function contextExpiredResponse(): JsonResponse
    {
        $key = 'form-builder::form-builder.errors.context_token_expired';
        $translated = trans($key);
        $message = is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : 'The form context token has expired and can no longer be refreshed.';

        return new JsonResponse([
            'error' => FormErrorCode::ContextTokenExpired->value,
            'code' => FormErrorCode::ContextTokenExpired->value,
            'message' => $message,
        ], Response::HTTP_FORBIDDEN);
    }

    /**
     * @return class-string<AbstractForm>|null
     */
    private function resolveExpectedFormClass(string $formKey, ContextTokenPayload $candidate): ?string
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound(FormBuilderRegistry::class)) {
            $forms = $container->make(FormBuilderRegistry::class)->all();
            if (array_key_exists($formKey, $forms)) {
                return $forms[$formKey];
            }
        }

        if (
            class_exists($candidate->formClass)
            && is_subclass_of($candidate->formClass, AbstractForm::class)
            && (new ReflectionClass($candidate->formClass))->isInstantiable()
        ) {
            return $candidate->formClass;
        }

        return null;
    }

    private function refreshGraceMinutes(): int
    {
        $container = IlluminateContainer::getInstance();
        $config = $container->bound('config') ? $container->make('config') : null;
        $raw = $config instanceof ConfigRepository
            ? $config->get('form-builder.security.refresh_grace_minutes', 60)
            : 60;

        return is_int($raw)
            ? max(0, $raw)
            : (is_numeric($raw) ? max(0, (int) $raw) : 60);
    }

    private function sessionExpiresAtIso(): string
    {
        $container = IlluminateContainer::getInstance();
        $config = $container->bound('config') ? $container->make('config') : null;
        $rawLifetime = $config instanceof ConfigRepository
            ? $config->get('session.lifetime', 120)
            : 120;
        $minutes = is_int($rawLifetime) && $rawLifetime > 0
            ? $rawLifetime
            : (is_numeric($rawLifetime) && (int) $rawLifetime > 0 ? (int) $rawLifetime : 120);

        return CarbonImmutable::now('UTC')
            ->addMinutes($minutes)
            ->toIso8601ZuluString();
    }

    private function matchesExistingResumableSession(Request $request, string $formKey, ContextTokenPayload $payload): bool
    {
        $sessionId = $request->route('id') ?? $request->route('session');
        if (! is_string($sessionId) || $sessionId === '') {
            return false;
        }

        $table = FormUploadSession::configuredTable();
        if (! Schema::hasTable($table)) {
            return false;
        }

        $normalizedTenant = TenantContext::normalize($payload->tenantId);
        $ownerKeyHash = hash('sha256', $payload->ownerKey);
        $contextIdempotencyHash = hash('sha256', $payload->idempotencyKey);

        $query = FormUploadSession::query()
            ->whereKey($sessionId)
            ->where('form_key', $formKey)
            ->where('owner_key_hash', $ownerKeyHash)
            ->where('context_idempotency_hash', $contextIdempotencyHash)
            ->where('expires_at', '>', CarbonImmutable::now('UTC'));

        if ($normalizedTenant === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $normalizedTenant);
        }

        /** @var FormUploadSession|null $session */
        $session = $query->first();
        if (! $session instanceof FormUploadSession) {
            return false;
        }

        $tenantMatches = $normalizedTenant === null
            ? $session->tenant_id === null
            : ($session->tenant_id !== null && hash_equals($normalizedTenant, $session->tenant_id));

        return $tenantMatches
            && hash_equals($ownerKeyHash, $session->owner_key_hash)
            && hash_equals($contextIdempotencyHash, $session->context_idempotency_hash);
    }
}

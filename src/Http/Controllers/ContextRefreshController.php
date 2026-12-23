<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Eidos\Forms\BotDetection\BotDetectionContext;
use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FeatureFlagGate;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Response;

final class ContextRefreshController
{
    private const MAX_TOKEN_LENGTH = 16_384;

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
        if ($token === '' || strlen($token) > self::MAX_TOKEN_LENGTH) {
            return $this->invalidContextResponse($now);
        }

        try {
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
        } catch (InvalidContextTokenException $exception) {
            if ($exception->errorCode === FormErrorCode::GuestLinkConsumed->value) {
                return $this->errorResponse(
                    errorCode: FormErrorCode::GuestLinkConsumed->value,
                    translationKey: 'form-builder::form-builder.errors.guest_link_consumed',
                    fallback: 'This guest link has already been used.',
                    status: Response::HTTP_GONE,
                    now: $now,
                );
            }

            if ($exception->errorCode === FormErrorCode::ContextTokenExpired->value) {
                return $this->errorResponse(
                    errorCode: FormErrorCode::ContextTokenExpired->value,
                    translationKey: 'form-builder::form-builder.errors.context_token_expired',
                    fallback: 'The form context token has expired and can no longer be refreshed.',
                    status: Response::HTTP_FORBIDDEN,
                    now: $now,
                );
            }

            if ($exception->errorCode === FormErrorCode::PreviewTokenReadOnly->value) {
                return $this->errorResponse(
                    errorCode: FormErrorCode::PreviewTokenReadOnly->value,
                    translationKey: 'form-builder::form-builder.errors.preview_token_read_only',
                    fallback: 'Preview tokens are read-only and cannot access this endpoint.',
                    status: Response::HTTP_FORBIDDEN,
                    now: $now,
                );
            }

            if ($exception->errorCode === 'context_user_mismatch') {
                return $this->errorResponse(
                    errorCode: 'context_user_mismatch',
                    translationKey: 'form-builder::form-builder.errors.context_user_mismatch',
                    fallback: 'Your account changed while this form was open. Please reload before continuing.',
                    status: Response::HTTP_CONFLICT,
                    now: $now,
                );
            }

            return $this->invalidContextResponse($now);
        }

        $headers = $this->responseHeaders($now, $request);
        $serializer = $this->container->make(SchemaSerializer::class);

        /**
         * @var array{
         *     rawNodes: list<NodeContract>,
         *     nodes: list<NodeContract>,
         *     config: FormConfig,
         *     version: int,
         *     driverFingerprint: string,
         *     prunedPaths: list<string>,
         *     featureGate: FeatureFlagGate|null,
         *     featureScope: mixed,
         * }|null $effective
         */
        $effective = null;

        $refresh = function (Request $req) use ($payload, $now, $serializer, &$effective, $headers): Response {
            $form = $req->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);
            if (! $form instanceof AbstractForm) {
                return $this->invalidContextResponse($now);
            }

            $expiresAt = $now + ($this->contextTtlMinutes() * 60);
            if (isset($payload->meta['guestExpiresAt']) && is_int($payload->meta['guestExpiresAt'])) {
                if ($payload->meta['guestExpiresAt'] < $now) {
                    return $this->invalidContextResponse($now);
                }

                $expiresAt = min($expiresAt, $payload->meta['guestExpiresAt']);
            }

            $effective = $this->resolveEffective($serializer, $form, $req, $payload, $effective);
            $allowlists = CapabilityAllowlistCollector::collect(
                $effective['nodes'],
                $this->buildAuthContext($form, $req, $payload),
            );
            $schemaHash = $serializer->computeSchemaHash($form, $req, preResolvedEffective: $effective);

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
                allowedProviders: $allowlists['allowedProviders'],
                allowedUploads: $allowlists['allowedUploads'],
                issuedAt: $now,
                expiresAt: $expiresAt,
                meta: $payload->meta,
                allowedLookups: $allowlists['allowedLookups'],
                allowedCreateForms: $allowlists['allowedCreateForms'],
                tokenId: $payload->tokenId,
                schemaHash: $schemaHash,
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

            $responsePayload = [
                'contextToken' => $newToken,
                'expiresAt' => $expiresAt,
                'schemaHash' => $schemaHash,
                'authHash' => ContextSigner::computeAuthHash($req),
            ];

            if (! $payload->locked && $this->container->bound(BotDetectionGuard::class)) {
                $botGuard = $this->container->make(BotDetectionGuard::class);
                $botConfig = $effective['config'];
                $botStack = $botGuard->resolveStackForConfig($botConfig);
                if ($botStack instanceof BotDetectionStack) {
                    $routePrefix = trim($botConfig->getRoutePrefix(), '/');
                    $verifyEndpoint = '/'.$routePrefix.'/'.$form->id().'/bot/verify';
                    $botContext = new BotDetectionContext(
                        formKey: $form->id(),
                        formClass: $form::class,
                        endpoint: 'submit',
                        expectedAction: null,
                        tenantId: $payload->tenantId,
                        user: $req->user(),
                        request: $req,
                        contextFingerprint: hash('sha256', $payload->idempotencyKey),
                        contextTtlSeconds: max(1, $expiresAt - $now),
                    );
                    $clientBot = $botGuard->serializeClientConfig($botStack, $botContext, $verifyEndpoint);
                    if ($clientBot !== null) {
                        $responsePayload['botDetection'] = $clientBot;
                    }
                }
            }

            return new JsonResponse($responsePayload, Response::HTTP_OK, $headers);
        };

        // Run form-level middleware via RunFormMiddleware::runWithPayload() after refresh verification.
        $response = RunFormMiddleware::runWithPayload(
            request: $request,
            payload: $payload,
            container: $this->container,
            next: $refresh,
            responseHeaders: $headers,
            allowsGuestLinks: function (AbstractForm $form, Request $req, ContextTokenPayload $verified) use ($serializer, &$effective): bool {
                $effective = $this->resolveEffective($serializer, $form, $req, $verified, $effective);

                return $effective['config']->allowsGuestLinks();
            },
        );

        foreach ($headers as $header => $value) {
            $response->headers->set($header, $value);
        }

        return $response;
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

        if (
            class_exists($candidate->formClass)
            && is_subclass_of($candidate->formClass, AbstractForm::class)
            && (new ReflectionClass($candidate->formClass))->isInstantiable()
        ) {
            return $candidate->formClass;
        }

        return null;
    }

    /**
     * @param  array{
     *     rawNodes: list<NodeContract>,
     *     nodes: list<NodeContract>,
     *     config: FormConfig,
     *     version: int,
     *     driverFingerprint: string,
     *     prunedPaths: list<string>,
     *     featureGate: FeatureFlagGate|null,
     *     featureScope: mixed,
     * }|null  $cached
     * @return array{
     *     rawNodes: list<NodeContract>,
     *     nodes: list<NodeContract>,
     *     config: FormConfig,
     *     version: int,
     *     driverFingerprint: string,
     *     prunedPaths: list<string>,
     *     featureGate: FeatureFlagGate|null,
     *     featureScope: mixed,
     * }
     */
    private function resolveEffective(
        SchemaSerializer $serializer,
        AbstractForm $form,
        Request $request,
        ContextTokenPayload $payload,
        ?array $cached,
    ): array {
        if ($cached !== null) {
            return $cached;
        }

        return $serializer->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $this->buildAuthContext($form, $request, $payload),
            tenantId: $payload->tenantId,
            resolveTenant: false,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAuthContext(AbstractForm $form, Request $request, ContextTokenPayload $payload): array
    {
        $authContext = [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        if (isset($payload->meta['guestContext']) && is_array($payload->meta['guestContext']) && $payload->meta['guestContext'] !== []) {
            $authContext['guestContext'] = $payload->meta['guestContext'];
        }

        if (isset($payload->meta['handoffStage']) && is_string($payload->meta['handoffStage']) && $payload->meta['handoffStage'] !== '') {
            $authContext['stage'] = $payload->meta['handoffStage'];
        }

        return $authContext;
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
    private function responseHeaders(int $now, ?Request $request = null): array
    {
        $headers = [
            'X-Form-Server-Time' => CarbonImmutable::createFromTimestampUTC($now)->toIso8601ZuluString(),
            'Cache-Control' => 'no-store',
        ];

        if ($request !== null && $request->hasSession()) {
            $config = $this->container->bound('config') ? $this->container->make('config') : null;
            $rawLifetime = $config instanceof ConfigRepository
                ? $config->get('session.lifetime', 120)
                : 120;
            $minutes = is_int($rawLifetime) && $rawLifetime > 0
                ? $rawLifetime
                : (is_numeric($rawLifetime) && (int) $rawLifetime > 0 ? (int) $rawLifetime : 120);

            $headers['X-Form-Session-Expires'] = CarbonImmutable::createFromTimestampUTC($now)
                ->addMinutes($minutes)
                ->toIso8601ZuluString();
        }

        return $headers;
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

    private function errorResponse(
        string $errorCode,
        string $translationKey,
        string $fallback,
        int $status,
        int $now,
    ): JsonResponse {
        $translated = trans($translationKey);
        $message = is_string($translated) && $translated !== '' && $translated !== $translationKey
            ? $translated
            : $fallback;

        return new JsonResponse([
            'error' => $errorCode,
            'code' => $errorCode,
            'message' => $message,
        ], $status, $this->responseHeaders($now));
    }
}

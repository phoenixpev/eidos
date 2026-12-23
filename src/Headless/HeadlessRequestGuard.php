<?php

declare(strict_types=1);

namespace Eidos\Forms\Headless;

use Carbon\CarbonImmutable;
use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\Contracts\HeadlessClientVerifierContract;
use Eidos\Forms\Contracts\HeadlessFormRegistryContract;
use Eidos\Forms\Events\Observability\HeadlessTokenRejected;
use Eidos\Forms\Exceptions\BotClearanceRequiredException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyBotDetection;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormBuilderContext;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Shared fail-closed security guard for all headless JSON API endpoints.
 */
final class HeadlessRequestGuard
{
    public const CONTEXT_HEADER = 'X-Form-Context';

    public const LEGACY_CONTEXT_HEADER = 'X-Form-Context-Token';

    public const GUEST_OWNER_PREFIX = 'guest_headless:';

    public const VERIFIED_REQUEST_ATTRIBUTE = 'form_builder_headless_verified';

    public const IDEMPOTENCY_PATTERN = '/\A[A-Za-z0-9._:-]{1,128}\z/';

    private readonly Container $container;

    public function __construct(
        private readonly HeadlessFormRegistryContract $headlessRegistry,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * Authorize and prepare a headless request.
     *
     * @return array{
     *     form: AbstractForm,
     *     headlessConfig: HeadlessConfig,
     *     schemaFormat: int,
     *     tenantId: int|string|null,
     *     user: Authenticatable|null,
     *     context: ContextTokenPayload|null,
     * }|JsonResponse
     */
    public function prepare(
        Request $request,
        string $formKey,
        bool $requireContextToken = true,
        bool $checkPayloadSize = true,
    ): array|JsonResponse {
        $config = $this->resolveConfig();
        if ($config === null || $config->get('form-builder.headless.enabled', false) !== true) {
            return HeadlessErrorResponse::make(
                FormErrorCode::FormNotFound,
                'The requested form could not be found.',
                404,
            );
        }

        $formClass = $this->headlessRegistry->resolve($formKey);
        if ($formClass === null) {
            return HeadlessErrorResponse::make(
                FormErrorCode::FormNotFound,
                'The requested form could not be found.',
                404,
                schemaFormat: HeadlessSchemaFormat::CURRENT,
            );
        }

        $form = $this->container->make($formClass);
        if (! $form instanceof AbstractForm) {
            return HeadlessErrorResponse::make(
                FormErrorCode::FormNotFound,
                'The requested form could not be found.',
                404,
                schemaFormat: HeadlessSchemaFormat::CURRENT,
            );
        }

        $headlessConfig = HeadlessConfig::fromForm($form, $config);
        $explicitlyListed = $this->headlessRegistry instanceof HeadlessFormRegistry
            && $this->headlessRegistry->isExplicitlyRegistered($formKey);

        if (! $headlessConfig->enabled && ! $explicitlyListed) {
            return HeadlessErrorResponse::make(
                FormErrorCode::FormNotFound,
                'The requested form could not be found.',
                404,
                schemaFormat: HeadlessSchemaFormat::CURRENT,
            );
        }

        $schemaFormat = HeadlessSchemaFormat::negotiate($request, $config);
        if ($schemaFormat === null) {
            return HeadlessErrorResponse::make(
                FormErrorCode::UnsupportedSchemaFormat,
                'The requested schema format version is not supported.',
                406,
                ['supported' => HeadlessSchemaFormat::supportedFormats($config)],
            );
        }

        if ($checkPayloadSize) {
            $oversized = $this->checkMaxPayloadSize($request, $config, $schemaFormat);
            if ($oversized !== null) {
                return $oversized;
            }
        }

        $user = $this->resolveAuthenticatedUser($request, $headlessConfig->guard);

        if (! $headlessConfig->guest) {
            if (! $user instanceof Authenticatable) {
                $this->dispatchRejected($formKey, 'unauthenticated', null);

                return HeadlessErrorResponse::make(
                    FormErrorCode::Unauthenticated,
                    'Authentication is required.',
                    401,
                    schemaFormat: $schemaFormat,
                );
            }

            $missingAbility = $this->findMissingAbility($user, $headlessConfig->abilities);
            if ($missingAbility !== null) {
                $this->dispatchRejected($formKey, 'missing_ability', $this->extractTokenId($user));

                return HeadlessErrorResponse::make(
                    FormErrorCode::MissingAbility,
                    'The access token lacks a required ability for this form.',
                    403,
                    ['ability' => $missingAbility],
                    schemaFormat: $schemaFormat,
                );
            }

            $request->setUserResolver(static fn (): Authenticatable => $user);
        } else {
            if ($user instanceof Authenticatable) {
                $request->setUserResolver(static fn (): Authenticatable => $user);
            }

            if ($this->container->bound(HeadlessClientVerifierContract::class)) {
                $verifier = $this->container->make(HeadlessClientVerifierContract::class);
                if (! $verifier->verify($request, $form)) {
                    $this->dispatchRejected($formKey, 'client_verification_failed', null);

                    return HeadlessErrorResponse::make(
                        FormErrorCode::Forbidden,
                        'Client attestation verification failed.',
                        403,
                        schemaFormat: $schemaFormat,
                    );
                }
            }
        }

        try {
            $tenantContext = $this->container->bound(TenantContext::class)
                ? $this->container->make(TenantContext::class)
                : new TenantContext($this->container);
            $tenantId = $tenantContext->resolve($request);
        } catch (InvalidTenantContextException) {
            return HeadlessErrorResponse::make(
                FormErrorCode::InvalidTenantContext,
                'A valid tenant context is required for this form.',
                403,
                schemaFormat: $schemaFormat,
            );
        }

        // Mark request as verified for headless guest context binding; removed on any subsequent failure.
        $request->attributes->set(self::VERIFIED_REQUEST_ATTRIBUTE, true);

        $contextPayload = null;
        if ($requireContextToken) {
            $verified = $this->verifyContextToken(
                request: $request,
                formKey: $formKey,
                formClass: $form::class,
                expectedTenantId: $tenantId,
                headlessConfig: $headlessConfig,
                user: $user,
                schemaFormat: $schemaFormat,
            );

            if ($verified instanceof JsonResponse) {
                $request->attributes->remove(self::VERIFIED_REQUEST_ATTRIBUTE);

                return $verified;
            }

            $contextPayload = $verified;
            $request->attributes->set(VerifyFormContextToken::CONTEXT_ATTRIBUTE, $contextPayload);

            if (
                $contextPayload->subjectType !== null
                && $contextPayload->subjectId !== null
                && class_exists($contextPayload->subjectType)
                && is_subclass_of($contextPayload->subjectType, Model::class)
            ) {
                /** @var class-string<Model> $subjectClass */
                $subjectClass = $contextPayload->subjectType;
                $record = $subjectClass::query()->find($contextPayload->subjectId);
                if (! $record instanceof Model) {
                    $request->attributes->remove(self::VERIFIED_REQUEST_ATTRIBUTE);

                    return HeadlessErrorResponse::make(
                        FormErrorCode::RecordNotFound,
                        'The requested record could not be found.',
                        404,
                        schemaFormat: $schemaFormat,
                    );
                }

                $form->forRecord($record);
            }
        }

        $request->attributes->set(RunFormMiddleware::FORM_ATTRIBUTE, $form);
        $this->attachObservabilityContext($form, $tenantId, $user, $config);

        return [
            'form' => $form,
            'headlessConfig' => $headlessConfig,
            'schemaFormat' => $schemaFormat,
            'tenantId' => $tenantId,
            'user' => $user,
            'context' => $contextPayload,
        ];
    }

    /**
     * Enforce E04 bot detection for guest headless submissions (fail closed).
     */
    public function enforceGuestBotDetection(
        Request $request,
        AbstractForm $form,
        HeadlessConfig $headlessConfig,
        ContextTokenPayload $context,
        int $schemaFormat,
    ): ?JsonResponse {
        if (! $headlessConfig->guest) {
            return null;
        }

        $formConfig = $form->getConfig();
        if ($formConfig->isBotDetectionDisabled()) {
            return null;
        }

        if (! $this->container->bound(BotDetectionGuard::class)) {
            return HeadlessErrorResponse::make(
                FormErrorCode::BotCheckFailed,
                'Bot verification is required for guest submissions.',
                422,
                schemaFormat: $schemaFormat,
            );
        }

        $guard = $this->container->make(BotDetectionGuard::class);

        $stack = $formConfig->getBotDetectionStack()
            ?? $guard->resolveStackForForm($form::class, $form->id(), 'submit');

        if ($stack === null) {
            return HeadlessErrorResponse::make(
                FormErrorCode::BotCheckFailed,
                'Bot verification is required for guest submissions.',
                422,
                ['reason' => 'bot_detection_not_configured'],
                schemaFormat: $schemaFormat,
            );
        }

        $contextFingerprint = hash('sha256', $context->idempotencyKey);
        $contextTtl = max(1, $context->expiresAt - CarbonImmutable::now('UTC')->getTimestamp());

        try {
            $result = $guard->verify(
                request: $request,
                stack: $stack,
                formKey: $form->id(),
                formClass: $form::class,
                endpoint: 'submit',
                contextFingerprint: $contextFingerprint,
                tenantId: $context->tenantId,
                user: $request->user(),
                offlineReplay: false,
                contextTtlSeconds: $contextTtl,
            );
        } catch (BotClearanceRequiredException $exception) {
            return HeadlessErrorResponse::make(
                FormErrorCode::BotClearanceRequired,
                $exception->getMessage(),
                $exception->statusCode,
                $exception->details,
                schemaFormat: $schemaFormat,
            );
        }

        $request->attributes->set(VerifyBotDetection::RESULT_ATTRIBUTE, $result);

        if ($result->allowed()) {
            return null;
        }

        $resolved = $guard->manager()->stack($stack, 'submit');
        $code = BotDetectionGuard::errorCodeFor($result);
        $retryAfter = $code === FormErrorCode::BotUnavailable
            ? $guard->manager()->circuitBreaker()->cooldownSeconds()
            : null;
        $details = BotDetectionGuard::errorDetailsFor($result, $resolved, $retryAfter);
        $reason = is_string($details['reason'] ?? null) ? $details['reason'] : null;
        $message = BotDetectionGuard::localizedMessageFor($code, $reason);
        $status = $code === FormErrorCode::BotUnavailable ? 503 : 422;
        $headers = $retryAfter !== null ? ['Retry-After' => (string) $retryAfter] : [];

        return HeadlessErrorResponse::make(
            $code,
            $message,
            $status,
            $details,
            $headers,
            schemaFormat: $schemaFormat,
        );
    }

    /**
     * Validate a client-supplied JSON body is a JSON object (not scalar, list, or malformed JSON).
     *
     * @return array<string, mixed>|JsonResponse
     */
    public function decodeJsonObject(Request $request, int $schemaFormat): array|JsonResponse
    {
        $raw = $request->getContent();
        if (trim($raw) === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return HeadlessErrorResponse::make(
                FormErrorCode::InvalidPayload,
                'Request body must be valid JSON.',
                422,
                schemaFormat: $schemaFormat,
            );
        }

        if (! ($decoded instanceof \stdClass)) {
            return HeadlessErrorResponse::make(
                FormErrorCode::InvalidPayload,
                'Request body must be a JSON object.',
                422,
                schemaFormat: $schemaFormat,
            );
        }

        $asArray = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);

        return is_array($asArray) ? $this->normalizeStringKeyedArray($asArray) : [];
    }

    public function validateIdempotencyKey(Request $request, int $schemaFormat, bool $allowClientPrefix = false): ?JsonResponse
    {
        $header = $request->header('Idempotency-Key');
        if ($header === null || $header === '') {
            return null;
        }

        $trimmed = trim($header);
        if (preg_match(self::IDEMPOTENCY_PATTERN, $trimmed) !== 1) {
            return HeadlessErrorResponse::make(
                FormErrorCode::InvalidPayload,
                'The Idempotency-Key header format is invalid.',
                422,
                schemaFormat: $schemaFormat,
            );
        }

        if (! $allowClientPrefix && str_starts_with($trimmed, 'client:')) {
            return HeadlessErrorResponse::make(
                FormErrorCode::InvalidPayload,
                'The client: Idempotency-Key prefix is reserved for offline replay.',
                422,
                schemaFormat: $schemaFormat,
            );
        }

        return null;
    }

    public function resolveContextTtlMinutes(): int
    {
        $config = $this->resolveConfig();
        $raw = $config?->get('form-builder.headless.context_token_ttl_minutes', 120);
        $ttl = is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : 120);

        return max(1, $ttl);
    }

    public function resolveConfig(): ?ConfigRepository
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        return $this->container->make('config');
    }

    /**
     * @param  list<string>  $requiredAbilities
     */
    public function userHasAllAbilities(Authenticatable $user, array $requiredAbilities): bool
    {
        return $this->findMissingAbility($user, $requiredAbilities) === null;
    }

    private function extractContextTokenHeader(Request $request): string
    {
        $canonical = $request->header(self::CONTEXT_HEADER);
        if (is_string($canonical) && trim($canonical) !== '') {
            return trim($canonical);
        }

        $legacy = $request->header(self::LEGACY_CONTEXT_HEADER);
        if (is_string($legacy) && trim($legacy) !== '') {
            return trim($legacy);
        }

        return '';
    }

    /**
     * @param  class-string<AbstractForm>  $formClass
     */
    private function verifyContextToken(
        Request $request,
        string $formKey,
        string $formClass,
        int|string|null $expectedTenantId,
        HeadlessConfig $headlessConfig,
        ?Authenticatable $user,
        int $schemaFormat,
    ): ContextTokenPayload|JsonResponse {
        $token = $this->extractContextTokenHeader($request);
        if ($token === '') {
            $this->dispatchRejected($formKey, 'missing_context_token', null);

            return HeadlessErrorResponse::make(
                FormErrorCode::InvalidContextToken,
                'A valid X-Form-Context header is required.',
                403,
                schemaFormat: $schemaFormat,
            );
        }

        try {
            $payload = ContextSigner::verifyForRefreshWithResolvers(
                token: $token,
                expectedFormId: $formKey,
                expectedFormClassResolver: static fn (): string => $formClass,
                expectedOwnerKeyResolver: static function (ContextTokenPayload $candidate) use ($request, $headlessConfig, $user): string {
                    if (
                        $headlessConfig->guest
                        && $user === null
                        && ($candidate->meta['transport'] ?? null) === 'headless'
                        && str_starts_with($candidate->ownerKey, self::GUEST_OWNER_PREFIX)
                        && $candidate->tokenId !== null
                        && $candidate->tokenId !== ''
                        && hash_equals(self::GUEST_OWNER_PREFIX.$candidate->tokenId, $candidate->ownerKey)
                    ) {
                        return $candidate->ownerKey;
                    }

                    return ContextSigner::resolveOwnerKey($request);
                },
                expectedTenantId: $expectedTenantId,
                graceMinutes: 0,
                request: $request,
                reportPreviewReadOnly: true,
            );
        } catch (InvalidContextTokenException $exception) {
            $reason = $exception->errorCode === FormErrorCode::ContextTokenExpired->value
                ? 'context_token_expired'
                : 'context_token_invalid';
            $this->dispatchRejected($formKey, $reason, null);

            if ($exception->errorCode === FormErrorCode::ContextTokenExpired->value) {
                return HeadlessErrorResponse::make(
                    FormErrorCode::ContextTokenExpired,
                    'The form context token has expired.',
                    419,
                    schemaFormat: $schemaFormat,
                );
            }

            if ($exception->errorCode === FormErrorCode::PreviewTokenReadOnly->value) {
                return HeadlessErrorResponse::make(
                    FormErrorCode::PreviewTokenReadOnly,
                    'Preview tokens are read-only and cannot access this endpoint.',
                    403,
                    schemaFormat: $schemaFormat,
                );
            }

            return HeadlessErrorResponse::make(
                FormErrorCode::InvalidContextToken,
                'The form context token is invalid.',
                403,
                schemaFormat: $schemaFormat,
            );
        }

        if ($payload->locked) {
            $this->dispatchRejected($formKey, 'access_locked', $payload->tokenId);

            return HeadlessErrorResponse::make(
                FormErrorCode::AccessLocked,
                'This form is currently locked.',
                403,
                schemaFormat: $schemaFormat,
            );
        }

        if ($payload->expiresAt < CarbonImmutable::now('UTC')->getTimestamp()) {
            $this->dispatchRejected($formKey, 'context_token_expired', $payload->tokenId);

            return HeadlessErrorResponse::make(
                FormErrorCode::ContextTokenExpired,
                'The form context token has expired.',
                419,
                schemaFormat: $schemaFormat,
            );
        }

        return $payload;
    }

    private function checkMaxPayloadSize(Request $request, ConfigRepository $config, int $schemaFormat): ?JsonResponse
    {
        $rawKb = $config->get('form-builder.headless.max_payload_kb', 512);
        $maxKb = is_int($rawKb) ? $rawKb : (is_numeric($rawKb) ? (int) $rawKb : 512);
        $maxBytes = max(1, $maxKb) * 1024;

        $contentLength = $request->header('Content-Length');
        if (is_string($contentLength) && ctype_digit(trim($contentLength)) && (int) trim($contentLength) > $maxBytes) {
            return HeadlessErrorResponse::make(
                FormErrorCode::PayloadTooLarge,
                "Request payload exceeds the maximum allowed size of {$maxKb} KB.",
                413,
                ['max_payload_kb' => $maxKb],
                schemaFormat: $schemaFormat,
            );
        }

        if (strlen($request->getContent()) > $maxBytes) {
            return HeadlessErrorResponse::make(
                FormErrorCode::PayloadTooLarge,
                "Request payload exceeds the maximum allowed size of {$maxKb} KB.",
                413,
                ['max_payload_kb' => $maxKb],
                schemaFormat: $schemaFormat,
            );
        }

        return null;
    }

    /**
     * Map a stateless `guest_headless:<tokenId>` owner key to the deterministic
     * `guest:<hmac>` owner key derived from the normalized 40-char session ID.
     */
    public static function mapGuestOwnerKey(ContextTokenPayload $context, ConfigRepository|string|null $appKeyOrConfig): ?string
    {
        if (! str_starts_with($context->ownerKey, self::GUEST_OWNER_PREFIX)) {
            return $context->ownerKey;
        }

        $appKey = $appKeyOrConfig instanceof ConfigRepository
            ? $appKeyOrConfig->get('app.key', '')
            : ($appKeyOrConfig ?? '');
        if (! is_string($appKey) || $appKey === '') {
            return null;
        }

        $rawSessionId = $context->tokenId !== null && $context->tokenId !== ''
            ? $context->tokenId
            : substr($context->ownerKey, strlen(self::GUEST_OWNER_PREFIX));
        if ($rawSessionId === '') {
            return null;
        }

        $normalizedSessionId = substr(hash('sha256', $rawSessionId), 0, 40);

        return 'guest:'.hash_hmac('sha256', $normalizedSessionId, $appKey);
    }

    public function resolveAuthenticatedUser(Request $request, string $guard): ?Authenticatable
    {
        if (! $this->container->bound('auth')) {
            return null;
        }

        try {
            $user = $this->container->make('auth')->guard($guard)->user();

            return $user instanceof Authenticatable ? $user : null;
        } catch (Throwable $exception) {
            if ($this->container->bound('log')) {
                Log::error('form_builder.headless.guard_resolution_failed', [
                    'guard' => $guard,
                    'exception' => $exception::class,
                ]);
            }

            return null;
        }
    }

    /**
     * @param  list<string>  $abilities
     */
    private function findMissingAbility(Authenticatable $user, array $abilities): ?string
    {
        foreach ($abilities as $ability) {
            if (! method_exists($user, 'tokenCan')) {
                return $ability;
            }

            if ($user->tokenCan($ability) !== true) {
                return $ability;
            }
        }

        return null;
    }

    private function extractTokenId(Authenticatable $user): ?string
    {
        if (! method_exists($user, 'currentAccessToken')) {
            return null;
        }

        $token = $user->currentAccessToken();
        if (! is_object($token) || ! property_exists($token, 'id')) {
            return null;
        }

        $id = $token->id;

        return is_int($id) || is_string($id) ? (string) $id : null;
    }

    private function attachObservabilityContext(
        AbstractForm $form,
        int|string|null $tenantId,
        ?Authenticatable $user,
        ConfigRepository $config,
    ): void {
        if ($this->container->bound(FormBuilderContext::class)) {
            $scoped = $this->container->make(FormBuilderContext::class);
            $scoped->setForm($form);
            $scoped->setUser($user);
            $scoped->setTenantId($tenantId);
            $scoped->setTransport(FormBuilderContext::TRANSPORT_HEADLESS);
        }

        if ($config->get('form-builder.observability.log_context', true) === true) {
            Context::add('form_builder.form_key', $form->id());
            Context::add('form_builder.form_version', $form->version());
            Context::add('form_builder.transport', FormBuilderContext::TRANSPORT_HEADLESS);
            if ($tenantId !== null) {
                Context::addHidden('form_builder.tenant_id', (string) $tenantId);
            }
        }
    }

    private function dispatchRejected(string $formKey, string $reason, ?string $tokenId): void
    {
        if (! $this->container->bound('events')) {
            return;
        }

        $this->container->make('events')->dispatch(new HeadlessTokenRejected(
            formKey: $formKey,
            reason: $reason,
            tokenId: $tokenId,
        ));
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalizeStringKeyedArray(array $input): array
    {
        /** @var array<string, mixed> $out */
        $out = [];
        foreach ($input as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Offline;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Availability\AvailabilityGuard;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\IdempotencyStoreContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Destinations\Models\FormIdempotencyRecord;
use Eidos\Forms\Events\OfflineSubmissionRejected;
use Eidos\Forms\Events\OfflineSubmissionReplayed;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\FormClosedException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Exceptions\OptimisticLockException;
use Eidos\Forms\Exceptions\QuotaExceededException;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\VerifyBotDetection;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Persistence\IdempotencyClaim;
use Eidos\Forms\Persistence\IdempotencyKey;
use Eidos\Forms\Persistence\OptimisticLockGuard;
use Eidos\Forms\Persistence\StoredResponse;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use SensitiveParameter;
use Throwable;

final class OfflineSubmissionService
{
    public const string REPLAY_HEADER = 'X-Form-Builder-Offline-Replay';

    public const string CLIENT_KEY_PATTERN = '/^client:[0-7][0-9A-HJKMNP-TV-Z]{25}\z/';

    public const string AVAILABILITY_RECEIVED_WITHIN_WINDOW = 'received_within_window';

    public const string AVAILABILITY_TOKEN_ISSUED_WITHIN_WINDOW = 'token_issued_within_window';

    public const int DEFAULT_MAX_PAYLOAD_BYTES = 2_097_152;

    private readonly CacheRepository $cache;

    private readonly TenantContext $tenantContext;

    public function __construct(
        private readonly IdempotencyStoreContract $idempotencyStore,
        private readonly Container $container,
        ?CacheRepository $cache = null,
        ?TenantContext $tenantContext = null,
    ) {
        $this->cache = $cache ?? Cache::store();
        $this->tenantContext = $tenantContext ?? new TenantContext($container);
    }

    /**
     * Step 1: Strictly verify the signed context token under offline grace rules.
     *
     * Sets {@see VerifyBotDetection::OFFLINE_REPLAY_ATTRIBUTE} to `true` ONLY after
     * signature, purpose, lock, form, tenant, offline-enabled, auth, owner, grace-window,
     * and payload-size checks all succeed.
     *
     * @throws FormBuilderException
     */
    public function verifyGraceToken(
        Request $request,
        string $formKey,
        bool $enforcePayloadSize = true,
        bool $requireRegistry = false,
    ): ContextTokenPayload {
        $rawToken = $this->extractContextToken($request);
        if ($rawToken === '') {
            throw new FormBuilderException(
                message: 'The form context token is invalid or has expired.',
                errorCode: FormErrorCode::InvalidContextToken->value,
                statusCode: 403,
            );
        }

        $payload = $this->decodeSignedToken($rawToken);
        $now = CarbonImmutable::now('UTC')->getTimestamp();

        try {
            $expectedTenantId = $this->tenantContext->resolve($request);
            $normalizedExpectedTenant = TenantContext::normalize($expectedTenantId);
            $normalizedPayloadTenant = TenantContext::normalize($payload->tenantId);
        } catch (InvalidTenantContextException) {
            throw new FormBuilderException(
                message: 'A valid tenant context is required for this form.',
                errorCode: FormErrorCode::InvalidTenantContext->value,
                statusCode: 403,
            );
        }

        if (
            ! hash_equals($formKey, $payload->formId)
            || ! class_exists($payload->formClass)
            || ! is_subclass_of($payload->formClass, AbstractForm::class)
        ) {
            throw new FormBuilderException(
                message: 'The form context token does not match this form.',
                errorCode: FormErrorCode::InvalidContextToken->value,
                statusCode: 403,
            );
        }

        if ($normalizedExpectedTenant !== null || $normalizedPayloadTenant !== null) {
            if (
                $normalizedExpectedTenant === null
                || $normalizedPayloadTenant === null
                || ! hash_equals($normalizedExpectedTenant, $normalizedPayloadTenant)
            ) {
                throw new FormBuilderException(
                    message: 'The form context token does not match the current tenant.',
                    errorCode: FormErrorCode::InvalidContextToken->value,
                    statusCode: 403,
                );
            }
        }

        if ($payload->purpose !== 'form') {
            throw new FormBuilderException(
                message: 'The form context token purpose is not valid for offline replay.',
                errorCode: FormErrorCode::InvalidContextToken->value,
                statusCode: 403,
            );
        }

        if ($payload->locked) {
            throw new FormBuilderException(
                message: 'This form is currently locked.',
                errorCode: FormErrorCode::AccessLocked->value,
                statusCode: 403,
            );
        }

        $form = $this->resolveFormForPayload($payload, requireRegistry: $requireRegistry, bindRecord: false);
        $offlineSettings = $this->resolveOfflineSettings($form);

        if (! $offlineSettings['enabled']) {
            $this->dispatchRejected($formKey, FormErrorCode::OfflineNotEnabled->value, $payload->ownerKey, $payload->tenantId, 403);

            throw new FormBuilderException(
                message: 'Offline submissions are not enabled for this form.',
                errorCode: FormErrorCode::OfflineNotEnabled->value,
                statusCode: 403,
            );
        }

        if ($offlineSettings['require_auth'] && ! ($request->user() instanceof Authenticatable)) {
            $this->dispatchRejected($formKey, FormErrorCode::Unauthenticated->value, $payload->ownerKey, $payload->tenantId, 401);

            throw new FormBuilderException(
                message: 'Authentication is required to replay offline submissions.',
                errorCode: FormErrorCode::Unauthenticated->value,
                statusCode: 401,
            );
        }

        try {
            $currentOwnerKey = ContextSigner::resolveOwnerKey($request);
        } catch (InvalidContextTokenException) {
            $status = $offlineSettings['require_auth'] ? 401 : 403;
            $code = $offlineSettings['require_auth'] ? FormErrorCode::Unauthenticated : FormErrorCode::OfflineOwnerMismatch;

            throw new FormBuilderException(
                message: $offlineSettings['require_auth']
                    ? 'Authentication is required to replay offline submissions.'
                    : 'Unable to verify the offline submission owner.',
                errorCode: $code->value,
                statusCode: $status,
            );
        }

        if (! hash_equals($payload->ownerKey, $currentOwnerKey)) {
            $this->dispatchRejected($formKey, FormErrorCode::OfflineOwnerMismatch->value, $currentOwnerKey, $payload->tenantId, 403);

            throw new FormBuilderException(
                message: 'This offline submission belongs to a different user.',
                errorCode: FormErrorCode::OfflineOwnerMismatch->value,
                statusCode: 403,
            );
        }

        if ($payload->offlineUntil === null) {
            $this->dispatchRejected($formKey, FormErrorCode::OfflineNotEnabled->value, $payload->ownerKey, $payload->tenantId, 403);

            throw new FormBuilderException(
                message: 'The context token does not authorize offline submission replay.',
                errorCode: FormErrorCode::OfflineNotEnabled->value,
                statusCode: 403,
            );
        }

        if ($payload->expiresAt < $now && $request->header(self::REPLAY_HEADER) !== '1') {
            $this->dispatchRejected($formKey, FormErrorCode::ContextTokenExpired->value, $payload->ownerKey, $payload->tenantId, 403);

            throw new FormBuilderException(
                message: 'The form context token has expired.',
                errorCode: FormErrorCode::ContextTokenExpired->value,
                statusCode: 403,
            );
        }

        if ($payload->offlineUntil <= $now) {
            $this->dispatchRejected($formKey, FormErrorCode::OfflineWindowExpired->value, $payload->ownerKey, $payload->tenantId, 409);

            throw new FormBuilderException(
                message: 'The offline replay window for this submission has expired.',
                errorCode: FormErrorCode::OfflineWindowExpired->value,
                statusCode: 409,
            );
        }

        if ($enforcePayloadSize) {
            $maxBytes = $this->resolveMaxPayloadBytes();
            $contentLength = strlen($request->getContent());
            if ($contentLength > $maxBytes) {
                $this->dispatchRejected($formKey, FormErrorCode::PayloadTooLarge->value, $payload->ownerKey, $payload->tenantId, 413);

                throw new FormBuilderException(
                    message: "Offline submission payload exceeds maximum of {$maxBytes} bytes.",
                    errorCode: FormErrorCode::PayloadTooLarge->value,
                    statusCode: 413,
                );
            }
        }

        // Only set offlineReplay AFTER every single server-side grace check passes.
        $request->attributes->set(VerifyFormContextToken::CONTEXT_ATTRIBUTE, $payload);
        $request->attributes->set(VerifyBotDetection::OFFLINE_REPLAY_ATTRIBUTE, true);

        return $payload;
    }

    /**
     * Step 2: Validate idempotency key (including `client:{ULID}` multi-submit quota under lock)
     * and atomically claim the durable idempotency record.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $fileHashes
     * @return array{key: IdempotencyKey, claim: IdempotencyClaim, fingerprint: string}
     *
     * @throws FormBuilderException
     */
    public function claimIdempotency(
        ContextTokenPayload $payload,
        string $idempotencyKey,
        array $values,
        int $maxQueued,
        ?string $clientItemId = null,
        ?string $clientCapturedAt = null,
        array $fileHashes = [],
    ): array {
        $trimmedKey = trim($idempotencyKey);
        if ($trimmedKey === '') {
            throw new FormBuilderException(
                message: 'An idempotency key is required for offline replay.',
                errorCode: FormErrorCode::ValidationFailed->value,
                statusCode: 422,
            );
        }

        $isServerKey = hash_equals($payload->idempotencyKey, $trimmedKey);
        $isClientKey = false;

        if (! $isServerKey) {
            if (preg_match(self::CLIENT_KEY_PATTERN, $trimmedKey) !== 1) {
                $this->dispatchRejected($payload->formId, FormErrorCode::ValidationFailed->value, $payload->ownerKey, $payload->tenantId, 422);

                throw new FormBuilderException(
                    message: 'Malformed client idempotency key. Expected format client:{ULID}.',
                    errorCode: FormErrorCode::ValidationFailed->value,
                    statusCode: 422,
                );
            }

            if (! $payload->offlineMulti) {
                $this->dispatchRejected($payload->formId, FormErrorCode::ValidationFailed->value, $payload->ownerKey, $payload->tenantId, 422);

                throw new FormBuilderException(
                    message: 'Multi-submit offline keys are not enabled for this token.',
                    errorCode: FormErrorCode::ValidationFailed->value,
                    statusCode: 422,
                );
            }

            if ($payload->tokenId === null || trim($payload->tokenId) === '') {
                throw new FormBuilderException(
                    message: 'Multi-submit offline tokens require a valid tokenId claim.',
                    errorCode: FormErrorCode::ValidationFailed->value,
                    statusCode: 422,
                );
            }

            $isClientKey = true;
        }

        $capturedAt = $this->parseClientCapturedAt($clientCapturedAt);
        $normalizedTenant = TenantContext::normalize($payload->tenantId);
        $safeClientItemId = $clientItemId !== null && trim($clientItemId) !== ''
            ? mb_substr(trim($clientItemId), 0, 36, 'UTF-8')
            : null;

        $key = new IdempotencyKey(
            tenantId: $normalizedTenant,
            formKey: $payload->formId,
            key: $trimmedKey,
            ownerKey: $payload->ownerKey,
            tokenId: $payload->tokenId,
            source: 'offline_replay',
            clientItemId: $safeClientItemId,
            clientCapturedAt: $capturedAt,
        );

        $fingerprint = self::computeFingerprint($values, $fileHashes);

        if ($isClientKey) {
            $tokenId = $payload->tokenId;
            $limit = max(1, $maxQueued);
            $lockKey = "fb:offline-token:{$tokenId}";

            $executeLocked = function () use ($key, $fingerprint, $normalizedTenant, $payload, $trimmedKey, $limit): IdempotencyClaim {
                // Exclude the current key so retries of an already-accepted Nth item return Completed/InProgress/Mismatch instead of multi_submit_limit.
                $otherCount = FormIdempotencyRecord::query()
                    ->forTenant($normalizedTenant)
                    ->where('form_key', $payload->formId)
                    ->where('token_id', $payload->tokenId)
                    ->where('idempotency_key', '!=', $trimmedKey)
                    ->count();

                if ($otherCount >= $limit) {
                    $this->dispatchRejected($payload->formId, FormErrorCode::MultiSubmitLimit->value, $payload->ownerKey, $payload->tenantId, 422);

                    throw new FormBuilderException(
                        message: "Maximum offline queued submission limit ({$limit}) reached for this form session.",
                        errorCode: FormErrorCode::MultiSubmitLimit->value,
                        statusCode: 422,
                    );
                }

                return $this->idempotencyStore->claim($key, $fingerprint);
            };

            $store = $this->cache->getStore();
            if ($store instanceof LockProvider) {
                try {
                    /** @var IdempotencyClaim $claim */
                    $claim = $store->lock($lockKey, 15)->block(10, $executeLocked);
                } catch (LockTimeoutException $exception) {
                    throw new FormBuilderException(
                        message: 'This offline submission is currently busy. Please retry shortly.',
                        errorCode: FormErrorCode::IdempotencyInProgress->value,
                        statusCode: 409,
                        previous: $exception,
                    );
                }
            } else {
                $claim = $executeLocked();
            }
        } else {
            $claim = $this->idempotencyStore->claim($key, $fingerprint);
        }

        if ($claim->isMismatch()) {
            $this->dispatchRejected($payload->formId, FormErrorCode::IdempotencyPayloadMismatch->value, $payload->ownerKey, $payload->tenantId, 409);
        }

        return [
            'key' => $key,
            'claim' => $claim,
            'fingerprint' => $fingerprint,
        ];
    }

    /**
     * Step 3: Check form availability window and quota using server-signed `issuedAt` (never client clocks).
     * Quotas are always checked at receipt time.
     *
     * @throws FormBuilderException
     */
    public function checkAvailability(AbstractForm $form, ContextTokenPayload $payload, string $availabilityMode): void
    {
        $availabilityConfig = $form->getConfig()->getAvailabilityConfig();
        if ($availabilityConfig === null || (! $availabilityConfig->hasWindow() && ! $availabilityConfig->hasQuota())) {
            return;
        }

        $db = $this->container->bound('db') ? $this->container->make('db') : null;

        try {
            if ($availabilityMode === self::AVAILABILITY_TOKEN_ISSUED_WITHIN_WINDOW) {
                if ($availabilityConfig->hasWindow()) {
                    $signedIssuedAt = CarbonImmutable::createFromTimestampUTC($payload->issuedAt);
                    $windowGuard = new AvailabilityGuard(
                        db: $db,
                        clock: static fn (): CarbonImmutable => $signedIssuedAt,
                    );
                    $windowGuard->assertOpen(
                        formKey: $form->id(),
                        config: $availabilityConfig->withMaxSubmissions(null),
                        tenantId: $payload->tenantId,
                        actorKey: $payload->ownerKey,
                    );
                }

                if ($availabilityConfig->hasQuota()) {
                    $quotaGuard = $this->container->bound(AvailabilityGuard::class)
                        ? $this->container->make(AvailabilityGuard::class)
                        : new AvailabilityGuard($db);
                    $quotaGuard->assertOpen(
                        formKey: $form->id(),
                        config: $availabilityConfig->withWindow(null, null),
                        tenantId: $payload->tenantId,
                        actorKey: $payload->ownerKey,
                    );
                }

                return;
            }

            $guard = $this->container->bound(AvailabilityGuard::class)
                ? $this->container->make(AvailabilityGuard::class)
                : new AvailabilityGuard($db);
            $guard->assertOpen(
                formKey: $form->id(),
                config: $availabilityConfig,
                tenantId: $payload->tenantId,
                actorKey: $payload->ownerKey,
            );
        } catch (FormClosedException|QuotaExceededException $exception) {
            $this->dispatchRejected($form->id(), FormErrorCode::FormClosed->value, $payload->ownerKey, $payload->tenantId, 410);

            throw new FormBuilderException(
                message: $exception->getMessage(),
                errorCode: FormErrorCode::FormClosed->value,
                statusCode: 410,
                previous: $exception,
            );
        }
    }

    /**
     * Step 4: Migrate submitted values strictly using signed `contextToken.version` (never body `formVersion`).
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function migrateValuesFromTokenVersion(AbstractForm $form, ContextTokenPayload $payload, array $values): array
    {
        if ($payload->version < $form->version()) {
            return $form->migrateDraft($values, $payload->version);
        }

        return $values;
    }

    /**
     * Step 5: Verify optimistic lock hash and surface per-field conflicts only for `canSee` visible fields.
     *
     * @param  array<string, mixed>  $values
     * @return list<array{path: string, label: string, mine: mixed, theirs: mixed, base: mixed}>
     *
     * @throws FormBuilderException
     */
    public function checkOptimisticLock(
        AbstractForm $form,
        ContextTokenPayload $payload,
        array $values,
        ?Authenticatable $user,
    ): array {
        $record = $form->getRecord();
        if (
            $record === null
            || $payload->optimisticLockHash === null
            || $payload->optimisticLockHash === ''
        ) {
            return [];
        }

        $column = $form->getConfig()->getOptimisticLockColumn();

        try {
            (new OptimisticLockGuard)->assertUnchanged($record, $payload->optimisticLockHash, $column);

            return [];
        } catch (OptimisticLockException $exception) {
            $fresh = $record->newQueryWithoutScopes()->whereKey($record->getKey())->first();
            $conflicts = $fresh instanceof Model
                ? $this->buildVisibleFieldConflicts($form, $fresh, $values, $user)
                : [];

            $this->dispatchRejected($form->id(), FormErrorCode::OptimisticLockConflict->value, $payload->ownerKey, $payload->tenantId, 409);

            throw new FormBuilderException(
                message: $exception->getMessage(),
                errorCode: FormErrorCode::OptimisticLockConflict->value,
                statusCode: 409,
                details: ['conflicts' => $conflicts],
                previous: $exception,
            );
        }
    }

    /**
     * Complete a claimed durable idempotency record after successful execution.
     */
    public function complete(IdempotencyKey $key, StoredResponse $response, ?string $submissionId = null): void
    {
        $this->idempotencyStore->complete($key, $response, $submissionId);
    }

    /**
     * Release a claimed durable idempotency record so subsequent replays can retry.
     */
    public function release(IdempotencyKey $key): void
    {
        $this->idempotencyStore->release($key);
    }

    /**
     * Resolve an AbstractForm instance from the verified token payload and optionally bind its record.
     *
     * @throws FormBuilderException
     */
    public function resolveFormForPayload(
        ContextTokenPayload $payload,
        bool $requireRegistry = false,
        bool $bindRecord = true,
    ): AbstractForm {
        $form = null;

        if ($this->container->bound(FormBuilderRegistry::class)) {
            $registry = $this->container->make(FormBuilderRegistry::class);
            if ($registry->hasForm($payload->formId)) {
                $form = $registry->resolve($payload->formId);
            } elseif ($requireRegistry) {
                throw new FormBuilderException(
                    message: "Form [{$payload->formId}] is not registered for package offline replay.",
                    errorCode: FormErrorCode::FormNotFound->value,
                    statusCode: 404,
                );
            }
        } elseif ($requireRegistry) {
            throw new FormBuilderException(
                message: "Form [{$payload->formId}] is not registered for package offline replay.",
                errorCode: FormErrorCode::FormNotFound->value,
                statusCode: 404,
            );
        }

        if ($form === null) {
            $resolved = $this->container->make($payload->formClass);
            if (! $resolved instanceof AbstractForm) {
                throw new FormBuilderException(
                    message: 'The form context token references an invalid form class.',
                    errorCode: FormErrorCode::InvalidContextToken->value,
                    statusCode: 403,
                );
            }
            $form = $resolved;
        }

        if ($bindRecord && $payload->subjectType !== null && $payload->subjectId !== null) {
            $subjectClass = $payload->subjectType;
            if (class_exists($subjectClass) && is_subclass_of($subjectClass, Model::class)) {
                $record = $subjectClass::query()->find($payload->subjectId);
                if ($record instanceof Model) {
                    $form->forRecord($record);
                }
            }
        }

        return $form;
    }

    /**
     * Resolve effective offline settings for a form combining global kill switch and form config.
     *
     * @return array{enabled: bool, require_auth: bool, max_queued: int, availability: string}
     */
    public function resolveOfflineSettings(AbstractForm $form): array
    {
        $config = $this->container->bound('config') ? $this->container->make('config') : null;
        $global = $config !== null ? $config->get('form-builder.integrations.offline', []) : [];
        $globalArr = is_array($global) ? $global : [];

        $globalEnabled = ($globalArr['enabled'] ?? false) === true;
        $requireAuth = ($globalArr['require_auth'] ?? true) === true;
        $maxQueued = max(1, is_numeric($globalArr['max_queued'] ?? null) ? (int) $globalArr['max_queued'] : OfflineSchemaConfig::DEFAULT_MAX_QUEUED);
        $availability = self::AVAILABILITY_RECEIVED_WITHIN_WINDOW;

        return $this->resolveFormOfflineSettings(
            formConfig: $form->getConfig(),
            globalEnabled: $globalEnabled,
            requireAuth: $requireAuth,
            maxQueued: $maxQueued,
            availability: $availability,
        );
    }

    /**
     * @return array{enabled: bool, require_auth: bool, max_queued: int, availability: string}
     */
    private function resolveFormOfflineSettings(
        object $formConfig,
        bool $globalEnabled,
        bool $requireAuth,
        int $maxQueued,
        string $availability,
    ): array {
        $formEnabled = true;

        if (method_exists($formConfig, 'getOfflineConfig')) {
            $offlineConfig = $formConfig->getOfflineConfig();
            if ($offlineConfig instanceof OfflineSchemaConfig) {
                $formEnabled = $offlineConfig->enabled;
                $requireAuth = $offlineConfig->requireAuth;
                $maxQueued = max(1, $offlineConfig->maxQueued);
                $availability = $offlineConfig->availability;
            } else {
                $formEnabled = false;
            }
        }

        return [
            'enabled' => $globalEnabled && $formEnabled,
            'require_auth' => $requireAuth,
            'max_queued' => $maxQueued,
            'availability' => $availability,
        ];
    }

    /**
     * Mint a short-lived strictly internal execution token carrying the already-verified
     * signed claims so `AbstractForm::submit()` can execute the full submission pipeline
     * under offline grace without exposing a renewed token to the client.
     */
    public function mintInternalExecutionToken(
        ContextTokenPayload $verified,
        string $idempotencyKey,
        int $ttlSeconds = 120,
    ): string {
        $meta = $verified->meta;
        $meta['offlineReplay'] = true;

        $executionPayload = new ContextTokenPayload(
            v: $verified->v,
            purpose: $verified->purpose,
            formClass: $verified->formClass,
            formId: $verified->formId,
            version: $verified->version,
            subjectType: $verified->subjectType,
            subjectId: $verified->subjectId,
            tenantId: $verified->tenantId,
            ownerKey: $verified->ownerKey,
            idempotencyKey: $idempotencyKey,
            optimisticLockHash: $verified->optimisticLockHash,
            allowedProviders: $verified->allowedProviders,
            allowedUploads: $verified->allowedUploads,
            issuedAt: $verified->issuedAt,
            expiresAt: CarbonImmutable::now('UTC')->getTimestamp() + max(30, min(300, $ttlSeconds)),
            meta: $meta,
            allowedLookups: $verified->allowedLookups,
            allowedCreateForms: $verified->allowedCreateForms,
            tokenId: $verified->tokenId,
            schemaHash: $verified->schemaHash,
            tz: $verified->tz,
            submissionId: $verified->submissionId,
            editGrant: $verified->editGrant,
            offlineUntil: $verified->offlineUntil,
            offlineMulti: $verified->offlineMulti,
            authHash: $verified->authHash,
            invitationId: $verified->invitationId,
            locked: false,
            seed: $verified->seed,
            attemptId: $verified->attemptId,
            vars: $verified->vars,
            varsHash: $verified->varsHash,
            envelopeId: $verified->envelopeId,
            signerId: $verified->signerId,
            contentHash: $verified->contentHash,
            experiments: $verified->experiments,
        );

        return ContextSigner::issue($executionPayload);
    }

    /**
     * Dispatch the zero-PII OfflineSubmissionReplayed event.
     */
    public function dispatchReplayed(
        ContextTokenPayload $payload,
        ?string $submissionId,
        ?string $reference,
        ?CarbonImmutable $clientCapturedAt,
        bool $idempotentReplay = false,
    ): void {
        if (! $this->container->bound('events')) {
            return;
        }

        $delaySeconds = max(0, CarbonImmutable::now('UTC')->getTimestamp() - $payload->issuedAt);

        Event::dispatch(new OfflineSubmissionReplayed(
            formKey: $payload->formId,
            submissionId: $submissionId,
            reference: $reference,
            tokenIssuedAt: $payload->issuedAt,
            clientCapturedAt: $clientCapturedAt,
            replayDelaySeconds: $delaySeconds,
            tenantId: $payload->tenantId,
            idempotentReplay: $idempotentReplay,
        ));
    }

    /**
     * Dispatch the zero-PII OfflineSubmissionRejected event (ownerKey hashed with SHA-256).
     */
    public function dispatchRejected(
        string $formKey,
        string $errorCode,
        string $ownerKey,
        int|string|null $tenantId = null,
        ?int $httpStatus = null,
    ): void {
        if (! $this->container->bound('events')) {
            return;
        }

        Event::dispatch(new OfflineSubmissionRejected(
            formKey: $formKey,
            errorCode: $errorCode,
            ownerKeyHash: hash('sha256', $ownerKey),
            tenantId: $tenantId,
            httpStatus: $httpStatus,
        ));
    }

    /**
     * Compute a deterministic SHA-256 fingerprint over canonicalized values and sorted file hashes.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $fileHashes
     */
    public static function computeFingerprint(array $values, array $fileHashes = []): string
    {
        $canonicalValues = $fileHashes !== [] ? self::stripTempUploadTokens($values) : $values;
        $normalized = self::canonicalize($canonicalValues);
        $sortedFileHashes = $fileHashes;
        sort($sortedFileHashes, SORT_STRING);

        $encoded = json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return hash('sha256', $encoded.'|'.implode(',', $sortedFileHashes));
    }

    public function parseClientCapturedAt(?string $raw): ?CarbonImmutable
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($raw)->setTimezone('UTC');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Extract context token strictly from headers or request body (never query strings).
     */
    private function extractContextToken(Request $request): string
    {
        foreach (['X-Form-Context-Token', 'X-Form-Context'] as $header) {
            $value = $request->header($header);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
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
     * @throws FormBuilderException
     */
    private function decodeSignedToken(#[SensitiveParameter] string $rawToken): ContextTokenPayload
    {
        try {
            $json = Crypt::decryptString($rawToken);
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($decoded) || ($decoded['v'] ?? null) !== 1) {
                throw new InvalidContextTokenException('Unsupported form context token payload.');
            }

            return ContextTokenPayload::fromArray($decoded);
        } catch (Throwable) {
            throw new FormBuilderException(
                message: 'The form context token is invalid or has expired.',
                errorCode: FormErrorCode::InvalidContextToken->value,
                statusCode: 403,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $values
     * @return list<array{path: string, label: string, mine: mixed, theirs: mixed, base: mixed}>
     */
    private function buildVisibleFieldConflicts(
        AbstractForm $form,
        Model $freshRecord,
        array $values,
        ?Authenticatable $user,
    ): array {
        $context = [
            'user' => $user,
            'record' => $freshRecord,
            'form' => $form,
        ];

        $conflicts = [];
        $this->collectVisibleConflicts($form->resolvedSchema(), '', $freshRecord, $values, $context, $conflicts);

        return $conflicts;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $context
     * @param  list<array{path: string, label: string, mine: mixed, theirs: mixed, base: mixed}>  $conflicts
     */
    private function collectVisibleConflicts(
        array $nodes,
        string $prefix,
        Model $freshRecord,
        array $values,
        array $context,
        array &$conflicts,
    ): void {
        foreach ($nodes as $node) {
            if (! $node->isVisible($values, $context)) {
                continue;
            }

            if ($node instanceof ContainerContract) {
                $nodePrefix = $node->getPrefix();
                $nextPrefix = ($nodePrefix !== null && $nodePrefix !== '')
                    ? ($prefix === '' ? $nodePrefix : "{$prefix}.{$nodePrefix}")
                    : $prefix;

                $this->collectVisibleConflicts($node->getChildren(), $nextPrefix, $freshRecord, $values, $context, $conflicts);

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $path = $node->getPath();
            if ($path === '') {
                $path = $node->getName();
            }

            $fullPath = ($prefix !== '' && ! str_starts_with($path, $prefix.'.'))
                ? "{$prefix}.{$path}"
                : $path;

            if ($fullPath === '' || $node->isSensitive() || $node->isEncrypted()) {
                continue;
            }

            $mine = PathResolver::get($values, $fullPath);
            $rawTheirs = data_get($freshRecord, $fullPath);
            $theirs = $rawTheirs instanceof DateTimeInterface
                ? CarbonImmutable::instance($rawTheirs)->setTimezone('UTC')->toIso8601ZuluString()
                : $rawTheirs;
            if ($mine !== $theirs) {
                $conflicts[] = [
                    'path' => $fullPath,
                    'label' => $node instanceof AbstractField ? $node->getLabel() : $node->getName(),
                    'mine' => $mine,
                    'theirs' => $theirs,
                    'base' => null,
                ];
            }
        }
    }

    private function resolveMaxPayloadBytes(): int
    {
        if (! $this->container->bound('config')) {
            return self::DEFAULT_MAX_PAYLOAD_BYTES;
        }

        $configured = $this->container->make('config')->get(
            'form-builder.integrations.offline.max_payload_bytes',
            self::DEFAULT_MAX_PAYLOAD_BYTES,
        );

        return is_int($configured) && $configured > 0
            ? $configured
            : (is_numeric($configured) && (int) $configured > 0 ? (int) $configured : self::DEFAULT_MAX_PAYLOAD_BYTES);
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::canonicalize($item), $value);
        }

        $sorted = [];
        $keys = array_keys($value);
        sort($keys, SORT_STRING);
        foreach ($keys as $key) {
            $sorted[(string) $key] = self::canonicalize($value[$key]);
        }

        return $sorted;
    }

    private static function stripTempUploadTokens(mixed $value): mixed
    {
        if (is_string($value)) {
            return str_starts_with($value, 'tmp_') ? '__file_token__' : $value;
        }

        if (! is_array($value)) {
            return $value;
        }

        $result = [];
        foreach ($value as $key => $item) {
            $result[$key] = self::stripTempUploadTokens($item);
        }

        return $result;
    }
}

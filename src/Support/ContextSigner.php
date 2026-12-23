<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Eidos\Forms\Contracts\HeadlessFormRegistryContract;
use Eidos\Forms\Embed\EmbedPolicy;
use Eidos\Forms\Embed\EmbedTokenService;
use Eidos\Forms\Embed\OriginValidator;
use Eidos\Forms\Events\FormContextUserMismatch;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Headless\HeadlessConfig;
use Eidos\Forms\Headless\HeadlessRequestGuard;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ContextSigner
{
    public const GUEST_LINK_PREFIX = 'guest_link:';

    public const HEADLESS_GUEST_PREFIX = 'guest_headless:';

    public const EMBED_OWNER_PREFIX = 'embed:';

    public const EMBED_SESSION_HEADER = 'X-Form-Embed-Session';

    public const GUEST_SESSION_KEY_PREFIX = 'form_builder.guest_links.';

    public const GUEST_LINK_ATTRIBUTE = 'form_builder_guest_link';

    public const GUEST_TOKEN_HEADER = 'X-Form-Guest-Token';

    public static function issue(ContextTokenPayload $payload): string
    {
        try {
            $json = json_encode($payload->toArray(), JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidContextTokenException('Unable to encode form context token payload.', previous: $exception);
        }

        return Crypt::encryptString($json);
    }

    public static function verify(
        string $token,
        Request $request,
        string $expectedFormKey,
        bool $allowSchemaLoad = false,
        int|string|null $expectedTenantId = null,
        bool $allowConsumedGuestLink = false,
        bool $allowPreview = false,
        bool $allowLocked = false,
    ): ContextTokenPayload {
        $payload = self::decodeAndValidateBase($token, $expectedFormKey, $expectedTenantId);

        // 5. Purpose check (strict: never accept purpose='guest' on regular endpoints,
        //    and only accept purpose='preview' when the caller explicitly opts in).
        $allowedPurposes = $allowSchemaLoad ? ['schema_load', 'form'] : ['form'];
        if ($allowPreview) {
            $allowedPurposes[] = 'preview';
        }
        if (! in_array($payload->purpose, $allowedPurposes, true)) {
            throw new InvalidContextTokenException('The form context token purpose is not valid for this endpoint.');
        }

        // 5b. Locked access gate enforcement: only explicit allow_locked/schema_load flows pass locked tokens.
        if ($payload->locked && ! $allowLocked && ! $allowSchemaLoad) {
            throw new InvalidContextTokenException(
                'This form is currently locked.',
                errorCode: FormErrorCode::AccessLocked->value,
                statusCode: 403,
            );
        }

        // 6. Owner key binding (guest_link:* tokens bind to the session minted by GuestFormController@show,
        //    or require the original signed guest token header for stateless JSON APIs).
        //    Note: authHash mismatch (409 context_user_mismatch) is enforced on refresh/csrf endpoints
        //    (verifyForRefreshWithResolvers) so cross-user replays on standard endpoints preserve 403 invalid_context_token.
        if (str_starts_with($payload->ownerKey, self::GUEST_LINK_PREFIX)) {
            self::assertGuestLinkBinding($payload, $request, $expectedFormKey, $expectedTenantId, $allowConsumedGuestLink);
        } elseif (str_starts_with($payload->ownerKey, self::HEADLESS_GUEST_PREFIX)) {
            self::assertHeadlessGuestBinding($payload, $request, $expectedFormKey);
        } elseif (str_starts_with($payload->ownerKey, self::EMBED_OWNER_PREFIX)) {
            self::assertEmbedSessionBinding($payload, $request, $expectedFormKey, $expectedTenantId);
        } elseif (! hash_equals($payload->ownerKey, self::resolveOwnerKey($request))) {
            throw new InvalidContextTokenException('The form context token does not match the current user or session.');
        }

        return $payload;
    }

    /**
     * Verify a `purpose === 'form'` context token for refresh, permitting tokens expired
     * within `$graceMinutes` past `expiresAt` while preserving all binding and single-use checks.
     *
     * @param  class-string<AbstractForm>  $expectedFormClass
     */
    public static function verifyForRefresh(
        string $token,
        string $expectedFormClass,
        string $expectedFormId,
        string $expectedOwnerKey,
        int|string|null $expectedTenantId = null,
        int $graceMinutes = 60,
        ?Request $request = null,
    ): ContextTokenPayload {
        return self::verifyForRefreshWithResolvers(
            token: $token,
            expectedFormId: $expectedFormId,
            expectedFormClassResolver: static fn (ContextTokenPayload $_): string => $expectedFormClass,
            expectedOwnerKeyResolver: static fn (): string => $expectedOwnerKey,
            expectedTenantId: $expectedTenantId,
            graceMinutes: $graceMinutes,
            request: $request,
        );
    }

    /**
     * Decrypt a context token once and verify it for refresh while resolving expected form class
     * and owner key from the decoded payload. Bindings and expiry are verified before emitting
     * `preview_token_read_only` (when opted in).
     *
     * @param  callable(ContextTokenPayload): (class-string<AbstractForm>|null)  $expectedFormClassResolver
     * @param  callable(ContextTokenPayload): string  $expectedOwnerKeyResolver
     */
    public static function verifyForRefreshWithResolvers(
        string $token,
        string $expectedFormId,
        callable $expectedFormClassResolver,
        callable $expectedOwnerKeyResolver,
        int|string|null $expectedTenantId = null,
        int $graceMinutes = 60,
        ?Request $request = null,
        bool $reportPreviewReadOnly = false,
    ): ContextTokenPayload {
        $graceSeconds = $graceMinutes <= 0
            ? 0
            : ($graceMinutes > intdiv(PHP_INT_MAX, 60) ? PHP_INT_MAX : $graceMinutes * 60);

        $payload = self::decodeTokenPayload($token);
        self::validateBasePayload($payload, $expectedFormId, $expectedTenantId, enforceExpiry: false);

        $expectedFormClass = $expectedFormClassResolver($payload);
        if ($expectedFormClass === null || ! hash_equals($expectedFormClass, $payload->formClass)) {
            throw new InvalidContextTokenException('The form context token does not match this form class.');
        }

        if ($request !== null) {
            self::assertAuthHashMatches($payload, $request);
        }

        $expectedOwnerKey = $expectedOwnerKeyResolver($payload);
        if (! hash_equals($expectedOwnerKey, $payload->ownerKey)) {
            throw new InvalidContextTokenException('The form context token does not match the current user or session.');
        }

        $isGuestLink = str_starts_with($payload->ownerKey, self::GUEST_LINK_PREFIX);
        if ($isGuestLink) {
            if ($request !== null) {
                // Defer single-use consumption check until after purpose validation.
                self::assertGuestLinkBinding($payload, $request, $expectedFormId, $expectedTenantId, allowConsumedGuestLink: true);
            } elseif (self::extractGuestLinkId($payload->ownerKey) === null) {
                throw new InvalidContextTokenException('The guest form context token is invalid.');
            }
        } elseif (str_starts_with($payload->ownerKey, self::HEADLESS_GUEST_PREFIX)) {
            self::assertHeadlessGuestBinding($payload, $request, $expectedFormId);
        } elseif (str_starts_with($payload->ownerKey, self::EMBED_OWNER_PREFIX)) {
            if ($request === null) {
                throw new InvalidContextTokenException('A valid embed session header is required.');
            }
            self::assertEmbedSessionBinding($payload, $request, $expectedFormId, $expectedTenantId);
        }

        $now = Carbon::now()->getTimestamp();

        if ($payload->purpose === 'preview') {
            if ($payload->expiresAt < $now) {
                throw new InvalidContextTokenException('The form context token has expired.');
            }

            if ($reportPreviewReadOnly) {
                throw new InvalidContextTokenException(
                    'Preview tokens are read-only and cannot access this endpoint.',
                    errorCode: FormErrorCode::PreviewTokenReadOnly->value,
                    statusCode: 403,
                );
            }

            throw new InvalidContextTokenException('The form context token purpose is not valid for refresh.');
        }

        if ($payload->purpose !== 'form') {
            throw new InvalidContextTokenException('The form context token purpose is not valid for refresh.');
        }

        if ($isGuestLink) {
            $linkId = self::extractGuestLinkId($payload->ownerKey);
            if (
                $linkId !== null
                && ($payload->meta['singleUse'] ?? false) === true
                && self::isGuestLinkConsumed($expectedFormId, $linkId, $expectedTenantId)
            ) {
                throw new InvalidContextTokenException(
                    'This guest link has already been used.',
                    errorCode: FormErrorCode::GuestLinkConsumed->value,
                    statusCode: 410,
                );
            }
        }

        if ($payload->expiresAt < $now && $graceSeconds < PHP_INT_MAX && $payload->expiresAt < ($now - $graceSeconds)) {
            throw new InvalidContextTokenException(
                'The form context token has expired and can no longer be refreshed.',
                errorCode: FormErrorCode::ContextTokenExpired->value,
                statusCode: 403,
            );
        }

        return $payload;
    }

    /**
     * Verify a context token for continuing an existing resumable upload session.
     *
     * Tolerates expired `expiresAt` ONLY for authentic `purpose === 'form'`, non-preview,
     * non-locked tokens whose owner binding (including guest links) and tenant match.
     */
    public static function verifyForResumableExisting(
        string $token,
        Request $request,
        string $expectedFormKey,
        int|string|null $expectedTenantId = null,
    ): ContextTokenPayload {
        $payload = self::decodeTokenPayload($token);
        self::validateBasePayload($payload, $expectedFormKey, $expectedTenantId, enforceExpiry: false);

        if ($payload->purpose === 'preview') {
            throw new InvalidContextTokenException(
                'Preview tokens are read-only and cannot access this endpoint.',
                errorCode: FormErrorCode::PreviewTokenReadOnly->value,
                statusCode: 403,
            );
        }

        if ($payload->purpose !== 'form') {
            throw new InvalidContextTokenException('The form context token purpose is not valid for this endpoint.');
        }

        if ($payload->locked) {
            throw new InvalidContextTokenException(
                'This form is currently locked.',
                errorCode: FormErrorCode::AccessLocked->value,
                statusCode: 403,
            );
        }

        if (str_starts_with($payload->ownerKey, self::GUEST_LINK_PREFIX)) {
            self::assertGuestLinkBinding($payload, $request, $expectedFormKey, $expectedTenantId, allowConsumedGuestLink: false);
        } elseif (str_starts_with($payload->ownerKey, self::HEADLESS_GUEST_PREFIX)) {
            self::assertHeadlessGuestBinding($payload, $request, $expectedFormKey);
        } elseif (str_starts_with($payload->ownerKey, self::EMBED_OWNER_PREFIX)) {
            self::assertEmbedSessionBinding($payload, $request, $expectedFormKey, $expectedTenantId);
        } elseif (! hash_equals($payload->ownerKey, self::resolveOwnerKey($request))) {
            throw new InvalidContextTokenException('The form context token does not match the current user or session.');
        }

        return $payload;
    }

    /**
     * Strictly verify an encrypted guest link URL token (`purpose === 'guest'`).
     */
    public static function verifyGuestToken(
        string $token,
        Request $request,
        string $expectedFormKey,
        int|string|null $expectedTenantId = null,
    ): ContextTokenPayload {
        $payload = self::decodeAndValidateBase($token, $expectedFormKey, $expectedTenantId);

        if ($payload->purpose !== 'guest') {
            throw new InvalidContextTokenException('The guest link token purpose is invalid.');
        }

        if (self::extractGuestLinkId($payload->ownerKey) === null) {
            throw new InvalidContextTokenException('The guest link token is missing a valid guest link identifier.');
        }

        return $payload;
    }

    public static function extractGuestLinkId(string $ownerKey): ?string
    {
        if (! str_starts_with($ownerKey, self::GUEST_LINK_PREFIX)) {
            return null;
        }

        $linkId = substr($ownerKey, strlen(self::GUEST_LINK_PREFIX));
        if ($linkId === '' || preg_match('/^[A-Za-z0-9\-_]{1,120}\z/', $linkId) !== 1) {
            return null;
        }

        return $linkId;
    }

    public static function guestSessionBinding(Request $request, string $ownerKey): string
    {
        $linkId = self::extractGuestLinkId($ownerKey);
        if ($linkId === null) {
            throw new InvalidContextTokenException('Invalid guest link identifier.');
        }

        if (! $request->hasSession()) {
            throw new InvalidContextTokenException('A session is required for guest session binding.');
        }

        $sessionId = $request->session()->getId();
        if ($sessionId === '') {
            throw new InvalidContextTokenException('Unable to resolve guest session identifier.');
        }

        $signingKey = self::resolveAppKey();

        return hash_hmac('sha256', $linkId.'|'.$sessionId, $signingKey);
    }

    public static function isGuestLinkConsumed(string $formKey, string $linkId, int|string|null $tenantId = null): bool
    {
        $key = self::guestLinkCacheKey($formKey, $linkId, $tenantId);

        return (bool) self::guestLinkCacheStore()->get($key, false);
    }

    public static function consumeGuestLink(
        string $formKey,
        string $linkId,
        int $expiresAt,
        int|string|null $tenantId = null,
    ): bool {
        $key = self::guestLinkCacheKey($formKey, $linkId, $tenantId);
        $ttl = max(60, $expiresAt - Carbon::now()->getTimestamp());

        return self::guestLinkCacheStore()->add($key, true, $ttl);
    }

    public static function releaseGuestLink(
        string $formKey,
        string $linkId,
        int|string|null $tenantId = null,
    ): void {
        try {
            $key = self::guestLinkCacheKey($formKey, $linkId, $tenantId);
            self::guestLinkCacheStore()->forget($key);
        } catch (Throwable $exception) {
            try {
                if (IlluminateContainer::getInstance()->bound('log')) {
                    Log::warning('Failed to release single-use guest link marker after rollback.', [
                        'form_key' => $formKey,
                        'exception' => $exception::class,
                    ]);
                }
            } catch (Throwable) {
                // Logging failures must never mask the primary rollback exception.
            }
        }
    }

    public static function guestLinkLockKey(string $formKey, string $linkId, int|string|null $tenantId = null): string
    {
        return self::guestLinkCacheKey($formKey, $linkId, $tenantId).':lock';
    }

    public static function guestLinkCacheStore(): CacheRepository
    {
        $container = IlluminateContainer::getInstance();
        $storeName = null;
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.guest.single_use_store');
            if (is_string($raw) && trim($raw) !== '') {
                $storeName = trim($raw);
            }
        }

        return Cache::store($storeName);
    }

    public static function resolveOwnerKey(Request $request): string
    {
        $user = $request->user();
        if ($user !== null) {
            $identifier = $user->getAuthIdentifier();
            if (! is_int($identifier) && ! is_string($identifier)) {
                throw new InvalidContextTokenException('Authenticated user identifier is invalid.');
            }

            return 'user:'.(string) $identifier;
        }

        if (! $request->hasSession()) {
            throw new InvalidContextTokenException('A session is required for guest form context tokens.');
        }

        $sessionId = $request->session()->getId();
        if ($sessionId === '') {
            throw new InvalidContextTokenException('Unable to resolve guest session identifier.');
        }

        return 'guest:'.hash_hmac('sha256', $sessionId, self::resolveAppKey());
    }

    /**
     * Compute a stable, zero-PII auth hash representing the current user (or guest state).
     */
    public static function computeAuthHash(Request $request): string
    {
        $user = $request->user();
        if ($user !== null) {
            $identifier = $user->getAuthIdentifier();
            $identity = 'user:'.$user::class.':'.(is_scalar($identifier) ? (string) $identifier : '');
        } else {
            $identity = 'guest';
        }

        return hash_hmac('sha256', $identity, self::resolveAppKey());
    }

    private static function assertAuthHashMatches(ContextTokenPayload $payload, Request $request): void
    {
        if ($payload->authHash === null || $payload->authHash === '') {
            return;
        }

        $currentAuthHash = self::computeAuthHash($request);
        if (! hash_equals($payload->authHash, $currentAuthHash)) {
            if (IlluminateContainer::getInstance()->bound('events')) {
                Event::dispatch(new FormContextUserMismatch(
                    formKey: $payload->formId,
                    tenantId: $payload->tenantId,
                    originalAuthHash: $payload->authHash,
                    currentAuthHash: $currentAuthHash,
                ));
            }

            throw new InvalidContextTokenException(
                'Your account changed while this form was open. Please reload before continuing.',
                errorCode: 'context_user_mismatch',
                statusCode: 409,
            );
        }
    }

    private static function decodeAndValidateBase(
        string $token,
        string $expectedFormKey,
        int|string|null $expectedTenantId,
    ): ContextTokenPayload {
        $payload = self::decodeTokenPayload($token);

        return self::validateBasePayload($payload, $expectedFormKey, $expectedTenantId, enforceExpiry: true);
    }

    private static function decodeTokenPayload(string $token): ContextTokenPayload
    {
        // 1. Non-empty token & Crypt decryption.
        if (trim($token) === '') {
            throw new InvalidContextTokenException('Form context token is missing.');
        }

        try {
            $json = Crypt::decryptString($token);
        } catch (DecryptException $exception) {
            throw new InvalidContextTokenException('The form context token is invalid or has expired.', previous: $exception);
        }

        // 2. JSON array with v === 1.
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidContextTokenException('Malformed form context token payload.', previous: $exception);
        }

        if (! is_array($decoded) || ($decoded['v'] ?? null) !== 1) {
            throw new InvalidContextTokenException('Unsupported form context token payload.');
        }

        return ContextTokenPayload::fromArray($decoded);
    }

    private static function validateBasePayload(
        ContextTokenPayload $payload,
        string $expectedFormKey,
        int|string|null $expectedTenantId,
        bool $enforceExpiry,
    ): ContextTokenPayload {
        // 3. Expiration check.
        if ($enforceExpiry && $payload->expiresAt < Carbon::now()->getTimestamp()) {
            throw new InvalidContextTokenException('The form context token has expired.');
        }

        // 4. Form key binding.
        if (! hash_equals($expectedFormKey, $payload->formId)) {
            throw new InvalidContextTokenException('The form context token does not match this form.');
        }

        // 5. Form class integrity.
        if (! class_exists($payload->formClass) || ! is_subclass_of($payload->formClass, AbstractForm::class)) {
            throw new InvalidContextTokenException('The form context token references an invalid form class.');
        }

        // 6. Tenant binding (constant-time normalized match against active tenant context).
        try {
            $normalizedExpectedTenant = TenantContext::normalize($expectedTenantId);
            $normalizedPayloadTenant = TenantContext::normalize($payload->tenantId);
        } catch (InvalidTenantContextException $exception) {
            throw new InvalidContextTokenException('The form context token tenant context is invalid.', previous: $exception);
        }

        if ($normalizedExpectedTenant !== null || $normalizedPayloadTenant !== null) {
            if (
                $normalizedExpectedTenant === null
                || $normalizedPayloadTenant === null
                || ! hash_equals($normalizedExpectedTenant, $normalizedPayloadTenant)
            ) {
                throw new InvalidContextTokenException('The form context token does not match the current tenant.');
            }
        }

        return $payload;
    }

    private static function assertGuestLinkBinding(
        ContextTokenPayload $payload,
        Request $request,
        string $expectedFormKey,
        int|string|null $expectedTenantId,
        bool $allowConsumedGuestLink = false,
    ): void {
        $linkId = self::extractGuestLinkId($payload->ownerKey);
        if ($linkId === null) {
            throw new InvalidContextTokenException('The guest form context token is invalid.');
        }

        if ($request->hasSession()) {
            $storedBinding = $request->session()->get(self::GUEST_SESSION_KEY_PREFIX.$linkId);
            $expectedBinding = self::guestSessionBinding($request, $payload->ownerKey);

            if (! is_string($storedBinding) || ! hash_equals($expectedBinding, $storedBinding)) {
                throw new InvalidContextTokenException('The guest form context token does not match the current session.');
            }
        } else {
            $headerGuestToken = $request->header(self::GUEST_TOKEN_HEADER);
            if (! is_string($headerGuestToken) || trim($headerGuestToken) === '') {
                throw new InvalidContextTokenException('A verified guest link session or token header is required.');
            }

            $guestPayload = self::verifyGuestToken(trim($headerGuestToken), $request, $expectedFormKey, $expectedTenantId);
            if (! hash_equals($guestPayload->ownerKey, $payload->ownerKey)) {
                throw new InvalidContextTokenException('The guest form context token does not match the provided guest link token.');
            }
        }

        if (
            ! $allowConsumedGuestLink
            && ($payload->meta['singleUse'] ?? false) === true
            && self::isGuestLinkConsumed($expectedFormKey, $linkId, $expectedTenantId)
        ) {
            throw new InvalidContextTokenException(
                'This guest link has already been used.',
                errorCode: FormErrorCode::GuestLinkConsumed->value,
                statusCode: 410,
            );
        }
    }

    private static function assertHeadlessGuestBinding(
        ContextTokenPayload $payload,
        ?Request $request,
        string $expectedFormKey,
    ): void {
        if (
            ! $request instanceof Request
            || $request->attributes->get(HeadlessRequestGuard::VERIFIED_REQUEST_ATTRIBUTE) !== true
            || $request->user() !== null
        ) {
            throw new InvalidContextTokenException('The headless guest context token cannot be used outside a verified guest headless request.');
        }

        $container = IlluminateContainer::getInstance();
        $config = $container->bound('config') ? $container->make('config') : null;
        if (! $config instanceof ConfigRepository || $config->get('form-builder.headless.enabled', false) !== true) {
            throw new InvalidContextTokenException('Headless API access is disabled.');
        }

        if (($payload->meta['transport'] ?? null) !== 'headless') {
            throw new InvalidContextTokenException('The headless guest context token transport is invalid.');
        }

        if (
            $payload->tokenId === null
            || $payload->tokenId === ''
            || ! hash_equals(self::HEADLESS_GUEST_PREFIX.$payload->tokenId, $payload->ownerKey)
        ) {
            throw new InvalidContextTokenException('The headless guest context token is invalid.');
        }

        if (! $container->bound(HeadlessFormRegistryContract::class)) {
            throw new InvalidContextTokenException('The headless form registry is unavailable.');
        }

        $registeredClass = $container->make(HeadlessFormRegistryContract::class)->resolve($expectedFormKey);
        if ($registeredClass === null || ! hash_equals($registeredClass, $payload->formClass)) {
            throw new InvalidContextTokenException('The form is not enabled for headless access.');
        }

        $form = $container->make($payload->formClass);
        if (! $form instanceof AbstractForm || ! HeadlessConfig::fromForm($form, $config)->guest) {
            throw new InvalidContextTokenException('Guest headless access is not enabled for this form.');
        }
    }

    private static function assertEmbedSessionBinding(
        ContextTokenPayload $payload,
        Request $request,
        string $expectedFormKey,
        int|string|null $expectedTenantId,
    ): void {
        $headerSession = $request->header(self::EMBED_SESSION_HEADER);
        if (! is_string($headerSession) || trim($headerSession) === '') {
            throw new InvalidContextTokenException('A valid embed session header is required.');
        }

        $container = IlluminateContainer::getInstance();
        $config = $container->bound('config') ? $container->make('config') : null;
        if (! $config instanceof ConfigRepository || $config->get('form-builder.embed.enabled', false) !== true) {
            throw new InvalidContextTokenException('Embed access is disabled.');
        }

        $tokenService = $container->bound(EmbedTokenService::class)
            ? $container->make(EmbedTokenService::class)
            : new EmbedTokenService;

        $policy = $container->bound(EmbedPolicy::class)
            ? $container->make(EmbedPolicy::class)
            : new EmbedPolicy($container);
        $allowHttp = $policy->allowsHttpOrigins();

        $claims = $tokenService->verifySession(
            token: trim($headerSession),
            expectedFormKey: $expectedFormKey,
            expectedOrigin: null,
            expectedTenantId: $expectedTenantId,
            allowHttp: $allowHttp,
        );

        if ($claims === null || ! hash_equals(self::EMBED_OWNER_PREFIX.$claims->sid, $payload->ownerKey)) {
            throw new InvalidContextTokenException('The form context token does not match the provided embed session.');
        }

        $form = $container->make($payload->formClass);
        if (
            ! $form instanceof AbstractForm
            || ! $policy->isFormEmbeddable($form)
            || ! $policy->allows($form, $claims->origin, $expectedTenantId)
        ) {
            throw new InvalidContextTokenException('Embed origin or form policy is no longer permitted.');
        }

        if ($request->headers->has('Origin')) {
            $rawOrigin = $request->headers->get('Origin');
            $normalizedOrigin = is_string($rawOrigin)
                ? OriginValidator::normalizeExactOrigin(trim($rawOrigin), $allowHttp)
                : null;
            $sameOrigin = strtolower($request->getSchemeAndHttpHost());
            $normalizedSameOrigin = OriginValidator::normalizeExactOrigin($sameOrigin, $allowHttp) ?? $sameOrigin;

            if (
                $normalizedOrigin === null
                || (! hash_equals($claims->origin, $normalizedOrigin) && ! hash_equals($normalizedSameOrigin, $normalizedOrigin))
            ) {
                throw new InvalidContextTokenException('The request origin does not match the embed session.');
            }
        }
    }

    private static function guestLinkCacheKey(string $formKey, string $linkId, int|string|null $tenantId): string
    {
        $normalizedTenant = TenantContext::normalize($tenantId) ?? '';

        return 'form_builder:guest_link_consumed:'.hash('sha256', $normalizedTenant.'|'.$formKey.'|'.$linkId);
    }

    private static function resolveAppKey(): string
    {
        $appKey = config('app.key');
        $signingKey = is_string($appKey) ? $appKey : '';
        if ($signingKey === '') {
            throw new InvalidContextTokenException('Application key is required for guest form context tokens.');
        }

        return $signingKey;
    }
}

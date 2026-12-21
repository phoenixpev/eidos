<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

final class ContextSigner
{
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
    ): ContextTokenPayload {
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

        $payload = ContextTokenPayload::fromArray($decoded);

        // 3. Expiration check.
        if ($payload->expiresAt < Carbon::now()->getTimestamp()) {
            throw new InvalidContextTokenException('The form context token has expired.');
        }

        // 4. Form key binding.
        if (! hash_equals($expectedFormKey, $payload->formId)) {
            throw new InvalidContextTokenException('The form context token does not match this form.');
        }

        // 5. Owner key binding.
        if (! hash_equals($payload->ownerKey, self::resolveOwnerKey($request))) {
            throw new InvalidContextTokenException('The form context token does not match the current user or session.');
        }

        // 6. Form class integrity.
        if (! class_exists($payload->formClass) || ! is_subclass_of($payload->formClass, AbstractForm::class)) {
            throw new InvalidContextTokenException('The form context token references an invalid form class.');
        }

        // 7. Purpose check.
        $allowedPurposes = $allowSchemaLoad ? ['schema_load', 'form'] : ['form'];
        if (! in_array($payload->purpose, $allowedPurposes, true)) {
            throw new InvalidContextTokenException('The form context token purpose is not valid for this endpoint.');
        }

        // 8. Tenant binding (constant-time match against active tenant context).
        if ($expectedTenantId !== null || $payload->tenantId !== null) {
            if (
                $expectedTenantId === null
                || $payload->tenantId === null
                || ! hash_equals((string) $expectedTenantId, (string) $payload->tenantId)
            ) {
                throw new InvalidContextTokenException('The form context token does not match the current tenant.');
            }
        }

        return $payload;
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

        $appKey = config('app.key');
        $signingKey = is_string($appKey) ? $appKey : '';
        if ($signingKey === '') {
            throw new InvalidContextTokenException('Application key is required for guest form context tokens.');
        }

        return 'guest:'.hash_hmac('sha256', $sessionId, $signingKey);
    }
}

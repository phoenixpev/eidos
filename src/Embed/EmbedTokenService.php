<?php

declare(strict_types=1);

namespace Eidos\Forms\Embed;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;

/**
 * Stateless authenticated-encryption tokens for cookieless embeds.
 *
 * Uses strict purpose discriminators so `embed_token` and `embed_session` are never interchangeable.
 */
final class EmbedTokenService
{
    private const string PURPOSE_EMBED_TOKEN = 'embed_token';

    private const string PURPOSE_EMBED_SESSION = 'embed_session';

    private const int MAX_TOKEN_LENGTH = 8_192;

    public function mintEmbedToken(
        string $formKey,
        string $origin,
        ?Authenticatable $user = null,
        int|string|null $tenantId = null,
        int $ttlMinutes = 10,
        bool $allowHttp = false,
    ): string {
        $normalizedOrigin = OriginValidator::normalizeExactOrigin($origin, $allowHttp);
        if ($normalizedOrigin === null) {
            throw new InvalidArgumentException('Embed token origin must be a valid exact HTTP(S) origin.');
        }

        $now = Carbon::now()->getTimestamp();
        $ttl = max(1, min(60, $ttlMinutes));

        $userType = $user instanceof Model
            ? $user->getMorphClass()
            : ($user !== null ? $user::class : null);
        $rawUserId = $user instanceof Model
            ? $user->getKey()
            : $user?->getAuthIdentifier();
        $userId = is_int($rawUserId) || is_string($rawUserId) ? (string) $rawUserId : null;

        return $this->encrypt([
            'v' => 1,
            'purpose' => self::PURPOSE_EMBED_TOKEN,
            'formKey' => $formKey,
            'origin' => $normalizedOrigin,
            'tenantId' => $tenantId !== null ? (string) $tenantId : null,
            'userType' => $userType,
            'userId' => $userId,
            'iat' => $now,
            'exp' => $now + ($ttl * 60),
        ]);
    }

    public function verifyEmbedToken(
        string $token,
        string $expectedFormKey,
        string $expectedOrigin,
        int|string|null $expectedTenantId = null,
        bool $allowHttp = false,
    ): ?EmbedTokenClaims {
        $normalizedOrigin = OriginValidator::normalizeExactOrigin($expectedOrigin, $allowHttp);
        if ($normalizedOrigin === null) {
            return null;
        }

        $data = $this->decrypt($token, self::PURPOSE_EMBED_TOKEN);
        if ($data === null) {
            return null;
        }

        if (! $this->matchesBindings($data, $expectedFormKey, $normalizedOrigin, $expectedTenantId)) {
            return null;
        }

        return new EmbedTokenClaims(
            formKey: $expectedFormKey,
            origin: $normalizedOrigin,
            tenantId: $expectedTenantId,
            userType: isset($data['userType']) && is_string($data['userType']) ? $data['userType'] : null,
            userId: isset($data['userId']) && is_string($data['userId']) ? $data['userId'] : null,
            issuedAt: (int) $data['iat'],
            expiresAt: (int) $data['exp'],
        );
    }

    /**
     * @return array{token: string, sid: string, expiresAt: int}
     */
    public function mintSession(
        string $formKey,
        string $origin,
        int|string|null $tenantId = null,
        ?string $userType = null,
        ?string $userId = null,
        int $ttlMinutes = 120,
        bool $allowHttp = false,
    ): array {
        $normalizedOrigin = OriginValidator::normalizeExactOrigin($origin, $allowHttp);
        if ($normalizedOrigin === null) {
            throw new InvalidArgumentException('Embed session origin must be a valid exact HTTP(S) origin.');
        }

        $now = Carbon::now()->getTimestamp();
        $ttl = max(1, min(1440, $ttlMinutes));
        $expiresAt = $now + ($ttl * 60);
        $sid = (string) Str::ulid();

        $token = $this->encrypt([
            'v' => 1,
            'purpose' => self::PURPOSE_EMBED_SESSION,
            'sid' => $sid,
            'formKey' => $formKey,
            'origin' => $normalizedOrigin,
            'tenantId' => $tenantId !== null ? (string) $tenantId : null,
            'userType' => $userType,
            'userId' => $userId,
            'iat' => $now,
            'exp' => $expiresAt,
        ]);

        return [
            'token' => $token,
            'sid' => $sid,
            'expiresAt' => $expiresAt,
        ];
    }

    public function verifySession(
        string $token,
        string $expectedFormKey,
        ?string $expectedOrigin = null,
        int|string|null $expectedTenantId = null,
        bool $allowHttp = false,
    ): ?EmbedSessionClaims {
        $normalizedExpectedOrigin = null;
        if ($expectedOrigin !== null) {
            $normalizedExpectedOrigin = OriginValidator::normalizeExactOrigin($expectedOrigin, $allowHttp);
            if ($normalizedExpectedOrigin === null) {
                return null;
            }
        }

        $data = $this->decrypt($token, self::PURPOSE_EMBED_SESSION);
        if ($data === null) {
            return null;
        }

        $sid = $data['sid'] ?? null;
        $tokenOrigin = $data['origin'] ?? null;
        if (! is_string($sid) || $sid === '' || ! is_string($tokenOrigin) || $tokenOrigin === '') {
            return null;
        }

        if (! $this->matchesBindings($data, $expectedFormKey, $normalizedExpectedOrigin ?? $tokenOrigin, $expectedTenantId)) {
            return null;
        }

        return new EmbedSessionClaims(
            sid: $sid,
            formKey: $expectedFormKey,
            origin: $tokenOrigin,
            tenantId: $expectedTenantId,
            userType: isset($data['userType']) && is_string($data['userType']) ? $data['userType'] : null,
            userId: isset($data['userId']) && is_string($data['userId']) ? $data['userId'] : null,
            issuedAt: (int) $data['iat'],
            expiresAt: (int) $data['exp'],
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function encrypt(array $payload): string
    {
        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Unable to encode embed token payload.', previous: $exception);
        }

        return Crypt::encryptString($json);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decrypt(string $token, string $expectedPurpose): ?array
    {
        $trimmed = trim($token);
        if ($trimmed === '' || strlen($trimmed) > self::MAX_TOKEN_LENGTH) {
            return null;
        }

        try {
            $json = Crypt::decryptString($trimmed);
            $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        if (($decoded['v'] ?? null) !== 1) {
            return null;
        }

        $purpose = $decoded['purpose'] ?? null;
        if (! is_string($purpose) || ! hash_equals($expectedPurpose, $purpose)) {
            return null;
        }

        $iat = $decoded['iat'] ?? null;
        $exp = $decoded['exp'] ?? null;
        if (! is_int($iat) || ! is_int($exp)) {
            return null;
        }

        if ($exp < Carbon::now()->getTimestamp()) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function matchesBindings(
        array $data,
        string $expectedFormKey,
        string $expectedOrigin,
        int|string|null $expectedTenantId,
    ): bool {
        $formKey = $data['formKey'] ?? null;
        if (! is_string($formKey) || ! hash_equals($expectedFormKey, $formKey)) {
            return false;
        }

        $origin = $data['origin'] ?? null;
        if (! is_string($origin) || ! hash_equals($expectedOrigin, $origin)) {
            return false;
        }

        $expectedTenant = $expectedTenantId !== null && (string) $expectedTenantId !== '' ? (string) $expectedTenantId : null;
        $tokenTenant = isset($data['tenantId']) && is_string($data['tenantId']) && $data['tenantId'] !== '' ? $data['tenantId'] : null;

        if ($expectedTenant === null && $tokenTenant === null) {
            return true;
        }

        return $expectedTenant !== null && $tokenTenant !== null && hash_equals($expectedTenant, $tokenTenant);
    }
}

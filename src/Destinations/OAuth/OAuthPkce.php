<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\OAuth;

use InvalidArgumentException;
use SensitiveParameter;

final class OAuthPkce
{
    public const string METHOD_S256 = 'S256';

    private const int MIN_VERIFIER_LENGTH = 43;

    private const int MAX_VERIFIER_LENGTH = 128;

    private const string VERIFIER_PATTERN = '/^[A-Za-z0-9\-._~]{43,128}\z/';

    /**
     * Generate a cryptographically random RFC 7636 PKCE code verifier (43–128 chars).
     */
    public static function generateVerifier(int $bytes = 64): string
    {
        if ($bytes < 32 || $bytes > 96) {
            throw new InvalidArgumentException('PKCE verifier entropy must be between 32 and 96 bytes.');
        }

        return self::base64UrlEncode(random_bytes($bytes));
    }

    /**
     * Derive the S256 PKCE code challenge from a raw code verifier.
     */
    public static function challengeS256(#[SensitiveParameter] string $verifier): string
    {
        if (! self::isValidVerifier($verifier)) {
            throw new InvalidArgumentException('PKCE code verifier does not satisfy RFC 7636 format requirements.');
        }

        return self::base64UrlEncode(hash('sha256', $verifier, true));
    }

    /**
     * Verify a raw code verifier against a previously issued S256 challenge in constant time.
     */
    public static function verifyS256(#[SensitiveParameter] string $verifier, string $challenge): bool
    {
        if (! self::isValidVerifier($verifier) || $challenge === '') {
            return false;
        }

        return hash_equals(self::challengeS256($verifier), $challenge);
    }

    public static function isValidVerifier(#[SensitiveParameter] string $verifier): bool
    {
        $length = strlen($verifier);

        return $length >= self::MIN_VERIFIER_LENGTH
            && $length <= self::MAX_VERIFIER_LENGTH
            && preg_match(self::VERIFIER_PATTERN, $verifier) === 1;
    }

    private static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}

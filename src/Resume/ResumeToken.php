<?php

declare(strict_types=1);

namespace Eidos\Forms\Resume;

/**
 * Selector/verifier opaque bearer token for guest save-and-resume magic links.
 *
 * Format: `{selector}.{verifier}` where selector is 16 random bytes (22 base64url chars)
 * and verifier is 32 random bytes (43 base64url chars). Only the SHA-256 verifier hash
 * is ever persisted.
 */
final readonly class ResumeToken
{
    public const SELECTOR_BYTES = 16;

    public const VERIFIER_BYTES = 32;

    public const SELECTOR_LENGTH = 22;

    public const VERIFIER_LENGTH = 43;

    private const TOKEN_PATTERN = '/\A([A-Za-z0-9_-]{22})\.([A-Za-z0-9_-]{43})\z/';

    public function __construct(
        public string $selector,
        public string $verifier,
        public string $verifierHash,
    ) {}

    public static function generate(): self
    {
        $selector = self::base64UrlEncode(random_bytes(self::SELECTOR_BYTES));
        $verifier = self::base64UrlEncode(random_bytes(self::VERIFIER_BYTES));

        return new self(
            selector: $selector,
            verifier: $verifier,
            verifierHash: self::hashVerifier($verifier),
        );
    }

    public function raw(): string
    {
        return $this->selector.'.'.$this->verifier;
    }

    /**
     * @return array{selector: string, verifier: string}|null
     */
    public static function parse(string $rawToken): ?array
    {
        if (preg_match(self::TOKEN_PATTERN, $rawToken, $matches) !== 1) {
            return null;
        }

        return [
            'selector' => $matches[1],
            'verifier' => $matches[2],
        ];
    }

    public static function hashVerifier(string $verifier): string
    {
        return hash('sha256', $verifier);
    }

    public static function verify(?string $storedHash, string $verifier): bool
    {
        if ($storedHash === null || strlen($storedHash) !== 64 || strlen($verifier) !== self::VERIFIER_LENGTH) {
            return false;
        }

        return hash_equals(strtolower($storedHash), self::hashVerifier($verifier));
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'selector' => '[REDACTED]',
            'verifier' => '[REDACTED]',
            'verifierHash' => '[REDACTED]',
        ];
    }

    private static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}

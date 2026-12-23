<?php

declare(strict_types=1);

namespace Eidos\Forms\Webhooks;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final class WebhookSignature
{
    public const HEADER = 'X-Form-Builder-Signature';

    public const TIMESTAMP_HEADER = 'X-Form-Builder-Timestamp';

    public const SCHEME = 'v1';

    /**
     * Build the `X-Form-Builder-Signature` header value (`v1=<hex>`), emitting dual signatures
     * during an active secret rotation overlap window.
     */
    public static function sign(
        string $payload,
        int $timestamp,
        string $secret,
        ?string $previousSecret = null,
        ?CarbonImmutable $previousExpiresAt = null,
        ?CarbonImmutable $now = null,
    ): string {
        if ($secret === '') {
            throw new InvalidArgumentException('Webhook signing secret cannot be empty.');
        }

        $entries = [self::computeEntry($payload, $timestamp, $secret)];

        $currentTime = $now ?? CarbonImmutable::now('UTC');
        if (
            $previousSecret !== null
            && $previousSecret !== ''
            && $previousExpiresAt !== null
            && $currentTime->lessThan($previousExpiresAt)
        ) {
            $entries[] = self::computeEntry($payload, $timestamp, $previousSecret);
        }

        return implode(',', $entries);
    }

    /**
     * Verify an incoming `X-Form-Builder-Signature` header against one or more secrets.
     *
     * Fails closed when no valid non-empty string secrets remain, when the timestamp is
     * missing/non-digit/outside tolerance, or when no `v1=` signature matches in constant time.
     *
     * @param  array<array-key, mixed>  $secrets
     */
    public static function verify(
        string $payload,
        ?string $header,
        string|int|null $timestamp,
        array $secrets,
        int $toleranceSeconds = 300,
        ?int $now = null,
    ): bool {
        if ($header === null || trim($header) === '' || $timestamp === null || $toleranceSeconds < 0) {
            return false;
        }

        $ts = self::parseTimestamp($timestamp);
        if ($ts === null) {
            return false;
        }

        $currentTime = $now ?? time();
        if (abs($currentTime - $ts) > $toleranceSeconds) {
            return false;
        }

        $validSecrets = [];
        foreach ($secrets as $secret) {
            if (is_string($secret) && $secret !== '') {
                $validSecrets[] = $secret;
            }
        }

        if ($validSecrets === []) {
            return false;
        }

        $candidates = [];
        foreach (explode(',', $header) as $rawEntry) {
            $entry = trim($rawEntry);
            if (! str_starts_with($entry, self::SCHEME.'=')) {
                continue;
            }

            $hex = substr($entry, strlen(self::SCHEME) + 1);
            if (strlen($hex) === 64 && ctype_xdigit($hex)) {
                $candidates[] = strtolower($hex);
            }
        }

        if ($candidates === []) {
            return false;
        }

        $signedPayload = "{$ts}.{$payload}";
        $matched = false;

        foreach ($validSecrets as $secret) {
            $expected = hash_hmac('sha256', $signedPayload, $secret);
            foreach ($candidates as $candidate) {
                if (hash_equals($expected, $candidate)) {
                    $matched = true;
                }
            }
        }

        return $matched;
    }

    private static function computeEntry(string $payload, int $timestamp, string $secret): string
    {
        return self::SCHEME.'='.hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);
    }

    private static function parseTimestamp(string|int $timestamp): ?int
    {
        if (is_int($timestamp)) {
            return $timestamp >= 0 ? $timestamp : null;
        }

        if ($timestamp === '' || ! ctype_digit($timestamp)) {
            return null;
        }

        $parsed = filter_var($timestamp, FILTER_VALIDATE_INT);
        if ($parsed === false || $parsed < 0) {
            return null;
        }

        return $parsed;
    }
}

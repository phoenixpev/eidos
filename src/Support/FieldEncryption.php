<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Illuminate\Support\Facades\Crypt;

final class FieldEncryption
{
    public const MARKER_KEY = '__fb_enc';

    public static function isEncrypted(mixed $value): bool
    {
        return is_array($value)
            && count($value) === 1
            && array_key_exists(self::MARKER_KEY, $value)
            && is_string($value[self::MARKER_KEY]);
    }

    /**
     * @return array{__fb_enc: string}
     */
    public static function encryptValue(mixed $value): array
    {
        if (self::isEncrypted($value)) {
            /** @var array{__fb_enc: string} $value */
            return $value;
        }

        return [
            self::MARKER_KEY => Crypt::encryptString(json_encode($value, JSON_THROW_ON_ERROR)),
        ];
    }

    public static function decryptValue(mixed $value): mixed
    {
        if (! self::isEncrypted($value)) {
            return $value;
        }

        /** @var array{__fb_enc: string} $value */
        $plaintext = Crypt::decryptString($value[self::MARKER_KEY]);

        return json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Encrypt values at exact or wildcard dot paths (e.g. "ssn", "items.*.api_key").
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $encryptedPaths
     * @return array<string, mixed>
     */
    public static function encryptPayload(array $payload, array $encryptedPaths): array
    {
        if ($encryptedPaths === []) {
            return $payload;
        }

        return PathResolver::transformAtPaths(
            $payload,
            $encryptedPaths,
            static fn (mixed $value): mixed => ($value === null || self::isEncrypted($value))
                ? $value
                : self::encryptValue($value),
        );
    }

    /**
     * Recursively decrypt any wrapped {"__fb_enc": "..."} values inside a payload.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function decryptPayload(array $payload): array
    {
        /** @var array<string, mixed> $decrypted */
        $decrypted = self::decryptArray($payload);

        return $decrypted;
    }

    /**
     * @param  array<int|string, mixed>  $data
     * @return array<int|string, mixed>
     */
    private static function decryptArray(array $data): array
    {
        foreach ($data as $key => $value) {
            if (self::isEncrypted($value)) {
                $data[$key] = self::decryptValue($value);
            } elseif (is_array($value)) {
                $data[$key] = self::decryptArray($value);
            }
        }

        return $data;
    }
}

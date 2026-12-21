<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use JsonException;

final class FieldEncryption
{
    public const MARKER_KEY = '__fb_enc';

    private const CONTEXT_KEY = '__fb_ctx';

    private const VALUE_KEY = '__fb_val';

    public static function scopeContext(string $scopeHash): string
    {
        return 'field_enc:'.$scopeHash;
    }

    public static function isEncrypted(mixed $value): bool
    {
        return is_array($value)
            && count($value) === 1
            && array_key_exists(self::MARKER_KEY, $value)
            && is_string($value[self::MARKER_KEY]);
    }

    public static function containsMarker(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }

        if (self::isEncrypted($value)) {
            return true;
        }

        foreach ($value as $item) {
            if (self::containsMarker($item)) {
                return true;
            }
        }

        return false;
    }

    public static function stripMarkers(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $wasList = array_is_list($value);

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $cleaned = self::stripMarkers($item);
                if ($cleaned === null) {
                    unset($value[$key]);
                } else {
                    $value[$key] = $cleaned;
                }
            }
        }

        if (self::isEncrypted($value)) {
            return null;
        }

        unset($value[self::MARKER_KEY]);

        return $wasList ? array_values($value) : $value;
    }

    /**
     * @return array{__fb_enc: string}
     */
    public static function encryptValue(mixed $value, ?string $context = null): array
    {
        $envelope = $context !== null
            ? [
                self::CONTEXT_KEY => $context,
                self::VALUE_KEY => $value,
            ]
            : $value;

        return [
            self::MARKER_KEY => Crypt::encryptString(json_encode($envelope, JSON_THROW_ON_ERROR)),
        ];
    }

    public static function decryptValue(mixed $value, ?string $context = null): mixed
    {
        if (! self::isEncrypted($value)) {
            return $value;
        }

        /** @var array{__fb_enc: string} $value */
        try {
            $plaintext = Crypt::decryptString($value[self::MARKER_KEY]);
            $decoded = json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException $exception) {
            self::logDecryptFailure($exception);

            return null;
        }

        $isContextEnvelope = is_array($decoded)
            && count($decoded) === 2
            && array_key_exists(self::CONTEXT_KEY, $decoded)
            && array_key_exists(self::VALUE_KEY, $decoded)
            && is_string($decoded[self::CONTEXT_KEY]);

        if ($context !== null) {
            if (! $isContextEnvelope || ! hash_equals($context, $decoded[self::CONTEXT_KEY])) {
                return null;
            }

            return $decoded[self::VALUE_KEY];
        }

        if ($isContextEnvelope) {
            return null;
        }

        return $decoded;
    }

    /**
     * Encrypt values at exact or wildcard dot paths (e.g. "ssn", "items.*.api_key").
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $encryptedPaths
     * @return array<string, mixed>
     */
    public static function encryptPayload(
        array $payload,
        array $encryptedPaths,
        ?string $context = null,
        bool $skipEncrypted = false,
    ): array {
        if ($encryptedPaths === []) {
            return $payload;
        }

        return PathResolver::transformAtPaths(
            $payload,
            $encryptedPaths,
            static fn (mixed $value): mixed => ($value === null || ($skipEncrypted && self::isEncrypted($value)))
                ? $value
                : self::encryptValue($value, $context),
        );
    }

    /**
     * Decrypt wrapped {"__fb_enc": "..."} values strictly at declared encrypted dot paths.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $encryptedPaths
     * @return array<string, mixed>
     */
    public static function decryptPayload(array $payload, array $encryptedPaths = [], ?string $context = null): array
    {
        if ($encryptedPaths === []) {
            return $payload;
        }

        return PathResolver::transformAtPaths(
            $payload,
            $encryptedPaths,
            static fn (mixed $value): mixed => self::isEncrypted($value)
                ? self::decryptValue($value, $context)
                : $value,
        );
    }

    public static function hasNativeEncryptedCast(Model $model, string $attribute): bool
    {
        if (method_exists($model, 'hasEncryptedCast') && $model->hasEncryptedCast($attribute)) {
            return true;
        }

        $casts = $model->getCasts();
        $cast = $casts[$attribute] ?? null;

        if (! is_string($cast) || trim($cast) === '') {
            return false;
        }

        $base = trim(explode(':', trim($cast), 2)[0]);
        if (strtolower($base) === 'encrypted') {
            return true;
        }

        return str_starts_with(class_basename($base), 'AsEncrypted');
    }

    private static function logDecryptFailure(DecryptException|JsonException $exception): void
    {
        try {
            if (IlluminateContainer::getInstance()->bound('log')) {
                Log::warning('Failed to decrypt stored form field value.', [
                    'exception' => $exception::class,
                ]);
            }
        } catch (\Throwable) {
            // Logging failure must never break draft hydration.
        }
    }
}

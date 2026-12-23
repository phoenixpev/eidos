<?php

declare(strict_types=1);

namespace Eidos\Forms\Observability;

use Eidos\Forms\Support\KeyDerivation;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

final class SpanAttributeSanitizer
{
    /** @var list<string> */
    private const DENIED_ATTRIBUTE_SUBSTRINGS = [
        'email',
        'password',
        'secret',
        'token',
        'authorization',
        'cookie',
        'phone',
        'search',
        'query',
        'value',
        'payload',
        'body',
        'ssn',
        'card',
        'address',
        'ip',
        'bearer',
        'credential',
        'signature',
    ];

    /**
     * Normalize repeater/array numeric path segments (e.g. "items.0.name" -> "items.*.name").
     */
    public static function normalizeFieldPath(string $path): string
    {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]/', '', trim($path));
        if (! is_string($cleaned) || $cleaned === '') {
            return '';
        }

        $normalized = preg_replace('/\.\d+(?=\.|\z)/', '.*', $cleaned);
        $result = is_string($normalized) ? $normalized : $cleaned;

        return strlen($result) > 180 ? substr($result, 0, 180) : $result;
    }

    /**
     * Filter and normalize span attributes so no field values, search terms, emails,
     * or raw tenant IDs escape into telemetry exporters.
     *
     * @param  array<string, scalar>  $attributes
     * @return array<string, scalar>
     */
    public static function sanitize(array $attributes, ?ConfigRepository $config = null): array
    {
        $includeTenant = $config?->get('form-builder.observability.otel.include_tenant', false) === true;
        $hashTenant = $config?->get('form-builder.observability.otel.hash_tenant', true) !== false;
        $rawAppKey = $config?->get('app.key', '');
        $appKey = is_string($rawAppKey) ? $rawAppKey : '';

        /** @var array<string, scalar> $sanitized */
        $sanitized = [];

        foreach ($attributes as $key => $value) {
            $normalizedKey = trim($key);
            if ($normalizedKey === '') {
                continue;
            }

            if ($normalizedKey === 'tenant_id' || $normalizedKey === 'form_builder.tenant_id') {
                if (! $includeTenant) {
                    continue;
                }

                $stringValue = (string) $value;
                if ($stringValue === '') {
                    continue;
                }

                if ($hashTenant) {
                    if ($appKey === '') {
                        continue;
                    }
                    $derivedKey = KeyDerivation::deriveKey('fb-otel-tenant-v1', $appKey);
                    $sanitized[$normalizedKey] = hash_hmac('sha256', $stringValue, $derivedKey);
                } else {
                    $sanitized[$normalizedKey] = $stringValue;
                }

                continue;
            }

            if (self::isDeniedKey($normalizedKey)) {
                continue;
            }

            if (is_string($value)) {
                if ($normalizedKey === 'form_builder.field' || $normalizedKey === 'field') {
                    $sanitized[$normalizedKey] = self::normalizeFieldPath($value);
                } else {
                    $sanitized[$normalizedKey] = self::truncateScalarString($value);
                }

                continue;
            }

            $sanitized[$normalizedKey] = $value;
        }

        return $sanitized;
    }

    private static function isDeniedKey(string $key): bool
    {
        $lower = strtolower($key);

        foreach (self::DENIED_ATTRIBUTE_SUBSTRINGS as $fragment) {
            if (str_contains($lower, $fragment)) {
                return true;
            }
        }

        return false;
    }

    private static function truncateScalarString(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]/', '', $value);
        $safe = is_string($cleaned) ? $cleaned : $value;

        return strlen($safe) > 256 ? substr($safe, 0, 256) : $safe;
    }
}

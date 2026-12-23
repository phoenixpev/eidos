<?php

declare(strict_types=1);

namespace Eidos\Forms\Embed;

/**
 * Strict origin parser, pattern validator, and single-label wildcard matcher.
 */
final class OriginValidator
{
    /**
     * Validate and canonicalize an exact HTTP(S) origin (never accepts wildcards, CRLF, `;`, userinfo, or paths).
     */
    public static function normalizeExactOrigin(string $origin, bool $allowHttp = false): ?string
    {
        if ($origin === '' || strlen($origin) > 512) {
            return null;
        }

        if (preg_match('/[\x00-\x20\x7F;,*"\'<>\\\\]/', $origin) === 1) {
            return null;
        }

        $parts = parse_url($origin);
        if (! is_array($parts)) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['path']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
        if ($scheme !== 'https' && ! ($allowHttp && $scheme === 'http')) {
            return null;
        }

        $host = isset($parts['host']) ? strtolower($parts['host']) : '';
        if ($host === '' || ! self::isValidHost($host)) {
            return null;
        }

        $port = $parts['port'] ?? null;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }

        return self::formatOrigin($scheme, $host, $port);
    }

    /**
     * Validate an allowlist entry: exact origin OR single-label subdomain wildcard (`https://*.example.com`).
     * Bare `*` and multi-wildcard patterns are always rejected.
     */
    public static function normalizePattern(string $pattern, bool $allowHttp = false): ?string
    {
        if ($pattern === '' || strlen($pattern) > 512) {
            return null;
        }

        if (preg_match('/[\x00-\x20\x7F;,"\'<>\\\\]/', $pattern) === 1) {
            return null;
        }

        if (! str_contains($pattern, '*')) {
            return self::normalizeExactOrigin($pattern, $allowHttp);
        }

        if (substr_count($pattern, '*') !== 1) {
            return null;
        }

        if (preg_match('/\A(https?):\/\/\*\.([A-Za-z0-9.-]+)(?::(\d{1,5}))?\z/i', $pattern, $matches) !== 1) {
            return null;
        }

        $scheme = strtolower($matches[1]);
        if ($scheme !== 'https' && ! ($allowHttp && $scheme === 'http')) {
            return null;
        }

        $suffixHost = strtolower($matches[2]);
        if (! str_contains($suffixHost, '.') || ! self::isValidHost($suffixHost)) {
            return null;
        }

        $port = isset($matches[3]) && $matches[3] !== '' ? (int) $matches[3] : null;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }

        $isDefaultPort = $port === null || ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);

        return $isDefaultPort
            ? "{$scheme}://*.{$suffixHost}"
            : "{$scheme}://*.{$suffixHost}:{$port}";
    }

    /**
     * Check whether an exact candidate origin matches any validated pattern (single-label wildcard semantics).
     *
     * @param  list<string>  $patterns
     */
    public static function isAllowed(string $origin, array $patterns, bool $allowHttp = false): bool
    {
        $normalized = self::normalizeExactOrigin($origin, $allowHttp);
        if ($normalized === null) {
            return false;
        }

        $candidateParts = parse_url($normalized);
        if (! is_array($candidateParts) || ! isset($candidateParts['scheme'], $candidateParts['host'])) {
            return false;
        }

        $candidateScheme = strtolower($candidateParts['scheme']);
        $candidateHost = strtolower($candidateParts['host']);
        $candidatePort = $candidateParts['port'] ?? ($candidateScheme === 'https' ? 443 : 80);

        foreach ($patterns as $rawPattern) {
            $pattern = self::normalizePattern($rawPattern, $allowHttp);
            if ($pattern === null) {
                continue;
            }

            if (! str_contains($pattern, '*')) {
                if (hash_equals($pattern, $normalized)) {
                    return true;
                }

                continue;
            }

            if (preg_match('/\A(https?):\/\/\*\.([a-z0-9.-]+)(?::(\d{1,5}))?\z/', $pattern, $matches) !== 1) {
                continue;
            }

            $patternScheme = $matches[1];
            $suffix = $matches[2];
            $patternPort = isset($matches[3]) && $matches[3] !== ''
                ? (int) $matches[3]
                : ($patternScheme === 'https' ? 443 : 80);

            if ($candidateScheme !== $patternScheme || $candidatePort !== $patternPort) {
                continue;
            }

            // Strictly single-label wildcard: `https://*.partner.example` matches `app.partner.example`,
            // NOT `a.b.partner.example` and NOT `partner.example`.
            $suffixWithDot = '.'.$suffix;
            if (! str_ends_with($candidateHost, $suffixWithDot)) {
                continue;
            }

            $prefix = substr($candidateHost, 0, -strlen($suffixWithDot));
            if ($prefix !== '' && ! str_contains($prefix, '.') && self::isValidLabel($prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ensure redirect message targets use http(s) only and stay within allowed or host origins.
     *
     * @param  list<string>  $allowedPatterns
     */
    public static function isSafeRedirectUrl(
        string $url,
        string $hostOrigin,
        array $allowedPatterns = [],
        bool $allowHttp = false,
    ): bool {
        $trimmed = trim($url);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            return false;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
        if ($scheme !== 'https' && ! ($allowHttp && $scheme === 'http')) {
            return false;
        }

        $host = isset($parts['host']) ? strtolower($parts['host']) : '';
        if ($host === '' || ! self::isValidHost($host)) {
            return false;
        }

        $targetOrigin = self::formatOrigin($scheme, $host, $parts['port'] ?? null);

        return self::isAllowed($targetOrigin, [$hostOrigin, ...$allowedPatterns], $allowHttp);
    }

    private static function formatOrigin(string $scheme, string $host, ?int $port): string
    {
        $isDefaultPort = $port === null || ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);

        return $isDefaultPort ? "{$scheme}://{$host}" : "{$scheme}://{$host}:{$port}";
    }

    private static function isValidHost(string $host): bool
    {
        if (str_contains($host, '..') || str_starts_with($host, '.') || str_ends_with($host, '.')) {
            return false;
        }

        // IPv4 literal check or DNS label check.
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return true;
        }

        $labels = explode('.', $host);
        foreach ($labels as $label) {
            if (! self::isValidLabel($label)) {
                return false;
            }
        }

        return true;
    }

    private static function isValidLabel(string $label): bool
    {
        return strlen($label) >= 1
            && strlen($label) <= 63
            && preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\z/', $label) === 1;
    }
}

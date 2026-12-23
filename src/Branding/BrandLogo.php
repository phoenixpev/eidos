<?php

declare(strict_types=1);

namespace Eidos\Forms\Branding;

use InvalidArgumentException;

/**
 * Validated runtime branding logo descriptor rendered strictly via `<img>` (never inline `<svg>`).
 */
final readonly class BrandLogo
{
    public const int MAX_SVG_DATA_URI_BYTES = 65_536;

    public const int MAX_PNG_DATA_URI_BYTES = 262_144;

    public const int DEFAULT_MAX_HEIGHT = 80;

    /**
     * @param  list<string>  $allowedHosts
     */
    private function __construct(
        public string $url,
        public string $alt,
        public int $height,
        public array $allowedHosts = [],
    ) {}

    /**
     * @param  list<string>  $allowedHosts
     */
    public static function make(
        string $url,
        string $alt,
        int $height = 40,
        array $allowedHosts = [],
        int $maxHeight = self::DEFAULT_MAX_HEIGHT,
    ): self {
        $validatedUrl = self::validateUrl($url, $allowedHosts);
        $cleanAlt = trim(preg_replace('/[\r\n\0]+/', ' ', $alt) ?? '');
        if ($cleanAlt === '') {
            throw new InvalidArgumentException('Brand logo alt text is required.');
        }

        $effectiveMaxHeight = max(1, $maxHeight);
        $clampedHeight = max(1, min($effectiveMaxHeight, $height));

        return new self(
            url: $validatedUrl,
            alt: $cleanAlt,
            height: $clampedHeight,
            allowedHosts: array_values($allowedHosts),
        );
    }

    /**
     * @param  list<string>  $allowedHosts
     */
    public static function validateUrl(string $url, array $allowedHosts = []): string
    {
        $trimmed = trim($url);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F"\'<>]/', $trimmed) === 1) {
            throw new InvalidArgumentException('Brand logo URL is empty or contains invalid characters.');
        }

        if (str_starts_with(strtolower($trimmed), 'data:')) {
            return self::validateDataUri($trimmed);
        }

        // Same-origin relative path (never protocol-relative `//`).
        if (str_starts_with($trimmed, '/') && ! str_starts_with($trimmed, '//')) {
            return $trimmed;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            throw new InvalidArgumentException('Brand logo URL is malformed.');
        }

        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
        if ($scheme !== 'https') {
            throw new InvalidArgumentException('Brand logo URL must use https:, a same-origin path, or an allowlisted image data URI.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Brand logo URL must not contain userinfo.');
        }

        $host = isset($parts['host']) ? strtolower($parts['host']) : '';
        if ($host === '') {
            throw new InvalidArgumentException('Brand logo URL must contain a valid host.');
        }

        $effectiveHosts = self::normalizeAllowedHosts($allowedHosts);
        if ($effectiveHosts !== [] && ! in_array($host, $effectiveHosts, true)) {
            throw new InvalidArgumentException("Brand logo host [{$host}] is not in the allowed hosts list.");
        }

        return $trimmed;
    }

    public function isSvgDataUri(): bool
    {
        return str_starts_with(strtolower($this->url), 'data:image/svg+xml');
    }

    /**
     * @return array{url: string, alt: string, height: int, renderAs: 'img'}
     */
    public function toArray(): array
    {
        return [
            'url' => $this->url,
            'alt' => $this->alt,
            'height' => $this->height,
            'renderAs' => 'img',
        ];
    }

    private static function validateDataUri(string $uri): string
    {
        $commaPos = strpos($uri, ',');
        if ($commaPos === false) {
            throw new InvalidArgumentException('Brand logo data URI is malformed.');
        }

        $header = strtolower(substr($uri, 0, $commaPos));
        $payload = substr($uri, $commaPos + 1);

        $isPng = str_starts_with($header, 'data:image/png');
        $isSvg = str_starts_with($header, 'data:image/svg+xml');

        if (! $isPng && ! $isSvg) {
            throw new InvalidArgumentException('Only data:image/png and data:image/svg+xml data URIs are permitted for brand logos.');
        }

        $isBase64 = str_ends_with($header, ';base64');
        if ($isPng && ! $isBase64) {
            throw new InvalidArgumentException('PNG data URI logos must be base64 encoded.');
        }

        $maxBytes = $isSvg ? self::MAX_SVG_DATA_URI_BYTES : self::MAX_PNG_DATA_URI_BYTES;

        if ($isBase64) {
            // Check estimated decoded size BEFORE decoding to prevent memory exhaustion.
            $compactLength = strlen(preg_replace('/\s+/', '', $payload) ?? $payload);
            $maxEncodedLength = (int) ceil($maxBytes / 3) * 4 + 4;
            if ($compactLength > $maxEncodedLength) {
                throw new InvalidArgumentException('Brand logo data URI exceeds maximum allowed byte size.');
            }

            $decoded = base64_decode($payload, true);
            if ($decoded === false || strlen($decoded) > $maxBytes) {
                throw new InvalidArgumentException('Brand logo data URI is invalid or exceeds maximum allowed byte size.');
            }
        } else {
            if (strlen($payload) > ($maxBytes * 3)) {
                throw new InvalidArgumentException('Brand logo SVG data URI exceeds maximum allowed byte size.');
            }

            $decoded = rawurldecode($payload);
            if (strlen($decoded) > $maxBytes) {
                throw new InvalidArgumentException('Brand logo SVG data URI exceeds maximum allowed byte size.');
            }
        }

        if ($isSvg) {
            $trimmedSvg = ltrim($decoded);
            if (stripos($trimmedSvg, '<svg') === false && ! str_starts_with($trimmedSvg, '<?xml')) {
                throw new InvalidArgumentException('Brand logo SVG data URI does not contain valid SVG markup.');
            }
        } elseif (! str_starts_with($decoded, "\x89PNG\r\n\x1a\n")) {
            throw new InvalidArgumentException('Brand logo PNG data URI does not contain valid PNG signature bytes.');
        }

        return $uri;
    }

    /**
     * @param  list<string>  $allowedHosts
     * @return list<string>
     */
    private static function normalizeAllowedHosts(array $allowedHosts): array
    {
        $hosts = [];
        foreach ($allowedHosts as $entry) {
            $normalized = strtolower(trim($entry));
            if ($normalized !== '') {
                $hosts[] = $normalized;
            }
        }

        if ($hosts === [] && function_exists('config')) {
            $configured = config('form-builder.branding.logo.allowed_hosts', []);
            if (is_array($configured)) {
                foreach ($configured as $entry) {
                    if (is_string($entry) && trim($entry) !== '') {
                        $hosts[] = strtolower(trim($entry));
                    }
                }
            }
        }

        return array_values(array_unique($hosts));
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Drivers;

use Eidos\Forms\Exceptions\InvalidDestinationConfigException;
use Eidos\Forms\Support\FormErrorCode;

final class TeamsUrlValidator
{
    /** @var list<string> */
    public const DEFAULT_ALLOWED_HOSTS = [
        '*.logic.azure.com',
        '*.api.powerplatform.com',
    ];

    public const MIGRATION_DOCS_URL = 'https://devblogs.microsoft.com/microsoft365dev/retirement-of-office-365-connectors-within-microsoft-teams/';

    /**
     * Validate a Microsoft Teams Workflows webhook URL and reject retired Office 365 Connectors.
     *
     * @param  list<string>  $allowedHosts
     *
     * @throws InvalidDestinationConfigException
     */
    public function validate(
        string $url,
        array $allowedHosts = self::DEFAULT_ALLOWED_HOSTS,
        bool $allowHttp = false,
    ): string {
        if ($url === '' || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            throw new InvalidDestinationConfigException('Microsoft Teams webhook URL is malformed.');
        }

        $schemeSeparator = strpos($url, '://');
        if ($schemeSeparator === false) {
            throw new InvalidDestinationConfigException('Microsoft Teams webhook URL must include a scheme and host.');
        }

        $authorityStart = $schemeSeparator + 3;
        $authorityEnd = strcspn($url, '/?#', $authorityStart);
        $authority = substr($url, $authorityStart, $authorityEnd);

        if ($authority === '' || str_contains($authority, '@') || str_contains($authority, '\\')) {
            throw new InvalidDestinationConfigException('Microsoft Teams webhook URL must not contain userinfo credentials.');
        }

        $parts = parse_url($url);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidDestinationConfigException('Microsoft Teams webhook URL is malformed or contains credentials.');
        }

        $rawScheme = $parts['scheme'] ?? null;
        $rawHost = $parts['host'] ?? null;
        if (! is_string($rawScheme) || ! is_string($rawHost) || $rawHost === '') {
            throw new InvalidDestinationConfigException('Microsoft Teams webhook URL must include a valid scheme and host.');
        }

        $scheme = strtolower($rawScheme);
        $allowedSchemes = $allowHttp ? ['https', 'http'] : ['https'];
        if (! in_array($scheme, $allowedSchemes, true)) {
            throw new InvalidDestinationConfigException("Microsoft Teams webhook URL scheme [{$scheme}] is not allowed.");
        }

        $host = $this->normalizeHost($rawHost);
        $path = isset($parts['path']) && is_string($parts['path']) ? strtolower($parts['path']) : '/';

        if (self::isRetiredHostOrPath($host, $path)) {
            throw new InvalidDestinationConfigException(
                'Office 365 Connector webhook URLs were retired in May 2026. Migrate to Microsoft Teams Workflows: '.self::MIGRATION_DOCS_URL,
                errorCode: FormErrorCode::TeamsConnectorRetired->value,
            );
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $allowedPorts = $allowHttp ? [80, 443] : [443];
        if (! in_array($port, $allowedPorts, true)) {
            throw new InvalidDestinationConfigException("Microsoft Teams webhook URL port [{$port}] is not allowed.");
        }

        $effectiveAllowlist = $allowedHosts !== [] ? $allowedHosts : self::DEFAULT_ALLOWED_HOSTS;
        if (! $this->matchesAllowedHosts($host, $effectiveAllowlist)) {
            throw new InvalidDestinationConfigException(
                "Microsoft Teams webhook host [{$host}] is not in the allowed Workflows host list.",
            );
        }

        $suffix = substr($url, $authorityStart + $authorityEnd);
        $explicitPort = isset($parts['port']) ? ':'.$parts['port'] : '';

        return "{$scheme}://{$host}{$explicitPort}{$suffix}";
    }

    public static function isRetiredConnectorUrl(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || ! is_string($parts['host'] ?? null)) {
            return false;
        }

        $host = strtolower(rtrim($parts['host'], '.'));
        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($ascii !== false && $ascii !== '') {
                $host = strtolower($ascii);
            }
        }

        $path = isset($parts['path']) && is_string($parts['path']) ? strtolower($parts['path']) : '/';

        return self::isRetiredHostOrPath($host, $path);
    }

    private static function isRetiredHostOrPath(string $host, string $path): bool
    {
        if (
            $host === 'webhook.office.com'
            || str_ends_with($host, '.webhook.office.com')
            || $host === 'webhook.office365.com'
            || str_ends_with($host, '.webhook.office365.com')
        ) {
            return true;
        }

        $isOutlookOfficeHost = $host === 'outlook.office.com'
            || $host === 'outlook.office365.com'
            || str_ends_with($host, '.office.com')
            || str_ends_with($host, '.office365.com');

        return $isOutlookOfficeHost && ($path === '/webhook' || str_starts_with($path, '/webhook/'));
    }

    private function normalizeHost(string $rawHost): string
    {
        $host = strtolower($rawHost);
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }

        if ($host === '' || str_ends_with($host, '.') || str_contains($host, '..')) {
            throw new InvalidDestinationConfigException('Microsoft Teams webhook URL contains an invalid host.');
        }

        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($ascii === false || $ascii === '') {
                throw new InvalidDestinationConfigException('Microsoft Teams webhook URL contains an invalid IDN hostname.');
            }

            $host = strtolower($ascii);
        }

        if (preg_match('/[^\x21-\x7E]/', $host) === 1) {
            throw new InvalidDestinationConfigException('Microsoft Teams webhook URL contains invalid host characters.');
        }

        return $host;
    }

    /**
     * Exact DNS label boundary matching (rejects suffix spoofing such as `evil-logic.azure.com`).
     *
     * @param  list<string>  $allowedHosts
     */
    private function matchesAllowedHosts(string $host, array $allowedHosts): bool
    {
        foreach ($allowedHosts as $rawPattern) {
            $pattern = strtolower(trim($rawPattern));
            if (str_ends_with($pattern, '.')) {
                $pattern = substr($pattern, 0, -1);
            }

            if ($pattern === '') {
                continue;
            }

            if (str_starts_with($pattern, '*.')) {
                $base = substr($pattern, 2);
                if ($base === '' || str_contains($base, '*')) {
                    continue;
                }

                if (function_exists('idn_to_ascii')) {
                    $asciiBase = idn_to_ascii($base, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
                    if ($asciiBase === false || $asciiBase === '') {
                        continue;
                    }

                    $base = strtolower($asciiBase);
                }

                if ($host !== $base && str_ends_with($host, '.'.$base)) {
                    return true;
                }

                continue;
            }

            if (str_contains($pattern, '*')) {
                continue;
            }

            if (function_exists('idn_to_ascii')) {
                $asciiPattern = idn_to_ascii($pattern, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
                if ($asciiPattern === false || $asciiPattern === '') {
                    continue;
                }

                $pattern = strtolower($asciiPattern);
            }

            if ($host === $pattern) {
                return true;
            }
        }

        return false;
    }
}

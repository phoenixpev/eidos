<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Closure;
use Eidos\Forms\Exceptions\WebhookSecurityException;

final class WebhookUrlGuard
{
    /** @var list<string> */
    private const BLOCKED_IPV4_CIDRS = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
    ];

    /** @var list<string> */
    private const BLOCKED_IPV6_CIDRS = [
        '::/128',
        '::1/128',
        '::/96',
        '::ffff:0:0:0/96',
        '64:ff9b::/96',
        '64:ff9b:1::/48',
        '100::/64',
        '2001::/32',
        '2001:2::/48',
        '2001:10::/28',
        '2001:20::/28',
        '2001:db8::/32',
        '2002::/16',
        'fc00::/7',
        'fe80::/10',
        'fec0::/10',
        'ff00::/8',
    ];

    private const IPV4_MAPPED_IPV6_CIDR = '::ffff:0:0/96';

    /** @var list<string> */
    private const BLOCKED_LOCAL_SUFFIXES = [
        '.localhost',
        '.local',
        '.internal',
    ];

    /**
     * @param  (Closure(string): list<string>)|null  $dnsResolver
     */
    public function __construct(
        private readonly ?Closure $dnsResolver = null,
    ) {}

    /**
     * Validate a webhook destination URL against SSRF rules and return a pinned IP.
     *
     * @param  array<string, mixed>  $options
     * @return array{url: string, scheme: string, host: string, port: int, pinnedIp: string}
     *
     * @throws WebhookSecurityException
     */
    public function assertSafe(string $url, array $options = []): array
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            throw new WebhookSecurityException('Webhook URL is malformed.');
        }

        $schemeSeparator = strpos($url, '://');
        if ($schemeSeparator === false) {
            throw new WebhookSecurityException('Webhook URL must include a scheme and host.');
        }

        $authorityStart = $schemeSeparator + 3;
        $authorityEnd = strcspn($url, '/?#', $authorityStart);
        $authority = substr($url, $authorityStart, $authorityEnd);

        if ($authority === '' || str_contains($authority, '@') || str_contains($authority, '\\')) {
            throw new WebhookSecurityException('Webhook URL must not contain credentials or malformed authority characters.');
        }

        $parts = parse_url($url);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            throw new WebhookSecurityException('Webhook URL is malformed or contains userinfo credentials.');
        }

        $rawScheme = $parts['scheme'] ?? null;
        $rawHost = $parts['host'] ?? null;
        if (! is_string($rawScheme) || $rawScheme === '' || ! is_string($rawHost) || $rawHost === '') {
            throw new WebhookSecurityException('Webhook URL must include a valid scheme and host.');
        }

        $allowHttp = ($options['allow_http'] ?? false) === true;
        $allowPrivateNetworks = ($options['allow_private_networks'] ?? false) === true;

        $scheme = strtolower($rawScheme);
        $allowedSchemes = $allowHttp ? ['https', 'http'] : ['https'];
        if (! in_array($scheme, $allowedSchemes, true)) {
            throw new WebhookSecurityException("Webhook URL scheme [{$scheme}] is not allowed.");
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if ($port < 1) {
            throw new WebhookSecurityException('Webhook URL port is out of range.');
        }

        $allowedPorts = $this->resolveAllowedPorts($options, $allowHttp);
        if (! in_array($port, $allowedPorts, true)) {
            throw new WebhookSecurityException("Webhook URL port [{$port}] is not allowed.");
        }

        $host = $this->normalizeHost($rawHost);

        if (! $allowPrivateNetworks && $this->isBlockedLocalHost($host)) {
            throw new WebhookSecurityException('Webhook URL host targets a restricted local domain.');
        }

        $allowedHosts = $this->normalizeAllowedHosts($options['allowed_hosts'] ?? []);
        if ($allowedHosts !== [] && ! $this->matchesAllowedHosts($host, $allowedHosts)) {
            throw new WebhookSecurityException('Webhook URL host is not in the allowed hosts list.');
        }

        $customBlockedCidrs = $this->parseCustomBlockedCidrs($options['blocked_cidrs'] ?? []);

        $isIpLiteral = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $resolvedIps = $isIpLiteral ? [$host] : $this->resolveHostIps($host);

        if ($resolvedIps === []) {
            throw new WebhookSecurityException(
                'DNS resolution failed for webhook host.',
                'dns_resolution_failed',
                ['host' => $host],
            );
        }

        $firstIpv4 = null;
        $firstIpv6 = null;

        foreach ($resolvedIps as $ip) {
            $binary = @inet_pton($ip);
            if ($binary === false) {
                throw new WebhookSecurityException(
                    'DNS resolution returned an invalid IP address for webhook host.',
                    'dns_resolution_failed',
                    ['host' => $host],
                );
            }

            if (! $allowPrivateNetworks && $this->isBlockedIp($binary, $customBlockedCidrs)) {
                throw new WebhookSecurityException(
                    'Webhook URL resolves to a blocked IP address range.',
                    WebhookSecurityException::ERROR_CODE,
                    ['host' => $host],
                );
            }

            if (strlen($binary) === 4 && $firstIpv4 === null) {
                $firstIpv4 = $ip;
            } elseif (strlen($binary) === 16 && $firstIpv6 === null) {
                $firstIpv6 = $ip;
            }
        }

        $pinnedIp = $firstIpv4 ?? $firstIpv6;
        if ($pinnedIp === null) {
            throw new WebhookSecurityException(
                'DNS resolution failed for webhook host.',
                'dns_resolution_failed',
                ['host' => $host],
            );
        }

        $normalizedUrl = $this->rebuildNormalizedUrl($url, $authorityStart, $authorityEnd, $scheme, $host, $parts['port'] ?? null);

        return [
            'url' => $normalizedUrl,
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'pinnedIp' => $pinnedIp,
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<int>
     */
    private function resolveAllowedPorts(array $options, bool $allowHttp): array
    {
        $configured = $options['allowed_ports'] ?? null;
        if (! is_array($configured) || $configured === []) {
            return $allowHttp ? [80, 443] : [443];
        }

        $ports = [];
        foreach ($configured as $entry) {
            if (is_int($entry) && $entry >= 1 && $entry <= 65535) {
                $ports[] = $entry;
            }
        }

        if ($ports === []) {
            throw new WebhookSecurityException('Webhook allowed_ports configuration contains no valid ports.');
        }

        return $ports;
    }

    private function normalizeHost(string $rawHost): string
    {
        if (str_starts_with($rawHost, '[') && str_ends_with($rawHost, ']')) {
            $ipv6 = substr($rawHost, 1, -1);
            if ($ipv6 === '' || str_contains($ipv6, '%') || filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                throw new WebhookSecurityException('Webhook URL contains an invalid IPv6 host literal.');
            }

            return strtolower($ipv6);
        }

        $host = strtolower($rawHost);
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }

        if (
            $host === ''
            || str_ends_with($host, '.')
            || str_contains($host, '..')
            || str_contains($host, '%')
            || str_contains($host, '[')
            || str_contains($host, ']')
            || str_contains($host, '\\')
        ) {
            throw new WebhookSecurityException('Webhook URL contains an invalid host.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $host;
        }

        if ($this->isObfuscatedIpv4Host($host)) {
            throw new WebhookSecurityException('Webhook URL uses a disallowed obfuscated IPv4 host representation.');
        }

        if (function_exists('idn_to_ascii')) {
            $asciiHost = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($asciiHost === false || $asciiHost === '') {
                throw new WebhookSecurityException('Webhook URL contains an invalid internationalized domain name.');
            }

            $host = strtolower($asciiHost);
        }

        if (preg_match('/[^\x21-\x7E]/', $host) === 1 || $this->isObfuscatedIpv4Host($host)) {
            throw new WebhookSecurityException('Webhook URL contains an invalid host.');
        }

        return $host;
    }

    private function isObfuscatedIpv4Host(string $host): bool
    {
        if (preg_match('/^[0-9.]+$/', $host) === 1) {
            return true;
        }

        $labels = explode('.', $host);
        foreach ($labels as $label) {
            if ($label === '' || preg_match('/^(?:0x[0-9a-f]+|\d+)$/i', $label) !== 1) {
                return false;
            }
        }

        return true;
    }

    private function isBlockedLocalHost(string $host): bool
    {
        if ($host === 'localhost') {
            return true;
        }

        foreach (self::BLOCKED_LOCAL_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function normalizeAllowedHosts(mixed $rawAllowedHosts): array
    {
        if ($rawAllowedHosts === null || $rawAllowedHosts === []) {
            return [];
        }

        if (! is_array($rawAllowedHosts)) {
            throw new WebhookSecurityException('Webhook allowed_hosts configuration must be an array.');
        }

        $normalized = [];
        foreach ($rawAllowedHosts as $entry) {
            if (! is_string($entry)) {
                throw new WebhookSecurityException('Webhook allowed_hosts configuration contains an invalid entry.');
            }

            $pattern = strtolower(trim($entry));
            if (str_ends_with($pattern, '.')) {
                $pattern = substr($pattern, 0, -1);
            }

            if ($pattern === '') {
                throw new WebhookSecurityException('Webhook allowed_hosts configuration contains an empty pattern.');
            }

            if (str_starts_with($pattern, '*.')) {
                $base = substr($pattern, 2);
                if ($base === '' || str_contains($base, '*')) {
                    throw new WebhookSecurityException('Webhook allowed_hosts configuration contains an invalid wildcard pattern.');
                }

                if (function_exists('idn_to_ascii')) {
                    $asciiBase = idn_to_ascii($base, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
                    if ($asciiBase === false || $asciiBase === '') {
                        throw new WebhookSecurityException('Webhook allowed_hosts configuration contains an invalid internationalized domain pattern.');
                    }

                    $base = strtolower($asciiBase);
                }

                $normalized[] = '*.'.$base;

                continue;
            }

            if (str_contains($pattern, '*')) {
                throw new WebhookSecurityException('Webhook allowed_hosts configuration contains an invalid wildcard pattern.');
            }

            if (filter_var($pattern, FILTER_VALIDATE_IP) === false && function_exists('idn_to_ascii')) {
                $asciiPattern = idn_to_ascii($pattern, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
                if ($asciiPattern === false || $asciiPattern === '') {
                    throw new WebhookSecurityException('Webhook allowed_hosts configuration contains an invalid internationalized domain pattern.');
                }

                $pattern = strtolower($asciiPattern);
            }

            $normalized[] = $pattern;
        }

        if ($normalized === []) {
            throw new WebhookSecurityException('Webhook allowed_hosts configuration contains no valid patterns.');
        }

        return $normalized;
    }

    /**
     * @param  list<string>  $allowedHosts
     */
    private function matchesAllowedHosts(string $host, array $allowedHosts): bool
    {
        foreach ($allowedHosts as $pattern) {
            if (str_starts_with($pattern, '*.')) {
                $base = substr($pattern, 2);
                if ($base !== '' && $host !== $base && str_ends_with($host, '.'.$base)) {
                    return true;
                }

                continue;
            }

            if ($host === $pattern) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{binary: string, prefixLength: int}>
     */
    private function parseCustomBlockedCidrs(mixed $rawBlockedCidrs): array
    {
        if (! is_array($rawBlockedCidrs) || $rawBlockedCidrs === []) {
            return [];
        }

        $parsed = [];
        foreach ($rawBlockedCidrs as $cidr) {
            if (! is_string($cidr) || trim($cidr) === '') {
                throw new WebhookSecurityException('Webhook blocked_cidrs configuration contains an invalid entry.');
            }

            $parsed[] = $this->parseCidr(trim($cidr));
        }

        return $parsed;
    }

    /**
     * @return list<string>
     */
    private function resolveHostIps(string $host): array
    {
        if ($this->dnsResolver !== null) {
            $resolved = ($this->dnsResolver)($host);

            /** @var array<string, true> $seen */
            $seen = [];
            $unique = [];
            foreach ($resolved as $entry) {
                $trimmed = trim($entry);
                if ($trimmed !== '' && ! isset($seen[$trimmed])) {
                    $seen[$trimmed] = true;
                    $unique[] = $trimmed;
                }
            }

            return $unique;
        }

        /** @var array<string, true> $seen */
        $seen = [];
        $ips = [];

        $aRecords = @dns_get_record($host, DNS_A);
        if (is_array($aRecords)) {
            foreach ($aRecords as $record) {
                $ip = $record['ip'] ?? null;
                if (is_string($ip) && $ip !== '' && ! isset($seen[$ip])) {
                    $seen[$ip] = true;
                    $ips[] = $ip;
                }
            }
        }

        $aaaaRecords = @dns_get_record($host, DNS_AAAA);
        if (is_array($aaaaRecords)) {
            foreach ($aaaaRecords as $record) {
                $ip = $record['ipv6'] ?? null;
                if (is_string($ip) && $ip !== '' && ! isset($seen[$ip])) {
                    $seen[$ip] = true;
                    $ips[] = $ip;
                }
            }
        }

        return $ips;
    }

    /**
     * @param  list<array{binary: string, prefixLength: int}>  $customBlockedCidrs
     */
    private function isBlockedIp(string $ipBinary, array $customBlockedCidrs): bool
    {
        foreach ($customBlockedCidrs as $cidr) {
            if ($this->binaryMatchesCidr($ipBinary, $cidr['binary'], $cidr['prefixLength'])) {
                return true;
            }
        }

        if (strlen($ipBinary) === 4) {
            return $this->isBlockedIpv4($ipBinary);
        }

        if (strlen($ipBinary) === 16) {
            $mappedPrefix = $this->parseCidr(self::IPV4_MAPPED_IPV6_CIDR);
            if ($this->binaryMatchesCidr($ipBinary, $mappedPrefix['binary'], $mappedPrefix['prefixLength'])) {
                $embeddedIpv4 = substr($ipBinary, 12, 4);

                foreach ($customBlockedCidrs as $cidr) {
                    if ($this->binaryMatchesCidr($embeddedIpv4, $cidr['binary'], $cidr['prefixLength'])) {
                        return true;
                    }
                }

                return $this->isBlockedIpv4($embeddedIpv4);
            }

            foreach (self::BLOCKED_IPV6_CIDRS as $cidr) {
                $parsed = $this->parseCidr($cidr);
                if ($this->binaryMatchesCidr($ipBinary, $parsed['binary'], $parsed['prefixLength'])) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    private function isBlockedIpv4(string $ipv4Binary): bool
    {
        foreach (self::BLOCKED_IPV4_CIDRS as $cidr) {
            $parsed = $this->parseCidr($cidr);
            if ($this->binaryMatchesCidr($ipv4Binary, $parsed['binary'], $parsed['prefixLength'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{binary: string, prefixLength: int}
     */
    private function parseCidr(string $cidr): array
    {
        $parts = explode('/', $cidr);
        if (count($parts) > 2) {
            throw new WebhookSecurityException('Webhook blocked_cidrs configuration contains a malformed CIDR.');
        }

        $binary = @inet_pton($parts[0]);
        if ($binary === false) {
            throw new WebhookSecurityException('Webhook blocked_cidrs configuration contains an invalid IP address.');
        }

        $maxBits = strlen($binary) * 8;
        if (count($parts) === 1) {
            return [
                'binary' => $binary,
                'prefixLength' => $maxBits,
            ];
        }

        $prefixString = $parts[1];
        if ($prefixString === '' || ! ctype_digit($prefixString)) {
            throw new WebhookSecurityException('Webhook blocked_cidrs configuration contains an invalid prefix length.');
        }

        $prefixLength = filter_var($prefixString, FILTER_VALIDATE_INT);
        if ($prefixLength === false || $prefixLength < 0 || $prefixLength > $maxBits) {
            throw new WebhookSecurityException('Webhook blocked_cidrs configuration prefix length is out of range.');
        }

        return [
            'binary' => $binary,
            'prefixLength' => $prefixLength,
        ];
    }

    private function binaryMatchesCidr(string $ipBinary, string $subnetBinary, int $prefixLength): bool
    {
        if (strlen($ipBinary) !== strlen($subnetBinary)) {
            return false;
        }

        $fullBytes = intdiv($prefixLength, 8);
        $remainderBits = $prefixLength % 8;

        if ($fullBytes > 0 && substr($ipBinary, 0, $fullBytes) !== substr($subnetBinary, 0, $fullBytes)) {
            return false;
        }

        if ($remainderBits > 0) {
            $mask = (0xFF << (8 - $remainderBits)) & 0xFF;

            return (ord($ipBinary[$fullBytes]) & $mask) === (ord($subnetBinary[$fullBytes]) & $mask);
        }

        return true;
    }

    private function rebuildNormalizedUrl(
        string $originalUrl,
        int $authorityStart,
        int $authorityEnd,
        string $scheme,
        string $host,
        ?int $explicitPort,
    ): string {
        $formattedHost = str_contains($host, ':') ? "[{$host}]" : $host;
        $authority = $explicitPort !== null ? "{$formattedHost}:{$explicitPort}" : $formattedHost;
        $suffix = substr($originalUrl, $authorityStart + $authorityEnd);

        return "{$scheme}://{$authority}{$suffix}";
    }
}

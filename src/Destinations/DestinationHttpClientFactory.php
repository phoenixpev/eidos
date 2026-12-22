<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

use Eidos\Forms\Contracts\DnsResolverContract;
use Eidos\Forms\Exceptions\WebhookSecurityException;
use Eidos\Forms\Support\WebhookUrlGuard;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;

final class DestinationHttpClientFactory
{
    private readonly WebhookUrlGuard $urlGuard;

    public function __construct(
        private readonly ?DnsResolverContract $dnsResolver = null,
        private readonly ?HttpFactory $http = null,
        ?WebhookUrlGuard $urlGuard = null,
    ) {
        if ($urlGuard !== null) {
            $this->urlGuard = $urlGuard;
        } elseif ($this->dnsResolver !== null) {
            $resolver = $this->dnsResolver;
            $this->urlGuard = new WebhookUrlGuard(static fn (string $host): array => $resolver->resolve($host));
        } else {
            $this->urlGuard = new WebhookUrlGuard;
        }
    }

    /**
     * Validate a destination URL against SSRF rules and return the normalized URL and pinned IP.
     *
     * @param  array<string, mixed>  $options
     * @return array{url: string, scheme: string, host: string, port: int, pinnedIp: string}
     *
     * @throws WebhookSecurityException
     */
    public function validateUrl(string $url, array $options = []): array
    {
        return $this->urlGuard->assertSafe($url, $this->mergeGuardOptions($options));
    }

    /**
     * Create an SSRF-guarded, redirect-disabled, proxy-disabled, IP-pinned HTTP client.
     *
     * @param  array<string, mixed>  $options
     * @return array{client: PendingRequest, safe: array{url: string, scheme: string, host: string, port: int, pinnedIp: string}}
     *
     * @throws WebhookSecurityException
     */
    public function create(
        string $url,
        int $timeoutSeconds = 10,
        int $connectTimeoutSeconds = 5,
        array $options = [],
    ): array {
        $safe = $this->validateUrl($url, $options);
        $timeout = max(1, min(60, $timeoutSeconds));
        $connectTimeout = max(1, min(30, $connectTimeoutSeconds));

        $clientOptions = [
            'allow_redirects' => false,
            'timeout' => $timeout,
            'connect_timeout' => $connectTimeout,
            'proxy' => '',
        ];

        $isIpLiteral = filter_var($safe['host'], FILTER_VALIDATE_IP) !== false;
        $hasCurlConstants = defined('CURLOPT_RESOLVE') && defined('CURLOPT_PROXY');

        if (! $isIpLiteral && ! $hasCurlConstants) {
            throw new WebhookSecurityException(
                'The curl extension is required for SSRF-safe DNS IP pinning.',
                'curl_extension_required',
                ['host' => $safe['host']],
            );
        }

        if ($hasCurlConstants) {
            $curlOptions = [
                CURLOPT_PROXY => '',
            ];

            if (! $isIpLiteral) {
                $formattedHost = str_contains($safe['host'], ':') ? "[{$safe['host']}]" : $safe['host'];
                $formattedIp = str_contains($safe['pinnedIp'], ':') ? "[{$safe['pinnedIp']}]" : $safe['pinnedIp'];
                $curlOptions[CURLOPT_RESOLVE] = ["{$formattedHost}:{$safe['port']}:{$formattedIp}"];
            }

            $clientOptions['curl'] = $curlOptions;
        }

        $client = $this->resolveHttpFactory()->withOptions($clientOptions);

        return [
            'client' => $client,
            'safe' => $safe,
        ];
    }

    /**
     * Convenience wrapper returning only the configured PendingRequest.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws WebhookSecurityException
     */
    public function clientFor(
        string $url,
        int $timeoutSeconds = 10,
        int $connectTimeoutSeconds = 5,
        array $options = [],
    ): PendingRequest {
        return $this->create($url, $timeoutSeconds, $connectTimeoutSeconds, $options)['client'];
    }

    /**
     * Mask query strings, fragments, and secret webhook path segments for safe storage and display.
     */
    public static function maskTarget(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return '****';
        }

        $scheme = isset($parts['scheme']) && is_string($parts['scheme']) ? strtolower($parts['scheme']) : '';
        $host = isset($parts['host']) && is_string($parts['host']) ? strtolower($parts['host']) : '';
        $port = $parts['port'] ?? null;
        $path = isset($parts['path']) && is_string($parts['path']) ? $parts['path'] : '/';

        if ($scheme === '' || $host === '') {
            return '****';
        }

        $authority = $port !== null ? "{$host}:{$port}" : $host;

        // Slack incoming webhook: /services/T.../B.../SECRET -> /services/T.../B.../****
        if ($host === 'hooks.slack.com' && str_starts_with($path, '/services/')) {
            $segments = array_values(array_filter(explode('/', ltrim($path, '/')), static fn (string $s): bool => $s !== ''));
            if (count($segments) >= 4) {
                $t = mb_substr($segments[1], 0, 2, 'UTF-8').'…';
                $b = mb_substr($segments[2], 0, 2, 'UTF-8').'…';

                return mb_substr("{$scheme}://{$authority}/services/{$t}/{$b}/****", 0, 500, 'UTF-8');
            }

            return mb_substr("{$scheme}://{$authority}/services/****", 0, 500, 'UTF-8');
        }

        $segments = explode('/', $path);
        $maskedSegments = [];
        $maskNext = false;

        foreach ($segments as $segment) {
            if ($segment === '') {
                $maskedSegments[] = '';

                continue;
            }

            $lower = strtolower($segment);
            if ($maskNext) {
                $maskedSegments[] = '****';
                $maskNext = false;

                continue;
            }

            if (in_array($lower, ['webhook', 'webhooks', 'hooks', 'tokens', 'sig', 'signatures'], true)) {
                $maskedSegments[] = $segment;
                $maskNext = true;

                continue;
            }

            if ($lower === 'workflows') {
                $maskedSegments[] = $segment;
                $maskNext = true;

                continue;
            }

            if (strlen($segment) >= 24 && preg_match('/^[A-Za-z0-9_\-+=.%]+$/', $segment) === 1) {
                $maskedSegments[] = '****';

                continue;
            }

            $maskedSegments[] = $segment;
        }

        $maskedPath = implode('/', $maskedSegments);
        if ($maskedPath === '') {
            $maskedPath = '/';
        }

        return mb_substr("{$scheme}://{$authority}{$maskedPath}", 0, 500, 'UTF-8');
    }

    /**
     * Extract lowercase host for non-secret indexing/display (`url_host`).
     */
    public static function extractHost(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }

        $normalized = strtolower(trim($host));
        if (str_ends_with($normalized, '.')) {
            $normalized = substr($normalized, 0, -1);
        }

        return $normalized !== '' ? mb_substr($normalized, 0, 255, 'UTF-8') : null;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function mergeGuardOptions(array $options): array
    {
        $configured = $this->readConfiguredSsrf();

        $merged = [
            'allow_http' => ($options['allow_http'] ?? $configured['allow_http'] ?? false) === true,
            'allow_private_networks' => ($options['allow_private_networks'] ?? $configured['allow_private_networks'] ?? false) === true,
            'blocked_cidrs' => $this->mergeStringLists($configured['blocked_cidrs'] ?? [], $options['blocked_cidrs'] ?? []),
            'allowed_hosts' => array_key_exists('allowed_hosts', $options) && is_array($options['allowed_hosts']) && $options['allowed_hosts'] !== []
                ? $options['allowed_hosts']
                : ($configured['allowed_hosts'] ?? []),
        ];

        if (array_key_exists('allowed_ports', $options)) {
            $merged['allowed_ports'] = $options['allowed_ports'];
        }

        return $merged;
    }

    /**
     * @return list<string>
     */
    private function mergeStringLists(mixed $first, mixed $second): array
    {
        $merged = [];
        foreach ([$first, $second] as $list) {
            if (! is_array($list)) {
                continue;
            }

            foreach ($list as $item) {
                if (is_string($item) && trim($item) !== '' && ! in_array(trim($item), $merged, true)) {
                    $merged[] = trim($item);
                }
            }
        }

        return $merged;
    }

    /**
     * @return array<string, mixed>
     */
    private function readConfiguredSsrf(): array
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return [];
        }

        $ssrf = $container->make('config')->get('form-builder.integrations.ssrf', []);

        return is_array($ssrf) ? $ssrf : [];
    }

    private function resolveHttpFactory(): HttpFactory
    {
        if ($this->http !== null) {
            return $this->http;
        }

        return IlluminateContainer::getInstance()->make(HttpFactory::class);
    }
}

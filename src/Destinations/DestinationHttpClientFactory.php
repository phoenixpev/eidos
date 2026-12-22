<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

use Eidos\Forms\Contracts\DnsResolverContract;
use Eidos\Forms\Exceptions\WebhookSecurityException;
use Eidos\Forms\Support\WebhookUrlGuard;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class DestinationHttpClientFactory
{
    public const int DEFAULT_MAX_RESPONSE_BYTES = 1_048_576;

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

        $maxResponseBytes = $this->resolveMaxResponseBytes($options);

        $clientOptions = [
            'allow_redirects' => false,
            'timeout' => $timeout,
            'connect_timeout' => $connectTimeout,
            'proxy' => '',
        ];

        $hasPsr7 = interface_exists(StreamInterface::class) && interface_exists(ResponseInterface::class);
        $sink = null;
        if ($hasPsr7) {
            // Keep Guzzle on CurlHandler (do not set stream => true, which drops CURLOPT_RESOLVE/CURLOPT_PROXY).
            $sink = new CappedBufferStream($maxResponseBytes);
            $clientOptions['sink'] = $sink;
        }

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
        if ($hasPsr7) {
            $client = $client->withMiddleware(static function (callable $handler) use ($maxResponseBytes, $sink): callable {
                return new class($handler, $maxResponseBytes, $sink)
                {
                    /** @var callable */
                    private $handler;

                    public function __construct(
                        callable $handler,
                        private readonly int $maxResponseBytes,
                        private readonly ?CappedBufferStream $sink,
                    ) {
                        $this->handler = $handler;
                    }

                    /**
                     * @param  array<string, mixed>  $options
                     */
                    public function __invoke(RequestInterface $request, array $options): mixed
                    {
                        $promise = ($this->handler)($request, $options);
                        if (! is_object($promise) || ! method_exists($promise, 'then')) {
                            return $promise;
                        }

                        $maxResponseBytes = $this->maxResponseBytes;
                        $sink = $this->sink;

                        return $promise->then(
                            static function (mixed $response) use ($maxResponseBytes, $sink): mixed {
                                if ($sink !== null && $sink->hasOverflowed()) {
                                    throw new RuntimeException("Response body exceeded maximum allowed size of {$maxResponseBytes} bytes.");
                                }

                                return $response instanceof ResponseInterface
                                    ? DestinationHttpClientFactory::capResponseBody($response, $maxResponseBytes)
                                    : $response;
                            },
                        );
                    }
                };
            });
        }

        return [
            'client' => $client,
            'safe' => $safe,
        ];
    }

    public static function capResponseBody(ResponseInterface $response, int $maxResponseBytes): ResponseInterface
    {
        $maxBytes = max(1, $maxResponseBytes);
        $body = $response->getBody();
        $size = $body->getSize();
        if ($size !== null && $size <= $maxBytes) {
            return $response;
        }

        if ($size !== null && $size > $maxBytes) {
            $body->close();

            throw new RuntimeException("Response body exceeded maximum allowed size of {$maxBytes} bytes.");
        }

        if ($body->isSeekable()) {
            $body->rewind();
        }

        $capped = new CappedBufferStream($maxBytes);
        $remaining = $maxBytes;
        while ($remaining > 0 && ! $body->eof()) {
            $chunk = $body->read(min(8192, $remaining));
            if ($chunk === '') {
                break;
            }
            $capped->write($chunk);
            $remaining -= strlen($chunk);
        }

        if (! $body->eof()) {
            $overflow = $remaining === 0 ? $body->read(1) : '';
            $body->close();
            if ($overflow !== '') {
                throw new RuntimeException("Response body exceeded maximum allowed size of {$maxBytes} bytes.");
            }
        }

        $capped->rewind();

        return $response->withBody($capped);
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

        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
        $host = isset($parts['host']) ? strtolower($parts['host']) : '';
        $port = $parts['port'] ?? null;
        $path = $parts['path'] ?? '/';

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
        $maskAll = false;
        $seenWorkflows = false;
        $totalSegments = count($segments);

        for ($i = 0; $i < $totalSegments; $i++) {
            $segment = $segments[$i];
            if ($segment === '') {
                $maskedSegments[] = '';

                continue;
            }

            if ($maskAll) {
                $maskedSegments[] = '****';

                continue;
            }

            $lower = strtolower($segment);
            if ($maskNext) {
                $maskedSegments[] = '****';
                $maskNext = false;

                continue;
            }

            if (in_array($lower, ['webhook', 'webhooks', 'hooks', 'services', 'tokens', 'sig', 'signatures'], true)) {
                $maskedSegments[] = $segment;
                $maskAll = true;

                continue;
            }

            if ($lower === 'triggers') {
                $maskedSegments[] = $segment;
                $remaining = array_values(array_map('strtolower', array_filter(
                    array_slice($segments, $i + 1),
                    static fn (string $s): bool => $s !== '',
                )));

                // Preserve Azure Logic Apps' literal constant tail while masking all other /triggers/ segments.
                if ($seenWorkflows && $remaining === ['manual', 'paths', 'invoke']) {
                    continue;
                }

                $maskAll = true;

                continue;
            }

            if ($lower === 'workflows') {
                $maskedSegments[] = $segment;
                $maskNext = true;
                $seenWorkflows = true;

                continue;
            }

            if (strlen($segment) >= 24 && preg_match('/^[A-Za-z0-9_\-+=.%]+$/', $segment) === 1) {
                $maskedSegments[] = '****';

                continue;
            }

            $maskedSegments[] = $segment;
        }

        $maskedPath = implode('/', $maskedSegments);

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

        $globalAllowHttp = ($configured['allow_http'] ?? false) === true;
        $globalAllowPrivate = ($configured['allow_private_networks'] ?? false) === true;

        $merged = [
            // Endpoint options may tighten global SSRF policy, never relax it.
            'allow_http' => $globalAllowHttp && (($options['allow_http'] ?? true) === true),
            'allow_private_networks' => $globalAllowPrivate && (($options['allow_private_networks'] ?? true) === true),
            'blocked_cidrs' => $this->mergeStringLists($configured['blocked_cidrs'] ?? [], $options['blocked_cidrs'] ?? []),
            'allowed_hosts' => $this->intersectAllowedHosts(
                $configured['allowed_hosts'] ?? [],
                $options['allowed_hosts'] ?? [],
            ),
        ];

        $allowedPorts = $this->intersectAllowedPorts(
            $configured['allowed_ports'] ?? [],
            $options['allowed_ports'] ?? [],
            $globalAllowHttp,
        );
        if ($allowedPorts !== []) {
            $merged['allowed_ports'] = $allowedPorts;
        }

        return $merged;
    }

    /**
     * @return list<string>
     *
     * @throws WebhookSecurityException
     */
    private function intersectAllowedHosts(mixed $globalRaw, mixed $optionRaw): array
    {
        $globalHosts = $this->extractHostList($globalRaw);
        $optionHosts = $this->extractHostList($optionRaw);

        if ($globalHosts === []) {
            return $optionHosts;
        }

        if ($optionHosts === []) {
            return $globalHosts;
        }

        $intersection = [];
        foreach ($optionHosts as $candidate) {
            if ($this->hostPatternMatchesAny($candidate, $globalHosts) && ! in_array($candidate, $intersection, true)) {
                $intersection[] = $candidate;
            }
        }

        foreach ($globalHosts as $candidate) {
            if ($this->hostPatternMatchesAny($candidate, $optionHosts) && ! in_array($candidate, $intersection, true)) {
                $intersection[] = $candidate;
            }
        }

        if ($intersection === []) {
            throw new WebhookSecurityException('Endpoint allowed_hosts does not intersect with global allowed_hosts configuration.');
        }

        return $intersection;
    }

    /**
     * @return list<string>
     */
    private function extractHostList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $hosts = [];
        foreach ($raw as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $normalized = strtolower(trim($entry));
            if (str_ends_with($normalized, '.')) {
                $normalized = substr($normalized, 0, -1);
            }

            if ($normalized !== '' && ! in_array($normalized, $hosts, true)) {
                $hosts[] = $normalized;
            }
        }

        return $hosts;
    }

    /**
     * @param  list<string>  $patterns
     */
    private function hostPatternMatchesAny(string $candidate, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($candidate === $pattern) {
                return true;
            }

            if (str_starts_with($pattern, '*.')) {
                $base = substr($pattern, 2);
                if ($base !== '' && $candidate !== $base && str_ends_with($candidate, '.'.$base)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return list<int>
     *
     * @throws WebhookSecurityException
     */
    private function intersectAllowedPorts(mixed $globalRaw, mixed $optionRaw, bool $globalAllowHttp): array
    {
        $globalPorts = $this->extractPortList($globalRaw);
        if ($globalPorts === []) {
            $globalPorts = $globalAllowHttp ? [80, 443] : [443];
        }

        $optionPorts = $this->extractPortList($optionRaw);

        if ($optionPorts === []) {
            return $globalPorts;
        }

        $intersection = array_values(array_intersect($globalPorts, $optionPorts));
        if ($intersection === []) {
            throw new WebhookSecurityException('Endpoint allowed_ports does not intersect with global allowed_ports configuration.');
        }

        return $intersection;
    }

    /**
     * @return list<int>
     */
    private function extractPortList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $ports = [];
        foreach ($raw as $entry) {
            if (is_int($entry) && $entry >= 1 && $entry <= 65535 && ! in_array($entry, $ports, true)) {
                $ports[] = $entry;
            }
        }

        return $ports;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function resolveMaxResponseBytes(array $options): int
    {
        $override = $options['max_response_bytes'] ?? null;
        if (is_int($override) && $override >= 1) {
            return $override;
        }

        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.integrations.webhooks.max_response_bytes');
            if (is_numeric($configured) && (int) $configured >= 1) {
                return (int) $configured;
            }

            $excerptBytes = $container->make('config')->get('form-builder.integrations.log.response_excerpt_bytes', 8192);
            if (is_numeric($excerptBytes) && (int) $excerptBytes > self::DEFAULT_MAX_RESPONSE_BYTES) {
                return (int) $excerptBytes;
            }
        }

        return self::DEFAULT_MAX_RESPONSE_BYTES;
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

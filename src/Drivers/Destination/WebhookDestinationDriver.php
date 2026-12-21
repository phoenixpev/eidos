<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Destination;

use Eidos\Forms\Contracts\DestinationDriverContract;
use Eidos\Forms\Exceptions\WebhookSecurityException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\WebhookUrlGuard;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use JsonException;
use stdClass;

final class WebhookDestinationDriver implements DestinationDriverContract
{
    /** @var list<int> */
    private const RETRYABLE_STATUSES = [408, 425, 429, 500, 502, 503, 504];

    /** @var list<string> */
    private const PROTECTED_HEADERS = [
        'host',
        'content-length',
        'content-type',
        'transfer-encoding',
        'accept',
        'user-agent',
        'connection',
        'proxy-authorization',
        'x-form-builder-signature',
        'x-form-builder-timestamp',
        'x-form-builder-event',
        'idempotency-key',
    ];

    /**
     * @param  array<string, mixed>  $defaults
     */
    public function __construct(
        private readonly WebhookUrlGuard $urlGuard = new WebhookUrlGuard,
        private readonly ?HttpFactory $http = null,
        private readonly array $defaults = [],
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public function deliver(
        AbstractForm $form,
        DestinationPayload $payload,
        array $config = [],
    ): DestinationResult {
        $effective = [...$this->defaults, ...$config];

        $url = $effective['url'] ?? null;
        if (! is_string($url) || trim($url) === '') {
            return DestinationResult::failure('webhook', 'Webhook URL is required.');
        }

        $signatureHeader = $effective['signature_header'] ?? 'X-Form-Builder-Signature';
        if (! is_string($signatureHeader) || $signatureHeader === '' || preg_match('/^[A-Za-z0-9\-]+$/', $signatureHeader) !== 1) {
            return DestinationResult::failure('webhook', 'invalid_header');
        }

        $lowerSignatureHeader = strtolower($signatureHeader);
        if ($lowerSignatureHeader !== 'x-form-builder-signature' && in_array($lowerSignatureHeader, self::PROTECTED_HEADERS, true)) {
            return DestinationResult::failure('webhook', 'invalid_header');
        }

        $customHeaders = $this->validateCustomHeaders($effective['headers'] ?? [], $signatureHeader);
        if ($customHeaders === null) {
            return DestinationResult::failure('webhook', 'invalid_header');
        }

        $includeSensitive = ($effective['include_sensitive'] ?? false) === true;
        $toExclude = [];

        if (! $includeSensitive) {
            foreach ($form->getRedactedPaths() as $path) {
                if ($path !== '' && ! in_array($path, $toExclude, true)) {
                    $toExclude[] = $path;
                }
            }
        }

        if (isset($effective['exclude']) && is_array($effective['exclude'])) {
            foreach ($effective['exclude'] as $path) {
                if (is_string($path) && $path !== '' && ! in_array($path, $toExclude, true)) {
                    $toExclude[] = $path;
                }
            }
        }

        $data = $payload->data;
        $changes = $payload->changes;
        $excludedFields = $payload->excludedFields;

        if ($toExclude !== []) {
            $data = PathResolver::forgetAtPaths($data, $toExclude);
            $changes = $this->filterExcludedChanges($changes, $toExclude);

            foreach ($toExclude as $path) {
                if (! in_array($path, $excludedFields, true)) {
                    $excludedFields[] = $path;
                }
            }
        }

        $body = [
            'event' => 'form.submitted',
            'form' => [
                'id' => $payload->formId,
                'version' => $payload->formVersion,
            ],
            'tenant_id' => $payload->tenantId,
            'subject' => $payload->subjectType !== null || $payload->subjectId !== null
                ? [
                    'type' => $payload->subjectType,
                    'id' => $payload->subjectId !== null ? (string) $payload->subjectId : null,
                ]
                : null,
            'action' => $payload->actionName,
            'idempotency_key' => $payload->idempotencyKey,
            'occurred_at' => gmdate('c'),
            'data' => $data === [] ? new stdClass : $data,
            'changes' => $changes === [] ? new stdClass : $changes,
            'excluded_fields' => $excludedFields,
        ];

        try {
            $rawBody = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            return DestinationResult::failure('webhook', 'payload_encoding_failed');
        }

        $maxPayloadBytes = $this->clampInt($effective['max_payload_bytes'] ?? 1_048_576, 1, 10_485_760, 1_048_576);
        if (strlen($rawBody) > $maxPayloadBytes) {
            return DestinationResult::failure(
                driver: 'webhook',
                message: 'payload_too_large',
                meta: [
                    'max_payload_bytes' => $maxPayloadBytes,
                    'payload_bytes' => strlen($rawBody),
                ],
            );
        }

        $baseHeaders = [
            ...$customHeaders,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'User-Agent' => 'Eidos-FormBuilder-Webhook/2.0',
            'X-Form-Builder-Event' => 'form.submitted',
            'Idempotency-Key' => $payload->idempotencyKey,
        ];
        $secret = $effective['secret'] ?? null;

        $guardOptions = $this->buildGuardOptions($effective);
        $timeout = $this->clampInt($effective['timeout_seconds'] ?? 10, 1, 30, 10);
        $connectTimeout = $this->clampInt($effective['connect_timeout_seconds'] ?? 5, 1, 15, 5);
        $retries = $this->clampInt($effective['retries'] ?? 2, 0, 5, 2);
        $retryDelayMs = $this->clampInt($effective['retry_delay_ms'] ?? 250, 0, 10_000, 250);
        $remainingBackoffMs = 30_000;

        $httpFactory = $this->resolveHttpFactory();
        $lastResult = DestinationResult::failure('webhook', 'Webhook delivery failed.');

        for ($attempt = 0; $attempt <= $retries; $attempt++) {
            if ($attempt > 0 && $retryDelayMs > 0 && $remainingBackoffMs > 0) {
                $delayMs = min($retryDelayMs * (1 << ($attempt - 1)), 10_000, $remainingBackoffMs);
                $remainingBackoffMs -= $delayMs;
                usleep($delayMs * 1000);
            }

            try {
                $safe = $this->urlGuard->assertSafe($url, $guardOptions);
            } catch (WebhookSecurityException $exception) {
                return DestinationResult::failure(
                    driver: 'webhook',
                    message: $exception->getMessage(),
                    statusCode: $exception->statusCode,
                    meta: [
                        'error_code' => $exception->errorCode,
                        'attempts' => $attempt + 1,
                    ],
                );
            }

            $clientOptions = [
                'allow_redirects' => false,
                'timeout' => $timeout,
                'connect_timeout' => $connectTimeout,
                'proxy' => '',
            ];

            $isIpLiteral = filter_var($safe['host'], FILTER_VALIDATE_IP) !== false;
            $hasCurlConstants = defined('CURLOPT_RESOLVE') && defined('CURLOPT_PROXY');

            if (! $isIpLiteral && ! $hasCurlConstants) {
                return DestinationResult::failure(
                    driver: 'webhook',
                    message: 'curl_extension_required',
                    meta: [
                        'error_code' => 'curl_extension_required',
                        'attempts' => $attempt + 1,
                    ],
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

            $timestamp = time();
            $headers = [
                ...$baseHeaders,
                'X-Form-Builder-Timestamp' => (string) $timestamp,
            ];

            if (is_string($secret) && $secret !== '') {
                $headers[$signatureHeader] = 'sha256='.hash_hmac('sha256', "{$timestamp}.{$rawBody}", $secret);
            }

            try {
                $response = $httpFactory
                    ->withOptions($clientOptions)
                    ->withHeaders($headers)
                    ->withBody($rawBody, 'application/json')
                    ->post($safe['url']);
            } catch (ConnectionException $exception) {
                $lastResult = DestinationResult::failure(
                    driver: 'webhook',
                    message: 'Webhook connection failed after exhausting retries.',
                    meta: [
                        'error_code' => 'connection_failed',
                        'exception' => $exception::class,
                        'attempts' => $attempt + 1,
                    ],
                );

                continue;
            }

            $status = $response->status();

            if ($status >= 200 && $status < 300) {
                $requestId = $response->header('X-Request-Id');
                $externalId = preg_match('/^[\x21-\x7E]{1,128}$/', $requestId) === 1 ? $requestId : null;

                return DestinationResult::success(
                    driver: 'webhook',
                    statusCode: $status,
                    externalId: $externalId,
                    meta: ['attempts' => $attempt + 1],
                );
            }

            if ($status >= 300 && $status < 400) {
                return DestinationResult::failure(
                    driver: 'webhook',
                    message: 'redirect_not_followed',
                    statusCode: $status,
                    meta: ['attempts' => $attempt + 1],
                );
            }

            if (in_array($status, self::RETRYABLE_STATUSES, true)) {
                $lastResult = DestinationResult::failure(
                    driver: 'webhook',
                    message: "Webhook returned retryable HTTP status {$status} after exhausting retries.",
                    statusCode: $status,
                    meta: ['attempts' => $attempt + 1],
                );

                continue;
            }

            return DestinationResult::failure(
                driver: 'webhook',
                message: "Webhook request failed with HTTP status {$status}.",
                statusCode: $status,
                meta: ['attempts' => $attempt + 1],
            );
        }

        return $lastResult;
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public static function verifySignature(
        string $rawBody,
        ?string $signatureHeader,
        string|int|null $timestamp,
        string $secret,
        int $toleranceSeconds = 300,
        ?int $now = null,
    ): bool {
        if ($secret === '' || $signatureHeader === null || $signatureHeader === '' || $timestamp === null || $toleranceSeconds < 0) {
            return false;
        }

        if (is_string($timestamp)) {
            if ($timestamp === '' || ! ctype_digit($timestamp)) {
                return false;
            }

            $parsedTimestamp = filter_var($timestamp, FILTER_VALIDATE_INT);
            if ($parsedTimestamp === false || $parsedTimestamp < 0) {
                return false;
            }

            $ts = $parsedTimestamp;
        } else {
            if ($timestamp < 0) {
                return false;
            }

            $ts = $timestamp;
        }

        $currentTime = $now ?? time();
        if (abs($currentTime - $ts) > $toleranceSeconds) {
            return false;
        }

        if (! str_starts_with($signatureHeader, 'sha256=')) {
            return false;
        }

        $expected = 'sha256='.hash_hmac('sha256', "{$ts}.{$rawBody}", $secret);

        return hash_equals($expected, $signatureHeader);
    }

    /**
     * @param  array<string, mixed>  $effective
     * @return array<string, mixed>
     */
    private function buildGuardOptions(array $effective): array
    {
        $options = [
            'allow_http' => ($effective['allow_http'] ?? false) === true,
            'allow_private_networks' => ($effective['allow_private_networks'] ?? false) === true,
            'allowed_hosts' => $effective['allowed_hosts'] ?? [],
            'blocked_cidrs' => $effective['blocked_cidrs'] ?? [],
        ];

        if (array_key_exists('allowed_ports', $effective)) {
            $options['allowed_ports'] = $effective['allowed_ports'];
        }

        return $options;
    }

    /**
     * @return array<string, string>|null
     */
    private function validateCustomHeaders(mixed $rawHeaders, string $signatureHeader): ?array
    {
        if ($rawHeaders === [] || $rawHeaders === null) {
            return [];
        }

        if (! is_array($rawHeaders)) {
            return null;
        }

        $lowerSignatureHeader = strtolower($signatureHeader);
        $validated = [];

        foreach ($rawHeaders as $key => $value) {
            if (! is_string($key) || ! is_string($value)) {
                return null;
            }

            if (
                $key === ''
                || preg_match('/[\r\n\0]/', $key) === 1
                || preg_match('/[\r\n\0]/', $value) === 1
                || preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $key) !== 1
            ) {
                return null;
            }

            $lowerKey = strtolower($key);
            if ($lowerKey === $lowerSignatureHeader || in_array($lowerKey, self::PROTECTED_HEADERS, true)) {
                continue;
            }

            $validated[$key] = $value;
        }

        return $validated;
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @param  list<string>  $excludedPaths
     * @return array<string, array{old: mixed, new: mixed}>
     */
    private function filterExcludedChanges(array $changes, array $excludedPaths): array
    {
        $patterns = [];
        foreach ($excludedPaths as $path) {
            $trimmed = trim($path);
            if ($trimmed !== '') {
                $patterns[] = explode('.', $trimmed);
            }
        }

        if ($patterns === []) {
            return $changes;
        }

        $filtered = [];
        foreach ($changes as $path => $entry) {
            $segments = explode('.', $path);
            if ($this->matchesAnyPattern($segments, $patterns)) {
                continue;
            }

            $filtered[$path] = [
                'old' => $this->stripNestedExcluded($entry['old'], $segments, $patterns),
                'new' => $this->stripNestedExcluded($entry['new'], $segments, $patterns),
            ];
        }

        return $filtered;
    }

    /**
     * @param  list<string>  $currentSegments
     * @param  list<list<string>>  $patterns
     */
    private function stripNestedExcluded(mixed $value, array $currentSegments, array $patterns): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $cleaned = [];
        foreach ($value as $key => $item) {
            $nextSegments = [...$currentSegments, (string) $key];
            if ($this->matchesAnyPattern($nextSegments, $patterns)) {
                continue;
            }

            $cleaned[$key] = $this->stripNestedExcluded($item, $nextSegments, $patterns);
        }

        return $cleaned;
    }

    /**
     * @param  list<string>  $segments
     * @param  list<list<string>>  $patterns
     */
    private function matchesAnyPattern(array $segments, array $patterns): bool
    {
        $count = count($segments);

        foreach ($patterns as $pattern) {
            if (count($pattern) > $count) {
                continue;
            }

            $matched = true;
            foreach ($pattern as $index => $segment) {
                if ($segment !== '*' && $segment !== $segments[$index]) {
                    $matched = false;

                    break;
                }
            }

            if ($matched) {
                return true;
            }
        }

        return false;
    }

    private function resolveHttpFactory(): HttpFactory
    {
        if ($this->http !== null) {
            return $this->http;
        }

        $container = IlluminateContainer::getInstance();

        return $container->make(HttpFactory::class);
    }

    private function clampInt(mixed $value, int $min, int $max, int $default): int
    {
        $int = is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);

        return max($min, min($max, $int));
    }
}

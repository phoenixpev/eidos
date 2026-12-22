<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Support\Redactor;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Http\Client\Response;
use Throwable;

final class DeliveryResponseClassifier
{
    /** @var list<int> */
    private const RETRYABLE_STATUSES = [408, 425, 500, 502, 503, 504];

    /** @var list<string> */
    private const DEFAULT_HEADER_ALLOWLIST = [
        'content-type',
        'retry-after',
        'x-request-id',
        'sforce-limit-info',
        'x-hubspot-ratelimit-remaining',
    ];

    /**
     * @param  (Closure(Response, DeliveryResult): ?DeliveryResult)|null  $customClassifier
     */
    public function __construct(
        private readonly ?Closure $customClassifier = null,
    ) {}

    /**
     * Classify an HTTP response into a normalized DeliveryResult.
     *
     * @param  list<string>  $scrubStrings
     */
    public function classifyResponse(
        Response $response,
        int $latencyMs,
        array $scrubStrings = [],
        ?string $externalId = null,
    ): DeliveryResult {
        $status = $response->status();
        $fullBody = $response->body();
        $headers = $this->filterHeaders($response);
        $excerpt = $this->truncateExcerpt($fullBody);
        $retryAfter = $this->parseRetryAfter($response->header('Retry-After'));

        if ($status >= 200 && $status < 300) {
            $requestId = $response->header('X-Request-Id');
            $resolvedExternalId = $externalId;
            if ($resolvedExternalId === null && $requestId !== '' && preg_match('/^[\x21-\x7E]{1,128}$/', $requestId) === 1) {
                $resolvedExternalId = $requestId;
            }

            $result = DeliveryResult::success(
                httpStatus: $status,
                latencyMs: $latencyMs,
                externalId: $resolvedExternalId,
                responseHeaders: $headers,
                responseExcerpt: $excerpt,
            );
        } elseif ($status >= 300 && $status < 400) {
            $result = DeliveryResult::permanent(
                errorCode: 'redirect_not_followed',
                errorMessage: "HTTP {$status} redirect was not followed.",
                httpStatus: $status,
                latencyMs: $latencyMs,
                responseHeaders: $headers,
                responseExcerpt: $excerpt,
            );
        } elseif ($status === 410) {
            $result = DeliveryResult::permanent(
                errorCode: 'http_410',
                errorMessage: 'Endpoint returned HTTP 410 Gone and was disabled.',
                httpStatus: 410,
                latencyMs: $latencyMs,
                disableEndpoint: true,
                disableReason: 'http_410',
                responseHeaders: $headers,
                responseExcerpt: $excerpt,
            );
        } elseif ($status === 429) {
            $maxRetryAfter = $this->readIntConfig('form-builder.integrations.retry.max_retry_after_seconds', 3600);
            $clampedRetryAfter = $retryAfter !== null ? min($retryAfter, max(1, $maxRetryAfter)) : null;

            $result = new DeliveryResult(
                outcome: AttemptOutcome::RateLimited,
                httpStatus: 429,
                latencyMs: max(0, $latencyMs),
                retryAfterSeconds: $clampedRetryAfter,
                errorCode: 'http_429',
                errorMessage: 'Rate limited by destination.',
                responseHeaders: $headers,
                responseExcerpt: $excerpt,
            );
        } elseif (in_array($status, self::RETRYABLE_STATUSES, true)) {
            $result = new DeliveryResult(
                outcome: AttemptOutcome::Retryable,
                httpStatus: $status,
                latencyMs: max(0, $latencyMs),
                retryAfterSeconds: $retryAfter,
                errorCode: "http_{$status}",
                errorMessage: "Destination returned retryable HTTP {$status}.",
                responseHeaders: $headers,
                responseExcerpt: $excerpt,
            );
        } else {
            $rawError = "Destination returned HTTP {$status}.";
            if ($fullBody !== '') {
                $rawError = self::scrubMessage($fullBody, $scrubStrings);
            }

            $result = DeliveryResult::permanent(
                errorCode: "http_{$status}",
                errorMessage: $rawError,
                httpStatus: $status,
                latencyMs: $latencyMs,
                responseHeaders: $headers,
                responseExcerpt: $excerpt,
            );
        }

        if ($this->customClassifier !== null) {
            $overridden = ($this->customClassifier)($response, $result);
            if ($overridden instanceof DeliveryResult) {
                return $overridden;
            }
        }

        return $result;
    }

    /**
     * Classify a connection/transport exception, distinguishing post-send timeouts as outcomeUncertain.
     */
    public function classifyException(Throwable $exception, int $latencyMs): DeliveryResult
    {
        $message = strtolower($exception->getMessage());

        $isResponseTooLarge = str_contains($message, 'curl error 23')
            || str_contains($message, 'failed writing body')
            || str_contains($message, 'failure writing output to destination')
            || str_contains($message, 'response body exceeded')
            || str_contains($message, 'response_too_large');

        if ($isResponseTooLarge) {
            return new DeliveryResult(
                outcome: AttemptOutcome::Permanent,
                latencyMs: max(0, $latencyMs),
                errorCode: 'response_too_large',
                errorMessage: 'Destination response body exceeded maximum allowed size.',
                outcomeUncertain: true,
            );
        }

        $isTimeout = str_contains($message, 'timed out')
            || str_contains($message, 'curl error 28')
            || str_contains($message, 'operation timeout');

        $isConnectPhase = str_contains($message, 'connection timed out')
            || str_contains($message, 'could not resolve')
            || str_contains($message, 'failed to connect')
            || str_contains($message, 'ssl')
            || str_contains($message, 'certificate');

        if ($isTimeout && ! $isConnectPhase) {
            return new DeliveryResult(
                outcome: AttemptOutcome::Timeout,
                latencyMs: max(0, $latencyMs),
                errorCode: 'timeout',
                errorMessage: 'Destination request timed out after send.',
                outcomeUncertain: true,
            );
        }

        return new DeliveryResult(
            outcome: AttemptOutcome::NetworkError,
            latencyMs: max(0, $latencyMs),
            errorCode: $isTimeout ? 'connect_timeout' : 'network_error',
            errorMessage: $exception::class,
        );
    }

    /**
     * Parse Retry-After as either delta seconds or an HTTP-date string.
     */
    public function parseRetryAfter(?string $header): ?int
    {
        if ($header === null) {
            return null;
        }

        $trimmed = trim($header);
        if ($trimmed === '') {
            return null;
        }

        if (ctype_digit($trimmed)) {
            $seconds = filter_var($trimmed, FILTER_VALIDATE_INT);

            return is_int($seconds) && $seconds >= 0 ? $seconds : null;
        }

        try {
            $target = CarbonImmutable::parse($trimmed);
            $diff = $target->getTimestamp() - CarbonImmutable::now('UTC')->getTimestamp();

            return max(0, $diff);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Compute jittered exponential backoff delay in seconds.
     *
     * @param  list<int>  $schedule
     */
    public function computeBackoffSeconds(
        int $attemptNumber,
        array $schedule = [10, 60, 300, 1800, 7200, 21600, 43200],
        float $jitter = 0.2,
        int $maxDelaySeconds = 43200,
        ?int $retryAfterSeconds = null,
    ): int {
        $index = max(0, $attemptNumber - 1);
        $last = $schedule !== [] ? $schedule[count($schedule) - 1] : 60;
        $base = $schedule[$index] ?? $last;
        $cappedBase = max(1, min($base, max(1, $maxDelaySeconds)));

        $clampedJitter = max(0.0, min(0.5, $jitter));
        if ($clampedJitter > 0.0) {
            $random = random_int(-1000, 1000) / 1000.0;
            $computed = (int) round($cappedBase * (1.0 + ($random * $clampedJitter)));
        } else {
            $computed = $cappedBase;
        }

        $computed = max(1, $computed);

        if ($retryAfterSeconds !== null && $retryAfterSeconds > 0) {
            $maxRetryAfter = $this->readIntConfig('form-builder.integrations.retry.max_retry_after_seconds', 3600);
            $honored = min($retryAfterSeconds, max(1, $maxRetryAfter));

            return max($computed, $honored);
        }

        return $computed;
    }

    /**
     * Scrub submitted string values (length >= $minLength) from provider error messages before storage.
     *
     * @param  list<string>  $submittedStrings
     */
    public static function scrubMessage(string $message, array $submittedStrings, int $minLength = 4): string
    {
        if ($message === '' || $submittedStrings === []) {
            return mb_substr($message, 0, 500, 'UTF-8');
        }

        $needles = [];
        foreach ($submittedStrings as $value) {
            $trimmed = trim($value);
            if (mb_strlen($trimmed, 'UTF-8') >= $minLength) {
                $needles[] = $trimmed;
            }
        }

        if ($needles === []) {
            return mb_substr($message, 0, 500, 'UTF-8');
        }

        // Replace longest values first so substrings do not leave partial PII fragments behind.
        usort($needles, static fn (string $a, string $b): int => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));
        $scrubbed = str_ireplace($needles, Redactor::MASK, $message);

        return mb_substr($scrubbed, 0, 500, 'UTF-8');
    }

    /**
     * @return array<string, string>
     */
    public function filterHeaders(Response $response): array
    {
        $allowlist = $this->readHeaderAllowlist();
        $filtered = [];

        foreach ($allowlist as $headerName) {
            $value = $response->header($headerName);
            if ($value !== '') {
                $filtered[$headerName] = mb_substr($value, 0, 255, 'UTF-8');
            }
        }

        return $filtered;
    }

    public function truncateExcerpt(string $body): ?string
    {
        if ($body === '') {
            return null;
        }

        $maxBytes = $this->readIntConfig('form-builder.integrations.log.response_excerpt_bytes', 8192);
        if ($maxBytes <= 0) {
            return null;
        }

        return strlen($body) > $maxBytes ? mb_strcut($body, 0, $maxBytes, 'UTF-8') : $body;
    }

    /**
     * @return list<string>
     */
    private function readHeaderAllowlist(): array
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_HEADER_ALLOWLIST;
        }

        $configured = $container->make('config')->get(
            'form-builder.integrations.log.response_headers_allowlist',
            self::DEFAULT_HEADER_ALLOWLIST,
        );

        if (! is_array($configured)) {
            return self::DEFAULT_HEADER_ALLOWLIST;
        }

        $list = [];
        foreach ($configured as $item) {
            if (is_string($item) && trim($item) !== '') {
                $list[] = strtolower(trim($item));
            }
        }

        return $list !== [] ? $list : self::DEFAULT_HEADER_ALLOWLIST;
    }

    private function readIntConfig(string $key, int $default): int
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }
}

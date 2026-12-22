<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

use Carbon\CarbonImmutable;

final readonly class AttemptRecord
{
    /**
     * @param  array<string, string>  $responseHeaders
     */
    public function __construct(
        public int $attemptNumber,
        public CarbonImmutable $startedAt,
        public int $durationMs,
        public AttemptOutcome $outcome,
        public ?int $httpStatus = null,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
        public ?int $retryAfterSeconds = null,
        public array $responseHeaders = [],
        public ?string $responseExcerpt = null,
    ) {}

    public static function fromResult(
        int $attemptNumber,
        CarbonImmutable $startedAt,
        DeliveryResult $result,
    ): self {
        return new self(
            attemptNumber: $attemptNumber,
            startedAt: $startedAt,
            durationMs: max(0, $result->latencyMs),
            outcome: $result->outcome,
            httpStatus: $result->httpStatus,
            errorCode: $result->errorCode,
            errorMessage: $result->errorMessage !== null ? mb_substr($result->errorMessage, 0, 500, 'UTF-8') : null,
            retryAfterSeconds: $result->retryAfterSeconds,
            responseHeaders: $result->responseHeaders,
            responseExcerpt: $result->responseExcerpt,
        );
    }

    /**
     * Redacted metadata representation safe for logs and events (omits responseExcerpt).
     *
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'attempt_number' => $this->attemptNumber,
            'started_at' => $this->startedAt->toIso8601String(),
            'duration_ms' => $this->durationMs,
            'outcome' => $this->outcome->value,
            'http_status' => $this->httpStatus,
            'error_code' => $this->errorCode,
            'retry_after_seconds' => $this->retryAfterSeconds,
        ];
    }
}

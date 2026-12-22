<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

final readonly class DeliveryResult
{
    /**
     * @param  array<string, string>  $responseHeaders
     */
    public function __construct(
        public AttemptOutcome $outcome,
        public ?int $httpStatus = null,
        public int $latencyMs = 0,
        public ?string $externalId = null,
        public ?int $retryAfterSeconds = null,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
        public array $responseHeaders = [],
        public ?string $responseExcerpt = null,
        public bool $disableEndpoint = false,
        public bool $outcomeUncertain = false,
        public ?string $disableReason = null,
    ) {}

    public function isSuccess(): bool
    {
        return $this->outcome === AttemptOutcome::Success;
    }

    public function isRetryable(): bool
    {
        return $this->outcome->isRetryable();
    }

    /**
     * @param  array<string, string>  $responseHeaders
     */
    public static function success(
        ?int $httpStatus = 200,
        int $latencyMs = 0,
        ?string $externalId = null,
        array $responseHeaders = [],
        ?string $responseExcerpt = null,
    ): self {
        return new self(
            outcome: AttemptOutcome::Success,
            httpStatus: $httpStatus,
            latencyMs: max(0, $latencyMs),
            externalId: $externalId,
            responseHeaders: $responseHeaders,
            responseExcerpt: $responseExcerpt,
        );
    }

    /**
     * @param  array<string, string>  $responseHeaders
     */
    public static function permanent(
        string $errorCode,
        ?string $errorMessage = null,
        ?int $httpStatus = null,
        int $latencyMs = 0,
        bool $disableEndpoint = false,
        ?string $disableReason = null,
        array $responseHeaders = [],
        ?string $responseExcerpt = null,
    ): self {
        return new self(
            outcome: AttemptOutcome::Permanent,
            httpStatus: $httpStatus,
            latencyMs: max(0, $latencyMs),
            errorCode: $errorCode,
            errorMessage: $errorMessage,
            responseHeaders: $responseHeaders,
            responseExcerpt: $responseExcerpt,
            disableEndpoint: $disableEndpoint,
            disableReason: $disableReason,
        );
    }

    /**
     * @return array<string, int|string|bool|null>
     */
    public function toArray(): array
    {
        return [
            'outcome' => $this->outcome->value,
            'http_status' => $this->httpStatus,
            'latency_ms' => $this->latencyMs,
            'external_id' => $this->externalId,
            'retry_after_seconds' => $this->retryAfterSeconds,
            'error_code' => $this->errorCode,
            'disable_endpoint' => $this->disableEndpoint,
            'outcome_uncertain' => $this->outcomeUncertain,
        ];
    }
}

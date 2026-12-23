<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai\Exceptions;

use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\Redactor;
use RuntimeException;
use Throwable;

final class AiUnavailableException extends RuntimeException
{
    public function __construct(
        string $message = 'AI provider is temporarily unavailable.',
        public readonly bool $timedOut = false,
        public readonly string $errorCode = FormErrorCode::AiUnavailable->value,
        public readonly int $statusCode = 503,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Wrap an upstream driver exception while scrubbing submitted values/text from the message.
     *
     * @param  array<array-key, mixed>  $sensitiveValues
     */
    public static function fromProviderThrowable(
        Throwable $exception,
        array $sensitiveValues = [],
        bool $timedOut = false,
    ): self {
        $safeDetail = Redactor::scrub($exception->getMessage(), $sensitiveValues);
        $message = $timedOut
            ? 'AI request timed out.'
            : ($safeDetail !== '' ? "AI provider error: {$safeDetail}" : 'AI provider is temporarily unavailable.');

        return new self(
            message: mb_substr($message, 0, 240, 'UTF-8'),
            timedOut: $timedOut,
            previous: $exception,
        );
    }
}

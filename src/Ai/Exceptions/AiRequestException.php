<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai\Exceptions;

use Eidos\Forms\Support\FormErrorCode;
use RuntimeException;

final class AiRequestException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly FormErrorCode $errorCode,
        string $message,
        public readonly int $statusCode,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function make(FormErrorCode $code, string $message, int $status, array $details = []): self
    {
        return new self($code, $message, $status, $details);
    }
}

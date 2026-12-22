<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use InvalidArgumentException;

final class InvalidConditionException extends InvalidArgumentException
{
    public const ERROR_CODE = 'invalid_condition';

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'Invalid condition definition.',
        public readonly string $errorCode = self::ERROR_CODE,
        public readonly ?string $parityErrorCode = null,
        public readonly array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 422, $previous);
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->context;
    }
}

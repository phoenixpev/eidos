<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

class FormBuilderException extends \RuntimeException
{
    public const ERROR_CODE = 'form_builder_error';

    public const STATUS_CODE = 500;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = '',
        public readonly string $errorCode = self::ERROR_CODE,
        public readonly int $statusCode = self::STATUS_CODE,
        public readonly array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'error' => $this->errorCode,
            'message' => $this->getMessage(),
        ];
    }
}

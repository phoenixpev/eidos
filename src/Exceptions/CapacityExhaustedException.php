<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Eidos\Forms\Support\FormErrorCode;

final class CapacityExhaustedException extends FormBuilderException
{
    public const ERROR_CODE = 'capacity_full';

    public const STATUS_CODE = 409;

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message = 'The selected option is full.',
        public readonly string $poolKey = '',
        public readonly string $optionValue = '',
        public readonly bool $waitlistAvailable = false,
        int $statusCode = self::STATUS_CODE,
        array $context = [],
        ?\Throwable $previous = null,
        array $details = [],
    ) {
        parent::__construct(
            message: $message,
            errorCode: FormErrorCode::CapacityFull->value,
            statusCode: $statusCode,
            context: $context,
            previous: $previous,
            details: [
                'waitlist' => $waitlistAvailable,
                ...$details,
            ],
        );
    }
}

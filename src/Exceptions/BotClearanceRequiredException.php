<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Eidos\Forms\Support\FormErrorCode;

final class BotClearanceRequiredException extends FormBuilderException
{
    public const ERROR_CODE = FormErrorCode::BotClearanceRequired->value;

    public const STATUS_CODE = 428;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $reason = 'missing',
        string $message = 'A valid bot detection clearance token is required.',
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            message: $message,
            errorCode: self::ERROR_CODE,
            statusCode: self::STATUS_CODE,
            context: $context,
            previous: $previous,
            details: ['reason' => $reason],
        );
    }
}

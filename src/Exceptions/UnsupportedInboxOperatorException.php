<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Throwable;

final class UnsupportedInboxOperatorException extends FormBuilderException
{
    public const ERROR_CODE = 'unsupported_inbox_operator';

    public const STATUS_CODE = 422;

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message = 'The requested inbox filter operator is not supported.',
        array $context = [],
        ?Throwable $previous = null,
        array $details = [],
    ) {
        parent::__construct($message, self::ERROR_CODE, self::STATUS_CODE, $context, $previous, $details);
    }

    public static function forOperator(string $operator): self
    {
        return new self(
            message: "Inbox filter operator [{$operator}] is not supported.",
            context: ['operator' => $operator],
            details: ['operator' => $operator],
        );
    }
}

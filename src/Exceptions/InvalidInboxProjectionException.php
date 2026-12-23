<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Throwable;

final class InvalidInboxProjectionException extends FormBuilderException
{
    public const ERROR_CODE = 'invalid_inbox_projection';

    public const STATUS_CODE = 422;

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message = 'Field cannot be projected into the submission inbox.',
        array $context = [],
        ?Throwable $previous = null,
        array $details = [],
    ) {
        parent::__construct($message, self::ERROR_CODE, self::STATUS_CODE, $context, $previous, $details);
    }

    public static function forField(string $fieldPath, string $reason): self
    {
        return new self(
            message: "Field [{$fieldPath}] cannot be projected into the submission inbox: {$reason}",
            context: ['field' => $fieldPath, 'reason' => $reason],
            details: ['field' => $fieldPath, 'reason' => $reason],
        );
    }
}

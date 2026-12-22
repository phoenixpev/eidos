<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class TimerAccessibilityException extends FormBuilderException
{
    public const ERROR_CODE = 'timer_accessibility_violation';

    public const STATUS_CODE = 500;

    public function __construct(
        string $message = 'Non-essential time limits must satisfy WCAG 2.2.1 with extendable (times >= 10, prompt >= 20s) or adjustable (multiplier >= 10) options.',
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            message: $message,
            errorCode: self::ERROR_CODE,
            statusCode: self::STATUS_CODE,
            previous: $previous,
        );
    }
}

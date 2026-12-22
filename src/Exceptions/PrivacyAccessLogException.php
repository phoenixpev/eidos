<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Throwable;

final class PrivacyAccessLogException extends FormBuilderException
{
    public const ERROR_CODE = 'access_log_failed';

    public const STATUS_CODE = 500;

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message = 'Unable to record field access log; reveal aborted.',
        array $context = [],
        ?Throwable $previous = null,
        array $details = [],
    ) {
        parent::__construct($message, self::ERROR_CODE, self::STATUS_CODE, $context, $previous, $details);
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class NotificationConfigurationException extends FormBuilderException
{
    public const ERROR_CODE = 'invalid_notification_configuration';

    public const STATUS_CODE = 422;

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message = 'Invalid form notification configuration.',
        string $errorCode = self::ERROR_CODE,
        int $statusCode = self::STATUS_CODE,
        array $context = [],
        ?\Throwable $previous = null,
        array $details = [],
    ) {
        parent::__construct($message, $errorCode, $statusCode, $context, $previous, $details);
    }
}

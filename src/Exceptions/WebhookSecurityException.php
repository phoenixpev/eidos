<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class WebhookSecurityException extends FormBuilderException
{
    public const ERROR_CODE = 'ssrf_blocked';

    public const STATUS_CODE = 422;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'The webhook URL failed security validation.',
        string $errorCode = self::ERROR_CODE,
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $errorCode, self::STATUS_CODE, $context, $previous);
    }
}

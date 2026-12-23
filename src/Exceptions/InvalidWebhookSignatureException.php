<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class InvalidWebhookSignatureException extends FormBuilderException
{
    public const ERROR_CODE = 'invalid_webhook_signature';

    public const STATUS_CODE = 400;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'The webhook signature is invalid.',
        int $statusCode = self::STATUS_CODE,
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, self::ERROR_CODE, $statusCode, $context, $previous);
    }

    public static function invalidSignature(string $message = 'The webhook signature could not be verified.'): self
    {
        return new self($message, 400);
    }

    public static function misconfigured(string $message = 'Webhook signature secrets are not configured.'): self
    {
        return new self($message, 500);
    }
}

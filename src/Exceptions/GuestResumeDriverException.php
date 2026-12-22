<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class GuestResumeDriverException extends FormBuilderException
{
    public const ERROR_CODE = 'guest_resume_unavailable';

    public const STATUS_CODE = 409;

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message = 'Guest save-and-resume requires a server-side draft driver (database or cache).',
        string $errorCode = self::ERROR_CODE,
        int $statusCode = self::STATUS_CODE,
        array $context = [],
        ?\Throwable $previous = null,
        array $details = [],
    ) {
        parent::__construct($message, $errorCode, $statusCode, $context, $previous, $details);
    }

    public static function unsupportedDriver(string $driver): self
    {
        return new self(
            message: "Guest save-and-resume does not support the [{$driver}] draft driver. Use 'database' or 'cache'.",
            context: ['driver' => $driver],
            details: ['driver' => $driver],
        );
    }
}

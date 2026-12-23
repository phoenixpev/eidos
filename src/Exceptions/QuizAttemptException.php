<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Eidos\Forms\Support\FormErrorCode;

final class QuizAttemptException extends FormBuilderException
{
    public const ERROR_CODE = 'attempt_closed';

    public const STATUS_CODE = 409;

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message,
        string $errorCode = self::ERROR_CODE,
        int $statusCode = self::STATUS_CODE,
        public readonly ?string $retryAvailableAt = null,
        array $context = [],
        ?\Throwable $previous = null,
        array $details = [],
    ) {
        $mergedDetails = $details;
        if ($retryAvailableAt !== null) {
            $mergedDetails['retryAvailableAt'] = $retryAvailableAt;
        }

        parent::__construct(
            message: $message,
            errorCode: $errorCode,
            statusCode: $statusCode,
            context: $context,
            previous: $previous,
            details: $mergedDetails,
        );
    }

    public static function noAttemptsLeft(string $message = 'No quiz attempts remaining.'): self
    {
        return new self(
            message: $message,
            errorCode: FormErrorCode::NoAttemptsLeft->value,
            statusCode: 409,
        );
    }

    public static function retryLater(string $retryAvailableAt, string $message = 'Please wait before starting another attempt.'): self
    {
        return new self(
            message: $message,
            errorCode: FormErrorCode::RetryLater->value,
            statusCode: 409,
            retryAvailableAt: $retryAvailableAt,
        );
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public static function alreadyChecked(array $result, string $message = 'This question has already been checked.'): self
    {
        return new self(
            message: $message,
            errorCode: FormErrorCode::AlreadyChecked->value,
            statusCode: 409,
            details: ['result' => $result],
        );
    }

    public static function attemptClosed(string $message = 'This quiz attempt is closed.'): self
    {
        return new self(
            message: $message,
            errorCode: FormErrorCode::AttemptClosed->value,
            statusCode: 423,
        );
    }
}

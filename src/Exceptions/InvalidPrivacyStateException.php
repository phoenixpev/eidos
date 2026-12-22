<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Eidos\Forms\Support\FormErrorCode;
use Throwable;

final class InvalidPrivacyStateException extends FormBuilderException
{
    public const ERROR_CODE = 'invalid_state';

    public const STATUS_CODE = 409;

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message = 'Invalid privacy workflow state.',
        string $errorCode = self::ERROR_CODE,
        int $statusCode = self::STATUS_CODE,
        array $context = [],
        ?Throwable $previous = null,
        array $details = [],
    ) {
        parent::__construct($message, $errorCode, $statusCode, $context, $previous, $details);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function invalidState(string $message, array $details = []): self
    {
        return new self($message, 'invalid_state', 409, details: $details);
    }

    public static function planExpired(string $message = 'The DSR dry-run plan has expired. Please run a new dry run.'): self
    {
        return new self($message, 'plan_expired', 409);
    }

    public static function planChanged(string $message = 'Matching records changed since the dry run. Please run a new dry run.'): self
    {
        return new self($message, 'plan_changed', 409);
    }

    public static function secondApproverRequired(string $message = 'A second approver is required to execute this erasure request.'): self
    {
        return new self($message, 'second_approver_required', 409);
    }

    public static function alreadyReleased(string $message = 'This legal hold has already been released.'): self
    {
        return new self($message, 'already_released', 409);
    }

    public static function retentionRunning(string $message = 'A retention run is already in progress.'): self
    {
        return new self($message, 'retention_running', 409);
    }

    public static function retentionDisabled(string $message = 'Retention execution is disabled in configuration.'): self
    {
        return new self($message, 'retention_disabled', 422);
    }

    public static function exportExpired(string $message = 'This DSR export package has expired.'): self
    {
        return new self($message, 'export_expired', 410);
    }

    public static function reasonRequired(string $message = 'A reason is required to reveal this field.'): self
    {
        return new self($message, 'reason_required', 422);
    }

    public static function reasonTooShort(int $minLength): self
    {
        return new self(
            "The reveal reason must be at least {$minLength} characters.",
            'reason_too_short',
            422,
            details: ['min_length' => $minLength],
        );
    }

    public static function revealForbidden(string $message = 'You are not authorized to reveal this field.'): self
    {
        return new self($message, FormErrorCode::RevealForbidden->value, 403);
    }

    public static function maskInvalid(string $message = 'The field mask token is invalid.'): self
    {
        return new self($message, FormErrorCode::MaskInvalid->value, 422);
    }

    public static function maskStale(string $message = 'The field value changed since it was loaded. Please reload and try again.'): self
    {
        return new self($message, FormErrorCode::MaskStale->value, 409);
    }

    public static function maskTokenExpired(string $message = 'The field mask token has expired.'): self
    {
        return new self($message, FormErrorCode::MaskTokenExpired->value, 410);
    }
}

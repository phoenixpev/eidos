<?php

declare(strict_types=1);

namespace Eidos\Forms\Reminders;

use Eidos\Forms\Exceptions\FormBuilderException;

final class RemindersRequireDatabaseDraftsException extends FormBuilderException
{
    public const ERROR_CODE = 'reminders_require_database_drafts';

    public const STATUS_CODE = 409;

    public static function forDriver(string $driver): self
    {
        return new self(
            message: "Draft reminders require the [database] draft driver; [{$driver}] is not supported.",
            errorCode: self::ERROR_CODE,
            statusCode: self::STATUS_CODE,
            context: ['driver' => $driver],
            details: ['driver' => $driver],
        );
    }
}

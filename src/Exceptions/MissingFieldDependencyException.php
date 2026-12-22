<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class MissingFieldDependencyException extends FormBuilderException
{
    public const ERROR_CODE = 'missing_field_dependency';

    public const STATUS_CODE = 500;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'A required optional dependency for this field is missing.',
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, self::ERROR_CODE, self::STATUS_CODE, $context, $previous);
    }

    public static function forPackage(string $subject, string $package, ?string $reason = null): self
    {
        $suffix = $reason !== null && $reason !== '' ? " ({$reason})" : '';

        return new self(
            message: "[{$subject}] requires the optional Composer package [{$package}]{$suffix}.",
            context: [
                'subject' => $subject,
                'package' => $package,
            ],
        );
    }
}

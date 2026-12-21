<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Throwable;

final class ReferenceCollisionException extends FormBuilderException
{
    public const ERROR_CODE = 'reference_collision';

    public const STATUS_CODE = 500;

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message = 'Unable to generate a unique submission reference after maximum retry attempts.',
        array $context = [],
        ?Throwable $previous = null,
        array $details = [],
    ) {
        parent::__construct($message, self::ERROR_CODE, self::STATUS_CODE, $context, $previous, $details);
    }

    public static function exhausted(string $formKey, int $attempts, ?Throwable $previous = null): self
    {
        return new self(
            message: "Unable to generate a unique submission reference for form [{$formKey}] after {$attempts} attempts.",
            context: ['form_key' => $formKey, 'attempts' => $attempts],
            previous: $previous,
            details: ['form_key' => $formKey, 'attempts' => $attempts],
        );
    }
}

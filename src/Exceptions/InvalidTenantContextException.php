<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class InvalidTenantContextException extends FormBuilderException
{
    public const ERROR_CODE = 'invalid_tenant_context';

    public const STATUS_CODE = 403;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'A valid tenant context is required for this form.',
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, self::ERROR_CODE, self::STATUS_CODE, $context, $previous);
    }
}

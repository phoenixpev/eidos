<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class RegistryFrozenException extends FormBuilderException
{
    public const ERROR_CODE = 'registry_frozen';

    public const STATUS_CODE = 500;

    public static function forMutation(string $operation): self
    {
        return new self(
            message: sprintf(
                'Cannot call [%s] after the form builder registry has been frozen. Register extensions inside FormPluginContract::register() or a service provider register() method.',
                $operation,
            ),
            errorCode: self::ERROR_CODE,
            statusCode: self::STATUS_CODE,
            context: ['operation' => $operation],
        );
    }
}

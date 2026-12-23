<?php

declare(strict_types=1);

namespace Eidos\Forms\Signing;

use Eidos\Forms\Exceptions\FormBuilderException;

final class SigningConfigurationException extends FormBuilderException
{
    public const ERROR_CODE = 'signing_configuration_error';

    public const STATUS_CODE = 500;
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Headless;

use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Support\FormErrorCode;

final class HeadlessGuestRequiresBotDetectionException extends FormBuilderException
{
    public const STATUS_CODE = 500;

    public static function forForm(string $formKey, string $formClass): self
    {
        return new self(
            message: sprintf(
                'Guest headless form [%s] (%s) must configure bot detection or explicitly opt out via ->botDetection(\'null\').',
                $formKey,
                $formClass,
            ),
            errorCode: FormErrorCode::BotCheckFailed->value,
            statusCode: self::STATUS_CODE,
            context: [
                'form_key' => $formKey,
                'form_class' => $formClass,
            ],
        );
    }
}

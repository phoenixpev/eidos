<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class UnauthorizedFieldActionException extends FormBuilderException
{
    public const ERROR_CODE = 'forbidden_provider';

    public const ERROR_CODE_PROVIDER = 'forbidden_provider';

    public const ERROR_CODE_UPLOAD = 'forbidden_upload_field';

    public const STATUS_CODE = 403;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'You are not allowed to perform this action on this field.',
        string $errorCode = self::ERROR_CODE,
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $errorCode, self::STATUS_CODE, $context, $previous);
    }

    public static function forProvider(string $field): self
    {
        return new self(
            'You are not allowed to query options for this field.',
            self::ERROR_CODE_PROVIDER,
            ['field' => $field],
        );
    }

    public static function forUploadField(string $field): self
    {
        return new self(
            'You are not allowed to upload files for this field.',
            self::ERROR_CODE_UPLOAD,
            ['field' => $field],
        );
    }
}

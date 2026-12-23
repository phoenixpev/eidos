<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Eidos\Forms\Support\FormErrorCode;
use Throwable;

final class MissingBlindIndexKeyException extends FormBuilderException
{
    public const ERROR_CODE = 'missing_blind_index_key';

    public const STATUS_CODE = 500;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'FORM_BUILDER_BLIND_INDEX_KEY must be configured in production.',
        array $context = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, FormErrorCode::MissingBlindIndexKey->value, self::STATUS_CODE, $context, $previous);
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Eidos\Forms\Enums\TempUploadStatus;

final class InvalidUploadTransitionException extends FormBuilderException
{
    public const ERROR_CODE = 'invalid_upload_transition';

    public const STATUS_CODE = 409;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly ?TempUploadStatus $from = null,
        public readonly ?TempUploadStatus $to = null,
        string $message = '',
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        $resolvedMessage = $message !== ''
            ? $message
            : sprintf(
                'Cannot transition temporary upload from [%s] to [%s].',
                $from !== null ? $from->value : 'unknown',
                $to !== null ? $to->value : 'unknown',
            );

        $baseContext = [];
        if ($from !== null) {
            $baseContext['from'] = $from->value;
        }
        if ($to !== null) {
            $baseContext['to'] = $to->value;
        }

        parent::__construct(
            message: $resolvedMessage,
            errorCode: self::ERROR_CODE,
            statusCode: self::STATUS_CODE,
            context: [...$baseContext, ...$context],
            previous: $previous,
        );
    }

    public static function cannotTransition(
        TempUploadStatus $from,
        TempUploadStatus $to,
        ?string $uploadId = null,
    ): self {
        $context = $uploadId !== null && $uploadId !== '' ? ['upload_id' => $uploadId] : [];

        return new self(
            from: $from,
            to: $to,
            context: $context,
        );
    }

    public static function concurrentModification(
        TempUploadStatus $expectedFrom,
        TempUploadStatus $to,
        ?string $uploadId = null,
    ): self {
        $context = $uploadId !== null && $uploadId !== '' ? ['upload_id' => $uploadId] : [];

        return new self(
            from: $expectedFrom,
            to: $to,
            message: sprintf(
                'Cannot transition temporary upload from [%s] to [%s] because its status changed concurrently.',
                $expectedFrom->value,
                $to->value,
            ),
            context: $context,
        );
    }
}

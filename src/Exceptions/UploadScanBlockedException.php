<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Throwable;

final class UploadScanBlockedException extends FormBuilderException
{
    public const ERROR_CODE = 'validation_failed';

    public const STATUS_CODE = 422;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly string $translationKey,
        string $message,
        public readonly ?string $fieldPath = null,
        public readonly ?string $uploadId = null,
        public readonly ?string $reason = null,
        array $context = [],
        ?Throwable $previous = null,
    ) {
        $safeDetails = array_filter([
            'translation_key' => $this->translationKey,
            'field' => $this->fieldPath,
            'reason' => $this->reason,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        $safeContext = array_filter([
            ...$context,
            'translation_key' => $this->translationKey,
            'field_path' => $this->fieldPath,
            'upload_id' => $this->uploadId,
            'reason' => $this->reason,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        parent::__construct(
            message: $message,
            errorCode: self::ERROR_CODE,
            statusCode: self::STATUS_CODE,
            context: $safeContext,
            previous: $previous,
            details: $safeDetails,
        );
    }

    public static function pending(
        string $fieldPath,
        ?string $uploadId = null,
        ?string $message = null,
    ): self {
        return new self(
            translationKey: 'upload.scan_pending',
            message: $message ?? 'This file is still being checked for viruses. Please wait a moment and submit again.',
            fieldPath: $fieldPath,
            uploadId: $uploadId,
            reason: 'scan_pending',
        );
    }

    public static function failed(
        string $fieldPath,
        ?string $uploadId = null,
        ?string $reason = null,
        ?string $message = null,
    ): self {
        return new self(
            translationKey: 'upload.scan_failed',
            message: $message ?? 'This file could not be checked for viruses. Please retry the check or upload again.',
            fieldPath: $fieldPath,
            uploadId: $uploadId,
            reason: $reason ?? 'scan_failed',
        );
    }

    public static function infected(
        string $fieldPath,
        ?string $uploadId = null,
        ?string $message = null,
    ): self {
        return new self(
            translationKey: 'upload.infected',
            message: $message ?? 'This file was blocked because a threat was detected.',
            fieldPath: $fieldPath,
            uploadId: $uploadId,
            reason: 'infected',
        );
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Eidos\Forms\Support\FormErrorCode;
use Throwable;

final class ResumableUploadException extends FormBuilderException
{
    public const string ERROR_CODE = 'resumable_upload_error';

    public const int STATUS_CODE = 400;

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message,
        string $errorCode = self::ERROR_CODE,
        int $statusCode = self::STATUS_CODE,
        array $context = [],
        ?Throwable $previous = null,
        array $details = [],
    ) {
        parent::__construct(
            message: $message,
            errorCode: $errorCode,
            statusCode: $statusCode,
            context: $context,
            previous: $previous,
            details: $details,
        );
    }

    public static function uploadIncomplete(
        int $offset,
        ?string $sessionId = null,
        string $message = 'The resumable upload is not complete yet.',
    ): self {
        return new self(
            message: $message,
            errorCode: FormErrorCode::UploadIncomplete->value,
            statusCode: 409,
            context: self::sessionContext($sessionId, ['offset' => $offset]),
            details: ['offset' => $offset],
        );
    }

    public static function sessionNotActive(
        ?string $sessionId = null,
        ?string $status = null,
        string $message = 'The upload session is no longer active.',
    ): self {
        $details = $status !== null && $status !== '' ? ['status' => $status] : [];

        return new self(
            message: $message,
            errorCode: FormErrorCode::SessionNotActive->value,
            statusCode: 409,
            context: self::sessionContext($sessionId, $details),
            details: $details,
        );
    }

    /**
     * @param  list<int>  $missingParts
     */
    public static function partsMissing(
        array $missingParts,
        ?string $sessionId = null,
        string $message = 'One or more multipart upload parts are missing.',
    ): self {
        return new self(
            message: $message,
            errorCode: FormErrorCode::PartsMissing->value,
            statusCode: 409,
            context: self::sessionContext($sessionId, ['missing_count' => count($missingParts)]),
            details: ['missing' => $missingParts],
        );
    }

    public static function partSizeInvalid(
        string $message = 'One or more multipart upload parts have an invalid size.',
        ?string $sessionId = null,
        ?int $partNumber = null,
    ): self {
        $details = $partNumber !== null ? ['partNumber' => $partNumber] : [];

        return new self(
            message: $message,
            errorCode: FormErrorCode::PartSizeInvalid->value,
            statusCode: 422,
            context: self::sessionContext($sessionId, $details),
            details: $details,
        );
    }

    public static function checksumMismatch(
        string $message = 'The uploaded checksum does not match the expected value.',
        int $statusCode = 409,
        ?string $sessionId = null,
    ): self {
        return new self(
            message: $message,
            errorCode: FormErrorCode::ChecksumMismatch->value,
            statusCode: $statusCode,
            context: self::sessionContext($sessionId),
        );
    }

    public static function mimeNotAllowed(
        string $message = 'The uploaded file type is not allowed for this field.',
        int $statusCode = 422,
        ?string $sessionId = null,
        ?string $detectedMime = null,
    ): self {
        $context = $detectedMime !== null && $detectedMime !== '' ? ['detected_mime' => $detectedMime] : [];

        return new self(
            message: $message,
            errorCode: FormErrorCode::UploadMimeNotAllowed->value,
            statusCode: $statusCode,
            context: self::sessionContext($sessionId, $context),
        );
    }

    public static function payloadTooLarge(
        string $message = 'The upload exceeds the maximum allowed size.',
        ?string $sessionId = null,
    ): self {
        return new self(
            message: $message,
            errorCode: FormErrorCode::PayloadTooLarge->value,
            statusCode: 413,
            context: self::sessionContext($sessionId),
        );
    }

    public static function offsetMismatch(
        int $expectedOffset,
        int $actualOffset,
        ?string $sessionId = null,
    ): self {
        return new self(
            message: 'The Upload-Offset header does not match the server offset.',
            errorCode: 'upload_offset_mismatch',
            statusCode: 409,
            context: self::sessionContext($sessionId, [
                'expected_offset' => $expectedOffset,
                'actual_offset' => $actualOffset,
            ]),
            details: ['offset' => $actualOffset],
        );
    }

    public static function invalidRequest(
        string $message,
        int $statusCode = 400,
        ?FormErrorCode $errorCode = null,
        ?string $sessionId = null,
    ): self {
        return new self(
            message: $message,
            errorCode: ($errorCode ?? FormErrorCode::InvalidPayload)->value,
            statusCode: $statusCode,
            context: self::sessionContext($sessionId),
        );
    }

    public static function preconditionFailed(
        string $message = 'Unsupported Tus-Resumable protocol version.',
        ?string $sessionId = null,
    ): self {
        return new self(
            message: $message,
            errorCode: FormErrorCode::InvalidPayload->value,
            statusCode: 412,
            context: self::sessionContext($sessionId),
        );
    }

    public static function notFound(
        string $message = 'The requested upload session could not be found.',
    ): self {
        return new self(
            message: $message,
            errorCode: FormErrorCode::UploadNotFound->value,
            statusCode: 404,
        );
    }

    public static function expired(?string $sessionId = null): self
    {
        return new self(
            message: 'The upload session has expired.',
            errorCode: FormErrorCode::UploadNotFound->value,
            statusCode: 410,
            context: self::sessionContext($sessionId, ['reason' => 'session_expired']),
        );
    }

    public static function sessionLimitExceeded(int $maxActiveSessions): self
    {
        return new self(
            message: "Maximum active resumable upload sessions ({$maxActiveSessions}) reached.",
            errorCode: FormErrorCode::RateLimited->value,
            statusCode: 429,
            context: ['max_active_sessions' => $maxActiveSessions],
        );
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function sessionContext(?string $sessionId, array $extra = []): array
    {
        if ($sessionId !== null && $sessionId !== '') {
            return ['session_id' => $sessionId, ...$extra];
        }

        return $extra;
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Eidos\Forms\Support\FormErrorCode;
use Throwable;

final class AnnotationRenderFailedException extends FormBuilderException
{
    public const int STATUS_CODE = 422;

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message,
        public readonly string $reason = 'render_failed',
        array $context = [],
        ?Throwable $previous = null,
        array $details = [],
    ) {
        parent::__construct(
            message: $message,
            errorCode: FormErrorCode::AnnotationRenderFailed->value,
            statusCode: self::STATUS_CODE,
            context: ['reason' => $this->reason, ...$context],
            previous: $previous,
            details: ['reason' => $this->reason, ...$details],
        );
    }

    public static function imageLimitsExceeded(int $width, int $height, int $maxPixels, int $maxDimension): self
    {
        return new self(
            message: 'The image dimensions exceed annotation rendering limits.',
            reason: 'image_limits_exceeded',
            context: [
                'width' => $width,
                'height' => $height,
                'max_pixels' => $maxPixels,
                'max_dimension' => $maxDimension,
            ],
        );
    }

    public static function blurBudgetExceeded(int $aggregatePixels, int $maxBlurPixels): self
    {
        return new self(
            message: 'The aggregate blur region area exceeds the allowed rendering budget.',
            reason: 'blur_budget_exceeded',
            context: [
                'aggregate_pixels' => $aggregatePixels,
                'max_blur_pixels' => $maxBlurPixels,
            ],
        );
    }

    public static function missingDependency(string $message): self
    {
        return new self(
            message: $message,
            reason: 'missing_dependency',
        );
    }

    public static function invalidImage(string $message = 'The source image could not be read or decoded.'): self
    {
        return new self(
            message: $message,
            reason: 'invalid_image',
        );
    }

    public static function renderError(string $reason, string $message, ?Throwable $previous = null): self
    {
        return new self(
            message: $message,
            reason: $reason,
            previous: $previous,
        );
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Media;

use Eidos\Forms\Contracts\AnnotationRendererContract;
use Eidos\Forms\Enums\AnnotationTool;
use Eidos\Forms\Exceptions\AnnotationRenderFailedException;
use Eidos\Forms\Validation\Rules\ValidAnnotationLayer;
use ReflectionClass;
use Throwable;

final class InterventionAnnotationRenderer implements AnnotationRendererContract
{
    public function __construct(
        private readonly string $driver = 'gd',
        private readonly int $maxPixels = GdAnnotationRenderer::DEFAULT_MAX_PIXELS,
        private readonly int $maxDimension = GdAnnotationRenderer::DEFAULT_MAX_DIMENSION,
        private readonly int $maxBlurPixels = GdAnnotationRenderer::DEFAULT_MAX_BLUR_PIXELS,
    ) {}

    public static function isAvailable(): bool
    {
        return self::resolveOptionalClass('Intervention\\Image\\ImageManager') !== null;
    }

    public function render(
        string $sourcePath,
        array $layer,
        string $format = 'image/webp',
        float $quality = 0.9,
        ?string $fontPath = null,
    ): array {
        if (! self::isAvailable()) {
            throw AnnotationRenderFailedException::missingDependency(
                'The intervention/image (^3) package is not installed; use the gd annotation renderer or install intervention/image.',
            );
        }

        if ($sourcePath === '' || ! is_file($sourcePath) || ! is_readable($sourcePath)) {
            throw AnnotationRenderFailedException::invalidImage();
        }

        // Pre-decode decompression-bomb check BEFORE Intervention decodes the file.
        $info = @getimagesize($sourcePath);
        if (! is_array($info) || $info[0] <= 0 || $info[1] <= 0) {
            throw AnnotationRenderFailedException::invalidImage();
        }

        $rawWidth = $info[0];
        $rawHeight = $info[1];
        if (
            $rawWidth > $this->maxDimension
            || $rawHeight > $this->maxDimension
            || $rawWidth > intdiv($this->maxPixels, max(1, $rawHeight))
        ) {
            throw AnnotationRenderFailedException::imageLimitsExceeded(
                $rawWidth,
                $rawHeight,
                $this->maxPixels,
                $this->maxDimension,
            );
        }

        // Enforce aggregate blur pixel budget before invoking decoder.
        $normalizedCheck = ValidAnnotationLayer::normalizeLayer($layer, max($rawWidth, $rawHeight), max($rawWidth, $rawHeight));
        $remaining = max(0, $this->maxBlurPixels);
        $aggregate = 0;

        foreach ($normalizedCheck['shapes'] as $shape) {
            if (($shape['type'] ?? null) !== AnnotationTool::Blur->value) {
                continue;
            }

            $rect = is_array($shape['rect'] ?? null) ? $shape['rect'] : null;
            if ($rect === null || count($rect) !== 4) {
                continue;
            }

            $w = max(0, (int) ($rect[2] ?? 0));
            $h = max(0, (int) ($rect[3] ?? 0));
            if ($w === 0 || $h === 0) {
                continue;
            }

            if ($w > intdiv($remaining, $h)) {
                throw AnnotationRenderFailedException::blurBudgetExceeded($aggregate + $remaining + 1, $this->maxBlurPixels);
            }

            $area = $w * $h;
            $aggregate += $area;
            $remaining -= $area;
        }

        // Delegate rendering to the native GD engine for guaranteed consistent pixelation/redaction semantics
        // when the GD driver is selected or Intervention v3 driver API differs across minor versions.
        if (strtolower(trim($this->driver)) === 'gd' && extension_loaded('gd')) {
            return (new GdAnnotationRenderer(
                maxPixels: $this->maxPixels,
                maxDimension: $this->maxDimension,
                maxBlurPixels: $this->maxBlurPixels,
            ))->render($sourcePath, $layer, $format, $quality, $fontPath);
        }

        try {
            $managerClass = self::resolveOptionalClass('Intervention\\Image\\ImageManager');
            $driverName = strtolower(trim($this->driver)) === 'imagick'
                ? 'Intervention\\Image\\Drivers\\Imagick\\Driver'
                : 'Intervention\\Image\\Drivers\\Gd\\Driver';
            $driverClass = self::resolveOptionalClass($driverName);

            if ($managerClass === null || $driverClass === null) {
                throw AnnotationRenderFailedException::missingDependency("Intervention driver [{$driverName}] is not available.");
            }

            $driverInstance = (new ReflectionClass($driverClass))->newInstance();
            $manager = (new ReflectionClass($managerClass))->newInstance($driverInstance);
            if (! is_callable([$manager, 'read'])) {
                throw AnnotationRenderFailedException::renderError('invalid_driver', 'Intervention ImageManager is incompatible.');
            }

            $image = call_user_func([$manager, 'read'], $sourcePath);
            if (is_object($image) && is_callable([$image, 'orient'])) {
                $image = call_user_func([$image, 'orient']);
            }

            $tempNormalized = tempnam(sys_get_temp_dir(), 'fbint_');
            if ($tempNormalized === false) {
                throw AnnotationRenderFailedException::renderError('temp_allocation_failed', 'Failed to allocate temp buffer.');
            }

            try {
                if (is_object($image) && is_callable([$image, 'toPng'])) {
                    $encoded = call_user_func([$image, 'toPng']);
                    if (is_object($encoded) && is_callable([$encoded, 'save'])) {
                        call_user_func([$encoded, 'save'], $tempNormalized);
                    }
                }

                return (new GdAnnotationRenderer(
                    maxPixels: $this->maxPixels,
                    maxDimension: $this->maxDimension,
                    maxBlurPixels: $this->maxBlurPixels,
                ))->render($tempNormalized, $layer, $format, $quality, $fontPath);
            } finally {
                if (is_file($tempNormalized)) {
                    @unlink($tempNormalized);
                }
            }
        } catch (AnnotationRenderFailedException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw AnnotationRenderFailedException::renderError('intervention_failed', 'Failed to render annotations with Intervention Image.', $exception);
        }
    }

    /**
     * @return class-string|null
     */
    private static function resolveOptionalClass(string $class): ?string
    {
        return class_exists($class) ? $class : null;
    }
}

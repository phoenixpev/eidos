<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Eidos\Forms\Exceptions\FormValidationException;
use GdImage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class ImageProcessor
{
    private const MAX_DIMENSION = 16_384;

    private const MAX_PIXELS = 20_000_000;

    /** @var list<string> */
    private const SUPPORTED_RASTER_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
    ];

    /** @var array<string, float> */
    private const COMMON_RATIOS = [
        '1:1' => 1.0,
        '16:9' => 16.0 / 9.0,
        '9:16' => 9.0 / 16.0,
        '4:3' => 4.0 / 3.0,
        '3:4' => 3.0 / 4.0,
        '3:2' => 3.0 / 2.0,
        '2:3' => 2.0 / 3.0,
        '21:9' => 21.0 / 9.0,
        '4:5' => 4.0 / 5.0,
        '5:4' => 5.0 / 4.0,
    ];

    /**
     * Parse an aspect ratio given as a string ('16:9', '4/3', '1:1', '1.777') or positive finite number.
     */
    public function parseAspectRatio(string|float|int|null $ratio): ?float
    {
        if ($ratio === null) {
            return null;
        }

        if (is_int($ratio) || is_float($ratio)) {
            $value = (float) $ratio;
            if (! is_finite($value) || $value <= 0.0) {
                throw new InvalidArgumentException('Aspect ratio must be a positive finite number.');
            }

            return $value;
        }

        $trimmed = trim($ratio);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^([+]?\d+(?:\.\d+)?)\s*[:\/]\s*([+]?\d+(?:\.\d+)?)$/', $trimmed, $matches) === 1) {
            $numerator = (float) $matches[1];
            $denominator = (float) $matches[2];
            if (! is_finite($numerator) || ! is_finite($denominator) || $numerator <= 0.0 || $denominator <= 0.0) {
                throw new InvalidArgumentException("Invalid aspect ratio [{$ratio}].");
            }

            $value = $numerator / $denominator;
            if (! is_finite($value) || $value <= 0.0) {
                throw new InvalidArgumentException("Invalid aspect ratio [{$ratio}].");
            }

            return $value;
        }

        if (preg_match('/^[+]?\d+(?:\.\d+)?$/', $trimmed) === 1) {
            $value = (float) $trimmed;
            if (! is_finite($value) || $value <= 0.0) {
                throw new InvalidArgumentException("Invalid aspect ratio [{$ratio}].");
            }

            return $value;
        }

        throw new InvalidArgumentException("Invalid aspect ratio [{$ratio}].");
    }

    /**
     * Validate raster image dimensions and optional aspect ratio using `getimagesize()` (no `ext-gd` required).
     *
     * @return array{width: int, height: int, mime: string, ratio: float}
     */
    public function validateDimensions(
        string $filePath,
        ?int $minWidth = null,
        ?int $minHeight = null,
        ?float $aspectRatio = null,
        float $tolerance = 0.02,
    ): array {
        if ($aspectRatio !== null && (! is_finite($aspectRatio) || $aspectRatio <= 0.0)) {
            throw new InvalidArgumentException('Aspect ratio must be a positive finite number.');
        }

        if (! is_finite($tolerance) || $tolerance < 0.0) {
            throw new InvalidArgumentException('Aspect ratio tolerance must be a non-negative finite number.');
        }

        if ($minWidth !== null && $minWidth < 0) {
            throw new InvalidArgumentException('Minimum image width must be non-negative.');
        }

        if ($minHeight !== null && $minHeight < 0) {
            throw new InvalidArgumentException('Minimum image height must be non-negative.');
        }

        if ($filePath === '' || ! is_file($filePath) || ! is_readable($filePath)) {
            throw FormValidationException::withMessages([
                'file' => ['The uploaded file is not a valid image.'],
            ]);
        }

        $info = @getimagesize($filePath);
        if (! is_array($info) || $info[0] <= 0 || $info[1] <= 0) {
            throw FormValidationException::withMessages([
                'file' => ['The uploaded file is not a valid raster image.'],
            ]);
        }

        $width = $info[0];
        $height = $info[1];
        $mime = $info['mime'] !== ''
            ? strtolower(trim($info['mime']))
            : 'application/octet-stream';

        if ($mime === 'image/svg+xml') {
            throw FormValidationException::withMessages([
                'file' => ['The uploaded file is not a valid raster image.'],
            ]);
        }

        if ($this->exceedsDimensionLimits($width, $height)) {
            throw FormValidationException::withMessages([
                'file' => ['The image dimensions exceed the maximum allowed size.'],
            ]);
        }

        $effectiveMinWidth = $minWidth ?? 0;
        $effectiveMinHeight = $minHeight ?? 0;
        if (($effectiveMinWidth > 0 && $width < $effectiveMinWidth) || ($effectiveMinHeight > 0 && $height < $effectiveMinHeight)) {
            $message = match (true) {
                $effectiveMinWidth > 0 && $effectiveMinHeight > 0 => "The image must be at least {$effectiveMinWidth}x{$effectiveMinHeight} pixels.",
                $effectiveMinWidth > 0 => "The image width must be at least {$effectiveMinWidth} pixels.",
                default => "The image height must be at least {$effectiveMinHeight} pixels.",
            };

            throw FormValidationException::withMessages([
                'file' => [$message],
            ]);
        }

        $ratio = $width / $height;
        if ($aspectRatio !== null) {
            $relativeDifference = abs($ratio - $aspectRatio) / $aspectRatio;
            if ($relativeDifference > $tolerance) {
                $label = $this->formatAspectRatio($aspectRatio);

                throw FormValidationException::withMessages([
                    'file' => [$this->aspectRatioMessage($label)],
                ]);
            }
        }

        return [
            'width' => $width,
            'height' => $height,
            'mime' => $mime,
            'ratio' => $ratio,
        ];
    }

    /**
     * Optionally resize, strip EXIF/ancillary metadata, and convert a raster image to WebP when `ext-gd` is available.
     *
     * When transformed, the processed bytes are written to a new temporary file returned in `path`;
     * callers are responsible for moving or deleting that temporary file once persisted.
     *
     * @return array{
     *     path: string,
     *     width: int,
     *     height: int,
     *     mime: string,
     *     size: int,
     *     transformed: bool,
     *     exifStripped: bool,
     *     convertedToWebp: bool,
     *     extension: string,
     * }
     */
    public function process(
        string $sourcePath,
        ?int $maxWidth = null,
        ?int $maxHeight = null,
        bool $convertToWebp = false,
        int $webpQuality = 85,
        bool $stripExif = true,
    ): array {
        if ($sourcePath === '' || ! is_file($sourcePath) || ! is_readable($sourcePath)) {
            throw new InvalidArgumentException('Source image file does not exist or is not readable.');
        }

        $info = @getimagesize($sourcePath);
        if (! is_array($info) || $info[0] <= 0 || $info[1] <= 0) {
            throw FormValidationException::withMessages([
                'file' => ['The uploaded file is not a valid raster image.'],
            ]);
        }

        $originalWidth = $info[0];
        $originalHeight = $info[1];
        $originalMime = $info['mime'] !== ''
            ? strtolower(trim($info['mime']))
            : 'application/octet-stream';
        $originalSize = (int) (filesize($sourcePath) ?: 0);

        if ($this->exceedsDimensionLimits($originalWidth, $originalHeight)) {
            throw FormValidationException::withMessages([
                'file' => ['The image dimensions exceed the maximum allowed pixel count.'],
            ]);
        }

        $untouched = [
            'path' => $sourcePath,
            'width' => $originalWidth,
            'height' => $originalHeight,
            'mime' => $originalMime,
            'size' => $originalSize,
            'transformed' => false,
            'exifStripped' => false,
            'convertedToWebp' => false,
            'extension' => $this->extensionForMime($originalMime, $sourcePath),
        ];

        if (! $this->isGdAvailable() || ! in_array($originalMime, self::SUPPORTED_RASTER_MIMES, true)) {
            return $untouched;
        }

        if ($originalMime === 'image/gif' && $this->isAnimatedGif($sourcePath)) {
            return $untouched;
        }

        $clampedQuality = max(1, min(100, $webpQuality));
        $clampedMaxWidth = $maxWidth !== null ? max(1, min(self::MAX_DIMENSION, $maxWidth)) : null;
        $clampedMaxHeight = $maxHeight !== null ? max(1, min(self::MAX_DIMENSION, $maxHeight)) : null;

        [$targetWidth, $targetHeight] = $this->calculateTargetDimensions(
            $originalWidth,
            $originalHeight,
            $clampedMaxWidth,
            $clampedMaxHeight,
        );

        $needsResize = $targetWidth !== $originalWidth || $targetHeight !== $originalHeight;
        $canWebp = $convertToWebp && $this->isWebpSupported();
        $needsWebp = $canWebp && $originalMime !== 'image/webp';
        $needsExifStrip = $stripExif && in_array($originalMime, ['image/jpeg', 'image/png', 'image/webp'], true);

        if (! $needsResize && ! $needsWebp && ! $needsExifStrip) {
            return $untouched;
        }

        $rawBytes = file_get_contents($sourcePath);
        if (! is_string($rawBytes) || $rawBytes === '') {
            throw FormValidationException::withMessages([
                'file' => ['The uploaded image could not be read.'],
            ]);
        }

        $sourceImage = @imagecreatefromstring($rawBytes);
        unset($rawBytes);
        if (! $sourceImage instanceof GdImage) {
            throw FormValidationException::withMessages([
                'file' => ['The uploaded image could not be decoded.'],
            ]);
        }

        $targetMime = $canWebp ? 'image/webp' : $originalMime;
        $safeTargetWidth = max(1, $targetWidth);
        $safeTargetHeight = max(1, $targetHeight);

        if (! $needsResize) {
            if ($targetMime === 'image/webp' && ! imageistruecolor($sourceImage) && ! imagepalettetotruecolor($sourceImage)) {
                throw new RuntimeException('Failed to convert palette image to truecolor.');
            }

            if (in_array($targetMime, ['image/png', 'image/webp'], true)) {
                imagealphablending($sourceImage, false);
                imagesavealpha($sourceImage, true);
            } elseif ($targetMime === 'image/gif' && ! imageistruecolor($sourceImage)) {
                $transparentIndex = imagecolortransparent($sourceImage);
                if ($transparentIndex >= 0 && $transparentIndex < imagecolorstotal($sourceImage)) {
                    imagecolortransparent($sourceImage, $transparentIndex);
                }
            }

            $imageToEncode = $sourceImage;
        } else {
            $destinationImage = imagecreatetruecolor($safeTargetWidth, $safeTargetHeight);
            if (! $destinationImage instanceof GdImage) {
                throw new RuntimeException('Failed to allocate destination image buffer.');
            }

            if (in_array($targetMime, ['image/png', 'image/webp'], true)) {
                imagealphablending($destinationImage, false);
                imagesavealpha($destinationImage, true);
                $transparent = imagecolorallocatealpha($destinationImage, 0, 0, 0, 127);
                if ($transparent !== false) {
                    imagefilledrectangle($destinationImage, 0, 0, $safeTargetWidth, $safeTargetHeight, $transparent);
                }
            } elseif ($targetMime === 'image/gif') {
                imagealphablending($destinationImage, false);
                $transparentIndex = imagecolortransparent($sourceImage);
                if ($transparentIndex >= 0 && $transparentIndex < imagecolorstotal($sourceImage)) {
                    $transparentColor = imagecolorsforindex($sourceImage, $transparentIndex);
                    $destTransparent = imagecolorallocate(
                        $destinationImage,
                        max(0, min(255, $transparentColor['red'])),
                        max(0, min(255, $transparentColor['green'])),
                        max(0, min(255, $transparentColor['blue'])),
                    );
                    if ($destTransparent !== false) {
                        imagefill($destinationImage, 0, 0, $destTransparent);
                        imagecolortransparent($destinationImage, $destTransparent);
                    }
                }
            }

            $resampled = imagecopyresampled(
                $destinationImage,
                $sourceImage,
                0,
                0,
                0,
                0,
                $safeTargetWidth,
                $safeTargetHeight,
                max(1, $originalWidth),
                max(1, $originalHeight),
            );
            unset($sourceImage);
            if (! $resampled) {
                throw new RuntimeException('Failed to resample uploaded image.');
            }

            $imageToEncode = $destinationImage;
        }

        $outputPath = tempnam(sys_get_temp_dir(), 'fbimg_');
        if ($outputPath === false) {
            throw new RuntimeException('Failed to allocate a temporary file for image processing.');
        }

        try {
            $encoded = $this->encodeImage($imageToEncode, $outputPath, $targetMime, $clampedQuality);
        } catch (Throwable $exception) {
            @unlink($outputPath);

            throw $exception;
        }

        if (! $encoded) {
            @unlink($outputPath);

            throw new RuntimeException("Failed to encode processed image as [{$targetMime}].");
        }

        clearstatcache(true, $outputPath);

        return [
            'path' => $outputPath,
            'width' => $safeTargetWidth,
            'height' => $safeTargetHeight,
            'mime' => $targetMime,
            'size' => (int) (filesize($outputPath) ?: 0),
            'transformed' => true,
            'exifStripped' => $stripExif,
            'convertedToWebp' => $targetMime === 'image/webp' && $originalMime !== 'image/webp',
            'extension' => $this->extensionForMime($targetMime, $sourcePath),
        ];
    }

    public function isGdAvailable(): bool
    {
        return extension_loaded('gd') && function_exists('imagecreatefromstring');
    }

    public function isWebpSupported(): bool
    {
        return $this->isGdAvailable() && function_exists('imagewebp');
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function calculateTargetDimensions(
        int $originalWidth,
        int $originalHeight,
        ?int $maxWidth,
        ?int $maxHeight,
    ): array {
        $scale = 1.0;

        if ($maxWidth !== null && $originalWidth > $maxWidth) {
            $scale = min($scale, $maxWidth / $originalWidth);
        }

        if ($maxHeight !== null && $originalHeight > $maxHeight) {
            $scale = min($scale, $maxHeight / $originalHeight);
        }

        if ($scale >= 1.0) {
            return [$originalWidth, $originalHeight];
        }

        $targetWidth = max(1, (int) round($originalWidth * $scale));
        $targetHeight = max(1, (int) round($originalHeight * $scale));

        if ($maxWidth !== null) {
            $targetWidth = min($maxWidth, $targetWidth);
        }

        if ($maxHeight !== null) {
            $targetHeight = min($maxHeight, $targetHeight);
        }

        return [$targetWidth, $targetHeight];
    }

    private function encodeImage(GdImage $image, string $outputPath, string $targetMime, int $quality): bool
    {
        return match ($targetMime) {
            'image/webp' => function_exists('imagewebp') && imagewebp($image, $outputPath, $quality),
            'image/jpeg' => function_exists('imagejpeg') && imagejpeg($image, $outputPath, $quality),
            'image/png' => function_exists('imagepng') && imagepng($image, $outputPath, 6),
            'image/gif' => function_exists('imagegif') && imagegif($image, $outputPath),
            default => false,
        };
    }

    private function exceedsDimensionLimits(int $width, int $height): bool
    {
        return $width > self::MAX_DIMENSION
            || $height > self::MAX_DIMENSION
            || $width > intdiv(self::MAX_PIXELS, max(1, $height));
    }

    private function isAnimatedGif(string $filePath): bool
    {
        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            return false;
        }

        $chunkSize = 65_536;
        $maxScanBytes = 4_194_304;
        $bytesRead = 0;
        $overlap = '';
        $count = 0;

        try {
            while (! feof($handle) && $bytesRead < $maxScanBytes) {
                $toRead = min($chunkSize, $maxScanBytes - $bytesRead);
                $chunk = fread($handle, $toRead);
                if (! is_string($chunk) || $chunk === '') {
                    break;
                }

                $bytesRead += strlen($chunk);
                $buffer = $overlap.$chunk;
                $atEnd = feof($handle) || $bytesRead >= $maxScanBytes;
                $scanLimit = $atEnd ? strlen($buffer) : max(0, strlen($buffer) - 9);

                $matches = [];
                if (preg_match_all('/\x21\xF9\x04.{4}\x00[\x2C\x21]/s', $buffer, $matches, PREG_OFFSET_CAPTURE) > 0) {
                    foreach ($matches[0] as $match) {
                        if ($match[1] < $scanLimit) {
                            $count++;
                            if ($count >= 2) {
                                return true;
                            }
                        }
                    }
                }

                $overlap = substr($buffer, $scanLimit);
            }

            if ($bytesRead >= $maxScanBytes) {
                return ! feof($handle);
            }
        } finally {
            fclose($handle);
        }

        return false;
    }

    private function aspectRatioMessage(string $label): string
    {
        $key = 'form-builder::form-builder.errors.image_aspect_ratio';
        $translated = trans($key, ['ratio' => $label]);

        return is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : "The image aspect ratio must be {$label}.";
    }

    private function formatAspectRatio(float $aspectRatio): string
    {
        foreach (self::COMMON_RATIOS as $label => $value) {
            if (abs($aspectRatio - $value) <= 0.001) {
                return $label;
            }
        }

        return rtrim(rtrim(number_format($aspectRatio, 2, '.', ''), '0'), '.');
    }

    private function extensionForMime(string $mime, string $sourcePath): string
    {
        return match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION)),
        };
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Media;

use Eidos\Forms\Contracts\AnnotationRendererContract;
use Eidos\Forms\Enums\AnnotationTool;
use Eidos\Forms\Exceptions\AnnotationRenderFailedException;
use Eidos\Forms\Validation\Rules\ValidAnnotationLayer;
use GdImage;
use Throwable;

final class GdAnnotationRenderer implements AnnotationRendererContract
{
    public const int DEFAULT_MAX_PIXELS = 50_000_000;

    public const int DEFAULT_MAX_DIMENSION = 16_384;

    public const int DEFAULT_MAX_BLUR_PIXELS = 25_000_000;

    private const int MIN_BLUR_BLOCK_SIZE = 16;

    private const int BLUR_PASSES = 3;

    public function __construct(
        private readonly int $maxPixels = self::DEFAULT_MAX_PIXELS,
        private readonly int $maxDimension = self::DEFAULT_MAX_DIMENSION,
        private readonly int $maxBlurPixels = self::DEFAULT_MAX_BLUR_PIXELS,
    ) {}

    public function render(
        string $sourcePath,
        array $layer,
        string $format = 'image/webp',
        float $quality = 0.9,
        ?string $fontPath = null,
    ): array {
        if ($sourcePath === '' || ! is_file($sourcePath) || ! is_readable($sourcePath)) {
            throw AnnotationRenderFailedException::invalidImage();
        }

        // Pre-decode decompression-bomb check BEFORE calling GD decode.
        $info = @getimagesize($sourcePath);
        if (! is_array($info) || $info[0] <= 0 || $info[1] <= 0) {
            throw AnnotationRenderFailedException::invalidImage();
        }

        $rawWidth = $info[0];
        $rawHeight = $info[1];
        $sourceMime = strtolower(trim($info['mime']));

        if ($sourceMime === 'image/svg+xml') {
            throw AnnotationRenderFailedException::invalidImage('SVG images cannot be annotated.');
        }

        $this->assertDimensionLimits($rawWidth, $rawHeight);

        if (! extension_loaded('gd') || ! function_exists('imagecreatefromstring')) {
            throw AnnotationRenderFailedException::missingDependency('The ext-gd extension is required to render annotations.');
        }

        // Compute post-orientation dimensions for shape clamping & aggregate blur cap BEFORE decode.
        $orientation = $this->readExifOrientation($sourcePath, $sourceMime);
        $orientedWidth = in_array($orientation, [5, 6, 7, 8], true) ? $rawHeight : $rawWidth;
        $orientedHeight = in_array($orientation, [5, 6, 7, 8], true) ? $rawWidth : $rawHeight;

        $normalizedLayer = ValidAnnotationLayer::normalizeLayer($layer, $orientedWidth, $orientedHeight);
        $shapes = $normalizedLayer['shapes'];

        // Pre-decode aggregate blur/pixelate pixel budget cap across up to 500 shapes (never silently skip).
        $this->assertBlurPixelBudget($shapes);

        $rawBytes = @file_get_contents($sourcePath);
        if (! is_string($rawBytes) || $rawBytes === '') {
            throw AnnotationRenderFailedException::invalidImage();
        }

        $decoded = @imagecreatefromstring($rawBytes);
        unset($rawBytes);

        if (! $decoded instanceof GdImage) {
            throw AnnotationRenderFailedException::invalidImage('The source image could not be decoded.');
        }

        $oriented = $this->applyExifOrientation($decoded, $orientation);
        unset($decoded);
        $canvasWidth = max(1, imagesx($oriented));
        $canvasHeight = max(1, imagesy($oriented));
        $targetMime = $this->normalizeOutputMime($format);

        if (imageistruecolor($oriented)) {
            // Reuse truecolor GD buffer directly to avoid doubling peak RAM (~400 MB -> ~200 MB at 50 MP).
            $canvas = $oriented;
            if (in_array($targetMime, ['image/png', 'image/webp'], true)) {
                imagealphablending($canvas, false);
                imagesavealpha($canvas, true);
            }
        } else {
            $canvas = imagecreatetruecolor($canvasWidth, $canvasHeight);
            if (! $canvas instanceof GdImage) {
                unset($oriented);

                throw AnnotationRenderFailedException::renderError('buffer_allocation_failed', 'Failed to allocate annotation canvas.');
            }

            if (in_array($targetMime, ['image/png', 'image/webp'], true)) {
                imagealphablending($canvas, false);
                imagesavealpha($canvas, true);
            }

            imagecopy($canvas, $oriented, 0, 0, 0, 0, $canvasWidth, $canvasHeight);
            unset($oriented);
        }

        $shapeCounts = ValidAnnotationLayer::shapeCounts($normalizedLayer);
        $hasDestructive = ValidAnnotationLayer::hasDestructiveShapes($normalizedLayer);

        foreach ($shapes as $shape) {
            $type = is_string($shape['type'] ?? null) ? $shape['type'] : '';

            match ($type) {
                AnnotationTool::Blur->value => $this->applyBlur($canvas, $shape, $canvasWidth, $canvasHeight),
                AnnotationTool::Redact->value => $this->applyRedact($canvas, $shape),
                AnnotationTool::Highlight->value => $this->applyHighlight($canvas, $shape),
                AnnotationTool::Rectangle->value => $this->applyRectangle($canvas, $shape),
                AnnotationTool::Ellipse->value => $this->applyEllipse($canvas, $shape),
                AnnotationTool::Arrow->value => $this->applyArrow($canvas, $shape),
                AnnotationTool::Pen->value => $this->applyPen($canvas, $shape),
                AnnotationTool::Text->value => $this->applyText($canvas, $shape, $fontPath),
                default => null,
            };
        }

        $outputPath = tempnam(sys_get_temp_dir(), 'fbann_');
        if ($outputPath === false) {
            unset($canvas);

            throw AnnotationRenderFailedException::renderError('temp_allocation_failed', 'Failed to allocate output temp file.');
        }

        $clampedQuality = max(1, min(100, (int) round(max(0.01, min(1.0, $quality)) * 100)));

        try {
            $encoded = $this->encodeCanvas($canvas, $outputPath, $targetMime, $clampedQuality);
        } catch (Throwable $exception) {
            @unlink($outputPath);
            unset($canvas);

            throw AnnotationRenderFailedException::renderError('encode_failed', 'Failed to encode annotated image.', $exception);
        }

        unset($canvas);

        if (! $encoded) {
            @unlink($outputPath);

            throw AnnotationRenderFailedException::renderError('encode_failed', "Failed to encode annotated image as [{$targetMime}].");
        }

        clearstatcache(true, $outputPath);
        $size = (int) (filesize($outputPath) ?: 0);

        return [
            'path' => $outputPath,
            'width' => $canvasWidth,
            'height' => $canvasHeight,
            'mime' => $targetMime,
            'size' => $size,
            'extension' => $this->extensionForMime($targetMime),
            'shapeCounts' => $shapeCounts,
            'redacted' => $hasDestructive,
        ];
    }

    private function assertDimensionLimits(int $width, int $height): void
    {
        if (
            $width > $this->maxDimension
            || $height > $this->maxDimension
            || $width > intdiv($this->maxPixels, max(1, $height))
        ) {
            throw AnnotationRenderFailedException::imageLimitsExceeded(
                $width,
                $height,
                $this->maxPixels,
                $this->maxDimension,
            );
        }
    }

    /**
     * @param  list<array<string, mixed>>  $shapes
     */
    private function assertBlurPixelBudget(array $shapes): void
    {
        $remaining = max(0, $this->maxBlurPixels);
        $aggregate = 0;

        foreach ($shapes as $shape) {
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
                throw AnnotationRenderFailedException::blurBudgetExceeded($this->maxBlurPixels + 1, $this->maxBlurPixels);
            }

            $area = $w * $h;
            $aggregate += $area;
            $remaining -= $area;
        }
    }

    /**
     * @param  array<string, mixed>  $shape
     */
    private function applyBlur(GdImage $canvas, array $shape, int $canvasWidth, int $canvasHeight): void
    {
        $rect = $this->extractRect($shape);
        if ($rect === null) {
            return;
        }

        [$x, $y, $w, $h] = $rect;
        $x = max(0, min($canvasWidth - 1, $x));
        $y = max(0, min($canvasHeight - 1, $y));
        $w = max(1, min($canvasWidth - $x, $w));
        $h = max(1, min($canvasHeight - $y, $h));

        $region = imagecreatetruecolor($w, $h);
        if (! $region instanceof GdImage) {
            throw AnnotationRenderFailedException::renderError('blur_failed', 'Failed to allocate blur region buffer.');
        }

        imagecopy($region, $canvas, 0, 0, $x, $y, $w, $h);

        $rawStrength = is_int($shape['strength'] ?? null) || is_float($shape['strength'] ?? null)
            ? (int) round((float) $shape['strength'])
            : 24;
        $blockSize = max(self::MIN_BLUR_BLOCK_SIZE, min(64, $rawStrength));

        // Pixelate first (minimum 16px block) then Gaussian blur to resist simple deconvolution.
        imagefilter($region, IMG_FILTER_PIXELATE, $blockSize, true);
        for ($pass = 0; $pass < self::BLUR_PASSES; $pass++) {
            imagefilter($region, IMG_FILTER_GAUSSIAN_BLUR);
        }

        imagealphablending($canvas, false);
        imagecopy($canvas, $region, $x, $y, 0, 0, $w, $h);
        unset($region);
    }

    /**
     * @param  array<string, mixed>  $shape
     */
    private function applyRedact(GdImage $canvas, array $shape): void
    {
        $rect = $this->extractRect($shape);
        if ($rect === null) {
            return;
        }

        [$x, $y, $w, $h] = $rect;
        [$r, $g, $b] = $this->parseHexColor(is_string($shape['color'] ?? null) ? $shape['color'] : '#000000');

        imagealphablending($canvas, false);
        $color = imagecolorallocate($canvas, $r, $g, $b);
        if ($color === false) {
            return;
        }

        imagefilledrectangle($canvas, $x, $y, $x + $w - 1, $y + $h - 1, $color);
    }

    /**
     * @param  array<string, mixed>  $shape
     */
    private function applyHighlight(GdImage $canvas, array $shape): void
    {
        $rect = $this->extractRect($shape);
        if ($rect === null) {
            return;
        }

        [$x, $y, $w, $h] = $rect;
        [$r, $g, $b] = $this->parseHexColor(is_string($shape['color'] ?? null) ? $shape['color'] : '#f59e0b');
        $opacity = is_int($shape['opacity'] ?? null) || is_float($shape['opacity'] ?? null)
            ? max(0.1, min(0.8, (float) $shape['opacity']))
            : 0.35;
        $alpha = max(0, min(127, (int) round((1.0 - $opacity) * 127.0)));

        imagealphablending($canvas, true);
        $color = imagecolorallocatealpha($canvas, $r, $g, $b, $alpha);
        if ($color === false) {
            return;
        }

        imagefilledrectangle($canvas, $x, $y, $x + $w - 1, $y + $h - 1, $color);
    }

    /**
     * @param  array<string, mixed>  $shape
     */
    private function applyRectangle(GdImage $canvas, array $shape): void
    {
        $rect = $this->extractRect($shape);
        if ($rect === null) {
            return;
        }

        [$x, $y, $w, $h] = $rect;
        imagealphablending($canvas, true);

        if (is_string($shape['fill'] ?? null) && $shape['fill'] !== '') {
            [$fr, $fg, $fb] = $this->parseHexColor($shape['fill']);
            $fillColor = imagecolorallocate($canvas, $fr, $fg, $fb);
            if ($fillColor !== false) {
                imagefilledrectangle($canvas, $x, $y, $x + $w - 1, $y + $h - 1, $fillColor);
            }
        }

        [$sr, $sg, $sb] = $this->parseHexColor(is_string($shape['stroke'] ?? null) ? $shape['stroke'] : '#e11d48');
        $strokeColor = imagecolorallocate($canvas, $sr, $sg, $sb);
        if ($strokeColor === false) {
            return;
        }

        $thickness = $this->strokeWidth($shape);
        imagesetthickness($canvas, $thickness);
        imagerectangle($canvas, $x, $y, $x + $w - 1, $y + $h - 1, $strokeColor);
        imagesetthickness($canvas, 1);
    }

    /**
     * @param  array<string, mixed>  $shape
     */
    private function applyEllipse(GdImage $canvas, array $shape): void
    {
        $rect = $this->extractRect($shape);
        if ($rect === null) {
            return;
        }

        [$x, $y, $w, $h] = $rect;
        $cx = $x + intdiv($w, 2);
        $cy = $y + intdiv($h, 2);
        imagealphablending($canvas, true);

        if (is_string($shape['fill'] ?? null) && $shape['fill'] !== '') {
            [$fr, $fg, $fb] = $this->parseHexColor($shape['fill']);
            $fillColor = imagecolorallocate($canvas, $fr, $fg, $fb);
            if ($fillColor !== false) {
                imagefilledellipse($canvas, $cx, $cy, $w, $h, $fillColor);
            }
        }

        [$sr, $sg, $sb] = $this->parseHexColor(is_string($shape['stroke'] ?? null) ? $shape['stroke'] : '#e11d48');
        $strokeColor = imagecolorallocate($canvas, $sr, $sg, $sb);
        if ($strokeColor === false) {
            return;
        }

        imagesetthickness($canvas, $this->strokeWidth($shape));
        imageellipse($canvas, $cx, $cy, $w, $h, $strokeColor);
        imagesetthickness($canvas, 1);
    }

    /**
     * @param  array<string, mixed>  $shape
     */
    private function applyArrow(GdImage $canvas, array $shape): void
    {
        $points = is_array($shape['points'] ?? null) ? $shape['points'] : null;
        if ($points === null || count($points) !== 4) {
            return;
        }

        $x1 = (int) ($points[0] ?? 0);
        $y1 = (int) ($points[1] ?? 0);
        $x2 = (int) ($points[2] ?? 0);
        $y2 = (int) ($points[3] ?? 0);

        [$r, $g, $b] = $this->parseHexColor(is_string($shape['stroke'] ?? null) ? $shape['stroke'] : '#e11d48');
        $color = imagecolorallocate($canvas, $r, $g, $b);
        if ($color === false) {
            return;
        }

        imagealphablending($canvas, true);
        $thickness = $this->strokeWidth($shape);
        imagesetthickness($canvas, $thickness);
        imageline($canvas, $x1, $y1, $x2, $y2, $color);
        imagesetthickness($canvas, 1);

        $angle = atan2($y2 - $y1, $x2 - $x1);
        $headLength = max(12.0, $thickness * 3.0);
        $wingAngle = 0.5;

        $leftX = (int) round($x2 - $headLength * cos($angle - $wingAngle));
        $leftY = (int) round($y2 - $headLength * sin($angle - $wingAngle));
        $rightX = (int) round($x2 - $headLength * cos($angle + $wingAngle));
        $rightY = (int) round($y2 - $headLength * sin($angle + $wingAngle));

        imagefilledpolygon($canvas, [$x2, $y2, $leftX, $leftY, $rightX, $rightY], $color);
    }

    /**
     * @param  array<string, mixed>  $shape
     */
    private function applyPen(GdImage $canvas, array $shape): void
    {
        $points = is_array($shape['points'] ?? null) ? $shape['points'] : null;
        if ($points === null || count($points) < 2 || (count($points) % 2) !== 0) {
            return;
        }

        [$r, $g, $b] = $this->parseHexColor(is_string($shape['stroke'] ?? null) ? $shape['stroke'] : '#2563eb');
        $color = imagecolorallocate($canvas, $r, $g, $b);
        if ($color === false) {
            return;
        }

        imagealphablending($canvas, true);
        $thickness = $this->strokeWidth($shape);
        imagesetthickness($canvas, $thickness);

        $count = count($points);
        if ($count === 2) {
            imagefilledellipse($canvas, (int) ($points[0] ?? 0), (int) ($points[1] ?? 0), $thickness, $thickness, $color);
        } else {
            for ($i = 0; $i < $count - 2; $i += 2) {
                imageline(
                    $canvas,
                    (int) ($points[$i] ?? 0),
                    (int) ($points[$i + 1] ?? 0),
                    (int) ($points[$i + 2] ?? 0),
                    (int) ($points[$i + 3] ?? 0),
                    $color,
                );
            }
        }

        imagesetthickness($canvas, 1);
    }

    /**
     * @param  array<string, mixed>  $shape
     */
    private function applyText(GdImage $canvas, array $shape, ?string $fontPath): void
    {
        $rawText = is_string($shape['text'] ?? null) ? $shape['text'] : '';
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', $rawText) ?? '';
        if ($text === '') {
            return;
        }

        $x = (int) ($shape['x'] ?? 0);
        $y = (int) ($shape['y'] ?? 0);
        $fontSize = is_int($shape['fontSize'] ?? null) || is_float($shape['fontSize'] ?? null)
            ? max(8, min(512, (int) round((float) $shape['fontSize'])))
            : 24;

        [$tr, $tg, $tb] = $this->parseHexColor(is_string($shape['color'] ?? null) ? $shape['color'] : '#111827');
        $textColor = imagecolorallocate($canvas, $tr, $tg, $tb);
        if ($textColor === false) {
            return;
        }

        imagealphablending($canvas, true);

        $useTtf = $fontPath !== null
            && $fontPath !== ''
            && is_file($fontPath)
            && function_exists('imagettftext')
            && function_exists('imagettfbbox');

        if ($useTtf) {
            $bbox = @imagettfbbox($fontSize, 0, $fontPath, $text);
            if (is_array($bbox) && is_string($shape['background'] ?? null) && $shape['background'] !== '') {
                [$br, $bg, $bb] = $this->parseHexColor($shape['background']);
                $bgColor = imagecolorallocate($canvas, $br, $bg, $bb);
                if ($bgColor !== false) {
                    $padding = max(4, intdiv($fontSize, 6));
                    $minX = min($bbox[0], $bbox[2], $bbox[4], $bbox[6]) + $x - $padding;
                    $maxX = max($bbox[0], $bbox[2], $bbox[4], $bbox[6]) + $x + $padding;
                    $minY = min($bbox[1], $bbox[3], $bbox[5], $bbox[7]) + $y - $padding;
                    $maxY = max($bbox[1], $bbox[3], $bbox[5], $bbox[7]) + $y + $padding;
                    imagefilledrectangle($canvas, $minX, $minY, $maxX, $maxY, $bgColor);
                }
            }

            @imagettftext($canvas, $fontSize, 0, $x, $y, $textColor, $fontPath, $text);

            return;
        }

        $gdFont = 5;
        $charWidth = imagefontwidth($gdFont);
        $charHeight = imagefontheight($gdFont);
        if (is_string($shape['background'] ?? null) && $shape['background'] !== '') {
            [$br, $bg, $bb] = $this->parseHexColor($shape['background']);
            $bgColor = imagecolorallocate($canvas, $br, $bg, $bb);
            if ($bgColor !== false) {
                $pad = 4;
                imagefilledrectangle(
                    $canvas,
                    max(0, $x - $pad),
                    max(0, $y - $pad),
                    $x + (strlen($text) * $charWidth) + $pad,
                    $y + $charHeight + $pad,
                    $bgColor,
                );
            }
        }

        imagestring($canvas, $gdFont, $x, $y, $text, $textColor);
    }

    private function readExifOrientation(string $path, string $mime): int
    {
        if ($mime !== 'image/jpeg' || ! function_exists('exif_read_data')) {
            return 1;
        }

        $exif = @exif_read_data($path);
        if (! is_array($exif)) {
            return 1;
        }

        $orientation = $exif['Orientation'] ?? 1;

        return is_int($orientation) && $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    private function applyExifOrientation(GdImage $image, int $orientation): GdImage
    {
        return match ($orientation) {
            2 => $this->flipImage($image, IMG_FLIP_HORIZONTAL),
            3 => $this->rotateImage($image, 180),
            4 => $this->flipImage($image, IMG_FLIP_VERTICAL),
            5 => $this->flipImage($this->rotateImage($image, 270), IMG_FLIP_HORIZONTAL),
            6 => $this->rotateImage($image, 270),
            7 => $this->flipImage($this->rotateImage($image, 90), IMG_FLIP_HORIZONTAL),
            8 => $this->rotateImage($image, 90),
            default => $image,
        };
    }

    private function rotateImage(GdImage $image, int $degrees): GdImage
    {
        $rotated = @imagerotate($image, $degrees, 0);
        if ($rotated instanceof GdImage) {
            unset($image);

            return $rotated;
        }

        return $image;
    }

    private function flipImage(GdImage $image, int $mode): GdImage
    {
        imageflip($image, $mode);

        return $image;
    }

    private function encodeCanvas(GdImage $canvas, string $outputPath, string $mime, int $quality): bool
    {
        return match ($mime) {
            'image/webp' => function_exists('imagewebp') && imagewebp($canvas, $outputPath, $quality),
            'image/png' => function_exists('imagepng') && imagepng($canvas, $outputPath, 6),
            'image/jpeg' => function_exists('imagejpeg') && imagejpeg($canvas, $outputPath, $quality),
            default => false,
        };
    }

    private function normalizeOutputMime(string $format): string
    {
        $lower = strtolower(trim($format));

        return match ($lower) {
            'image/png', 'png' => 'image/png',
            'image/jpeg', 'image/jpg', 'jpeg', 'jpg' => 'image/jpeg',
            'image/webp', 'webp' => function_exists('imagewebp') ? 'image/webp' : 'image/png',
            default => function_exists('imagewebp') ? 'image/webp' : 'image/png',
        };
    }

    private function extensionForMime(string $mime): string
    {
        return match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'png',
        };
    }

    /**
     * @param  array<string, mixed>  $shape
     * @return array{0: int, 1: int, 2: int, 3: int}|null
     */
    private function extractRect(array $shape): ?array
    {
        $rect = is_array($shape['rect'] ?? null) ? $shape['rect'] : null;
        if ($rect === null || count($rect) !== 4) {
            return null;
        }

        $x = max(0, (int) ($rect[0] ?? 0));
        $y = max(0, (int) ($rect[1] ?? 0));
        $w = (int) ($rect[2] ?? 0);
        $h = (int) ($rect[3] ?? 0);

        if ($w <= 0 || $h <= 0) {
            return null;
        }

        return [$x, $y, $w, $h];
    }

    /**
     * @param  array<string, mixed>  $shape
     */
    private function strokeWidth(array $shape): int
    {
        $raw = $shape['strokeWidth'] ?? 4;
        if (is_int($raw) || is_float($raw)) {
            return max(1, min(128, (int) round((float) $raw)));
        }

        return 4;
    }

    /**
     * @return array{0: int<0, 255>, 1: int<0, 255>, 2: int<0, 255>}
     */
    private function parseHexColor(string $hex): array
    {
        $trimmed = ltrim(trim($hex), '#');
        if (preg_match('/^[0-9a-fA-F]{6}$/', $trimmed) !== 1) {
            return [0, 0, 0];
        }

        return [
            max(0, min(255, (int) hexdec(substr($trimmed, 0, 2)))),
            max(0, min(255, (int) hexdec(substr($trimmed, 2, 2)))),
            max(0, min(255, (int) hexdec(substr($trimmed, 4, 2)))),
        ];
    }
}

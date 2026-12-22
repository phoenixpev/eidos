<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation\Rules;

use Closure;
use Eidos\Forms\Enums\AnnotationTool;
use Illuminate\Contracts\Validation\ValidationRule;

final class ValidAnnotationLayer implements ValidationRule
{
    public const int HARD_MAX_SHAPES = 500;

    public const int DEFAULT_MAX_SHAPES = 200;

    public const int DEFAULT_MAX_LAYER_BYTES = 262_144;

    public const int MAX_PEN_POINTS = 10_000;

    public const int MAX_SHAPE_ID_LENGTH = 32;

    public const int MAX_TEXT_LENGTH = 200;

    /** @var list<string> */
    public const array DEFAULT_COLORS = [
        '#e11d48',
        '#f59e0b',
        '#16a34a',
        '#2563eb',
        '#111827',
        '#ffffff',
        '#000000',
    ];

    /** @var list<AnnotationTool> */
    private readonly array $tools;

    /** @var list<string> */
    private readonly array $colors;

    private readonly int $maxShapes;

    private readonly int $maxLayerBytes;

    /**
     * @param  list<AnnotationTool|string>|null  $tools
     * @param  list<string>|null  $colors
     */
    public function __construct(
        ?array $tools = null,
        ?array $colors = null,
        int $maxShapes = self::DEFAULT_MAX_SHAPES,
        private readonly ?int $expectedWidth = null,
        private readonly ?int $expectedHeight = null,
        private readonly ?string $expectedSha256 = null,
        int $maxLayerBytes = self::DEFAULT_MAX_LAYER_BYTES,
    ) {
        if ($tools === null || $tools === []) {
            $this->tools = AnnotationTool::defaultTools();
        } else {
            $resolvedTools = [];
            foreach ($tools as $tool) {
                $enum = $tool instanceof AnnotationTool ? $tool : AnnotationTool::tryFrom(trim($tool));
                if ($enum !== null && ! in_array($enum, $resolvedTools, true)) {
                    $resolvedTools[] = $enum;
                }
            }
            $this->tools = $resolvedTools;
        }

        $palette = $colors !== null && $colors !== [] ? $colors : self::DEFAULT_COLORS;
        /** @var list<string> $normalizedColors */
        $normalizedColors = [];
        foreach ($palette as $color) {
            $lower = strtolower(trim($color));
            if (preg_match('/^#[0-9a-f]{6}$/', $lower) === 1 && ! in_array($lower, $normalizedColors, true)) {
                $normalizedColors[] = $lower;
            }
        }
        $this->colors = $normalizedColors;
        $this->maxShapes = max(1, min(self::HARD_MAX_SHAPES, $maxShapes));
        $this->maxLayerBytes = max(1, $maxLayerBytes);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            return;
        }

        if (! is_array($value)) {
            $fail("The {$attribute} must be a valid annotation layer object.");

            return;
        }

        try {
            $encoded = json_encode($value, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $fail("The {$attribute} contains unserializable data.");

            return;
        }

        if (strlen($encoded) > $this->maxLayerBytes) {
            $fail("The {$attribute} exceeds the maximum allowed size of {$this->maxLayerBytes} bytes.");

            return;
        }

        if (($value['version'] ?? null) !== 1) {
            $fail("The {$attribute} must specify version 1.");

            return;
        }

        $image = $value['image'] ?? null;
        if (! is_array($image)) {
            $fail("The {$attribute} must contain valid image metadata.");

            return;
        }

        $width = $image['width'] ?? null;
        $height = $image['height'] ?? null;
        $sha256 = $image['sha256'] ?? null;

        if (! is_int($width) || $width < 1 || ! is_int($height) || $height < 1) {
            $fail("The {$attribute} image dimensions must be positive integers.");

            return;
        }

        if (! is_string($sha256) || preg_match('/^[0-9a-fA-F]{64}$/', trim($sha256)) !== 1) {
            $fail("The {$attribute} image SHA-256 hash is invalid.");

            return;
        }

        if ($this->expectedWidth !== null && $width !== $this->expectedWidth) {
            $fail("The {$attribute} image width does not match the uploaded image.");

            return;
        }

        if ($this->expectedHeight !== null && $height !== $this->expectedHeight) {
            $fail("The {$attribute} image height does not match the uploaded image.");

            return;
        }

        if (
            $this->expectedSha256 !== null
            && $this->expectedSha256 !== ''
            && ! hash_equals(strtolower(trim($this->expectedSha256)), strtolower(trim($sha256)))
        ) {
            $fail("The {$attribute} does not match the uploaded image checksum.");

            return;
        }

        $shapes = $value['shapes'] ?? null;
        if (! is_array($shapes) || ! array_is_list($shapes)) {
            $fail("The {$attribute} shapes must be a list.");

            return;
        }

        if (count($shapes) > $this->maxShapes) {
            $fail("The {$attribute} cannot contain more than {$this->maxShapes} shapes.");

            return;
        }

        /** @var array<string, true> $seenIds */
        $seenIds = [];
        $allowedToolValues = array_map(static fn (AnnotationTool $tool): string => $tool->value, $this->tools);

        foreach ($shapes as $index => $shape) {
            if (! is_array($shape)) {
                $fail("Shape #{$index} in {$attribute} must be an object.");

                return;
            }

            $id = $shape['id'] ?? null;
            if (! is_string($id) || trim($id) === '' || mb_strlen($id) > self::MAX_SHAPE_ID_LENGTH) {
                $fail("Shape #{$index} in {$attribute} must have a valid id (1..".self::MAX_SHAPE_ID_LENGTH.' chars).');

                return;
            }

            if (isset($seenIds[$id])) {
                $fail("Shape id [{$id}] in {$attribute} must be unique.");

                return;
            }
            $seenIds[$id] = true;

            $rawType = $shape['type'] ?? null;
            if (! is_string($rawType) || ! in_array($rawType, $allowedToolValues, true)) {
                $fail("Shape #{$index} in {$attribute} uses an unsupported or disabled annotation tool.");

                return;
            }

            $error = $this->validateShape($rawType, $shape, $index, $attribute);
            if ($error !== null) {
                $fail($error);

                return;
            }
        }
    }

    /**
     * Clamp shape coordinates to image bounds, round to integers, strip control chars from text,
     * and drop shapes that collapse to empty area.
     *
     * @param  array<string, mixed>  $layer
     * @return array{version: int, image: array{width: int, height: int, sha256: string}, shapes: list<array<string, mixed>>}
     */
    public static function normalizeLayer(array $layer, int $width, int $height): array
    {
        $safeWidth = max(1, $width);
        $safeHeight = max(1, $height);
        $rawImage = is_array($layer['image'] ?? null) ? $layer['image'] : [];
        $rawSha = is_string($rawImage['sha256'] ?? null) ? strtolower(trim($rawImage['sha256'])) : '';

        /** @var list<array<string, mixed>> $normalizedShapes */
        $normalizedShapes = [];
        $rawShapes = is_array($layer['shapes'] ?? null) ? $layer['shapes'] : [];

        foreach ($rawShapes as $shape) {
            if (! is_array($shape) || ! is_string($shape['type'] ?? null)) {
                continue;
            }

            $normalized = self::normalizeShape($shape, $safeWidth, $safeHeight);
            if ($normalized !== null) {
                $normalizedShapes[] = $normalized;
            }
        }

        return [
            'version' => 1,
            'image' => [
                'width' => $safeWidth,
                'height' => $safeHeight,
                'sha256' => $rawSha,
            ],
            'shapes' => $normalizedShapes,
        ];
    }

    /**
     * @param  array<string, mixed>  $layer
     */
    public static function hasDestructiveShapes(array $layer): bool
    {
        $shapes = is_array($layer['shapes'] ?? null) ? $layer['shapes'] : [];
        foreach ($shapes as $shape) {
            if (! is_array($shape) || ! is_string($shape['type'] ?? null)) {
                continue;
            }

            $tool = AnnotationTool::tryFrom($shape['type']);
            if ($tool !== null && $tool->isDestructive()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $layer
     */
    public static function layerSha256(array $layer): string
    {
        $canonical = self::canonicalizeForHash($layer);

        return strtolower(hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR)));
    }

    /**
     * @param  array<string, mixed>  $layer
     * @return array<string, int>
     */
    public static function shapeCounts(array $layer): array
    {
        /** @var array<string, int> $counts */
        $counts = [];
        $shapes = is_array($layer['shapes'] ?? null) ? $layer['shapes'] : [];

        foreach ($shapes as $shape) {
            if (! is_array($shape) || ! is_string($shape['type'] ?? null)) {
                continue;
            }

            $type = $shape['type'];
            $counts[$type] = ($counts[$type] ?? 0) + 1;
        }

        ksort($counts);

        return $counts;
    }

    /**
     * @param  array<array-key, mixed>  $shape
     */
    private function validateShape(string $type, array $shape, int|string $index, string $attribute): ?string
    {
        return match ($type) {
            AnnotationTool::Pen->value => $this->validatePen($shape, $index, $attribute),
            AnnotationTool::Arrow->value => $this->validateArrow($shape, $index, $attribute),
            AnnotationTool::Rectangle->value, AnnotationTool::Ellipse->value => $this->validateBoxShape($shape, $index, $attribute),
            AnnotationTool::Text->value => $this->validateText($shape, $index, $attribute),
            AnnotationTool::Highlight->value => $this->validateHighlight($shape, $index, $attribute),
            AnnotationTool::Blur->value => $this->validateBlur($shape, $index, $attribute),
            AnnotationTool::Redact->value => $this->validateRedact($shape, $index, $attribute),
            default => "Shape #{$index} in {$attribute} has an unknown type.",
        };
    }

    /**
     * @param  array<array-key, mixed>  $shape
     */
    private function validatePen(array $shape, int|string $index, string $attribute): ?string
    {
        $points = $shape['points'] ?? null;
        if (! is_array($points) || ! array_is_list($points)) {
            return "Shape #{$index} in {$attribute} must provide a numeric points array.";
        }

        $count = count($points);
        if ($count < 2 || $count > self::MAX_PEN_POINTS || ($count % 2) !== 0) {
            return "Shape #{$index} in {$attribute} points must be an even-length list of 2..".self::MAX_PEN_POINTS.' numbers.';
        }

        foreach ($points as $value) {
            if (! $this->isFiniteNumber($value)) {
                return "Shape #{$index} in {$attribute} contains an invalid coordinate.";
            }
        }

        if (! $this->isPaletteColor($shape['stroke'] ?? null)) {
            return "Shape #{$index} in {$attribute} uses a stroke color outside the allowed palette.";
        }

        if (! $this->isNumberInRange($shape['strokeWidth'] ?? null, 1, 128)) {
            return "Shape #{$index} in {$attribute} strokeWidth must be between 1 and 128.";
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $shape
     */
    private function validateArrow(array $shape, int|string $index, string $attribute): ?string
    {
        $points = $shape['points'] ?? null;
        if (! is_array($points) || ! array_is_list($points) || count($points) !== 4) {
            return "Shape #{$index} in {$attribute} arrow points must contain exactly 4 numbers.";
        }

        foreach ($points as $value) {
            if (! $this->isFiniteNumber($value)) {
                return "Shape #{$index} in {$attribute} contains an invalid coordinate.";
            }
        }

        if (! $this->isPaletteColor($shape['stroke'] ?? null)) {
            return "Shape #{$index} in {$attribute} uses a stroke color outside the allowed palette.";
        }

        if (! $this->isNumberInRange($shape['strokeWidth'] ?? null, 1, 128)) {
            return "Shape #{$index} in {$attribute} strokeWidth must be between 1 and 128.";
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $shape
     */
    private function validateBoxShape(array $shape, int|string $index, string $attribute): ?string
    {
        $rectError = $this->validateRect($shape['rect'] ?? null, $index, $attribute);
        if ($rectError !== null) {
            return $rectError;
        }

        if (! $this->isPaletteColor($shape['stroke'] ?? null)) {
            return "Shape #{$index} in {$attribute} uses a stroke color outside the allowed palette.";
        }

        if (array_key_exists('fill', $shape) && $shape['fill'] !== null && ! $this->isPaletteColor($shape['fill'])) {
            return "Shape #{$index} in {$attribute} uses a fill color outside the allowed palette.";
        }

        if (! $this->isNumberInRange($shape['strokeWidth'] ?? null, 1, 128)) {
            return "Shape #{$index} in {$attribute} strokeWidth must be between 1 and 128.";
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $shape
     */
    private function validateText(array $shape, int|string $index, string $attribute): ?string
    {
        if (! $this->isFiniteNumber($shape['x'] ?? null) || ! $this->isFiniteNumber($shape['y'] ?? null)) {
            return "Shape #{$index} in {$attribute} must provide numeric x and y coordinates.";
        }

        $text = $shape['text'] ?? null;
        if (! is_string($text) || mb_strlen($text) > self::MAX_TEXT_LENGTH) {
            return "Shape #{$index} in {$attribute} text must be a string up to ".self::MAX_TEXT_LENGTH.' characters.';
        }

        if (! $this->isNumberInRange($shape['fontSize'] ?? null, 8, 512)) {
            return "Shape #{$index} in {$attribute} fontSize must be between 8 and 512.";
        }

        if (! $this->isPaletteColor($shape['color'] ?? null)) {
            return "Shape #{$index} in {$attribute} uses a text color outside the allowed palette.";
        }

        if (array_key_exists('background', $shape) && $shape['background'] !== null && ! $this->isPaletteColor($shape['background'])) {
            return "Shape #{$index} in {$attribute} uses a background color outside the allowed palette.";
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $shape
     */
    private function validateHighlight(array $shape, int|string $index, string $attribute): ?string
    {
        $rectError = $this->validateRect($shape['rect'] ?? null, $index, $attribute);
        if ($rectError !== null) {
            return $rectError;
        }

        if (! $this->isPaletteColor($shape['color'] ?? null)) {
            return "Shape #{$index} in {$attribute} uses a highlight color outside the allowed palette.";
        }

        if (! $this->isNumberInRange($shape['opacity'] ?? null, 0.1, 0.8)) {
            return "Shape #{$index} in {$attribute} opacity must be between 0.1 and 0.8.";
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $shape
     */
    private function validateBlur(array $shape, int|string $index, string $attribute): ?string
    {
        $rectError = $this->validateRect($shape['rect'] ?? null, $index, $attribute);
        if ($rectError !== null) {
            return $rectError;
        }

        if (! $this->isNumberInRange($shape['strength'] ?? null, 4, 64)) {
            return "Shape #{$index} in {$attribute} blur strength must be between 4 and 64.";
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $shape
     */
    private function validateRedact(array $shape, int|string $index, string $attribute): ?string
    {
        $rectError = $this->validateRect($shape['rect'] ?? null, $index, $attribute);
        if ($rectError !== null) {
            return $rectError;
        }

        $color = $shape['color'] ?? '#000000';
        if (! $this->isPaletteColor($color)) {
            return "Shape #{$index} in {$attribute} uses a redaction color outside the allowed palette.";
        }

        return null;
    }

    private function validateRect(mixed $rect, int|string $index, string $attribute): ?string
    {
        if (! is_array($rect) || ! array_is_list($rect) || count($rect) !== 4) {
            return "Shape #{$index} in {$attribute} rect must contain exactly 4 numbers [x, y, width, height].";
        }

        foreach ($rect as $value) {
            if (! $this->isFiniteNumber($value)) {
                return "Shape #{$index} in {$attribute} contains an invalid rect coordinate.";
            }
        }

        return null;
    }

    /**
     * @phpstan-assert-if-true int|float $value
     */
    private function isFiniteNumber(mixed $value): bool
    {
        if (is_int($value)) {
            return true;
        }

        return is_float($value) && is_finite($value);
    }

    private function isNumberInRange(mixed $value, float|int $min, float|int $max): bool
    {
        if (! $this->isFiniteNumber($value)) {
            return false;
        }

        $numeric = (float) $value;

        return $numeric >= (float) $min && $numeric <= (float) $max;
    }

    private function isPaletteColor(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        return in_array(strtolower(trim($value)), $this->colors, true);
    }

    /**
     * @param  array<array-key, mixed>  $shape
     * @return array<string, mixed>|null
     */
    private static function normalizeShape(array $shape, int $width, int $height): ?array
    {
        $type = is_string($shape['type'] ?? null) ? $shape['type'] : '';

        if (in_array($type, [
            AnnotationTool::Rectangle->value,
            AnnotationTool::Ellipse->value,
            AnnotationTool::Highlight->value,
            AnnotationTool::Blur->value,
            AnnotationTool::Redact->value,
        ], true)) {
            $rect = is_array($shape['rect'] ?? null) ? $shape['rect'] : null;
            if ($rect === null || count($rect) !== 4) {
                return null;
            }

            $x1 = self::clampInt((int) round(self::toFloat($rect[0] ?? 0)), 0, $width);
            $y1 = self::clampInt((int) round(self::toFloat($rect[1] ?? 0)), 0, $height);
            $x2 = self::clampInt((int) round(self::toFloat($rect[0] ?? 0) + self::toFloat($rect[2] ?? 0)), 0, $width);
            $y2 = self::clampInt((int) round(self::toFloat($rect[1] ?? 0) + self::toFloat($rect[3] ?? 0)), 0, $height);

            $rx = min($x1, $x2);
            $ry = min($y1, $y2);
            $rw = abs($x2 - $x1);
            $rh = abs($y2 - $y1);

            if ($rw <= 0 || $rh <= 0) {
                return null;
            }

            $shape['rect'] = [$rx, $ry, $rw, $rh];
        } elseif ($type === AnnotationTool::Arrow->value) {
            $points = is_array($shape['points'] ?? null) ? $shape['points'] : null;
            if ($points === null || count($points) !== 4) {
                return null;
            }

            $shape['points'] = [
                self::clampInt((int) round(self::toFloat($points[0] ?? 0)), 0, $width),
                self::clampInt((int) round(self::toFloat($points[1] ?? 0)), 0, $height),
                self::clampInt((int) round(self::toFloat($points[2] ?? 0)), 0, $width),
                self::clampInt((int) round(self::toFloat($points[3] ?? 0)), 0, $height),
            ];
        } elseif ($type === AnnotationTool::Pen->value) {
            $points = is_array($shape['points'] ?? null) ? $shape['points'] : null;
            if ($points === null || count($points) < 2 || (count($points) % 2) !== 0) {
                return null;
            }

            /** @var list<int> $clamped */
            $clamped = [];
            $count = count($points);
            for ($i = 0; $i < $count; $i += 2) {
                $clamped[] = self::clampInt((int) round(self::toFloat($points[$i] ?? 0)), 0, $width);
                $clamped[] = self::clampInt((int) round(self::toFloat($points[$i + 1] ?? 0)), 0, $height);
            }

            $shape['points'] = $clamped;
        } elseif ($type === AnnotationTool::Text->value) {
            $rawText = is_string($shape['text'] ?? null) ? $shape['text'] : '';
            $cleanedText = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', $rawText) ?? '';
            $shape['text'] = mb_substr($cleanedText, 0, self::MAX_TEXT_LENGTH);
            $shape['x'] = self::clampInt((int) round(self::toFloat($shape['x'] ?? 0)), 0, $width);
            $shape['y'] = self::clampInt((int) round(self::toFloat($shape['y'] ?? 0)), 0, $height);
        } else {
            return null;
        }

        /** @var array<string, mixed> $result */
        $result = [];
        foreach ($shape as $key => $val) {
            if (is_string($key)) {
                $result[$key] = $val;
            }
        }

        return $result;
    }

    private static function clampInt(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }

    private static function toFloat(mixed $value): float
    {
        return is_int($value) || is_float($value) ? (float) $value : 0.0;
    }

    private static function canonicalizeForHash(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::canonicalizeForHash($item), $value);
        }

        ksort($value);
        $sorted = [];
        foreach ($value as $key => $item) {
            $sorted[$key] = self::canonicalizeForHash($item);
        }

        return $sorted;
    }
}

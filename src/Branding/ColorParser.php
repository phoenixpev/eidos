<?php

declare(strict_types=1);

namespace Eidos\Forms\Branding;

use InvalidArgumentException;

/**
 * Strict color parser, OKLCH normalizer, and WCAG 2.2 contrast calculator.
 *
 * Accepts hex, rgb(), hsl(), and oklch() only; never passes raw input strings through.
 */
final class ColorParser
{
    private const int MAX_INPUT_LENGTH = 64;

    /**
     * Parse and normalize a CSS color string into canonical OKLCH components.
     *
     * @return array{l: float, c: float, h: float, a: float}
     *
     * @throws InvalidArgumentException
     */
    public static function parse(string $input): array
    {
        $trimmed = trim($input);
        if ($trimmed === '' || strlen($trimmed) > self::MAX_INPUT_LENGTH) {
            throw new InvalidArgumentException('Invalid color value length.');
        }

        if (preg_match('/[;{}\r\n\0\\<>\'"]|\/\*|\*\/|\b(?:url|expression|var|calc|env|attr)\b/i', $trimmed) === 1) {
            throw new InvalidArgumentException('Color value contains disallowed characters or functions.');
        }

        if ($trimmed[0] === '#') {
            return self::parseHex($trimmed);
        }

        if (preg_match('/\Argb\(([^()]+)\)\z/i', $trimmed, $matches) === 1) {
            return self::parseRgb($matches[1]);
        }

        if (preg_match('/\Ahsl\(([^()]+)\)\z/i', $trimmed, $matches) === 1) {
            return self::parseHsl($matches[1]);
        }

        if (preg_match('/\Aoklch\(([^()]+)\)\z/i', $trimmed, $matches) === 1) {
            return self::parseOklch($matches[1]);
        }

        throw new InvalidArgumentException('Unsupported color format; expected hex, rgb(), hsl(), or oklch().');
    }

    public static function normalize(string $input): string
    {
        return self::formatOklch(self::parse($input));
    }

    /**
     * @param  array{l: float, c: float, h: float, a: float}  $oklch
     */
    public static function formatOklch(array $oklch): string
    {
        $l = self::formatFloat(self::clamp($oklch['l'], 0.0, 1.0), 4);
        $c = self::formatFloat(self::clamp($oklch['c'], 0.0, 0.5), 4);
        $h = $oklch['c'] < 0.0001 ? '0' : self::formatFloat(self::normalizeHue($oklch['h']), 2);
        $a = self::clamp($oklch['a'], 0.0, 1.0);

        if ($a < 0.9999) {
            return sprintf('oklch(%s %s %s / %s)', $l, $c, $h, self::formatFloat($a, 3));
        }

        return sprintf('oklch(%s %s %s)', $l, $c, $h);
    }

    /**
     * Compute WCAG 2.2 relative luminance (0.0 to 1.0) from canonical OKLCH components.
     *
     * @param  array{l: float, c: float, h: float, a: float}  $oklch
     */
    public static function relativeLuminance(array $oklch): float
    {
        [$r, $g, $b] = self::oklchToLinearSrgb($oklch);

        return (0.2126 * $r) + (0.7152 * $g) + (0.0722 * $b);
    }

    /**
     * Compute WCAG 2.2 contrast ratio (1.0 to 21.0) between two colors.
     *
     * @param  array{l: float, c: float, h: float, a: float}|string  $fg
     * @param  array{l: float, c: float, h: float, a: float}|string  $bg
     */
    public static function contrastRatio(array|string $fg, array|string $bg): float
    {
        $fgOklch = is_string($fg) ? self::parse($fg) : $fg;
        $bgOklch = is_string($bg) ? self::parse($bg) : $bg;

        if ($bgOklch['a'] < 0.9999) {
            throw new InvalidArgumentException('Background color for contrast checking must be opaque (alpha = 1).');
        }

        if ($fgOklch['a'] < 0.9999) {
            // Composite translucent foreground over opaque background in linear sRGB (Porter-Duff source-over).
            [$fgR, $fgG, $fgB] = self::oklchToLinearSrgb($fgOklch);
            [$bgR, $bgG, $bgB] = self::oklchToLinearSrgb($bgOklch);
            $alpha = self::clamp($fgOklch['a'], 0.0, 1.0);
            $compR = ($fgR * $alpha) + ($bgR * (1.0 - $alpha));
            $compG = ($fgG * $alpha) + ($bgG * (1.0 - $alpha));
            $compB = ($fgB * $alpha) + ($bgB * (1.0 - $alpha));

            $l1 = (0.2126 * $compR) + (0.7152 * $compG) + (0.0722 * $compB);
            $l2 = (0.2126 * $bgR) + (0.7152 * $bgG) + (0.0722 * $bgB);
        } else {
            $l1 = self::relativeLuminance($fgOklch);
            $l2 = self::relativeLuminance($bgOklch);
        }

        $lighter = max($l1, $l2);
        $darker = min($l1, $l2);

        return ($lighter + 0.05) / ($darker + 0.05);
    }

    /**
     * @param  array{l: float, c: float, h: float, a: float}  $oklch
     * @return array{l: float, c: float, h: float, a: float}
     */
    public static function adjustLightness(array $oklch, float $delta): array
    {
        return [
            'l' => self::clamp($oklch['l'] + $delta, 0.0, 1.0),
            'c' => $oklch['c'],
            'h' => $oklch['h'],
            'a' => $oklch['a'],
        ];
    }

    /**
     * @return array{l: float, c: float, h: float, a: float}
     */
    private static function parseHex(string $hex): array
    {
        $body = substr($hex, 1);
        $len = strlen($body);

        if (! in_array($len, [3, 4, 6, 8], true) || preg_match('/\A[0-9a-fA-F]+\z/', $body) !== 1) {
            throw new InvalidArgumentException('Invalid hex color value.');
        }

        if ($len === 3 || $len === 4) {
            $r = hexdec($body[0].$body[0]) / 255.0;
            $g = hexdec($body[1].$body[1]) / 255.0;
            $b = hexdec($body[2].$body[2]) / 255.0;
            $a = $len === 4 ? hexdec($body[3].$body[3]) / 255.0 : 1.0;
        } else {
            $r = hexdec(substr($body, 0, 2)) / 255.0;
            $g = hexdec(substr($body, 2, 2)) / 255.0;
            $b = hexdec(substr($body, 4, 2)) / 255.0;
            $a = $len === 8 ? hexdec(substr($body, 6, 2)) / 255.0 : 1.0;
        }

        return self::srgbToOklch($r, $g, $b, $a);
    }

    /**
     * @return array{l: float, c: float, h: float, a: float}
     */
    private static function parseRgb(string $body): array
    {
        $parts = self::splitChannels($body);
        if ($parts === null || ! in_array(count($parts), [3, 4], true)) {
            throw new InvalidArgumentException('Invalid rgb() color value.');
        }

        $r = self::parseRgbChannel($parts[0]);
        $g = self::parseRgbChannel($parts[1]);
        $b = self::parseRgbChannel($parts[2]);
        $a = isset($parts[3]) ? self::parseAlphaChannel($parts[3]) : 1.0;

        return self::srgbToOklch($r, $g, $b, $a);
    }

    /**
     * @return array{l: float, c: float, h: float, a: float}
     */
    private static function parseHsl(string $body): array
    {
        $parts = self::splitChannels($body);
        if ($parts === null || ! in_array(count($parts), [3, 4], true)) {
            throw new InvalidArgumentException('Invalid hsl() color value.');
        }

        $h = self::parseHue($parts[0]);
        $s = self::parsePercentChannel($parts[1], 'saturation');
        $l = self::parsePercentChannel($parts[2], 'lightness');
        $a = isset($parts[3]) ? self::parseAlphaChannel($parts[3]) : 1.0;

        $c = (1.0 - abs((2.0 * $l) - 1.0)) * $s;
        $hPrime = $h / 60.0;
        $x = $c * (1.0 - abs(fmod($hPrime, 2.0) - 1.0));
        $m = $l - ($c / 2.0);

        [$r1, $g1, $b1] = match (true) {
            $hPrime < 1.0 => [$c, $x, 0.0],
            $hPrime < 2.0 => [$x, $c, 0.0],
            $hPrime < 3.0 => [0.0, $c, $x],
            $hPrime < 4.0 => [0.0, $x, $c],
            $hPrime < 5.0 => [$x, 0.0, $c],
            default => [$c, 0.0, $x],
        };

        return self::srgbToOklch($r1 + $m, $g1 + $m, $b1 + $m, $a);
    }

    /**
     * @return array{l: float, c: float, h: float, a: float}
     */
    private static function parseOklch(string $body): array
    {
        $parts = self::splitChannels($body, allowComma: false);
        if ($parts === null || ! in_array(count($parts), [3, 4], true)) {
            throw new InvalidArgumentException('Invalid oklch() color value.');
        }

        $rawL = $parts[0];
        if (str_ends_with($rawL, '%')) {
            $l = self::parsePercentChannel($rawL, 'oklch lightness');
        } else {
            $l = self::parseFiniteNumber($rawL, 'oklch lightness');
            if ($l < 0.0 || $l > 1.0) {
                throw new InvalidArgumentException('OKLCH lightness must be between 0 and 1.');
            }
        }

        $c = self::parseFiniteNumber($parts[1], 'oklch chroma');
        if ($c < 0.0 || $c > 0.5) {
            throw new InvalidArgumentException('OKLCH chroma must be between 0 and 0.5.');
        }

        $h = self::parseHue($parts[2]);
        $a = isset($parts[3]) ? self::parseAlphaChannel($parts[3]) : 1.0;

        return [
            'l' => $l,
            'c' => $c,
            'h' => $c < 0.0001 ? 0.0 : $h,
            'a' => $a,
        ];
    }

    /**
     * @return list<string>|null
     */
    private static function splitChannels(string $body, bool $allowComma = true): ?array
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return null;
        }

        if ($allowComma && str_contains($trimmed, ',')) {
            if (str_contains($trimmed, '/')) {
                return null;
            }

            $parts = array_map('trim', explode(',', $trimmed));
            foreach ($parts as $part) {
                if ($part === '') {
                    return null;
                }
            }

            return $parts;
        }

        $alpha = null;
        if (str_contains($trimmed, '/')) {
            $slashSplit = explode('/', $trimmed);
            if (count($slashSplit) !== 2) {
                return null;
            }

            $trimmed = trim($slashSplit[0]);
            $alpha = trim($slashSplit[1]);
            if ($alpha === '') {
                return null;
            }
        }

        $channels = preg_split('/\s+/', $trimmed);
        if (! is_array($channels) || count($channels) !== 3) {
            return null;
        }

        if ($alpha !== null) {
            $channels[] = $alpha;
        }

        return $channels;
    }

    private static function parseRgbChannel(string $token): float
    {
        if (str_ends_with($token, '%')) {
            return self::parsePercentChannel($token, 'rgb channel');
        }

        $num = self::parseFiniteNumber($token, 'rgb channel');
        if ($num < 0.0 || $num > 255.0) {
            throw new InvalidArgumentException('RGB channel must be between 0 and 255.');
        }

        return $num / 255.0;
    }

    private static function parsePercentChannel(string $token, string $label): float
    {
        if (! str_ends_with($token, '%')) {
            throw new InvalidArgumentException("Expected percentage for {$label}.");
        }

        $num = self::parseFiniteNumber(substr($token, 0, -1), $label);
        if ($num < 0.0 || $num > 100.0) {
            throw new InvalidArgumentException("Percentage for {$label} must be between 0% and 100%.");
        }

        return $num / 100.0;
    }

    private static function parseAlphaChannel(string $token): float
    {
        if (str_ends_with($token, '%')) {
            return self::parsePercentChannel($token, 'alpha');
        }

        $num = self::parseFiniteNumber($token, 'alpha');
        if ($num < 0.0 || $num > 1.0) {
            throw new InvalidArgumentException('Alpha channel must be between 0 and 1.');
        }

        return $num;
    }

    private static function parseHue(string $token): float
    {
        if (str_ends_with(strtolower($token), 'deg')) {
            $num = self::parseFiniteNumber(substr($token, 0, -3), 'hue');
        } else {
            $num = self::parseFiniteNumber($token, 'hue');
        }

        return self::normalizeHue($num);
    }

    private static function parseFiniteNumber(string $token, string $label): float
    {
        if (preg_match('/\A[+-]?(?:\d+(?:\.\d+)?|\.\d+)\z/', $token) !== 1) {
            throw new InvalidArgumentException("Invalid numeric value for {$label}.");
        }

        $value = (float) $token;
        if (! is_finite($value)) {
            throw new InvalidArgumentException("Non-finite numeric value for {$label}.");
        }

        return $value;
    }

    /**
     * @return array{l: float, c: float, h: float, a: float}
     */
    private static function srgbToOklch(float $r, float $g, float $b, float $a): array
    {
        $rl = self::srgbToLinear(self::clamp($r, 0.0, 1.0));
        $gl = self::srgbToLinear(self::clamp($g, 0.0, 1.0));
        $bl = self::srgbToLinear(self::clamp($b, 0.0, 1.0));

        $l = (0.4122214708 * $rl) + (0.5363325363 * $gl) + (0.0514459929 * $bl);
        $m = (0.2119034982 * $rl) + (0.6806995451 * $gl) + (0.1073969566 * $bl);
        $s = (0.0883024619 * $rl) + (0.2817188376 * $gl) + (0.6299787005 * $bl);

        $lRoot = self::cbrt($l);
        $mRoot = self::cbrt($m);
        $sRoot = self::cbrt($s);

        $okL = (0.2104542553 * $lRoot) + (0.7936177850 * $mRoot) - (0.0040720468 * $sRoot);
        $okA = (1.9779984951 * $lRoot) - (2.4285922050 * $mRoot) + (0.4505937099 * $sRoot);
        $okB = (0.0259040371 * $lRoot) + (0.7827717662 * $mRoot) - (0.8086757660 * $sRoot);

        $chroma = sqrt(($okA * $okA) + ($okB * $okB));
        if ($chroma < 0.0001) {
            return [
                'l' => self::clamp($okL, 0.0, 1.0),
                'c' => 0.0,
                'h' => 0.0,
                'a' => self::clamp($a, 0.0, 1.0),
            ];
        }

        return [
            'l' => self::clamp($okL, 0.0, 1.0),
            'c' => self::clamp($chroma, 0.0, 0.5),
            'h' => self::normalizeHue(rad2deg(atan2($okB, $okA))),
            'a' => self::clamp($a, 0.0, 1.0),
        ];
    }

    /**
     * @param  array{l: float, c: float, h: float, a: float}  $oklch
     * @return array{0: float, 1: float, 2: float}
     */
    private static function oklchToLinearSrgb(array $oklch): array
    {
        $hRad = deg2rad($oklch['h']);
        $a = $oklch['c'] * cos($hRad);
        $b = $oklch['c'] * sin($hRad);

        $lRoot = $oklch['l'] + (0.3963377774 * $a) + (0.2158037573 * $b);
        $mRoot = $oklch['l'] - (0.1055613458 * $a) - (0.0638541728 * $b);
        $sRoot = $oklch['l'] - (0.0894841775 * $a) - (1.2914855480 * $b);

        $l = $lRoot * $lRoot * $lRoot;
        $m = $mRoot * $mRoot * $mRoot;
        $s = $sRoot * $sRoot * $sRoot;

        $r = (4.0767416621 * $l) - (3.3077115913 * $m) + (0.2309699292 * $s);
        $g = (-1.2684380046 * $l) + (2.6097574011 * $m) - (0.3413193965 * $s);
        $bl = (-0.0041960863 * $l) - (0.7034186147 * $m) + (1.7076147010 * $s);

        return [
            self::clamp($r, 0.0, 1.0),
            self::clamp($g, 0.0, 1.0),
            self::clamp($bl, 0.0, 1.0),
        ];
    }

    private static function srgbToLinear(float $channel): float
    {
        return $channel <= 0.04045
            ? $channel / 12.92
            : (($channel + 0.055) / 1.055) ** 2.4;
    }

    private static function cbrt(float $value): float
    {
        if ($value == 0.0) {
            return 0.0;
        }

        return $value < 0.0
            ? -((-$value) ** (1.0 / 3.0))
            : $value ** (1.0 / 3.0);
    }

    private static function normalizeHue(float $hue): float
    {
        $normalized = fmod($hue, 360.0);
        if ($normalized < 0.0) {
            $normalized += 360.0;
        }

        return $normalized == 360.0 ? 0.0 : $normalized;
    }

    private static function clamp(float $value, float $min, float $max): float
    {
        return max($min, min($max, $value));
    }

    private static function formatFloat(float $value, int $precision): string
    {
        $formatted = number_format($value, $precision, '.', '');
        $trimmed = rtrim(rtrim($formatted, '0'), '.');

        return ($trimmed === '' || $trimmed === '-0') ? '0' : $trimmed;
    }
}

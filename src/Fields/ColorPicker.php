<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;
use Eidos\Forms\Contracts\ProvidesFakeData;
use Eidos\Forms\Contracts\ProvidesJsonSchema;
use Eidos\Forms\Contracts\ProvidesLintChecks;

class ColorPicker extends AbstractField implements ProvidesFakeData, ProvidesJsonSchema, ProvidesLintChecks
{
    /** @var list<string> */
    public const ALLOWED_FORMATS = ['hex', 'rgb', 'hsl', 'oklch'];

    private const RGB_CHANNEL = '(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])';

    private const ALPHA = '(?:1(?:\.0+)?|0(?:\.[0-9]+)?|\.[0-9]+|(?:100(?:\.0+)?|[1-9]?[0-9](?:\.[0-9]+)?)%)';

    private const HUE = '(?:360(?:\.0+)?|(?:3[0-5][0-9]|[12][0-9]{2}|[1-9]?[0-9])(?:\.[0-9]+)?)';

    private const PERCENT = '(?:100(?:\.0+)?|[1-9]?[0-9](?:\.[0-9]+)?)%';

    private const LIGHTNESS = '(?:(?:1(?:\.0+)?|0(?:\.[0-9]+)?|\.[0-9]+)|(?:100(?:\.0+)?|[1-9]?[0-9](?:\.[0-9]+)?)%)';

    private const CHROMA = '(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)';

    /** @var list<string> */
    protected array $swatches = [];

    protected string $format = 'hex';

    protected bool $allowOpacity = false;

    public function getComponent(): string
    {
        return 'color';
    }

    /**
     * @param  array<string>  $swatches
     */
    public function swatches(array $swatches): static
    {
        $this->swatches = array_values($swatches);

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getSwatches(): array
    {
        return $this->swatches;
    }

    public function format(string $format = 'hex'): static
    {
        $this->format = strtolower(trim($format));

        return $this;
    }

    public function getFormat(): string
    {
        return $this->format;
    }

    public function allowOpacity(bool $allow = true): static
    {
        $this->allowOpacity = $allow;

        return $this;
    }

    public function allowsOpacity(): bool
    {
        return $this->allowOpacity;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $rules = parent::getRules($state);

        if ($this->shouldPrependNullable($rules, $state)) {
            array_unshift($rules, 'nullable');
        }

        if (! in_array('string', $rules, true)) {
            $rules[] = 'string';
        }

        if (! in_array('max:64', $rules, true)) {
            $rules[] = 'max:64';
        }

        $pattern = self::buildFormatRegex($this->format, $this->allowOpacity);
        if ($pattern !== null) {
            $rules[] = "regex:{$pattern}";
        } else {
            $format = $this->format;
            $rules[] = static function (string $attribute, mixed $value, Closure $fail) use ($format): void {
                $fail("The {$attribute} field has an unsupported color format [{$format}].");
            };
        }

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    public function toJsonSchemaProperty(): array
    {
        $schema = [
            'type' => 'string',
            'maxLength' => 64,
        ];

        $jsonPattern = self::buildJsonSchemaPattern($this->format, $this->allowOpacity);
        if ($jsonPattern !== null) {
            $schema['pattern'] = $jsonPattern;
        }

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function generateFakeValue(int $seed, array $context = []): mixed
    {
        return match ($this->format) {
            'rgb' => 'rgb(59, 130, 246)',
            'hsl' => 'hsl(217, 91%, 60%)',
            'oklch' => 'oklch(0.62 0.21 260)',
            default => '#3b82f6',
        };
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array{
     *     rule: string,
     *     severity: 'error'|'warning',
     *     path: string|null,
     *     message: string,
     *     meta: array<string, mixed>,
     * }>
     */
    public function lintIssues(string $path, array $context = []): array
    {
        $issues = [];
        $pattern = self::buildFormatRegex($this->format, $this->allowOpacity);

        if ($pattern === null) {
            $issues[] = [
                'rule' => 'invalid_color_format',
                'severity' => 'error',
                'path' => $path,
                'message' => "ColorPicker field [{$path}] format [{$this->format}] is invalid. Allowed formats: ".implode(', ', self::ALLOWED_FORMATS).'.',
                'meta' => [
                    'format' => $this->format,
                    'allowed' => self::ALLOWED_FORMATS,
                ],
            ];

            return $issues;
        }

        foreach ($this->swatches as $index => $swatch) {
            if (preg_match($pattern, $swatch) !== 1) {
                $issues[] = [
                    'rule' => 'invalid_color_swatch',
                    'severity' => 'error',
                    'path' => $path,
                    'message' => "ColorPicker field [{$path}] swatch [{$swatch}] at index {$index} is invalid for format [{$this->format}].",
                    'meta' => [
                        'index' => $index,
                        'swatch' => $swatch,
                        'format' => $this->format,
                    ],
                ];
            }
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'swatches' => $this->swatches,
            'format' => $this->format,
            'allowOpacity' => $this->allowOpacity,
        ];
    }

    private static function buildFormatRegex(string $format, bool $allowOpacity): ?string
    {
        $ch = self::RGB_CHANNEL;
        $alpha = self::ALPHA;
        $hue = self::HUE.'(?:deg)?';
        $pct = self::PERCENT;
        $light = self::LIGHTNESS;
        $chroma = self::CHROMA;
        $hueOrNone = '(?:none|'.$hue.')';

        return match ($format) {
            'hex' => $allowOpacity
                ? '/\A#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})\z/'
                : '/\A#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})\z/',
            'rgb' => $allowOpacity
                ? "/\A(?:rgba?\(\s*{$ch}\s*,\s*{$ch}\s*,\s*{$ch}(?:\s*,\s*{$alpha})?\s*\)|rgba?\(\s*{$ch}\s+{$ch}\s+{$ch}(?:\s*\/\s*{$alpha})?\s*\))\z/i"
                : "/\A(?:rgb\(\s*{$ch}\s*,\s*{$ch}\s*,\s*{$ch}\s*\)|rgb\(\s*{$ch}\s+{$ch}\s+{$ch}\s*\))\z/i",
            'hsl' => $allowOpacity
                ? "/\A(?:hsla?\(\s*{$hue}\s*,\s*{$pct}\s*,\s*{$pct}(?:\s*,\s*{$alpha})?\s*\)|hsla?\(\s*{$hue}\s+{$pct}\s+{$pct}(?:\s*\/\s*{$alpha})?\s*\))\z/i"
                : "/\A(?:hsl\(\s*{$hue}\s*,\s*{$pct}\s*,\s*{$pct}\s*\)|hsl\(\s*{$hue}\s+{$pct}\s+{$pct}\s*\))\z/i",
            'oklch' => $allowOpacity
                ? "/\Aoklch\(\s*{$light}\s+{$chroma}\s+{$hueOrNone}(?:\s*\/\s*{$alpha})?\s*\)\z/i"
                : "/\Aoklch\(\s*{$light}\s+{$chroma}\s+{$hueOrNone}\s*\)\z/i",
            default => null,
        };
    }

    private static function buildJsonSchemaPattern(string $format, bool $allowOpacity): ?string
    {
        $ch = self::RGB_CHANNEL;
        $alpha = self::ALPHA;
        $hue = self::HUE.'(?:[dD][eE][gG])?';
        $pct = self::PERCENT;
        $light = self::LIGHTNESS;
        $chroma = self::CHROMA;
        $hueOrNone = '(?:[nN][oO][nN][eE]|'.$hue.')';

        return match ($format) {
            'hex' => $allowOpacity
                ? '^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$'
                : '^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$',
            'rgb' => $allowOpacity
                ? "^(?:[rR][gG][bB][aA]?\(\s*{$ch}\s*,\s*{$ch}\s*,\s*{$ch}(?:\s*,\s*{$alpha})?\s*\)|[rR][gG][bB][aA]?\(\s*{$ch}\s+{$ch}\s+{$ch}(?:\s*/\s*{$alpha})?\s*\))$"
                : "^(?:[rR][gG][bB]\(\s*{$ch}\s*,\s*{$ch}\s*,\s*{$ch}\s*\)|[rR][gG][bB]\(\s*{$ch}\s+{$ch}\s+{$ch}\s*\))$",
            'hsl' => $allowOpacity
                ? "^(?:[hH][sS][lL][aA]?\(\s*{$hue}\s*,\s*{$pct}\s*,\s*{$pct}(?:\s*,\s*{$alpha})?\s*\)|[hH][sS][lL][aA]?\(\s*{$hue}\s+{$pct}\s+{$pct}(?:\s*/\s*{$alpha})?\s*\))$"
                : "^(?:[hH][sS][lL]\(\s*{$hue}\s*,\s*{$pct}\s*,\s*{$pct}\s*\)|[hH][sS][lL]\(\s*{$hue}\s+{$pct}\s+{$pct}\s*\))$",
            'oklch' => $allowOpacity
                ? "^[oO][kK][lL][cC][hH]\(\s*{$light}\s+{$chroma}\s+{$hueOrNone}(?:\s*/\s*{$alpha})?\s*\)$"
                : "^[oO][kK][lL][cC][hH]\(\s*{$light}\s+{$chroma}\s+{$hueOrNone}\s*\)$",
            default => null,
        };
    }
}

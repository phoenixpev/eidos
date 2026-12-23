<?php

declare(strict_types=1);

namespace Eidos\Forms\Branding;

use InvalidArgumentException;

final class FormBranding
{
    /** @var list<string> */
    public const array DEFAULT_TOKENS = [
        'primary',
        'primary-foreground',
        'surface',
        'surface-foreground',
        'border',
        'danger',
        'warning',
        'success',
        'ring',
    ];

    /** @var list<string> */
    public const array DEFAULT_RADII = ['input', 'button', 'card', 'modal'];

    private ?BrandLogo $logo = null;

    /** @var array<string, string> token => normalized oklch() */
    private array $colors = [];

    /** @var array<string, string> token => normalized oklch() */
    private array $darkColors = [];

    /** @var array<string, string> name => validated length */
    private array $radii = [];

    private ?string $fontFamily = null;

    public static function make(): self
    {
        return new self;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $branding = new self;

        if (isset($data['logo']) && is_array($data['logo'])) {
            $url = isset($data['logo']['url']) && is_string($data['logo']['url']) ? $data['logo']['url'] : '';
            $alt = isset($data['logo']['alt']) && is_string($data['logo']['alt']) ? $data['logo']['alt'] : '';
            $height = isset($data['logo']['height']) && is_int($data['logo']['height']) ? $data['logo']['height'] : 40;
            if ($url !== '' && $alt !== '') {
                $branding->logo(BrandLogo::make($url, $alt, $height));
            }
        }

        if (isset($data['colors']) && is_array($data['colors'])) {
            foreach ($data['colors'] as $token => $value) {
                if (is_string($token) && is_string($value)) {
                    $branding->color($token, $value);
                }
            }
        }

        if (isset($data['darkColors']) && is_array($data['darkColors'])) {
            foreach ($data['darkColors'] as $token => $value) {
                if (is_string($token) && is_string($value)) {
                    $branding->darkColor($token, $value);
                }
            }
        }

        if (isset($data['radii']) && is_array($data['radii'])) {
            foreach ($data['radii'] as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $branding->radius($name, $value);
                }
            }
        }

        if (isset($data['fontFamily']) && is_string($data['fontFamily']) && trim($data['fontFamily']) !== '') {
            $branding->font($data['fontFamily']);
        } elseif (isset($data['font']) && is_string($data['font']) && trim($data['font']) !== '') {
            $branding->font($data['font']);
        }

        return $branding;
    }

    public function logo(BrandLogo $logo): static
    {
        $this->logo = $logo;

        return $this;
    }

    public function getLogo(): ?BrandLogo
    {
        return $this->logo;
    }

    public function color(string $token, string $value): static
    {
        $normalizedToken = self::validateTokenName($token);
        $this->colors[$normalizedToken] = ColorParser::normalize($value);

        return $this;
    }

    public function darkColor(string $token, string $value): static
    {
        $normalizedToken = self::validateTokenName($token);
        $this->darkColors[$normalizedToken] = ColorParser::normalize($value);

        return $this;
    }

    public function radius(string $name, string $value): static
    {
        $normalizedName = strtolower(trim($name));
        if (! preg_match('/\A[a-z][a-z0-9-]{0,31}\z/', $normalizedName)) {
            throw new InvalidArgumentException("Invalid radius token name [{$name}].");
        }

        $this->radii[$normalizedName] = self::validateRadius($value);

        return $this;
    }

    public function font(string $name): static
    {
        $trimmed = trim($name);
        if ($trimmed === '' || preg_match('/[;{}\r\n\0\'"<>\\\\]/', $trimmed) === 1) {
            throw new InvalidArgumentException("Invalid font family name [{$name}].");
        }

        $allowlist = self::allowedFonts();
        if (! in_array($trimmed, $allowlist, true)) {
            throw new InvalidArgumentException("Font family [{$trimmed}] is not in the branding fonts allowlist.");
        }

        $this->fontFamily = $trimmed;

        return $this;
    }

    /**
     * @return array<string, string>
     */
    public function getColors(): array
    {
        return $this->colors;
    }

    /**
     * @return array<string, string>
     */
    public function getDarkColors(): array
    {
        return $this->darkColors;
    }

    /**
     * @return array<string, string>
     */
    public function getRadii(): array
    {
        return $this->radii;
    }

    public function getFontFamily(): ?string
    {
        return $this->fontFamily;
    }

    public function merge(self $overlay): self
    {
        $merged = clone $this;
        if ($overlay->logo !== null) {
            $merged->logo = $overlay->logo;
        }
        $merged->colors = [...$this->colors, ...$overlay->colors];
        $merged->darkColors = [...$this->darkColors, ...$overlay->darkColors];
        $merged->radii = [...$this->radii, ...$overlay->radii];
        if ($overlay->fontFamily !== null) {
            $merged->fontFamily = $overlay->fontFamily;
        }

        return $merged;
    }

    /**
     * @return array<string, string>
     */
    public function toCssVars(): array
    {
        $vars = [];
        foreach ($this->colors as $token => $value) {
            $cssVar = $token === 'surface-foreground' ? '--color-fb-foreground' : "--color-fb-{$token}";
            $vars[$cssVar] = $value;
        }

        foreach ($this->radii as $name => $value) {
            $vars["--radius-fb-{$name}"] = $value;
        }

        return $vars;
    }

    /**
     * @return array<string, string>
     */
    public function toDarkCssVars(): array
    {
        $vars = [];
        foreach ($this->darkColors as $token => $value) {
            $cssVar = $token === 'surface-foreground' ? '--color-fb-foreground' : "--color-fb-{$token}";
            $vars[$cssVar] = $value;
        }

        return $vars;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'logo' => $this->logo?->toArray(),
            'colors' => $this->colors,
            'darkColors' => $this->darkColors,
            'radii' => $this->radii,
            'fontFamily' => $this->fontFamily,
        ];
    }

    public static function validateRadius(string $value): string
    {
        $trimmed = strtolower(trim($value));
        if (preg_match('/\A(\d+(?:\.\d+)?)(rem|px)\z/', $trimmed, $matches) !== 1) {
            throw new InvalidArgumentException("Invalid radius value [{$value}]; expected e.g. 0.5rem or 8px.");
        }

        $number = (float) $matches[1];
        $unit = $matches[2];
        $max = $unit === 'rem' ? 2.0 : 32.0;

        if (! is_finite($number) || $number < 0.0 || $number > $max) {
            throw new InvalidArgumentException("Radius value [{$value}] exceeds maximum of {$max}{$unit}.");
        }

        $clean = rtrim(rtrim(number_format($number, 4, '.', ''), '0'), '.');

        return ($clean === '' ? '0' : $clean).$unit;
    }

    private static function validateTokenName(string $token): string
    {
        $normalized = strtolower(trim($token));
        $allowed = self::DEFAULT_TOKENS;

        if (function_exists('config')) {
            $configured = config('form-builder.branding.tokens', self::DEFAULT_TOKENS);
            if (is_array($configured) && $configured !== []) {
                $filtered = [];
                foreach ($configured as $entry) {
                    if (is_string($entry) && trim($entry) !== '') {
                        $filtered[] = strtolower(trim($entry));
                    }
                }
                if ($filtered !== []) {
                    $allowed = $filtered;
                }
            }
        }

        if (! in_array($normalized, $allowed, true)) {
            throw new InvalidArgumentException("Branding color token [{$token}] is not allowlisted.");
        }

        return $normalized;
    }

    /**
     * @return list<string>
     */
    private static function allowedFonts(): array
    {
        if (function_exists('config')) {
            $configured = config('form-builder.branding.fonts', ['system-ui', 'Inter', 'Roboto']);
            if (is_array($configured)) {
                $fonts = [];
                foreach ($configured as $font) {
                    if (is_string($font) && trim($font) !== '') {
                        $fonts[] = trim($font);
                    }
                }

                if ($fonts !== []) {
                    return $fonts;
                }
            }
        }

        return ['system-ui', 'Inter', 'Roboto'];
    }
}

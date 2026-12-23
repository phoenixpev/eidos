<?php

declare(strict_types=1);

namespace Eidos\Forms\Branding;

final class BrandingValidator
{
    /** @var array<string, string> */
    public const array LIGHT_BASE_TOKENS = [
        'primary' => 'oklch(0.45 0.18 264)',
        'primary-foreground' => 'oklch(1 0 0)',
        'surface' => 'oklch(1 0 0)',
        'surface-foreground' => 'oklch(0.2 0 0)',
        'border' => 'oklch(0.55 0 0)',
        'ring' => 'oklch(0.45 0.18 264)',
        'danger' => 'oklch(0.52 0.22 25)',
        'warning' => 'oklch(0.55 0.16 65)',
        'success' => 'oklch(0.48 0.15 150)',
    ];

    /** @var array<string, string> */
    public const array DARK_BASE_TOKENS = [
        'primary' => 'oklch(0.72 0.16 264)',
        'primary-foreground' => 'oklch(0.2 0 0)',
        'surface' => 'oklch(0.18 0 0)',
        'surface-foreground' => 'oklch(0.95 0 0)',
        'border' => 'oklch(0.6 0 0)',
        'ring' => 'oklch(0.72 0.16 264)',
        'danger' => 'oklch(0.72 0.18 25)',
        'warning' => 'oklch(0.78 0.14 75)',
        'success' => 'oklch(0.72 0.14 150)',
    ];

    private const string NEAR_BLACK = 'oklch(0.2 0 0)';

    private const string WHITE = 'oklch(1 0 0)';

    private const float LIGHTNESS_STEP = 0.02;

    private const int MAX_ADJUST_STEPS = 15;

    /**
     * Evaluate WCAG 2.2 contrast requirements (4.5:1 text, 3.0:1 non-text UI).
     *
     * @return array{
     *     pass: bool,
     *     pairs: list<array{fg: string, bg: string, ratio: float, required: float, pass: bool}>,
     * }
     */
    public static function check(
        FormBranding $branding,
        bool $dark = false,
        float $textMin = 4.5,
        float $nonTextMin = 3.0,
    ): array {
        $base = $dark ? self::DARK_BASE_TOKENS : self::LIGHT_BASE_TOKENS;
        $overrides = $dark ? $branding->getDarkColors() : $branding->getColors();
        $resolved = [...$base, ...$overrides];

        $checks = [
            ['fg' => 'surface-foreground', 'bg' => 'surface', 'required' => $textMin],
            ['fg' => 'primary-foreground', 'bg' => 'primary', 'required' => $textMin],
            ['fg' => 'primary', 'bg' => 'surface', 'required' => $textMin],
            ['fg' => 'danger', 'bg' => 'surface', 'required' => $textMin],
            ['fg' => 'border', 'bg' => 'surface', 'required' => $nonTextMin],
            ['fg' => 'ring', 'bg' => 'surface', 'required' => $nonTextMin],
        ];

        $pairs = [];
        $allPass = true;

        foreach ($checks as $check) {
            $fgValue = $resolved[$check['fg']];
            $bgValue = $resolved[$check['bg']];
            $ratio = round(ColorParser::contrastRatio($fgValue, $bgValue), 2);
            $pass = $ratio >= $check['required'];

            if (! $pass) {
                $allPass = false;
            }

            $pairs[] = [
                'fg' => $check['fg'],
                'bg' => $check['bg'],
                'ratio' => $ratio,
                'required' => $check['required'],
                'pass' => $pass,
            ];
        }

        return [
            'pass' => $allPass,
            'pairs' => $pairs,
        ];
    }

    /**
     * Adjust failing foreground and UI tokens to meet WCAG 2.2 contrast thresholds.
     *
     * @return array{
     *     branding: FormBranding,
     *     adjustedTokens: list<string>,
     *     report: array{
     *         pass: bool,
     *         pairs: list<array{fg: string, bg: string, ratio: float, required: float, pass: bool}>,
     *     },
     * }
     */
    public static function autoFix(
        FormBranding $branding,
        bool $dark = false,
        float $textMin = 4.5,
        float $nonTextMin = 3.0,
    ): array {
        $base = $dark ? self::DARK_BASE_TOKENS : self::LIGHT_BASE_TOKENS;
        $overrides = $dark ? $branding->getDarkColors() : $branding->getColors();
        $resolved = [...$base, ...$overrides];
        $fixed = clone $branding;
        /** @var list<string> $adjusted */
        $adjusted = [];

        $surface = $resolved['surface'];
        $surfaceLuminance = ColorParser::relativeLuminance(ColorParser::parse($surface));
        $direction = $surfaceLuminance >= 0.5 ? -1.0 : 1.0;

        foreach ([
            ['token' => 'primary', 'min' => $textMin],
            ['token' => 'danger', 'min' => $textMin],
            ['token' => 'border', 'min' => $nonTextMin],
            ['token' => 'ring', 'min' => $nonTextMin],
        ] as $spec) {
            $uiToken = $spec['token'];
            $minRatio = $spec['min'];
            $current = $resolved[$uiToken];
            if (ColorParser::contrastRatio($current, $surface) >= $minRatio) {
                continue;
            }

            $candidate = self::stepLightnessUntilContrast($current, $surface, $minRatio, $direction);
            $nextValue = $candidate ?? $base[$uiToken];
            $resolved[$uiToken] = $nextValue;
            self::applyColor($fixed, $uiToken, $nextValue, $dark);
            $adjusted[] = $uiToken;
        }

        foreach ([
            ['fg' => 'surface-foreground', 'bg' => 'surface'],
            ['fg' => 'primary-foreground', 'bg' => 'primary'],
        ] as $pair) {
            $fgToken = $pair['fg'];
            $bgValue = $resolved[$pair['bg']];
            $currentFg = $resolved[$fgToken];

            if (ColorParser::contrastRatio($currentFg, $bgValue) >= $textMin) {
                continue;
            }

            $nearBlackRatio = ColorParser::contrastRatio(self::NEAR_BLACK, $bgValue);
            $whiteRatio = ColorParser::contrastRatio(self::WHITE, $bgValue);
            $bestFg = $whiteRatio >= $nearBlackRatio ? self::WHITE : self::NEAR_BLACK;

            if (max($nearBlackRatio, $whiteRatio) < $textMin) {
                $bestFg = $base[$fgToken];
            }

            $resolved[$fgToken] = $bestFg;
            self::applyColor($fixed, $fgToken, $bestFg, $dark);
            $adjusted[] = $fgToken;
        }

        $report = self::check($fixed, $dark, $textMin, $nonTextMin);

        return [
            'branding' => $fixed,
            'adjustedTokens' => array_values(array_unique($adjusted)),
            'report' => $report,
        ];
    }

    private static function stepLightnessUntilContrast(
        string $color,
        string $surface,
        float $minRatio,
        float $direction,
    ): ?string {
        $oklch = ColorParser::parse($color);

        for ($step = 1; $step <= self::MAX_ADJUST_STEPS; $step++) {
            $oklch = ColorParser::adjustLightness($oklch, self::LIGHTNESS_STEP * $direction);
            if (ColorParser::contrastRatio($oklch, $surface) >= $minRatio) {
                return ColorParser::formatOklch($oklch);
            }
        }

        return null;
    }

    private static function applyColor(FormBranding $branding, string $token, string $value, bool $dark): void
    {
        if ($dark) {
            $branding->darkColor($token, $value);
        } else {
            $branding->color($token, $value);
        }
    }
}

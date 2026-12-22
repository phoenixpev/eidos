<?php

declare(strict_types=1);

namespace Eidos\Forms\Reporting;

use Eidos\Forms\Fields\FieldPreset;
use Eidos\Forms\Fields\Options\Option;
use Eidos\Forms\Fields\RadioGroup;

final class ScalePresets
{
    public static function register(): void
    {
        FieldPreset::register('nps', static fn (string $name): RadioGroup => self::nps($name));
        FieldPreset::register('likert.agreement5', static fn (string $name): RadioGroup => self::likert($name, LikertScale::Agreement5));
        FieldPreset::register('likert.agreement7', static fn (string $name): RadioGroup => self::likert($name, LikertScale::Agreement7));
        FieldPreset::register('likert.frequency5', static fn (string $name): RadioGroup => self::likert($name, LikertScale::Frequency5));
        FieldPreset::register('likert.satisfaction5', static fn (string $name): RadioGroup => self::likert($name, LikertScale::Satisfaction5));
        FieldPreset::register('likert.importance5', static fn (string $name): RadioGroup => self::likert($name, LikertScale::Importance5));
        FieldPreset::register('likert.likelihood5', static fn (string $name): RadioGroup => self::likert($name, LikertScale::Likelihood5));
        FieldPreset::register('csat5', static fn (string $name): RadioGroup => self::csat5($name));
        FieldPreset::register('ces7', static fn (string $name): RadioGroup => self::ces7($name));
    }

    public static function nps(string $name): RadioGroup
    {
        $options = [];
        for ($i = 0; $i <= 10; $i++) {
            $label = match ($i) {
                0 => 'Not at all likely',
                10 => 'Extremely likely',
                default => (string) $i,
            };
            $options[] = Option::make($i, $label);
        }

        return RadioGroup::make($name)
            ->options($options)
            ->layout('scale')
            ->scaleStackOn(self::configuredStackBreakpoint())
            ->colorize(self::configuredNpsColorize())
            ->rules(['integer', 'between:0,10'])
            ->reporting(ReportingMeta::nps());
    }

    public static function likert(string $name, LikertScale $scale): RadioGroup
    {
        $options = [];
        foreach ($scale->defaultLabels() as $value => $label) {
            $options[] = Option::make($value, $label);
        }

        return RadioGroup::make($name)
            ->options($options)
            ->layout('scale')
            ->scaleStackOn(self::configuredStackBreakpoint())
            ->rules(['integer', "between:{$scale->min()},{$scale->max()}"])
            ->reporting(ReportingMeta::likert($scale));
    }

    public static function csat5(string $name): RadioGroup
    {
        $options = [];
        foreach (LikertScale::Csat5->defaultLabels() as $value => $label) {
            $options[] = Option::make($value, $label);
        }

        return RadioGroup::make($name)
            ->options($options)
            ->layout('scale')
            ->scaleStackOn(self::configuredStackBreakpoint())
            ->rules(['integer', 'between:1,5'])
            ->reporting(ReportingMeta::csat(LikertScale::Csat5));
    }

    public static function ces7(string $name): RadioGroup
    {
        $options = [];
        foreach (LikertScale::Ces7->defaultLabels() as $value => $label) {
            $options[] = Option::make($value, $label);
        }

        return RadioGroup::make($name)
            ->options($options)
            ->layout('scale')
            ->scaleStackOn(self::configuredStackBreakpoint())
            ->rules(['integer', 'between:1,7'])
            ->reporting(ReportingMeta::ces());
    }

    private static function configuredStackBreakpoint(): ?string
    {
        if (! function_exists('config')) {
            return 'sm';
        }

        $value = config('form-builder.presets.scales.stack_breakpoint', 'sm');

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function configuredNpsColorize(): bool
    {
        if (! function_exists('config')) {
            return false;
        }

        return config('form-builder.presets.scales.nps_colorize', false) === true;
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use BackedEnum;
use Eidos\Forms\Contracts\HasColor;
use Eidos\Forms\Contracts\HasDescription;
use Eidos\Forms\Contracts\HasIcon;
use Eidos\Forms\Contracts\HasLabel;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\Exceptions\InvalidEnumMetadataException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use WeakMap;

final class EnumOptionResolver
{
    /** @var list<string> */
    public const SEMANTIC_COLORS = ['primary', 'neutral', 'info', 'success', 'warning', 'danger'];

    private const CSS_COLOR_PATTERN = '/\A(?:#[0-9a-fA-F]{3,8}|oklch\([^);{}\r\n]+\)|rgb\([^);{}\r\n]+\))\z/';

    private const FILAMENT_LABEL = 'Filament\\Support\\Contracts\\HasLabel';

    private const FILAMENT_DESCRIPTION = 'Filament\\Support\\Contracts\\HasDescription';

    private const FILAMENT_ICON = 'Filament\\Support\\Contracts\\HasIcon';

    private const FILAMENT_COLOR = 'Filament\\Support\\Contracts\\HasColor';

    private const MAX_CACHE_ENTRIES_PER_CONTAINER = 1024;

    /** @var WeakMap<object, array<string, OptionItem>>|null */
    private static ?WeakMap $cache = null;

    public static function flushCache(): void
    {
        self::$cache = null;
    }

    public static function isValidColor(string $color): bool
    {
        if (in_array($color, self::SEMANTIC_COLORS, true)) {
            return true;
        }

        return preg_match(self::CSS_COLOR_PATTERN, $color) === 1;
    }

    /**
     * @param  class-string<BackedEnum>  $enumClass
     * @return list<OptionItem>
     */
    public static function resolveAll(
        string $enumClass,
        ?string $locale = null,
        bool $validateColor = true,
    ): array {
        if (! enum_exists($enumClass) || ! is_subclass_of($enumClass, BackedEnum::class)) {
            throw new InvalidEnumMetadataException("Enum class [{$enumClass}] must be a BackedEnum.");
        }

        $items = [];
        foreach ($enumClass::cases() as $case) {
            $items[] = self::resolve($case, $locale, $validateColor);
        }

        return $items;
    }

    public static function resolve(
        BackedEnum $case,
        ?string $locale = null,
        bool $validateColor = true,
    ): OptionItem {
        $resolvedLocale = self::resolveLocale($locale);
        $filamentInterop = self::filamentInteropEnabled();
        $langPrefix = self::labelLangPrefix();
        $tenantKey = self::resolveTenantKey();

        $translator = self::resolveTranslatorObject();
        $cacheKey = implode('|', [
            $resolvedLocale,
            $tenantKey,
            $langPrefix,
            $filamentInterop ? '1' : '0',
            $validateColor ? '1' : '0',
            $case::class,
            $case->name,
        ]);

        if ($translator !== null) {
            if (self::$cache === null) {
                /** @var WeakMap<object, array<string, OptionItem>> $map */
                $map = new WeakMap;
                self::$cache = $map;
            }

            $bucket = self::$cache->offsetExists($translator) ? self::$cache[$translator] : [];
            if (isset($bucket[$cacheKey])) {
                return $bucket[$cacheKey];
            }
        }

        $item = new OptionItem(
            value: $case->value,
            label: self::resolveLabel($case, $resolvedLocale, $filamentInterop, $langPrefix),
            description: self::resolveDescription($case, $filamentInterop),
            icon: self::resolveIcon($case, $filamentInterop),
            color: self::resolveColor($case, $filamentInterop, $validateColor),
        );

        if ($translator !== null && self::$cache !== null) {
            $bucket = self::$cache->offsetExists($translator) ? self::$cache[$translator] : [];
            if (count($bucket) >= self::MAX_CACHE_ENTRIES_PER_CONTAINER) {
                $bucket = [];
            }
            $bucket[$cacheKey] = $item;
            self::$cache[$translator] = $bucket;
        }

        return $item;
    }

    private static function resolveLabel(
        BackedEnum $case,
        string $locale,
        bool $filamentInterop,
        string $langPrefix,
    ): string {
        if ($case instanceof HasLabel) {
            return $case->getLabel();
        }

        if ($filamentInterop && self::implementsInterface($case, self::FILAMENT_LABEL) && method_exists($case, 'getLabel')) {
            $filamentLabel = $case->getLabel();
            if (is_string($filamentLabel)) {
                return $filamentLabel;
            }
        }

        $enumShort = class_basename($case::class);
        $snakeEnum = Str::snake($enumShort);
        $langKey = rtrim($langPrefix, '.').".{$snakeEnum}.{$case->value}";

        $translated = self::translateIfExists($langKey, $locale);
        if ($translated !== null) {
            return $translated;
        }

        return Str::headline($case->name);
    }

    private static function resolveDescription(BackedEnum $case, bool $filamentInterop): ?string
    {
        if ($case instanceof HasDescription) {
            return $case->getDescription();
        }

        if ($filamentInterop && self::implementsInterface($case, self::FILAMENT_DESCRIPTION) && method_exists($case, 'getDescription')) {
            $description = $case->getDescription();

            return is_string($description) ? $description : null;
        }

        return null;
    }

    private static function resolveIcon(BackedEnum $case, bool $filamentInterop): ?string
    {
        if ($case instanceof HasIcon) {
            return $case->getIcon();
        }

        if ($filamentInterop && self::implementsInterface($case, self::FILAMENT_ICON) && method_exists($case, 'getIcon')) {
            $icon = $case->getIcon();
            if (is_string($icon)) {
                return $icon;
            }

            if ($icon instanceof Htmlable) {
                self::logDevWarning("Htmlable icon returned by [{$case::class}::{$case->name}] was ignored; only string icon names are supported.");
            }
        }

        return null;
    }

    private static function resolveColor(BackedEnum $case, bool $filamentInterop, bool $validateColor): ?string
    {
        $color = null;

        if ($case instanceof HasColor) {
            $color = $case->getColor();
        } elseif ($filamentInterop && self::implementsInterface($case, self::FILAMENT_COLOR) && method_exists($case, 'getColor')) {
            $candidate = $case->getColor();
            if (is_string($candidate)) {
                $color = $candidate;
            }
        }

        if ($color === null) {
            return null;
        }

        if ($validateColor && ! self::isValidColor($color)) {
            throw new InvalidEnumMetadataException(
                "Invalid color [{$color}] returned by enum case [{$case::class}::{$case->name}].",
                [
                    'enum' => $case::class,
                    'case' => $case->name,
                    'color' => $color,
                ],
            );
        }

        return $color;
    }

    private static function implementsInterface(object $instance, string $interface): bool
    {
        return interface_exists($interface) && is_a($instance, $interface);
    }

    private static function resolveLocale(?string $locale): string
    {
        if ($locale !== null && trim($locale) !== '') {
            return trim($locale);
        }

        try {
            $container = Container::getInstance();
            if ($container->bound('translator')) {
                $translator = $container->make('translator');
                if (is_object($translator) && method_exists($translator, 'getLocale')) {
                    $resolved = $translator->getLocale();
                    if (is_string($resolved) && trim($resolved) !== '') {
                        return trim($resolved);
                    }
                }
            }
        } catch (\Throwable) {
            // Fall back to default locale when translator is unavailable.
        }

        return 'en';
    }

    private static function filamentInteropEnabled(): bool
    {
        $value = self::readConfig('form-builder.enums.filament_interop', true);

        return is_bool($value) ? $value : true;
    }

    private static function labelLangPrefix(): string
    {
        $value = self::readConfig('form-builder.enums.label_lang_prefix', 'forms.enums');

        return is_string($value) && trim($value) !== '' ? trim($value) : 'forms.enums';
    }

    private static function resolveTenantKey(): string
    {
        try {
            $container = Container::getInstance();
            if (! $container->bound(TenantContext::class)) {
                return '';
            }

            $tenant = $container->make(TenantContext::class)->resolveNormalized(enforceStrict: false);

            return $tenant ?? '';
        } catch (\Throwable) {
            return '';
        }
    }

    private static function resolveTranslatorObject(): ?object
    {
        try {
            $container = Container::getInstance();
            if (! $container->bound('translator')) {
                return null;
            }

            $translator = $container->make('translator');

            return is_object($translator) ? $translator : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function translateIfExists(string $key, string $locale): ?string
    {
        $translator = self::resolveTranslatorObject();
        if ($translator === null) {
            return null;
        }

        try {
            if (method_exists($translator, 'hasForLocale') && $translator->hasForLocale($key, $locale)) {
                if (method_exists($translator, 'get')) {
                    $translated = $translator->get($key, [], $locale);
                    if (is_string($translated) && $translated !== $key) {
                        return $translated;
                    }
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    private static function readConfig(string $key, mixed $default): mixed
    {
        try {
            $container = Container::getInstance();
            if (! $container->bound('config')) {
                return $default;
            }

            return $container->make('config')->get($key, $default);
        } catch (\Throwable) {
            return $default;
        }
    }

    private static function logDevWarning(string $message): void
    {
        try {
            $container = Container::getInstance();
            $debug = self::readConfig('app.debug', false) === true;
            if (! $debug || ! $container->bound('log')) {
                return;
            }

            $logger = $container->make('log');
            if (is_object($logger) && method_exists($logger, 'warning')) {
                $logger->warning($message);
            }
        } catch (\Throwable) {
            // Never break option resolution on logging failures.
        }
    }
}

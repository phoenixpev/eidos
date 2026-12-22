<?php

declare(strict_types=1);

namespace Eidos\Forms\Engine;

/**
 * Loads shared locale formatting metadata from resources/engine/locale-data.json
 * without relying on PHP's intl/NumberFormatter extension.
 */
final class LocaleData
{
    /**
     * Inline fallback used only when resources/engine/locale-data.json is unavailable.
     *
     * @var array{
     *     decimal: string,
     *     group: string,
     *     grouping: list<int>,
     *     months: list<string>,
     *     monthsShort: list<string>,
     *     weekdays: list<string>,
     *     weekdaysShort: list<string>,
     *     am: string,
     *     pm: string,
     * }
     */
    private const FALLBACK_EN = [
        'decimal' => '.',
        'group' => ',',
        'grouping' => [3],
        'months' => [
            'January', 'February', 'March', 'April', 'May', 'June',
            'July', 'August', 'September', 'October', 'November', 'December',
        ],
        'monthsShort' => [
            'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun',
            'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec',
        ],
        'weekdays' => [
            'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday',
        ],
        'weekdaysShort' => [
            'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat',
        ],
        'am' => 'AM',
        'pm' => 'PM',
    ];

    /**
     * @param  array<string, array{
     *     decimal: string,
     *     group: string,
     *     grouping: list<int>,
     *     months: list<string>,
     *     monthsShort: list<string>,
     *     weekdays: list<string>,
     *     weekdaysShort: list<string>,
     *     am: string,
     *     pm: string,
     * }>  $locales
     */
    public function __construct(
        private readonly string $fallback = 'en',
        private readonly array $locales = ['en' => self::FALLBACK_EN],
    ) {}

    public static function default(?string $path = null): self
    {
        $resolvedPath = $path ?? Engine::localeDataPath();

        if (! is_file($resolvedPath) || ! is_readable($resolvedPath)) {
            return new self;
        }

        $raw = file_get_contents($resolvedPath);
        if ($raw === false) {
            return new self;
        }

        return self::fromJson($raw);
    }

    public static function fromJson(string $json): self
    {
        $decoded = json_decode($json, true);
        if (! is_array($decoded)) {
            return new self;
        }

        $fallback = isset($decoded['fallback']) && is_string($decoded['fallback']) && $decoded['fallback'] !== ''
            ? self::normalizeTag($decoded['fallback'])
            : 'en';

        $rawLocales = $decoded['locales'] ?? null;
        if (! is_array($rawLocales)) {
            return new self($fallback, ['en' => self::FALLBACK_EN]);
        }

        /** @var array<string, array{decimal: string, group: string, grouping: list<int>, months: list<string>, monthsShort: list<string>, weekdays: list<string>, weekdaysShort: list<string>, am: string, pm: string}> $locales */
        $locales = [];

        foreach ($rawLocales as $tag => $entry) {
            if (! is_string($tag) || ! is_array($entry)) {
                continue;
            }

            $normalized = self::normalizeEntry($entry);
            if ($normalized !== null) {
                $locales[self::normalizeTag($tag)] = $normalized;
            }
        }

        if ($locales === []) {
            return new self;
        }

        if (! isset($locales[$fallback])) {
            $fallback = array_key_exists('en', $locales) ? 'en' : array_key_first($locales);
        }

        return new self($fallback, $locales);
    }

    public function resolveTag(string $locale): string
    {
        $candidate = self::normalizeTag($locale);
        if ($candidate === '') {
            return $this->fallback;
        }

        $lowerMap = [];
        foreach (array_keys($this->locales) as $key) {
            $lowerMap[strtolower($key)] = $key;
        }

        $lower = strtolower($candidate);
        if (isset($lowerMap[$lower])) {
            return $lowerMap[$lower];
        }

        $lang = explode('-', $lower)[0];
        if (isset($lowerMap[$lang])) {
            return $lowerMap[$lang];
        }

        foreach ($lowerMap as $keyLower => $canonical) {
            if (str_starts_with($keyLower, $lang.'-')) {
                return $canonical;
            }
        }

        return $this->fallback;
    }

    /**
     * @return array{
     *     decimal: string,
     *     group: string,
     *     grouping: list<int>,
     *     months: list<string>,
     *     monthsShort: list<string>,
     *     weekdays: list<string>,
     *     weekdaysShort: list<string>,
     *     am: string,
     *     pm: string,
     * }
     */
    public function resolve(string $locale): array
    {
        $tag = $this->resolveTag($locale);

        return $this->locales[$tag] ?? $this->locales[$this->fallback] ?? self::FALLBACK_EN;
    }

    /**
     * @return list<string>
     */
    public function availableLocales(): array
    {
        return array_keys($this->locales);
    }

    private static function normalizeTag(string $tag): string
    {
        return str_replace('_', '-', trim($tag));
    }

    /**
     * @param  array<mixed, mixed>  $entry
     * @return array{
     *     decimal: string,
     *     group: string,
     *     grouping: list<int>,
     *     months: list<string>,
     *     monthsShort: list<string>,
     *     weekdays: list<string>,
     *     weekdaysShort: list<string>,
     *     am: string,
     *     pm: string,
     * }|null
     */
    private static function normalizeEntry(array $entry): ?array
    {
        $decimal = $entry['decimal'] ?? null;
        $group = $entry['group'] ?? null;
        $rawGrouping = $entry['grouping'] ?? null;
        $months = $entry['months'] ?? null;
        $monthsShort = $entry['monthsShort'] ?? null;
        $weekdays = $entry['weekdays'] ?? null;
        $weekdaysShort = $entry['weekdaysShort'] ?? null;
        $am = $entry['am'] ?? null;
        $pm = $entry['pm'] ?? null;

        if (
            ! is_string($decimal)
            || ! is_string($group)
            || ! is_array($rawGrouping)
            || ! is_array($months) || count($months) !== 12
            || ! is_array($monthsShort) || count($monthsShort) !== 12
            || ! is_array($weekdays) || count($weekdays) !== 7
            || ! is_array($weekdaysShort) || count($weekdaysShort) !== 7
            || ! is_string($am)
            || ! is_string($pm)
        ) {
            return null;
        }

        $grouping = [];
        foreach ($rawGrouping as $size) {
            if (is_int($size) && $size > 0) {
                $grouping[] = $size;
            }
        }
        if ($grouping === []) {
            $grouping = [3];
        }

        $monthsList = self::toStringList($months, 12);
        $monthsShortList = self::toStringList($monthsShort, 12);
        $weekdaysList = self::toStringList($weekdays, 7);
        $weekdaysShortList = self::toStringList($weekdaysShort, 7);

        if (
            $monthsList === null
            || $monthsShortList === null
            || $weekdaysList === null
            || $weekdaysShortList === null
        ) {
            return null;
        }

        return [
            'decimal' => $decimal,
            'group' => $group,
            'grouping' => $grouping,
            'months' => $monthsList,
            'monthsShort' => $monthsShortList,
            'weekdays' => $weekdaysList,
            'weekdaysShort' => $weekdaysShortList,
            'am' => $am,
            'pm' => $pm,
        ];
    }

    /**
     * @param  array<mixed, mixed>  $values
     * @return list<string>|null
     */
    private static function toStringList(array $values, int $expectedCount): ?array
    {
        $list = [];
        foreach ($values as $value) {
            if (! is_string($value)) {
                return null;
            }
            $list[] = $value;
        }

        return count($list) === $expectedCount ? $list : null;
    }
}

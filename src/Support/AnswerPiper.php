<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use stdClass;

/**
 * Single-pass plain-text answer-piping interpolator (`{{ path | filter }}`).
 *
 * Never executes arbitrary code, never re-parses substituted values, and never
 * emits raw HTML semantics. HTML/Blade/PDF/email sinks must use `interpolateHtml()`.
 */
final class AnswerPiper
{
    private const MAX_TEMPLATE_LENGTH = 8192;

    private const MAX_PLACEHOLDERS = 64;

    private const MAX_DECIMALS = 6;

    /** @var list<string> */
    private const FORBIDDEN_SEGMENTS = ['__proto__', 'constructor', 'prototype'];

    /** @var array<string, array{prefix: string, decimals: int}> */
    private const CURRENCY_MAP = [
        'USD' => ['prefix' => '$', 'decimals' => 2],
        'GBP' => ['prefix' => '£', 'decimals' => 2],
        'EUR' => ['prefix' => '€', 'decimals' => 2],
        'JPY' => ['prefix' => '¥', 'decimals' => 0],
        'KRW' => ['prefix' => '₩', 'decimals' => 0],
        'CAD' => ['prefix' => 'CA$', 'decimals' => 2],
        'AUD' => ['prefix' => 'A$', 'decimals' => 2],
        'CHF' => ['prefix' => 'CHF ', 'decimals' => 2],
        'INR' => ['prefix' => '₹', 'decimals' => 2],
    ];

    /** @var list<string> */
    private const SHORT_MONTHS = [
        'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun',
        'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec',
    ];

    /**
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, mixed>  $variables
     * @param  list<string>  $redactedPaths
     * @param  list<string>  $framePrefixes  Outermost-to-innermost row prefixes (e.g. `['items.0']`).
     */
    public static function interpolate(
        string $template,
        array $state,
        array $frames = [],
        array $variables = [],
        array $redactedPaths = [],
        array $framePrefixes = [],
    ): string {
        if ($template === '' || ! str_contains($template, '{{')) {
            return $template;
        }

        if (mb_strlen($template, 'UTF-8') > self::MAX_TEMPLATE_LENGTH) {
            return $template;
        }

        $redactedLookup = self::buildRedactedLookup($redactedPaths);
        $output = '';
        $offset = 0;
        $replacements = 0;

        while (($openPos = strpos($template, '{{', $offset)) !== false) {
            // Escape sequence `\{{` emits literal `{{` without consuming placeholder budget.
            if ($openPos > $offset && $template[$openPos - 1] === '\\') {
                $output .= substr($template, $offset, $openPos - $offset - 1).'{{';
                $offset = $openPos + 2;

                continue;
            }

            if ($replacements >= self::MAX_PLACEHOLDERS) {
                $output .= substr($template, $offset);
                $offset = strlen($template);

                break;
            }

            $closePos = self::findClosingBraces($template, $openPos + 2);
            if ($closePos === null) {
                $output .= substr($template, $offset);
                $offset = strlen($template);

                break;
            }

            $output .= substr($template, $offset, $openPos - $offset);
            $rawToken = substr($template, $openPos, ($closePos + 2) - $openPos);
            $inner = trim(substr($template, $openPos + 2, $closePos - ($openPos + 2)));

            $evaluated = self::evaluateExpression($inner, $state, $frames, $variables, $redactedLookup, $framePrefixes);
            if ($evaluated === null) {
                $output .= $rawToken;
            } else {
                $output .= $evaluated;
                $replacements++;
            }

            $offset = $closePos + 2;
        }

        if ($offset < strlen($template)) {
            $output .= substr($template, $offset);
        }

        return $output;
    }

    /**
     * Plain-text interpolate followed by strict HTML entity escaping for Blade/PDF/email sinks.
     *
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, mixed>  $variables
     * @param  list<string>  $redactedPaths
     * @param  list<string>  $framePrefixes  Outermost-to-innermost row prefixes (e.g. `['items.0']`).
     */
    public static function interpolateHtml(
        string $template,
        array $state,
        array $frames = [],
        array $variables = [],
        array $redactedPaths = [],
        array $framePrefixes = [],
    ): string {
        return htmlspecialchars(
            self::interpolate($template, $state, $frames, $variables, $redactedPaths, $framePrefixes),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8',
        );
    }

    /**
     * Returns null when the expression inside `{{ ... }}` is invalid and should remain literal.
     *
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, mixed>  $variables
     * @param  array<string, true>  $redactedLookup
     * @param  list<string>  $framePrefixes
     */
    private static function evaluateExpression(
        string $inner,
        array $state,
        array $frames,
        array $variables,
        array $redactedLookup,
        array $framePrefixes,
    ): ?string {
        if ($inner === '') {
            return null;
        }

        $segments = self::splitPipeline($inner);
        $target = trim($segments[0]);

        if (! self::isValidTarget($target)) {
            return null;
        }

        $value = self::resolveTarget($target, $state, $frames, $variables, $redactedLookup, $framePrefixes);

        $count = count($segments);
        for ($i = 1; $i < $count; $i++) {
            $rawFilter = trim($segments[$i]);
            if ($rawFilter === '') {
                continue;
            }

            $filter = self::parseFilter($rawFilter);
            $value = self::applyFilter($value, $filter['name'], $filter['arg']);
        }

        return self::coerceToText($value);
    }

    /**
     * Locate closing `}}` while skipping delimiters inside quoted filter arguments.
     */
    private static function findClosingBraces(string $template, int $start): ?int
    {
        $length = strlen($template);
        $inQuote = null;

        for ($i = $start; $i < $length; $i++) {
            $char = $template[$i];

            if ($inQuote !== null) {
                if ($char === '\\' && $i + 1 < $length) {
                    $i++;

                    continue;
                }

                if ($char === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }

            if ($char === '"' || $char === "'") {
                $inQuote = $char;

                continue;
            }

            if ($char === '}' && $i + 1 < $length && $template[$i + 1] === '}') {
                return $i;
            }
        }

        return null;
    }

    /**
     * Split a placeholder body on top-level `|` characters outside quotes.
     *
     * @return non-empty-list<string>
     */
    private static function splitPipeline(string $inner): array
    {
        $parts = [];
        $current = '';
        $length = strlen($inner);
        $inQuote = null;

        for ($i = 0; $i < $length; $i++) {
            $char = $inner[$i];

            if ($inQuote !== null) {
                $current .= $char;
                if ($char === '\\' && $i + 1 < $length) {
                    $i++;
                    $current .= $inner[$i];

                    continue;
                }

                if ($char === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }

            if ($char === '"' || $char === "'") {
                $inQuote = $char;
                $current .= $char;

                continue;
            }

            if ($char === '|') {
                $parts[] = $current;
                $current = '';

                continue;
            }

            $current .= $char;
        }

        $parts[] = $current;

        return $parts;
    }

    /**
     * @return array{name: string, arg: ?string}
     */
    private static function parseFilter(string $rawFilter): array
    {
        $colonPos = strpos($rawFilter, ':');
        if ($colonPos === false) {
            return [
                'name' => strtolower(trim($rawFilter)),
                'arg' => null,
            ];
        }

        $name = strtolower(trim(substr($rawFilter, 0, $colonPos)));
        $rawArg = trim(substr($rawFilter, $colonPos + 1));

        return [
            'name' => $name,
            'arg' => self::parseFilterArg($rawArg),
        ];
    }

    private static function parseFilterArg(string $rawArg): string
    {
        $length = strlen($rawArg);
        if ($length >= 2 && ($rawArg[0] === '"' || $rawArg[0] === "'")) {
            $quote = $rawArg[0];
            if ($rawArg[$length - 1] === $quote && self::hasMatchingClosingQuote($rawArg, $quote)) {
                $body = substr($rawArg, 1, $length - 2);
                $unescaped = preg_replace_callback(
                    '/\\\\([\\\\"\'])/',
                    static fn (array $matches): string => $matches[1],
                    $body,
                );

                return $unescaped ?? $body;
            }
        }

        return $rawArg;
    }

    private static function hasMatchingClosingQuote(string $rawArg, string $quote): bool
    {
        $length = strlen($rawArg);
        for ($i = 1; $i < $length - 1; $i++) {
            if ($rawArg[$i] === '\\') {
                $i++;

                continue;
            }

            if ($rawArg[$i] === $quote) {
                return false;
            }
        }

        return true;
    }

    private static function isValidTarget(string $target): bool
    {
        if ($target === '') {
            return false;
        }

        if (preg_match('/^\$[A-Za-z_][A-Za-z0-9_]*$/', $target) === 1) {
            return true;
        }

        return preg_match('/^(?:\$\.|(?:\.\.\/)+)?[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*$/', $target) === 1;
    }

    /**
     * @param  list<string>  $redactedPaths
     * @return array<string, true>
     */
    private static function buildRedactedLookup(array $redactedPaths): array
    {
        $lookup = [];
        foreach ($redactedPaths as $path) {
            if ($path !== '') {
                $lookup[$path] = true;
            }
        }

        return $lookup;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, mixed>  $variables
     * @param  array<string, true>  $redactedLookup
     * @param  list<string>  $framePrefixes
     */
    private static function resolveTarget(
        string $target,
        array $state,
        array $frames,
        array $variables,
        array $redactedLookup,
        array $framePrefixes,
    ): mixed {
        if (self::isRedacted($target, $frames, $redactedLookup, $framePrefixes)) {
            return null;
        }

        if (preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)$/', $target, $matches) === 1) {
            return $variables[$matches[1]] ?? null;
        }

        if (self::hasForbiddenSegment($target)) {
            return null;
        }

        return PathResolver::resolve($state, $target, $frames);
    }

    /**
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, true>  $redactedLookup
     * @param  list<string>  $framePrefixes
     */
    private static function isRedacted(
        string $target,
        array $frames,
        array $redactedLookup,
        array $framePrefixes,
    ): bool {
        if ($redactedLookup === []) {
            return false;
        }

        if (isset($redactedLookup[$target])) {
            return true;
        }

        // Computed variables use a distinct `$var` namespace and only match exact entries.
        if (preg_match('/^\$[A-Za-z_][A-Za-z0-9_]*$/', $target) === 1) {
            return false;
        }

        $rootPath = self::resolveRootPath($target, count($frames));
        if ($rootPath !== null && self::matchesRedactedPath($rootPath, $redactedLookup)) {
            return true;
        }

        if (! str_starts_with($target, '$.') && ! str_starts_with($target, '../')) {
            return false;
        }

        if ($framePrefixes !== []) {
            $resolved = PathResolver::resolveAbsolutePath($target, $framePrefixes);

            return $resolved !== null && self::matchesRedactedPath($resolved, $redactedLookup);
        }

        if ($frames !== [] && $rootPath === null) {
            $relativeRemainder = self::stripRelativePrefix($target);
            if ($relativeRemainder !== '') {
                $suffix = '.'.$relativeRemainder;
                foreach (array_keys($redactedLookup) as $redactedPath) {
                    if (str_ends_with($redactedPath, $suffix)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, true>  $redactedLookup
     */
    private static function matchesRedactedPath(string $path, array $redactedLookup): bool
    {
        if (isset($redactedLookup[$path])) {
            return true;
        }

        $collapsed = preg_replace('/\.\d+(?=\.)/', '', $path);
        if (is_string($collapsed) && isset($redactedLookup[$collapsed])) {
            return true;
        }

        $wildcard = preg_replace('/(?<=\.)\d+(?=\.|$)/', '*', $path);

        return is_string($wildcard) && isset($redactedLookup[$wildcard]);
    }

    private static function stripRelativePrefix(string $target): string
    {
        if (str_starts_with($target, '$.')) {
            return substr($target, 2);
        }

        $remainder = $target;
        while (str_starts_with($remainder, '../')) {
            $remainder = substr($remainder, 3);
        }

        return $remainder;
    }

    private static function resolveRootPath(string $target, int $frameDepth): ?string
    {
        if (str_starts_with($target, '$.')) {
            return $frameDepth === 0 ? substr($target, 2) : null;
        }

        if (str_starts_with($target, '../')) {
            $remainder = $target;
            $upCount = 0;

            while (str_starts_with($remainder, '../')) {
                $upCount++;
                $remainder = substr($remainder, 3);
            }

            return $upCount === $frameDepth && $remainder !== '' ? $remainder : null;
        }

        return $target;
    }

    private static function hasForbiddenSegment(string $target): bool
    {
        foreach (explode('.', self::stripRelativePrefix($target)) as $segment) {
            if (in_array($segment, self::FORBIDDEN_SEGMENTS, true)) {
                return true;
            }
        }

        return false;
    }

    private static function applyFilter(mixed $value, string $name, ?string $arg): mixed
    {
        return match ($name) {
            'fallback', 'default' => self::isEmpty($value) ? ($arg ?? '') : $value,
            'upper' => self::isEmpty($value) ? $value : mb_strtoupper(self::coerceToText($value), 'UTF-8'),
            'lower' => self::isEmpty($value) ? $value : mb_strtolower(self::coerceToText($value), 'UTF-8'),
            'title' => self::isEmpty($value) ? $value : self::toTitleCase(self::coerceToText($value)),
            'trim' => is_string($value)
                ? self::unicodeTrim($value)
                : (self::isEmpty($value) ? $value : self::unicodeTrim(self::coerceToText($value))),
            'number' => self::formatNumber($value, $arg),
            'currency' => self::formatCurrency($value, $arg),
            'date' => self::formatDate($value, $arg),
            'join' => (is_array($value) && array_is_list($value))
                ? implode($arg ?? ', ', self::flattenArrayItems($value))
                : $value,
            'count' => self::formatCount($value),
            default => $value,
        };
    }

    private static function toTitleCase(string $text): string
    {
        $converted = preg_replace_callback(
            '/\S+/u',
            static fn (array $matches): string => mb_strtoupper(mb_substr($matches[0], 0, 1, 'UTF-8'), 'UTF-8')
                .mb_strtolower(mb_substr($matches[0], 1, null, 'UTF-8'), 'UTF-8'),
            $text,
        );

        return $converted ?? $text;
    }

    private static function unicodeTrim(string $text): string
    {
        $trimmed = preg_replace('/^\s+|\s+$/u', '', $text);

        return $trimmed ?? trim($text);
    }

    private static function formatNumber(mixed $value, ?string $arg): mixed
    {
        $number = self::toNumber($value);
        if ($number === null) {
            return $value;
        }

        $decimals = 0;
        if ($arg !== null && $arg !== '' && preg_match('/^-?\d+$/', $arg) === 1) {
            $decimals = max(0, min(self::MAX_DECIMALS, (int) $arg));
        }

        $rounded = self::roundHalfAwayFromZero($number, $decimals);

        return number_format($rounded, $decimals, '.', ',');
    }

    private static function formatCurrency(mixed $value, ?string $arg): mixed
    {
        $number = self::toNumber($value);
        if ($number === null) {
            return $value;
        }

        $code = ($arg === null || $arg === '') ? 'USD' : strtoupper($arg);
        if (isset(self::CURRENCY_MAP[$code])) {
            $spec = self::CURRENCY_MAP[$code];
        } elseif (preg_match('/^[A-Z]{3}$/', $code) === 1) {
            $spec = ['prefix' => $code.' ', 'decimals' => 2];
        } else {
            $spec = self::CURRENCY_MAP['USD'];
        }

        $rounded = self::roundHalfAwayFromZero($number, $spec['decimals']);
        $isNegative = $rounded < 0.0;
        $formattedAbs = number_format(abs($rounded), $spec['decimals'], '.', ',');

        return ($isNegative ? '-' : '').$spec['prefix'].$formattedAbs;
    }

    private static function formatDate(mixed $value, ?string $arg): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:$|[T\s])/', $value, $matches) !== 1) {
            return $value;
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];

        if (! checkdate($month, $day, $year)) {
            return $value;
        }

        $format = ($arg === null || $arg === '') ? 'YYYY-MM-DD' : $arg;

        return strtr($format, [
            'YYYY' => $matches[1],
            'MMM' => self::SHORT_MONTHS[$month - 1],
            'MM' => $matches[2],
            'DD' => $matches[3],
        ]);
    }

    private static function formatCount(mixed $value): string
    {
        if (is_array($value) && array_is_list($value)) {
            return (string) count($value);
        }

        return self::isEmpty($value) ? '0' : '1';
    }

    private static function isEmpty(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (is_string($value)) {
            return self::unicodeTrim($value) === '';
        }

        if (is_array($value)) {
            return $value === [];
        }

        return false;
    }

    private static function toNumber(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            $float = (float) $value;

            return is_finite($float) ? ($float == 0.0 ? 0.0 : $float) : null;
        }

        if (is_string($value)) {
            $trimmed = self::unicodeTrim($value);
            if ($trimmed === '' || preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)$/', $trimmed) !== 1) {
                return null;
            }

            $float = (float) $trimmed;

            return is_finite($float) ? ($float == 0.0 ? 0.0 : $float) : null;
        }

        return null;
    }

    private static function roundHalfAwayFromZero(float $value, int $decimals): float
    {
        $rounded = round($value, $decimals, PHP_ROUND_HALF_UP);

        return $rounded == 0.0 ? 0.0 : $rounded;
    }

    private static function coerceToText(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                return '';
            }

            return $value == 0.0 ? '0' : (string) $value;
        }

        if (is_string($value)) {
            return $value;
        }

        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        if (is_array($value)) {
            if (array_is_list($value)) {
                return implode(', ', self::flattenArrayItems($value));
            }

            if (
                array_key_exists('start', $value)
                && array_key_exists('end', $value)
                && is_string($value['start'])
                && is_string($value['end'])
            ) {
                if ($value['start'] === '' && $value['end'] === '') {
                    return '';
                }

                return $value['start'].' – '.$value['end'];
            }

            if (
                array_key_exists('name', $value)
                && array_key_exists('token', $value)
                && is_string($value['name'])
                && is_string($value['token'])
            ) {
                return $value['name'];
            }

            if (
                array_key_exists('label', $value)
                && (
                    is_string($value['label'])
                    || is_int($value['label'])
                    || is_float($value['label'])
                    || is_bool($value['label'])
                )
            ) {
                return self::coerceToText($value['label']);
            }
        }

        return '';
    }

    /**
     * @param  list<mixed>  $items
     * @return list<string>
     */
    private static function flattenArrayItems(array $items): array
    {
        $result = [];

        foreach ($items as $item) {
            if ($item instanceof stdClass) {
                $item = get_object_vars($item);
            }

            if (is_array($item)) {
                if (array_is_list($item)) {
                    foreach (self::flattenArrayItems($item) as $nested) {
                        $result[] = $nested;
                    }

                    continue;
                }

                if (array_key_exists('label', $item) && $item['label'] !== null && is_scalar($item['label'])) {
                    $coerced = self::coerceToText($item['label']);
                } elseif (array_key_exists('name', $item) && $item['name'] !== null && is_scalar($item['name'])) {
                    $coerced = self::coerceToText($item['name']);
                } else {
                    $coerced = self::coerceToText($item);
                }

                if ($coerced !== '') {
                    $result[] = $coerced;
                }

                continue;
            }

            if ($item === null) {
                continue;
            }

            $coerced = self::coerceToText($item);
            if ($coerced !== '') {
                $result[] = $coerced;
            }
        }

        return $result;
    }
}

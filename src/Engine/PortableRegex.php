<?php

declare(strict_types=1);

namespace Eidos\Forms\Engine;

use Eidos\Forms\Exceptions\InvalidConditionException;
use Psr\Log\LoggerInterface;

/**
 * Validates and rewrites regex patterns into the cross-engine portable subset (E10 §9.4).
 * Rejects backreferences, lookarounds, possessive/atomic groups, inline flags, \b/\B,
 * nested-quantifier ReDoS patterns, and patterns longer than 512 characters.
 */
final class PortableRegex
{
    private const MAX_COMPILED_CACHE = 256;

    private const MAX_ADJACENT_UNBOUNDED_QUANTIFIERS = 3;

    private const MAX_CODE_POINT = 0x10FFFF;

    /** @var array<string, array{output: string, delimited: string}> */
    private static array $compiledCache = [];

    /** @var list<string> */
    private const ALLOWED_UNICODE_PROPS = ['L', 'M', 'N', 'P', 'S', 'Z'];

    /** @var list<string> */
    private const ALLOWED_ESCAPES = ['\\', '.', '^', '$', '*', '+', '?', '(', ')', '[', ']', '{', '}', '|', '/', 'n', 'r', 't', 'f', 'v'];

    /** @var list<string> */
    private const ALLOWED_CLASS_ESCAPES = ['\\', '.', '^', '$', '*', '+', '?', '(', ')', '[', ']', '{', '}', '|', '/', '-', 'n', 'r', 't', 'f', 'v'];

    /**
     * Validate and compile a pattern to its ASCII-portable form.
     *
     * @throws InvalidConditionException
     */
    public static function compile(string $pattern, int $maxLength = Engine::MAX_REGEX_PATTERN_LENGTH): string
    {
        return self::compileEntry($pattern, $maxLength)['output'];
    }

    /**
     * @return array{output: string, delimited: string}
     *
     * @throws InvalidConditionException
     */
    private static function compileEntry(string $pattern, int $maxLength): array
    {
        $cacheKey = "{$maxLength}:{$pattern}";
        if (isset(self::$compiledCache[$cacheKey])) {
            $entry = self::$compiledCache[$cacheKey];
            unset(self::$compiledCache[$cacheKey]);
            self::$compiledCache[$cacheKey] = $entry;

            return $entry;
        }

        if (mb_strlen($pattern, 'UTF-8') > $maxLength) {
            throw new InvalidConditionException(
                "Regex pattern exceeds maximum length of {$maxLength} characters.",
                'invalid_regex',
                'E_DEPTH',
                ['maxLength' => $maxLength],
            );
        }

        $len = strlen($pattern);
        $i = 0;
        $output = '';
        $atomCanQuantify = false;

        /**
         * @var list<array{
         *     hasQuantifier: bool,
         *     hasOverlappingAlternation: bool,
         *     branches: list<array{
         *         firstStarted: bool,
         *         firstSet: array{ranges: list<array{0: int, 1: int}>, props: list<string>, unknown: bool},
         *         adjacentUnbounded: int,
         *         pendingReset: bool,
         *     }>,
         * }> $groupStack
         */
        $groupStack = [[
            'hasQuantifier' => false,
            'hasOverlappingAlternation' => false,
            'branches' => [self::emptyBranch()],
        ]];
        $closedGroupHasQuantifier = false;
        $closedGroupHasOverlappingAlt = false;
        $justClosedGroup = false;

        while ($i < $len) {
            $ch = $pattern[$i];

            if ($ch === '\\') {
                if ($i + 1 >= $len) {
                    throw new InvalidConditionException('Trailing backslash in regex pattern.', 'invalid_regex');
                }
                $next = $pattern[$i + 1];
                $i += 2;
                $atomSet = self::escapeFirstSet($next, $pattern, $i);
                $output .= self::rewriteEscape($next, $pattern, $i);
                self::recordConsumingAtom($groupStack, $atomSet);
                $atomCanQuantify = true;
                $justClosedGroup = false;

                continue;
            }

            if ($ch === '[') {
                $classResult = self::parseCharClass($pattern, $i, $len);
                $output .= $classResult['output'];
                $i = $classResult['nextIndex'];
                self::recordConsumingAtom($groupStack, $classResult['firstSet']);
                $atomCanQuantify = true;
                $justClosedGroup = false;

                continue;
            }

            if ($ch === '(') {
                self::commitPendingReset($groupStack);
                $justClosedGroup = false;
                $atomCanQuantify = false;

                if ($i + 1 < $len && $pattern[$i + 1] === '?') {
                    if ($i + 2 >= $len || $pattern[$i + 2] !== ':') {
                        throw new InvalidConditionException(
                            'Lookaround, atomic groups, inline flags, and named groups are not allowed in portable regex.',
                            'invalid_regex',
                        );
                    }
                    $output .= '(?:';
                    $i += 3;
                } else {
                    $output .= '(';
                    $i++;
                }

                $groupStack[] = [
                    'hasQuantifier' => false,
                    'hasOverlappingAlternation' => false,
                    'branches' => [self::emptyBranch()],
                ];

                continue;
            }

            if ($ch === ')') {
                if (count($groupStack) <= 1) {
                    throw new InvalidConditionException('Unmatched closing parenthesis in regex pattern.', 'invalid_regex');
                }

                $closed = array_pop($groupStack);
                $closedGroupHasQuantifier = $closed['hasQuantifier'];
                $analysis = self::analyzeClosedGroup($closed);
                $closedGroupHasOverlappingAlt = $analysis['hasOverlappingAlternation'];

                $parent = array_pop($groupStack);
                if ($closedGroupHasQuantifier) {
                    $parent['hasQuantifier'] = true;
                }
                if ($closedGroupHasOverlappingAlt) {
                    $parent['hasOverlappingAlternation'] = true;
                }

                $branch = array_pop($parent['branches']) ?? self::emptyBranch();
                if (! $branch['firstStarted'] && $analysis['isConsuming']) {
                    $branch['firstStarted'] = true;
                    $branch['firstSet'] = $analysis['firstSet'];
                }

                if ($analysis['maxAdjacentUnbounded'] > 0) {
                    $branch['adjacentUnbounded'] += $analysis['maxAdjacentUnbounded'];
                    $branch['pendingReset'] = false;
                    if ($branch['adjacentUnbounded'] > self::MAX_ADJACENT_UNBOUNDED_QUANTIFIERS) {
                        throw new InvalidConditionException(
                            'Excessive adjacent unbounded quantifiers are rejected in portable regex to prevent ReDoS.',
                            'invalid_regex',
                        );
                    }
                } elseif ($analysis['isConsuming']) {
                    $branch['pendingReset'] = true;
                }

                $parent['branches'][] = $branch;
                $groupStack[] = $parent;

                $output .= ')';
                $atomCanQuantify = true;
                $justClosedGroup = true;
                $i++;

                continue;
            }

            if ($ch === '*' || $ch === '+' || $ch === '?' || $ch === '{') {
                $quantifier = self::parseQuantifier($pattern, $i, $len);
                if ($quantifier !== null) {
                    if (! $atomCanQuantify) {
                        throw new InvalidConditionException(
                            "Quantifier [{$quantifier}] cannot follow non-quantifiable token.",
                            'invalid_regex',
                        );
                    }

                    if ($justClosedGroup && $closedGroupHasQuantifier) {
                        throw new InvalidConditionException(
                            'Nested quantifiers are rejected in portable regex to prevent ReDoS.',
                            'invalid_regex',
                        );
                    }

                    if ($justClosedGroup && $closedGroupHasOverlappingAlt && self::isRepeatingQuantifier($quantifier)) {
                        throw new InvalidConditionException(
                            'Quantified group with overlapping alternation is rejected in portable regex to prevent ReDoS.',
                            'invalid_regex',
                        );
                    }

                    $top = array_pop($groupStack);
                    if ($top === null) {
                        throw new InvalidConditionException('Unmatched closing parenthesis in regex pattern.', 'invalid_regex');
                    }
                    $branch = array_pop($top['branches']) ?? self::emptyBranch();
                    $top['hasQuantifier'] = true;
                    $branch['pendingReset'] = false;

                    if (self::isUnboundedQuantifier($quantifier)) {
                        $branch['adjacentUnbounded'] += 1;
                        if ($branch['adjacentUnbounded'] > self::MAX_ADJACENT_UNBOUNDED_QUANTIFIERS) {
                            throw new InvalidConditionException(
                                'Excessive adjacent unbounded quantifiers are rejected in portable regex to prevent ReDoS.',
                                'invalid_regex',
                            );
                        }
                    } else {
                        $branch['adjacentUnbounded'] = 0;
                    }

                    $top['branches'][] = $branch;
                    $groupStack[] = $top;

                    $output .= $quantifier;
                    $atomCanQuantify = false;
                    $justClosedGroup = false;

                    continue;
                }

                throw new InvalidConditionException(
                    'Invalid or bare brace quantifier in regex pattern.',
                    'invalid_regex',
                );
            }

            if ($ch === '|') {
                $top = array_pop($groupStack);
                if ($top === null) {
                    throw new InvalidConditionException('Unmatched closing parenthesis in regex pattern.', 'invalid_regex');
                }
                $top['branches'][] = self::emptyBranch();
                $groupStack[] = $top;
                $output .= '|';
                $atomCanQuantify = false;
                $justClosedGroup = false;
                $i++;

                continue;
            }

            if ($ch === '^' || $ch === '$') {
                self::commitPendingReset($groupStack);
                $output .= $ch;
                $atomCanQuantify = false;
                $justClosedGroup = false;
                $i++;

                continue;
            }

            if ($ch === '.') {
                self::recordConsumingAtom($groupStack, self::dotFirstSet());
                $output .= '.';
                $atomCanQuantify = true;
                $justClosedGroup = false;
                $i++;

                continue;
            }

            $char = self::readUtf8Char($pattern, $i);
            $ord = mb_check_encoding($char, 'UTF-8') ? mb_ord($char, 'UTF-8') : null;
            $atomSet = $ord !== null
                ? ['ranges' => [[$ord, $ord]], 'props' => [], 'unknown' => false]
                : ['ranges' => [], 'props' => [], 'unknown' => true];
            self::recordConsumingAtom($groupStack, $atomSet);
            $output .= $char;
            $atomCanQuantify = true;
            $justClosedGroup = false;
            $i += strlen($char);
        }

        if (count($groupStack) !== 1) {
            throw new InvalidConditionException('Unclosed group in regex pattern.', 'invalid_regex');
        }

        $delimited = '/'.self::escapeSlashDelimiter($output).'/u';
        set_error_handler(static fn (): bool => true);
        try {
            $valid = preg_match($delimited, '');
        } finally {
            restore_error_handler();
        }

        if ($valid === false) {
            throw new InvalidConditionException('Regex pattern failed to compile.', 'invalid_regex');
        }

        $entry = [
            'output' => $output,
            'delimited' => $delimited,
        ];

        if (count(self::$compiledCache) >= self::MAX_COMPILED_CACHE) {
            unset(self::$compiledCache[array_key_first(self::$compiledCache)]);
        }
        self::$compiledCache[$cacheKey] = $entry;

        return $entry;
    }

    /**
     * Evaluate a pattern against a subject string with length and PCRE error guards.
     */
    public static function matches(
        string $pattern,
        string $subject,
        string $flags = '',
        int $maxPatternLength = Engine::MAX_REGEX_PATTERN_LENGTH,
        int $maxSubjectLength = Engine::MAX_REGEX_SUBJECT_LENGTH,
        ?LoggerInterface $logger = null,
    ): bool {
        if ($flags !== '' && $flags !== 'i') {
            return false;
        }

        if (mb_strlen($subject, 'UTF-8') > $maxSubjectLength) {
            return false;
        }

        try {
            $compiled = self::compileEntry($pattern, $maxPatternLength);
        } catch (InvalidConditionException) {
            return false;
        }

        $delimited = $flags === 'i' ? $compiled['delimited'].'i' : $compiled['delimited'];
        $matched = false;

        set_error_handler(static fn (): bool => true);
        try {
            $result = preg_match($delimited, $subject);
            $error = preg_last_error();

            if ($error !== PREG_NO_ERROR) {
                $logger?->warning('Portable regex evaluation failed with PCRE error.', [
                    'pcre_error' => $error,
                ]);

                return false;
            }

            $matched = $result === 1;
        } finally {
            restore_error_handler();
        }

        return $matched;
    }

    public static function escapeSlashDelimiter(string $pattern): string
    {
        $len = strlen($pattern);
        $out = '';
        $escaped = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $pattern[$i];
            if ($escaped) {
                $out .= $ch;
                $escaped = false;

                continue;
            }
            if ($ch === '\\') {
                $out .= $ch;
                $escaped = true;

                continue;
            }
            if ($ch === '/') {
                $out .= '\\/';

                continue;
            }
            $out .= $ch;
        }

        return $out;
    }

    private static function rewriteEscape(string $next, string $pattern, int &$i): string
    {
        if ($next === 'd') {
            return '[0-9]';
        }
        if ($next === 'w') {
            return '[A-Za-z0-9_]';
        }
        if ($next === 's') {
            return '[\t\n\v\f\r ]';
        }
        if ($next === 'p') {
            return self::parseUnicodeProperty($pattern, $i);
        }
        if ($next === 'b' || $next === 'B') {
            throw new InvalidConditionException('Word boundary escapes (\\b, \\B) are not allowed in portable regex.', 'invalid_regex');
        }
        if ($next === 'D' || $next === 'W' || $next === 'S' || $next === 'P') {
            throw new InvalidConditionException("Escape [\\{$next}] is not allowed in portable regex.", 'invalid_regex');
        }
        if ($next === 'k' || $next === 'g' || ctype_digit($next)) {
            throw new InvalidConditionException('Backreferences are not allowed in portable regex.', 'invalid_regex');
        }
        if (in_array($next, self::ALLOWED_ESCAPES, true)) {
            return '\\'.$next;
        }

        throw new InvalidConditionException("Escape [\\{$next}] is not allowed in portable regex.", 'invalid_regex');
    }

    private static function rewriteClassEscape(string $next, string $pattern, int &$i): string
    {
        if ($next === 'd') {
            return '0-9';
        }
        if ($next === 'w') {
            return 'A-Za-z0-9_';
        }
        if ($next === 's') {
            return '\t\n\v\f\r ';
        }
        if ($next === 'p') {
            return self::parseUnicodeProperty($pattern, $i);
        }
        if ($next === 'D' || $next === 'W' || $next === 'S' || $next === 'P' || $next === 'b' || $next === 'B' || ctype_digit($next)) {
            throw new InvalidConditionException("Escape [\\{$next}] is not allowed inside a portable regex character class.", 'invalid_regex');
        }
        if (in_array($next, self::ALLOWED_CLASS_ESCAPES, true)) {
            return '\\'.$next;
        }

        throw new InvalidConditionException("Escape [\\{$next}] is not allowed in portable regex.", 'invalid_regex');
    }

    private static function parseUnicodeProperty(string $pattern, int &$i): string
    {
        if ($i + 2 >= strlen($pattern) || $pattern[$i] !== '{' || $pattern[$i + 2] !== '}') {
            throw new InvalidConditionException('Unicode property escape must use \\p{X} form.', 'invalid_regex');
        }

        $prop = $pattern[$i + 1];
        if (! in_array($prop, self::ALLOWED_UNICODE_PROPS, true)) {
            throw new InvalidConditionException("Unicode property [\\p{{$prop}}] is not allowed in portable regex.", 'invalid_regex');
        }

        $i += 3;

        return '\\p{'.$prop.'}';
    }

    private static function parseQuantifier(string $pattern, int &$i, int $len): ?string
    {
        $ch = $pattern[$i];
        $raw = '';

        if ($ch === '*' || $ch === '+' || $ch === '?') {
            $raw = $ch;
            $i++;
        } elseif ($ch === '{') {
            if (preg_match('/\G\{(\d+)(,(\d*))?\}/', $pattern, $m, 0, $i) !== 1) {
                return null;
            }
            $raw = $m[0];
            if (isset($m[3]) && $m[3] !== '' && (int) $m[3] < (int) $m[1]) {
                throw new InvalidConditionException("Invalid quantifier range [{$raw}] in regex pattern.", 'invalid_regex');
            }
            $i += strlen($raw);
        } else {
            return null;
        }

        if ($i < $len && $pattern[$i] === '+') {
            throw new InvalidConditionException('Possessive quantifiers are not allowed in portable regex.', 'invalid_regex');
        }

        if ($i < $len && $pattern[$i] === '?') {
            $raw .= '?';
            $i++;
        }

        if ($i < $len && ($pattern[$i] === '*' || $pattern[$i] === '+')) {
            throw new InvalidConditionException('Stacked quantifiers are not allowed in portable regex.', 'invalid_regex');
        }

        return $raw;
    }

    /**
     * @return array{ranges: list<array{0: int, 1: int}>, props: list<string>, unknown: bool}
     */
    private static function emptyFirstSet(): array
    {
        return ['ranges' => [], 'props' => [], 'unknown' => false];
    }

    /**
     * @return array{ranges: list<array{0: int, 1: int}>, props: list<string>, unknown: bool}
     */
    private static function dotFirstSet(): array
    {
        return [
            'ranges' => [[0, 9], [11, 12], [14, 0x2027], [0x202A, self::MAX_CODE_POINT]],
            'props' => [],
            'unknown' => false,
        ];
    }

    /**
     * @return array{
     *     firstStarted: bool,
     *     firstSet: array{ranges: list<array{0: int, 1: int}>, props: list<string>, unknown: bool},
     *     adjacentUnbounded: int,
     *     pendingReset: bool,
     * }
     */
    private static function emptyBranch(): array
    {
        return [
            'firstStarted' => false,
            'firstSet' => self::emptyFirstSet(),
            'adjacentUnbounded' => 0,
            'pendingReset' => false,
        ];
    }

    /**
     * @param  list<array{hasQuantifier: bool, hasOverlappingAlternation: bool, branches: list<array{firstStarted: bool, firstSet: array{ranges: list<array{0: int, 1: int}>, props: list<string>, unknown: bool}, adjacentUnbounded: int, pendingReset: bool}>}>  $groupStack
     */
    private static function commitPendingReset(array &$groupStack): void
    {
        $topIdx = count($groupStack) - 1;
        $branchIdx = count($groupStack[$topIdx]['branches']) - 1;
        if ($groupStack[$topIdx]['branches'][$branchIdx]['pendingReset']) {
            $groupStack[$topIdx]['branches'][$branchIdx]['adjacentUnbounded'] = 0;
            $groupStack[$topIdx]['branches'][$branchIdx]['pendingReset'] = false;
        }
    }

    /**
     * @param  list<array{hasQuantifier: bool, hasOverlappingAlternation: bool, branches: list<array{firstStarted: bool, firstSet: array{ranges: list<array{0: int, 1: int}>, props: list<string>, unknown: bool}, adjacentUnbounded: int, pendingReset: bool}>}>  $groupStack
     * @param  array{ranges: list<array{0: int, 1: int}>, props: list<string>, unknown: bool}  $atomSet
     */
    private static function recordConsumingAtom(array &$groupStack, array $atomSet): void
    {
        $topIdx = count($groupStack) - 1;
        $branchIdx = count($groupStack[$topIdx]['branches']) - 1;
        if ($groupStack[$topIdx]['branches'][$branchIdx]['pendingReset']) {
            $groupStack[$topIdx]['branches'][$branchIdx]['adjacentUnbounded'] = 0;
        }
        $groupStack[$topIdx]['branches'][$branchIdx]['pendingReset'] = true;
        if (! $groupStack[$topIdx]['branches'][$branchIdx]['firstStarted']) {
            $groupStack[$topIdx]['branches'][$branchIdx]['firstStarted'] = true;
            $groupStack[$topIdx]['branches'][$branchIdx]['firstSet'] = $atomSet;
        }
    }

    /**
     * @param  array{hasQuantifier: bool, hasOverlappingAlternation: bool, branches: list<array{firstStarted: bool, firstSet: array{ranges: list<array{0: int, 1: int}>, props: list<string>, unknown: bool}, adjacentUnbounded: int, pendingReset: bool}>}  $closed
     * @return array{hasOverlappingAlternation: bool, firstSet: array{ranges: list<array{0: int, 1: int}>, props: list<string>, unknown: bool}, isConsuming: bool, maxAdjacentUnbounded: int}
     */
    private static function analyzeClosedGroup(array $closed): array
    {
        $hasOverlapping = $closed['hasOverlappingAlternation'];
        $union = self::emptyFirstSet();
        $isConsuming = true;
        $maxAdjacent = 0;
        $hasMultipleBranches = count($closed['branches']) > 1;

        foreach ($closed['branches'] as $branch) {
            $trailing = $branch['pendingReset'] ? 0 : $branch['adjacentUnbounded'];
            if ($trailing > $maxAdjacent) {
                $maxAdjacent = $trailing;
            }

            if (! $branch['firstStarted']) {
                $isConsuming = false;
                if ($hasMultipleBranches) {
                    $hasOverlapping = true;
                }

                continue;
            }

            if ($hasMultipleBranches && ! $hasOverlapping && self::setsOverlap($union, $branch['firstSet'])) {
                $hasOverlapping = true;
            }

            $union = self::unionFirstSets($union, $branch['firstSet']);
        }

        return [
            'hasOverlappingAlternation' => $hasOverlapping,
            'firstSet' => $isConsuming ? $union : ['ranges' => [], 'props' => [], 'unknown' => true],
            'isConsuming' => $isConsuming,
            'maxAdjacentUnbounded' => $maxAdjacent,
        ];
    }

    /**
     * @return array{ranges: list<array{0: int, 1: int}>, props: list<string>, unknown: bool}
     */
    private static function escapeFirstSet(string $next, string $pattern, int $afterEscapeIdx): array
    {
        if ($next === 'd') {
            return ['ranges' => [[48, 57]], 'props' => [], 'unknown' => false];
        }
        if ($next === 'w') {
            return ['ranges' => [[48, 57], [65, 90], [95, 95], [97, 122]], 'props' => [], 'unknown' => false];
        }
        if ($next === 's') {
            return ['ranges' => [[9, 13], [32, 32]], 'props' => [], 'unknown' => false];
        }
        if ($next === 'p') {
            $tmp = $afterEscapeIdx;
            $prop = self::parseUnicodeProperty($pattern, $tmp);

            return ['ranges' => [], 'props' => [substr($prop, 3, 1)], 'unknown' => false];
        }

        $ord = match ($next) {
            'n' => 10,
            'r' => 13,
            't' => 9,
            'f' => 12,
            'v' => 11,
            default => ord($next),
        };

        return ['ranges' => [[$ord, $ord]], 'props' => [], 'unknown' => false];
    }

    /**
     * @return array{output: string, nextIndex: int, firstSet: array{ranges: list<array{0: int, 1: int}>, props: list<string>, unknown: bool}}
     *
     * @throws InvalidConditionException
     */
    private static function parseCharClass(string $pattern, int $start, int $len): array
    {
        $i = $start + 1;
        $output = '[';
        $negated = false;
        $charClassStart = true;

        /** @var list<array{0: int, 1: int}> $ranges */
        $ranges = [];
        /** @var list<string> $props */
        $props = [];
        $unknown = false;

        if ($i < $len && $pattern[$i] === '^') {
            $negated = true;
            $output .= '^';
            $i++;
        }

        while ($i < $len) {
            if ($pattern[$i] === ']' && ! $charClassStart) {
                $output .= ']';
                $i++;

                $mergedRanges = self::normalizeRanges($ranges);
                $uniqueProps = array_values(array_unique($props));

                if ($negated) {
                    if ($unknown || $uniqueProps !== []) {
                        $firstSet = ['ranges' => [], 'props' => [], 'unknown' => true];
                    } else {
                        $firstSet = ['ranges' => self::complementRanges($mergedRanges), 'props' => [], 'unknown' => false];
                    }
                } else {
                    $firstSet = ['ranges' => $mergedRanges, 'props' => $uniqueProps, 'unknown' => $unknown];
                }

                return [
                    'output' => $output,
                    'nextIndex' => $i,
                    'firstSet' => $firstSet,
                ];
            }

            $first = self::readCharClassAtom($pattern, $i, $len);
            $output .= $first['output'];
            $i = $first['nextIndex'];
            $charClassStart = false;

            if ($i < $len && $pattern[$i] === '-' && $i + 1 < $len && $pattern[$i + 1] !== ']') {
                $second = self::readCharClassAtom($pattern, $i + 1, $len);
                if ($first['shorthand'] || $second['shorthand']) {
                    throw new InvalidConditionException('Shorthand escape cannot be used as a character range endpoint.', 'invalid_regex');
                }
                if ($first['ord'] === null || $second['ord'] === null || $first['ord'] > $second['ord']) {
                    throw new InvalidConditionException('Character class range is out of order.', 'invalid_regex');
                }
                $output .= '-'.$second['output'];
                $ranges[] = [$first['ord'], $second['ord']];
                $i = $second['nextIndex'];

                continue;
            }

            foreach ($first['ranges'] as $range) {
                $ranges[] = $range;
            }
            foreach ($first['props'] as $prop) {
                $props[] = $prop;
            }
            if ($first['unknown']) {
                $unknown = true;
            }
        }

        throw new InvalidConditionException('Unclosed character class in regex pattern.', 'invalid_regex');
    }

    /**
     * @return array{output: string, nextIndex: int, ord: int|null, shorthand: bool, ranges: list<array{0: int, 1: int}>, props: list<string>, unknown: bool}
     *
     * @throws InvalidConditionException
     */
    private static function readCharClassAtom(string $pattern, int $i, int $len): array
    {
        if ($pattern[$i] === '\\') {
            if ($i + 1 >= $len) {
                throw new InvalidConditionException('Trailing backslash in regex character class.', 'invalid_regex');
            }
            $next = $pattern[$i + 1];
            $nextIndex = $i + 2;
            $output = self::rewriteClassEscape($next, $pattern, $nextIndex);

            if ($next === 'd') {
                return ['output' => $output, 'nextIndex' => $nextIndex, 'ord' => null, 'shorthand' => true, 'ranges' => [[48, 57]], 'props' => [], 'unknown' => false];
            }
            if ($next === 'w') {
                return ['output' => $output, 'nextIndex' => $nextIndex, 'ord' => null, 'shorthand' => true, 'ranges' => [[48, 57], [65, 90], [95, 95], [97, 122]], 'props' => [], 'unknown' => false];
            }
            if ($next === 's') {
                return ['output' => $output, 'nextIndex' => $nextIndex, 'ord' => null, 'shorthand' => true, 'ranges' => [[9, 13], [32, 32]], 'props' => [], 'unknown' => false];
            }
            if ($next === 'p') {
                return ['output' => $output, 'nextIndex' => $nextIndex, 'ord' => null, 'shorthand' => true, 'ranges' => [], 'props' => [substr($output, 3, 1)], 'unknown' => false];
            }

            $ord = match ($next) {
                'n' => 10,
                'r' => 13,
                't' => 9,
                'f' => 12,
                'v' => 11,
                default => ord($next),
            };

            return ['output' => $output, 'nextIndex' => $nextIndex, 'ord' => $ord, 'shorthand' => false, 'ranges' => [[$ord, $ord]], 'props' => [], 'unknown' => false];
        }

        $char = self::readUtf8Char($pattern, $i);
        $ord = mb_check_encoding($char, 'UTF-8') ? mb_ord($char, 'UTF-8') : null;

        return [
            'output' => $char,
            'nextIndex' => $i + strlen($char),
            'ord' => $ord,
            'shorthand' => false,
            'ranges' => $ord !== null ? [[$ord, $ord]] : [],
            'props' => [],
            'unknown' => $ord === null,
        ];
    }

    private static function readUtf8Char(string $pattern, int $offset): string
    {
        if (preg_match('/\G./us', $pattern, $m, 0, $offset) === 1) {
            return $m[0];
        }

        return $pattern[$offset];
    }

    /**
     * @param  list<array{0: int, 1: int}>  $ranges
     * @return list<array{0: int, 1: int}>
     */
    private static function normalizeRanges(array $ranges): array
    {
        if ($ranges === []) {
            return [];
        }

        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
        $merged = [$ranges[0]];

        for ($idx = 1, $count = count($ranges); $idx < $count; $idx++) {
            $lastIdx = count($merged) - 1;
            $curr = $ranges[$idx];
            if ($curr[0] <= $merged[$lastIdx][1] + 1) {
                if ($curr[1] > $merged[$lastIdx][1]) {
                    $merged[$lastIdx][1] = $curr[1];
                }
            } else {
                $merged[] = $curr;
            }
        }

        return $merged;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $ranges
     * @return list<array{0: int, 1: int}>
     */
    private static function complementRanges(array $ranges): array
    {
        $complement = [];
        $cursor = 0;

        foreach ($ranges as [$lo, $hi]) {
            if ($lo > $cursor) {
                $complement[] = [$cursor, $lo - 1];
            }
            $cursor = max($cursor, $hi + 1);
            if ($cursor > self::MAX_CODE_POINT) {
                break;
            }
        }

        if ($cursor <= self::MAX_CODE_POINT) {
            $complement[] = [$cursor, self::MAX_CODE_POINT];
        }

        return $complement;
    }

    /**
     * @param  array{ranges: list<array{0: int, 1: int}>, props: list<string>, unknown: bool}  $a
     * @param  array{ranges: list<array{0: int, 1: int}>, props: list<string>, unknown: bool}  $b
     * @return array{ranges: list<array{0: int, 1: int}>, props: list<string>, unknown: bool}
     */
    private static function unionFirstSets(array $a, array $b): array
    {
        if ($a['unknown'] || $b['unknown']) {
            return ['ranges' => [], 'props' => [], 'unknown' => true];
        }

        return [
            'ranges' => self::normalizeRanges([...$a['ranges'], ...$b['ranges']]),
            'props' => array_values(array_unique([...$a['props'], ...$b['props']])),
            'unknown' => false,
        ];
    }

    /**
     * @param  array{ranges: list<array{0: int, 1: int}>, props: list<string>, unknown: bool}  $a
     * @param  array{ranges: list<array{0: int, 1: int}>, props: list<string>, unknown: bool}  $b
     */
    private static function setsOverlap(array $a, array $b): bool
    {
        if ($a['unknown'] || $b['unknown']) {
            return true;
        }

        if ($a['props'] !== [] && $b['props'] !== []) {
            foreach ($a['props'] as $prop) {
                if (in_array($prop, $b['props'], true)) {
                    return true;
                }
            }
        }

        $i = 0;
        $j = 0;
        $lenA = count($a['ranges']);
        $lenB = count($b['ranges']);
        while ($i < $lenA && $j < $lenB) {
            $ra = $a['ranges'][$i];
            $rb = $b['ranges'][$j];
            if (max($ra[0], $rb[0]) <= min($ra[1], $rb[1])) {
                return true;
            }
            if ($ra[1] < $rb[1]) {
                $i++;
            } else {
                $j++;
            }
        }

        if ($a['props'] !== [] && $b['ranges'] !== [] && self::propsOverlapRanges($a['props'], $b['ranges'])) {
            return true;
        }

        if ($b['props'] !== [] && $a['ranges'] !== [] && self::propsOverlapRanges($b['props'], $a['ranges'])) {
            return true;
        }

        return false;
    }

    /**
     * @param  list<string>  $props
     * @param  list<array{0: int, 1: int}>  $ranges
     */
    private static function propsOverlapRanges(array $props, array $ranges): bool
    {
        foreach ($ranges as [$lo, $hi]) {
            if ($hi > 0x7F) {
                return true;
            }

            $sample = implode('', array_map('chr', range($lo, $hi)));
            foreach ($props as $prop) {
                if (preg_match('/\p{'.$prop.'}/u', $sample) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isUnboundedQuantifier(string $quantifier): bool
    {
        return str_starts_with($quantifier, '*')
            || str_starts_with($quantifier, '+')
            || preg_match('/^\{\d+,\}\??\z/', $quantifier) === 1;
    }

    private static function isRepeatingQuantifier(string $quantifier): bool
    {
        $base = rtrim($quantifier, '?');
        if ($base === '*' || $base === '+') {
            return true;
        }
        if ($base === '' || $base === '?') {
            return false;
        }
        if (preg_match('/^\{(\d+)(,(\d*))?\}\z/', $base, $m) === 1) {
            $min = (int) $m[1];
            if (! isset($m[2])) {
                return $min > 1;
            }
            if (! isset($m[3]) || $m[3] === '') {
                return true;
            }

            return (int) $m[3] > 1;
        }

        return true;
    }
}

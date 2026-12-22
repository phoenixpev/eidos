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
        $inCharClass = false;
        $charClassStart = false;
        $atomCanQuantify = false;

        /** @var list<array{hasQuantifier: bool}> $groupStack */
        $groupStack = [['hasQuantifier' => false]];
        $closedGroupHasQuantifier = false;
        $justClosedGroup = false;

        while ($i < $len) {
            $ch = $pattern[$i];

            if ($inCharClass) {
                if ($ch === '\\') {
                    if ($i + 1 >= $len) {
                        throw new InvalidConditionException('Trailing backslash in regex character class.', 'invalid_regex');
                    }
                    $next = $pattern[$i + 1];
                    $i += 2;
                    $output .= self::rewriteClassEscape($next, $pattern, $i);
                    $charClassStart = false;

                    continue;
                }

                if ($ch === ']' && ! $charClassStart) {
                    $output .= ']';
                    $inCharClass = false;
                    $atomCanQuantify = true;
                    $justClosedGroup = false;
                    $i++;

                    continue;
                }

                $output .= $ch;
                $charClassStart = ($ch === '^' && $charClassStart);
                $i++;

                continue;
            }

            if ($ch === '\\') {
                if ($i + 1 >= $len) {
                    throw new InvalidConditionException('Trailing backslash in regex pattern.', 'invalid_regex');
                }
                $next = $pattern[$i + 1];
                $i += 2;
                $output .= self::rewriteEscape($next, $pattern, $i);
                $atomCanQuantify = true;
                $justClosedGroup = false;

                continue;
            }

            if ($ch === '[') {
                $inCharClass = true;
                $charClassStart = true;
                $output .= '[';
                $atomCanQuantify = false;
                $justClosedGroup = false;
                $i++;

                continue;
            }

            if ($ch === '(') {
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

                $groupStack[] = ['hasQuantifier' => false];

                continue;
            }

            if ($ch === ')') {
                if (count($groupStack) <= 1) {
                    throw new InvalidConditionException('Unmatched closing parenthesis in regex pattern.', 'invalid_regex');
                }

                $closed = array_pop($groupStack);
                $closedGroupHasQuantifier = $closed['hasQuantifier'];
                if ($closedGroupHasQuantifier) {
                    $groupStack[count($groupStack) - 1]['hasQuantifier'] = true;
                }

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

                    $groupStack[count($groupStack) - 1]['hasQuantifier'] = true;
                    $output .= $quantifier;
                    $atomCanQuantify = false;
                    $justClosedGroup = false;

                    continue;
                }

                // Bare '{' that is not a valid quantifier acts as a literal.
                $output .= $ch;
                $atomCanQuantify = true;
                $justClosedGroup = false;
                $i++;

                continue;
            }

            if ($ch === '|' || $ch === '^' || $ch === '$') {
                $output .= $ch;
                $atomCanQuantify = false;
                $justClosedGroup = false;
                $i++;

                continue;
            }

            $output .= $ch;
            $atomCanQuantify = true;
            $justClosedGroup = false;
            $i++;
        }

        if ($inCharClass) {
            throw new InvalidConditionException('Unclosed character class in regex pattern.', 'invalid_regex');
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

        return $output;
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
            $compiled = self::compile($pattern, $maxPatternLength);
        } catch (InvalidConditionException) {
            return false;
        }

        $delimited = '/'.self::escapeSlashDelimiter($compiled).'/u'.($flags === 'i' ? 'i' : '');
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
}

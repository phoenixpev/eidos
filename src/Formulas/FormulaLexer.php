<?php

declare(strict_types=1);

namespace Eidos\Forms\Formulas;

use Eidos\Forms\Exceptions\FormulaException;

final class FormulaLexer
{
    public const TOKEN_NUMBER = 'number';

    public const TOKEN_STRING = 'string';

    public const TOKEN_BOOL = 'bool';

    public const TOKEN_NULL = 'null';

    public const TOKEN_VAR = 'var';

    public const TOKEN_PATH = 'path';

    public const TOKEN_IDENT = 'ident';

    public const TOKEN_OP = 'op';

    public const TOKEN_LPAREN = 'lparen';

    public const TOKEN_RPAREN = 'rparen';

    public const TOKEN_COMMA = 'comma';

    public const TOKEN_EOF = 'eof';

    /** @var list<string> */
    private const TWO_CHAR_OPS = ['==', '!=', '<=', '>=', '&&', '||'];

    /** @var list<string> */
    private const ONE_CHAR_OPS = ['+', '-', '*', '/', '%', '<', '>', '!'];

    /**
     * Tokenize a formula expression into a flat token list terminated by `TOKEN_EOF`.
     *
     * @return list<array{type: string, value: int|float|string|bool|null, pos: int}>
     */
    public function tokenize(string $expression): array
    {
        $length = strlen($expression);

        if ($length > FormulaAst::MAX_EXPRESSION_LENGTH) {
            throw FormulaException::tooLong(FormulaAst::MAX_EXPRESSION_LENGTH);
        }

        if (trim($expression) === '') {
            throw FormulaException::empty();
        }

        $tokens = [];
        $pos = 0;

        while ($pos < $length) {
            $ch = $expression[$pos];

            if ($this->isWhitespace($ch)) {
                $pos++;

                continue;
            }

            if ($ch === '(') {
                $tokens[] = ['type' => self::TOKEN_LPAREN, 'value' => '(', 'pos' => $pos++];

                continue;
            }

            if ($ch === ')') {
                $tokens[] = ['type' => self::TOKEN_RPAREN, 'value' => ')', 'pos' => $pos++];

                continue;
            }

            if ($ch === ',') {
                $tokens[] = ['type' => self::TOKEN_COMMA, 'value' => ',', 'pos' => $pos++];

                continue;
            }

            if ($pos + 1 < $length) {
                $pair = $ch.$expression[$pos + 1];
                if (in_array($pair, self::TWO_CHAR_OPS, true)) {
                    $tokens[] = ['type' => self::TOKEN_OP, 'value' => $pair, 'pos' => $pos];
                    $pos += 2;

                    continue;
                }
            }

            if (in_array($ch, self::ONE_CHAR_OPS, true)) {
                $tokens[] = ['type' => self::TOKEN_OP, 'value' => $ch, 'pos' => $pos++];

                continue;
            }

            if ($ch === '"' || $ch === "'") {
                $tokens[] = $this->readString($expression, $pos, $length);

                continue;
            }

            if (ctype_digit($ch)) {
                $tokens[] = $this->readNumber($expression, $pos, $length);

                continue;
            }

            if ($ch === '$') {
                $tokens[] = $this->readDollarToken($expression, $pos, $length);

                continue;
            }

            if ($ch === '.' && substr($expression, $pos, 3) === '../') {
                $tokens[] = $this->readParentPath($expression, $pos, $length);

                continue;
            }

            if ($this->isIdentStart($ch)) {
                $tokens[] = $this->readIdentifierToken($expression, $pos, $length);

                continue;
            }

            throw FormulaException::syntaxError("Unexpected character [{$ch}] at position {$pos}.", $pos);
        }

        $tokens[] = ['type' => self::TOKEN_EOF, 'value' => null, 'pos' => $length];

        return $tokens;
    }

    /**
     * @return array{type: string, value: string, pos: int}
     */
    private function readString(string $expression, int &$pos, int $length): array
    {
        $startPos = $pos;
        $quote = $expression[$pos++];
        $result = '';

        while ($pos < $length) {
            $ch = $expression[$pos++];

            if ($ch === $quote) {
                return ['type' => self::TOKEN_STRING, 'value' => $result, 'pos' => $startPos];
            }

            if ($ch === '\\') {
                if ($pos >= $length) {
                    throw FormulaException::syntaxError('Unterminated escape sequence in string literal.', $pos - 1);
                }

                $escaped = $expression[$pos++];
                $result .= match ($escaped) {
                    '\\' => '\\',
                    "'" => "'",
                    '"' => '"',
                    'n' => "\n",
                    't' => "\t",
                    'r' => "\r",
                    default => throw FormulaException::syntaxError(
                        "Invalid escape sequence [\\{$escaped}] at position ".($pos - 2).'.',
                        $pos - 2,
                    ),
                };

                continue;
            }

            $result .= $ch;
        }

        throw FormulaException::syntaxError('Unterminated string literal.', $startPos);
    }

    /**
     * @return array{type: string, value: int|float, pos: int}
     */
    private function readNumber(string $expression, int &$pos, int $length): array
    {
        $startPos = $pos;

        while ($pos < $length && ctype_digit($expression[$pos])) {
            $pos++;
        }

        $isFloat = false;
        if ($pos < $length && $expression[$pos] === '.') {
            if ($pos + 1 >= $length || ! ctype_digit($expression[$pos + 1])) {
                throw FormulaException::syntaxError("Invalid numeric literal at position {$startPos}.", $startPos);
            }

            $isFloat = true;
            $pos++;
            while ($pos < $length && ctype_digit($expression[$pos])) {
                $pos++;
            }
        }

        if ($pos < $length && ($this->isIdentStart($expression[$pos]) || $expression[$pos] === '.')) {
            throw FormulaException::syntaxError("Invalid numeric literal at position {$startPos}.", $startPos);
        }

        $raw = substr($expression, $startPos, $pos - $startPos);

        if (! $isFloat) {
            $trimmed = ltrim($raw, '0');
            if ($trimmed === '') {
                return ['type' => self::TOKEN_NUMBER, 'value' => 0, 'pos' => $startPos];
            }

            if (strlen($trimmed) < 19 || (strlen($trimmed) === 19 && strcmp($trimmed, '9223372036854775807') <= 0)) {
                return ['type' => self::TOKEN_NUMBER, 'value' => (int) $trimmed, 'pos' => $startPos];
            }
        }

        $float = (float) $raw;
        if (! is_finite($float)) {
            throw FormulaException::syntaxError("Numeric literal [{$raw}] is out of range.", $startPos);
        }

        return ['type' => self::TOKEN_NUMBER, 'value' => $float == 0.0 ? 0.0 : $float, 'pos' => $startPos];
    }

    /**
     * @return array{type: string, value: string, pos: int}
     */
    private function readDollarToken(string $expression, int &$pos, int $length): array
    {
        $startPos = $pos;
        $pos++; // consume '$'

        if ($pos >= $length) {
            throw FormulaException::invalidPath('$', 'Bare [$] is not a valid path or variable.');
        }

        if ($expression[$pos] === '.') {
            $pos++; // consume '.'
            $path = $this->readPathSegments($expression, $pos, $length, '$.');

            return ['type' => self::TOKEN_PATH, 'value' => $path, 'pos' => $startPos];
        }

        if ($this->isIdentStart($expression[$pos])) {
            $nameStart = $pos;
            while ($pos < $length && $this->isIdentContinue($expression[$pos])) {
                $pos++;
            }

            $name = substr($expression, $nameStart, $pos - $nameStart);

            return ['type' => self::TOKEN_VAR, 'value' => $name, 'pos' => $startPos];
        }

        throw FormulaException::invalidPath('$'.$expression[$pos], 'Invalid [$] reference.');
    }

    /**
     * @return array{type: string, value: string, pos: int}
     */
    private function readParentPath(string $expression, int &$pos, int $length): array
    {
        $startPos = $pos;
        $prefix = '';

        while ($pos + 2 < $length && substr($expression, $pos, 3) === '../') {
            $prefix .= '../';
            $pos += 3;
        }

        $path = $this->readPathSegments($expression, $pos, $length, $prefix);

        return ['type' => self::TOKEN_PATH, 'value' => $path, 'pos' => $startPos];
    }

    /**
     * @return array{type: string, value: string|bool|null, pos: int}
     */
    private function readIdentifierToken(string $expression, int &$pos, int $length): array
    {
        $startPos = $pos;
        while ($pos < $length && $this->isIdentContinue($expression[$pos])) {
            $pos++;
        }

        $ident = substr($expression, $startPos, $pos - $startPos);

        // Dot immediately following identifier -> root FIELD_PATH (overrides keywords like `true.flag`).
        if ($pos < $length && $expression[$pos] === '.') {
            if (in_array($ident, FormulaAst::FORBIDDEN_PATH_SEGMENTS, true)) {
                throw FormulaException::invalidPath($ident, "Forbidden path segment [{$ident}].");
            }

            $pos++; // consume '.'
            $path = $this->readPathSegments($expression, $pos, $length, $ident.'.');

            return ['type' => self::TOKEN_PATH, 'value' => $path, 'pos' => $startPos];
        }

        // '(' following identifier (ignoring whitespace) -> function call (overrides keywords like `true()`).
        $lookahead = $pos;
        while ($lookahead < $length && $this->isWhitespace($expression[$lookahead])) {
            $lookahead++;
        }

        if ($lookahead < $length && $expression[$lookahead] === '(') {
            return ['type' => self::TOKEN_IDENT, 'value' => $ident, 'pos' => $startPos];
        }

        if ($ident === 'true') {
            return ['type' => self::TOKEN_BOOL, 'value' => true, 'pos' => $startPos];
        }

        if ($ident === 'false') {
            return ['type' => self::TOKEN_BOOL, 'value' => false, 'pos' => $startPos];
        }

        if ($ident === 'null') {
            return ['type' => self::TOKEN_NULL, 'value' => null, 'pos' => $startPos];
        }

        if (in_array($ident, FormulaAst::FORBIDDEN_PATH_SEGMENTS, true)) {
            throw FormulaException::invalidPath($ident, "Forbidden path segment [{$ident}].");
        }

        return ['type' => self::TOKEN_PATH, 'value' => $ident, 'pos' => $startPos];
    }

    private function readPathSegments(string $expression, int &$pos, int $length, string $prefix): string
    {
        $segments = [];

        while (true) {
            $partial = $prefix.implode('.', $segments);

            if ($pos >= $length) {
                throw FormulaException::invalidPath($partial, 'Expected path segment.');
            }

            $ch = $expression[$pos];

            if ($ch === '*') {
                $pos++;
                if ($pos < $length && $this->isIdentContinue($expression[$pos])) {
                    throw FormulaException::invalidPath($partial.'.*', 'Wildcard segment cannot have trailing characters.');
                }
                $segments[] = '*';
            } elseif (ctype_digit($ch)) {
                $segStart = $pos;
                while ($pos < $length && ctype_digit($expression[$pos])) {
                    $pos++;
                }
                if ($pos < $length && $this->isIdentStart($expression[$pos])) {
                    throw FormulaException::invalidPath(
                        $partial.substr($expression, $segStart, $pos - $segStart),
                        'Numeric path segment cannot be followed by identifier characters.',
                    );
                }
                $segments[] = substr($expression, $segStart, $pos - $segStart);
            } elseif ($this->isIdentStart($ch)) {
                $segStart = $pos;
                while ($pos < $length && $this->isIdentContinue($expression[$pos])) {
                    $pos++;
                }
                $segment = substr($expression, $segStart, $pos - $segStart);
                if (in_array($segment, FormulaAst::FORBIDDEN_PATH_SEGMENTS, true)) {
                    throw FormulaException::invalidPath($prefix.implode('.', [...$segments, $segment]), "Forbidden path segment [{$segment}].");
                }
                $segments[] = $segment;
            } else {
                throw FormulaException::invalidPath($partial, "Invalid character [{$ch}] in path.");
            }

            if ($pos < $length && $expression[$pos] === '.') {
                $pos++;

                continue;
            }

            break;
        }

        return $prefix.implode('.', $segments);
    }

    private function isWhitespace(string $ch): bool
    {
        return $ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n";
    }

    private function isIdentStart(string $ch): bool
    {
        return ($ch >= 'A' && $ch <= 'Z') || ($ch >= 'a' && $ch <= 'z') || $ch === '_';
    }

    private function isIdentContinue(string $ch): bool
    {
        return $this->isIdentStart($ch) || ctype_digit($ch);
    }
}

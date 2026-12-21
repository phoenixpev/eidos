<?php

declare(strict_types=1);

namespace Eidos\Forms\Formulas;

use Eidos\Forms\Exceptions\FormulaException;

final class FormulaParser
{
    public function __construct(
        private readonly FormulaLexer $lexer = new FormulaLexer,
    ) {}

    public function parse(string $expression): FormulaAst
    {
        $tokens = $this->lexer->tokenize($expression);
        $cursor = 0;

        $ast = $this->parseOr($tokens, $cursor, 1);

        $current = $tokens[$cursor];
        if ($current['type'] !== FormulaLexer::TOKEN_EOF) {
            throw FormulaException::syntaxError(
                "Unexpected token at position {$current['pos']}.",
                $current['pos'],
            );
        }

        if ($ast->depth() > FormulaAst::MAX_AST_DEPTH) {
            throw FormulaException::depthExceeded(FormulaAst::MAX_AST_DEPTH);
        }

        return $ast;
    }

    /**
     * @param  list<array{type: string, value: int|float|string|bool|null, pos: int}>  $tokens
     */
    private function parseOr(array $tokens, int &$cursor, int $depth): FormulaAst
    {
        $this->assertDepth($depth);
        $left = $this->parseAnd($tokens, $cursor, $depth);

        while ($this->matchOp($tokens, $cursor, ['||']) !== null) {
            $right = $this->parseAnd($tokens, $cursor, $depth);
            $left = FormulaAst::binary('||', $left, $right);
        }

        return $left;
    }

    /**
     * @param  list<array{type: string, value: int|float|string|bool|null, pos: int}>  $tokens
     */
    private function parseAnd(array $tokens, int &$cursor, int $depth): FormulaAst
    {
        $left = $this->parseEquality($tokens, $cursor, $depth);

        while ($this->matchOp($tokens, $cursor, ['&&']) !== null) {
            $right = $this->parseEquality($tokens, $cursor, $depth);
            $left = FormulaAst::binary('&&', $left, $right);
        }

        return $left;
    }

    /**
     * @param  list<array{type: string, value: int|float|string|bool|null, pos: int}>  $tokens
     */
    private function parseEquality(array $tokens, int &$cursor, int $depth): FormulaAst
    {
        $left = $this->parseComparison($tokens, $cursor, $depth);

        while (($op = $this->matchOp($tokens, $cursor, ['==', '!='])) !== null) {
            $right = $this->parseComparison($tokens, $cursor, $depth);
            $left = FormulaAst::binary($op, $left, $right);
        }

        return $left;
    }

    /**
     * @param  list<array{type: string, value: int|float|string|bool|null, pos: int}>  $tokens
     */
    private function parseComparison(array $tokens, int &$cursor, int $depth): FormulaAst
    {
        $left = $this->parseAdditive($tokens, $cursor, $depth);

        while (($op = $this->matchOp($tokens, $cursor, ['<', '<=', '>', '>='])) !== null) {
            $right = $this->parseAdditive($tokens, $cursor, $depth);
            $left = FormulaAst::binary($op, $left, $right);
        }

        return $left;
    }

    /**
     * @param  list<array{type: string, value: int|float|string|bool|null, pos: int}>  $tokens
     */
    private function parseAdditive(array $tokens, int &$cursor, int $depth): FormulaAst
    {
        $left = $this->parseMultiplicative($tokens, $cursor, $depth);

        while (($op = $this->matchOp($tokens, $cursor, ['+', '-'])) !== null) {
            $right = $this->parseMultiplicative($tokens, $cursor, $depth);
            $left = FormulaAst::binary($op, $left, $right);
        }

        return $left;
    }

    /**
     * @param  list<array{type: string, value: int|float|string|bool|null, pos: int}>  $tokens
     */
    private function parseMultiplicative(array $tokens, int &$cursor, int $depth): FormulaAst
    {
        $left = $this->parseUnary($tokens, $cursor, $depth);

        while (($op = $this->matchOp($tokens, $cursor, ['*', '/', '%'])) !== null) {
            $right = $this->parseUnary($tokens, $cursor, $depth);
            $left = FormulaAst::binary($op, $left, $right);
        }

        return $left;
    }

    /**
     * @param  list<array{type: string, value: int|float|string|bool|null, pos: int}>  $tokens
     */
    private function parseUnary(array $tokens, int &$cursor, int $depth): FormulaAst
    {
        $this->assertDepth($depth);

        $op = $this->matchOp($tokens, $cursor, FormulaAst::UNARY_OPS);
        if ($op !== null) {
            $arg = $this->parseUnary($tokens, $cursor, $depth + 1);

            return FormulaAst::unary($op, $arg);
        }

        return $this->parsePrimary($tokens, $cursor, $depth);
    }

    /**
     * @param  list<array{type: string, value: int|float|string|bool|null, pos: int}>  $tokens
     */
    private function parsePrimary(array $tokens, int &$cursor, int $depth): FormulaAst
    {
        $token = $tokens[$cursor];

        switch ($token['type']) {
            case FormulaLexer::TOKEN_NUMBER:
            case FormulaLexer::TOKEN_STRING:
            case FormulaLexer::TOKEN_BOOL:
            case FormulaLexer::TOKEN_NULL:
                $cursor++;

                return FormulaAst::literal($token['value']);

            case FormulaLexer::TOKEN_VAR:
                $cursor++;
                $name = $token['value'];
                if (! is_string($name)) {
                    throw FormulaException::invalidPath('', 'Invalid variable token.');
                }

                return FormulaAst::variable($name);

            case FormulaLexer::TOKEN_PATH:
                $cursor++;
                $path = $token['value'];
                if (! is_string($path)) {
                    throw FormulaException::invalidPath('', 'Invalid path token.');
                }

                return FormulaAst::ref($path);

            case FormulaLexer::TOKEN_IDENT:
                return $this->parseFunctionCall($tokens, $cursor, $depth);

            case FormulaLexer::TOKEN_LPAREN:
                $cursor++;
                $expr = $this->parseOr($tokens, $cursor, $depth + 1);
                $closing = $tokens[$cursor];
                if ($closing['type'] !== FormulaLexer::TOKEN_RPAREN) {
                    throw FormulaException::syntaxError(
                        "Expected closing parenthesis at position {$closing['pos']}.",
                        $closing['pos'],
                    );
                }
                $cursor++;

                return $expr;

            default:
                throw FormulaException::syntaxError(
                    "Unexpected token at position {$token['pos']}.",
                    $token['pos'],
                );
        }
    }

    /**
     * @param  list<array{type: string, value: int|float|string|bool|null, pos: int}>  $tokens
     */
    private function parseFunctionCall(array $tokens, int &$cursor, int $depth): FormulaAst
    {
        $identToken = $tokens[$cursor++];
        $rawName = $identToken['value'];
        if (! is_string($rawName)) {
            throw FormulaException::syntaxError("Expected function name at position {$identToken['pos']}.", $identToken['pos']);
        }
        $canonicalFn = strtolower($rawName);

        $openParen = $tokens[$cursor];
        if ($openParen['type'] !== FormulaLexer::TOKEN_LPAREN) {
            throw FormulaException::syntaxError(
                "Expected '(' after function name [{$rawName}] at position {$openParen['pos']}.",
                $openParen['pos'],
            );
        }
        $cursor++;

        if (! array_key_exists($canonicalFn, FormulaAst::FUNCTION_ARITIES)) {
            throw FormulaException::unknownFunction($canonicalFn);
        }

        $args = [];
        if ($tokens[$cursor]['type'] !== FormulaLexer::TOKEN_RPAREN) {
            while (true) {
                $args[] = $this->parseOr($tokens, $cursor, $depth + 1);

                if (count($args) > FormulaAst::MAX_FUNCTION_ARGS) {
                    $bounds = FormulaAst::FUNCTION_ARITIES[$canonicalFn];
                    $expected = $bounds['min'] === $bounds['max']
                        ? (string) $bounds['min']
                        : "{$bounds['min']}..{$bounds['max']}";

                    throw FormulaException::invalidArity($canonicalFn, $expected, count($args));
                }

                if ($tokens[$cursor]['type'] === FormulaLexer::TOKEN_COMMA) {
                    $cursor++;

                    continue;
                }

                break;
            }
        }

        $closing = $tokens[$cursor];
        if ($closing['type'] !== FormulaLexer::TOKEN_RPAREN) {
            throw FormulaException::syntaxError(
                "Expected ')' to close function [{$rawName}] at position {$closing['pos']}.",
                $closing['pos'],
            );
        }
        $cursor++;

        return FormulaAst::call($canonicalFn, $args);
    }

    /**
     * @param  list<array{type: string, value: int|float|string|bool|null, pos: int}>  $tokens
     * @param  list<string>  $allowed
     */
    private function matchOp(array $tokens, int &$cursor, array $allowed): ?string
    {
        $token = $tokens[$cursor];
        if ($token['type'] !== FormulaLexer::TOKEN_OP || ! is_string($token['value'])) {
            return null;
        }

        if (! in_array($token['value'], $allowed, true)) {
            return null;
        }

        $cursor++;

        return $token['value'];
    }

    private function assertDepth(int $depth): void
    {
        if ($depth > FormulaAst::MAX_AST_DEPTH) {
            throw FormulaException::depthExceeded(FormulaAst::MAX_AST_DEPTH);
        }
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Formulas;

use Eidos\Forms\Engine\Dates;
use Eidos\Forms\Engine\Engine;
use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Logic\FunctionRegistry;
use Eidos\Forms\Logic\LookupTable;

/**
 * Dual-version recursive-descent formula parser (Approved Default #1):
 * - `parse()` preserves exact v0.3.0 v1 grammar and error codes.
 * - `parseV2()` implements the normative E10 §5.1 EBNF grammar and compile checks.
 */
final class FormulaParser
{
    private const V2_TRIM_CLASS = '[\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{200B}\x{200E}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';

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
     * Parse an E10 v2 formula expression (E10 §5.1–§5.5).
     *
     * @param  array<string, LookupTable>|null  $lookupTables  When provided, validates lookup() table existence/type/visibility.
     * @param  array<string, true>|null  $knownReferences  When provided, validates field/context references (E_UNKNOWN_REFERENCE).
     * @param  list<string>  $serverOnlyNamespaces
     */
    public function parseV2(
        string $expression,
        ?FunctionRegistry $registry = null,
        bool $allowServerOnly = false,
        ?array $lookupTables = null,
        bool $inRowScope = false,
        ?array $knownReferences = null,
        array $serverOnlyNamespaces = Engine::SERVER_ONLY_NAMESPACES,
        int $maxLength = Engine::MAX_FORMULA_LENGTH,
        int $maxParseDepth = Engine::MAX_FORMULA_PARSE_DEPTH,
        int $maxNodes = Engine::MAX_FORMULA_NODES,
    ): FormulaAst {
        if (mb_strlen($expression, 'UTF-8') > $maxLength) {
            throw FormulaException::tooLong($maxLength);
        }

        $tokens = $this->tokenizeV2($expression);
        $cursor = 0;
        $nodeCount = 0;
        $resolvedRegistry = $registry ?? new FunctionRegistry;

        $ast = $this->parseV2Or(
            tokens: $tokens,
            cursor: $cursor,
            depth: 1,
            nodeCount: $nodeCount,
            allowWildcard: false,
            registry: $resolvedRegistry,
            allowServerOnly: $allowServerOnly,
            lookupTables: $lookupTables,
            inRowScope: $inRowScope,
            knownReferences: $knownReferences,
            serverOnlyNamespaces: $serverOnlyNamespaces,
            maxParseDepth: $maxParseDepth,
            maxNodes: $maxNodes,
        );

        $current = $tokens[$cursor];
        if ($current['type'] !== FormulaLexer::TOKEN_EOF) {
            throw FormulaException::syntaxError(
                "Unexpected token at position {$current['pos']}.",
                $current['pos'],
            );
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
     * @param  array<string, LookupTable>|null  $lookupTables
     * @param  array<string, true>|null  $knownReferences
     * @param  list<string>  $serverOnlyNamespaces
     */
    private function parseV2Or(
        array $tokens,
        int &$cursor,
        int $depth,
        int &$nodeCount,
        bool $allowWildcard,
        FunctionRegistry $registry,
        bool $allowServerOnly,
        ?array $lookupTables,
        bool $inRowScope,
        ?array $knownReferences,
        array $serverOnlyNamespaces,
        int $maxParseDepth,
        int $maxNodes,
    ): FormulaAst {
        $this->assertV2Depth($depth, $maxParseDepth);
        $left = $this->parseV2And($tokens, $cursor, $depth, $nodeCount, $allowWildcard, $registry, $allowServerOnly, $lookupTables, $inRowScope, $knownReferences, $serverOnlyNamespaces, $maxParseDepth, $maxNodes);

        while ($this->matchOp($tokens, $cursor, ['||']) !== null) {
            $right = $this->parseV2And($tokens, $cursor, $depth, $nodeCount, $allowWildcard, $registry, $allowServerOnly, $lookupTables, $inRowScope, $knownReferences, $serverOnlyNamespaces, $maxParseDepth, $maxNodes);
            $this->bumpV2Node($nodeCount, $maxNodes);
            $left = FormulaAst::binary('||', $left, $right);
        }

        return $left;
    }

    /**
     * @param  list<array{type: string, value: int|float|string|bool|null, pos: int}>  $tokens
     * @param  array<string, LookupTable>|null  $lookupTables
     * @param  array<string, true>|null  $knownReferences
     * @param  list<string>  $serverOnlyNamespaces
     */
    private function parseV2And(
        array $tokens,
        int &$cursor,
        int $depth,
        int &$nodeCount,
        bool $allowWildcard,
        FunctionRegistry $registry,
        bool $allowServerOnly,
        ?array $lookupTables,
        bool $inRowScope,
        ?array $knownReferences,
        array $serverOnlyNamespaces,
        int $maxParseDepth,
        int $maxNodes,
    ): FormulaAst {
        $left = $this->parseV2Equality($tokens, $cursor, $depth, $nodeCount, $allowWildcard, $registry, $allowServerOnly, $lookupTables, $inRowScope, $knownReferences, $serverOnlyNamespaces, $maxParseDepth, $maxNodes);

        while ($this->matchOp($tokens, $cursor, ['&&']) !== null) {
            $right = $this->parseV2Equality($tokens, $cursor, $depth, $nodeCount, $allowWildcard, $registry, $allowServerOnly, $lookupTables, $inRowScope, $knownReferences, $serverOnlyNamespaces, $maxParseDepth, $maxNodes);
            $this->bumpV2Node($nodeCount, $maxNodes);
            $left = FormulaAst::binary('&&', $left, $right);
        }

        return $left;
    }

    /**
     * Non-associative equality (`a == b == c` is E_PARSE).
     *
     * @param  list<array{type: string, value: int|float|string|bool|null, pos: int}>  $tokens
     * @param  array<string, LookupTable>|null  $lookupTables
     * @param  array<string, true>|null  $knownReferences
     * @param  list<string>  $serverOnlyNamespaces
     */
    private function parseV2Equality(
        array $tokens,
        int &$cursor,
        int $depth,
        int &$nodeCount,
        bool $allowWildcard,
        FunctionRegistry $registry,
        bool $allowServerOnly,
        ?array $lookupTables,
        bool $inRowScope,
        ?array $knownReferences,
        array $serverOnlyNamespaces,
        int $maxParseDepth,
        int $maxNodes,
    ): FormulaAst {
        $left = $this->parseV2Relational($tokens, $cursor, $depth, $nodeCount, $allowWildcard, $registry, $allowServerOnly, $lookupTables, $inRowScope, $knownReferences, $serverOnlyNamespaces, $maxParseDepth, $maxNodes);

        $op = $this->matchOp($tokens, $cursor, ['==', '!=']);
        if ($op !== null) {
            $right = $this->parseV2Relational($tokens, $cursor, $depth, $nodeCount, $allowWildcard, $registry, $allowServerOnly, $lookupTables, $inRowScope, $knownReferences, $serverOnlyNamespaces, $maxParseDepth, $maxNodes);
            if ($this->matchOp($tokens, $cursor, ['==', '!=']) !== null) {
                throw FormulaException::syntaxError('Chained equality operators are not allowed; use parentheses.', $tokens[$cursor - 1]['pos']);
            }
            $this->bumpV2Node($nodeCount, $maxNodes);

            return FormulaAst::binary($op, $left, $right);
        }

        return $left;
    }

    /**
     * Non-associative relational (`a < b < c` is E_PARSE).
     *
     * @param  list<array{type: string, value: int|float|string|bool|null, pos: int}>  $tokens
     * @param  array<string, LookupTable>|null  $lookupTables
     * @param  array<string, true>|null  $knownReferences
     * @param  list<string>  $serverOnlyNamespaces
     */
    private function parseV2Relational(
        array $tokens,
        int &$cursor,
        int $depth,
        int &$nodeCount,
        bool $allowWildcard,
        FunctionRegistry $registry,
        bool $allowServerOnly,
        ?array $lookupTables,
        bool $inRowScope,
        ?array $knownReferences,
        array $serverOnlyNamespaces,
        int $maxParseDepth,
        int $maxNodes,
    ): FormulaAst {
        $left = $this->parseV2Additive($tokens, $cursor, $depth, $nodeCount, $allowWildcard, $registry, $allowServerOnly, $lookupTables, $inRowScope, $knownReferences, $serverOnlyNamespaces, $maxParseDepth, $maxNodes);

        $op = $this->matchOp($tokens, $cursor, ['<', '<=', '>', '>=']);
        if ($op !== null) {
            $right = $this->parseV2Additive($tokens, $cursor, $depth, $nodeCount, $allowWildcard, $registry, $allowServerOnly, $lookupTables, $inRowScope, $knownReferences, $serverOnlyNamespaces, $maxParseDepth, $maxNodes);
            if ($this->matchOp($tokens, $cursor, ['<', '<=', '>', '>=']) !== null) {
                throw FormulaException::syntaxError('Chained relational operators are not allowed; use parentheses.', $tokens[$cursor - 1]['pos']);
            }
            $this->bumpV2Node($nodeCount, $maxNodes);

            return FormulaAst::binary($op, $left, $right);
        }

        return $left;
    }

    /**
     * @param  list<array{type: string, value: int|float|string|bool|null, pos: int}>  $tokens
     * @param  array<string, LookupTable>|null  $lookupTables
     * @param  array<string, true>|null  $knownReferences
     * @param  list<string>  $serverOnlyNamespaces
     */
    private function parseV2Additive(
        array $tokens,
        int &$cursor,
        int $depth,
        int &$nodeCount,
        bool $allowWildcard,
        FunctionRegistry $registry,
        bool $allowServerOnly,
        ?array $lookupTables,
        bool $inRowScope,
        ?array $knownReferences,
        array $serverOnlyNamespaces,
        int $maxParseDepth,
        int $maxNodes,
    ): FormulaAst {
        $left = $this->parseV2Term($tokens, $cursor, $depth, $nodeCount, $allowWildcard, $registry, $allowServerOnly, $lookupTables, $inRowScope, $knownReferences, $serverOnlyNamespaces, $maxParseDepth, $maxNodes);

        while (($op = $this->matchOp($tokens, $cursor, ['+', '-'])) !== null) {
            $right = $this->parseV2Term($tokens, $cursor, $depth, $nodeCount, $allowWildcard, $registry, $allowServerOnly, $lookupTables, $inRowScope, $knownReferences, $serverOnlyNamespaces, $maxParseDepth, $maxNodes);
            $this->bumpV2Node($nodeCount, $maxNodes);
            $left = FormulaAst::binary($op, $left, $right);
        }

        return $left;
    }

    /**
     * @param  list<array{type: string, value: int|float|string|bool|null, pos: int}>  $tokens
     * @param  array<string, LookupTable>|null  $lookupTables
     * @param  array<string, true>|null  $knownReferences
     * @param  list<string>  $serverOnlyNamespaces
     */
    private function parseV2Term(
        array $tokens,
        int &$cursor,
        int $depth,
        int &$nodeCount,
        bool $allowWildcard,
        FunctionRegistry $registry,
        bool $allowServerOnly,
        ?array $lookupTables,
        bool $inRowScope,
        ?array $knownReferences,
        array $serverOnlyNamespaces,
        int $maxParseDepth,
        int $maxNodes,
    ): FormulaAst {
        $left = $this->parseV2Unary($tokens, $cursor, $depth, $nodeCount, $allowWildcard, $registry, $allowServerOnly, $lookupTables, $inRowScope, $knownReferences, $serverOnlyNamespaces, $maxParseDepth, $maxNodes);

        while (($op = $this->matchOp($tokens, $cursor, ['*', '/', '%'])) !== null) {
            $right = $this->parseV2Unary($tokens, $cursor, $depth, $nodeCount, $allowWildcard, $registry, $allowServerOnly, $lookupTables, $inRowScope, $knownReferences, $serverOnlyNamespaces, $maxParseDepth, $maxNodes);
            $this->bumpV2Node($nodeCount, $maxNodes);
            $left = FormulaAst::binary($op, $left, $right);
        }

        return $left;
    }

    /**
     * E10 §5.1: unary = ( "!" | "-" ) , unary | primary  (unary "+" is NOT allowed).
     *
     * @param  list<array{type: string, value: int|float|string|bool|null, pos: int}>  $tokens
     * @param  array<string, LookupTable>|null  $lookupTables
     * @param  array<string, true>|null  $knownReferences
     * @param  list<string>  $serverOnlyNamespaces
     */
    private function parseV2Unary(
        array $tokens,
        int &$cursor,
        int $depth,
        int &$nodeCount,
        bool $allowWildcard,
        FunctionRegistry $registry,
        bool $allowServerOnly,
        ?array $lookupTables,
        bool $inRowScope,
        ?array $knownReferences,
        array $serverOnlyNamespaces,
        int $maxParseDepth,
        int $maxNodes,
    ): FormulaAst {
        $this->assertV2Depth($depth, $maxParseDepth);

        $op = $this->matchOp($tokens, $cursor, ['!', '-']);
        if ($op !== null) {
            $arg = $this->parseV2Unary($tokens, $cursor, $depth + 1, $nodeCount, $allowWildcard, $registry, $allowServerOnly, $lookupTables, $inRowScope, $knownReferences, $serverOnlyNamespaces, $maxParseDepth, $maxNodes);
            $this->bumpV2Node($nodeCount, $maxNodes);

            return FormulaAst::unary($op, $arg);
        }

        return $this->parseV2Primary($tokens, $cursor, $depth, $nodeCount, $allowWildcard, $registry, $allowServerOnly, $lookupTables, $inRowScope, $knownReferences, $serverOnlyNamespaces, $maxParseDepth, $maxNodes);
    }

    /**
     * @param  list<array{type: string, value: int|float|string|bool|null, pos: int}>  $tokens
     * @param  array<string, LookupTable>|null  $lookupTables
     * @param  array<string, true>|null  $knownReferences
     * @param  list<string>  $serverOnlyNamespaces
     */
    private function parseV2Primary(
        array $tokens,
        int &$cursor,
        int $depth,
        int &$nodeCount,
        bool $allowWildcard,
        FunctionRegistry $registry,
        bool $allowServerOnly,
        ?array $lookupTables,
        bool $inRowScope,
        ?array $knownReferences,
        array $serverOnlyNamespaces,
        int $maxParseDepth,
        int $maxNodes,
    ): FormulaAst {
        $token = $tokens[$cursor];

        switch ($token['type']) {
            case FormulaLexer::TOKEN_NUMBER:
            case FormulaLexer::TOKEN_STRING:
            case FormulaLexer::TOKEN_BOOL:
            case FormulaLexer::TOKEN_NULL:
                $cursor++;
                $this->bumpV2Node($nodeCount, $maxNodes);

                return FormulaAst::literal($token['value']);

            case FormulaLexer::TOKEN_VAR:
                $cursor++;
                $name = $token['value'];
                if (! is_string($name) || $name === '') {
                    throw FormulaException::invalidPath('', 'Invalid variable token.');
                }

                $this->validateV2DollarReference($name, $allowServerOnly, $inRowScope, $knownReferences, $serverOnlyNamespaces);
                $this->bumpV2Node($nodeCount, $maxNodes);

                return FormulaAst::v2Variable($name);

            case FormulaLexer::TOKEN_PATH:
                $cursor++;
                $path = $token['value'];
                if (! is_string($path) || $path === '') {
                    throw FormulaException::invalidPath('', 'Invalid path token.');
                }

                if (! $inRowScope && (str_starts_with($path, '$.') || str_starts_with($path, '../'))) {
                    throw FormulaException::invalidScope($path);
                }

                if (str_contains($path, '*') && ! $allowWildcard) {
                    throw FormulaException::wildcardContext($path);
                }

                if ($knownReferences !== null && ! str_starts_with($path, '$.') && ! str_starts_with($path, '../') && ! isset($knownReferences[$path])) {
                    throw FormulaException::unknownReference($path);
                }

                $this->bumpV2Node($nodeCount, $maxNodes);

                return FormulaAst::v2Ref($path);

            case FormulaLexer::TOKEN_IDENT:
                return $this->parseV2Call($tokens, $cursor, $depth, $nodeCount, $allowWildcard, $registry, $allowServerOnly, $lookupTables, $inRowScope, $knownReferences, $serverOnlyNamespaces, $maxParseDepth, $maxNodes);

            case FormulaLexer::TOKEN_LPAREN:
                $cursor++;
                $expr = $this->parseV2Or($tokens, $cursor, $depth + 1, $nodeCount, $allowWildcard, $registry, $allowServerOnly, $lookupTables, $inRowScope, $knownReferences, $serverOnlyNamespaces, $maxParseDepth, $maxNodes);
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
     * @param  array<string, LookupTable>|null  $lookupTables
     * @param  array<string, true>|null  $knownReferences
     * @param  list<string>  $serverOnlyNamespaces
     */
    private function parseV2Call(
        array $tokens,
        int &$cursor,
        int $depth,
        int &$nodeCount,
        bool $parentAllowsWildcard,
        FunctionRegistry $registry,
        bool $allowServerOnly,
        ?array $lookupTables,
        bool $inRowScope,
        ?array $knownReferences,
        array $serverOnlyNamespaces,
        int $maxParseDepth,
        int $maxNodes,
    ): FormulaAst {
        $identToken = $tokens[$cursor++];
        $rawName = $identToken['value'];
        if (! is_string($rawName)) {
            throw FormulaException::syntaxError("Expected function name at position {$identToken['pos']}.", $identToken['pos']);
        }

        $openParen = $tokens[$cursor];
        if ($openParen['type'] !== FormulaLexer::TOKEN_LPAREN) {
            throw FormulaException::syntaxError(
                "Expected '(' after function name [{$rawName}] at position {$openParen['pos']}.",
                $openParen['pos'],
            );
        }
        $cursor++;

        $resolvedCanonical = $registry->resolveCanonical($rawName);
        if ($resolvedCanonical === null) {
            throw FormulaException::unknownFunction($rawName);
        }

        if (! $allowServerOnly && $registry->isServerOnly($rawName)) {
            throw FormulaException::serverOnly($resolvedCanonical.'()');
        }

        $childAllowsWildcard = $registry->allowsWildcardArgs($resolvedCanonical);

        $args = [];
        if ($tokens[$cursor]['type'] !== FormulaLexer::TOKEN_RPAREN) {
            while (true) {
                $argStartToken = $tokens[$cursor];
                $allowArgWildcard = $childAllowsWildcard && (
                    $argStartToken['type'] === FormulaLexer::TOKEN_PATH
                    || ($argStartToken['type'] === FormulaLexer::TOKEN_IDENT && FunctionRegistry::normalizeName((string) $argStartToken['value']) === 'field')
                );

                // Parse argument strictly: wildcard path only allowed as a direct bare argument to aggregate functions.
                $arg = $this->parseV2Or(
                    tokens: $tokens,
                    cursor: $cursor,
                    depth: $depth + 1,
                    nodeCount: $nodeCount,
                    allowWildcard: $allowArgWildcard,
                    registry: $registry,
                    allowServerOnly: $allowServerOnly,
                    lookupTables: $lookupTables,
                    inRowScope: $inRowScope,
                    knownReferences: $knownReferences,
                    serverOnlyNamespaces: $serverOnlyNamespaces,
                    maxParseDepth: $maxParseDepth,
                    maxNodes: $maxNodes,
                );

                if (! $allowArgWildcard && $arg->type === 'ref' && $arg->path !== null && str_contains($arg->path, '*')) {
                    throw FormulaException::wildcardContext($arg->path);
                }

                // If a wildcard ref was wrapped in a compound expression inside an aggregate arg (e.g. sum(items.*.x + 1)), reject it.
                if ($allowArgWildcard && $arg->type !== 'ref' && ! ($arg->type === 'call' && $arg->fn === 'field')) {
                    $deps = $arg->getDependencies()['fields'];
                    foreach ($deps as $dep) {
                        if (str_contains($dep, '*')) {
                            throw FormulaException::wildcardContext($dep);
                        }
                    }
                }

                $args[] = $arg;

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

        $canonical = $registry->validateCall($rawName, count($args), $allowServerOnly);

        $this->validateSpecialCall($canonical, $args, $lookupTables, $allowServerOnly, $parentAllowsWildcard, $inRowScope, $knownReferences, $serverOnlyNamespaces);
        $this->bumpV2Node($nodeCount, $maxNodes);

        return FormulaAst::v2Call($canonical, $args);
    }

    /**
     * @param  list<FormulaAst>  $args
     * @param  array<string, LookupTable>|null  $lookupTables
     * @param  array<string, true>|null  $knownReferences
     * @param  list<string>  $serverOnlyNamespaces
     */
    private function validateSpecialCall(
        string $canonical,
        array $args,
        ?array $lookupTables,
        bool $allowServerOnly,
        bool $parentAllowsWildcard,
        bool $inRowScope,
        ?array $knownReferences,
        array $serverOnlyNamespaces,
    ): void {
        if ($canonical === 'field') {
            $arg0 = $args[0] ?? null;
            if ($arg0 === null || $arg0->type !== 'literal' || ! is_string($arg0->value) || $arg0->value === '') {
                throw FormulaException::syntaxError('field() requires a non-empty string literal path.');
            }

            $path = $arg0->value;
            $this->validateFieldLiteralPath($path, $parentAllowsWildcard, $allowServerOnly, $inRowScope, $knownReferences, $serverOnlyNamespaces);

            return;
        }

        if ($canonical === 'lookup' || $canonical === 'lookup_range') {
            $arg0 = $args[0] ?? null;
            if ($arg0 === null || $arg0->type !== 'literal' || ! is_string($arg0->value) || $arg0->value === '') {
                throw FormulaException::unknownTable('');
            }

            if ($lookupTables !== null) {
                $tableName = $arg0->value;
                if (! array_key_exists($tableName, $lookupTables)) {
                    throw FormulaException::unknownTable($tableName);
                }

                $table = $lookupTables[$tableName];
                if (! $allowServerOnly && $table->isServerOnly()) {
                    throw FormulaException::serverOnly("lookup({$tableName})");
                }

                if ($canonical === 'lookup_range' && $table->getType() !== 'ranges') {
                    throw FormulaException::tableOrder($tableName);
                }
            }

            return;
        }

        if ($canonical === 'format_date' && isset($args[1]) && $args[1]->type === 'literal' && is_string($args[1]->value)) {
            Dates::validateFormatPattern($args[1]->value);
        }
    }

    /**
     * @param  array<string, true>|null  $knownReferences
     * @param  list<string>  $serverOnlyNamespaces
     */
    private function validateV2DollarReference(
        string $name,
        bool $allowServerOnly,
        bool $inRowScope,
        ?array $knownReferences,
        array $serverOnlyNamespaces,
    ): void {
        if ($name === 'index') {
            if (! $inRowScope) {
                throw FormulaException::invalidScope('$index');
            }

            return;
        }

        $segments = explode('.', $name);
        foreach ($segments as $seg) {
            if (in_array($seg, FormulaAst::FORBIDDEN_PATH_SEGMENTS, true)) {
                throw FormulaException::invalidPath('$'.$name, "Forbidden path segment [{$seg}].");
            }
        }

        $ns = $segments[0];
        if (! $allowServerOnly && in_array($ns, $serverOnlyNamespaces, true)) {
            throw FormulaException::serverOnly('$'.$name);
        }

        if ($knownReferences !== null && ($ns === 'context' || $ns === 'user')) {
            if ($name === 'user.authenticated') {
                return;
            }
            if (! isset($knownReferences['$'.$name])) {
                throw FormulaException::unknownReference('$'.$name);
            }
        }
    }

    /**
     * @param  array<string, true>|null  $knownReferences
     * @param  list<string>  $serverOnlyNamespaces
     */
    private function validateFieldLiteralPath(
        string $path,
        bool $allowWildcard,
        bool $allowServerOnly,
        bool $inRowScope,
        ?array $knownReferences,
        array $serverOnlyNamespaces,
    ): void {
        if ($path === '$index') {
            if (! $inRowScope) {
                throw FormulaException::invalidScope('$index');
            }

            return;
        }

        if (str_starts_with($path, '$') && ! str_starts_with($path, '$.')) {
            $this->validateV2DollarReference(substr($path, 1), $allowServerOnly, $inRowScope, $knownReferences, $serverOnlyNamespaces);

            return;
        }

        $rest = $path;
        if (str_starts_with($rest, '$.')) {
            $rest = substr($rest, 2);
        } else {
            while (str_starts_with($rest, '../')) {
                $rest = substr($rest, 3);
            }
        }

        if ($rest === '') {
            throw FormulaException::invalidPath($path);
        }

        foreach (explode('.', $rest) as $segment) {
            if (in_array($segment, FormulaAst::FORBIDDEN_PATH_SEGMENTS, true)) {
                throw FormulaException::invalidPath($path, "Forbidden path segment [{$segment}].");
            }
            if ($segment === '*') {
                if (! $allowWildcard) {
                    throw FormulaException::wildcardContext($path);
                }

                continue;
            }
            if (preg_match('/^[A-Za-z0-9_-]+\z/', $segment) !== 1) {
                throw FormulaException::invalidPath($path, "Invalid segment [{$segment}].");
            }
        }

        if (! $inRowScope && (str_starts_with($path, '$.') || str_starts_with($path, '../'))) {
            throw FormulaException::invalidScope($path);
        }

        if (
            $knownReferences !== null
            && ! str_starts_with($path, '$.')
            && ! str_starts_with($path, '../')
            && ! str_contains($path, '*')
            && ! isset($knownReferences[$path])
        ) {
            throw FormulaException::unknownReference($path);
        }
    }

    /**
     * E10 §5.1 v2 tokenizer supporting T-set whitespace, scientific notation numbers,
     * \uXXXX string escapes, $index, $context.key, and non-hyphenated identifiers.
     *
     * @return list<array{type: string, value: int|float|string|bool|null, pos: int}>
     */
    private function tokenizeV2(string $expression): array
    {
        if (preg_replace('/^'.self::V2_TRIM_CLASS.'+|'.self::V2_TRIM_CLASS.'+\z/u', '', $expression) === '') {
            throw FormulaException::empty();
        }

        $tokens = [];
        $len = strlen($expression);
        $pos = 0;

        while ($pos < $len) {
            // Skip T-set whitespace (UTF-8 aware).
            if (preg_match('/\G'.self::V2_TRIM_CLASS.'+/u', $expression, $ws, 0, $pos) === 1) {
                $pos += strlen($ws[0]);

                continue;
            }

            $ch = $expression[$pos];

            if ($ch === '(') {
                $tokens[] = ['type' => FormulaLexer::TOKEN_LPAREN, 'value' => '(', 'pos' => $pos++];

                continue;
            }

            if ($ch === ')') {
                $tokens[] = ['type' => FormulaLexer::TOKEN_RPAREN, 'value' => ')', 'pos' => $pos++];

                continue;
            }

            if ($ch === ',') {
                $tokens[] = ['type' => FormulaLexer::TOKEN_COMMA, 'value' => ',', 'pos' => $pos++];

                continue;
            }

            if ($pos + 1 < $len) {
                $pair = $ch.$expression[$pos + 1];
                if (in_array($pair, ['==', '!=', '<=', '>=', '&&', '||'], true)) {
                    $tokens[] = ['type' => FormulaLexer::TOKEN_OP, 'value' => $pair, 'pos' => $pos];
                    $pos += 2;

                    continue;
                }
            }

            if (in_array($ch, ['+', '-', '*', '/', '%', '<', '>', '!'], true)) {
                $tokens[] = ['type' => FormulaLexer::TOKEN_OP, 'value' => $ch, 'pos' => $pos++];

                continue;
            }

            if ($ch === '"' || $ch === "'") {
                $tokens[] = $this->readV2String($expression, $pos, $len);

                continue;
            }

            if (ctype_digit($ch)) {
                $tokens[] = $this->readV2Number($expression, $pos, $len);

                continue;
            }

            if ($ch === '$') {
                $tokens[] = $this->readV2Dollar($expression, $pos, $len);

                continue;
            }

            if ($ch === '.' && substr($expression, $pos, 3) === '../') {
                $tokens[] = $this->readV2ParentPath($expression, $pos, $len);

                continue;
            }

            if ($this->isIdentStart($ch)) {
                $tokens[] = $this->readV2IdentOrPath($expression, $pos, $len);

                continue;
            }

            throw FormulaException::syntaxError("Unexpected character [{$ch}] at position {$pos}.", $pos);
        }

        $tokens[] = ['type' => FormulaLexer::TOKEN_EOF, 'value' => null, 'pos' => $len];

        return $tokens;
    }

    /**
     * @return array{type: string, value: string, pos: int}
     */
    private function readV2String(string $expression, int &$pos, int $len): array
    {
        $start = $pos;
        $quote = $expression[$pos++];
        $out = '';

        while ($pos < $len) {
            $ch = $expression[$pos++];
            if ($ch === $quote) {
                return ['type' => FormulaLexer::TOKEN_STRING, 'value' => $out, 'pos' => $start];
            }

            if ($ch === '\\') {
                if ($pos >= $len) {
                    throw FormulaException::syntaxError('Unterminated escape sequence in string literal.', $pos - 1);
                }
                $esc = $expression[$pos++];
                if ($esc === 'u') {
                    $hex = substr($expression, $pos, 4);
                    if (strlen($hex) !== 4 || preg_match('/^[0-9a-fA-F]{4}\z/', $hex) !== 1) {
                        throw FormulaException::syntaxError('Invalid \\uXXXX escape sequence in string literal.', $pos - 2);
                    }
                    $codePoint = (int) hexdec($hex);
                    if ($codePoint >= 0xD800 && $codePoint <= 0xDFFF) {
                        throw FormulaException::syntaxError('Surrogate code points are not allowed in \\uXXXX escapes.', $pos - 2);
                    }
                    $chr = mb_chr($codePoint, 'UTF-8');
                    $out .= $chr;
                    $pos += 4;

                    continue;
                }

                $out .= match ($esc) {
                    '\\' => '\\',
                    "'" => "'",
                    '"' => '"',
                    'n' => "\n",
                    't' => "\t",
                    default => throw FormulaException::syntaxError("Invalid escape sequence [\\{$esc}] in string literal.", $pos - 2),
                };

                continue;
            }

            $out .= $ch;
        }

        throw FormulaException::syntaxError('Unterminated string literal.', $start);
    }

    /**
     * E10 §5.1: digits , [ "." , digits ] , [ ( "e" | "E" ) , [ "+" | "-" ] , digits ]
     *
     * @return array{type: string, value: float, pos: int}
     */
    private function readV2Number(string $expression, int &$pos, int $len): array
    {
        $start = $pos;
        while ($pos < $len && ctype_digit($expression[$pos])) {
            $pos++;
        }

        if ($pos < $len && $expression[$pos] === '.') {
            if ($pos + 1 >= $len || ! ctype_digit($expression[$pos + 1])) {
                throw FormulaException::syntaxError("Invalid numeric literal at position {$start}.", $start);
            }
            $pos++;
            while ($pos < $len && ctype_digit($expression[$pos])) {
                $pos++;
            }
        }

        if ($pos < $len && ($expression[$pos] === 'e' || $expression[$pos] === 'E')) {
            $pos++;
            if ($pos < $len && ($expression[$pos] === '+' || $expression[$pos] === '-')) {
                $pos++;
            }
            if ($pos >= $len || ! ctype_digit($expression[$pos])) {
                throw FormulaException::syntaxError("Invalid scientific notation literal at position {$start}.", $start);
            }
            while ($pos < $len && ctype_digit($expression[$pos])) {
                $pos++;
            }
        }

        if ($pos < $len && ($this->isIdentStart($expression[$pos]) || $expression[$pos] === '.')) {
            throw FormulaException::syntaxError("Invalid numeric literal at position {$start}.", $start);
        }

        $raw = substr($expression, $start, $pos - $start);
        $float = (float) $raw;
        if (! is_finite($float)) {
            throw FormulaException::syntaxError("Numeric literal [{$raw}] is out of range.", $start);
        }

        return ['type' => FormulaLexer::TOKEN_NUMBER, 'value' => $float == 0.0 ? 0.0 : $float, 'pos' => $start];
    }

    /**
     * @return array{type: string, value: string, pos: int}
     */
    private function readV2Dollar(string $expression, int &$pos, int $len): array
    {
        $start = $pos;
        $pos++;

        if ($pos >= $len) {
            throw FormulaException::syntaxError('Bare [$] is not a valid reference.', $start);
        }

        if ($expression[$pos] === '.') {
            $pos++;
            $path = $this->readV2PathSegments($expression, $pos, $len, '$.');

            return ['type' => FormulaLexer::TOKEN_PATH, 'value' => $path, 'pos' => $start];
        }

        if ($this->isIdentStart($expression[$pos])) {
            $nameStart = $pos;
            while ($pos < $len && $this->isIdentContinue($expression[$pos])) {
                $pos++;
            }
            $name = substr($expression, $nameStart, $pos - $nameStart);

            if ($pos < $len && $expression[$pos] === '.') {
                $pos++;
                $full = $this->readV2PathSegments($expression, $pos, $len, $name.'.');

                return ['type' => FormulaLexer::TOKEN_VAR, 'value' => $full, 'pos' => $start];
            }

            return ['type' => FormulaLexer::TOKEN_VAR, 'value' => $name, 'pos' => $start];
        }

        throw FormulaException::syntaxError("Invalid [$] reference at position {$start}.", $start);
    }

    /**
     * @return array{type: string, value: string, pos: int}
     */
    private function readV2ParentPath(string $expression, int &$pos, int $len): array
    {
        $start = $pos;
        $prefix = '';
        while ($pos + 2 < $len && substr($expression, $pos, 3) === '../') {
            $prefix .= '../';
            $pos += 3;
        }

        $path = $this->readV2PathSegments($expression, $pos, $len, $prefix);

        return ['type' => FormulaLexer::TOKEN_PATH, 'value' => $path, 'pos' => $start];
    }

    /**
     * @return array{type: string, value: string|bool|null, pos: int}
     */
    private function readV2IdentOrPath(string $expression, int &$pos, int $len): array
    {
        $start = $pos;
        while ($pos < $len && $this->isIdentContinue($expression[$pos])) {
            $pos++;
        }

        $ident = substr($expression, $start, $pos - $start);

        if ($pos < $len && $expression[$pos] === '.') {
            if (in_array($ident, FormulaAst::FORBIDDEN_PATH_SEGMENTS, true)) {
                throw FormulaException::invalidPath($ident, "Forbidden path segment [{$ident}].");
            }
            $pos++;
            $path = $this->readV2PathSegments($expression, $pos, $len, $ident.'.');

            return ['type' => FormulaLexer::TOKEN_PATH, 'value' => $path, 'pos' => $start];
        }

        // Skip T-set whitespace when looking ahead for '('.
        $lookahead = $pos;
        if (preg_match('/\G'.self::V2_TRIM_CLASS.'+/u', $expression, $ws, 0, $lookahead) === 1) {
            $lookahead += strlen($ws[0]);
        }

        if ($lookahead < $len && $expression[$lookahead] === '(') {
            return ['type' => FormulaLexer::TOKEN_IDENT, 'value' => $ident, 'pos' => $start];
        }

        if ($ident === 'true') {
            return ['type' => FormulaLexer::TOKEN_BOOL, 'value' => true, 'pos' => $start];
        }
        if ($ident === 'false') {
            return ['type' => FormulaLexer::TOKEN_BOOL, 'value' => false, 'pos' => $start];
        }
        if ($ident === 'null') {
            return ['type' => FormulaLexer::TOKEN_NULL, 'value' => null, 'pos' => $start];
        }

        if (in_array($ident, FormulaAst::FORBIDDEN_PATH_SEGMENTS, true)) {
            throw FormulaException::invalidPath($ident, "Forbidden path segment [{$ident}].");
        }

        return ['type' => FormulaLexer::TOKEN_PATH, 'value' => $ident, 'pos' => $start];
    }

    private function readV2PathSegments(string $expression, int &$pos, int $len, string $prefix): string
    {
        $segments = [];

        while (true) {
            $partial = $prefix.implode('.', $segments);
            if ($pos >= $len) {
                throw FormulaException::invalidPath($partial, 'Expected path segment.');
            }

            $ch = $expression[$pos];
            if ($ch === '*') {
                $pos++;
                if ($pos < $len && $this->isIdentContinue($expression[$pos])) {
                    throw FormulaException::invalidPath($partial.'.*', 'Wildcard segment cannot have trailing characters.');
                }
                $segments[] = '*';
            } elseif (ctype_digit($ch)) {
                $segStart = $pos;
                while ($pos < $len && ctype_digit($expression[$pos])) {
                    $pos++;
                }
                if ($pos < $len && $this->isIdentStart($expression[$pos])) {
                    throw FormulaException::invalidPath($partial, 'Numeric path segment cannot be followed by identifier characters.');
                }
                $segments[] = substr($expression, $segStart, $pos - $segStart);
            } elseif ($this->isIdentStart($ch)) {
                $segStart = $pos;
                while ($pos < $len && $this->isIdentContinue($expression[$pos])) {
                    $pos++;
                }
                $seg = substr($expression, $segStart, $pos - $segStart);
                if (in_array($seg, FormulaAst::FORBIDDEN_PATH_SEGMENTS, true)) {
                    throw FormulaException::invalidPath($prefix.implode('.', [...$segments, $seg]), "Forbidden path segment [{$seg}].");
                }
                $segments[] = $seg;
            } else {
                throw FormulaException::invalidPath($partial, "Invalid character [{$ch}] in path.");
            }

            if ($pos < $len && $expression[$pos] === '.') {
                $pos++;

                continue;
            }

            break;
        }

        return $prefix.implode('.', $segments);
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

    private function assertV2Depth(int $depth, int $maxDepth): void
    {
        if ($depth > $maxDepth) {
            throw FormulaException::depthExceeded($maxDepth);
        }
    }

    private function bumpV2Node(int &$nodeCount, int $maxNodes): void
    {
        $nodeCount++;
        if ($nodeCount > $maxNodes) {
            throw FormulaException::depthExceeded($maxNodes);
        }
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

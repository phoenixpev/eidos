<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class FormulaException extends FormBuilderException
{
    public const ERROR_CODE = 'formula_error';

    public const STATUS_CODE = 422;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'Invalid formula expression.',
        string $errorCode = self::ERROR_CODE,
        array $context = [],
        ?\Throwable $previous = null,
        public readonly ?string $parityErrorCode = null,
    ) {
        parent::__construct($message, $errorCode, self::STATUS_CODE, $context, $previous);
    }

    public static function empty(): self
    {
        return new self('Formula expression cannot be empty.', 'formula_empty', [], null, 'E_PARSE');
    }

    public static function tooLong(int $maxLength): self
    {
        return new self(
            "Formula expression exceeds maximum length of {$maxLength} UTF-8 bytes.",
            'formula_too_long',
            ['maxLength' => $maxLength],
            null,
            'E_DEPTH',
        );
    }

    public static function depthExceeded(int $maxDepth): self
    {
        return new self(
            "Formula exceeds maximum nesting depth of {$maxDepth}.",
            'formula_depth_exceeded',
            ['maxDepth' => $maxDepth],
            null,
            'E_DEPTH',
        );
    }

    public static function unknownFunction(string $name): self
    {
        return new self(
            "Unknown or disallowed formula function [{$name}].",
            'unknown_function',
            ['function' => $name],
            null,
            'E_UNKNOWN_FUNCTION',
        );
    }

    public static function invalidArity(string $fn, string $expected, int $actual): self
    {
        return new self(
            "Formula function [{$fn}] expects {$expected} argument(s), got {$actual}.",
            'invalid_arity',
            ['function' => $fn, 'expected' => $expected, 'actual' => $actual],
            null,
            'E_ARITY',
        );
    }

    public static function invalidPath(string $path, ?string $reason = null, ?string $parityErrorCode = 'E_PARSE'): self
    {
        $message = $reason !== null
            ? "Invalid formula path [{$path}]: {$reason}"
            : "Invalid formula path [{$path}].";

        return new self($message, 'invalid_path', ['path' => $path], null, $parityErrorCode);
    }

    public static function syntaxError(string $message, ?int $position = null): self
    {
        $context = $position !== null ? ['position' => $position] : [];

        return new self($message, 'syntax_error', $context, null, 'E_PARSE');
    }

    /**
     * @param  list<string>  $cycle
     */
    public static function circularVariable(string $name, array $cycle = []): self
    {
        return new self(
            "Circular computed variable dependency detected for [\${$name}].",
            'circular_variable',
            ['variable' => $name, 'cycle' => $cycle],
            null,
            'E_PARSE',
        );
    }

    public static function invalidAst(string $message): self
    {
        return new self($message, 'invalid_ast', [], null, 'E_PARSE');
    }

    public static function unknownReference(string $reference): self
    {
        return new self(
            "Unknown formula reference [{$reference}].",
            'unknown_reference',
            ['reference' => $reference],
            null,
            'E_UNKNOWN_REFERENCE',
        );
    }

    public static function unknownTable(string $table): self
    {
        return new self(
            "Unknown lookup table [{$table}].",
            'unknown_table',
            ['table' => $table],
            null,
            'E_UNKNOWN_TABLE',
        );
    }

    public static function tableOrder(string $table): self
    {
        return new self(
            "Lookup range table [{$table}] bounds must be numeric and strictly ascending.",
            'table_order',
            ['table' => $table],
            null,
            'E_TABLE_ORDER',
        );
    }

    public static function wildcardContext(string $path): self
    {
        return new self(
            "Wildcard path [{$path}] is only allowed inside aggregate functions.",
            'wildcard_context',
            ['path' => $path],
            null,
            'E_WILDCARD_CONTEXT',
        );
    }

    public static function serverOnly(string $symbol): self
    {
        return new self(
            "Symbol [{$symbol}] is server-only and cannot be used in a client-evaluated formula.",
            'server_only',
            ['symbol' => $symbol],
            null,
            'E_SERVER_ONLY',
        );
    }

    public static function invalidScope(string $reference): self
    {
        return new self(
            "Reference [{$reference}] is only valid inside a repeater row scope.",
            'invalid_scope',
            ['reference' => $reference],
            null,
            'E_SCOPE',
        );
    }

    public static function invalidFormat(string $pattern): self
    {
        return new self(
            "Invalid date format pattern [{$pattern}].",
            'invalid_format',
            ['pattern' => $pattern],
            null,
            'E_FORMAT',
        );
    }
}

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
    ) {
        parent::__construct($message, $errorCode, self::STATUS_CODE, $context, $previous);
    }

    public static function empty(): self
    {
        return new self('Formula expression cannot be empty.', 'formula_empty');
    }

    public static function tooLong(int $maxLength): self
    {
        return new self(
            "Formula expression exceeds maximum length of {$maxLength} UTF-8 bytes.",
            'formula_too_long',
            ['maxLength' => $maxLength],
        );
    }

    public static function depthExceeded(int $maxDepth): self
    {
        return new self(
            "Formula exceeds maximum nesting depth of {$maxDepth}.",
            'formula_depth_exceeded',
            ['maxDepth' => $maxDepth],
        );
    }

    public static function unknownFunction(string $name): self
    {
        return new self(
            "Unknown or disallowed formula function [{$name}].",
            'unknown_function',
            ['function' => $name],
        );
    }

    public static function invalidArity(string $fn, string $expected, int $actual): self
    {
        return new self(
            "Formula function [{$fn}] expects {$expected} argument(s), got {$actual}.",
            'invalid_arity',
            ['function' => $fn, 'expected' => $expected, 'actual' => $actual],
        );
    }

    public static function invalidPath(string $path, ?string $reason = null): self
    {
        $message = $reason !== null
            ? "Invalid formula path [{$path}]: {$reason}"
            : "Invalid formula path [{$path}].";

        return new self($message, 'invalid_path', ['path' => $path]);
    }

    public static function syntaxError(string $message, ?int $position = null): self
    {
        $context = $position !== null ? ['position' => $position] : [];

        return new self($message, 'syntax_error', $context);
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
        );
    }

    public static function invalidAst(string $message): self
    {
        return new self($message, 'invalid_ast');
    }
}

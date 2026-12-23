<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Diff;

use Eidos\Forms\Forms\AbstractForm;
use ReflectionClass;

/**
 * Pure reflection and token-scan facts about a form class (zero execution).
 */
final readonly class FormIntrospection
{
    public function __construct(
        private bool $overridesMigrateDraft,
        private string $classFile,
    ) {}

    /**
     * @param  class-string<AbstractForm>  $formClass
     */
    public static function fromClass(string $formClass): self
    {
        $reflection = new ReflectionClass($formClass);
        $file = $reflection->getFileName();
        $overrides = false;

        if ($reflection->hasMethod('migrateDraft')) {
            $declaring = $reflection->getMethod('migrateDraft')->getDeclaringClass()->getName();
            $overrides = $declaring !== AbstractForm::class;
        }

        return new self(
            overridesMigrateDraft: $overrides,
            classFile: $file !== false ? $file : '',
        );
    }

    public static function synthetic(bool $overridesMigrateDraft = false, string $classFile = ''): self
    {
        return new self(
            overridesMigrateDraft: $overridesMigrateDraft,
            classFile: $classFile,
        );
    }

    public function overridesMigrateDraft(): bool
    {
        return $this->overridesMigrateDraft;
    }

    public function classFile(): string
    {
        return $this->classFile;
    }

    public function lineOfFieldLiteral(string $name): ?int
    {
        if ($this->classFile === '' || ! is_file($this->classFile)) {
            return null;
        }

        $source = file_get_contents($this->classFile);
        if ($source === false) {
            return null;
        }

        $leaf = str_contains($name, '.') ? substr($name, (int) strrpos($name, '.') + 1) : $name;
        if ($leaf === '' || $leaf === '*') {
            return null;
        }

        $tokens = token_get_all($source);
        $count = count($tokens);
        $insideSchemaMethod = false;
        $braceDepth = 0;
        $methodStartDepth = 0;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (is_array($token) && $token[0] === T_FUNCTION) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $next = $tokens[$j];
                    if (is_array($next) && $next[0] === T_WHITESPACE) {
                        continue;
                    }
                    if (is_array($next) && $next[0] === T_STRING && in_array($next[1], ['schema', 'patchSchema'], true)) {
                        $insideSchemaMethod = true;
                        $methodStartDepth = $braceDepth;
                    }

                    break;
                }
            }

            if ($token === '{') {
                $braceDepth++;

                continue;
            }

            if ($token === '}') {
                $braceDepth--;
                if ($insideSchemaMethod && $braceDepth <= $methodStartDepth) {
                    $insideSchemaMethod = false;
                }

                continue;
            }

            if ($insideSchemaMethod && is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $literal = $this->unquoteStringLiteral($token[1]);
                if ($literal === $leaf || $literal === $name) {
                    return $token[2];
                }
            }
        }

        return null;
    }

    private function unquoteStringLiteral(string $raw): string
    {
        if (strlen($raw) < 2) {
            return $raw;
        }

        $quote = $raw[0];
        $inner = substr($raw, 1, -1);

        if ($quote === "'") {
            return str_replace(["\\'", '\\\\'], ["'", '\\'], $inner);
        }

        return stripcslashes($inner);
    }
}

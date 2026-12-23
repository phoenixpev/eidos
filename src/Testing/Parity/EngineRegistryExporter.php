<?php

declare(strict_types=1);

namespace Eidos\Forms\Testing\Parity;

use Eidos\Forms\Engine\Engine;
use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Logic\FunctionRegistry;

/**
 * Exports deterministic sorted `tests/parity/registry.json` metadata matching `scripts/engine-registry.mjs` (E10 §8).
 */
final class EngineRegistryExporter
{
    /**
     * @return array{
     *     engineVersion: int,
     *     operators: list<string>,
     *     quantifiers: list<string>,
     *     combinators: list<string>,
     *     functions: list<string>,
     *     errorCodes: list<string>,
     * }
     */
    public function export(): array
    {
        $operators = array_map(
            static fn (Operator $op): string => $op->value,
            Operator::cases(),
        );
        sort($operators);

        $quantifiers = Engine::QUANTIFIER_OPS;
        sort($quantifiers);

        $combinators = Engine::COMBINATOR_OPS;
        sort($combinators);

        $functions = FunctionRegistry::builtinNames();
        sort($functions);

        $errorCodes = Engine::FORMULA_ERROR_CODES;
        sort($errorCodes);

        return [
            'engineVersion' => Engine::VERSION,
            'operators' => $operators,
            'quantifiers' => $quantifiers,
            'combinators' => $combinators,
            'functions' => $functions,
            'errorCodes' => $errorCodes,
        ];
    }

    public function toJson(): string
    {
        $encoded = json_encode(
            $this->export(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        return $encoded."\n";
    }

    /**
     * Compare committed JSON contents against the freshly exported registry.
     * Returns null when identical, or a concise diff description on drift.
     */
    public function check(string $filePath): ?string
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            return "Registry file not found at [{$filePath}].";
        }

        $actualRaw = file_get_contents($filePath);
        if ($actualRaw === false) {
            return "Unable to read registry file at [{$filePath}].";
        }

        $actualNormalized = str_replace("\r\n", "\n", $actualRaw);
        $expected = $this->toJson();

        if ($actualNormalized === $expected) {
            return null;
        }

        $actualDecoded = json_decode($actualRaw, true);
        if (! is_array($actualDecoded)) {
            return "Registry file at [{$filePath}] is not valid JSON.";
        }

        $expectedArray = $this->export();
        if ($actualDecoded === $expectedArray) {
            return "Registry file formatting drifted at [{$filePath}].";
        }

        $diffs = [];
        foreach ($expectedArray as $key => $val) {
            if (! array_key_exists($key, $actualDecoded) || $actualDecoded[$key] !== $val) {
                $diffs[] = $key;
            }
        }
        foreach (array_keys($actualDecoded) as $key) {
            if (! array_key_exists($key, $expectedArray)) {
                $diffs[] = (string) $key;
            }
        }

        sort($diffs);

        return 'Engine registry mismatch on keys: '.implode(', ', array_unique($diffs)).'.';
    }
}

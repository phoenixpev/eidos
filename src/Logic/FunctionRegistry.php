<?php

declare(strict_types=1);

namespace Eidos\Forms\Logic;

use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Formulas\FormulaAst;

/**
 * Registry of built-in E10 v2 formula functions plus custom client/server-only functions.
 * Names are matched case-insensitively with underscores ignored (`format_number` === `formatNumber`).
 */
final class FunctionRegistry
{
    /**
     * Canonical built-in E10 v2 function catalogue (E10 §5.3).
     *
     * @var array<string, array{min: int, max: int, wildcardArgs: bool}>
     */
    public const BUILTINS = [
        'abs' => ['min' => 1, 'max' => 1, 'wildcardArgs' => false],
        'addDays' => ['min' => 2, 'max' => 2, 'wildcardArgs' => false],
        'avg' => ['min' => 1, 'max' => FormulaAst::MAX_FUNCTION_ARGS, 'wildcardArgs' => true],
        'ceil' => ['min' => 1, 'max' => 1, 'wildcardArgs' => false],
        'coalesce' => ['min' => 1, 'max' => FormulaAst::MAX_FUNCTION_ARGS, 'wildcardArgs' => false],
        'concat' => ['min' => 1, 'max' => FormulaAst::MAX_FUNCTION_ARGS, 'wildcardArgs' => false],
        'count' => ['min' => 1, 'max' => 1, 'wildcardArgs' => true],
        'countFilled' => ['min' => 1, 'max' => 1, 'wildcardArgs' => true],
        'diffDays' => ['min' => 2, 'max' => 2, 'wildcardArgs' => false],
        'diffYears' => ['min' => 2, 'max' => 2, 'wildcardArgs' => false],
        'field' => ['min' => 1, 'max' => 1, 'wildcardArgs' => false],
        'floor' => ['min' => 1, 'max' => 1, 'wildcardArgs' => false],
        'format_date' => ['min' => 1, 'max' => 3, 'wildcardArgs' => false],
        'format_number' => ['min' => 1, 'max' => 3, 'wildcardArgs' => false],
        'iif' => ['min' => 3, 'max' => 3, 'wildcardArgs' => false],
        'len' => ['min' => 1, 'max' => 1, 'wildcardArgs' => false],
        'lookup' => ['min' => 2, 'max' => 3, 'wildcardArgs' => false],
        'lookup_range' => ['min' => 2, 'max' => 3, 'wildcardArgs' => false],
        'lower' => ['min' => 1, 'max' => 1, 'wildcardArgs' => false],
        'max' => ['min' => 1, 'max' => FormulaAst::MAX_FUNCTION_ARGS, 'wildcardArgs' => true],
        'min' => ['min' => 1, 'max' => FormulaAst::MAX_FUNCTION_ARGS, 'wildcardArgs' => true],
        'now' => ['min' => 0, 'max' => 0, 'wildcardArgs' => false],
        'round' => ['min' => 1, 'max' => 2, 'wildcardArgs' => false],
        'substr' => ['min' => 2, 'max' => 3, 'wildcardArgs' => false],
        'sum' => ['min' => 1, 'max' => FormulaAst::MAX_FUNCTION_ARGS, 'wildcardArgs' => true],
        'today' => ['min' => 0, 'max' => 0, 'wildcardArgs' => false],
        'trim' => ['min' => 1, 'max' => 1, 'wildcardArgs' => false],
        'upper' => ['min' => 1, 'max' => 1, 'wildcardArgs' => false],
    ];

    /**
     * Boot-time static custom function definitions (matching E10 §5.4 API).
     * Never mutated per-request; call resetCustom() in tests if needed.
     *
     * @var array<string, array{name: string, callable: callable, serverOnly: bool, min: int, max: int}>
     */
    private static array $globalCustom = [];

    /**
     * @var array<string, array{name: string, callable: callable, serverOnly: bool, min: int, max: int}>
     */
    private array $custom = [];

    /**
     * @var array<string, string>
     */
    private array $builtinNormalized = [];

    public function __construct(bool $includeGlobalCustom = true)
    {
        foreach (array_keys(self::BUILTINS) as $canonical) {
            $this->builtinNormalized[self::normalizeName($canonical)] = $canonical;
        }

        if ($includeGlobalCustom) {
            $this->custom = self::$globalCustom;
        }
    }

    public static function serverOnly(string $name, callable $callable, int $minArgs = 0, ?int $maxArgs = null): void
    {
        self::$globalCustom[self::normalizeName($name)] = self::buildCustomEntry($name, $callable, true, $minArgs, $maxArgs);
    }

    public static function client(string $name, callable $callable, int $minArgs = 0, ?int $maxArgs = null): void
    {
        self::$globalCustom[self::normalizeName($name)] = self::buildCustomEntry($name, $callable, false, $minArgs, $maxArgs);
    }

    public static function resetCustom(): void
    {
        self::$globalCustom = [];
    }

    public function registerServerOnly(string $name, callable $callable, int $minArgs = 0, ?int $maxArgs = null): self
    {
        $this->custom[self::normalizeName($name)] = self::buildCustomEntry($name, $callable, true, $minArgs, $maxArgs);

        return $this;
    }

    public function registerClient(string $name, callable $callable, int $minArgs = 0, ?int $maxArgs = null): self
    {
        $this->custom[self::normalizeName($name)] = self::buildCustomEntry($name, $callable, false, $minArgs, $maxArgs);

        return $this;
    }

    public static function normalizeName(string $name): string
    {
        return str_replace('_', '', strtolower($name));
    }

    public function has(string $name): bool
    {
        $normalized = self::normalizeName($name);

        return isset($this->builtinNormalized[$normalized]) || isset($this->custom[$normalized]);
    }

    public function resolveCanonical(string $name): ?string
    {
        $normalized = self::normalizeName($name);
        if (isset($this->builtinNormalized[$normalized])) {
            return $this->builtinNormalized[$normalized];
        }

        return $this->custom[$normalized]['name'] ?? null;
    }

    public function isBuiltin(string $name): bool
    {
        return isset($this->builtinNormalized[self::normalizeName($name)]);
    }

    public function isServerOnly(string $name): bool
    {
        $normalized = self::normalizeName($name);

        return ($this->custom[$normalized]['serverOnly'] ?? false) === true;
    }

    public function allowsWildcardArgs(string $name): bool
    {
        $canonical = $this->builtinNormalized[self::normalizeName($name)] ?? null;
        if ($canonical === null) {
            return false;
        }

        return self::BUILTINS[$canonical]['wildcardArgs'];
    }

    /**
     * @return array{min: int, max: int}|null
     */
    public function getArity(string $name): ?array
    {
        $normalized = self::normalizeName($name);
        if (isset($this->builtinNormalized[$normalized])) {
            $meta = self::BUILTINS[$this->builtinNormalized[$normalized]];

            return ['min' => $meta['min'], 'max' => $meta['max']];
        }

        if (isset($this->custom[$normalized])) {
            $meta = $this->custom[$normalized];

            return ['min' => $meta['min'], 'max' => $meta['max']];
        }

        return null;
    }

    public function validateCall(string $name, int $argCount, bool $allowServerOnly = true): string
    {
        $normalized = self::normalizeName($name);
        $canonical = $this->resolveCanonical($name);

        if ($canonical === null) {
            throw FormulaException::unknownFunction($name);
        }

        if (! $allowServerOnly && $this->isServerOnly($normalized)) {
            throw FormulaException::serverOnly($canonical.'()');
        }

        $arity = $this->getArity($normalized);
        if ($arity === null) {
            throw FormulaException::unknownFunction($name);
        }

        if ($argCount < $arity['min'] || $argCount > $arity['max']) {
            $expected = $arity['min'] === $arity['max']
                ? (string) $arity['min']
                : "{$arity['min']}..{$arity['max']}";

            throw FormulaException::invalidArity($canonical, $expected, $argCount);
        }

        return $canonical;
    }

    /**
     * @param  list<mixed>  $args
     */
    public function invokeCustom(string $name, array $args): mixed
    {
        $normalized = self::normalizeName($name);
        $entry = $this->custom[$normalized] ?? null;
        if ($entry === null) {
            throw FormulaException::unknownFunction($name);
        }

        return ($entry['callable'])(...$args);
    }

    /**
     * Sorted canonical built-in function names for `registry.json` parity checks.
     *
     * @return list<string>
     */
    public static function builtinNames(): array
    {
        $names = array_keys(self::BUILTINS);
        sort($names);

        return $names;
    }

    /**
     * @return list<string>
     */
    public function clientNames(): array
    {
        $names = [];
        foreach ($this->custom as $entry) {
            if (! $entry['serverOnly']) {
                $names[] = $entry['name'];
            }
        }
        sort($names);

        return $names;
    }

    /**
     * @return list<string>
     */
    public function serverOnlyNames(): array
    {
        $names = [];
        foreach ($this->custom as $entry) {
            if ($entry['serverOnly']) {
                $names[] = $entry['name'];
            }
        }
        sort($names);

        return $names;
    }

    /**
     * @return array{name: string, callable: callable, serverOnly: bool, min: int, max: int}
     */
    private static function buildCustomEntry(string $name, callable $callable, bool $serverOnly, int $minArgs, ?int $maxArgs): array
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*\z/', $name) !== 1) {
            throw FormulaException::invalidAst("Invalid custom formula function name [{$name}].");
        }

        return [
            'name' => $name,
            'callable' => $callable,
            'serverOnly' => $serverOnly,
            'min' => max(0, $minArgs),
            'max' => $maxArgs !== null ? max($minArgs, $maxArgs) : FormulaAst::MAX_FUNCTION_ARGS,
        ];
    }
}

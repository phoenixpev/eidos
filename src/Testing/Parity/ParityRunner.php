<?php

declare(strict_types=1);

namespace Eidos\Forms\Testing\Parity;

use Eidos\Forms\Conditions\ConditionEvaluator;
use Eidos\Forms\Engine\Engine;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Engine\LocaleData;
use Eidos\Forms\Engine\Numbers;
use Eidos\Forms\Engine\Values;
use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Exceptions\InvalidConditionException;
use Eidos\Forms\Formulas\FormulaEvaluator;
use Eidos\Forms\Logic\FunctionRegistry;
use Eidos\Forms\Recurrence\RecurrenceSummarizer;
use Eidos\Forms\Units\UnitConverter;
use Eidos\Forms\Units\UnitRegistry;
use RuntimeException;
use stdClass;

/**
 * Executes `fb-parity/1` JSON fixtures and single JSONL payloads against PHP Engine v2 (E10 §8).
 */
final class ParityRunner
{
    public function __construct(
        private readonly ConditionEvaluator $conditionEvaluator = new ConditionEvaluator,
        private readonly FormulaEvaluator $formulaEvaluator = new FormulaEvaluator,
        private readonly FixtureValidator $validator = new FixtureValidator,
        private readonly ?LocaleData $localeData = null,
        private readonly ?FunctionRegistry $functions = null,
    ) {}

    /**
     * Evaluate a single parity payload (shared by ParityRunner and engine-eval CLI/script).
     *
     * @param  array<string, mixed>  $payload
     * @return array{ok: true, value: mixed}|array{ok: false, error: string, message?: string}
     */
    public function evaluatePayload(array $payload): array
    {
        $kind = $payload['kind'] ?? null;
        /** @var array<string, mixed> $state */
        $state = isset($payload['state']) && is_array($payload['state']) ? $payload['state'] : [];
        /** @var array<string, mixed> $env */
        $env = isset($payload['env']) && is_array($payload['env']) ? $payload['env'] : [];

        try {
            if ($kind === 'condition') {
                $ast = $payload['ast'] ?? null;
                if (! is_array($ast)) {
                    return ['ok' => false, 'error' => 'E_PARSE', 'message' => 'Missing condition AST.'];
                }
                /** @var array<string, mixed> $ast */
                $context = EvaluationContext::fromParityEnv($state, $env, $this->functions, $this->localeData);
                $result = $this->conditionEvaluator->evaluateV2($ast, $context);

                return ['ok' => true, 'value' => $result];
            }

            if ($kind === 'formula') {
                $expression = $payload['expression'] ?? null;
                if (! is_string($expression)) {
                    return ['ok' => false, 'error' => 'E_PARSE', 'message' => 'Missing formula expression.'];
                }
                $context = EvaluationContext::fromParityEnv($state, $env, $this->functions, $this->localeData);
                $result = $this->formulaEvaluator->evaluateV2($expression, $context);

                return ['ok' => true, 'value' => $result];
            }

            if ($kind === 'normalize') {
                return ['ok' => true, 'value' => Values::normalize($payload['input'] ?? null)];
            }

            if ($kind === 'canonical_number') {
                $input = $payload['input'] ?? null;
                if (! is_int($input) && ! is_float($input)) {
                    return ['ok' => false, 'error' => 'E_PARSE', 'message' => 'Numeric input required.'];
                }

                return ['ok' => true, 'value' => Numbers::toCanonicalString($input)];
            }

            if ($kind === 'unit_convert') {
                $value = $payload['value'] ?? null;
                $from = $payload['from'] ?? null;
                $to = $payload['to'] ?? null;
                $dimension = isset($payload['dimension']) && is_string($payload['dimension']) ? $payload['dimension'] : null;
                if ((! is_int($value) && ! is_float($value)) || ! is_string($from) || ! is_string($to)) {
                    return ['ok' => false, 'error' => 'E_PARSE', 'message' => 'unit_convert requires numeric value and string from/to units (case-sensitive).'];
                }

                $registry = UnitRegistry::default();
                $converted = UnitConverter::convert((float) $value, $from, $to, $dimension, $registry);
                $precision = isset($payload['precision']) && is_int($payload['precision']) ? $payload['precision'] : null;

                return [
                    'ok' => true,
                    'value' => $precision !== null ? UnitConverter::roundHalfUp($converted, $precision) : $converted,
                ];
            }

            if ($kind === 'recurrence_summary') {
                $rrule = $payload['rrule'] ?? null;
                if (! is_string($rrule) || $rrule === '') {
                    return ['ok' => false, 'error' => 'E_PARSE', 'message' => 'recurrence_summary requires non-empty rrule string.'];
                }

                $allDay = ($payload['allDay'] ?? false) === true;
                $tzid = isset($payload['tzid']) && is_string($payload['tzid']) && $payload['tzid'] !== '' ? $payload['tzid'] : null;
                $exdatesCount = isset($payload['exdatesCount']) && is_int($payload['exdatesCount']) ? max(0, $payload['exdatesCount']) : 0;

                return [
                    'ok' => true,
                    'value' => (new RecurrenceSummarizer)->summarize($rrule, $allDay, $tzid, $exdatesCount),
                ];
            }

            return ['ok' => false, 'error' => 'E_PARSE', 'message' => 'Unsupported parity case kind.'];
        } catch (FormulaException $e) {
            return [
                'ok' => false,
                'error' => $e->parityErrorCode ?? 'E_PARSE',
                'message' => $e->getMessage(),
            ];
        } catch (InvalidConditionException $e) {
            return [
                'ok' => false,
                'error' => $e->parityErrorCode ?? 'E_PARSE',
                'message' => $e->getMessage(),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'error' => 'E_INTERNAL',
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Load all matching `fb-parity/1` fixture files and return a flat list of normalized cases.
     *
     * @return list<array{file: string, suite: string, case: array<string, mixed>, env: array<string, mixed>}>
     */
    public function loadFixtures(string $globPattern): array
    {
        $files = self::globRecursive($globPattern);
        sort($files);

        $seenIds = [];
        $loaded = [];

        foreach ($files as $file) {
            $raw = file_get_contents($file);
            if ($raw === false) {
                throw new RuntimeException("Unable to read parity fixture [{$file}].");
            }

            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                throw new RuntimeException("Parity fixture [{$file}] must decode to a JSON object.");
            }
            $decodedRaw = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
            $rawCases = ($decodedRaw instanceof stdClass && isset($decodedRaw->cases) && is_array($decodedRaw->cases))
                ? $decodedRaw->cases
                : [];

            $this->validator->assertValid($decoded, $seenIds, $file);

            $suite = (string) ($decoded['suite'] ?? basename($file, '.json'));
            /** @var array<string, mixed> $defaults */
            $defaults = isset($decoded['defaults']) && is_array($decoded['defaults']) ? $decoded['defaults'] : [];
            /** @var list<array<string, mixed>> $cases */
            $cases = $decoded['cases'] ?? [];

            foreach ($cases as $index => $case) {
                $since = $case['since'] ?? null;
                $until = $case['until'] ?? null;
                if (is_int($since) && $since > Engine::VERSION) {
                    continue;
                }
                if (is_int($until) && $until < Engine::VERSION) {
                    continue;
                }

                $rawCase = $rawCases[$index] ?? null;
                if ($rawCase instanceof stdClass) {
                    if (property_exists($rawCase, 'state') && $rawCase->state instanceof stdClass) {
                        $case['state'] = get_object_vars($rawCase->state);
                    }
                    if (property_exists($rawCase, 'input')) {
                        $case['input'] = $rawCase->input;
                    }
                    if (property_exists($rawCase, 'expect')) {
                        $case['expect'] = $rawCase->expect;
                    }
                    if (
                        isset($case['ast']) && is_array($case['ast'])
                        && property_exists($rawCase, 'ast') && $rawCase->ast instanceof stdClass
                    ) {
                        /** @var array<string, mixed> $astArray */
                        $astArray = $case['ast'];
                        $case['ast'] = self::preserveAstOperandValues($astArray, $rawCase->ast);
                    }
                }

                $caseEnv = isset($case['env']) && is_array($case['env']) ? $case['env'] : [];
                $mergedEnv = array_merge($defaults, $caseEnv);

                $loaded[] = [
                    'file' => $file,
                    'suite' => $suite,
                    'case' => $case,
                    'env' => $mergedEnv,
                ];
            }
        }

        return $loaded;
    }

    /**
     * Run a single loaded case and return null on pass or a descriptive failure string on mismatch.
     *
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>  $env
     */
    public function runCase(array $case, array $env): ?string
    {
        $id = (string) ($case['id'] ?? '<unknown>');
        $kind = (string) ($case['kind'] ?? '');

        if (isset($case['skip']) && is_array($case['skip']) && isset($case['skip']['php'])) {
            return null;
        }

        $payload = [
            'kind' => $kind,
            'state' => $case['state'] ?? [],
            'env' => $env,
        ];
        if (array_key_exists('ast', $case)) {
            $payload['ast'] = $case['ast'];
        }
        if (array_key_exists('expression', $case)) {
            $payload['expression'] = $case['expression'];
        }
        if (array_key_exists('input', $case)) {
            $payload['input'] = $case['input'];
        }
        foreach (['value', 'from', 'to', 'dimension', 'precision', 'rrule', 'allDay', 'tzid', 'exdatesCount'] as $extraKey) {
            if (array_key_exists($extraKey, $case)) {
                $payload[$extraKey] = $case[$extraKey];
            }
        }

        $outcome = $this->evaluatePayload($payload);
        $isTzTagged = isset($case['tags']) && is_array($case['tags']) && in_array('tzdata', $case['tags'], true);
        $tzSuffix = $isTzTagged ? ' (possible tzdata skew)' : '';

        if ($kind === 'formula' && array_key_exists('expectError', $case)) {
            $expectedError = (string) $case['expectError'];
            if ($outcome['ok']) {
                return "[{$id}] expected error [{$expectedError}], got value ".json_encode($outcome['value']).$tzSuffix;
            }
            if ($outcome['error'] !== $expectedError) {
                return "[{$id}] expected error [{$expectedError}], got [{$outcome['error']}]".($outcome['message'] ?? '').$tzSuffix;
            }

            return null;
        }

        if (! $outcome['ok']) {
            return "[{$id}] unexpected error [{$outcome['error']}]: ".($outcome['message'] ?? '').$tzSuffix;
        }

        $expected = $case['expect'] ?? null;
        if ($kind === 'unit_convert' && (is_int($expected) || is_float($expected)) && (is_int($outcome['value']) || is_float($outcome['value']))) {
            $tolerance = isset($case['tolerance']) && (is_int($case['tolerance']) || is_float($case['tolerance']))
                ? (float) $case['tolerance']
                : 1e-9;
            if (abs((float) $outcome['value'] - (float) $expected) <= $tolerance) {
                return null;
            }
        }

        if (! Values::strictEqual($outcome['value'], $expected)) {
            return sprintf(
                '[%s] expected %s, got %s%s',
                $id,
                json_encode($expected, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                json_encode($outcome['value'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $tzSuffix,
            );
        }

        if ($kind === 'formula' && isset($case['expectCanonical']) && is_string($case['expectCanonical'])) {
            $val = $outcome['value'];
            if (! is_int($val) && ! is_float($val)) {
                return "[{$id}] expectCanonical requires numeric result.";
            }
            $canonical = Numbers::toCanonicalString($val);
            if ($canonical !== $case['expectCanonical']) {
                return "[{$id}] expected canonical [{$case['expectCanonical']}], got [{$canonical}].";
            }
        }

        return null;
    }

    /**
     * Execute all fixtures matching `$globPattern` and return a summary report.
     *
     * @return array{total: int, passed: int, failed: int, failures: list<string>}
     */
    public function run(string $globPattern): array
    {
        $entries = $this->loadFixtures($globPattern);
        $failures = [];
        $passed = 0;

        foreach ($entries as $entry) {
            $failure = $this->runCase($entry['case'], $entry['env']);
            if ($failure !== null) {
                $failures[] = "{$entry['suite']} › {$failure}";
            } else {
                $passed++;
            }
        }

        return [
            'total' => count($entries),
            'passed' => $passed,
            'failed' => count($failures),
            'failures' => $failures,
        ];
    }

    /**
     * Expand `**` recursive globs cleanly on Windows & POSIX.
     *
     * @return list<string>
     */
    private static function globRecursive(string $pattern): array
    {
        $normalized = str_replace('\\', '/', $pattern);
        if (! str_contains($normalized, '**')) {
            $matched = glob($normalized);

            return is_array($matched) ? $matched : [];
        }

        [$prefix, $suffix] = explode('**', $normalized, 2);
        $baseDir = rtrim($prefix, '/');
        if ($baseDir === '' || ! is_dir($baseDir)) {
            return [];
        }

        $suffixPattern = ltrim($suffix, '/');
        $regex = '#^'.str_replace(['\*', '\?'], ['[^/]*', '.'], preg_quote($suffixPattern, '#')).'\z#';

        $results = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($baseDir, \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $fileInfo */
        foreach ($iterator as $fileInfo) {
            if (! $fileInfo->isFile()) {
                continue;
            }
            $filePath = str_replace('\\', '/', $fileInfo->getPathname());
            $relative = ltrim(substr($filePath, strlen($baseDir)), '/');
            if ($suffixPattern === '' || preg_match($regex, $relative) === 1 || preg_match($regex, basename($filePath)) === 1) {
                $results[] = $filePath;
            }
        }

        return $results;
    }

    /**
     * Preserve JSON object-vs-list distinction (`stdClass` vs list array) for condition
     * AST operand `value` fields while keeping AST structure keys as PHP arrays.
     *
     * @param  array<string, mixed>  $ast
     * @return array<string, mixed>
     */
    public static function preserveAstOperandValues(array $ast, stdClass $rawAst): array
    {
        if (array_key_exists('value', $ast) && property_exists($rawAst, 'value')) {
            $ast['value'] = $rawAst->value;
        }

        if (isset($ast['rules']) && is_array($ast['rules']) && isset($rawAst->rules) && is_array($rawAst->rules)) {
            $mergedRules = [];
            foreach ($ast['rules'] as $idx => $rule) {
                $rawRule = $rawAst->rules[$idx] ?? null;
                if (is_array($rule) && $rawRule instanceof stdClass) {
                    /** @var array<string, mixed> $rule */
                    $mergedRules[$idx] = self::preserveAstOperandValues($rule, $rawRule);
                } else {
                    $mergedRules[$idx] = $rule;
                }
            }
            $ast['rules'] = $mergedRules;
        }

        if (isset($ast['rule']) && is_array($ast['rule']) && isset($rawAst->rule) && $rawAst->rule instanceof stdClass) {
            /** @var array<string, mixed> $rule */
            $rule = $ast['rule'];
            $ast['rule'] = self::preserveAstOperandValues($rule, $rawAst->rule);
        }

        if (isset($ast['where']) && is_array($ast['where']) && isset($rawAst->where) && $rawAst->where instanceof stdClass) {
            /** @var array<string, mixed> $where */
            $where = $ast['where'];
            $ast['where'] = self::preserveAstOperandValues($where, $rawAst->where);
        }

        return $ast;
    }
}

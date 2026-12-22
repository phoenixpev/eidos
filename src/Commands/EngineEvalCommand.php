<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Testing\Parity\ParityRunner;
use Illuminate\Console\Command;
use stdClass;

/**
 * Hidden dev/CI JSONL evaluator for cross-engine fuzzing (E10 §8).
 * Strictly refuses to run in production even if `engine_eval_command` is enabled.
 */
final class EngineEvalCommand extends Command
{
    protected $hidden = true;

    protected $signature = 'form-builder:engine-eval';

    protected $description = 'Evaluate parity JSONL payloads over stdin/stdout (non-production only)';

    public function handle(ParityRunner $runner): int
    {
        $env = strtolower(trim((string) ($_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
        if ($env === 'production' || $this->laravel->isProduction() || $this->laravel->environment('production')) {
            fwrite(STDERR, "form-builder:engine-eval refuses to run in production.\n");

            return self::FAILURE;
        }

        $prevPrecision = ini_get('serialize_precision');
        if ($prevPrecision !== '-1') {
            ini_set('serialize_precision', '-1');
        }

        try {
            while (($line = fgets(STDIN)) !== false) {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    continue;
                }

                $decoded = json_decode($trimmed, true);
                $decodedRaw = json_decode($trimmed, false);
                if (! is_array($decoded)) {
                    $response = ['ok' => false, 'error' => 'E_PARSE', 'message' => 'Invalid JSONL line.'];
                } else {
                    if ($decodedRaw instanceof stdClass) {
                        if (property_exists($decodedRaw, 'state') && $decodedRaw->state instanceof stdClass) {
                            $decoded['state'] = get_object_vars($decodedRaw->state);
                        }
                        if (property_exists($decodedRaw, 'input')) {
                            $decoded['input'] = $decodedRaw->input;
                        }
                        if (
                            isset($decoded['ast']) && is_array($decoded['ast'])
                            && property_exists($decodedRaw, 'ast') && $decodedRaw->ast instanceof stdClass
                        ) {
                            /** @var array<string, mixed> $astArray */
                            $astArray = $decoded['ast'];
                            $decoded['ast'] = $this->preserveAstOperandValues($astArray, $decodedRaw->ast);
                        }
                    }

                    /** @var array<string, mixed> $decoded */
                    $response = $runner->evaluatePayload($decoded);
                }

                fwrite(STDOUT, json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
            }
        } finally {
            if ($prevPrecision !== false && $prevPrecision !== '-1') {
                ini_set('serialize_precision', $prevPrecision);
            }
        }

        return self::SUCCESS;
    }

    /**
     * Preserve JSON object-vs-list distinction (`stdClass` vs list array) for condition
     * AST operand `value` fields while keeping AST structure keys as PHP arrays.
     *
     * @param  array<string, mixed>  $ast
     * @return array<string, mixed>
     */
    private function preserveAstOperandValues(array $ast, stdClass $rawAst): array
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
                    $mergedRules[$idx] = $this->preserveAstOperandValues($rule, $rawRule);
                } else {
                    $mergedRules[$idx] = $rule;
                }
            }
            $ast['rules'] = $mergedRules;
        }

        if (isset($ast['rule']) && is_array($ast['rule']) && isset($rawAst->rule) && $rawAst->rule instanceof stdClass) {
            /** @var array<string, mixed> $rule */
            $rule = $ast['rule'];
            $ast['rule'] = $this->preserveAstOperandValues($rule, $rawAst->rule);
        }

        if (isset($ast['where']) && is_array($ast['where']) && isset($rawAst->where) && $rawAst->where instanceof stdClass) {
            /** @var array<string, mixed> $where */
            $where = $ast['where'];
            $ast['where'] = $this->preserveAstOperandValues($where, $rawAst->where);
        }

        return $ast;
    }
}

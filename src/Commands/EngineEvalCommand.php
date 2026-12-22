<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Testing\Parity\ParityRunner;
use Illuminate\Console\Command;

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
                if (! is_array($decoded)) {
                    $response = ['ok' => false, 'error' => 'E_PARSE', 'message' => 'Invalid JSONL line.'];
                } else {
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
}

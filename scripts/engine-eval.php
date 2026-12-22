<?php

declare(strict_types=1);

use Eidos\Forms\Testing\Parity\ParityRunner;

$appEnv = strtolower(trim((string) ($_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
if ($appEnv === 'production') {
    fwrite(STDERR, "scripts/engine-eval.php refuses to run when APP_ENV=production.\n");
    exit(1);
}

$autoloadPath = dirname(__DIR__).'/vendor/autoload.php';
if (! is_file($autoloadPath)) {
    fwrite(STDERR, "Composer autoloader not found at [{$autoloadPath}].\n");
    exit(1);
}

require $autoloadPath;

$prevPrecision = ini_get('serialize_precision');
if ($prevPrecision !== '-1') {
    ini_set('serialize_precision', '-1');
}

$runner = new ParityRunner;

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
                    $decoded['ast'] = ParityRunner::preserveAstOperandValues($astArray, $decodedRaw->ast);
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

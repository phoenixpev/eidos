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

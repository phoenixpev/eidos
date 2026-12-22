<?php

declare(strict_types=1);

use Eidos\Forms\Testing\Parity\EngineRegistryExporter;

$autoloadPath = dirname(__DIR__).'/vendor/autoload.php';
if (! is_file($autoloadPath)) {
    fwrite(STDERR, "Composer autoloader not found at [{$autoloadPath}].\n");
    exit(1);
}

require $autoloadPath;

$write = false;
$check = false;
$path = dirname(__DIR__).'/tests/parity/registry.json';

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--write') {
        $write = true;
    } elseif ($arg === '--check') {
        $check = true;
    } elseif (str_starts_with($arg, '--path=')) {
        $candidate = trim(substr($arg, 7));
        if ($candidate !== '') {
            $path = $candidate;
        }
    } else {
        fwrite(STDERR, "Unknown option [{$arg}]. Usage: php scripts/engine-registry.php [--write|--check] [--path=...]\n");
        exit(2);
    }
}

$exporter = new EngineRegistryExporter;

if ($write) {
    $dir = dirname($path);
    if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
        fwrite(STDERR, "Unable to create directory [{$dir}].\n");
        exit(1);
    }

    if (file_put_contents($path, $exporter->toJson()) === false) {
        fwrite(STDERR, "Unable to write registry file [{$path}].\n");
        exit(1);
    }

    fwrite(STDOUT, "Wrote engine registry to [{$path}].\n");
    exit(0);
}

if ($check) {
    $diff = $exporter->check($path);
    if ($diff !== null) {
        fwrite(STDERR, $diff."\n");
        exit(1);
    }

    fwrite(STDOUT, "Engine registry at [{$path}] is up to date.\n");
    exit(0);
}

fwrite(STDOUT, $exporter->toJson());

<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Engine\Engine;
use Eidos\Forms\Testing\Parity\EngineRegistryExporter;
use Illuminate\Console\Command;

/**
 * Generates or verifies `tests/parity/registry.json` (E10 §8).
 */
final class EngineRegistryCommand extends Command
{
    protected $hidden = true;

    protected $signature = 'form-builder:engine-registry
        {--write : Write the generated registry JSON to disk}
        {--check : Verify the committed registry JSON matches the PHP engine}
        {--path= : Target registry JSON path (defaults to tests/parity/registry.json)}';

    protected $description = 'Export or check the Engine v2 operator, function, and error-code registry';

    public function handle(EngineRegistryExporter $exporter): int
    {
        $rawPath = $this->option('path');
        $path = is_string($rawPath) && trim($rawPath) !== ''
            ? trim($rawPath)
            : Engine::packageRoot().'/tests/parity/registry.json';

        if ((bool) $this->option('write')) {
            $dir = dirname($path);
            if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
                $this->error("Unable to create directory [{$dir}].");

                return self::FAILURE;
            }

            if (file_put_contents($path, $exporter->toJson()) === false) {
                $this->error("Unable to write registry file [{$path}].");

                return self::FAILURE;
            }

            $this->info("Wrote engine registry to [{$path}].");

            return self::SUCCESS;
        }

        if ((bool) $this->option('check')) {
            $diff = $exporter->check($path);
            if ($diff !== null) {
                $this->error($diff);

                return self::FAILURE;
            }

            $this->info("Engine registry at [{$path}] is up to date.");

            return self::SUCCESS;
        }

        $this->line(rtrim($exporter->toJson(), "\n"));

        return self::SUCCESS;
    }
}

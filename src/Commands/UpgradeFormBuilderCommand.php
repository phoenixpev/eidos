<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Rector\Set\FormBuilderLevelSetList;
use Eidos\Forms\Rector\UpgradeManifest;
use Eidos\Forms\Support\PhpLiteral;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Symfony\Component\Process\Process;

final class UpgradeFormBuilderCommand extends Command
{
    protected $signature = 'form-builder:upgrade
        {--to=2.0 : Target major version (e.g. 2.0 or 3.0)}
        {--dry-run : Preview Rector changes without writing files}
        {--path=* : Path(s) to upgrade (defaults to app, tests, config)}';

    protected $description = 'Run Rector upgrade sets for Eidos Forms major-version migrations';

    public function handle(): int
    {
        $to = is_string($this->option('to')) ? trim($this->option('to')) : '2.0';
        $dryRun = (bool) $this->option('dry-run');

        $setPath = match ($to) {
            '2.0' => FormBuilderLevelSetList::UP_TO_V2_0,
            '3.0' => FormBuilderLevelSetList::UP_TO_V3_0,
            default => null,
        };

        if ($setPath === null) {
            $this->error("Unsupported --to version [{$to}]. Expected 2.0 or 3.0.");

            return 3;
        }

        $rectorBinary = $this->laravel->basePath('vendor/bin/rector');
        if (! is_file($rectorBinary)) {
            $this->error('Rector is not installed. Run: composer require --dev rector/rector');

            return 3;
        }

        $rawPaths = $this->option('path');
        $paths = is_array($rawPaths)
            ? array_values(array_filter(array_map(static fn (mixed $p): string => is_string($p) ? trim($p) : '', $rawPaths), static fn (string $p): bool => $p !== ''))
            : [];

        if ($paths === []) {
            foreach (['app', 'tests', 'config'] as $defaultDir) {
                $candidate = $this->laravel->basePath($defaultDir);
                if (is_dir($candidate)) {
                    $paths[] = $candidate;
                }
            }
        }

        if ($paths === []) {
            $this->warn('No paths found to upgrade.');

            return self::SUCCESS;
        }

        $tmpConfig = tempnam(sys_get_temp_dir(), 'fb_rector_');
        if ($tmpConfig === false) {
            $this->error('Failed to allocate temporary Rector configuration file.');

            return 3;
        }

        $tmpConfigPhp = $tmpConfig.'.php';
        $setLiteral = PhpLiteral::string($setPath);
        $pathsLiteral = PhpLiteral::value($paths);
        $configBody = <<<PHP
<?php

declare(strict_types=1);

use Rector\\Config\\RectorConfig;

return RectorConfig::configure()
    ->withPaths({$pathsLiteral})
    ->withSets([{$setLiteral}]);

PHP;

        try {
            file_put_contents($tmpConfigPhp, $configBody, LOCK_EX);

            $command = [$rectorBinary, 'process', ...$paths, '--config='.$tmpConfigPhp];
            if ($dryRun) {
                $command[] = '--dry-run';
            }

            $process = new Process($command, $this->laravel->basePath(), timeout: 600);
            $process->run(function (string $type, string $buffer): void {
                unset($type);
                $this->output->write($buffer);
            });

            $exitCode = $process->getExitCode() ?? 1;
        } finally {
            @unlink($tmpConfigPhp);
            @unlink($tmpConfig);
        }

        try {
            $manifest = UpgradeManifest::load($to);
            if ($manifest['manual'] !== []) {
                $this->newLine();
                $this->info('Manual upgrade checklist:');
                foreach ($manifest['manual'] as $item) {
                    $this->line("  - [ ] {$item['change']} — {$item['reason']}");
                }
            }
        } catch (InvalidArgumentException $exception) {
            $this->warn($exception->getMessage());
        }

        return $exitCode;
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Headless\HeadlessFormRegistry;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

final class CacheFormsCommand extends Command
{
    protected $signature = 'form-builder:cache
        {--clear : Remove the cached headless form discovery manifest}';

    protected $description = 'Cache discovered headless-enabled Eidos form definitions for production';

    public function handle(HeadlessFormRegistry $headlessRegistry, ConfigRepository $config): int
    {
        $configuredPath = $config->get('form-builder.headless.cache_path');
        $cachePath = is_string($configuredPath) && trim($configuredPath) !== ''
            ? trim($configuredPath)
            : $this->laravel->bootstrapPath('cache/form-builder.php');

        if ($this->option('clear') === true) {
            if (is_file($cachePath) && ! @unlink($cachePath)) {
                $this->error("Failed to remove form builder cache file [{$cachePath}].");

                return self::FAILURE;
            }

            $this->info('Cleared form builder headless discovery cache.');

            return self::SUCCESS;
        }

        $map = $headlessRegistry->exportMap();
        ksort($map);

        $dir = dirname($cachePath);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            $this->error("Unable to create cache directory [{$dir}].");

            return self::FAILURE;
        }

        $contents = "<?php\n\ndeclare(strict_types=1);\n\nreturn ".var_export($map, true).";\n";
        $tempPath = $cachePath.'.'.bin2hex(random_bytes(6)).'.tmp';

        if (file_put_contents($tempPath, $contents, LOCK_EX) === false) {
            $this->error("Failed to write temporary cache file [{$tempPath}].");

            return self::FAILURE;
        }

        if (! @rename($tempPath, $cachePath)) {
            @unlink($tempPath);
            $this->error("Failed to replace cache file [{$cachePath}].");

            return self::FAILURE;
        }

        $this->info(sprintf('Cached %d headless form(s) to [%s].', count($map), $cachePath));

        return self::SUCCESS;
    }
}

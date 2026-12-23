<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Privacy\PrivacyManager;
use Illuminate\Console\Command;

final class PrivacyMapCommand extends Command
{
    protected $signature = 'form-builder:privacy:map
        {--format=md : Output format (md or json)}
        {--output= : Optional file path to write the rendered privacy map}';

    protected $description = 'Render a records-of-processing privacy data map for registered Eidos forms';

    public function handle(PrivacyManager $privacy): int
    {
        $rawFormat = $this->option('format');
        $format = is_string($rawFormat) ? strtolower(trim($rawFormat)) : 'md';

        if (! in_array($format, ['md', 'json'], true)) {
            $this->error("Unsupported format [{$format}]. Expected 'md' or 'json'.");

            return self::FAILURE;
        }

        $map = $privacy->map();
        $rendered = $format === 'json'
            ? json_encode($map->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n"
            : $map->toMarkdown();

        $rawOutput = $this->option('output');
        if (is_string($rawOutput) && trim($rawOutput) !== '') {
            $outputPath = trim($rawOutput);
            $dir = dirname($outputPath);
            if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
                $this->error("Unable to create output directory [{$dir}].");

                return self::FAILURE;
            }

            if (file_put_contents($outputPath, $rendered) === false) {
                $this->error("Unable to write privacy map to [{$outputPath}].");

                return self::FAILURE;
            }

            $this->info("Privacy map written to [{$outputPath}].");

            return self::SUCCESS;
        }

        $this->output->write($rendered);

        return self::SUCCESS;
    }
}

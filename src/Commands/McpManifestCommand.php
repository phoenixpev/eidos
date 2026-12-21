<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Mcp\McpFormServer;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Throwable;

final class McpManifestCommand extends Command
{
    protected $signature = 'form-builder:mcp-manifest
        {--output= : Destination file path; defaults to stdout}
        {--compact : Emit compact single-line JSON instead of pretty-printed JSON}';

    protected $description = 'Export the static Eidos MCP server tool manifest as JSON';

    public function handle(
        McpFormServer $server,
        Filesystem $files,
    ): int {
        $prettyPrint = ! (bool) $this->option('compact');
        $outputOption = $this->option('output');
        $output = is_string($outputOption) && trim($outputOption) !== '' ? trim($outputOption) : null;

        if ($output !== null && preg_match('/[\x00-\x1F\x7F]/', $output) === 1) {
            $this->error('Output path contains invalid control characters.');

            return self::FAILURE;
        }

        try {
            $manifest = $server->manifest();
            $flags = JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
            if ($prettyPrint) {
                $flags |= JSON_PRETTY_PRINT;
            }

            $json = json_encode($manifest, $flags);
        } catch (Throwable $exception) {
            $this->error("Failed to generate MCP manifest: {$exception->getMessage()}");

            return self::FAILURE;
        }

        if ($output === null) {
            $this->line($json);

            return self::SUCCESS;
        }

        return $this->writeFile($files, $output, $json."\n");
    }

    private function writeFile(Filesystem $files, string $path, string $content): int
    {
        if ($this->containsSymlink($path)) {
            $this->error("Unsafe output path [{$path}]: destination must not be or traverse a symbolic link.");

            return self::FAILURE;
        }

        try {
            $directory = dirname($path);
            if ($directory !== '' && $directory !== '.' && ! $files->isDirectory($directory) && ! $files->makeDirectory($directory, 0755, true, true)) {
                $this->error("Failed to create output directory [{$directory}].");

                return self::FAILURE;
            }

            if ($files->put($path, $content) === false) {
                $this->error("Failed to write output file [{$path}].");

                return self::FAILURE;
            }
        } catch (Throwable $exception) {
            $this->error("Failed to write output file [{$path}]: {$exception->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Exported MCP manifest to [{$path}].");

        return self::SUCCESS;
    }

    private function containsSymlink(string $path): bool
    {
        $normalized = rtrim($path, '/\\');
        if ($normalized === '') {
            return false;
        }

        if (is_link($normalized)) {
            return true;
        }

        $candidate = dirname($normalized);
        while ($candidate !== '' && $candidate !== '.') {
            if (is_link($candidate)) {
                return true;
            }

            $parent = dirname($candidate);
            if ($parent === $candidate) {
                break;
            }

            $candidate = $parent;
        }

        return false;
    }
}

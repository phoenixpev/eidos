<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Snapshot;

use InvalidArgumentException;
use RuntimeException;

final class SnapshotRepository
{
    private const SEGMENT_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/';

    public function __construct(
        private readonly string $basePath,
    ) {}

    public function basePath(): string
    {
        return rtrim($this->basePath, '/\\');
    }

    public function pathFor(string $formKey, string $variant = 'default'): string
    {
        $this->assertSafeSegment($formKey, 'formKey');
        $this->assertSafeSegment($variant, 'variant');

        $filename = $variant === 'default'
            ? "{$formKey}.json"
            : "{$formKey}.{$variant}.json";

        return $this->basePath().DIRECTORY_SEPARATOR.$filename;
    }

    public function exists(string $formKey, string $variant = 'default'): bool
    {
        return is_file($this->pathFor($formKey, $variant));
    }

    public function read(string $formKey, string $variant = 'default'): ?SchemaSnapshot
    {
        $path = $this->pathFor($formKey, $variant);
        if (! is_file($path)) {
            return null;
        }

        return SchemaSnapshot::fromFile($path);
    }

    public function write(SchemaSnapshot $snapshot): string
    {
        $path = $this->pathFor($snapshot->formKey, $snapshot->variant);
        $this->writeRaw($path, $snapshot->toCanonicalJson());

        return $path;
    }

    public function writeRaw(string $path, string $contents): void
    {
        $this->assertNotSymlinkPath($path);

        $directory = dirname($path);
        if ($directory !== '' && ! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException("Failed to create snapshot directory [{$directory}].");
        }

        $tmpPath = tempnam($directory, '.fb_snap_');
        if ($tmpPath === false) {
            throw new RuntimeException("Failed to create temporary snapshot file in [{$directory}].");
        }

        try {
            $written = file_put_contents($tmpPath, $contents, LOCK_EX);
            if ($written === false) {
                throw new RuntimeException("Failed to write temporary snapshot file [{$tmpPath}].");
            }

            @chmod($tmpPath, 0644);
            clearstatcache(true, $path);
            if (is_link($path)) {
                throw new RuntimeException("Refusing to write snapshot to symlink path [{$path}].");
            }

            if (! rename($tmpPath, $path)) {
                throw new RuntimeException("Failed to finalize snapshot file [{$path}].");
            }

            $tmpPath = null;
        } finally {
            if ($tmpPath !== null && file_exists($tmpPath)) {
                @unlink($tmpPath);
            }
        }
    }

    /**
     * List all snapshot files currently stored in basePath as `array<string, array{formKey: string, variant: string, path: string}>`.
     *
     * @return list<array{formKey: string, variant: string, path: string}>
     */
    public function listAll(): array
    {
        $dir = $this->basePath();
        if (! is_dir($dir)) {
            return [];
        }

        $entries = scandir($dir);
        if ($entries === false) {
            return [];
        }

        $results = [];
        foreach ($entries as $entry) {
            if (! str_ends_with($entry, '.json')) {
                continue;
            }

            $fullPath = $dir.DIRECTORY_SEPARATOR.$entry;
            if (! is_file($fullPath)) {
                continue;
            }

            $stem = substr($entry, 0, -5);
            if (str_contains($stem, '.')) {
                $parts = explode('.', $stem, 2);
                $formKey = $parts[0];
                $variant = $parts[1];
            } else {
                $formKey = $stem;
                $variant = 'default';
            }

            $results[] = [
                'formKey' => $formKey,
                'variant' => $variant,
                'path' => $fullPath,
            ];
        }

        usort($results, static function (array $a, array $b): int {
            return strcmp($a['formKey'], $b['formKey']) ?: strcmp($a['variant'], $b['variant']);
        });

        return $results;
    }

    private function assertSafeSegment(string $value, string $label): void
    {
        if (str_contains($value, '..') || preg_match(self::SEGMENT_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException("Invalid snapshot {$label} [{$value}].");
        }
    }

    private function assertNotSymlinkPath(string $path): void
    {
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new RuntimeException("Refusing to write snapshot to symlink path [{$path}].");
        }

        $current = dirname($path);
        while ($current !== '' && $current !== '.' && $current !== dirname($current)) {
            clearstatcache(true, $current);
            if (is_link($current)) {
                throw new RuntimeException("Refusing to write snapshot inside symlink directory [{$current}].");
            }
            $current = dirname($current);
        }
    }
}

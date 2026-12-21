<?php

declare(strict_types=1);

namespace Eidos\Forms\Testing;

use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use RuntimeException;
use stdClass;

final class SchemaSnapshotAssertion
{
    /** @var array<string, string> */
    private const array VOLATILE_KEYS = [
        'contextToken' => '<contextToken>',
        'schemaToken' => '<schemaToken>',
        'issuedAt' => '<issuedAt>',
        'expiresAt' => '<expiresAt>',
        'createdAt' => '<timestamp>',
        'updatedAt' => '<timestamp>',
        'savedAt' => '<timestamp>',
        'created_at' => '<timestamp>',
        'updated_at' => '<timestamp>',
        'timestamp' => '<timestamp>',
    ];

    /**
     * Assert that a serialized schema array matches a canonical JSON snapshot on disk.
     *
     * @param  array<array-key, mixed>  $schema
     */
    public static function assertMatches(array $schema, string $snapshotPath, bool $update = false): void
    {
        if (trim($snapshotPath) === '' || str_contains($snapshotPath, "\0")) {
            throw new InvalidArgumentException('Snapshot path must be a non-empty path without null bytes.');
        }

        $actual = self::format($schema);

        if (self::shouldUpdate($update)) {
            self::writeSnapshot($snapshotPath, $actual);
            Assert::assertFileExists($snapshotPath, "Failed to verify written schema snapshot [{$snapshotPath}].");

            return;
        }

        if (! is_file($snapshotPath)) {
            Assert::fail(
                "Schema snapshot file [{$snapshotPath}] does not exist. Re-run with UPDATE_SNAPSHOTS=1 or \$update = true to create it.",
            );
        }

        $expectedRaw = file_get_contents($snapshotPath);
        if ($expectedRaw === false) {
            Assert::fail("Unable to read schema snapshot file [{$snapshotPath}].");
        }

        $expected = str_replace(["\r\n", "\r"], "\n", $expectedRaw);
        if (! str_ends_with($expected, "\n")) {
            $expected .= "\n";
        }

        Assert::assertSame(
            $expected,
            $actual,
            "Schema snapshot mismatch for [{$snapshotPath}]. Re-run with UPDATE_SNAPSHOTS=1 or \$update = true to update it.",
        );
    }

    /**
     * Normalize and encode a schema array into deterministic pretty-printed JSON.
     *
     * @param  array<array-key, mixed>  $schema
     */
    public static function format(array $schema): string
    {
        $normalized = self::normalize($schema);

        return json_encode(
            $normalized,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        )."\n";
    }

    /**
     * Recursively normalize volatile fields and sort associative keys deterministically.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function normalize(array $data): array
    {
        return self::normalizeArray($data, null);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function normalizeArray(array $data, ?string $parentKey): array
    {
        if (array_is_list($data)) {
            $list = [];
            foreach ($data as $item) {
                $list[] = self::normalizeValue($item, $parentKey);
            }

            return $list;
        }

        $normalized = [];
        foreach ($data as $key => $value) {
            $keyString = is_string($key) ? $key : null;

            if ($keyString !== null && is_scalar($value) && isset(self::VOLATILE_KEYS[$keyString])) {
                $normalized[$key] = self::VOLATILE_KEYS[$keyString];

                continue;
            }

            if ($parentKey === 'honeypot' && $keyString === 'token' && is_scalar($value)) {
                $normalized[$key] = '<token>';

                continue;
            }

            $normalized[$key] = self::normalizeValue($value, $keyString);
        }

        ksort($normalized, SORT_STRING);

        return $normalized;
    }

    private static function normalizeValue(mixed $value, ?string $parentKey): mixed
    {
        if (is_array($value)) {
            return self::normalizeArray($value, $parentKey);
        }

        if ($value instanceof stdClass) {
            $vars = get_object_vars($value);
            if ($vars === []) {
                return new stdClass;
            }

            return (object) self::normalizeArray($vars, $parentKey);
        }

        if (is_string($value)) {
            return self::normalizeString($value);
        }

        return $value;
    }

    private static function normalizeString(string $value): string
    {
        if (
            str_contains($value, '?')
            && (str_starts_with($value, 'http://') || str_starts_with($value, 'https://') || str_starts_with($value, '/'))
        ) {
            return preg_replace(
                '/([?&](?:expires|signature|token|X-Amz-Signature|X-Amz-Date|X-Amz-Credential|X-Amz-Security-Token)=)[^&#]*/i',
                '$1<normalized>',
                $value,
            ) ?? $value;
        }

        return $value;
    }

    private static function shouldUpdate(bool $update): bool
    {
        if ($update) {
            return true;
        }

        $env = getenv('UPDATE_SNAPSHOTS');
        if ($env === false && isset($_ENV['UPDATE_SNAPSHOTS']) && is_string($_ENV['UPDATE_SNAPSHOTS'])) {
            $env = $_ENV['UPDATE_SNAPSHOTS'];
        }
        if ($env === false && isset($_SERVER['UPDATE_SNAPSHOTS']) && is_string($_SERVER['UPDATE_SNAPSHOTS'])) {
            $env = $_SERVER['UPDATE_SNAPSHOTS'];
        }

        return $env === '1';
    }

    private static function writeSnapshot(string $snapshotPath, string $contents): void
    {
        self::assertNotSymlinkPath($snapshotPath);

        if (str_ends_with($snapshotPath, '/') || str_ends_with($snapshotPath, '\\') || is_dir($snapshotPath)) {
            throw new InvalidArgumentException("Snapshot path [{$snapshotPath}] must be a file path, not a directory.");
        }

        $directory = dirname($snapshotPath);
        if ($directory !== '' && ! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException("Failed to create snapshot directory [{$directory}].");
        }

        $tmpPath = tempnam($directory, '.snapshot_');
        if ($tmpPath === false) {
            throw new RuntimeException("Failed to create temporary snapshot file in [{$directory}].");
        }

        try {
            $bytes = file_put_contents($tmpPath, $contents, LOCK_EX);
            if ($bytes === false) {
                throw new RuntimeException("Failed to write temporary snapshot file [{$tmpPath}].");
            }

            @chmod($tmpPath, 0644);
            clearstatcache(true, $snapshotPath);

            if (is_link($snapshotPath)) {
                throw new RuntimeException("Refusing to write snapshot to symlink path [{$snapshotPath}].");
            }

            if (! rename($tmpPath, $snapshotPath)) {
                throw new RuntimeException("Failed to write snapshot file [{$snapshotPath}].");
            }

            $tmpPath = null;
        } finally {
            if ($tmpPath !== null && file_exists($tmpPath)) {
                @unlink($tmpPath);
            }
        }
    }

    private static function assertNotSymlinkPath(string $snapshotPath): void
    {
        clearstatcache(true, $snapshotPath);

        if (is_link($snapshotPath)) {
            throw new RuntimeException("Refusing to write snapshot to symlink path [{$snapshotPath}].");
        }

        $current = dirname($snapshotPath);
        while ($current !== '' && $current !== '.' && $current !== dirname($current)) {
            clearstatcache(true, $current);

            if (is_link($current)) {
                throw new RuntimeException("Refusing to write snapshot inside symlink directory [{$current}].");
            }

            if (file_exists($current)) {
                break;
            }

            $current = dirname($current);
        }
    }
}

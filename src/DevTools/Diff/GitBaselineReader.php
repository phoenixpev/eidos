<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Diff;

use Eidos\Forms\DevTools\Snapshot\SchemaSnapshot;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;

final class GitBaselineReader
{
    private const REF_PATTERN = '/\A[A-Za-z0-9._\/\-\~^]+\z/';

    public function __construct(
        private readonly string $workingDirectory,
        private readonly int $timeoutSeconds = 30,
    ) {}

    public function validateRef(string $ref): void
    {
        if ($ref === '' || str_starts_with($ref, '-') || preg_match(self::REF_PATTERN, $ref) !== 1) {
            throw new InvalidArgumentException("Invalid git ref [{$ref}].");
        }
    }

    /**
     * Read a snapshot at `<ref>:<relativePath>` via Symfony Process array args (zero shell interpolation).
     *
     * Returns null when the ref exists but the snapshot file did not exist at that ref.
     * Throws RuntimeException when git or the ref itself is unavailable.
     */
    public function read(string $ref, string $relativePath): ?SchemaSnapshot
    {
        $this->validateRef($ref);

        $normalizedPath = str_replace('\\', '/', ltrim($relativePath, '/\\'));
        if ($normalizedPath === '' || str_contains($normalizedPath, '..') || str_contains($normalizedPath, "\0")) {
            throw new InvalidArgumentException("Invalid relative snapshot path [{$relativePath}].");
        }

        // First verify the ref exists so shallow clones produce an actionable error.
        $verifyRef = new Process(
            ['git', 'rev-parse', '--verify', '--quiet', $ref.'^{commit}'],
            $this->workingDirectory,
            timeout: $this->timeoutSeconds,
        );
        $verifyRef->run();

        if (! $verifyRef->isSuccessful()) {
            throw new RuntimeException("Git ref [{$ref}] not found; fetch with --depth=0 or fetch the ref explicitly.");
        }

        $show = new Process(
            ['git', 'show', $ref.':'.$normalizedPath],
            $this->workingDirectory,
            timeout: $this->timeoutSeconds,
        );
        $show->run();

        if (! $show->isSuccessful()) {
            $stderr = strtolower($show->getErrorOutput());
            if (
                str_contains($stderr, 'does not exist in')
                || str_contains($stderr, 'exists on disk, but not in')
                || str_contains($stderr, 'path')
            ) {
                return null;
            }

            throw new RuntimeException("Failed to read git baseline [{$ref}:{$normalizedPath}]: ".trim($show->getErrorOutput()));
        }

        return SchemaSnapshot::fromJson($show->getOutput(), "git:{$ref}:{$normalizedPath}");
    }
}

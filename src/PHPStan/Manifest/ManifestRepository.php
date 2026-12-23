<?php

declare(strict_types=1);

namespace Eidos\Forms\PHPStan\Manifest;

use JsonException;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use ReflectionClass;

final class ManifestRepository
{
    private bool $loaded = false;

    /** @var array<string, array<string, mixed>> */
    private array $forms = [];

    /** @var array<string, array<string, mixed>> */
    private array $subSchemas = [];

    public function __construct(
        private readonly ?string $manifestPath = null,
    ) {}

    public function manifestPath(): ?string
    {
        return $this->manifestPath;
    }

    public function isConfigured(): bool
    {
        return $this->manifestPath !== null && $this->manifestPath !== '';
    }

    public function exists(): bool
    {
        return $this->isConfigured() && is_file((string) $this->manifestPath);
    }

    public function trackDependency(Scope $scope): void
    {
        if (! $this->isConfigured()) {
            return;
        }

        if ($scope instanceof DependencyTracker && is_file((string) $this->manifestPath)) {
            $scope->trackFileDependency((string) $this->manifestPath);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getForm(string $fqcn): ?array
    {
        $this->load();

        return $this->forms[$fqcn] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getSubSchema(string $fqcn): ?array
    {
        $this->load();

        return $this->subSchemas[$fqcn] ?? null;
    }

    public function isStale(string $fqcn): bool
    {
        $entry = $this->getForm($fqcn) ?? $this->getSubSchema($fqcn);
        if ($entry === null) {
            return false;
        }

        $expectedHash = $entry['sourceHash'] ?? null;
        if (! is_string($expectedHash) || $expectedHash === '') {
            return false;
        }

        if (! class_exists($fqcn)) {
            return false;
        }

        $file = (new ReflectionClass($fqcn))->getFileName();
        if ($file === false || ! is_file($file)) {
            return false;
        }

        $actual = sha1_file($file);

        return $actual !== false && ('sha1:'.$actual) !== $expectedHash;
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }

        $this->loaded = true;

        if (! $this->isConfigured() || ! is_file((string) $this->manifestPath)) {
            return;
        }

        $raw = file_get_contents((string) $this->manifestPath);
        if ($raw === false) {
            return;
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return;
        }

        if (! is_array($decoded) || ($decoded['formatVersion'] ?? null) !== 1) {
            return;
        }

        if (is_array($decoded['forms'] ?? null)) {
            foreach ($decoded['forms'] as $class => $entry) {
                if (is_string($class) && is_array($entry)) {
                    /** @var array<string, mixed> $entry */
                    $this->forms[$class] = $entry;
                }
            }
        }

        if (is_array($decoded['subSchemas'] ?? null)) {
            foreach ($decoded['subSchemas'] as $class => $entry) {
                if (is_string($class) && is_array($entry)) {
                    /** @var array<string, mixed> $entry */
                    $this->subSchemas[$class] = $entry;
                }
            }
        }
    }
}

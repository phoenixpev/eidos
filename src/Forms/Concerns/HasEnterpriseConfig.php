<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms\Concerns;

use Eidos\Forms\Forms\Config\SpamConfig;
use InvalidArgumentException;

trait HasEnterpriseConfig
{
    protected ?SpamConfig $spamConfig = null;

    protected bool $pdfExportEnabled = false;

    protected ?string $pdfDriver = null;

    /** @var array<string, mixed> */
    protected array $pdfOptions = [];

    protected ?bool $telemetryEnabled = null;

    protected ?string $telemetryDriver = null;

    protected ?bool $cacheable = null;

    protected ?string $schemaDriver = null;

    /**
     * @param  string|array<array-key, string>  $drivers
     * @param  array<string, mixed>  $overrides
     */
    public function spamProtection(string|array $drivers, ?string $failureMode = null, array $overrides = []): static
    {
        $this->spamConfig = SpamConfig::make($drivers, $failureMode, $overrides);

        return $this;
    }

    public function getSpamConfig(): ?SpamConfig
    {
        return $this->spamConfig;
    }

    /**
     * @return list<string>
     */
    public function getSpamDrivers(): array
    {
        return $this->spamConfig !== null ? $this->spamConfig->drivers : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getSpamOverrides(): array
    {
        return $this->spamConfig !== null ? $this->spamConfig->effectiveOverrides() : [];
    }

    public function hasSpamProtection(): bool
    {
        return $this->spamConfig !== null && $this->spamConfig->hasActiveDrivers();
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function pdfExport(bool $enabled = true, ?string $driver = null, array $options = []): static
    {
        if ($driver !== null && trim($driver) === '') {
            throw new InvalidArgumentException('PDF driver name cannot be empty.');
        }

        $this->pdfExportEnabled = $enabled;
        $this->pdfDriver = $driver !== null ? trim($driver) : null;
        $this->pdfOptions = $options;

        return $this;
    }

    public function isPdfExportEnabled(): bool
    {
        return $this->pdfExportEnabled;
    }

    public function getPdfDriver(): ?string
    {
        return $this->pdfDriver;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPdfOptions(): array
    {
        return $this->pdfOptions;
    }

    public function telemetry(bool $enabled = true, ?string $driver = null): static
    {
        if ($driver !== null && trim($driver) === '') {
            throw new InvalidArgumentException('Telemetry driver name cannot be empty.');
        }

        $this->telemetryEnabled = $enabled;
        $this->telemetryDriver = $driver !== null ? trim($driver) : null;

        return $this;
    }

    public function isTelemetryEnabled(): bool
    {
        return $this->telemetryEnabled === true;
    }

    public function getTelemetryEnabledOverride(): ?bool
    {
        return $this->telemetryEnabled;
    }

    public function getTelemetryDriver(): ?string
    {
        return $this->telemetryDriver;
    }

    public function cacheable(bool $enabled = true): static
    {
        $this->cacheable = $enabled;

        return $this;
    }

    public function isCacheable(): bool
    {
        return $this->cacheable === true;
    }

    public function getCacheableOverride(): ?bool
    {
        return $this->cacheable;
    }

    public function schemaDriver(?string $driver): static
    {
        if ($driver !== null && trim($driver) === '') {
            throw new InvalidArgumentException('Schema driver name cannot be empty.');
        }

        $this->schemaDriver = $driver !== null ? trim($driver) : null;

        return $this;
    }

    public function getSchemaDriver(): ?string
    {
        return $this->schemaDriver;
    }
}

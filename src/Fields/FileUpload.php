<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Enums\OversizePolicy;
use Eidos\Forms\Enums\ScanMode;
use Illuminate\Container\Container as IlluminateContainer;
use InvalidArgumentException;

class FileUpload extends AbstractField
{
    private const ALLOWED_UPLOAD_MODES = ['async_temp', 'direct'];

    protected bool $multiple = false;

    /** @var list<string> */
    protected array $accept = [];

    protected ?int $maxFileSizeKb = null;

    protected ?int $maxFiles = null;

    protected ?string $disk = null;

    protected ?string $directory = null;

    protected ?string $mediaCollection = null;

    protected ?string $mediaAdapter = null;

    protected string $uploadMode = 'async_temp';

    protected bool $previewable = true;

    protected ?string $scanDriver = null;

    protected ?ScanMode $scanMode = null;

    protected ?OversizePolicy $onOversize = null;

    protected ?bool $scanEnabled = null;

    public function getComponent(): string
    {
        return 'file';
    }

    public function multiple(bool $multiple = true): static
    {
        $this->multiple = $multiple;

        return $this;
    }

    public function isMultiple(): bool
    {
        return $this->multiple;
    }

    /**
     * @param  list<string>|string  $types
     */
    public function accept(array|string $types): static
    {
        $list = is_array($types) ? $types : explode(',', $types);
        $normalized = [];

        foreach ($list as $type) {
            $trimmed = trim($type);
            if ($trimmed !== '' && ! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        $this->accept = $normalized;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getAcceptedTypes(): array
    {
        return $this->accept;
    }

    public function maxFileSize(int $kb): static
    {
        $this->maxFileSizeKb = max(1, $kb);

        return $this;
    }

    public function getMaxFileSizeKb(): ?int
    {
        return $this->maxFileSizeKb;
    }

    public function maxFiles(?int $max): static
    {
        $this->maxFiles = $max !== null ? max(1, $max) : null;

        return $this;
    }

    public function getMaxFiles(): ?int
    {
        return $this->maxFiles;
    }

    public function disk(?string $disk): static
    {
        $this->disk = $disk;

        return $this;
    }

    public function getDisk(): ?string
    {
        return $this->disk;
    }

    public function directory(?string $directory): static
    {
        $this->directory = $directory;

        return $this;
    }

    public function getDirectory(): ?string
    {
        return $this->directory;
    }

    public function mediaCollection(?string $collection): static
    {
        $normalized = $collection !== null ? trim($collection) : null;
        $this->mediaCollection = $normalized !== '' ? $normalized : null;

        return $this;
    }

    public function getMediaCollection(): ?string
    {
        return $this->mediaCollection;
    }

    public function mediaAdapter(?string $adapter): static
    {
        $normalized = $adapter !== null ? trim($adapter) : null;
        $this->mediaAdapter = $normalized !== '' ? $normalized : null;

        return $this;
    }

    public function getMediaAdapter(): ?string
    {
        return $this->mediaAdapter;
    }

    public function uploadMode(string $mode): static
    {
        if (! in_array($mode, self::ALLOWED_UPLOAD_MODES, true)) {
            throw new InvalidArgumentException("Invalid upload mode [{$mode}]. Expected 'async_temp' or 'direct'.");
        }

        $this->uploadMode = $mode;

        return $this;
    }

    public function getUploadMode(): string
    {
        return $this->uploadMode;
    }

    public function previewable(bool $previewable = true): static
    {
        $this->previewable = $previewable;

        return $this;
    }

    public function isPreviewable(): bool
    {
        return $this->previewable;
    }

    public function scanWith(string $driver): static
    {
        $trimmed = trim($driver);
        if ($trimmed === '') {
            throw new InvalidArgumentException('File scan driver name cannot be empty.');
        }

        $this->scanDriver = $trimmed;

        return $this;
    }

    public function getScanDriver(): ?string
    {
        return $this->scanDriver;
    }

    public function scanMode(ScanMode|string $mode): static
    {
        $this->scanMode = $mode instanceof ScanMode ? $mode : ScanMode::from(trim($mode));

        return $this;
    }

    public function getScanMode(): ?ScanMode
    {
        return $this->scanMode;
    }

    public function onOversize(OversizePolicy|string $policy): static
    {
        $this->onOversize = $policy instanceof OversizePolicy ? $policy : OversizePolicy::from(trim($policy));

        return $this;
    }

    public function getOnOversize(): ?OversizePolicy
    {
        return $this->onOversize;
    }

    public function withoutScanning(bool $disable = true): static
    {
        $this->scanEnabled = $disable ? false : null;

        return $this;
    }

    public function isScanningDisabled(): bool
    {
        return $this->scanEnabled === false;
    }

    /**
     * @return array<string, bool|string>
     */
    public function getScanOverrides(): array
    {
        $overrides = [];

        if ($this->scanDriver !== null) {
            $overrides['driver'] = $this->scanDriver;
        }
        if ($this->scanMode !== null) {
            $overrides['mode'] = $this->scanMode->value;
        }
        if ($this->onOversize !== null) {
            $overrides['on_oversize'] = $this->onOversize->value;
        }
        if ($this->scanEnabled !== null) {
            $overrides['enabled'] = $this->scanEnabled;
        }

        return $overrides;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $rules = parent::getRules($state);

        if ($this->multiple) {
            if ($this->shouldPrependNullable($rules, $state)) {
                array_unshift($rules, 'nullable');
            }

            if (! in_array('array', $rules, true)) {
                $rules[] = 'array';
            }

            if ($this->maxFiles !== null) {
                $rules[] = "max:{$this->maxFiles}";
            }
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        $props = [
            'multiple' => $this->multiple,
            'accept' => $this->accept,
            'maxFileSize' => $this->maxFileSizeKb ?? $this->defaultMaxFileSizeKb(),
            'maxFiles' => $this->maxFiles,
            'uploadMode' => $this->uploadMode,
            'previewable' => $this->previewable,
            'mediaCollection' => $this->mediaCollection,
            'mediaAdapter' => $this->mediaAdapter,
        ];

        if (isset($context['uploadEndpoint']) && is_string($context['uploadEndpoint']) && $context['uploadEndpoint'] !== '') {
            $props['uploadEndpoint'] = $context['uploadEndpoint'];
        }

        return $props;
    }

    private function defaultMaxFileSizeKb(): int
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return 10240;
        }

        $max = $container->make('config')->get('form-builder.uploads.max_size_kb', 10240);

        return is_int($max) && $max > 0 ? $max : (is_numeric($max) && (int) $max > 0 ? (int) $max : 10240);
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use InvalidArgumentException;

final class CameraCapture extends ImageUpload
{
    private const array ALLOWED_FACING_MODES = ['environment', 'user'];

    private const array ALLOWED_OUTPUT_FORMATS = ['image/jpeg', 'image/webp', 'image/png'];

    protected string $facingMode = 'environment';

    protected bool $allowSwitchCamera = false;

    /** @var array{0: int, 1: int}|null */
    protected ?array $idealResolution = null;

    protected string $outputFormat = 'image/jpeg';

    protected float $quality = 0.9;

    protected int $maxShots = 1;

    protected bool $allowGalleryUpload = false;

    protected ?bool $mirrorPreview = null;

    protected bool $allowFileFallback = true;

    protected ?string $transcriptPath = null;

    public function __construct(string $name)
    {
        parent::__construct($name);

        $this->sensitive(true);
        $this->syncImplicitAccept();
    }

    public function getComponent(): string
    {
        return 'camera-capture';
    }

    public function facingMode(string $mode): static
    {
        $normalized = strtolower(trim($mode));
        if (! in_array($normalized, self::ALLOWED_FACING_MODES, true)) {
            throw new InvalidArgumentException("Invalid facing mode [{$mode}]. Expected 'environment' or 'user'.");
        }

        $this->facingMode = $normalized;

        return $this;
    }

    public function getFacingMode(): string
    {
        return $this->facingMode;
    }

    public function allowSwitchCamera(bool $allow = true): static
    {
        $this->allowSwitchCamera = $allow;

        return $this;
    }

    public function isSwitchCameraAllowed(): bool
    {
        return $this->allowSwitchCamera;
    }

    public function idealResolution(int $width, int $height): static
    {
        $this->idealResolution = [max(1, $width), max(1, $height)];

        return $this;
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    public function getIdealResolution(): ?array
    {
        return $this->idealResolution;
    }

    public function outputFormat(string $mime): static
    {
        $normalized = strtolower(trim($mime));
        if (! in_array($normalized, self::ALLOWED_OUTPUT_FORMATS, true)) {
            throw new InvalidArgumentException("Unsupported camera output format [{$mime}].");
        }

        $this->outputFormat = $normalized;
        $this->syncImplicitAccept();

        return $this;
    }

    public function getOutputFormat(): string
    {
        return $this->outputFormat;
    }

    public function quality(float $quality): static
    {
        if (! is_finite($quality) || $quality <= 0.0 || $quality > 1.0) {
            throw new InvalidArgumentException('Camera quality must be between 0.01 and 1.0.');
        }

        $this->quality = $quality;

        return $this;
    }

    public function getQuality(): float
    {
        return $this->quality;
    }

    public function maxShots(int $shots): static
    {
        $this->maxShots = max(1, $shots);
        if ($this->maxShots > 1) {
            $this->multiple(true);
            $this->maxFiles($this->maxShots);
        }

        return $this;
    }

    public function getMaxShots(): int
    {
        return $this->maxShots;
    }

    public function allowGalleryUpload(bool $allow = true): static
    {
        $this->allowGalleryUpload = $allow;
        $this->syncImplicitAccept();

        return $this;
    }

    public function isGalleryUploadAllowed(): bool
    {
        return $this->allowGalleryUpload;
    }

    public function mirrorPreview(?bool $mirror = null): static
    {
        $this->mirrorPreview = $mirror;

        return $this;
    }

    public function getMirrorPreview(): ?bool
    {
        return $this->mirrorPreview;
    }

    public function allowFileFallback(bool $allow = true): static
    {
        $this->allowFileFallback = $allow;

        return $this;
    }

    public function isFileFallbackAllowed(): bool
    {
        return $this->allowFileFallback;
    }

    public function transcriptField(?string $path): static
    {
        $trimmed = $path !== null ? trim($path) : null;
        $this->transcriptPath = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function getTranscriptPath(): ?string
    {
        return $this->transcriptPath;
    }

    /**
     * @return array{
     *     facingMode: string,
     *     allowSwitchCamera: bool,
     *     idealResolution: array{0: int, 1: int}|null,
     *     outputFormat: string,
     *     quality: float,
     *     maxShots: int,
     *     allowGalleryUpload: bool,
     *     mirrorPreview: ?bool,
     *     allowFileFallback: bool,
     *     transcriptPath: ?string,
     * }
     */
    public function getCaptureConfig(): array
    {
        return [
            'facingMode' => $this->facingMode,
            'allowSwitchCamera' => $this->allowSwitchCamera,
            'idealResolution' => $this->idealResolution,
            'outputFormat' => $this->outputFormat,
            'quality' => $this->quality,
            'maxShots' => $this->maxShots,
            'allowGalleryUpload' => $this->allowGalleryUpload,
            'mirrorPreview' => $this->mirrorPreview,
            'allowFileFallback' => $this->allowFileFallback,
            'transcriptPath' => $this->transcriptPath,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        $props = parent::getComponentProps($context);
        $props['capture'] = $this->getCaptureConfig();

        return $props;
    }

    private function syncImplicitAccept(): void
    {
        if ($this->allowGalleryUpload) {
            $types = [$this->outputFormat, 'image/jpeg', 'image/png', 'image/webp', 'image/gif'];
            $this->accept(array_values(array_unique($types)));

            return;
        }

        $this->accept([$this->outputFormat]);
    }
}

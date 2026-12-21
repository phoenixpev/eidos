<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Support\ImageProcessor;
use Illuminate\Container\Container as IlluminateContainer;
use InvalidArgumentException;

class ImageUpload extends FileUpload
{
    protected bool $avatarMode = false;

    /** @var array{width: int, height: int}|null */
    protected ?array $minDimensions = null;

    protected ?float $aspectRatio = null;

    protected ?string $aspectRatioLabel = null;

    protected ?float $aspectRatioTolerance = null;

    protected bool $cropper = false;

    protected bool $cropperExplicitlySet = false;

    protected ?int $resizeMaxWidth = null;

    protected ?int $resizeMaxHeight = null;

    protected bool $convertToWebp = false;

    protected int $webpQuality = 85;

    protected bool $stripExif = true;

    public function __construct(string $name)
    {
        parent::__construct($name);

        $this->accept(['image/jpeg', 'image/png', 'image/webp', 'image/gif']);
    }

    public function getComponent(): string
    {
        return 'image';
    }

    public function avatarMode(bool $avatar = true): static
    {
        $this->avatarMode = $avatar;

        return $this;
    }

    public function isAvatarMode(): bool
    {
        return $this->avatarMode;
    }

    public function minDimensions(int $width, int $height): static
    {
        $this->minDimensions = [
            'width' => max(1, $width),
            'height' => max(1, $height),
        ];

        return $this;
    }

    /**
     * @return array{width: int, height: int}|null
     */
    public function getMinDimensions(): ?array
    {
        return $this->minDimensions;
    }

    public function imageAspectRatio(string|float|int|null $ratio, ?float $tolerance = null): static
    {
        if ($tolerance !== null && (! is_finite($tolerance) || $tolerance < 0.0)) {
            throw new InvalidArgumentException('Aspect ratio tolerance must be a non-negative finite number.');
        }

        $parsed = (new ImageProcessor)->parseAspectRatio($ratio);
        if ($parsed === null) {
            $this->aspectRatio = null;
            $this->aspectRatioLabel = null;
            $this->aspectRatioTolerance = $tolerance;

            if (! $this->cropperExplicitlySet) {
                $this->cropper = false;
            }

            return $this;
        }

        $this->aspectRatio = $parsed;
        $this->aspectRatioTolerance = $tolerance;
        $this->aspectRatioLabel = is_string($ratio)
            ? trim($ratio)
            : rtrim(rtrim(number_format($parsed, 2, '.', ''), '0'), '.');

        if (! $this->cropperExplicitlySet) {
            $this->cropper = true;
        }

        return $this;
    }

    public function getAspectRatio(): ?float
    {
        return $this->aspectRatio;
    }

    public function getAspectRatioLabel(): ?string
    {
        return $this->aspectRatioLabel;
    }

    public function getAspectRatioTolerance(): ?float
    {
        return $this->aspectRatioTolerance;
    }

    public function cropper(bool $enabled = true): static
    {
        $this->cropper = $enabled;
        $this->cropperExplicitlySet = true;

        return $this;
    }

    public function isCropperEnabled(): bool
    {
        return $this->cropper;
    }

    public function resize(int $maxWidth, ?int $maxHeight = null): static
    {
        $this->resizeMaxWidth = max(1, $maxWidth);
        $this->resizeMaxHeight = $maxHeight !== null ? max(1, $maxHeight) : null;

        return $this;
    }

    public function getResizeMaxWidth(): ?int
    {
        return $this->resizeMaxWidth;
    }

    public function getResizeMaxHeight(): ?int
    {
        return $this->resizeMaxHeight;
    }

    public function convertToWebp(bool $convert = true, int $quality = 85): static
    {
        $this->convertToWebp = $convert;
        $this->webpQuality = max(1, min(100, $quality));

        return $this;
    }

    public function shouldConvertToWebp(): bool
    {
        return $this->convertToWebp;
    }

    public function getWebpQuality(): int
    {
        return $this->webpQuality;
    }

    public function stripExif(bool $strip = true): static
    {
        $this->stripExif = $strip;

        return $this;
    }

    public function shouldStripExif(): bool
    {
        return $this->stripExif;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            ...parent::getComponentProps($context),
            'avatarMode' => $this->avatarMode,
            'minDimensions' => $this->minDimensions,
            'aspectRatio' => $this->aspectRatio,
            'aspectRatioLabel' => $this->aspectRatioLabel,
            'aspectRatioTolerance' => $this->aspectRatioTolerance ?? $this->defaultAspectRatioTolerance(),
            'cropper' => $this->cropper,
        ];
    }

    private function defaultAspectRatioTolerance(): float
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return 0.02;
        }

        $tolerance = $container->make('config')->get('form-builder.uploads.image_aspect_tolerance', 0.02);

        return is_numeric($tolerance) && is_finite((float) $tolerance) && (float) $tolerance >= 0.0
            ? (float) $tolerance
            : 0.02;
    }
}

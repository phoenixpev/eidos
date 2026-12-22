<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Enums\AnnotationTool;
use Eidos\Forms\Support\ImageProcessor;
use Eidos\Forms\Validation\Rules\ValidAnnotationLayer;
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

    protected bool $annotatable = false;

    /** @var list<AnnotationTool> */
    protected array $annotationTools = [];

    /** @var list<string> */
    protected array $annotationColors = [];

    protected bool $annotationRequired = false;

    protected bool $redactOriginal = false;

    protected string $annotatedFormat = 'image/webp';

    protected float $annotatedQuality = 0.9;

    protected int $maxShapes = ValidAnnotationLayer::DEFAULT_MAX_SHAPES;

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
     * Enable server-authoritative vector annotation on this image field.
     *
     * @param  list<AnnotationTool|string>|null  $tools
     * @param  list<string>|null  $colors
     */
    public function annotatable(
        ?array $tools = null,
        ?array $colors = null,
        bool $required = false,
    ): static {
        $resolvedTools = [];
        if ($tools === null || $tools === []) {
            $resolvedTools = AnnotationTool::defaultTools();
        } else {
            foreach ($tools as $tool) {
                $enum = $tool instanceof AnnotationTool ? $tool : AnnotationTool::tryFrom(trim($tool));
                if ($enum === null) {
                    throw new InvalidArgumentException("Invalid annotation tool [{$tool}].");
                }

                if (! in_array($enum, $resolvedTools, true)) {
                    $resolvedTools[] = $enum;
                }
            }
        }

        $palette = $colors !== null && $colors !== [] ? $colors : ValidAnnotationLayer::DEFAULT_COLORS;
        /** @var list<string> $resolvedColors */
        $resolvedColors = [];
        foreach ($palette as $color) {
            $normalized = strtolower(trim($color));
            if (preg_match('/^#[0-9a-f]{6}$/', $normalized) !== 1) {
                throw new InvalidArgumentException("Invalid annotation color [{$color}]. Expected a #RRGGBB hex string.");
            }

            if (! in_array($normalized, $resolvedColors, true)) {
                $resolvedColors[] = $normalized;
            }
        }

        $this->annotatable = true;
        $this->annotationTools = $resolvedTools;
        $this->annotationColors = $resolvedColors;
        $this->annotationRequired = $required;

        return $this;
    }

    public function isAnnotatable(): bool
    {
        return $this->annotatable;
    }

    /**
     * @return list<AnnotationTool>
     */
    public function getAnnotationTools(): array
    {
        return $this->annotationTools !== [] ? $this->annotationTools : AnnotationTool::defaultTools();
    }

    /**
     * @return list<string>
     */
    public function getAnnotationColors(): array
    {
        return $this->annotationColors !== [] ? $this->annotationColors : ValidAnnotationLayer::DEFAULT_COLORS;
    }

    public function isAnnotationRequired(): bool
    {
        return $this->annotationRequired;
    }

    public function redactOriginal(bool $redact = true): static
    {
        $this->redactOriginal = $redact;

        return $this;
    }

    public function shouldRedactOriginal(): bool
    {
        return $this->redactOriginal;
    }

    public function annotatedFormat(string $format, float $quality = 0.9): static
    {
        $normalized = strtolower(trim($format));
        if (! in_array($normalized, ['image/webp', 'image/png', 'image/jpeg'], true)) {
            throw new InvalidArgumentException("Unsupported annotated output format [{$format}]. Expected image/webp, image/png, or image/jpeg.");
        }

        if (! is_finite($quality) || $quality <= 0.0 || $quality > 1.0) {
            throw new InvalidArgumentException('Annotated output quality must be between 0.01 and 1.0.');
        }

        $this->annotatedFormat = $normalized;
        $this->annotatedQuality = $quality;

        return $this;
    }

    public function getAnnotatedFormat(): string
    {
        return $this->annotatedFormat;
    }

    public function getAnnotatedQuality(): float
    {
        return $this->annotatedQuality;
    }

    public function maxShapes(int $max): static
    {
        if ($max < 1 || $max > ValidAnnotationLayer::HARD_MAX_SHAPES) {
            throw new InvalidArgumentException(
                'Annotation maxShapes must be between 1 and '.ValidAnnotationLayer::HARD_MAX_SHAPES.'.',
            );
        }

        $this->maxShapes = $max;

        return $this;
    }

    public function getMaxShapes(): int
    {
        return $this->maxShapes;
    }

    /**
     * @return array{
     *     tools: list<string>,
     *     colors: list<string>,
     *     required: bool,
     *     redactOriginal: bool,
     *     maxShapes: int,
     * }|null
     */
    public function getAnnotationConfig(): ?array
    {
        if (! $this->annotatable) {
            return null;
        }

        return [
            'tools' => array_map(static fn (AnnotationTool $tool): string => $tool->value, $this->getAnnotationTools()),
            'colors' => $this->getAnnotationColors(),
            'required' => $this->annotationRequired,
            'redactOriginal' => $this->redactOriginal,
            'maxShapes' => $this->maxShapes,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        $props = [
            ...parent::getComponentProps($context),
            'avatarMode' => $this->avatarMode,
            'minDimensions' => $this->minDimensions,
            'aspectRatio' => $this->aspectRatio,
            'aspectRatioLabel' => $this->aspectRatioLabel,
            'aspectRatioTolerance' => $this->aspectRatioTolerance ?? $this->defaultAspectRatioTolerance(),
            'cropper' => $this->cropper,
        ];

        $annotation = $this->getAnnotationConfig();
        if ($annotation !== null) {
            $props['annotation'] = $annotation;
        }

        return $props;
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

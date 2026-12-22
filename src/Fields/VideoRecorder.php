<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use InvalidArgumentException;

final class VideoRecorder extends FileUpload
{
    /** @var list<string> */
    private const array DEFAULT_ACCEPT = [
        'video/webm',
        'video/mp4',
        'video/quicktime',
    ];

    private const array ALLOWED_FACING_MODES = ['environment', 'user'];

    protected int $maxDurationSeconds = 60;

    protected int $minDurationSeconds = 0;

    protected string $facingMode = 'environment';

    protected bool $allowSwitchCamera = false;

    /** @var array{0: int, 1: int}|null */
    protected ?array $idealResolution = null;

    /** @var list<string> */
    protected array $preferredMimeTypes = [
        'video/mp4;codecs=avc1,mp4a',
        'video/webm;codecs=vp9,opus',
        'video/webm',
    ];

    protected ?int $videoBitsPerSecond = 2_500_000;

    protected bool $includeAudio = true;

    protected bool $allowPause = true;

    protected bool $allowFileFallback = true;

    protected ?string $transcodeTargetMime = null;

    protected ?float $posterFrameSeconds = null;

    protected ?string $transcriptPath = null;

    public function __construct(string $name)
    {
        parent::__construct($name);

        $this->sensitive(true);
        $this->accept(self::DEFAULT_ACCEPT);
    }

    public function getComponent(): string
    {
        return 'video-recorder';
    }

    public function maxDuration(int $seconds): static
    {
        if ($seconds < 1) {
            throw new InvalidArgumentException('Video maxDuration must be at least 1 second.');
        }

        $this->maxDurationSeconds = $seconds;

        return $this;
    }

    public function getMaxDuration(): int
    {
        return $this->maxDurationSeconds;
    }

    public function minDuration(int $seconds): static
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException('Video minDuration must be non-negative.');
        }

        $this->minDurationSeconds = $seconds;

        return $this;
    }

    public function getMinDuration(): int
    {
        return $this->minDurationSeconds;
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

    /**
     * @param  list<string>  $mimeTypes
     */
    public function preferredMimeTypes(array $mimeTypes): static
    {
        $normalized = [];
        foreach ($mimeTypes as $mime) {
            $trimmed = trim($mime);
            if ($trimmed !== '' && ! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        $this->preferredMimeTypes = $normalized;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getPreferredMimeTypes(): array
    {
        return $this->preferredMimeTypes;
    }

    public function videoBitsPerSecond(int $bps): static
    {
        if ($bps < 1) {
            throw new InvalidArgumentException('Video bitrate must be positive.');
        }

        $this->videoBitsPerSecond = $bps;

        return $this;
    }

    public function getVideoBitsPerSecond(): ?int
    {
        return $this->videoBitsPerSecond;
    }

    public function audio(bool $include = true): static
    {
        $this->includeAudio = $include;

        return $this;
    }

    public function hasAudio(): bool
    {
        return $this->includeAudio;
    }

    public function allowPause(bool $allow = true): static
    {
        $this->allowPause = $allow;

        return $this;
    }

    public function isPauseAllowed(): bool
    {
        return $this->allowPause;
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

    public function transcodeTo(?string $mime): static
    {
        $trimmed = $mime !== null ? strtolower(trim($mime)) : null;
        $this->transcodeTargetMime = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function getTranscodeTargetMime(): ?string
    {
        return $this->transcodeTargetMime;
    }

    public function posterFrame(float $atSeconds = 1.0): static
    {
        if (! is_finite($atSeconds) || $atSeconds < 0.0) {
            throw new InvalidArgumentException('Poster frame timestamp must be a non-negative finite number.');
        }

        $this->posterFrameSeconds = $atSeconds;

        return $this;
    }

    public function getPosterFrameSeconds(): ?float
    {
        return $this->posterFrameSeconds;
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
     *     maxDuration: int,
     *     minDuration: int,
     *     preferredMimeTypes: list<string>,
     *     bitsPerSecond: ?int,
     *     audio: bool,
     *     allowPause: bool,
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
            'maxDuration' => $this->maxDurationSeconds,
            'minDuration' => $this->minDurationSeconds,
            'preferredMimeTypes' => $this->preferredMimeTypes,
            'bitsPerSecond' => $this->videoBitsPerSecond,
            'audio' => $this->includeAudio,
            'allowPause' => $this->allowPause,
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
}

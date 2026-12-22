<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use InvalidArgumentException;

final class AudioRecorder extends FileUpload
{
    /** @var list<string> */
    private const array DEFAULT_ACCEPT = [
        'audio/webm',
        'audio/mp4',
        'audio/ogg',
        'audio/mpeg',
        'audio/wav',
    ];

    protected int $maxDurationSeconds = 120;

    protected int $minDurationSeconds = 0;

    /** @var list<string> */
    protected array $preferredMimeTypes = ['audio/webm;codecs=opus', 'audio/mp4', 'audio/ogg;codecs=opus'];

    protected ?int $audioBitsPerSecond = 64_000;

    /** @var array<string, mixed> */
    protected array $constraints = [];

    protected bool $allowPause = true;

    protected bool $allowFileFallback = true;

    protected ?string $transcodeTargetMime = null;

    protected ?string $transcriptPath = null;

    public function __construct(string $name)
    {
        parent::__construct($name);

        $this->sensitive(true);
        $this->accept(self::DEFAULT_ACCEPT);
    }

    public function getComponent(): string
    {
        return 'audio-recorder';
    }

    public function maxDuration(int $seconds): static
    {
        if ($seconds < 1) {
            throw new InvalidArgumentException('Audio maxDuration must be at least 1 second.');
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
            throw new InvalidArgumentException('Audio minDuration must be non-negative.');
        }

        $this->minDurationSeconds = $seconds;

        return $this;
    }

    public function getMinDuration(): int
    {
        return $this->minDurationSeconds;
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

    public function audioBitsPerSecond(int $bps): static
    {
        if ($bps < 1) {
            throw new InvalidArgumentException('Audio bitrate must be positive.');
        }

        $this->audioBitsPerSecond = $bps;

        return $this;
    }

    public function getAudioBitsPerSecond(): ?int
    {
        return $this->audioBitsPerSecond;
    }

    /**
     * @param  array<string, mixed>  $constraints
     */
    public function constraints(array $constraints): static
    {
        $this->constraints = $constraints;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getConstraints(): array
    {
        return $this->constraints;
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
     *     maxDuration: int,
     *     minDuration: int,
     *     preferredMimeTypes: list<string>,
     *     bitsPerSecond: ?int,
     *     constraints: array<string, mixed>,
     *     allowPause: bool,
     *     allowFileFallback: bool,
     *     transcriptPath: ?string,
     * }
     */
    public function getCaptureConfig(): array
    {
        return [
            'maxDuration' => $this->maxDurationSeconds,
            'minDuration' => $this->minDurationSeconds,
            'preferredMimeTypes' => $this->preferredMimeTypes,
            'bitsPerSecond' => $this->audioBitsPerSecond,
            'constraints' => $this->constraints,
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

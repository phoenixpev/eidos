<?php

declare(strict_types=1);

namespace Eidos\Forms\Media;

use InvalidArgumentException;

final readonly class TranscodeProfile
{
    /** @var list<string> */
    public array $args;

    /**
     * @param  list<string>  $args
     */
    public function __construct(
        public string $targetMime,
        public string $variant = 'transcoded',
        array $args = [],
        public ?string $extension = null,
        public ?float $posterFrameSeconds = null,
    ) {
        if (trim($this->targetMime) === '') {
            throw new InvalidArgumentException('Transcode profile targetMime cannot be empty.');
        }

        if (! in_array($this->variant, ['transcoded', 'poster'], true)) {
            throw new InvalidArgumentException("Invalid transcode variant [{$this->variant}]. Expected 'transcoded' or 'poster'.");
        }

        foreach ($args as $arg) {
            if (str_contains($arg, "\0")) {
                throw new InvalidArgumentException('Transcode profile arguments cannot contain NUL bytes.');
            }
        }

        $this->args = array_values($args);
    }

    public static function poster(float $atSeconds = 1.0, string $targetMime = 'image/jpeg'): self
    {
        return new self(
            targetMime: $targetMime,
            variant: 'poster',
            args: ['-q:v', '3'],
            extension: $targetMime === 'image/webp' ? 'webp' : ($targetMime === 'image/png' ? 'png' : 'jpg'),
            posterFrameSeconds: max(0.0, $atSeconds),
        );
    }

    public function resolvedExtension(): string
    {
        if ($this->extension !== null && trim($this->extension) !== '') {
            return strtolower(ltrim(trim($this->extension), '.'));
        }

        return match (strtolower(trim($this->targetMime))) {
            'audio/mpeg' => 'mp3',
            'audio/mp4' => 'm4a',
            'audio/ogg' => 'ogg',
            'audio/webm' => 'webm',
            'video/mp4' => 'mp4',
            'video/webm' => 'webm',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'image/png' => 'png',
            default => 'bin',
        };
    }
}

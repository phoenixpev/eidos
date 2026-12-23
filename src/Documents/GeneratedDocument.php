<?php

declare(strict_types=1);

namespace Eidos\Forms\Documents;

final readonly class GeneratedDocument
{
    public function __construct(
        public string $contents,
        public string $mime,
        public string $extension,
        public string $filename,
    ) {}

    /**
     * @return array{contents: string, mime: string, extension: string, filename: string}
     */
    public function toArray(): array
    {
        return [
            'contents' => $this->contents,
            'mime' => $this->mime,
            'extension' => $this->extension,
            'filename' => $this->filename,
        ];
    }

    /**
     * @param  array{contents: string, mime: string, extension: string, filename: string}  $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            contents: $payload['contents'],
            mime: $payload['mime'],
            extension: $payload['extension'],
            filename: $payload['filename'],
        );
    }

    public function sha256(): string
    {
        return hash('sha256', $this->contents);
    }

    public function sizeBytes(): int
    {
        return strlen($this->contents);
    }
}

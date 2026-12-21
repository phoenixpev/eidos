<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence\Media;

final readonly class MediaReference
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $adapter,
        public string $path,
        public ?string $disk = null,
        public ?string $id = null,
        public ?string $collection = null,
        public ?string $url = null,
        public ?string $originalName = null,
        public ?string $mime = null,
        public ?int $size = null,
        public array $meta = [],
    ) {}

    public function storagePath(): string
    {
        return $this->path;
    }

    /**
     * @return array{
     *     adapter: string,
     *     id: string|null,
     *     disk: string|null,
     *     path: string,
     *     collection: string|null,
     *     url: string|null,
     *     originalName: string|null,
     *     mime: string|null,
     *     size: int|null,
     *     meta: array<string, mixed>,
     * }
     */
    public function toArray(): array
    {
        return [
            'adapter' => $this->adapter,
            'id' => $this->id,
            'disk' => $this->disk,
            'path' => $this->path,
            'collection' => $this->collection,
            'url' => $this->url,
            'originalName' => $this->originalName,
            'mime' => $this->mime,
            'size' => $this->size,
            'meta' => $this->meta,
        ];
    }
}

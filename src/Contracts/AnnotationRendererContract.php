<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface AnnotationRendererContract
{
    /**
     * Render a vector annotation layer onto a source raster image and write the flattened output to a temp file.
     *
     * Callers are responsible for moving or deleting the returned temporary file at `path`.
     *
     * @param  array<string, mixed>  $layer
     * @return array{
     *     path: string,
     *     width: int,
     *     height: int,
     *     mime: string,
     *     size: int,
     *     extension: string,
     *     shapeCounts: array<string, int>,
     *     redacted: bool,
     * }
     */
    public function render(
        string $sourcePath,
        array $layer,
        string $format = 'image/webp',
        float $quality = 0.9,
        ?string $fontPath = null,
    ): array;
}

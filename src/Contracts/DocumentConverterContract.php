<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface DocumentConverterContract
{
    /**
     * Convert a generated document payload into the target format (e.g. docx -> pdf).
     *
     * @param  array{
     *     contents: string,
     *     mime: string,
     *     extension: string,
     *     filename: string,
     * }  $document
     * @return array{
     *     contents: string,
     *     mime: string,
     *     extension: string,
     *     filename: string,
     * }
     */
    public function convert(array $document, string $targetFormat): array;
}

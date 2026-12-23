<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\DocumentConverter;

use Eidos\Forms\Contracts\DocumentConverterContract;
use Eidos\Forms\Exceptions\FormBuilderException;

final class NullDocumentConverter implements DocumentConverterContract
{
    public function convert(array $document, string $targetFormat): array
    {
        if (strtolower($document['extension']) === strtolower($targetFormat)) {
            return $document;
        }

        throw new FormBuilderException(
            "No document converter is configured to convert [.{$document['extension']}] to [.{$targetFormat}].",
            'document_converter_not_configured',
            501,
        );
    }
}

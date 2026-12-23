<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\DocumentTemplate;

use Eidos\Forms\Contracts\DocumentTemplateDriverContract;
use Illuminate\Support\Manager;

final class DocumentTemplateManager extends Manager
{
    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.documents.default_driver', 'null');

        return is_string($driver) && trim($driver) !== '' ? trim($driver) : 'null';
    }

    public function createNullDriver(): DocumentTemplateDriverContract
    {
        return new NullDocumentTemplateDriver;
    }

    public function createFakeDriver(): DocumentTemplateDriverContract
    {
        return new FakeDocumentTemplateDriver;
    }

    public function createPdfAcroformDriver(): DocumentTemplateDriverContract
    {
        $binary = $this->config->get('form-builder.documents.drivers.pdf_acroform.binary', 'pdftk');
        $timeout = $this->config->get('form-builder.documents.timeout_seconds', 60);

        return new PdfAcroformDriver(
            binary: is_string($binary) && trim($binary) !== '' ? trim($binary) : 'pdftk',
            timeoutSeconds: is_numeric($timeout) && (int) $timeout > 0 ? (int) $timeout : 60,
        );
    }

    public function createDocxDriver(): DocumentTemplateDriverContract
    {
        $maxBytes = $this->config->get('form-builder.documents.drivers.docx.max_uncompressed_bytes', 52_428_800);
        $maxEntries = $this->config->get('form-builder.documents.drivers.docx.max_entries', 1000);

        return new DocxDriver(
            maxUncompressedBytes: is_numeric($maxBytes) && (int) $maxBytes > 0 ? (int) $maxBytes : 52_428_800,
            maxEntries: is_numeric($maxEntries) && (int) $maxEntries > 0 ? (int) $maxEntries : 1000,
        );
    }
}

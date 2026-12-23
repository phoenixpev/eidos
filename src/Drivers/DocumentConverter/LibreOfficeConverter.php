<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\DocumentConverter;

use Eidos\Forms\Contracts\DocumentConverterContract;
use Eidos\Forms\Exceptions\FormBuilderException;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Converts DOCX documents to PDF via local LibreOffice (`soffice`) using strictly
 * parameterized `Symfony\Component\Process\Process` argument arrays and an isolated
 * per-invocation user profile directory.
 *
 * Host deployments must run LibreOffice inside an egress-isolated sandbox with macros disabled.
 */
final class LibreOfficeConverter implements DocumentConverterContract
{
    public function __construct(
        private readonly string $binary = 'soffice',
        private readonly int $timeoutSeconds = 60,
        private readonly int $maxPdfBytes = 20_971_520,
    ) {}

    public function convert(array $document, string $targetFormat): array
    {
        $target = strtolower(trim($targetFormat));
        if ($target !== 'pdf') {
            throw new FormBuilderException(
                "LibreOffice converter only supports conversion to PDF, got [{$targetFormat}].",
                'unsupported_document_type',
                422,
            );
        }

        if (strtolower($document['extension']) === 'pdf') {
            return $document;
        }

        $ext = preg_replace('/[^a-z0-9]/', '', strtolower($document['extension']));
        if (! is_string($ext) || $ext !== 'docx') {
            throw new FormBuilderException(
                "LibreOffice converter only supports .docx source files, got [{$document['extension']}].",
                'unsupported_document_type',
                422,
            );
        }

        $tmpDir = $this->makeTempDir();
        $profileDir = $tmpDir.DIRECTORY_SEPARATOR.'profile';
        $outDir = $tmpDir.DIRECTORY_SEPARATOR.'out';

        try {
            if (! mkdir($profileDir, 0700, true) && ! is_dir($profileDir)) {
                throw new FormBuilderException('Unable to create LibreOffice profile directory.', 'document_conversion_failed', 500);
            }
            if (! mkdir($outDir, 0700, true) && ! is_dir($outDir)) {
                throw new FormBuilderException('Unable to create LibreOffice output directory.', 'document_conversion_failed', 500);
            }

            $inputPath = $tmpDir.DIRECTORY_SEPARATOR.'input.docx';
            if (file_put_contents($inputPath, $document['contents']) === false) {
                throw new FormBuilderException('Unable to stage input document for LibreOffice.', 'document_conversion_failed', 500);
            }

            $profileUri = 'file://'.str_replace('\\', '/', $profileDir);
            if (! str_starts_with(str_replace('\\', '/', $profileDir), '/')) {
                $profileUri = 'file:///'.ltrim(str_replace('\\', '/', $profileDir), '/');
            }

            $process = new Process([
                $this->binary,
                '--headless',
                '--nologo',
                '--nofirststartwizard',
                '--norestore',
                '--nolockcheck',
                '-env:UserInstallation='.$profileUri,
                '--convert-to',
                'pdf',
                '--outdir',
                $outDir,
                $inputPath,
            ]);
            $process->setTimeout(max(1, $this->timeoutSeconds));
            $process->run();

            $outputPath = $outDir.DIRECTORY_SEPARATOR.'input.pdf';
            if (! $process->isSuccessful() || ! is_file($outputPath)) {
                throw new FormBuilderException(
                    'LibreOffice failed to convert document to PDF.',
                    'document_conversion_failed',
                    500,
                    ['exit_code' => $process->getExitCode()],
                );
            }

            $size = @filesize($outputPath);
            if (is_int($size) && $size > max(1, $this->maxPdfBytes)) {
                throw new FormBuilderException(
                    'Converted PDF exceeds the maximum allowed size.',
                    'document_too_large',
                    413,
                );
            }

            $contents = file_get_contents($outputPath);
            if ($contents === false || $contents === '' || ! str_starts_with($contents, '%PDF-')) {
                throw new FormBuilderException(
                    'LibreOffice produced an invalid PDF output.',
                    'document_conversion_failed',
                    500,
                );
            }

            $baseName = pathinfo($document['filename'], PATHINFO_FILENAME);

            return [
                'contents' => $contents,
                'mime' => 'application/pdf',
                'extension' => 'pdf',
                'filename' => ($baseName !== '' ? $baseName : 'document').'.pdf',
            ];
        } finally {
            $this->removeTempDir($tmpDir);
        }
    }

    private function makeTempDir(): string
    {
        $base = function_exists('storage_path')
            ? storage_path('app/form-builder/tmp-docs')
            : sys_get_temp_dir().DIRECTORY_SEPARATOR.'fb-docs';

        $dir = $base.DIRECTORY_SEPARATOR.(string) Str::uuid();
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new FormBuilderException('Unable to create temporary directory for LibreOffice conversion.', 'document_conversion_failed', 500);
        }

        return $dir;
    }

    private function removeTempDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = @scandir($dir);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }

                $path = $dir.DIRECTORY_SEPARATOR.$item;
                if (is_dir($path)) {
                    $this->removeTempDir($path);
                } else {
                    @unlink($path);
                }
            }
        }

        @rmdir($dir);
    }
}

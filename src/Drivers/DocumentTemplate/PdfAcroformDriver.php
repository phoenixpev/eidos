<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\DocumentTemplate;

use Eidos\Forms\Contracts\DocumentTemplateDriverContract;
use Eidos\Forms\Documents\DocumentTemplate;
use Eidos\Forms\Exceptions\FormBuilderException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Fills PDF AcroForm templates via `pdftk` / `pdftk-java` using strictly
 * parameterized `Symfony\Component\Process\Process` argument arrays and
 * XML-escaped UTF-8 XFDF payloads.
 */
final class PdfAcroformDriver implements DocumentTemplateDriverContract
{
    public function __construct(
        private readonly string $binary = 'pdftk',
        private readonly int $timeoutSeconds = 60,
    ) {}

    public function supports(array $template): bool
    {
        return strtolower($template['sourceType']) === 'pdf'
            && str_ends_with(strtolower($template['path']), '.pdf');
    }

    public function inspect(array $template): array
    {
        if (! $this->supports($template)) {
            throw new FormBuilderException('PDF AcroForm driver only supports .pdf templates.', 'unsupported_document_type', 422);
        }

        $tmpDir = $this->makeTempDir();
        try {
            $pdfPath = $this->materializeTemplate($template, $tmpDir);
            $process = new Process([$this->binary, $pdfPath, 'dump_data_fields_utf8']);
            $process->setTimeout(max(1, $this->timeoutSeconds));
            $process->run();

            if (! $process->isSuccessful()) {
                throw new FormBuilderException(
                    'Unable to inspect PDF AcroForm fields via pdftk.',
                    'document_inspect_failed',
                    500,
                    ['exit_code' => $process->getExitCode()],
                );
            }

            $fields = [];
            $lines = preg_split('/\r?\n/', $process->getOutput()) ?: [];
            foreach ($lines as $line) {
                if (str_starts_with($line, 'FieldName: ')) {
                    $name = trim(substr($line, strlen('FieldName: ')));
                    if ($name !== '') {
                        $fields[] = $name;
                    }
                }
            }

            return array_values(array_unique($fields));
        } finally {
            $this->removeTempDir($tmpDir);
        }
    }

    public function render(array $template, array $data): array
    {
        if (! $this->supports($template)) {
            throw new FormBuilderException('PDF AcroForm driver only supports .pdf templates.', 'unsupported_document_type', 422);
        }

        $tmpDir = $this->makeTempDir();
        try {
            $pdfPath = $this->materializeTemplate($template, $tmpDir);
            $xfdfPath = $tmpDir.DIRECTORY_SEPARATOR.'fields.xfdf';
            $outputPath = $tmpDir.DIRECTORY_SEPARATOR.'output.pdf';

            $xfdf = $this->buildXfdf($data['scalars']);
            if (file_put_contents($xfdfPath, $xfdf) === false) {
                throw new FormBuilderException('Failed to write temporary XFDF payload.', 'document_render_failed', 500);
            }

            $command = [
                $this->binary,
                $pdfPath,
                'fill_form',
                $xfdfPath,
                'output',
                $outputPath,
                'need_appearances',
            ];

            if (($template['flatten'] ?? true) === true) {
                $command[] = 'flatten';
            }

            $process = new Process($command);
            $process->setTimeout(max(1, $this->timeoutSeconds));
            $process->run();

            if (! $process->isSuccessful() || ! is_file($outputPath)) {
                throw new FormBuilderException(
                    'pdftk failed to fill PDF AcroForm template.',
                    'document_render_failed',
                    500,
                    ['exit_code' => $process->getExitCode()],
                );
            }

            $contents = file_get_contents($outputPath);
            if ($contents === false || $contents === '' || ! str_starts_with($contents, '%PDF-')) {
                throw new FormBuilderException('pdftk produced an invalid PDF output.', 'document_render_failed', 500);
            }

            return [
                'contents' => $contents,
                'mime' => 'application/pdf',
                'extension' => 'pdf',
                'filename' => $template['key'].'.pdf',
            ];
        } finally {
            $this->removeTempDir($tmpDir);
        }
    }

    /**
     * Build a UTF-8 XFDF XML document with strict XML 1.0 escaping and control-char stripping.
     *
     * @param  array<string, string>  $scalars
     */
    public function buildXfdf(array $scalars): string
    {
        $fieldsXml = '';
        foreach ($scalars as $name => $value) {
            $escapedName = $this->escapeXml($name);
            $escapedValue = $this->escapeXml($value);
            $fieldsXml .= "    <field name=\"{$escapedName}\"><value>{$escapedValue}</value></field>\n";
        }

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            ."<xfdf xmlns=\"http://ns.adobe.com/xfdf/\" xml:space=\"preserve\">\n"
            ."  <fields>\n"
            .$fieldsXml
            ."  </fields>\n"
            ."</xfdf>\n";
    }

    /**
     * @param  array{key: string, sourceType: string, disk: string, path: string, flatten?: bool, options?: array<string, mixed>}  $template
     */
    private function materializeTemplate(array $template, string $tmpDir): string
    {
        $safeRelative = DocumentTemplate::assertSafeTemplatePath($template['path']);
        $disk = Storage::disk($template['disk']);
        if (! $disk->exists($safeRelative)) {
            throw new FormBuilderException('PDF template file was not found on configured disk.', 'document_template_missing', 404);
        }

        $bytes = $disk->get($safeRelative);
        if (! is_string($bytes) || $bytes === '' || ! str_starts_with($bytes, '%PDF-')) {
            throw new FormBuilderException('Template file is not a valid PDF document.', 'unsupported_document_type', 422);
        }

        // Fixed basename prevents filenames starting with '-' from acting as pdftk flags.
        $target = $tmpDir.DIRECTORY_SEPARATOR.'template.pdf';
        if (file_put_contents($target, $bytes) === false) {
            throw new FormBuilderException('Failed to stage PDF template into temporary directory.', 'document_render_failed', 500);
        }

        return $target;
    }

    private function escapeXml(string $value): string
    {
        // Strip characters disallowed by XML 1.0 (keeping tab, LF, CR).
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        $normalized = is_string($clean) ? $clean : '';

        return htmlspecialchars($normalized, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function makeTempDir(): string
    {
        $base = function_exists('storage_path')
            ? storage_path('app/form-builder/tmp-docs')
            : sys_get_temp_dir().DIRECTORY_SEPARATOR.'fb-docs';

        $dir = $base.DIRECTORY_SEPARATOR.(string) Str::uuid();
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new FormBuilderException('Unable to create temporary directory for PDF processing.', 'document_render_failed', 500);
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

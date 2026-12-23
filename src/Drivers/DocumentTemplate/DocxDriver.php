<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\DocumentTemplate;

use Eidos\Forms\Contracts\DocumentTemplateDriverContract;
use Eidos\Forms\Documents\DocumentTemplate;
use Eidos\Forms\Exceptions\FormBuilderException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ReflectionClass;
use ZipArchive;

/**
 * Renders `.docx` templates using optional `phpoffice/phpword` behind `class_exists()`.
 *
 * Enforces:
 * - Rejection of macro-enabled templates (`.docm`, `.dotm`, `vbaProject.bin`, ActiveX).
 * - Zip-bomb, Zip-Slip, XXE (`<!DOCTYPE`/`<!ENTITY`), and external relationship guards.
 * - `Settings::setOutputEscapingEnabled(true)` before instantiating `TemplateProcessor`.
 * - Strictly local-disk image insertion with per-call temp directory cleanup in `finally`.
 */
final class DocxDriver implements DocumentTemplateDriverContract
{
    private const string TEMPLATE_PROCESSOR_CLASS = 'PhpOffice\\PhpWord\\TemplateProcessor';

    private const string SETTINGS_CLASS = 'PhpOffice\\PhpWord\\Settings';

    private const int MAX_SINGLE_ENTRY_BYTES = 20_971_520;

    private const int MAX_COMPRESSION_RATIO = 100;

    /** @var list<string> */
    private const array MACRO_EXTENSIONS = ['docm', 'dotm', 'xlsm', 'xltm', 'pptm', 'potm'];

    public function __construct(
        private readonly int $maxUncompressedBytes = 52_428_800,
        private readonly int $maxEntries = 1000,
    ) {}

    public function supports(array $template): bool
    {
        if (strtolower($template['sourceType']) !== 'docx') {
            return false;
        }

        $ext = strtolower(pathinfo($template['path'], PATHINFO_EXTENSION));
        if (in_array($ext, self::MACRO_EXTENSIONS, true)) {
            return false;
        }

        return $ext === 'docx';
    }

    public function inspect(array $template): array
    {
        $this->assertPhpWordInstalled();
        $this->assertSafeTemplateExtension($template['path']);

        $tmpDir = $this->makeTempDir();
        try {
            $docxPath = $this->materializeAndVerifyTemplate($template, $tmpDir);
            $processor = $this->createTemplateProcessor($docxPath);
            $variables = $this->invoke($processor, 'getVariables');

            if (! is_array($variables)) {
                return [];
            }

            $fields = [];
            foreach ($variables as $variable) {
                if (is_string($variable) && trim($variable) !== '') {
                    $fields[] = trim($variable);
                }
            }

            return array_values(array_unique($fields));
        } finally {
            $this->removeTempDir($tmpDir);
        }
    }

    public function render(array $template, array $data): array
    {
        $this->assertPhpWordInstalled();
        $this->assertSafeTemplateExtension($template['path']);

        $tmpDir = $this->makeTempDir();
        try {
            $docxPath = $this->materializeAndVerifyTemplate($template, $tmpDir);
            $processor = $this->createTemplateProcessor($docxPath);

            // Conditional blocks first so removed blocks do not leave dangling placeholders.
            foreach ($data['blocks'] ?? [] as $blockName => $enabled) {
                if ($enabled) {
                    $this->invoke($processor, 'cloneBlock', [$blockName, 1, true, false, null]);
                } else {
                    $this->invoke($processor, 'deleteBlock', [$blockName]);
                }
            }

            foreach ($data['loops'] ?? [] as $loopName => $rows) {
                if ($rows !== []) {
                    $firstRow = $rows[0];
                    $rowKeys = array_keys($firstRow);
                    $this->invoke($processor, 'cloneRowAndSetValues', [$this->resolveAnchorKey($loopName, $rowKeys), $rows]);
                } elseif (method_exists($processor, 'deleteRow')) {
                    $this->invoke($processor, 'deleteRow', [$loopName]);
                } else {
                    $this->invoke($processor, 'cloneRow', [$loopName, 0]);
                }
            }

            foreach ($data['scalars'] as $key => $value) {
                $this->invoke($processor, 'setValue', [$key, $value]);
            }

            $imageIndex = 0;
            foreach ($data['images'] ?? [] as $imageKey => $spec) {
                $imagePath = $this->stageLocalImage($spec, $tmpDir, ++$imageIndex);
                if ($imagePath === null) {
                    continue;
                }

                $imageOptions = ['path' => $imagePath];
                if (isset($spec['width']) && $spec['width'] > 0) {
                    $imageOptions['width'] = $spec['width'];
                }
                if (isset($spec['height']) && $spec['height'] > 0) {
                    $imageOptions['height'] = $spec['height'];
                }
                if (isset($imageOptions['width']) && ! isset($imageOptions['height'])) {
                    $imageOptions['ratio'] = true;
                }

                $this->invoke($processor, 'setImageValue', [$imageKey, $imageOptions]);
            }

            $outputPath = $tmpDir.DIRECTORY_SEPARATOR.'output.docx';
            $this->invoke($processor, 'saveAs', [$outputPath]);

            if (! is_file($outputPath)) {
                throw new FormBuilderException('DOCX template processor did not produce an output file.', 'document_render_failed', 500);
            }

            $contents = file_get_contents($outputPath);
            if ($contents === false || $contents === '' || ! str_starts_with($contents, "PK\x03\x04")) {
                throw new FormBuilderException('DOCX template processor produced an invalid archive.', 'document_render_failed', 500);
            }

            return [
                'contents' => $contents,
                'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'extension' => 'docx',
                'filename' => $template['key'].'.docx',
            ];
        } finally {
            $this->removeTempDir($tmpDir);
        }
    }

    /**
     * Validate an existing DOCX file on disk against macro payloads, zip bombs, Zip Slip, XXE, and external rels.
     *
     * @throws FormBuilderException
     */
    public function assertSafeDocxArchive(string $filePath): void
    {
        if (! class_exists(ZipArchive::class)) {
            throw new FormBuilderException('PHP ext-zip (ZipArchive) is required to validate DOCX templates.', 'document_driver_unavailable', 500);
        }

        $header = @file_get_contents($filePath, false, null, 0, 4);
        if (! is_string($header) || $header !== "PK\x03\x04") {
            throw new FormBuilderException('DOCX template is not a valid ZIP archive.', 'unsupported_document_type', 422);
        }

        $zip = new ZipArchive;
        $opened = $zip->open($filePath);
        if ($opened !== true) {
            throw new FormBuilderException('Unable to open DOCX template archive for security inspection.', 'unsupported_document_type', 422);
        }

        try {
            $entryCount = $zip->numFiles;
            if ($entryCount > $this->maxEntries) {
                throw new FormBuilderException('DOCX template exceeds the maximum allowed archive entry count.', 'document_too_large', 413);
            }

            $totalUncompressed = 0;
            for ($i = 0; $i < $entryCount; $i++) {
                $stat = $zip->statIndex($i);
                if (! is_array($stat)) {
                    throw new FormBuilderException('Unable to inspect DOCX archive entry metadata.', 'unsupported_document_type', 422);
                }

                $name = $stat['name'];
                if ($name === '' || str_contains($name, "\0") || str_contains($name, '\\') || str_starts_with($name, '/') || str_contains($name, '..')) {
                    throw new FormBuilderException('DOCX template contains an unsafe archive entry path.', 'unsupported_document_type', 422);
                }

                $lower = strtolower($name);
                if (
                    str_contains($lower, 'vbaproject.bin')
                    || str_contains($lower, 'vbadata.xml')
                    || str_contains($lower, 'macrosheet')
                    || str_contains($lower, 'activex/')
                ) {
                    throw new FormBuilderException('DOCX templates containing macros or ActiveX objects are forbidden.', 'unsupported_document_type', 422);
                }

                $size = $stat['size'];
                $compSize = $stat['comp_size'];
                if ($size > self::MAX_SINGLE_ENTRY_BYTES) {
                    throw new FormBuilderException('DOCX template entry exceeds maximum uncompressed size.', 'document_too_large', 413);
                }

                $totalUncompressed += $size;
                if ($totalUncompressed > $this->maxUncompressedBytes) {
                    throw new FormBuilderException('DOCX template exceeds maximum total uncompressed size.', 'document_too_large', 413);
                }

                if ($compSize > 0 && ($size / $compSize) > self::MAX_COMPRESSION_RATIO) {
                    throw new FormBuilderException('DOCX template failed zip-bomb compression ratio check.', 'document_too_large', 413);
                }

                if (str_ends_with($lower, '.xml') || str_ends_with($lower, '.rels')) {
                    $xmlContent = $this->readCappedZipEntry($zip, $i, self::MAX_SINGLE_ENTRY_BYTES);
                    if (preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $xmlContent) === 1) {
                        throw new FormBuilderException('DOCX template XML must not declare DTDs or external entities.', 'unsupported_document_type', 422);
                    }

                    if (str_ends_with($lower, '.rels') && preg_match('/TargetMode\s*=\s*["\']External["\']/i', $xmlContent) === 1) {
                        throw new FormBuilderException('DOCX templates with external relationships are forbidden.', 'unsupported_document_type', 422);
                    }
                }
            }
        } finally {
            $zip->close();
        }
    }

    private function readCappedZipEntry(ZipArchive $zip, int $index, int $maxBytes): string
    {
        $stream = $zip->getStreamIndex($index);
        if (! is_resource($stream)) {
            throw new FormBuilderException('Unable to read DOCX XML entry for inspection.', 'unsupported_document_type', 422);
        }

        try {
            $buffer = '';
            while (! feof($stream)) {
                $chunk = fread($stream, 65_536);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                if (strlen($buffer) + strlen($chunk) > $maxBytes) {
                    throw new FormBuilderException('DOCX XML entry exceeded maximum inspection size.', 'document_too_large', 413);
                }
                $buffer .= $chunk;
            }

            return $buffer;
        } finally {
            fclose($stream);
        }
    }

    private function assertSafeTemplateExtension(string $path): void
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, self::MACRO_EXTENSIONS, true)) {
            throw new FormBuilderException("Macro-enabled document template [{$path}] is forbidden.", 'unsupported_document_type', 422);
        }

        if ($ext !== 'docx') {
            throw new FormBuilderException("DOCX driver only supports .docx templates, got [.{$ext}].", 'unsupported_document_type', 422);
        }
    }

    private function assertPhpWordInstalled(): void
    {
        if (! class_exists(self::TEMPLATE_PROCESSOR_CLASS) || ! class_exists(self::SETTINGS_CLASS)) {
            throw new FormBuilderException(
                'The [phpoffice/phpword] package is not installed. Install it or configure a different document template driver.',
                'document_driver_unavailable',
                501,
            );
        }
    }

    private function createTemplateProcessor(string $docxPath): object
    {
        $escapingToggle = [self::SETTINGS_CLASS, 'setOutputEscapingEnabled'];
        if (! is_callable($escapingToggle)) {
            throw new FormBuilderException(
                'Installed phpoffice/phpword does not support Settings::setOutputEscapingEnabled().',
                'document_driver_unavailable',
                500,
            );
        }

        // Critical XSS/XML-injection guard: always escape substituted answer strings inside DOCX XML.
        $escapingToggle(true);

        return $this->instantiateClass(self::TEMPLATE_PROCESSOR_CLASS, $docxPath);
    }

    private function instantiateClass(string $className, mixed ...$args): object
    {
        if (! class_exists($className)) {
            throw new FormBuilderException(
                "Required class [{$className}] is not available.",
                'document_driver_unavailable',
                501,
            );
        }

        return (new ReflectionClass($className))->newInstance(...$args);
    }

    /**
     * @param  array{key: string, sourceType: string, disk: string, path: string, flatten?: bool, options?: array<string, mixed>}  $template
     */
    private function materializeAndVerifyTemplate(array $template, string $tmpDir): string
    {
        $safeRelative = DocumentTemplate::assertSafeTemplatePath($template['path']);
        $disk = Storage::disk($template['disk']);
        if (! $disk->exists($safeRelative)) {
            throw new FormBuilderException('DOCX template file was not found on configured disk.', 'document_template_missing', 404);
        }

        $bytes = $disk->get($safeRelative);
        if (! is_string($bytes) || $bytes === '') {
            throw new FormBuilderException('DOCX template file is empty or unreadable.', 'document_template_missing', 404);
        }

        $target = $tmpDir.DIRECTORY_SEPARATOR.'template.docx';
        if (file_put_contents($target, $bytes) === false) {
            throw new FormBuilderException('Failed to stage DOCX template into temporary directory.', 'document_render_failed', 500);
        }

        $this->assertSafeDocxArchive($target);

        return $target;
    }

    /**
     * @param  array{disk: string, path: string, width?: int|null, height?: int|null}  $spec
     */
    private function stageLocalImage(array $spec, string $tmpDir, int $index): ?string
    {
        $path = str_replace('\\', '/', trim($spec['path']));
        if ($path === '' || str_contains($path, "\0") || str_starts_with($path, '/') || str_contains($path, '..') || preg_match('/\A[a-z][a-z0-9+.-]*:/i', $path) === 1 || str_starts_with($path, '//')) {
            throw new FormBuilderException('Document images must reference safe local storage paths.', 'upload_invalid', 422);
        }

        $disk = Storage::disk($spec['disk']);
        if (! $disk->exists($path)) {
            return null;
        }

        $bytes = $disk->get($path);
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (! in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
            throw new FormBuilderException('Document image format is not supported.', 'unsupported_document_type', 422);
        }

        $target = $tmpDir.DIRECTORY_SEPARATOR."img-{$index}.{$ext}";
        if (file_put_contents($target, $bytes) === false) {
            throw new FormBuilderException('Failed to stage document image.', 'document_render_failed', 500);
        }

        return $target;
    }

    /**
     * @param  list<string>  $rowKeys
     */
    private function resolveAnchorKey(string $loopName, array $rowKeys): string
    {
        if (in_array($loopName, $rowKeys, true)) {
            return $loopName;
        }

        return $rowKeys[0] ?? $loopName;
    }

    /**
     * @param  list<mixed>  $arguments
     */
    private function invoke(object $target, string $method, array $arguments = []): mixed
    {
        $callback = [$target, $method];
        if (! is_callable($callback)) {
            throw new FormBuilderException(
                "DOCX driver method [{$method}] is not available on the installed PhpWord package.",
                'document_render_failed',
                500,
            );
        }

        return $callback(...$arguments);
    }

    private function makeTempDir(): string
    {
        $base = function_exists('storage_path')
            ? storage_path('app/form-builder/tmp-docs')
            : sys_get_temp_dir().DIRECTORY_SEPARATOR.'fb-docs';

        $dir = $base.DIRECTORY_SEPARATOR.(string) Str::uuid();
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new FormBuilderException('Unable to create temporary directory for DOCX processing.', 'document_render_failed', 500);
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

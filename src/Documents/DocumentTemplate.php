<?php

declare(strict_types=1);

namespace Eidos\Forms\Documents;

use Closure;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Notifications\NotificationTrigger;
use InvalidArgumentException;

final class DocumentTemplate
{
    private const string KEY_PATTERN = '/\A[A-Za-z0-9_][A-Za-z0-9_-]{0,63}\z/';

    /** @var list<string> */
    private const array FORBIDDEN_EXTENSIONS = ['docm', 'dotm', 'xlsm', 'xltm', 'pptm', 'potm'];

    private ?string $label = null;

    private string $sourceType = 'docx';

    private ?string $disk = null;

    private string $path = '';

    private bool $flatten = true;

    private string $outputFormat = 'pdf';

    private ?string $outputFilename = null;

    private ?string $outputDisk = null;

    private ?string $outputPathPattern = null;

    private bool $downloadableBySubmitter = false;

    private bool $regenerateOnEdit = false;

    /** @var array<string, DocumentValue|Closure|string> */
    private array $mappings = [];

    /** @var array<string, array{source: string, map: array<string, DocumentValue|Closure|string>}> */
    private array $loops = [];

    /** @var array<string, Closure(array<string, mixed>, FormSubmission): bool> */
    private array $blocks = [];

    /** @var array<string, array{path: string, width: int|null, height: int|null}> */
    private array $images = [];

    /** @var list<NotificationTrigger> */
    private array $triggers = [];

    /** @var (Closure(DocumentData, FormSubmission): DocumentData)|null */
    private ?Closure $beforeRenderHook = null;

    /** @var array<string, mixed> */
    private array $options = [];

    private function __construct(
        private readonly string $key,
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException("Invalid document template key [{$key}].");
        }
    }

    public static function make(string $key): self
    {
        return new self(trim($key));
    }

    public function label(string $label): self
    {
        $trimmed = trim($label);
        $this->label = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function docx(string $path, ?string $disk = null): self
    {
        $safe = self::assertSafeTemplatePath($path);
        $ext = strtolower(pathinfo($safe, PATHINFO_EXTENSION));
        if (in_array($ext, self::FORBIDDEN_EXTENSIONS, true)) {
            throw new InvalidArgumentException("Macro-enabled document template [{$safe}] is not allowed.");
        }
        if ($ext !== 'docx') {
            throw new InvalidArgumentException("DOCX template path [{$safe}] must use the .docx extension.");
        }

        $this->sourceType = 'docx';
        $this->path = $safe;
        $this->disk = $disk !== null && trim($disk) !== '' ? trim($disk) : $this->disk;
        $this->outputFormat = 'docx';

        return $this;
    }

    public function pdf(string $path, ?string $disk = null): self
    {
        $safe = self::assertSafeTemplatePath($path);
        $ext = strtolower(pathinfo($safe, PATHINFO_EXTENSION));
        if ($ext !== 'pdf') {
            throw new InvalidArgumentException("PDF template path [{$safe}] must use the .pdf extension.");
        }

        $this->sourceType = 'pdf';
        $this->path = $safe;
        $this->disk = $disk !== null && trim($disk) !== '' ? trim($disk) : $this->disk;
        $this->outputFormat = 'pdf';

        return $this;
    }

    /**
     * @param  array<string, DocumentValue|Closure|string>  $mappings
     */
    public function map(array $mappings): self
    {
        foreach ($mappings as $placeholder => $definition) {
            $name = trim($placeholder);
            if ($name === '' || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
                throw new InvalidArgumentException('Document placeholder name must be non-empty without control characters.');
            }

            $this->mappings[$name] = $definition;
        }

        return $this;
    }

    /**
     * Alias of `map()` intended for PDF AcroForm field names.
     *
     * @param  array<string, DocumentValue|Closure|string>  $fields
     */
    public function fields(array $fields): self
    {
        return $this->map($fields);
    }

    /**
     * @param  array<string, DocumentValue|Closure|string>  $map
     */
    public function loop(string $name, string $source, array $map): self
    {
        $cleanName = trim($name);
        $cleanSource = trim($source);
        if ($cleanName === '' || $cleanSource === '') {
            throw new InvalidArgumentException('Document loop name and source path must not be empty.');
        }

        $this->loops[$cleanName] = [
            'source' => $cleanSource,
            'map' => $map,
        ];

        return $this;
    }

    /**
     * @param  Closure(array<string, mixed>, FormSubmission): bool  $when
     */
    public function block(string $name, Closure $when): self
    {
        $cleanName = trim($name);
        if ($cleanName === '') {
            throw new InvalidArgumentException('Document block name must not be empty.');
        }

        $this->blocks[$cleanName] = $when;

        return $this;
    }

    public function image(string $name, string $fieldPath, ?int $width = null, ?int $height = null): self
    {
        $cleanName = trim($name);
        $cleanPath = trim($fieldPath);
        if ($cleanName === '' || $cleanPath === '') {
            throw new InvalidArgumentException('Document image placeholder and field path must not be empty.');
        }

        $this->images[$cleanName] = [
            'path' => $cleanPath,
            'width' => $width !== null && $width > 0 ? $width : null,
            'height' => $height !== null && $height > 0 ? $height : null,
        ];

        return $this;
    }

    public function flatten(bool $flatten = true): self
    {
        $this->flatten = $flatten;

        return $this;
    }

    public function output(string $format, ?string $filename = null): self
    {
        $normalized = strtolower(trim($format));
        if (! in_array($normalized, ['pdf', 'docx'], true)) {
            throw new InvalidArgumentException("Unsupported document output format [{$format}]. Expected 'pdf' or 'docx'.");
        }

        $this->outputFormat = $normalized;
        $this->outputFilename = $filename !== null && trim($filename) !== '' ? trim($filename) : null;

        return $this;
    }

    public function generateOn(NotificationTrigger ...$triggers): self
    {
        $this->triggers = array_values($triggers);

        return $this;
    }

    public function storeOn(string $disk, string $path): self
    {
        $cleanDisk = trim($disk);
        $cleanPath = trim($path);
        if ($cleanDisk === '') {
            throw new InvalidArgumentException('Document output disk must not be empty.');
        }

        self::assertSafePathPattern($cleanPath);

        $this->outputDisk = $cleanDisk;
        $this->outputPathPattern = $cleanPath;

        return $this;
    }

    public function downloadableBySubmitter(bool $allowed = true): self
    {
        $this->downloadableBySubmitter = $allowed;

        return $this;
    }

    public function regenerateOnEdit(bool $allowed = true): self
    {
        $this->regenerateOnEdit = $allowed;

        return $this;
    }

    /**
     * @param  Closure(DocumentData, FormSubmission): DocumentData  $callback
     */
    public function beforeRender(Closure $callback): self
    {
        $this->beforeRenderHook = $callback;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function options(array $options): self
    {
        $this->options = [...$this->options, ...$options];

        return $this;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->label ?? $this->key;
    }

    public function getSourceType(): string
    {
        return $this->sourceType;
    }

    public function getDisk(string $default = 'local'): string
    {
        return $this->disk ?? $default;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function shouldFlatten(): bool
    {
        return $this->flatten;
    }

    public function getOutputFormat(): string
    {
        return $this->outputFormat;
    }

    public function getOutputFilename(): ?string
    {
        return $this->outputFilename;
    }

    public function getOutputDisk(string $default = 'local'): string
    {
        return $this->outputDisk ?? $default;
    }

    public function getOutputPathPattern(): string
    {
        return $this->outputPathPattern ?? 'form-builder/documents/{tenant}/{reference}/{key}-{revision}.{ext}';
    }

    public function isDownloadableBySubmitter(): bool
    {
        return $this->downloadableBySubmitter;
    }

    public function shouldRegenerateOnEdit(): bool
    {
        return $this->regenerateOnEdit;
    }

    /**
     * @return array<string, DocumentValue|Closure|string>
     */
    public function getMappings(): array
    {
        return $this->mappings;
    }

    /**
     * @return array<string, array{source: string, map: array<string, DocumentValue|Closure|string>}>
     */
    public function getLoops(): array
    {
        return $this->loops;
    }

    /**
     * @return array<string, Closure(array<string, mixed>, FormSubmission): bool>
     */
    public function getBlocks(): array
    {
        return $this->blocks;
    }

    /**
     * @return array<string, array{path: string, width: int|null, height: int|null}>
     */
    public function getImages(): array
    {
        return $this->images;
    }

    /**
     * @return list<NotificationTrigger>
     */
    public function getTriggers(): array
    {
        if ($this->triggers === []) {
            return [NotificationTrigger::processed()];
        }

        return $this->triggers;
    }

    public function matchesTrigger(NotificationTrigger|string $trigger): bool
    {
        foreach ($this->getTriggers() as $configured) {
            if ($configured->matches($trigger)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return (Closure(DocumentData, FormSubmission): DocumentData)|null
     */
    public function getBeforeRenderHook(): ?Closure
    {
        return $this->beforeRenderHook;
    }

    /**
     * @return array{
     *     key: string,
     *     sourceType: string,
     *     disk: string,
     *     path: string,
     *     flatten: bool,
     *     options: array<string, mixed>,
     * }
     */
    public function toDriverTemplateArray(string $defaultDisk = 'local', string $templateDirectory = 'form-builder/templates'): array
    {
        $resolvedPath = $this->path;
        $dir = trim(str_replace('\\', '/', $templateDirectory), '/');
        if ($dir !== '' && ! str_starts_with($resolvedPath, $dir.'/')) {
            $resolvedPath = $dir.'/'.ltrim($resolvedPath, '/');
        }

        return [
            'key' => $this->key,
            'sourceType' => $this->sourceType,
            'disk' => $this->getDisk($defaultDisk),
            'path' => self::assertSafeTemplatePath($resolvedPath),
            'flatten' => $this->flatten,
            'options' => $this->options,
        ];
    }

    /**
     * Return all expected placeholder keys defined by scalar mappings, loops, blocks, and images.
     *
     * @return list<string>
     */
    public function mappedPlaceholderNames(): array
    {
        $names = array_keys($this->mappings);
        foreach ($this->loops as $loop) {
            foreach (array_keys($loop['map']) as $col) {
                $names[] = $col;
            }
        }
        foreach (array_keys($this->blocks) as $blockName) {
            $names[] = $blockName;
        }
        foreach (array_keys($this->images) as $imageName) {
            $names[] = $imageName;
        }

        return array_values(array_unique($names));
    }

    public static function assertSafeTemplatePath(string $path): string
    {
        $normalized = str_replace('\\', '/', trim($path));
        if ($normalized === '' || str_contains($normalized, "\0")) {
            throw new InvalidArgumentException('Template path must be a non-empty relative path without null bytes.');
        }

        if (str_starts_with($normalized, '/') || preg_match('/\A[A-Za-z]:\//', $normalized) === 1 || preg_match('/\A[a-z][a-z0-9+.-]*:\/\//i', $normalized) === 1) {
            throw new InvalidArgumentException("Template path [{$path}] must be a relative path within the template disk.");
        }

        $segments = explode('/', $normalized);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException("Template path [{$path}] must not contain traversal or empty segments.");
            }
        }

        $ext = strtolower(pathinfo($normalized, PATHINFO_EXTENSION));
        if (in_array($ext, self::FORBIDDEN_EXTENSIONS, true)) {
            throw new InvalidArgumentException("Macro-enabled template [{$path}] is forbidden.");
        }

        return implode('/', $segments);
    }

    public static function assertSafePathPattern(string $pattern): void
    {
        $normalized = str_replace('\\', '/', trim($pattern));
        if ($normalized === '' || str_contains($normalized, "\0") || str_contains($normalized, '..') || str_starts_with($normalized, '/')) {
            throw new InvalidArgumentException("Document output path pattern [{$pattern}] must be a safe relative path.");
        }
    }
}

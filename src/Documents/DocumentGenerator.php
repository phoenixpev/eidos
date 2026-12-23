<?php

declare(strict_types=1);

namespace Eidos\Forms\Documents;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\DocumentConverterContract;
use Eidos\Forms\Contracts\DocumentTemplateDriverContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Drivers\DocumentConverter\DocumentConverterManager;
use Eidos\Forms\Drivers\DocumentTemplate\DocumentTemplateManager;
use Eidos\Forms\Events\Documents\DocumentGenerated;
use Eidos\Forms\Events\Documents\DocumentGenerationFailed;
use Eidos\Forms\Events\Documents\DocumentGenerationStarted;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Jobs\GenerateDocumentJob;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Models\FormGeneratedDocument;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Notifications\AnswerPipingRenderer;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Orchestrates formatting, placeholder validation, rendering, optional format conversion,
 * private disk persistence, and event dispatch for template-generated documents.
 */
final class DocumentGenerator
{
    /** Strict canonical tenant segment rule for output paths (no `/`, `\`, `..`, NUL, or leading `_`). */
    private const string TENANT_SEGMENT_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9:.-]{0,63}\z/';

    private readonly Container $container;

    private readonly ConfigRepository $config;

    private bool $faking = false;

    /** @var list<array{templateKey: string, submissionId: string, documentId: string, data: DocumentData}> */
    private array $recorded = [];

    public function __construct(
        private readonly DocumentTemplateManager $templates,
        private readonly DocumentConverterManager $converters,
        ?ConfigRepository $config = null,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->config = $config ?? $this->container->make(ConfigRepository::class);
    }

    public function fake(bool $enabled = true): void
    {
        $this->faking = $enabled;
        if ($enabled) {
            $this->recorded = [];
        }
    }

    public function isFaking(): bool
    {
        return $this->faking;
    }

    /**
     * @return list<array{templateKey: string, submissionId: string, documentId: string, data: DocumentData}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    /**
     * Create a `pending` `form_generated_documents` row at `revision + 1` and queue `GenerateDocumentJob`.
     */
    public function enqueue(
        FormSubmission $submission,
        DocumentTemplate $template,
        ?string $envelopeId = null,
        string $kind = FormGeneratedDocument::KIND_TEMPLATE,
    ): FormGeneratedDocument {
        $this->assertEnabled();

        $document = $this->createPendingDocument($submission, $template, $envelopeId, $kind);

        $job = new GenerateDocumentJob(
            documentId: $document->id,
            submissionId: $submission->id,
            templateKey: $template->getKey(),
            revision: $document->revision,
            tenantId: $submission->tenant_id,
            envelopeId: $envelopeId,
        );

        $queue = $this->config->get('form-builder.documents.queue');
        if (is_string($queue) && trim($queue) !== '') {
            $job->onQueue(trim($queue));
        }

        /** @var BusDispatcher $bus */
        $bus = $this->container->make(BusDispatcher::class);
        $bus->dispatch($job);

        return $document;
    }

    /**
     * Synchronously create and generate a document revision (used for signing frozen/final documents).
     */
    public function generateSynchronously(
        AbstractForm $form,
        FormSubmission $submission,
        DocumentTemplate $template,
        ?string $envelopeId = null,
        string $kind = FormGeneratedDocument::KIND_TEMPLATE,
    ): FormGeneratedDocument {
        $this->assertEnabled();

        $document = $this->createPendingDocument($submission, $template, $envelopeId, $kind);

        return $this->generateForRecord($document, $form, $submission, $template);
    }

    /**
     * Build, validate, render, optionally convert, persist, and mark `completed` for an existing ledger record.
     */
    public function generateForRecord(
        FormGeneratedDocument $document,
        AbstractForm $form,
        FormSubmission $submission,
        DocumentTemplate $template,
    ): FormGeneratedDocument {
        $this->assertEnabled();
        $document->status = FormGeneratedDocument::STATUS_GENERATING;
        $document->attempts = $document->attempts + 1;
        $document->error = null;
        $document->save();

        Event::dispatch(new DocumentGenerationStarted(
            documentId: $document->id,
            submissionId: $submission->id,
            templateKey: $template->getKey(),
            revision: $document->revision,
            format: $template->getOutputFormat(),
            envelopeId: $document->envelope_id,
            tenantId: $document->tenant_id,
        ));

        try {
            $data = $this->buildData($form, $submission, $template);
            $beforeRender = $template->getBeforeRenderHook();
            if ($beforeRender !== null) {
                $data = $beforeRender($data, $submission);
            }

            $driverTemplate = $template->toDriverTemplateArray(
                defaultDisk: $this->defaultTemplateDisk(),
                templateDirectory: $this->defaultTemplateDirectory(),
            );

            $driverName = $this->faking ? 'fake' : $this->resolveDriverName($template->getSourceType());
            $driver = $this->templates->driver($driverName);
            if (! $driver instanceof DocumentTemplateDriverContract) {
                throw new FormBuilderException('Configured document template driver is invalid.', 'document_driver_invalid', 500);
            }

            if (! $this->faking && $this->config->get('form-builder.documents.strict_placeholders', true) === true) {
                $discovered = $driver->inspect($driverTemplate);
                $mapped = $template->mappedPlaceholderNames();
                $missing = array_values(array_diff($discovered, $mapped));
                if ($missing !== []) {
                    throw new FormBuilderException(
                        'Template contains unmapped placeholders: '.implode(', ', $missing),
                        'unmapped_document_placeholders',
                        422,
                        details: ['missing' => $missing],
                    );
                }
            }

            $renderedArray = $driver->render($driverTemplate, $data->toDriverArray());
            $generated = GeneratedDocument::fromArray($renderedArray);

            $targetFormat = $template->getOutputFormat();
            if (! $this->faking && strtolower($generated->extension) !== strtolower($targetFormat)) {
                $converter = $this->resolveConverter();
                $converted = $converter->convert($generated->toArray(), $targetFormat);
                $generated = GeneratedDocument::fromArray($converted);

                if (strtolower($generated->extension) !== strtolower($targetFormat)) {
                    throw new FormBuilderException(
                        "Document converter failed to produce requested [{$targetFormat}] output.",
                        'document_conversion_failed',
                        502,
                    );
                }
            }

            $disk = $template->getOutputDisk($this->defaultOutputDisk());
            $filename = $this->resolveFilename($template, $submission, $document->revision, $targetFormat);
            $storagePath = $this->resolveOutputPath($template, $submission, $document->revision, $targetFormat);
            $sha256 = $generated->sha256();
            $sizeBytes = $generated->sizeBytes();
            $now = CarbonImmutable::now('UTC');

            Storage::disk($disk)->put($storagePath, $generated->contents, ['visibility' => 'private']);

            $document->disk = $disk;
            $document->path = $storagePath;
            $document->filename = $filename;
            $document->mime = $this->mimeForFormat($targetFormat);
            $document->format = $targetFormat;
            $document->size_bytes = $sizeBytes;
            $document->sha256 = $sha256;
            $document->status = FormGeneratedDocument::STATUS_COMPLETED;
            $document->error = null;
            $document->generated_at = $now;
            $document->save();

            if ($this->faking) {
                $this->recorded[] = [
                    'templateKey' => $template->getKey(),
                    'submissionId' => $submission->id,
                    'documentId' => $document->id,
                    'data' => $data,
                ];
            }

            Event::dispatch(new DocumentGenerated(
                documentId: $document->id,
                submissionId: $submission->id,
                templateKey: $document->template_key,
                kind: $document->kind,
                revision: $document->revision,
                format: $document->format,
                sizeBytes: $sizeBytes,
                sha256: $sha256,
                generatedAt: $now->toIso8601String(),
                envelopeId: $document->envelope_id,
                tenantId: $document->tenant_id,
            ));

            Log::info('form_builder.documents.generated', [
                'document_id' => $document->id,
                'submission_id' => $submission->id,
                'template_key' => $document->template_key,
                'revision' => $document->revision,
                'format' => $document->format,
                'size_bytes' => $sizeBytes,
            ]);

            return $document;
        } catch (Throwable $exception) {
            $scrubValues = [];
            try {
                $rawPayload = $submission->getAttribute('payload');
                if (is_array($rawPayload)) {
                    $scrubValues = $rawPayload;
                }
            } catch (Throwable) {
                $scrubValues = [];
            }

            $errorCode = $exception instanceof FormBuilderException ? $exception->errorCode : 'document_generation_failed';
            if ($scrubValues === []) {
                $sanitizedError = $errorCode;
            } else {
                $sanitizedError = mb_substr(Redactor::scrub($exception->getMessage(), $scrubValues), 0, 2000, 'UTF-8');
                if ($sanitizedError === '') {
                    $sanitizedError = $errorCode;
                }
            }

            $document->status = FormGeneratedDocument::STATUS_FAILED;
            $document->error = $sanitizedError;
            $document->save();

            Log::warning('form_builder.documents.generation_failed', [
                'document_id' => $document->id,
                'submission_id' => $submission->id,
                'template_key' => $document->template_key,
                'revision' => $document->revision,
                'attempts' => $document->attempts,
                'error_code' => $errorCode,
            ]);

            Event::dispatch(new DocumentGenerationFailed(
                documentId: $document->id,
                submissionId: $submission->id,
                templateKey: $document->template_key,
                revision: $document->revision,
                format: $document->format,
                attempts: $document->attempts,
                errorCode: $errorCode,
                envelopeId: $document->envelope_id,
                tenantId: $document->tenant_id,
            ));

            throw $exception;
        }
    }

    /**
     * Build pre-formatted, redaction-enforced `DocumentData` for a submission and template.
     */
    public function buildData(AbstractForm $form, FormSubmission $submission, DocumentTemplate $template): DocumentData
    {
        $rawPayload = $submission->getAttribute('payload');
        /** @var array<string, mixed> $rawValues */
        $rawValues = is_array($rawPayload) ? $rawPayload : [];
        $cleaned = FieldEncryption::stripMarkers($rawValues);
        /** @var array<string, mixed> $values */
        $values = is_array($cleaned) ? $cleaned : [];

        $rawDisplay = $submission->getAttribute('display_snapshot');
        /** @var array<string, mixed> $displaySnapshot */
        $displaySnapshot = is_array($rawDisplay) ? $rawDisplay : [];

        $metadata = AnswerPipingRenderer::collectFieldMetadata($form, recipient: null);
        $protectedPaths = array_values(array_unique([
            ...$metadata['encrypted'],
            ...$metadata['redacted'],
        ]));

        $submissionVars = [
            'reference' => $submission->reference,
            'status' => $submission->status,
            'status_label' => Str::headline($submission->status),
            'submitted_at' => $submission->submitted_at?->setTimezone('UTC')->toIso8601String() ?? '',
            'form_label' => Str::headline($form->id()),
            'form_key' => $form->id(),
        ];

        $locale = $submission->locale ?? 'en';
        $scalars = [];

        foreach ($template->getMappings() as $placeholder => $definition) {
            $scalars[$placeholder] = $this->resolveMappedValue(
                definition: $definition,
                values: $values,
                displaySnapshot: $displaySnapshot,
                submission: $submission,
                submissionVars: $submissionVars,
                protectedPaths: $protectedPaths,
                locale: $locale,
            );
        }

        $loops = [];
        foreach ($template->getLoops() as $loopName => $loopConfig) {
            $rawRows = PathResolver::get($values, $loopConfig['source']);
            $loopRows = [];
            if (is_array($rawRows)) {
                foreach ($rawRows as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $rowValues */
                    $rowValues = $row;
                    $rowDisplay = PathResolver::get($displaySnapshot, $loopConfig['source'].'.'.$rowIndex);
                    /** @var array<string, mixed> $typedRowDisplay */
                    $typedRowDisplay = is_array($rowDisplay) ? $rowDisplay : [];

                    $mappedRow = [];
                    foreach ($loopConfig['map'] as $colKey => $colDef) {
                        $mappedRow[$colKey] = $this->resolveMappedValue(
                            definition: $colDef,
                            values: $rowValues,
                            displaySnapshot: $typedRowDisplay,
                            submission: $submission,
                            submissionVars: $submissionVars,
                            protectedPaths: $protectedPaths,
                            locale: $locale,
                            pathPrefix: $loopConfig['source'].'.'.$rowIndex,
                        );
                    }
                    $loopRows[] = $mappedRow;
                }
            }
            $loops[$loopName] = $loopRows;
        }

        $blocks = [];
        foreach ($template->getBlocks() as $blockName => $predicate) {
            $blocks[$blockName] = (bool) $predicate($values, $submission);
        }

        $images = [];
        $schemaNodes = $form->resolvedSchema();
        $tenantId = TenantContext::normalize($submission->tenant_id);
        foreach ($template->getImages() as $imageName => $imageSpec) {
            $rawImage = PathResolver::get($values, $imageSpec['path']);
            $allowedDisk = $this->resolveAllowedUploadDisk($schemaNodes, $imageSpec['path']);
            $resolvedImage = $this->resolveLocalImage($rawImage, $allowedDisk, $tenantId, $imageSpec['width'], $imageSpec['height']);
            if ($resolvedImage !== null) {
                $images[$imageName] = $resolvedImage;
            }
        }

        return new DocumentData(
            scalars: $scalars,
            loops: $loops,
            images: $images,
            blocks: $blocks,
        );
    }

    public function resolveTemplate(AbstractForm $form, string $templateKey): ?DocumentTemplate
    {
        $docs = $this->resolveDocumentsConfig($form->getConfig());
        if ($docs === null) {
            return null;
        }

        foreach ($docs as $doc) {
            if ($doc instanceof DocumentTemplate && $doc->getKey() === $templateKey) {
                return $doc;
            }
        }

        return null;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function resolveDocumentsConfig(object $config): ?array
    {
        if (! method_exists($config, 'getDocuments')) {
            return null;
        }

        $docs = $config->getDocuments();

        return is_array($docs) ? $docs : null;
    }

    public function resolveOutputPath(DocumentTemplate $template, FormSubmission $submission, int $revision, string $format): string
    {
        $pattern = $template->getOutputPathPattern();
        DocumentTemplate::assertSafePathPattern($pattern);

        $tenantSegment = $this->canonicalTenantSegment($submission->tenant_id);
        $safeReference = $this->sanitizeSegment($submission->reference);
        $safeKey = $this->sanitizeSegment($template->getKey());
        $safeExt = $this->sanitizeSegment(strtolower($format));

        $replaced = str_replace(
            ['{tenant}', '{reference}', '{key}', '{revision}', '{ext}', '{submission}'],
            [$tenantSegment, $safeReference, $safeKey, (string) $revision, $safeExt, $this->sanitizeSegment($submission->id)],
            $pattern,
        );

        $normalized = str_replace('\\', '/', trim($replaced));
        if ($normalized === '' || str_contains($normalized, "\0") || str_contains($normalized, '..') || str_starts_with($normalized, '/')) {
            throw new InvalidArgumentException("Resolved document output path [{$replaced}] is unsafe.");
        }

        return $normalized;
    }

    public function resolveFilename(DocumentTemplate $template, FormSubmission $submission, int $revision, string $format): string
    {
        $pattern = $template->getOutputFilename() ?? '{key}-{reference}.{ext}';
        $replaced = str_replace(
            ['{reference}', '{key}', '{revision}', '{ext}'],
            [$submission->reference, $template->getKey(), (string) $revision, strtolower($format)],
            $pattern,
        );

        $sanitized = preg_replace('/[^\x20-\x7E]+|[\/\\\\";:*?<>|]+/', '-', $replaced);
        $trimmed = is_string($sanitized) ? trim($sanitized, ' .-') : '';
        if ($trimmed === '') {
            $trimmed = $template->getKey().'-'.$submission->reference;
        }

        $suffix = '.'.strtolower($format);

        return str_ends_with(strtolower($trimmed), $suffix) ? $trimmed : $trimmed.$suffix;
    }

    public function signedDownloadUrl(FormGeneratedDocument $document, string $formKey, ?int $ttlMinutes = null): string
    {
        $effectiveTtl = $ttlMinutes !== null && $ttlMinutes > 0
            ? $ttlMinutes
            : $this->positiveIntConfig('form-builder.documents.download.link_ttl_minutes', 60);

        return URL::temporarySignedRoute(
            'form-builder.documents.download',
            CarbonImmutable::now('UTC')->addMinutes($effectiveTtl),
            [
                'formKey' => $formKey,
                'document' => $document->id,
            ],
        );
    }

    /**
     * Validate tenant ID for output path interpolation (`^[A-Za-z0-9][A-Za-z0-9:.-]{0,63}$`, no `..`, no leading `_`).
     */
    public function canonicalTenantSegment(?string $tenantId): string
    {
        if ($tenantId === null || trim($tenantId) === '') {
            return 'global';
        }

        $trimmed = trim($tenantId);
        if (str_contains($trimmed, '..') || str_contains($trimmed, "\0") || preg_match(self::TENANT_SEGMENT_PATTERN, $trimmed) !== 1) {
            throw new InvalidArgumentException("Tenant identifier [{$tenantId}] is invalid for document output path interpolation.");
        }

        return $trimmed;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $displaySnapshot
     * @param  array<string, mixed>  $submissionVars
     * @param  list<string>  $protectedPaths
     */
    private function resolveMappedValue(
        DocumentValue|Closure|string $definition,
        array $values,
        array $displaySnapshot,
        FormSubmission $submission,
        array $submissionVars,
        array $protectedPaths,
        string $locale,
        ?string $pathPrefix = null,
    ): string {
        if ($definition instanceof Closure) {
            $result = $definition($values, $submission);

            return DocumentValue::stringify($result);
        }

        if ($definition instanceof DocumentValue) {
            $effectivePath = $pathPrefix !== null && $definition->path !== ''
                ? $pathPrefix.'.'.$definition->path
                : $definition->path;

            if (! $definition->allowsSensitive() && $this->isProtectedPath($effectivePath, $protectedPaths)) {
                return Redactor::MASK;
            }

            return $definition->format($values, $displaySnapshot, $submission, $locale);
        }

        $trimmed = trim($definition);
        if (str_starts_with($trimmed, '$submission.')) {
            $varKey = substr($trimmed, strlen('$submission.'));

            return DocumentValue::stringify($submissionVars[$varKey] ?? '');
        }

        if (str_contains($definition, '{{')) {
            return AnswerPipingRenderer::render(
                template: $definition,
                values: $values,
                sink: AnswerPipingRenderer::SINK_PLAIN,
                submissionVars: $submissionVars,
                displaySnapshot: $displaySnapshot,
                redactedPaths: $protectedPaths,
                locale: $locale,
            );
        }

        $effectivePath = $pathPrefix !== null && $trimmed !== ''
            ? $pathPrefix.'.'.$trimmed
            : $trimmed;

        if ($this->isProtectedPath($effectivePath, $protectedPaths)) {
            return Redactor::MASK;
        }

        $raw = PathResolver::get($values, $trimmed);

        return DocumentValue::stringify($raw);
    }

    /**
     * Resolve and validate a local image reference strictly against the field's configured
     * upload disk and active tenant path prefix (SEC-014 defense-in-depth).
     *
     * @return array{disk: string, path: string, width?: int|null, height?: int|null}|null
     */
    private function resolveLocalImage(mixed $raw, string $allowedDisk, ?string $tenantId, ?int $width, ?int $height): ?array
    {
        $disk = $allowedDisk;
        $path = null;

        if (is_array($raw)) {
            if (isset($raw['disk']) && is_string($raw['disk']) && trim($raw['disk']) !== '') {
                $requestedDisk = trim($raw['disk']);
                if (! hash_equals($allowedDisk, $requestedDisk)) {
                    throw new InvalidArgumentException("Document image disk [{$requestedDisk}] is not allowed for this field.");
                }
                $disk = $allowedDisk;
            }
            if (isset($raw['path']) && is_string($raw['path'])) {
                $path = trim($raw['path']);
            }
        } elseif (is_string($raw)) {
            $path = trim($raw);
        }

        if ($path === null || $path === '') {
            return null;
        }

        // Explicitly reject remote URLs, stream wrappers, and data URIs — local disk paths only.
        if (preg_match('/\A[a-z][a-z0-9+.-]*:/i', $path) === 1 || str_starts_with($path, '//')) {
            throw new InvalidArgumentException('Document images must reference local storage disk paths; remote URLs and URIs are forbidden.');
        }

        $normalized = str_replace('\\', '/', $path);
        if (str_contains($normalized, "\0") || str_starts_with($normalized, '/') || str_contains($normalized, '..')) {
            throw new InvalidArgumentException("Document image path [{$path}] is unsafe.");
        }

        $this->assertPathMatchesTenantPrefix($normalized, $tenantId);

        $diskDriver = $this->config->get("filesystems.disks.{$disk}.driver");
        if (is_string($diskDriver) && strtolower($diskDriver) !== 'local') {
            throw new InvalidArgumentException("Document image disk [{$disk}] must use the local driver.");
        }

        return [
            'disk' => $disk,
            'path' => $normalized,
            'width' => $width,
            'height' => $height,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    private function resolveAllowedUploadDisk(array $nodes, string $fieldPath): string
    {
        $fieldDisk = $this->findFieldUploadDisk($nodes, $fieldPath, null);
        if ($fieldDisk !== null && $fieldDisk !== '') {
            return $fieldDisk;
        }

        foreach (['form-builder.uploads.disk', 'form-builder.uploads.temp_disk', 'filesystems.default'] as $key) {
            $configured = $this->config->get($key);
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return 'local';
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    private function findFieldUploadDisk(array $nodes, string $targetPath, ?string $prefix): ?string
    {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                foreach ($node->getBlocks() as $block) {
                    $found = $this->findFieldUploadDisk($block->getSchema(), $targetPath, "{$containerPath}.{$block->getType()}.{$node->getDataKey()}");
                    if ($found !== null) {
                        return $found;
                    }
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $found = $this->findFieldUploadDisk([...$node->getChildren(), ...$node->getPivotSchema()], $targetPath, "{$containerPath}.*");
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;
                $found = $this->findFieldUploadDisk($node->getChildren(), $targetPath, $nextPrefix);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if (! $node instanceof FileUpload) {
                continue;
            }

            $fullPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            if ($fullPath === $targetPath || preg_replace('/\.\d+(?=\.|\z)/', '.*', $targetPath) === $fullPath) {
                $disk = $node->getDisk();

                return is_string($disk) && trim($disk) !== '' ? trim($disk) : null;
            }
        }

        return null;
    }

    private function assertPathMatchesTenantPrefix(string $normalizedPath, ?string $tenantId): void
    {
        $segments = explode('/', $normalizedPath);
        array_pop($segments);

        if ($tenantId === null) {
            foreach ($segments as $segment) {
                if (preg_match('/\At_[0-9a-f]{24}\z/i', $segment) === 1) {
                    throw new InvalidArgumentException("Document image path [{$normalizedPath}] references a tenant-scoped directory.");
                }
            }

            return;
        }

        $tenantSegment = TenantContext::pathSegment($tenantId);
        $hasActiveTenantPrefix = ($segments[0] ?? null) === $tenantId
            || ($tenantSegment !== null && in_array($tenantSegment, $segments, true));

        if (! $hasActiveTenantPrefix) {
            throw new InvalidArgumentException("Document image path [{$normalizedPath}] is outside the active tenant prefix.");
        }

        foreach ($segments as $segment) {
            if (
                preg_match('/\At_[0-9a-f]{24}\z/i', $segment) === 1
                && ($tenantSegment === null || ! hash_equals(strtolower($tenantSegment), strtolower($segment)))
            ) {
                throw new InvalidArgumentException("Document image path [{$normalizedPath}] references a different tenant prefix.");
            }
        }
    }

    /**
     * @param  list<string>  $protectedPaths
     */
    private function isProtectedPath(string $path, array $protectedPaths): bool
    {
        if ($path === '' || $protectedPaths === []) {
            return false;
        }

        if (in_array($path, $protectedPaths, true)) {
            return true;
        }

        $wildcard = preg_replace('/(?<=\.)\d+(?=\.|$)/', '*', $path);

        return is_string($wildcard) && in_array($wildcard, $protectedPaths, true);
    }

    private function assertEnabled(): void
    {
        if ($this->config->get('form-builder.documents.enabled', false) !== true) {
            throw new FormBuilderException('Document generation is disabled.', 'documents_disabled', 403);
        }
    }

    private function createPendingDocument(
        FormSubmission $submission,
        DocumentTemplate $template,
        ?string $envelopeId,
        string $kind,
    ): FormGeneratedDocument {
        $format = $template->getOutputFormat();
        $mime = $this->mimeForFormat($format);
        $disk = $template->getOutputDisk($this->defaultOutputDisk());
        $connection = $submission->getConnection();

        $maxAttempts = 3;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                /** @var FormGeneratedDocument $created */
                $created = $connection->transaction(function () use ($submission, $template, $envelopeId, $kind, $format, $mime, $disk): FormGeneratedDocument {
                    // Serialize revision allocation against the parent submission row to prevent duplicate revisions.
                    FormSubmission::query()
                        ->withoutTenantScope()
                        ->whereKey($submission->id)
                        ->lockForUpdate()
                        ->first(['id']);

                    $nextRevision = $this->nextRevision($submission->id, $template->getKey());
                    $filename = $this->resolveFilename($template, $submission, $nextRevision, $format);

                    $document = new FormGeneratedDocument;
                    $document->fill([
                        'tenant_id' => $submission->tenant_id,
                        'submission_id' => $submission->id,
                        'envelope_id' => $envelopeId,
                        'template_key' => $template->getKey(),
                        'kind' => $kind,
                        'revision' => $nextRevision,
                        'format' => $format,
                        'disk' => $disk,
                        'path' => null,
                        'filename' => $filename,
                        'mime' => $mime,
                        'schema_hash' => $submission->schema_hash !== '' ? $submission->schema_hash : null,
                        'status' => FormGeneratedDocument::STATUS_PENDING,
                        'attempts' => 0,
                    ]);
                    $document->save();

                    return $document;
                });

                return $created;
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === $maxAttempts) {
                    throw $exception;
                }
            }
        }

        throw new FormBuilderException('Unable to allocate document revision.', 'document_revision_conflict', 409);
    }

    private function nextRevision(string $submissionId, string $templateKey): int
    {
        $max = FormGeneratedDocument::query()
            ->withoutTenantScope()
            ->where('submission_id', $submissionId)
            ->where('template_key', $templateKey)
            ->max('revision');

        return is_numeric($max) ? ((int) $max) + 1 : 1;
    }

    private function resolveDriverName(string $sourceType): string
    {
        $map = $this->config->get('form-builder.documents.driver_map', [
            'pdf' => 'pdf_acroform',
            'docx' => 'docx',
        ]);

        if (is_array($map)) {
            $mapped = $map[strtolower($sourceType)] ?? null;
            if (is_string($mapped) && trim($mapped) !== '') {
                return trim($mapped);
            }
        }

        return strtolower($sourceType) === 'pdf' ? 'pdf_acroform' : 'docx';
    }

    private function resolveConverter(): DocumentConverterContract
    {
        $name = $this->config->get('form-builder.documents.converter', 'null');
        $driverName = is_string($name) && trim($name) !== '' ? trim($name) : 'null';
        $converter = $this->converters->driver($driverName);
        if (! $converter instanceof DocumentConverterContract) {
            throw new FormBuilderException('Configured document converter is invalid.', 'document_converter_invalid', 500);
        }

        return $converter;
    }

    private function sanitizeSegment(string $value): string
    {
        $clean = preg_replace('/[^A-Za-z0-9._-]+/', '-', trim($value));
        $trimmed = is_string($clean) ? trim($clean, '.-_') : '';

        return $trimmed !== '' ? $trimmed : 'doc';
    }

    private function mimeForFormat(string $format): string
    {
        return match (strtolower($format)) {
            'pdf' => 'application/pdf',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            default => 'application/octet-stream',
        };
    }

    private function defaultTemplateDisk(): string
    {
        $disk = $this->config->get('form-builder.documents.template_disk', 'local');

        return is_string($disk) && trim($disk) !== '' ? trim($disk) : 'local';
    }

    private function defaultTemplateDirectory(): string
    {
        $dir = $this->config->get('form-builder.documents.template_directory', 'form-builder/templates');

        return is_string($dir) ? trim($dir, '/\\') : 'form-builder/templates';
    }

    private function defaultOutputDisk(): string
    {
        $disk = $this->config->get('form-builder.documents.output_disk', 'local');

        return is_string($disk) && trim($disk) !== '' ? trim($disk) : 'local';
    }

    private function positiveIntConfig(string $key, int $default): int
    {
        $raw = $this->config->get($key, $default);
        if (is_int($raw) && $raw > 0) {
            return $raw;
        }

        if (is_numeric($raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        return $default;
    }
}

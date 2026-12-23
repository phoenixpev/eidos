<?php

declare(strict_types=1);

namespace Eidos\Forms\Media;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\AnnotationRendererContract;
use Eidos\Forms\Contracts\TempUploadRepositoryContract;
use Eidos\Forms\Enums\ScanStatus;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Events\AnnotationRenderFailed;
use Eidos\Forms\Events\ImageAnnotated;
use Eidos\Forms\Exceptions\AnnotationRenderFailedException;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Persistence\FormTransactionManager;
use Eidos\Forms\Persistence\TempUploadLedger;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Validation\Rules\ValidAnnotationLayer;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class AnnotationRenderer
{
    private readonly Container $container;

    public function __construct(
        ?Container $container = null,
        private readonly ?AnnotationRendererContract $renderer = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * Render annotations onto a clean TempUpload image, cache by `annotation_layer_sha256`,
     * and delete the original when `$redactOriginal` is true and blur/redact shapes are present.
     *
     * @param  array<string, mixed>  $layer
     * @return array{
     *     derived: TempUpload,
     *     token: string,
     *     originalDeleted: bool,
     *     reused: bool,
     *     shapeCounts: array<string, int>,
     *     redacted: bool,
     * }
     */
    public function annotate(
        TempUpload $original,
        array $layer,
        bool $redactOriginal = false,
        ?string $format = null,
        ?float $quality = null,
        ?string $fontPath = null,
        ?TempUploadRepositoryContract $ledger = null,
        ?FormTransactionManager $transactions = null,
    ): array {
        $isPermittedUploaded = $original->status === TempUploadStatus::Uploaded
            && $original->scan_status === ScanStatus::Skipped->value;

        if ($original->status !== TempUploadStatus::Clean && ! $isPermittedUploaded) {
            throw AnnotationRenderFailedException::invalidImage('Annotations can only be rendered on clean uploads.');
        }

        $effectiveLedger = $ledger ?? $this->resolveLedger();
        $activeTransactions = $transactions !== null && $transactions->isActive() ? $transactions : null;
        $layerSha256 = ValidAnnotationLayer::layerSha256($layer);
        $hasDestructive = ValidAnnotationLayer::hasDestructiveShapes($layer);

        // Idempotent reuse: if an identical layer was already rendered for this original, reuse it.
        $existing = $this->findCachedVariant($original, $layerSha256, $effectiveLedger);
        if ($existing instanceof TempUpload) {
            $originalDeleted = false;
            if ($redactOriginal && $hasDestructive) {
                if ($activeTransactions !== null) {
                    $activeTransactions->afterCommit(function () use ($original, $effectiveLedger): void {
                        $this->deleteOriginal($original, $effectiveLedger);
                    });
                } else {
                    $originalDeleted = $this->deleteOriginal($original, $effectiveLedger);
                }
            }

            return [
                'derived' => $existing,
                'token' => 'tmp_'.pathinfo($existing->path, PATHINFO_FILENAME),
                'originalDeleted' => $originalDeleted,
                'reused' => true,
                'shapeCounts' => $this->extractShapeCounts($existing, $layer),
                'redacted' => $hasDestructive,
            ];
        }

        $effectiveFormat = $format ?? $this->defaultFormat();
        $effectiveQuality = $quality ?? $this->defaultQuality();
        $effectiveFontPath = $fontPath ?? $this->defaultFontPath();

        $localSourcePath = tempnam(sys_get_temp_dir(), 'fbannsrc_');
        if ($localSourcePath === false) {
            throw AnnotationRenderFailedException::renderError('temp_allocation_failed', 'Failed to allocate temp source file.');
        }

        $renderedPath = null;

        try {
            $this->copyToLocalFile($original, $localSourcePath);

            try {
                $rendered = $this->resolveRenderer()->render(
                    sourcePath: $localSourcePath,
                    layer: $layer,
                    format: $effectiveFormat,
                    quality: $effectiveQuality,
                    fontPath: $effectiveFontPath,
                );
            } catch (AnnotationRenderFailedException $exception) {
                $this->dispatchEvent(new AnnotationRenderFailed(
                    uploadId: $original->id,
                    formKey: $original->form_key,
                    fieldPath: $original->field_path,
                    tenantId: $original->tenant_id,
                    reason: $exception->reason,
                ));

                throw $exception;
            } catch (Throwable $exception) {
                $this->dispatchEvent(new AnnotationRenderFailed(
                    uploadId: $original->id,
                    formKey: $original->form_key,
                    fieldPath: $original->field_path,
                    tenantId: $original->tenant_id,
                    reason: 'render_failed',
                ));

                throw AnnotationRenderFailedException::renderError('render_failed', 'Annotation rendering failed.', $exception);
            }

            $renderedPath = $rendered['path'];
            $renderedSha256 = hash_file('sha256', $renderedPath);
            if (! is_string($renderedSha256) || strlen($renderedSha256) !== 64) {
                throw AnnotationRenderFailedException::renderError('checksum_failed', 'Failed to hash annotated output.');
            }

            $uuid = Str::uuid()->toString();
            $token = 'tmp_'.$uuid;
            $baseDir = trim(dirname(str_replace('\\', '/', $original->path)), '/');
            if ($baseDir === '' || $baseDir === '.') {
                $tenantSegment = TenantContext::pathSegment($original->tenant_id);
                $baseDir = $tenantSegment !== null ? "form-builder/tmp/{$tenantSegment}" : 'form-builder/tmp';
            }

            $targetPath = "{$baseDir}/{$uuid}.{$rendered['extension']}";
            $sidecarPath = "{$baseDir}/{$uuid}.meta.json";

            $readHandle = @fopen($renderedPath, 'rb');
            if ($readHandle === false) {
                throw AnnotationRenderFailedException::renderError('output_read_failed', 'Failed to read rendered annotation output.');
            }

            try {
                $stored = Storage::disk($original->disk)->writeStream($targetPath, $readHandle);
            } finally {
                if (is_resource($readHandle)) {
                    fclose($readHandle);
                }
            }

            if (! $stored) {
                throw AnnotationRenderFailedException::renderError('storage_write_failed', 'Failed to persist annotated image.');
            }

            if ($activeTransactions !== null) {
                $activeTransactions->trackFile($original->disk, $targetPath, $original->form_key);
            }

            $sidecar = [
                'token' => $token,
                'disk' => $original->disk,
                'tenantId' => $original->tenant_id,
                'formId' => $original->form_key,
                'fieldPath' => $original->field_path,
                'mime' => $rendered['mime'],
                'size' => $rendered['size'],
                'width' => $rendered['width'],
                'height' => $rendered['height'],
                'storedPath' => $targetPath,
                'checksumSha256' => strtolower($renderedSha256),
                'variant' => 'annotated',
                'derivedFromId' => $original->id,
                'createdAt' => CarbonImmutable::now('UTC')->format(DATE_ATOM),
            ];

            try {
                Storage::disk($original->disk)->put($sidecarPath, json_encode($sidecar, JSON_THROW_ON_ERROR));
            } catch (Throwable $exception) {
                if ($activeTransactions === null) {
                    $this->safeDelete($original->disk, $targetPath);
                }

                throw $exception;
            }

            if ($activeTransactions !== null) {
                $activeTransactions->trackFile($original->disk, $sidecarPath, $original->form_key);
            }

            $derived = new TempUpload;
            if ($effectiveLedger instanceof TempUploadLedger) {
                $derived->setTable($effectiveLedger->tableName());
            }

            $derived->tenant_id = $original->tenant_id;
            $derived->token_hash = hash('sha256', $token);
            $derived->form_key = $original->form_key;
            $derived->field_path = $original->field_path;
            $derived->owner_key_hash = $original->owner_key_hash;
            $derived->status = $isPermittedUploaded ? TempUploadStatus::Uploaded : TempUploadStatus::Clean;
            $derived->transport = $original->transport;
            $derived->disk = $original->disk;
            $derived->path = $targetPath;
            $derived->original_name = $original->original_name;
            $derived->client_mime = $rendered['mime'];
            $derived->detected_mime = $rendered['mime'];
            $derived->extension = substr($rendered['extension'], 0, 16);
            $derived->size = $rendered['size'];
            $derived->checksum_sha256 = strtolower($renderedSha256);
            $derived->variant = 'annotated';
            $derived->derived_from_id = $original->id;
            $derived->scan_driver = $original->scan_driver;
            $derived->scan_status = $isPermittedUploaded ? ScanStatus::Skipped->value : ScanStatus::Clean->value;
            $derived->scan_attempts = 0;
            $derived->scanned_at = $isPermittedUploaded ? null : CarbonImmutable::now('UTC');
            $derived->meta = [
                'width' => $rendered['width'],
                'height' => $rendered['height'],
                'annotation_layer_sha256' => $layerSha256,
                'shape_counts' => $rendered['shapeCounts'],
                'redacted' => $rendered['redacted'],
            ];
            $derived->expires_at = $original->expires_at;

            try {
                $derived->save();
            } catch (Throwable $exception) {
                if ($activeTransactions === null) {
                    $this->safeDelete($original->disk, $targetPath);
                    $this->safeDelete($original->disk, $sidecarPath);
                }

                throw $exception;
            }

            $originalDeleted = false;
            if ($redactOriginal && $rendered['redacted']) {
                if ($activeTransactions !== null) {
                    $activeTransactions->afterCommit(function () use ($original, $effectiveLedger): void {
                        $this->deleteOriginal($original, $effectiveLedger);
                    });
                } else {
                    $originalDeleted = $this->deleteOriginal($original, $effectiveLedger);
                }
            }

            $this->dispatchEvent(new ImageAnnotated(
                uploadId: $original->id,
                derivedUploadId: $derived->id,
                formKey: $original->form_key,
                fieldPath: $original->field_path,
                tenantId: $original->tenant_id,
                shapeCounts: $rendered['shapeCounts'],
                redacted: $rendered['redacted'],
            ));

            return [
                'derived' => $derived,
                'token' => $token,
                'originalDeleted' => $originalDeleted,
                'reused' => false,
                'shapeCounts' => $rendered['shapeCounts'],
                'redacted' => $rendered['redacted'],
            ];
        } finally {
            // Every file handle is closed before unlinking temp files (Windows safety).
            if (is_file($localSourcePath)) {
                @unlink($localSourcePath);
            }
            if ($renderedPath !== null && is_file($renderedPath)) {
                @unlink($renderedPath);
            }
        }
    }

    public function resolveRenderer(): AnnotationRendererContract
    {
        if ($this->renderer !== null) {
            return $this->renderer;
        }

        $configured = $this->readConfig('form-builder.image_annotation.renderer', 'gd');
        $maxPixels = $this->positiveInt($this->readConfig('form-builder.image_annotation.max_pixels', GdAnnotationRenderer::DEFAULT_MAX_PIXELS), GdAnnotationRenderer::DEFAULT_MAX_PIXELS);
        $maxDimension = $this->positiveInt($this->readConfig('form-builder.image_annotation.max_dimension', GdAnnotationRenderer::DEFAULT_MAX_DIMENSION), GdAnnotationRenderer::DEFAULT_MAX_DIMENSION);
        $maxBlurPixels = $this->positiveInt($this->readConfig('form-builder.image_annotation.max_blur_pixels', GdAnnotationRenderer::DEFAULT_MAX_BLUR_PIXELS), GdAnnotationRenderer::DEFAULT_MAX_BLUR_PIXELS);

        if (is_string($configured) && $configured !== '' && ! in_array(strtolower(trim($configured)), ['gd', 'intervention'], true)) {
            if (class_exists($configured) && is_a($configured, AnnotationRendererContract::class, true)) {
                /** @var AnnotationRendererContract $custom */
                $custom = $this->container->make($configured);

                return $custom;
            }
        }

        if (is_string($configured) && strtolower(trim($configured)) === 'intervention' && InterventionAnnotationRenderer::isAvailable()) {
            $driver = $this->readConfig('form-builder.image_annotation.driver', 'gd');

            return new InterventionAnnotationRenderer(
                driver: is_string($driver) && trim($driver) !== '' ? trim($driver) : 'gd',
                maxPixels: $maxPixels,
                maxDimension: $maxDimension,
                maxBlurPixels: $maxBlurPixels,
            );
        }

        return new GdAnnotationRenderer(
            maxPixels: $maxPixels,
            maxDimension: $maxDimension,
            maxBlurPixels: $maxBlurPixels,
        );
    }

    private function findCachedVariant(
        TempUpload $original,
        string $layerSha256,
        ?TempUploadRepositoryContract $ledger,
    ): ?TempUpload {
        $model = new TempUpload;
        if ($ledger instanceof TempUploadLedger) {
            $model->setTable($ledger->tableName());
        }

        $query = $model->newQuery()
            ->where('derived_from_id', $original->id)
            ->where('variant', 'annotated')
            ->where('status', $original->status->value);

        if ($original->status === TempUploadStatus::Uploaded) {
            $query->where('scan_status', ScanStatus::Skipped->value);
        }

        if ($original->tenant_id === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $original->tenant_id);
        }

        foreach ($query->get() as $candidate) {
            $meta = is_array($candidate->meta) ? $candidate->meta : [];
            $existingHash = is_string($meta['annotation_layer_sha256'] ?? null)
                ? strtolower(trim($meta['annotation_layer_sha256']))
                : '';

            if ($existingHash !== '' && hash_equals($layerSha256, $existingHash)) {
                return $candidate;
            }
        }

        return null;
    }

    private function deleteOriginal(TempUpload $original, ?TempUploadRepositoryContract $ledger): bool
    {
        $deleted = false;

        try {
            $storage = Storage::disk($original->disk);
            if (! $storage->exists($original->path) || $storage->delete($original->path)) {
                $deleted = true;
            }

            $base = pathinfo($original->path, PATHINFO_FILENAME);
            $dir = dirname(str_replace('\\', '/', $original->path));
            $sidecar = ($dir !== '' && $dir !== '.' ? $dir.'/' : '').$base.'.meta.json';
            if ($storage->exists($sidecar)) {
                $storage->delete($sidecar);
            }
        } catch (Throwable) {
            return false;
        }

        if ($deleted && $ledger !== null && $original->status->canTransitionTo(TempUploadStatus::Deleted)) {
            try {
                $ledger->transition($original, TempUploadStatus::Deleted);
            } catch (Throwable) {
                // Concurrent transition must not fail the already-persisted redaction.
            }
        }

        return $deleted;
    }

    private function copyToLocalFile(TempUpload $original, string $localPath): void
    {
        $sourceStream = Storage::disk($original->disk)->readStream($original->path);
        if (! is_resource($sourceStream)) {
            throw AnnotationRenderFailedException::invalidImage('Unable to read source image from storage.');
        }

        $destHandle = @fopen($localPath, 'wb');
        if ($destHandle === false) {
            fclose($sourceStream);

            throw AnnotationRenderFailedException::renderError('temp_write_failed', 'Unable to write local source image buffer.');
        }

        try {
            $copied = stream_copy_to_stream($sourceStream, $destHandle);
            if ($copied === false) {
                throw AnnotationRenderFailedException::invalidImage('Failed to copy source image for annotation.');
            }

            fflush($destHandle);
        } finally {
            if (is_resource($destHandle)) {
                fclose($destHandle);
            }
            if (is_resource($sourceStream)) {
                fclose($sourceStream);
            }
        }
    }

    private function safeDelete(string $disk, string $path): void
    {
        if ($disk === '' || $path === '') {
            return;
        }

        try {
            Storage::disk($disk)->delete($path);
        } catch (Throwable) {
            // Best-effort cleanup.
        }
    }

    /**
     * @param  array<string, mixed>  $layer
     * @return array<string, int>
     */
    private function extractShapeCounts(TempUpload $variant, array $layer): array
    {
        $meta = is_array($variant->meta) ? $variant->meta : [];
        if (is_array($meta['shape_counts'] ?? null)) {
            /** @var array<string, int> $counts */
            $counts = [];
            foreach ($meta['shape_counts'] as $key => $val) {
                if (is_string($key) && is_int($val)) {
                    $counts[$key] = $val;
                }
            }

            return $counts;
        }

        return ValidAnnotationLayer::shapeCounts($layer);
    }

    private function defaultFormat(): string
    {
        $raw = $this->readConfig('form-builder.image_annotation.default_format', 'image/webp');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : 'image/webp';
    }

    private function defaultQuality(): float
    {
        $raw = $this->readConfig('form-builder.image_annotation.default_quality', 0.9);

        return is_numeric($raw) && is_finite((float) $raw) ? max(0.01, min(1.0, (float) $raw)) : 0.9;
    }

    private function defaultFontPath(): ?string
    {
        $configured = $this->readConfig('form-builder.image_annotation.font_path', null);
        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        $bundled = dirname(__DIR__, 2).'/resources/fonts/Inter-SemiBold.ttf';

        return is_file($bundled) ? $bundled : null;
    }

    private function positiveInt(mixed $value, int $default): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return $default;
    }

    private function resolveLedger(): ?TempUploadRepositoryContract
    {
        return $this->container->bound(TempUploadRepositoryContract::class)
            ? $this->container->make(TempUploadRepositoryContract::class)
            : null;
    }

    private function readConfig(string $key, mixed $default): mixed
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        return $this->container->make('config')->get($key, $default);
    }

    private function dispatchEvent(object $event): void
    {
        if (! $this->container->bound('events')) {
            return;
        }

        $this->container->make('events')->dispatch($event);
    }
}

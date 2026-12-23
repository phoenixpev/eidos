<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Enums\OversizePolicy;
use Eidos\Forms\Enums\ResumableTransport;
use Eidos\Forms\Enums\ScanMode;
use Eidos\Forms\Uploads\ResumableUploadManager;
use Eidos\Forms\Uploads\S3MultipartUploadDriver;
use Illuminate\Container\Container as IlluminateContainer;
use InvalidArgumentException;

class FileUpload extends AbstractField
{
    private const ALLOWED_UPLOAD_MODES = ['async_temp', 'direct'];

    protected bool $multiple = false;

    /** @var list<string> */
    protected array $accept = [];

    protected ?int $maxFileSizeKb = null;

    protected ?int $maxFiles = null;

    protected ?string $disk = null;

    protected ?string $directory = null;

    protected ?string $mediaCollection = null;

    protected ?string $mediaAdapter = null;

    protected string $uploadMode = 'async_temp';

    protected bool $previewable = true;

    protected ?string $scanDriver = null;

    protected ?ScanMode $scanMode = null;

    protected ?OversizePolicy $onOversize = null;

    protected ?bool $scanEnabled = null;

    protected ?ResumableTransport $resumableTransport = null;

    protected ?int $resumableAboveBytes = null;

    protected ?int $chunkSizeBytes = null;

    protected ?int $parallelParts = null;

    /**
     * @var array{
     *     into: array<string, string|array<string, mixed>>,
     *     consentRequired: bool|null,
     *     disclosureText: string|null,
     *     noticeUrl: string|null,
     *     providerName: string|null,
     *     maxBytes: int|null,
     *     mimes: list<string>|null,
     * }|null
     */
    protected ?array $aiExtractConfig = null;

    public function getComponent(): string
    {
        return 'file';
    }

    public function multiple(bool $multiple = true): static
    {
        $this->multiple = $multiple;

        return $this;
    }

    public function isMultiple(): bool
    {
        return $this->multiple;
    }

    /**
     * @param  list<string>|string  $types
     */
    public function accept(array|string $types): static
    {
        $list = is_array($types) ? $types : explode(',', $types);
        $normalized = [];

        foreach ($list as $type) {
            $trimmed = trim($type);
            if ($trimmed !== '' && ! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        $this->accept = $normalized;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getAcceptedTypes(): array
    {
        return $this->accept;
    }

    public function maxFileSize(int $kb): static
    {
        $this->maxFileSizeKb = max(1, $kb);

        return $this;
    }

    public function getMaxFileSizeKb(): ?int
    {
        return $this->maxFileSizeKb;
    }

    public function maxFiles(?int $max): static
    {
        $this->maxFiles = $max !== null ? max(1, $max) : null;

        return $this;
    }

    public function getMaxFiles(): ?int
    {
        return $this->maxFiles;
    }

    public function disk(?string $disk): static
    {
        $this->disk = $disk;

        return $this;
    }

    public function getDisk(): ?string
    {
        return $this->disk;
    }

    public function directory(?string $directory): static
    {
        $this->directory = $directory;

        return $this;
    }

    public function getDirectory(): ?string
    {
        return $this->directory;
    }

    public function mediaCollection(?string $collection): static
    {
        $normalized = $collection !== null ? trim($collection) : null;
        $this->mediaCollection = $normalized !== '' ? $normalized : null;

        return $this;
    }

    public function getMediaCollection(): ?string
    {
        return $this->mediaCollection;
    }

    public function mediaAdapter(?string $adapter): static
    {
        $normalized = $adapter !== null ? trim($adapter) : null;
        $this->mediaAdapter = $normalized !== '' ? $normalized : null;

        return $this;
    }

    public function getMediaAdapter(): ?string
    {
        return $this->mediaAdapter;
    }

    public function uploadMode(string $mode): static
    {
        if (! in_array($mode, self::ALLOWED_UPLOAD_MODES, true)) {
            throw new InvalidArgumentException("Invalid upload mode [{$mode}]. Expected 'async_temp' or 'direct'.");
        }

        $this->uploadMode = $mode;

        return $this;
    }

    public function getUploadMode(): string
    {
        return $this->uploadMode;
    }

    public function previewable(bool $previewable = true): static
    {
        $this->previewable = $previewable;

        return $this;
    }

    public function isPreviewable(): bool
    {
        return $this->previewable;
    }

    public function scanWith(string $driver): static
    {
        $trimmed = trim($driver);
        if ($trimmed === '') {
            throw new InvalidArgumentException('File scan driver name cannot be empty.');
        }

        $this->scanDriver = $trimmed;

        return $this;
    }

    public function getScanDriver(): ?string
    {
        return $this->scanDriver;
    }

    public function scanMode(ScanMode|string $mode): static
    {
        $this->scanMode = $mode instanceof ScanMode ? $mode : ScanMode::from(trim($mode));

        return $this;
    }

    public function getScanMode(): ?ScanMode
    {
        return $this->scanMode;
    }

    public function onOversize(OversizePolicy|string $policy): static
    {
        $this->onOversize = $policy instanceof OversizePolicy ? $policy : OversizePolicy::from(trim($policy));

        return $this;
    }

    public function getOnOversize(): ?OversizePolicy
    {
        return $this->onOversize;
    }

    public function withoutScanning(bool $disable = true): static
    {
        $this->scanEnabled = $disable ? false : null;

        return $this;
    }

    public function isScanningDisabled(): bool
    {
        return $this->scanEnabled === false;
    }

    /**
     * Configure opt-in AI document-to-form extraction for this upload field.
     *
     * The `into` field map stays strictly server-side; only public client disclosure
     * and file-limit metadata are serialized under the field's `ai.extract` object.
     *
     * @param  array<string, string|array<string, mixed>>  $into
     * @param  list<string>|null  $mimes
     */
    public function aiExtract(
        array $into,
        ?bool $consentRequired = null,
        ?string $disclosureText = null,
        ?string $noticeUrl = null,
        ?string $providerName = null,
        ?int $maxBytes = null,
        ?array $mimes = null,
    ): static {
        if ($into === []) {
            throw new InvalidArgumentException("Field [{$this->name}] aiExtract() requires at least one target field mapping.");
        }

        /** @var array<string, string|array<string, mixed>> $normalizedInto */
        $normalizedInto = [];
        foreach ($into as $path => $spec) {
            $safePath = $this->validateSafeFieldPath($path, 'aiExtract target', allowRelative: false);

            if (is_string($spec)) {
                $trimmedSpec = trim($spec);
                if ($trimmedSpec === '') {
                    throw new InvalidArgumentException("Field [{$this->name}] aiExtract() target [{$safePath}] label cannot be empty.");
                }
                $normalizedInto[$safePath] = $trimmedSpec;
            } else {
                $normalizedInto[$safePath] = $spec;
            }
        }

        $normalizedMimes = null;
        if ($mimes !== null) {
            $normalizedMimes = [];
            foreach ($mimes as $mime) {
                $trimmed = strtolower(trim($mime));
                if ($trimmed !== '' && ! in_array($trimmed, $normalizedMimes, true)) {
                    $normalizedMimes[] = $trimmed;
                }
            }
            if ($normalizedMimes === []) {
                $normalizedMimes = null;
            }
        }

        $this->aiExtractConfig = [
            'into' => $normalizedInto,
            'consentRequired' => $consentRequired,
            'disclosureText' => $disclosureText !== null && trim($disclosureText) !== '' ? trim($disclosureText) : null,
            'noticeUrl' => $noticeUrl !== null && trim($noticeUrl) !== '' ? trim($noticeUrl) : null,
            'providerName' => $providerName !== null && trim($providerName) !== '' ? trim($providerName) : null,
            'maxBytes' => $maxBytes !== null ? max(1, $maxBytes) : null,
            'mimes' => $normalizedMimes,
        ];

        return $this;
    }

    /**
     * @return array{
     *     into: array<string, string|array<string, mixed>>,
     *     consentRequired: bool|null,
     *     disclosureText: string|null,
     *     noticeUrl: string|null,
     *     providerName: string|null,
     *     maxBytes: int|null,
     *     mimes: list<string>|null,
     * }|null
     */
    public function getAiExtractConfig(): ?array
    {
        return $this->aiExtractConfig;
    }

    public function resumable(ResumableTransport|string|bool $transport = ResumableTransport::Auto): static
    {
        if ($transport === false) {
            $this->resumableTransport = null;

            return $this;
        }

        if ($transport === true) {
            $resolved = ResumableTransport::Auto;
        } elseif ($transport instanceof ResumableTransport) {
            $resolved = $transport;
        } else {
            $resolved = ResumableTransport::from(strtolower(trim($transport)));
        }

        if (
            $resolved === ResumableTransport::S3Multipart
            && $this->chunkSizeBytes !== null
            && $this->chunkSizeBytes < S3MultipartUploadDriver::MIN_PART_SIZE_BYTES
        ) {
            throw new InvalidArgumentException(
                'S3 multipart resumable uploads require chunkSize of at least 5 MiB (5,242,880 bytes).',
            );
        }

        $this->resumableTransport = $resolved;

        return $this;
    }

    public function getResumableTransport(): ?ResumableTransport
    {
        return $this->resumableTransport;
    }

    public function isResumable(): bool
    {
        return $this->resumableTransport !== null;
    }

    public function resumableAbove(int|string $size): static
    {
        $bytes = self::parseByteSize($size);
        if ($bytes < 1) {
            throw new InvalidArgumentException('Resumable upload threshold must be at least 1 byte.');
        }

        $this->resumableAboveBytes = $bytes;

        return $this;
    }

    public function getResumableAboveBytes(): ?int
    {
        return $this->resumableAboveBytes;
    }

    public function chunkSize(int|string $size): static
    {
        $bytes = self::parseByteSize($size);
        if ($bytes < 1) {
            throw new InvalidArgumentException('Upload chunk size must be at least 1 byte.');
        }

        if (
            $this->resumableTransport === ResumableTransport::S3Multipart
            && $bytes < S3MultipartUploadDriver::MIN_PART_SIZE_BYTES
        ) {
            throw new InvalidArgumentException(
                'S3 multipart resumable uploads require chunkSize of at least 5 MiB (5,242,880 bytes).',
            );
        }

        $this->chunkSizeBytes = $bytes;

        return $this;
    }

    public function getChunkSizeBytes(): ?int
    {
        return $this->chunkSizeBytes;
    }

    public function parallelParts(int $parts): static
    {
        $this->parallelParts = max(1, min(16, $parts));

        return $this;
    }

    public function getParallelParts(): ?int
    {
        return $this->parallelParts;
    }

    /**
     * @return array{
     *     transport: string,
     *     thresholdBytes: int,
     *     chunkSize: int,
     *     parallelParts: int,
     * }|null
     */
    public function getResumableConfig(): ?array
    {
        if ($this->resumableTransport === null) {
            return null;
        }

        return [
            'transport' => $this->resumableTransport->value,
            'thresholdBytes' => $this->resumableAboveBytes ?? $this->defaultResumableThresholdBytes(),
            'chunkSize' => $this->chunkSizeBytes ?? $this->defaultResumableChunkSizeBytes(),
            'parallelParts' => $this->parallelParts ?? 4,
        ];
    }

    /**
     * @return array<string, bool|string>
     */
    public function getScanOverrides(): array
    {
        $overrides = [];

        if ($this->scanDriver !== null) {
            $overrides['driver'] = $this->scanDriver;
        }
        if ($this->scanMode !== null) {
            $overrides['mode'] = $this->scanMode->value;
        }
        if ($this->onOversize !== null) {
            $overrides['on_oversize'] = $this->onOversize->value;
        }
        if ($this->scanEnabled !== null) {
            $overrides['enabled'] = $this->scanEnabled;
        }

        return $overrides;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $rules = parent::getRules($state);

        if ($this->multiple) {
            if ($this->shouldPrependNullable($rules, $state)) {
                array_unshift($rules, 'nullable');
            }

            if (! in_array('array', $rules, true)) {
                $rules[] = 'array';
            }

            if ($this->maxFiles !== null) {
                $rules[] = "max:{$this->maxFiles}";
            }
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        $props = [
            'multiple' => $this->multiple,
            'accept' => $this->accept,
            'maxFileSize' => $this->maxFileSizeKb ?? $this->defaultMaxFileSizeKb(),
            'maxFiles' => $this->maxFiles,
            'uploadMode' => $this->uploadMode,
            'previewable' => $this->previewable,
            'mediaCollection' => $this->mediaCollection,
            'mediaAdapter' => $this->mediaAdapter,
        ];

        if (isset($context['uploadEndpoint']) && is_string($context['uploadEndpoint']) && $context['uploadEndpoint'] !== '') {
            $props['uploadEndpoint'] = $context['uploadEndpoint'];
        }

        $resumableConfig = $this->getResumableConfig();
        if ($resumableConfig !== null) {
            $resolvedTransport = $this->resolveResumableTransport();
            $props['resumable'] = [
                ...$resumableConfig,
                'transport' => $resolvedTransport,
                'endpoints' => $this->resolveResumableEndpoints($context),
                'checksum' => $this->resolveResumableChecksum($resolvedTransport),
                'persistBlobs' => $this->resolveResumablePersistBlobs(),
            ];
        }

        return $props;
    }

    protected static function parseByteSize(int|string $size): int
    {
        if (is_int($size)) {
            return $size;
        }

        $trimmed = trim($size);
        if (preg_match('/^(\d+(?:\.\d+)?)\s*(B|KB|KIB|MB|MIB|GB|GIB|TB|TIB)?$/i', $trimmed, $matches) !== 1) {
            throw new InvalidArgumentException("Invalid byte size [{$size}].");
        }

        $value = (float) $matches[1];
        $unit = strtoupper($matches[2] ?? 'B');

        $multiplier = match ($unit) {
            'KB', 'KIB' => 1024,
            'MB', 'MIB' => 1024 * 1024,
            'GB', 'GIB' => 1024 * 1024 * 1024,
            'TB', 'TIB' => 1024 * 1024 * 1024 * 1024,
            default => 1,
        };

        return (int) round($value * $multiplier);
    }

    private function resolveResumableTransport(): string
    {
        $configured = $this->resumableTransport ?? ResumableTransport::Auto;
        if ($configured !== ResumableTransport::Auto) {
            return $configured->value;
        }

        $container = IlluminateContainer::getInstance();
        if ($container->bound(ResumableUploadManager::class)) {
            return $container->make(ResumableUploadManager::class)->resolveTransport($configured)->value;
        }

        if (! $container->bound('config')) {
            return ResumableTransport::Tus->value;
        }

        $config = $container->make('config');
        $rawTempDisk = $config->get('form-builder.uploads.temp_disk', 'local');
        $tempDisk = is_string($rawTempDisk) && trim($rawTempDisk) !== '' ? trim($rawTempDisk) : 'local';
        $diskDriver = $config->get("filesystems.disks.{$tempDisk}.driver", 'local');
        $s3Enabled = (bool) $config->get('form-builder.resumable_uploads.s3_multipart.enabled', true);

        if ($s3Enabled && is_string($diskDriver) && strtolower(trim($diskDriver)) === 's3') {
            return ResumableTransport::S3Multipart->value;
        }

        return ResumableTransport::Tus->value;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{tus?: string, multipart?: string}|object
     */
    private function resolveResumableEndpoints(array $context): array|object
    {
        /** @var array{tus?: string, multipart?: string} $endpoints */
        $endpoints = [];

        if (isset($context['tusEndpoint']) && is_string($context['tusEndpoint']) && $context['tusEndpoint'] !== '') {
            $endpoints['tus'] = $context['tusEndpoint'];
        }

        if (isset($context['multipartEndpoint']) && is_string($context['multipartEndpoint']) && $context['multipartEndpoint'] !== '') {
            $endpoints['multipart'] = $context['multipartEndpoint'];
        }

        if (isset($context['uploadEndpoint']) && is_string($context['uploadEndpoint']) && str_ends_with($context['uploadEndpoint'], '/uploads/temp')) {
            $baseUploads = substr($context['uploadEndpoint'], 0, -strlen('/temp'));
            $endpoints['tus'] ??= $baseUploads.'/tus';
            $endpoints['multipart'] ??= $baseUploads.'/multipart';
        }

        return $endpoints !== [] ? $endpoints : (object) [];
    }

    private function resolveResumableChecksum(string $resolvedTransport): ?string
    {
        $allowed = ['sha256', 'sha1', 'md5'];
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return 'sha256';
        }

        $config = $container->make('config');
        if ($resolvedTransport === ResumableTransport::S3Multipart->value) {
            $rawAlgorithm = $config->get('form-builder.resumable_uploads.s3_multipart.checksum_algorithm', 'SHA256');
            if ($rawAlgorithm === null) {
                return null;
            }

            if (is_string($rawAlgorithm)) {
                $normalized = strtolower(trim($rawAlgorithm));

                return in_array($normalized, $allowed, true) ? $normalized : null;
            }

            return 'sha256';
        }

        $rawAlgorithms = $config->get('form-builder.resumable_uploads.tus.checksum_algorithms', ['sha1', 'sha256', 'md5']);
        if (! is_array($rawAlgorithms) || $rawAlgorithms === []) {
            return null;
        }

        /** @var list<string> $valid */
        $valid = [];
        foreach ($rawAlgorithms as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $normalized = strtolower(trim($entry));
            if (in_array($normalized, $allowed, true) && ! in_array($normalized, $valid, true)) {
                $valid[] = $normalized;
            }
        }

        if (in_array('sha256', $valid, true)) {
            return 'sha256';
        }

        return $valid[0] ?? null;
    }

    private function resolveResumablePersistBlobs(): bool
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return false;
        }

        return (bool) $container->make('config')->get('form-builder.resumable_uploads.persist_blobs', false);
    }

    private function defaultResumableThresholdBytes(): int
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return 20 * 1024 * 1024;
        }

        $raw = $container->make('config')->get('form-builder.resumable_uploads.threshold_bytes', 20 * 1024 * 1024);

        return is_int($raw) && $raw > 0 ? $raw : 20 * 1024 * 1024;
    }

    private function defaultResumableChunkSizeBytes(): int
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return 8 * 1024 * 1024;
        }

        $raw = $container->make('config')->get('form-builder.resumable_uploads.tus.chunk_size', 8 * 1024 * 1024);

        return is_int($raw) && $raw > 0 ? $raw : 8 * 1024 * 1024;
    }

    private function defaultMaxFileSizeKb(): int
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return 10240;
        }

        $max = $container->make('config')->get('form-builder.uploads.max_size_kb', 10240);

        return is_int($max) && $max > 0 ? $max : (is_numeric($max) && (int) $max > 0 ? (int) $max : 10240);
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Media;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\TempUploadRepositoryContract;
use Eidos\Forms\Contracts\TranscoderContract;
use Eidos\Forms\Enums\ScanStatus;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Persistence\TempUploadLedger;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class FakeTranscoder implements TranscoderContract
{
    /** @var list<array{sourceId: string, targetMime: string, variant: string}> */
    private array $recorded = [];

    /** @var list<string> */
    private array $queuedFailures = [];

    public function __construct(
        private readonly ?TempUploadRepositoryContract $ledger = null,
    ) {}

    public function transcode(TempUpload $source, TranscodeProfile $profile): TempUpload
    {
        if ($source->status !== TempUploadStatus::Clean) {
            throw new InvalidArgumentException('Transcoding is permitted only on clean uploads.');
        }

        $this->recorded[] = [
            'sourceId' => $source->id,
            'targetMime' => $profile->targetMime,
            'variant' => $profile->variant,
        ];

        if ($this->queuedFailures !== []) {
            $reason = array_shift($this->queuedFailures);

            throw new RuntimeException($reason);
        }

        $payload = "fake-transcoded:{$profile->variant}:{$profile->targetMime}";
        $extension = $profile->resolvedExtension();
        $uuid = Str::uuid()->toString();
        $token = 'tmp_'.$uuid;
        $baseDir = trim(dirname(str_replace('\\', '/', $source->path)), '/');
        if ($baseDir === '' || $baseDir === '.') {
            $tenantSegment = TenantContext::pathSegment($source->tenant_id);
            $baseDir = $tenantSegment !== null ? "form-builder/tmp/{$tenantSegment}" : 'form-builder/tmp';
        }

        $derivedPath = "{$baseDir}/{$uuid}.{$extension}";
        Storage::disk($source->disk)->put($derivedPath, $payload);

        $derived = new TempUpload;
        if ($this->ledger instanceof TempUploadLedger) {
            $derived->setTable($this->ledger->tableName());
        }

        $derived->tenant_id = $source->tenant_id;
        $derived->token_hash = hash('sha256', $token);
        $derived->form_key = $source->form_key;
        $derived->field_path = $source->field_path;
        $derived->owner_key_hash = $source->owner_key_hash;
        $derived->status = TempUploadStatus::Clean;
        $derived->transport = $source->transport;
        $derived->disk = $source->disk;
        $derived->path = $derivedPath;
        $derived->original_name = $source->original_name;
        $derived->client_mime = $profile->targetMime;
        $derived->detected_mime = $profile->targetMime;
        $derived->extension = substr($extension, 0, 16);
        $derived->size = strlen($payload);
        $derived->checksum_sha256 = hash('sha256', $payload);
        $derived->variant = $profile->variant;
        $derived->derived_from_id = $source->id;
        $derived->scan_driver = 'fake';
        $derived->scan_status = ScanStatus::Clean->value;
        $derived->scan_attempts = 0;
        $derived->scanned_at = CarbonImmutable::now('UTC');
        $derived->meta = ['fake_transcoded' => true];
        $derived->expires_at = $source->expires_at;
        $derived->save();

        return $derived;
    }

    public function failNext(string $reason = 'transcode_failed'): self
    {
        $this->queuedFailures[] = $reason;

        return $this;
    }

    /**
     * @return list<array{sourceId: string, targetMime: string, variant: string}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    public function reset(): self
    {
        $this->recorded = [];
        $this->queuedFailures = [];

        return $this;
    }
}

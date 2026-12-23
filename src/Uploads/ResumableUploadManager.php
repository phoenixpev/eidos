<?php

declare(strict_types=1);

namespace Eidos\Forms\Uploads;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ResumableUploadDriverContract;
use Eidos\Forms\Contracts\S3MultipartClientContract;
use Eidos\Forms\Enums\ResumableTransport;
use Eidos\Forms\Enums\UploadSessionStatus;
use Eidos\Forms\Events\ResumableUploadExpired;
use Eidos\Forms\Models\FormUploadSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Manager;
use Throwable;

final class ResumableUploadManager extends Manager
{
    private const int EXPIRE_CHUNK_SIZE = 100;

    public function getDefaultDriver(): string
    {
        $raw = $this->config->get('form-builder.resumable_uploads.default_transport', ResumableTransport::Auto->value);
        $transport = match (true) {
            $raw instanceof ResumableTransport => $raw,
            is_string($raw) => ResumableTransport::tryFrom(strtolower(trim($raw))) ?? ResumableTransport::Auto,
            default => ResumableTransport::Auto,
        };

        return $this->resolveTransport($transport)->value;
    }

    /**
     * @param  string|null  $driver
     */
    public function driver($driver = null): ResumableUploadDriverContract
    {
        if ($driver === ResumableTransport::Auto->value) {
            $driver = $this->resolveTransport(ResumableTransport::Auto)->value;
        }

        /** @var ResumableUploadDriverContract $resolved */
        $resolved = parent::driver($driver);

        return $resolved;
    }

    public function resolveTransport(?ResumableTransport $transport = null, ?string $tempDisk = null): ResumableTransport
    {
        $effective = $transport ?? ResumableTransport::Auto;
        if ($effective !== ResumableTransport::Auto) {
            return $effective;
        }

        $disk = $tempDisk ?? $this->tempDisk();
        $diskDriver = $this->config->get("filesystems.disks.{$disk}.driver", 'local');
        $s3Enabled = (bool) $this->config->get('form-builder.resumable_uploads.s3_multipart.enabled', true);

        if ($s3Enabled && is_string($diskDriver) && strtolower(trim($diskDriver)) === 's3') {
            return ResumableTransport::S3Multipart;
        }

        return ResumableTransport::Tus;
    }

    public function createTusDriver(): ResumableUploadDriverContract
    {
        return new TusUploadDriver($this->container);
    }

    public function createS3MultipartDriver(): ResumableUploadDriverContract
    {
        $client = $this->container->bound(S3MultipartClientContract::class)
            ? $this->container->make(S3MultipartClientContract::class)
            : null;

        return new S3MultipartUploadDriver($this->container, $client);
    }

    /**
     * Expire overdue upload sessions, delete tus staging files, and abort expired S3 multipart uploads.
     *
     * @return array{expired: int, failed: int}
     */
    public function expireSessions(?CarbonImmutable $now = null): array
    {
        $cutoff = ($now ?? CarbonImmutable::now('UTC'))->utc()->toDateTimeString();
        $lastId = '';
        $expired = 0;
        $failed = 0;

        while (true) {
            $query = FormUploadSession::query()
                ->whereIn('status', [UploadSessionStatus::Active->value, UploadSessionStatus::Completing->value])
                ->where('expires_at', '<=', $cutoff)
                ->orderBy('id')
                ->limit(self::EXPIRE_CHUNK_SIZE);

            if ($lastId !== '') {
                $query->where('id', '>', $lastId);
            }

            $sessions = $query->get();
            if ($sessions->isEmpty()) {
                break;
            }

            foreach ($sessions as $session) {
                $lastId = $session->id;

                try {
                    if ($session->protocol === TusUploadDriver::PROTOCOL) {
                        $tusLock = Cache::lock("fb:tus:{$session->id}", 30);
                        if (! $tusLock->get()) {
                            continue;
                        }

                        $expiredEvent = null;

                        try {
                            $freshStatus = $session->newQuery()->where('id', $session->id)->toBase()->value('status');
                            if (
                                ! is_string($freshStatus)
                                || ! in_array($freshStatus, [UploadSessionStatus::Active->value, UploadSessionStatus::Completing->value], true)
                            ) {
                                continue;
                            }

                            $tusDriver = $this->driver(TusUploadDriver::PROTOCOL);
                            if ($tusDriver instanceof TusUploadDriver) {
                                if (! $tusDriver->deleteStagingFile($session)) {
                                    $failed++;
                                    $this->logWarning('Failed to delete expired tus staging file.', [
                                        'session_id' => $session->id,
                                        'protocol' => $session->protocol,
                                        'tenant_id' => $session->tenant_id,
                                        'disk' => $session->disk,
                                    ]);

                                    continue;
                                }
                            }

                            $updated = $session->newQuery()
                                ->where('id', $session->id)
                                ->whereIn('status', [UploadSessionStatus::Active->value, UploadSessionStatus::Completing->value])
                                ->toBase()
                                ->update([
                                    'status' => UploadSessionStatus::Expired->value,
                                    'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
                                ]);

                            if ($updated === 1) {
                                $expired++;
                                $expiredEvent = new ResumableUploadExpired(
                                    sessionId: $session->id,
                                    protocol: $session->protocol,
                                    size: $session->upload_length,
                                    formKey: $session->form_key,
                                    fieldPath: $session->field_path,
                                    tenantId: $session->tenant_id,
                                );
                            }
                        } finally {
                            $tusLock->release();
                        }

                        if ($expiredEvent !== null) {
                            $this->dispatchEvent($expiredEvent);
                        }

                        continue;
                    }

                    if ($session->protocol === S3MultipartUploadDriver::PROTOCOL) {
                        $s3Driver = $this->driver(S3MultipartUploadDriver::PROTOCOL);
                        if ($s3Driver instanceof S3MultipartUploadDriver && $session->s3_upload_id !== null && $session->s3_upload_id !== '') {
                            $bucket = $s3Driver->resolveSessionBucket($session);
                            $s3Driver->resolveClient($session->disk)
                                ->abortMultipartUpload($bucket, $session->path, $session->s3_upload_id);
                        }
                    }

                    $updated = $session->newQuery()
                        ->where('id', $session->id)
                        ->whereIn('status', [UploadSessionStatus::Active->value, UploadSessionStatus::Completing->value])
                        ->toBase()
                        ->update([
                            'status' => UploadSessionStatus::Expired->value,
                            'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
                        ]);

                    if ($updated === 1) {
                        $expired++;
                        $this->dispatchEvent(new ResumableUploadExpired(
                            sessionId: $session->id,
                            protocol: $session->protocol,
                            size: $session->upload_length,
                            formKey: $session->form_key,
                            fieldPath: $session->field_path,
                            tenantId: $session->tenant_id,
                        ));
                    }
                } catch (Throwable $exception) {
                    $failed++;
                    $this->logWarning('Failed to expire resumable upload session.', [
                        'session_id' => $session->id,
                        'protocol' => $session->protocol,
                        'tenant_id' => $session->tenant_id,
                        'disk' => $session->disk,
                        'exception_class' => $exception::class,
                    ]);
                }
            }

            if ($sessions->count() < self::EXPIRE_CHUNK_SIZE) {
                break;
            }
        }

        return ['expired' => $expired, 'failed' => $failed];
    }

    private function tempDisk(): string
    {
        $raw = $this->config->get('form-builder.uploads.temp_disk', 'local');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : 'local';
    }

    private function dispatchEvent(object $event): void
    {
        if (! $this->container->bound('events')) {
            return;
        }

        $this->container->make('events')->dispatch($event);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logWarning(string $message, array $context): void
    {
        try {
            if ($this->container->bound('log')) {
                Log::warning($message, $context);
            }
        } catch (Throwable) {
            // Logging failure must never disrupt session expiration.
        }
    }
}

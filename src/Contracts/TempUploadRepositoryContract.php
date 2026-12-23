<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use DateTimeInterface;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Exceptions\InvalidUploadTransitionException;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Uploads\TempUploadData;
use Eidos\Forms\Uploads\UploadOwner;
use SensitiveParameter;

interface TempUploadRepositoryContract
{
    public function isAvailable(): bool;

    public function create(TempUploadData $data): TempUpload;

    public function findByToken(#[SensitiveParameter] string $token, UploadOwner $owner): ?TempUpload;

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidUploadTransitionException
     */
    public function transition(TempUpload $upload, TempUploadStatus $to, array $attributes = []): TempUpload;

    public function pruneExpired(DateTimeInterface $now): int;

    public function pruneQuarantined(DateTimeInterface $cutoff): int;
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface S3MultipartClientContract
{
    /**
     * @return array{uploadId: string}
     */
    public function createMultipartUpload(
        string $bucket,
        string $key,
        ?string $contentType = null,
        ?string $checksumAlgorithm = null,
    ): array;

    /**
     * @return array{url: string, headers: array<string, string>, expiresAt: string}
     */
    public function presignUploadPart(
        string $bucket,
        string $key,
        string $uploadId,
        int $partNumber,
        int $contentLength,
        int $ttlSeconds,
        ?string $checksumAlgorithm = null,
        ?string $checksumValue = null,
    ): array;

    /**
     * Paginate through all uploaded parts for the given multipart upload ID.
     *
     * @return list<array{partNumber: int, size: int, etag: string}>
     */
    public function listParts(string $bucket, string $key, string $uploadId): array;

    /**
     * @param  list<array{partNumber: int, etag: string}>  $parts
     * @return array{etag: ?string}
     */
    public function completeMultipartUpload(
        string $bucket,
        string $key,
        string $uploadId,
        array $parts,
    ): array;

    public function abortMultipartUpload(string $bucket, string $key, string $uploadId): void;

    /**
     * @return array{size: int, etag: ?string, contentType: ?string}|null
     */
    public function headObject(string $bucket, string $key): ?array;

    public function getObjectRange(string $bucket, string $key, int $start, int $end): string;

    /**
     * Open a readable stream for the completed object.
     *
     * @return resource
     */
    public function readObjectStream(string $bucket, string $key): mixed;

    public function deleteObject(string $bucket, string $key): void;
}

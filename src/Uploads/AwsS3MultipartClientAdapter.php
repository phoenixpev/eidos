<?php

declare(strict_types=1);

namespace Eidos\Forms\Uploads;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\S3MultipartClientContract;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class AwsS3MultipartClientAdapter implements S3MultipartClientContract
{
    private const array CHECKSUM_HEADER_MAP = [
        'SHA256' => 'x-amz-checksum-sha256',
        'CRC32' => 'x-amz-checksum-crc32',
        'CRC32C' => 'x-amz-checksum-crc32c',
        'CRC64NVME' => 'x-amz-checksum-crc64nvme',
    ];

    private const array CHECKSUM_PARAM_MAP = [
        'SHA256' => 'ChecksumSHA256',
        'CRC32' => 'ChecksumCRC32',
        'CRC32C' => 'ChecksumCRC32C',
        'CRC64NVME' => 'ChecksumCRC64NVME',
    ];

    public function __construct(
        private readonly object $client,
    ) {
        if (
            ! method_exists($this->client, 'createMultipartUpload')
            || ! method_exists($this->client, 'getCommand')
            || ! method_exists($this->client, 'createPresignedRequest')
            || ! method_exists($this->client, 'listParts')
            || ! method_exists($this->client, 'completeMultipartUpload')
            || ! method_exists($this->client, 'abortMultipartUpload')
        ) {
            throw new RuntimeException(
                'S3 multipart uploads require an AWS SDK S3Client-compatible client (install aws/aws-sdk-php and league/flysystem-aws-s3-v3).',
            );
        }
    }

    public static function isAvailable(): bool
    {
        $clientClass = 'Aws\\S3\\S3Client';

        return class_exists($clientClass);
    }

    public static function fromDisk(string $diskName): self
    {
        if (! self::isAvailable()) {
            throw new RuntimeException(
                'S3 multipart uploads require aws/aws-sdk-php (suggest: composer require league/flysystem-aws-s3-v3).',
            );
        }

        $disk = Storage::disk($diskName);
        if (! method_exists($disk, 'getClient')) {
            throw new RuntimeException("Filesystem disk [{$diskName}] does not expose an S3 client.");
        }

        $client = $disk->getClient();
        if (! is_object($client)) {
            throw new RuntimeException("Filesystem disk [{$diskName}] did not return a valid S3 client instance.");
        }

        return new self($client);
    }

    public function createMultipartUpload(
        string $bucket,
        string $key,
        ?string $contentType = null,
        ?string $checksumAlgorithm = null,
    ): array {
        $params = [
            'Bucket' => $bucket,
            'Key' => $key,
        ];

        if ($contentType !== null && trim($contentType) !== '') {
            $params['ContentType'] = trim($contentType);
        }

        if ($checksumAlgorithm !== null && trim($checksumAlgorithm) !== '') {
            $params['ChecksumAlgorithm'] = strtoupper(trim($checksumAlgorithm));
        }

        $result = $this->invoke('createMultipartUpload', $params);
        $uploadId = $this->extractValue($result, 'UploadId');
        if (! is_string($uploadId) || $uploadId === '') {
            throw new RuntimeException('S3 CreateMultipartUpload response did not include UploadId.');
        }

        return ['uploadId' => $uploadId];
    }

    public function presignUploadPart(
        string $bucket,
        string $key,
        string $uploadId,
        int $partNumber,
        int $contentLength,
        int $ttlSeconds,
        ?string $checksumAlgorithm = null,
        ?string $checksumValue = null,
    ): array {
        $params = [
            'Bucket' => $bucket,
            'Key' => $key,
            'UploadId' => $uploadId,
            'PartNumber' => $partNumber,
            'ContentLength' => $contentLength,
        ];

        /** @var array<string, string> $headers */
        $headers = [
            'Content-Length' => (string) $contentLength,
        ];

        if ($checksumAlgorithm !== null && trim($checksumAlgorithm) !== '' && $checksumValue !== null && trim($checksumValue) !== '') {
            $algo = strtoupper(trim($checksumAlgorithm));
            $paramName = self::CHECKSUM_PARAM_MAP[$algo] ?? null;
            $headerName = self::CHECKSUM_HEADER_MAP[$algo] ?? null;

            if ($paramName !== null && $headerName !== null) {
                $params[$paramName] = trim($checksumValue);
                $headers[$headerName] = trim($checksumValue);
            }
        }

        $ttl = max(1, $ttlSeconds);
        $expiresAt = CarbonImmutable::now('UTC')->addSeconds($ttl)->toIso8601String();

        $command = $this->invoke('getCommand', 'UploadPart', $params);
        $request = $this->invoke('createPresignedRequest', $command, "+{$ttl} seconds");

        if (! is_object($request) || ! method_exists($request, 'getUri')) {
            throw new RuntimeException('S3 createPresignedRequest did not return a PSR-7 request.');
        }

        $url = (string) $request->getUri();

        return [
            'url' => $url,
            'headers' => $headers,
            'expiresAt' => $expiresAt,
        ];
    }

    public function listParts(string $bucket, string $key, string $uploadId): array
    {
        /** @var list<array{partNumber: int, size: int, etag: string}> $parts */
        $parts = [];
        $marker = null;

        do {
            $params = [
                'Bucket' => $bucket,
                'Key' => $key,
                'UploadId' => $uploadId,
            ];

            if ($marker !== null) {
                $params['PartNumberMarker'] = $marker;
            }

            $result = $this->invoke('listParts', $params);
            $rawParts = $this->extractValue($result, 'Parts');

            if (is_array($rawParts)) {
                foreach ($rawParts as $part) {
                    if (! is_array($part)) {
                        continue;
                    }

                    $partNumber = $part['PartNumber'] ?? null;
                    $size = $part['Size'] ?? null;
                    $etag = $part['ETag'] ?? null;

                    if (is_int($partNumber) && is_int($size) && is_string($etag)) {
                        $parts[] = [
                            'partNumber' => $partNumber,
                            'size' => $size,
                            'etag' => $etag,
                        ];
                    }
                }
            }

            $isTruncated = $this->extractValue($result, 'IsTruncated') === true;
            $nextMarker = $this->extractValue($result, 'NextPartNumberMarker');
            $marker = ($isTruncated && is_int($nextMarker) && ($marker === null || $nextMarker > $marker))
                ? $nextMarker
                : null;
        } while ($marker !== null);

        return $parts;
    }

    public function completeMultipartUpload(
        string $bucket,
        string $key,
        string $uploadId,
        array $parts,
    ): array {
        $awsParts = array_map(
            static fn (array $part): array => [
                'PartNumber' => $part['partNumber'],
                'ETag' => $part['etag'],
            ],
            $parts,
        );

        $result = $this->invoke('completeMultipartUpload', [
            'Bucket' => $bucket,
            'Key' => $key,
            'UploadId' => $uploadId,
            'MultipartUpload' => [
                'Parts' => $awsParts,
            ],
        ]);

        $etag = $this->extractValue($result, 'ETag');

        return [
            'etag' => is_string($etag) && $etag !== '' ? $etag : null,
        ];
    }

    public function abortMultipartUpload(string $bucket, string $key, string $uploadId): void
    {
        $this->invoke('abortMultipartUpload', [
            'Bucket' => $bucket,
            'Key' => $key,
            'UploadId' => $uploadId,
        ]);
    }

    public function headObject(string $bucket, string $key): ?array
    {
        if (! method_exists($this->client, 'headObject')) {
            throw new RuntimeException('S3 client does not support headObject().');
        }

        try {
            $result = $this->invoke('headObject', [
                'Bucket' => $bucket,
                'Key' => $key,
            ]);
        } catch (\Throwable) {
            return null;
        }

        $rawLength = $this->extractValue($result, 'ContentLength');
        $size = is_int($rawLength) ? $rawLength : (is_numeric($rawLength) ? (int) $rawLength : 0);
        $etag = $this->extractValue($result, 'ETag');
        $contentType = $this->extractValue($result, 'ContentType');

        return [
            'size' => max(0, $size),
            'etag' => is_string($etag) && $etag !== '' ? $etag : null,
            'contentType' => is_string($contentType) && $contentType !== '' ? $contentType : null,
        ];
    }

    public function getObjectRange(string $bucket, string $key, int $start, int $end): string
    {
        if (! method_exists($this->client, 'getObject')) {
            throw new RuntimeException('S3 client does not support getObject().');
        }

        $rangeStart = max(0, $start);
        $rangeEnd = max($rangeStart, $end);

        $result = $this->invoke('getObject', [
            'Bucket' => $bucket,
            'Key' => $key,
            'Range' => "bytes={$rangeStart}-{$rangeEnd}",
        ]);

        $body = $this->extractValue($result, 'Body');
        if (is_string($body)) {
            return $body;
        }

        if (is_object($body) && method_exists($body, 'getContents')) {
            $contents = $body->getContents();

            return is_string($contents) ? $contents : '';
        }

        return '';
    }

    public function readObjectStream(string $bucket, string $key): mixed
    {
        if (! method_exists($this->client, 'getObject')) {
            throw new RuntimeException('S3 client does not support getObject().');
        }

        $result = $this->invoke('getObject', [
            'Bucket' => $bucket,
            'Key' => $key,
        ]);

        $body = $this->extractValue($result, 'Body');
        if (is_resource($body)) {
            return $body;
        }

        if (is_object($body) && method_exists($body, 'detach')) {
            $stream = $body->detach();
            if (is_resource($stream)) {
                return $stream;
            }
        }

        $temp = fopen('php://temp', 'r+b');
        if ($temp === false) {
            throw new RuntimeException('Unable to allocate temporary stream for S3 object.');
        }

        if (is_string($body)) {
            fwrite($temp, $body);
        } elseif (is_object($body) && method_exists($body, 'getContents')) {
            $contents = $body->getContents();
            if (is_string($contents)) {
                fwrite($temp, $contents);
            }
        }

        rewind($temp);

        return $temp;
    }

    public function deleteObject(string $bucket, string $key): void
    {
        if (! method_exists($this->client, 'deleteObject')) {
            throw new RuntimeException('S3 client does not support deleteObject().');
        }

        $this->invoke('deleteObject', [
            'Bucket' => $bucket,
            'Key' => $key,
        ]);
    }

    private function invoke(string $method, mixed ...$arguments): mixed
    {
        $callback = [$this->client, $method];
        if (! is_callable($callback)) {
            throw new RuntimeException("S3 client method [{$method}] is not callable.");
        }

        return $callback(...$arguments);
    }

    private function extractValue(mixed $result, string $key): mixed
    {
        if (is_array($result)) {
            return $result[$key] ?? null;
        }

        if (is_object($result) && method_exists($result, 'get')) {
            return $result->get($key);
        }

        if (is_object($result) && method_exists($result, 'offsetGet')) {
            return $result->offsetGet($key);
        }

        return null;
    }
}

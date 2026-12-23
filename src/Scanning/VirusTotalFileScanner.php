<?php

declare(strict_types=1);

namespace Eidos\Forms\Scanning;

use Eidos\Forms\Contracts\FileScannerContract;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use SensitiveParameter;
use Throwable;

final class VirusTotalFileScanner implements FileScannerContract
{
    private const string ENGINE = 'virustotal';

    private const string DEFAULT_BASE_URL = 'https://www.virustotal.com/api/v3';

    private const int DIRECT_UPLOAD_LIMIT_BYTES = 33_554_432; // 32 MiB

    private const int LARGE_UPLOAD_LIMIT_BYTES = 681_574_400; // 650 MiB

    private const int MAX_POLL_ATTEMPTS = 5;

    private const int POLL_SLEEP_MICROSECONDS = 500_000;

    private const string EICAR_SHA256 = '275a021bbfb6489e54d471899f7db9d1663fc695ec2fe2a2c4538aabf651fd0f';

    private readonly string $baseUrl;

    private readonly int $maliciousThreshold;

    private readonly int $timeoutSeconds;

    private readonly int $connectTimeoutSeconds;

    private readonly int $maxUploadBytes;

    public function __construct(
        #[SensitiveParameter]
        private readonly ?string $apiKey = null,
        string $baseUrl = self::DEFAULT_BASE_URL,
        private readonly bool $uploadUnknown = false,
        int $maliciousThreshold = 1,
        int $timeoutSeconds = 15,
        int $connectTimeoutSeconds = 3,
        int $maxUploadBytes = self::LARGE_UPLOAD_LIMIT_BYTES,
    ) {
        $normalizedBase = rtrim(trim($baseUrl), '/');
        $this->baseUrl = $normalizedBase !== '' ? $normalizedBase : self::DEFAULT_BASE_URL;
        $this->maliciousThreshold = max(1, $maliciousThreshold);
        $this->timeoutSeconds = max(1, $timeoutSeconds);
        $this->connectTimeoutSeconds = max(1, $connectTimeoutSeconds);
        $this->maxUploadBytes = max(1, min(self::LARGE_UPLOAD_LIMIT_BYTES, $maxUploadBytes));
    }

    public function name(): string
    {
        return self::ENGINE;
    }

    public function maxScanBytes(): ?int
    {
        return $this->uploadUnknown ? $this->maxUploadBytes : null;
    }

    public function scan(ScanTarget $target): ScanResult
    {
        if ($this->apiKey === null || trim($this->apiKey) === '') {
            return ScanResult::error('missing_api_key', engine: self::ENGINE);
        }

        $sha256 = $this->resolveSha256($target);
        if ($sha256 === null) {
            return ScanResult::error('read_failed', engine: self::ENGINE);
        }

        try {
            $response = Http::withHeaders([
                'x-apikey' => $this->apiKey,
            ])
                ->acceptJson()
                ->connectTimeout($this->connectTimeoutSeconds)
                ->timeout($this->timeoutSeconds)
                ->get($this->baseUrl.'/files/'.$sha256);
        } catch (ConnectionException) {
            return ScanResult::error('connection_error', engine: self::ENGINE);
        } catch (Throwable) {
            return ScanResult::error('timeout', engine: self::ENGINE);
        }

        $status = $response->status();
        if ($status === 401 || $status === 403) {
            return ScanResult::error('unauthorized', engine: self::ENGINE);
        }

        if ($status === 429) {
            return ScanResult::error('rate_limited', engine: self::ENGINE);
        }

        if ($status === 404) {
            if (! $this->uploadUnknown) {
                return ScanResult::unscannable('unknown_hash', engine: self::ENGINE);
            }

            return $this->uploadAndAnalyze($target);
        }

        if (! $response->successful()) {
            return ScanResult::error('http_error', engine: self::ENGINE);
        }

        $body = $response->json();
        if (! is_array($body)) {
            return ScanResult::error('invalid_response', engine: self::ENGINE);
        }

        return $this->parseFileReport($body);
    }

    public function health(): ScannerHealth
    {
        if ($this->apiKey === null || trim($this->apiKey) === '') {
            return ScannerHealth::unhealthy(driver: self::ENGINE, reason: 'missing_api_key');
        }

        $startedAt = hrtime(true);

        try {
            $response = Http::withHeaders([
                'x-apikey' => $this->apiKey,
            ])
                ->acceptJson()
                ->connectTimeout($this->connectTimeoutSeconds)
                ->timeout($this->timeoutSeconds)
                ->get($this->baseUrl.'/files/'.self::EICAR_SHA256);
        } catch (ConnectionException) {
            $latencyMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

            return ScannerHealth::unhealthy(driver: self::ENGINE, reason: 'connection_error', latencyMs: $latencyMs);
        } catch (Throwable) {
            $latencyMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

            return ScannerHealth::unhealthy(driver: self::ENGINE, reason: 'timeout', latencyMs: $latencyMs);
        }

        $latencyMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
        $status = $response->status();

        if ($status === 401 || $status === 403) {
            return ScannerHealth::unhealthy(driver: self::ENGINE, reason: 'unauthorized', latencyMs: $latencyMs);
        }

        if ($status === 429) {
            return ScannerHealth::unhealthy(driver: self::ENGINE, reason: 'rate_limited', latencyMs: $latencyMs);
        }

        if ($status === 200 || $status === 404) {
            return ScannerHealth::healthy(driver: self::ENGINE, engineVersion: 'api-v3', latencyMs: $latencyMs);
        }

        return ScannerHealth::unhealthy(driver: self::ENGINE, reason: 'http_error', latencyMs: $latencyMs);
    }

    private function uploadAndAnalyze(ScanTarget $target): ScanResult
    {
        if ($target->size > $this->maxUploadBytes) {
            return ScanResult::unscannable('size_limit', engine: self::ENGINE);
        }

        $uploadUrl = $this->baseUrl.'/files';
        if ($target->size > self::DIRECT_UPLOAD_LIMIT_BYTES) {
            $resolvedUrl = $this->fetchLargeUploadUrl();
            if ($resolvedUrl === null) {
                return ScanResult::error('upload_url_failed', engine: self::ENGINE);
            }

            $uploadUrl = $resolvedUrl;
        }

        try {
            $stream = $target->stream();
        } catch (RuntimeException) {
            return ScanResult::error('read_failed', engine: self::ENGINE);
        }

        try {
            $response = Http::withHeaders([
                'x-apikey' => $this->apiKey ?? '',
            ])
                ->acceptJson()
                ->connectTimeout($this->connectTimeoutSeconds)
                ->timeout(max($this->timeoutSeconds, 60))
                ->attach('file', $stream, 'upload.bin')
                ->post($uploadUrl);
        } catch (ConnectionException) {
            return ScanResult::error('connection_error', engine: self::ENGINE);
        } catch (Throwable) {
            return ScanResult::error('upload_failed', engine: self::ENGINE);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if ($response->status() === 429) {
            return ScanResult::error('rate_limited', engine: self::ENGINE);
        }

        if (! $response->successful()) {
            return ScanResult::error('upload_failed', engine: self::ENGINE);
        }

        $body = $response->json();
        $analysisId = is_array($body) && is_array($body['data'] ?? null) && is_string($body['data']['id'] ?? null)
            ? trim($body['data']['id'])
            : '';

        if ($analysisId === '' || preg_match('/^[A-Za-z0-9._:=-]+$/', $analysisId) !== 1) {
            return ScanResult::error('invalid_response', engine: self::ENGINE);
        }

        return $this->pollAnalysis($analysisId);
    }

    private function fetchLargeUploadUrl(): ?string
    {
        try {
            $response = Http::withHeaders([
                'x-apikey' => $this->apiKey ?? '',
            ])
                ->acceptJson()
                ->connectTimeout($this->connectTimeoutSeconds)
                ->timeout($this->timeoutSeconds)
                ->get($this->baseUrl.'/files/upload_url');
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $body = $response->json();
        $url = is_array($body) && is_string($body['data'] ?? null) ? trim($body['data']) : '';

        return str_starts_with($url, 'https://') ? $url : null;
    }

    private function pollAnalysis(string $analysisId): ScanResult
    {
        $endpoint = $this->baseUrl.'/analyses/'.rawurlencode($analysisId);

        for ($attempt = 0; $attempt < self::MAX_POLL_ATTEMPTS; $attempt++) {
            try {
                $response = Http::withHeaders([
                    'x-apikey' => $this->apiKey ?? '',
                ])
                    ->acceptJson()
                    ->connectTimeout($this->connectTimeoutSeconds)
                    ->timeout($this->timeoutSeconds)
                    ->get($endpoint);
            } catch (ConnectionException) {
                return ScanResult::error('connection_error', engine: self::ENGINE);
            } catch (Throwable) {
                return ScanResult::error('timeout', engine: self::ENGINE);
            }

            if ($response->status() === 429) {
                return ScanResult::error('rate_limited', engine: self::ENGINE);
            }

            if (! $response->successful()) {
                return ScanResult::error('http_error', engine: self::ENGINE);
            }

            $body = $response->json();
            $attributes = is_array($body) && is_array($body['data'] ?? null) && is_array($body['data']['attributes'] ?? null)
                ? $body['data']['attributes']
                : null;

            if ($attributes === null) {
                return ScanResult::error('invalid_response', engine: self::ENGINE);
            }

            $analysisStatus = is_string($attributes['status'] ?? null) ? strtolower(trim($attributes['status'])) : '';
            if ($analysisStatus === 'completed') {
                $stats = is_array($attributes['stats'] ?? null) ? $attributes['stats'] : [];
                $results = is_array($attributes['results'] ?? null) ? $attributes['results'] : [];

                return $this->evaluateStats($stats, $results);
            }

            if ($attempt < self::MAX_POLL_ATTEMPTS - 1) {
                usleep(self::POLL_SLEEP_MICROSECONDS);
            }
        }

        return ScanResult::error('analysis_pending', engine: self::ENGINE);
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    private function parseFileReport(array $body): ScanResult
    {
        $data = is_array($body['data'] ?? null) ? $body['data'] : null;
        $attributes = is_array($data['attributes'] ?? null) ? $data['attributes'] : null;
        if ($attributes === null) {
            return ScanResult::error('invalid_response', engine: self::ENGINE);
        }

        $stats = is_array($attributes['last_analysis_stats'] ?? null) ? $attributes['last_analysis_stats'] : [];
        $results = is_array($attributes['last_analysis_results'] ?? null) ? $attributes['last_analysis_results'] : [];

        return $this->evaluateStats($stats, $results);
    }

    /**
     * @param  array<array-key, mixed>  $stats
     * @param  array<array-key, mixed>  $results
     */
    private function evaluateStats(array $stats, array $results): ScanResult
    {
        $maliciousRaw = $stats['malicious'] ?? 0;
        $maliciousCount = is_int($maliciousRaw) ? $maliciousRaw : (is_numeric($maliciousRaw) ? (int) $maliciousRaw : 0);

        if ($maliciousCount < $this->maliciousThreshold) {
            return ScanResult::clean(engine: self::ENGINE, engineVersion: 'api-v3');
        }

        /** @var list<string> $signatures */
        $signatures = [];
        foreach ($results as $engineName => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $category = is_string($entry['category'] ?? null) ? strtolower(trim($entry['category'])) : '';
            if ($category !== 'malicious') {
                continue;
            }

            $resultLabel = is_string($entry['result'] ?? null) ? trim($entry['result']) : '';
            $enginePrefix = is_string($engineName) && trim($engineName) !== '' ? trim($engineName) : 'engine';
            $signatures[] = $resultLabel !== '' ? "{$enginePrefix}:{$resultLabel}" : "{$enginePrefix}:malicious";
        }

        if ($signatures === []) {
            $signatures[] = 'virustotal-malicious';
        }

        return ScanResult::infected($signatures, engine: self::ENGINE, engineVersion: 'api-v3');
    }

    private function resolveSha256(ScanTarget $target): ?string
    {
        if ($target->sha256 !== null) {
            $normalized = strtolower(trim($target->sha256));
            if (preg_match('/^[0-9a-f]{64}$/', $normalized) === 1) {
                return $normalized;
            }
        }

        try {
            $stream = $target->stream();
        } catch (RuntimeException) {
            return null;
        }

        try {
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);

            return strtolower(hash_final($context));
        } catch (Throwable) {
            return null;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }
}

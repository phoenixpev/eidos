<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Enums\ScanStatus;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class DestinationFileDownloadController
{
    private const int MAX_TOKEN_LENGTH = 4096;

    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly Container $container,
    ) {}

    public function __invoke(Request $request, string $token): Response
    {
        return $this->show($request, $token);
    }

    public function show(Request $request, string $token): Response
    {
        if (! $request->hasValidSignature()) {
            return $this->errorResponse(
                FormErrorCode::Forbidden,
                'This file download link is invalid or has expired.',
                Response::HTTP_FORBIDDEN,
            );
        }

        $decoded = $this->decodeToken($token);
        if ($decoded === null) {
            return $this->errorResponse(
                FormErrorCode::Forbidden,
                'This file download token is invalid.',
                Response::HTTP_FORBIDDEN,
            );
        }

        [$disk, $path] = $decoded;

        if (! $this->isDiskAllowed($disk)) {
            return $this->errorResponse(
                FormErrorCode::Forbidden,
                'The requested storage disk is not permitted.',
                Response::HTTP_FORBIDDEN,
            );
        }

        // Re-check E06 erasure when submission context is present in the signed URL.
        $erasureCheck = $this->checkSubmissionNotErased($request);
        if ($erasureCheck instanceof JsonResponse) {
            return $erasureCheck;
        }

        // Re-check E08 malware scan status when an upload ledger record exists.
        $scanCheck = $this->checkUploadScanStatus($disk, $path);
        if ($scanCheck instanceof JsonResponse) {
            return $scanCheck;
        }

        $storage = Storage::disk($disk);
        if (! $storage->exists($path)) {
            return $this->errorResponse(
                FormErrorCode::RecordNotFound,
                'The requested file could not be found.',
                Response::HTTP_NOT_FOUND,
            );
        }

        $detectedMime = $storage->mimeType($path);
        $mime = is_string($detectedMime) && trim($detectedMime) !== ''
            ? strtolower(trim($detectedMime))
            : 'application/octet-stream';
        $safeFilename = $this->sanitizeFilename(basename($path));

        $headers = [
            ...self::SECURITY_HEADERS,
            'Content-Type' => $mime,
            'Content-Disposition' => "attachment; filename=\"{$safeFilename}\"",
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ];

        $stream = $storage->readStream($path);
        if (! is_resource($stream)) {
            $contents = $storage->get($path);
            if (! is_string($contents)) {
                return $this->errorResponse(
                    FormErrorCode::RecordNotFound,
                    'The requested file could not be found.',
                    Response::HTTP_NOT_FOUND,
                );
            }

            return new Response($contents, Response::HTTP_OK, $headers);
        }

        return new StreamedResponse(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }, Response::HTTP_OK, $headers);
    }

    /**
     * Match OutboundWebhookDriver's exact token format: base64url("{disk}|{path}").
     *
     * @return array{0: string, 1: string}|null
     */
    private function decodeToken(string $token): ?array
    {
        if (
            $token === ''
            || strlen($token) > self::MAX_TOKEN_LENGTH
            || preg_match('/\A[A-Za-z0-9_-]+\z/', $token) !== 1
        ) {
            return null;
        }

        $remainder = strlen($token) % 4;
        $padded = $remainder === 0 ? $token : $token.str_repeat('=', 4 - $remainder);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);

        if (! is_string($decoded) || ! str_contains($decoded, '|')) {
            return null;
        }

        [$disk, $path] = explode('|', $decoded, 2);

        if (preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $disk) !== 1) {
            return null;
        }

        if (! $this->isSafeRelativePath($path)) {
            return null;
        }

        return [$disk, $path];
    }

    private function isSafeRelativePath(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/')) {
            return false;
        }

        if (str_contains($path, '\\') || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    private function isDiskAllowed(string $disk): bool
    {
        if (! $this->container->bound('config')) {
            return false;
        }

        $config = $this->container->make('config');
        $explicitAllowlist = $config->get('form-builder.integrations.webhooks.allowed_file_disks');
        if (is_array($explicitAllowlist) && $explicitAllowlist !== []) {
            $allowed = [];
            foreach ($explicitAllowlist as $entry) {
                if (is_string($entry) && trim($entry) !== '') {
                    $allowed[] = trim($entry);
                }
            }

            if ($allowed !== [] && ! in_array($disk, $allowed, true)) {
                return false;
            }
        }

        $configuredDisks = $config->get('filesystems.disks', []);

        return is_array($configuredDisks) && array_key_exists($disk, $configuredDisks);
    }

    private function checkSubmissionNotErased(Request $request): ?JsonResponse
    {
        $hasSubmissionId = $request->query->has('submission_id');
        $hasSubmission = $request->query->has('submission');
        if (! $hasSubmissionId && ! $hasSubmission) {
            return null;
        }

        $rawSubmissionId = $hasSubmissionId
            ? $request->query('submission_id')
            : $request->query('submission');
        if (! is_string($rawSubmissionId) || trim($rawSubmissionId) === '') {
            return $this->errorResponse(
                FormErrorCode::RecordNotFound,
                'The requested file could not be found.',
                Response::HTTP_NOT_FOUND,
            );
        }

        $submissionId = trim($rawSubmissionId);
        $query = FormSubmission::query()->withoutGlobalScope('tenant')->withTrashed();

        if ($request->query->has('tenant_id')) {
            $rawTenantId = $request->query('tenant_id');
            if ($rawTenantId !== null && ! is_string($rawTenantId)) {
                return $this->errorResponse(
                    FormErrorCode::RecordNotFound,
                    'The requested file could not be found.',
                    Response::HTTP_NOT_FOUND,
                );
            }

            if (is_string($rawTenantId) && trim($rawTenantId) !== '') {
                try {
                    $tenantId = TenantContext::normalize($rawTenantId);
                } catch (InvalidTenantContextException) {
                    return $this->errorResponse(
                        FormErrorCode::RecordNotFound,
                        'The requested file could not be found.',
                        Response::HTTP_NOT_FOUND,
                    );
                }

                if ($tenantId === null) {
                    $query->whereNull('tenant_id');
                } else {
                    $query->where('tenant_id', $tenantId);
                }
            }
        }

        $submission = $query->whereKey($submissionId)->first();
        if (! $submission instanceof FormSubmission || $submission->trashed() || $submission->anonymised_at !== null) {
            return $this->errorResponse(
                FormErrorCode::RecordNotFound,
                'The requested file could not be found.',
                Response::HTTP_NOT_FOUND,
            );
        }

        return null;
    }

    private function checkUploadScanStatus(string $disk, string $path): ?JsonResponse
    {
        $table = TempUpload::configuredTable();
        if (! Schema::hasTable($table)) {
            return null;
        }

        $upload = TempUpload::query()
            ->where('disk', $disk)
            ->where('path', $path)
            ->orderByDesc('created_at')
            ->first();

        if (! $upload instanceof TempUpload) {
            $upload = TempUpload::query()
                ->where('quarantine_disk', $disk)
                ->where('quarantine_path', $path)
                ->orderByDesc('created_at')
                ->first();
        }

        if (! $upload instanceof TempUpload) {
            return null;
        }

        if ($upload->status === TempUploadStatus::Deleted || $upload->status === TempUploadStatus::Expired) {
            return $this->errorResponse(
                FormErrorCode::RecordNotFound,
                'The requested file could not be found.',
                Response::HTTP_NOT_FOUND,
            );
        }

        if ($upload->scan_status !== ScanStatus::Clean->value) {
            return $this->errorResponse(
                FormErrorCode::Forbidden,
                'This file has not passed security scanning and cannot be downloaded.',
                Response::HTTP_FORBIDDEN,
            );
        }

        return null;
    }

    private function sanitizeFilename(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $sanitized = preg_replace('/["\\\\\r\n\x00-\x1F\x7F]+/', '_', $base);
        $trimmed = is_string($sanitized) ? trim($sanitized) : 'download';

        return $trimmed !== '' ? $trimmed : 'download';
    }

    private function errorResponse(FormErrorCode $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'error' => $code->value,
            'code' => $code->value,
            'message' => $message,
        ], $status, self::SECURITY_HEADERS);
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Enums\ScanStatus;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Enums\UploadSessionStatus;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\ResumableUploadException;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\Config\FileScanningConfig;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Models\FormUploadSession;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Uploads\BeginUploadRequest;
use Eidos\Forms\Uploads\CompleteUploadRequest;
use Eidos\Forms\Uploads\FinalizeResumableUpload;
use Eidos\Forms\Uploads\ResumableUploadManager;
use Eidos\Forms\Uploads\TusUploadDriver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class TusUploadController
{
    private const string CORS_ALLOW_HEADERS = 'X-Form-Context-Token,X-Form-Bot-Clearance,Tus-Resumable,Upload-Length,Upload-Metadata,Upload-Offset,Upload-Checksum,Content-Type';

    private const string CORS_EXPOSE_HEADERS = 'Tus-Resumable,Upload-Offset,Upload-Length,Upload-Expires,Location';

    private const string CORS_ALLOW_METHODS = 'OPTIONS,POST,HEAD,PATCH,DELETE,GET';

    private const string OFFSET_OCTET_STREAM = 'application/offset+octet-stream';

    public function __construct(
        private readonly ResumableUploadManager $manager,
        private readonly FinalizeResumableUpload $finalizer,
        private readonly TempUploadStore $uploads,
        private readonly Container $container,
    ) {}

    public function options(Request $request, string $formKey): Response
    {
        unset($request, $formKey);

        $driver = $this->tusDriver();
        $response = new Response('', Response::HTTP_NO_CONTENT);
        $response->headers->set('Tus-Version', TusUploadDriver::TUS_VERSION);
        $response->headers->set('Tus-Extension', TusUploadDriver::TUS_EXTENSIONS);
        $response->headers->set('Tus-Max-Size', (string) $driver->maxSizeBytes());
        $response->headers->set('Tus-Checksum-Algorithm', implode(',', $driver->supportedChecksumAlgorithms()));
        $response->headers->set('Access-Control-Allow-Methods', self::CORS_ALLOW_METHODS);
        $response->headers->set('Cache-Control', 'no-store');

        return $this->applyTusHeaders($response);
    }

    public function store(Request $request, string $formKey): Response
    {
        $versionError = $this->assertTusVersion($request);
        if ($versionError !== null) {
            return $versionError;
        }

        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->errorResponse(
                InvalidContextTokenException::ERROR_CODE,
                'The form context token is invalid or has expired.',
                InvalidContextTokenException::STATUS_CODE,
            );
        }

        [$context, $form] = $resolved;

        $guardError = $this->guardContext($context);
        if ($guardError !== null) {
            return $guardError;
        }

        if ($request->headers->has('Upload-Defer-Length')) {
            return $this->errorResponse(
                FormErrorCode::InvalidPayload->value,
                'Upload-Defer-Length is not supported.',
                Response::HTTP_BAD_REQUEST,
            );
        }

        $parsedLength = $this->parseNonNegativeIntHeader($request, 'Upload-Length');
        if ($parsedLength === 'missing' || $parsedLength === 'invalid') {
            return $this->errorResponse(
                FormErrorCode::InvalidPayload->value,
                'A valid non-negative Upload-Length header is required.',
                Response::HTTP_BAD_REQUEST,
            );
        }

        if ($parsedLength === 'overflow') {
            return $this->errorResponse(
                FormErrorCode::PayloadTooLarge->value,
                'The upload exceeds the maximum allowed size.',
                413,
            );
        }

        $driver = $this->tusDriver();
        $rawMetadata = $request->header('Upload-Metadata', '');

        try {
            $metadata = $driver->parseUploadMetadata($rawMetadata);
        } catch (ResumableUploadException $exception) {
            return $this->exceptionResponse($exception);
        }

        $field = $metadata['field'] ?? '';
        $matchedFieldPath = $this->matchAllowedField($field, $context);
        if ($matchedFieldPath === null) {
            return $this->forbiddenUploadFieldResponse();
        }

        $authContext = $this->buildAuthContext($request, $form);
        $effective = $this->container->make(SchemaSerializer::class)->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $authContext,
            tenantId: $context->tenantId,
            resolveTenant: false,
        );

        $uploadField = $this->findUploadField($effective['nodes'], $matchedFieldPath, null, $authContext);
        if ($uploadField === null || ! $uploadField->isResumable()) {
            return $this->forbiddenUploadFieldResponse();
        }

        $filename = isset($metadata['filename']) && $metadata['filename'] !== '' ? $metadata['filename'] : 'upload';
        $filetype = isset($metadata['filetype']) && trim($metadata['filetype']) !== '' ? trim($metadata['filetype']) : null;
        $sha256 = isset($metadata['sha256']) && trim($metadata['sha256']) !== '' ? trim($metadata['sha256']) : null;
        $maxFileSizeKb = $uploadField->getMaxFileSizeKb();
        $maxFileSizeBytes = $maxFileSizeKb !== null ? $maxFileSizeKb * 1024 : null;

        try {
            $session = $driver->begin(new BeginUploadRequest(
                formKey: $formKey,
                fieldPath: $matchedFieldPath,
                ownerKey: $context->ownerKey,
                contextIdempotencyKey: $context->idempotencyKey,
                uploadLength: $parsedLength,
                filename: $filename,
                mime: $filetype,
                tenantId: $context->tenantId,
                clientSha256: $sha256,
                chunkSizeBytes: $uploadField->getChunkSizeBytes(),
                maxFileSizeBytes: $maxFileSizeBytes,
                acceptedTypes: $uploadField->getAcceptedTypes(),
                ttlHours: $driver->sessionTtlHours(),
            ));
        } catch (ResumableUploadException $exception) {
            return $this->exceptionResponse($exception);
        } catch (InvalidArgumentException $exception) {
            return $this->errorResponse(
                FormErrorCode::InvalidPayload->value,
                $exception->getMessage(),
                Response::HTTP_BAD_REQUEST,
            );
        }

        $location = $this->sessionLocation($formKey, $session->id);
        $hasUploadBody = $this->isOffsetOctetStream($request);

        if ($hasUploadBody) {
            $stream = $request->getContent(true);
            if (! is_resource($stream)) {
                return $this->errorResponse(
                    FormErrorCode::InvalidPayload->value,
                    'Request body stream is unavailable.',
                    Response::HTTP_BAD_REQUEST,
                );
            }

            $checksumHeader = $request->header('Upload-Checksum');

            try {
                $session = $driver->appendChunk(
                    session: $session,
                    expectedOffset: 0,
                    inputStream: $stream,
                    maxChunkBytes: $driver->chunkSizeBytes(),
                    uploadChecksumHeader: is_string($checksumHeader) ? $checksumHeader : null,
                );
            } catch (ResumableUploadException $exception) {
                $errorResponse = $this->exceptionResponse($exception);
                $errorResponse->headers->set('Location', $location);
                if ($exception->statusCode === 460) {
                    $errorResponse->headers->set('Upload-Offset', (string) $session->upload_offset);
                }

                return $errorResponse;
            } finally {
                fclose($stream);
            }

            if ($session->upload_offset === $session->upload_length && $session->status === UploadSessionStatus::Active) {
                try {
                    $this->finalizer->finalize(
                        session: $session,
                        request: new CompleteUploadRequest(
                            clientSha256: $session->client_sha256,
                            acceptedTypes: $uploadField->getAcceptedTypes(),
                            maxFileSizeBytes: $maxFileSizeBytes,
                            checksumAlgorithm: $session->checksum_algorithm,
                        ),
                        ownerKey: $context->ownerKey,
                        scanConfig: $effective['config']->getFileScanningConfig(),
                        scanOverrides: $uploadField->getScanOverrides(),
                    );
                } catch (ResumableUploadException) {
                    // Domain finalization failure is persisted on the session and surfaced via GET /result.
                }
            }
        }

        $response = new Response('', Response::HTTP_CREATED);
        $response->headers->set('Location', $location);
        $response->headers->set('Upload-Expires', $session->expires_at->utc()->format(DATE_RFC7231));
        $response->headers->set('Cache-Control', 'no-store');

        if ($hasUploadBody) {
            $response->headers->set('Upload-Offset', (string) $session->upload_offset);
        }

        return $this->applyTusHeaders($response);
    }

    public function head(Request $request, string $formKey, string $id): Response
    {
        $versionError = $this->assertTusVersion($request);
        if ($versionError !== null) {
            return $versionError;
        }

        $context = $this->resolveContext($request);
        if ($context === null) {
            return $this->errorResponse(
                InvalidContextTokenException::ERROR_CODE,
                'The form context token is invalid or has expired.',
                InvalidContextTokenException::STATUS_CODE,
            );
        }

        $guardError = $this->guardContext($context);
        if ($guardError !== null) {
            return $guardError;
        }

        $session = $this->findOwnedSession($id, $formKey, $context);
        if ($session === null || $session->expires_at->isPast() || $session->status === UploadSessionStatus::Expired) {
            // Never emit Upload-Offset on 404 (prevents cross-owner existence or progress leaks).
            return $this->notFoundResponse();
        }

        $response = new Response('', Response::HTTP_OK);
        $response->headers->set('Upload-Offset', (string) $session->upload_offset);
        $response->headers->set('Upload-Length', (string) $session->upload_length);
        $response->headers->set('Upload-Expires', $session->expires_at->utc()->format(DATE_RFC7231));
        $response->headers->set('Cache-Control', 'no-store');

        return $this->applyTusHeaders($response);
    }

    public function patch(Request $request, string $formKey, string $id): Response
    {
        $versionError = $this->assertTusVersion($request);
        if ($versionError !== null) {
            return $versionError;
        }

        $context = $this->resolveContext($request);
        if ($context === null) {
            return $this->errorResponse(
                InvalidContextTokenException::ERROR_CODE,
                'The form context token is invalid or has expired.',
                InvalidContextTokenException::STATUS_CODE,
            );
        }

        $guardError = $this->guardContext($context);
        if ($guardError !== null) {
            return $guardError;
        }

        $session = $this->findOwnedSession($id, $formKey, $context);
        if ($session === null) {
            return $this->notFoundResponse();
        }

        if ($session->expires_at->isPast() || $session->status === UploadSessionStatus::Expired) {
            return $this->expiredResponse();
        }

        if (! $this->isOffsetOctetStream($request)) {
            return $this->errorResponse(
                FormErrorCode::InvalidPayload->value,
                'Content-Type must be application/offset+octet-stream.',
                Response::HTTP_UNSUPPORTED_MEDIA_TYPE,
            );
        }

        $expectedOffset = $this->parseNonNegativeIntHeader($request, 'Upload-Offset');
        if ($expectedOffset === 'missing' || $expectedOffset === 'invalid' || $expectedOffset === 'overflow') {
            return $this->errorResponse(
                FormErrorCode::InvalidPayload->value,
                'A valid non-negative Upload-Offset header is required.',
                Response::HTTP_BAD_REQUEST,
            );
        }

        $stream = $request->getContent(true);
        if (! is_resource($stream)) {
            return $this->errorResponse(
                FormErrorCode::InvalidPayload->value,
                'Request body stream is unavailable.',
                Response::HTTP_BAD_REQUEST,
            );
        }

        $driver = $this->tusDriver();
        $checksumHeader = $request->header('Upload-Checksum');

        try {
            $updated = $driver->appendChunk(
                session: $session,
                expectedOffset: $expectedOffset,
                inputStream: $stream,
                maxChunkBytes: $driver->chunkSizeBytes(),
                uploadChecksumHeader: is_string($checksumHeader) ? $checksumHeader : null,
            );
        } catch (ResumableUploadException $exception) {
            $errorResponse = $this->exceptionResponse($exception);
            if ($exception->statusCode === 460 || $exception->errorCode === 'upload_offset_mismatch') {
                $offset = $exception->details['offset'] ?? $session->upload_offset;
                if (is_int($offset)) {
                    $errorResponse->headers->set('Upload-Offset', (string) $offset);
                }
            }

            return $errorResponse;
        } finally {
            fclose($stream);
        }

        if ($updated->upload_offset === $updated->upload_length && $updated->status === UploadSessionStatus::Active) {
            $this->attemptFinalization($updated, $request, $context);
        }

        $response = new Response('', Response::HTTP_NO_CONTENT);
        $response->headers->set('Upload-Offset', (string) $updated->upload_offset);
        $response->headers->set('Upload-Expires', $updated->expires_at->utc()->format(DATE_RFC7231));
        $response->headers->set('Cache-Control', 'no-store');

        return $this->applyTusHeaders($response);
    }

    public function destroy(Request $request, string $formKey, string $id): Response
    {
        $versionError = $this->assertTusVersion($request);
        if ($versionError !== null) {
            return $versionError;
        }

        $context = $this->resolveContext($request);
        if ($context === null) {
            return $this->errorResponse(
                InvalidContextTokenException::ERROR_CODE,
                'The form context token is invalid or has expired.',
                InvalidContextTokenException::STATUS_CODE,
            );
        }

        $guardError = $this->guardContext($context);
        if ($guardError !== null) {
            return $guardError;
        }

        $session = $this->findOwnedSession($id, $formKey, $context);
        if ($session === null || $session->status === UploadSessionStatus::Aborted || $session->status === UploadSessionStatus::Expired) {
            return $this->notFoundResponse();
        }

        if ($session->status === UploadSessionStatus::Completed) {
            return $this->errorResponse(
                FormErrorCode::SessionNotActive->value,
                'Completed upload sessions cannot be terminated.',
                Response::HTTP_CONFLICT,
                ['status' => $session->status->value],
            );
        }

        try {
            $this->tusDriver()->abort($session);
        } catch (ResumableUploadException $exception) {
            return $this->exceptionResponse($exception);
        }

        $response = new Response('', Response::HTTP_NO_CONTENT);
        $response->headers->set('Cache-Control', 'no-store');

        return $this->applyTusHeaders($response);
    }

    public function result(Request $request, string $formKey, string $id): Response
    {
        $versionError = $this->assertTusVersion($request);
        if ($versionError !== null) {
            return $versionError;
        }

        $context = $this->resolveContext($request);
        if ($context === null) {
            return $this->errorResponse(
                InvalidContextTokenException::ERROR_CODE,
                'The form context token is invalid or has expired.',
                InvalidContextTokenException::STATUS_CODE,
            );
        }

        $guardError = $this->guardContext($context);
        if ($guardError !== null) {
            return $guardError;
        }

        $session = $this->findOwnedSession($id, $formKey, $context);
        if ($session === null || $session->status === UploadSessionStatus::Aborted) {
            return $this->notFoundResponse();
        }

        if ($session->status === UploadSessionStatus::Expired) {
            return $this->expiredResponse();
        }

        if ($session->status === UploadSessionStatus::Active) {
            if ($session->expires_at->isPast()) {
                return $this->expiredResponse();
            }

            if ($session->upload_offset < $session->upload_length) {
                return $this->incompleteResponse($session->upload_offset);
            }

            $finalizationOutcome = $this->attemptFinalization($session, $request, $context);
            if ($finalizationOutcome instanceof Response) {
                return $finalizationOutcome;
            }

            if ($finalizationOutcome instanceof TempUpload) {
                return $this->completedUploadResponse($finalizationOutcome, $request, $formKey, $context);
            }

            return $this->completingResponse();
        }

        if ($session->status === UploadSessionStatus::Completing) {
            return $this->completingResponse();
        }

        if ($session->status === UploadSessionStatus::Failed) {
            return $this->failedSessionResponse($session);
        }

        if ($session->temp_upload_id === null || $session->temp_upload_id === '') {
            return $this->notFoundResponse();
        }

        $record = $this->uploads->findRecordById($session->temp_upload_id, $session->tenant_id);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        return $this->completedUploadResponse($record, $request, $formKey, $context);
    }

    private function attemptFinalization(
        FormUploadSession $session,
        Request $request,
        ContextTokenPayload $context,
    ): TempUpload|FormUploadSession|Response {
        [$scanConfig, $scanOverrides, $uploadField] = $this->resolveFieldScanSettings($request, $context, $session->field_path);
        $meta = is_array($session->metadata) ? $session->metadata : [];
        $acceptedTypes = $uploadField instanceof FileUpload
            ? $uploadField->getAcceptedTypes()
            : $this->extractStringList($meta['acceptedTypes'] ?? null);
        $maxFileSizeBytes = $uploadField instanceof FileUpload && $uploadField->getMaxFileSizeKb() !== null
            ? $uploadField->getMaxFileSizeKb() * 1024
            : (isset($meta['maxFileSizeBytes']) && is_int($meta['maxFileSizeBytes']) ? $meta['maxFileSizeBytes'] : null);

        try {
            return $this->finalizer->finalize(
                session: $session,
                request: new CompleteUploadRequest(
                    clientSha256: $session->client_sha256,
                    acceptedTypes: $acceptedTypes,
                    maxFileSizeBytes: $maxFileSizeBytes,
                    checksumAlgorithm: $session->checksum_algorithm,
                ),
                ownerKey: $context->ownerKey,
                scanConfig: $scanConfig,
                scanOverrides: $scanOverrides,
            );
        } catch (ResumableUploadException $exception) {
            return $this->exceptionResponse($exception);
        }
    }

    private function completedUploadResponse(
        TempUpload $record,
        Request $request,
        string $formKey,
        ContextTokenPayload $context,
    ): Response {
        $token = $this->recoverToken($record);
        if ($token === null) {
            return $this->notFoundResponse();
        }

        [$scanConfig, $scanOverrides] = $this->resolveFieldScanSettings($request, $context, $record->field_path);
        $scanFlags = $this->uploads->resolveEffectiveScanFlags($scanConfig, $scanOverrides);
        $canPreview = $record->status === TempUploadStatus::Clean
            || (
                $record->status === TempUploadStatus::Uploaded
                && $record->scan_status === ScanStatus::Skipped->value
                && $this->uploads->canIssuePreview($record, $scanFlags['enabled'] && $scanFlags['require_clean'])
            );

        $recordMeta = is_array($record->meta) ? $record->meta : [];
        $width = isset($recordMeta['width']) && is_int($recordMeta['width']) ? $recordMeta['width'] : null;
        $height = isset($recordMeta['height']) && is_int($recordMeta['height']) ? $recordMeta['height'] : null;
        $mime = $record->detected_mime ?? $record->client_mime ?? 'application/octet-stream';

        $payload = [
            'token' => $token,
            'name' => $record->original_name,
            'size' => $record->size,
            'mime' => $mime,
            'width' => $width,
            'height' => $height,
            'previewUrl' => $canPreview ? $this->uploads->previewUrlFor($formKey, $token, $record->tenant_id) : null,
            'status' => $record->status->value,
            'scan' => $this->uploads->formatScanState($record),
        ];

        $imageMeta = $this->cleanImageMeta($record->status, $mime, $width, $height, $record->checksum_sha256);
        if ($imageMeta !== null) {
            $payload['meta'] = $imageMeta;
        }

        return $this->applyTusHeaders(new JsonResponse($payload, Response::HTTP_OK));
    }

    private function recoverToken(TempUpload $record): ?string
    {
        $filename = pathinfo($record->path, PATHINFO_FILENAME);
        if ($filename === '') {
            return null;
        }

        $token = 'tmp_'.$filename;

        return hash_equals($record->token_hash, hash('sha256', $token)) ? $token : null;
    }

    /**
     * @return array{width: int, height: int, sha256: string}|null
     */
    private function cleanImageMeta(
        TempUploadStatus $status,
        string $mime,
        ?int $width,
        ?int $height,
        ?string $sha256,
    ): ?array {
        if ($status !== TempUploadStatus::Clean) {
            return null;
        }

        $normalizedMime = strtolower(trim($mime));
        if ($normalizedMime === '' || ! str_starts_with($normalizedMime, 'image/') || $normalizedMime === 'image/svg+xml') {
            return null;
        }

        if ($width === null || $width <= 0 || $height === null || $height <= 0) {
            return null;
        }

        if ($sha256 === null || trim($sha256) === '') {
            return null;
        }

        return [
            'width' => $width,
            'height' => $height,
            'sha256' => strtolower(trim($sha256)),
        ];
    }

    private function findOwnedSession(string $id, string $formKey, ContextTokenPayload $context): ?FormUploadSession
    {
        if ($id === '' || $formKey === '') {
            return null;
        }

        $ownerKeyHash = hash('sha256', $context->ownerKey);
        $contextIdempotencyHash = hash('sha256', $context->idempotencyKey);
        $normalizedTenant = TenantContext::normalize($context->tenantId);

        $query = FormUploadSession::query()
            ->where('id', $id)
            ->where('protocol', TusUploadDriver::PROTOCOL)
            ->where('form_key', $formKey)
            ->where('owner_key_hash', $ownerKeyHash)
            ->where('context_idempotency_hash', $contextIdempotencyHash);

        if ($normalizedTenant === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $normalizedTenant);
        }

        $session = $query->first();
        if ($session === null) {
            return null;
        }

        $tenantMatches = $normalizedTenant === null
            ? $session->tenant_id === null
            : ($session->tenant_id !== null && hash_equals($normalizedTenant, $session->tenant_id));

        if (
            ! $tenantMatches
            || ! hash_equals(TusUploadDriver::PROTOCOL, $session->protocol)
            || ! hash_equals($formKey, $session->form_key)
            || ! hash_equals($ownerKeyHash, $session->owner_key_hash)
            || ! hash_equals($contextIdempotencyHash, $session->context_idempotency_hash)
            || $this->matchAllowedField($session->field_path, $context) === null
        ) {
            return null;
        }

        return $session;
    }

    private function assertTusVersion(Request $request): ?JsonResponse
    {
        $version = $request->header('Tus-Resumable');
        if (is_string($version) && trim($version) === TusUploadDriver::TUS_VERSION) {
            return null;
        }

        $response = $this->errorResponse(
            FormErrorCode::InvalidPayload->value,
            'Unsupported Tus-Resumable protocol version.',
            Response::HTTP_PRECONDITION_FAILED,
        );
        $response->headers->set('Tus-Version', TusUploadDriver::TUS_VERSION);

        return $response;
    }

    private function applyTusHeaders(Response $response): Response
    {
        $response->headers->set('Tus-Resumable', TusUploadDriver::TUS_VERSION);
        $response->headers->set('Access-Control-Allow-Headers', self::CORS_ALLOW_HEADERS);
        $response->headers->set('Access-Control-Expose-Headers', self::CORS_EXPOSE_HEADERS);

        return $response;
    }

    private function isOffsetOctetStream(Request $request): bool
    {
        $contentType = $request->header('Content-Type');
        if (! is_string($contentType) || trim($contentType) === '') {
            return false;
        }

        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));

        return $mediaType === self::OFFSET_OCTET_STREAM;
    }

    /**
     * @return int|'missing'|'invalid'|'overflow'
     */
    private function parseNonNegativeIntHeader(Request $request, string $headerName): int|string
    {
        if (! $request->headers->has($headerName)) {
            return 'missing';
        }

        $raw = $request->header($headerName);
        if (! is_string($raw)) {
            return 'invalid';
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return 'missing';
        }

        if (preg_match('/^\d+$/', $trimmed) !== 1) {
            return 'invalid';
        }

        $validated = filter_var($trimmed, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($validated === false) {
            return 'overflow';
        }

        return $validated;
    }

    private function sessionLocation(string $formKey, string $sessionId): string
    {
        if (Route::has('form-builder.uploads.tus.head')) {
            return route('form-builder.uploads.tus.head', ['formKey' => $formKey, 'id' => $sessionId], false);
        }

        $prefix = 'form-builder';
        if ($this->container->bound('config')) {
            $configured = $this->container->make('config')->get('form-builder.route_prefix', 'form-builder');
            if (is_string($configured) && trim($configured, '/') !== '') {
                $prefix = trim($configured, '/');
            }
        }

        return '/'.$prefix.'/'.rawurlencode($formKey).'/uploads/tus/'.rawurlencode($sessionId);
    }

    private function matchAllowedField(string $field, ContextTokenPayload $context): ?string
    {
        if ($field === '') {
            return null;
        }

        if (in_array($field, $context->allowedUploads, true)) {
            return $field;
        }

        $normalized = preg_replace('/\.\d+(?=\.)/', '', $field) ?? $field;
        if (in_array($normalized, $context->allowedUploads, true)) {
            return $normalized;
        }

        return null;
    }

    private function guardContext(ContextTokenPayload $context): ?JsonResponse
    {
        if ($context->purpose === 'preview') {
            return $this->errorResponse(
                FormErrorCode::PreviewTokenReadOnly->value,
                'Preview tokens are read-only and cannot access this endpoint.',
                Response::HTTP_FORBIDDEN,
            );
        }

        if ($context->locked) {
            return $this->errorResponse(
                FormErrorCode::AccessLocked->value,
                'This form is currently locked.',
                Response::HTTP_FORBIDDEN,
            );
        }

        return null;
    }

    private function resolveContext(Request $request): ?ContextTokenPayload
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);

        return $context instanceof ContextTokenPayload ? $context : null;
    }

    /**
     * @return array{0: ContextTokenPayload, 1: AbstractForm}|null
     */
    private function resolveContextAndForm(Request $request): ?array
    {
        $context = $this->resolveContext($request);
        if ($context === null) {
            return null;
        }

        $form = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);
        if (! $form instanceof AbstractForm) {
            $resolved = $this->container->make($context->formClass);
            if (! $resolved instanceof AbstractForm) {
                return null;
            }

            $form = $resolved;
        }

        return [$context, $form];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAuthContext(Request $request, AbstractForm $form): array
    {
        return [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];
    }

    /**
     * @return array{0: FileScanningConfig|null, 1: array<string, bool|string>, 2: FileUpload|null}
     */
    private function resolveFieldScanSettings(
        Request $request,
        ContextTokenPayload $context,
        string $fieldPath,
    ): array {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return [null, [], null];
        }

        [, $form] = $resolved;
        $authContext = $this->buildAuthContext($request, $form);
        $effective = $this->container->make(SchemaSerializer::class)->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $authContext,
            tenantId: $context->tenantId,
            resolveTenant: false,
        );

        $uploadField = $this->findUploadField($effective['nodes'], $fieldPath, null, $authContext);

        return [
            $effective['config']->getFileScanningConfig(),
            $uploadField instanceof FileUpload ? $uploadField->getScanOverrides() : [],
            $uploadField,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     */
    private function findUploadField(array $nodes, string $targetPath, ?string $prefix, array $authContext): ?FileUpload
    {
        foreach ($nodes as $node) {
            if (! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext) || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext)) {
                continue;
            }

            if ($node instanceof BlockBuilder) {
                $containerPrefix = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $dataKey = $node->getDataKey();
                foreach ($node->getBlocks() as $block) {
                    if (! $block->canBeSeen($authContext)) {
                        continue;
                    }

                    $blockPrefix = "{$containerPrefix}.{$block->getType()}.{$dataKey}";
                    $found = $this->findUploadField($block->getSchema(), $targetPath, $blockPrefix, $authContext);
                    if ($found !== null) {
                        return $found;
                    }
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $nextPrefix = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $found = $this->findUploadField([...$node->getChildren(), ...$node->getPivotSchema()], $targetPath, $nextPrefix, $authContext);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node->getPrefix();
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $found = $this->findUploadField($node->getChildren(), $targetPath, $nextPrefix, $authContext);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof FileUpload) {
                $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($path === $targetPath) {
                    return $node;
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function extractStringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $result[] = trim($entry);
            }
        }

        return $result;
    }

    private function tusDriver(): TusUploadDriver
    {
        $driver = $this->manager->driver(TusUploadDriver::PROTOCOL);
        if (! $driver instanceof TusUploadDriver) {
            throw new RuntimeException('Configured tus upload driver must be an instance of TusUploadDriver.');
        }

        return $driver;
    }

    private function completingResponse(): JsonResponse
    {
        $response = new JsonResponse(['status' => UploadSessionStatus::Completing->value], Response::HTTP_ACCEPTED);
        $this->applyTusHeaders($response);

        return $response;
    }

    private function incompleteResponse(int $offset): JsonResponse
    {
        $payload = [
            'error' => FormErrorCode::UploadIncomplete->value,
            'code' => FormErrorCode::UploadIncomplete->value,
            'message' => 'The resumable upload is not complete yet.',
            'details' => ['offset' => $offset],
        ];

        $response = new JsonResponse($payload, Response::HTTP_CONFLICT);
        $this->applyTusHeaders($response);

        return $response;
    }

    private function failedSessionResponse(FormUploadSession $session): JsonResponse
    {
        $error = $session->error ?? 'finalize_failed';

        [$code, $message, $status] = match ($error) {
            'checksum_mismatch', 'size_mismatch', 'head_size_mismatch' => [
                FormErrorCode::ChecksumMismatch->value,
                'The uploaded file checksum does not match the expected value.',
                Response::HTTP_CONFLICT,
            ],
            'upload_mime_not_allowed' => [
                FormErrorCode::UploadMimeNotAllowed->value,
                'The uploaded file type is not allowed for this field.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ],
            'session_corrupt' => [
                FormErrorCode::SessionNotActive->value,
                'The upload session is no longer active.',
                Response::HTTP_CONFLICT,
            ],
            default => [
                FormErrorCode::ServerError->value,
                'The resumable upload could not be finalized.',
                Response::HTTP_INTERNAL_SERVER_ERROR,
            ],
        };

        return $this->errorResponse($code, $message, $status, ['reason' => $error]);
    }

    private function forbiddenUploadFieldResponse(): JsonResponse
    {
        return $this->errorResponse(
            FormErrorCode::ForbiddenUploadField->value,
            'You are not allowed to upload files for this field.',
            Response::HTTP_FORBIDDEN,
        );
    }

    private function notFoundResponse(): JsonResponse
    {
        return $this->errorResponse(
            FormErrorCode::UploadNotFound->value,
            'The requested upload session could not be found.',
            Response::HTTP_NOT_FOUND,
        );
    }

    private function expiredResponse(): JsonResponse
    {
        return $this->errorResponse(
            FormErrorCode::UploadNotFound->value,
            'The upload session has expired.',
            Response::HTTP_GONE,
            ['reason' => 'session_expired'],
        );
    }

    private function exceptionResponse(ResumableUploadException $exception): JsonResponse
    {
        return $this->errorResponse(
            $exception->errorCode,
            $exception->getMessage(),
            $exception->statusCode,
            $exception->details,
        );
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function errorResponse(string $code, string $message, int $status, array $details = []): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = [
            'error' => $code,
            'code' => $code,
            'message' => $message,
        ];

        if ($details !== []) {
            $payload['details'] = $details;
        }

        $response = new JsonResponse($payload, $status);
        $this->applyTusHeaders($response);

        return $response;
    }
}

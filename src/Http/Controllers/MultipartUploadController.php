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
use Eidos\Forms\Layouts\Group;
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
use Eidos\Forms\Uploads\S3MultipartUploadDriver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class MultipartUploadController
{
    public function __construct(
        private readonly ResumableUploadManager $manager,
        private readonly FinalizeResumableUpload $finalizer,
        private readonly TempUploadStore $uploads,
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
    ) {}

    public function begin(Request $request, string $formKey): JsonResponse
    {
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

        $validator = $this->validatorFactory->make($request->all(), [
            'field' => ['required', 'string', 'max:255'],
            'filename' => ['required', 'string', 'max:255'],
            'mime' => ['nullable', 'string', 'max:255'],
            'size' => ['required', 'integer'],
            'sha256' => ['nullable', 'string', 'regex:/^[0-9a-fA-F]{64}$/'],
            'lastModified' => ['nullable', 'integer', 'min:0'],
        ]);

        if ($validator->fails()) {
            return $this->validationErrorResponse($validator->errors()->toArray());
        }

        $rawField = $request->input('field');
        $field = is_string($rawField) ? $rawField : '';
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

        $rawFilename = $request->input('filename');
        $filename = is_string($rawFilename) && $rawFilename !== '' ? $rawFilename : 'upload';
        $rawMime = $request->input('mime');
        $mime = is_string($rawMime) && trim($rawMime) !== '' ? trim($rawMime) : null;
        $rawSize = $request->input('size');
        $size = is_int($rawSize) ? $rawSize : (is_numeric($rawSize) ? (int) $rawSize : 0);
        $rawSha256 = $request->input('sha256');
        $sha256 = is_string($rawSha256) && trim($rawSha256) !== '' ? strtolower(trim($rawSha256)) : null;
        $rawLastModified = $request->input('lastModified');
        $lastModified = is_int($rawLastModified) ? $rawLastModified : (is_numeric($rawLastModified) ? (int) $rawLastModified : null);
        $maxFileSizeKb = $uploadField->getMaxFileSizeKb();
        $maxFileSizeBytes = $maxFileSizeKb !== null ? $maxFileSizeKb * 1024 : null;

        try {
            $session = $this->multipartDriver()->begin(new BeginUploadRequest(
                formKey: $formKey,
                fieldPath: $matchedFieldPath,
                ownerKey: $context->ownerKey,
                contextIdempotencyKey: $context->idempotencyKey,
                uploadLength: max(0, $size),
                filename: $filename,
                mime: $mime,
                tenantId: $context->tenantId,
                clientSha256: $sha256,
                chunkSizeBytes: $uploadField->getChunkSizeBytes(),
                maxFileSizeBytes: $maxFileSizeBytes,
                acceptedTypes: $uploadField->getAcceptedTypes(),
                lastModified: $lastModified,
                ttlHours: $this->sessionTtlHours(),
            ));
        } catch (ResumableUploadException $exception) {
            return $this->exceptionResponse($exception);
        } catch (InvalidArgumentException $exception) {
            return $this->errorResponse(
                FormErrorCode::InvalidPayload->value,
                $exception->getMessage(),
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        return new JsonResponse([
            'sessionId' => $session->id,
            'partSize' => $session->part_size,
            'partCount' => $session->part_count,
            'expiresAt' => $session->expires_at->toIso8601String(),
        ], Response::HTTP_CREATED);
    }

    public function parts(Request $request, string $formKey, string $session): JsonResponse
    {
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

        $record = $this->findOwnedSession($session, $formKey, $context);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'parts' => ['required', 'array', 'min:1'],
            'parts.*.partNumber' => ['required', 'integer', 'min:1'],
            'parts.*.checksum' => ['nullable', 'string', 'max:256'],
        ]);

        if ($validator->fails()) {
            return $this->validationErrorResponse($validator->errors()->toArray());
        }

        $rawParts = $request->input('parts', []);
        /** @var list<array{partNumber: int, checksum?: ?string}> $normalizedParts */
        $normalizedParts = [];

        if (is_array($rawParts)) {
            foreach ($rawParts as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $rawPartNumber = $item['partNumber'] ?? null;
                $partNumber = is_int($rawPartNumber)
                    ? $rawPartNumber
                    : (is_numeric($rawPartNumber) ? (int) $rawPartNumber : 0);

                $rawChecksum = $item['checksum'] ?? null;
                $checksum = is_string($rawChecksum) && trim($rawChecksum) !== ''
                    ? trim($rawChecksum)
                    : null;

                $normalizedParts[] = [
                    'partNumber' => $partNumber,
                    'checksum' => $checksum,
                ];
            }
        }

        try {
            $signed = $this->multipartDriver()->presignParts($record, $normalizedParts);
        } catch (ResumableUploadException $exception) {
            return $this->exceptionResponse($exception);
        }

        return new JsonResponse([
            'parts' => $signed,
        ], Response::HTTP_OK);
    }

    public function show(Request $request, string $formKey, string $session): JsonResponse
    {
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

        $record = $this->findOwnedSession($session, $formKey, $context);
        if ($record === null || $record->expires_at->isPast() || $record->status === UploadSessionStatus::Expired) {
            return $this->notFoundResponse();
        }

        $progress = $this->multipartDriver()->status($record);

        return new JsonResponse([
            'status' => $progress->status->value,
            'partSize' => $progress->partSize,
            'partCount' => $progress->partCount,
            'uploaded' => $progress->uploadedParts,
        ], Response::HTTP_OK);
    }

    public function complete(Request $request, string $formKey, string $session): JsonResponse
    {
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

        $record = $this->findOwnedSession($session, $formKey, $context);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        if ($record->expires_at->isPast() || $record->status === UploadSessionStatus::Expired) {
            return $this->expiredResponse();
        }

        if ($record->status !== UploadSessionStatus::Active) {
            return $this->errorResponse(
                FormErrorCode::SessionNotActive->value,
                'The upload session is no longer active.',
                Response::HTTP_CONFLICT,
                ['status' => $record->status->value],
            );
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'parts' => ['nullable', 'array'],
            'parts.*.partNumber' => ['required', 'integer', 'min:1'],
            'parts.*.etag' => ['required', 'string', 'max:256'],
        ]);

        if ($validator->fails()) {
            return $this->validationErrorResponse($validator->errors()->toArray());
        }

        $rawParts = $request->input('parts', []);
        /** @var list<array{partNumber: int, etag: string}> $normalizedParts */
        $normalizedParts = [];

        if (is_array($rawParts)) {
            foreach ($rawParts as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $rawPartNumber = $item['partNumber'] ?? null;
                $partNumber = is_int($rawPartNumber)
                    ? $rawPartNumber
                    : (is_numeric($rawPartNumber) ? (int) $rawPartNumber : 0);
                $rawEtag = $item['etag'] ?? null;
                $etag = is_string($rawEtag) ? trim($rawEtag) : '';

                $normalizedParts[] = [
                    'partNumber' => $partNumber,
                    'etag' => $etag,
                ];
            }
        }

        [$scanConfig, $scanOverrides, $uploadField] = $this->resolveFieldScanSettings($request, $context, $record->field_path);
        $meta = is_array($record->metadata) ? $record->metadata : [];
        $acceptedTypes = $uploadField instanceof FileUpload
            ? $uploadField->getAcceptedTypes()
            : $this->extractStringList($meta['acceptedTypes'] ?? null);
        $maxFileSizeBytes = $uploadField instanceof FileUpload && $uploadField->getMaxFileSizeKb() !== null
            ? $uploadField->getMaxFileSizeKb() * 1024
            : (isset($meta['maxFileSizeBytes']) && is_int($meta['maxFileSizeBytes']) ? $meta['maxFileSizeBytes'] : null);

        try {
            // Preserve the client_sha256 pinned at begin() so complete() cannot replace it.
            $outcome = $this->finalizer->finalize(
                session: $record,
                request: new CompleteUploadRequest(
                    parts: $normalizedParts,
                    clientSha256: $record->client_sha256,
                    acceptedTypes: $acceptedTypes,
                    maxFileSizeBytes: $maxFileSizeBytes,
                    checksumAlgorithm: $record->checksum_algorithm,
                ),
                ownerKey: $context->ownerKey,
                scanConfig: $scanConfig,
                scanOverrides: $scanOverrides,
            );
        } catch (ResumableUploadException $exception) {
            return $this->exceptionResponse($exception);
        }

        if ($outcome instanceof TempUpload) {
            return $this->completedUploadResponse($outcome, $request, $formKey, $context);
        }

        return new JsonResponse(['status' => UploadSessionStatus::Completing->value], Response::HTTP_ACCEPTED);
    }

    public function result(Request $request, string $formKey, string $session): JsonResponse
    {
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

        $record = $this->findOwnedSession($session, $formKey, $context);
        if ($record === null || $record->status === UploadSessionStatus::Aborted) {
            return $this->notFoundResponse();
        }

        if ($record->status === UploadSessionStatus::Expired) {
            return $this->expiredResponse();
        }

        if ($record->status === UploadSessionStatus::Active) {
            if ($record->expires_at->isPast()) {
                return $this->expiredResponse();
            }

            return $this->errorResponse(
                FormErrorCode::UploadIncomplete->value,
                'The multipart upload has not been completed yet.',
                Response::HTTP_CONFLICT,
                ['offset' => $record->upload_offset],
            );
        }

        if ($record->status === UploadSessionStatus::Completing) {
            return new JsonResponse(['status' => UploadSessionStatus::Completing->value], Response::HTTP_ACCEPTED);
        }

        if ($record->status === UploadSessionStatus::Failed) {
            return $this->failedSessionResponse($record);
        }

        if ($record->temp_upload_id === null || $record->temp_upload_id === '') {
            return $this->notFoundResponse();
        }

        $tempUpload = $this->uploads->findRecordById($record->temp_upload_id, $record->tenant_id);
        if ($tempUpload === null) {
            return $this->notFoundResponse();
        }

        return $this->completedUploadResponse($tempUpload, $request, $formKey, $context);
    }

    public function destroy(Request $request, string $formKey, string $session): Response
    {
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

        $record = $this->findOwnedSession($session, $formKey, $context);
        if ($record === null || $record->status === UploadSessionStatus::Aborted || $record->status === UploadSessionStatus::Expired) {
            return $this->notFoundResponse();
        }

        if ($record->status === UploadSessionStatus::Completed) {
            return $this->errorResponse(
                FormErrorCode::SessionNotActive->value,
                'Completed upload sessions cannot be aborted.',
                Response::HTTP_CONFLICT,
                ['status' => $record->status->value],
            );
        }

        $this->multipartDriver()->abort($record);

        return new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store']);
    }

    private function completedUploadResponse(
        TempUpload $record,
        Request $request,
        string $formKey,
        ContextTokenPayload $context,
    ): JsonResponse {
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

        return new JsonResponse($payload, Response::HTTP_OK);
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
            ->where('protocol', S3MultipartUploadDriver::PROTOCOL)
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
            || ! hash_equals(S3MultipartUploadDriver::PROTOCOL, $session->protocol)
            || ! hash_equals($formKey, $session->form_key)
            || ! hash_equals($ownerKeyHash, $session->owner_key_hash)
            || ! hash_equals($contextIdempotencyHash, $session->context_idempotency_hash)
            || $this->matchAllowedField($session->field_path, $context) === null
        ) {
            return null;
        }

        return $session;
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
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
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

    private function multipartDriver(): S3MultipartUploadDriver
    {
        $driver = $this->manager->driver(S3MultipartUploadDriver::PROTOCOL);
        if (! $driver instanceof S3MultipartUploadDriver) {
            throw new RuntimeException('Configured S3 multipart upload driver must be an instance of S3MultipartUploadDriver.');
        }

        return $driver;
    }

    private function sessionTtlHours(): int
    {
        if (! $this->container->bound('config')) {
            return 24;
        }

        $raw = $this->container->make('config')->get('form-builder.resumable_uploads.session_ttl_hours', 24);

        return is_int($raw) && $raw > 0
            ? $raw
            : (is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 24);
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
                'The multipart upload could not be finalized.',
                Response::HTTP_INTERNAL_SERVER_ERROR,
            ],
        };

        return $this->errorResponse($code, $message, $status, ['reason' => $error]);
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     */
    private function validationErrorResponse(array $errors): JsonResponse
    {
        return new JsonResponse([
            'error' => FormErrorCode::ValidationFailed->value,
            'code' => FormErrorCode::ValidationFailed->value,
            'message' => 'The given data was invalid.',
            'details' => ['errors' => $errors],
            'errors' => $errors,
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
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

        return new JsonResponse($payload, $status);
    }
}

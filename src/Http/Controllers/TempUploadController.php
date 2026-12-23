<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Enums\ScanStatus;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Exceptions\InvalidUploadTokenException;
use Eidos\Forms\Fields\AudioRecorder;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Fields\VideoRecorder;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\Config\FileScanningConfig;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyBotDetection;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Media\MediaDurationInspector;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Offline\OfflineSubmissionService;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class TempUploadController
{
    /** @var list<string> */
    private const INLINE_IMAGE_MIMES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/avif',
    ];

    public function __construct(
        private readonly TempUploadStore $uploads,
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function store(Request $request, string $formKey): JsonResponse
    {
        $isOfflineReplay = $this->isOfflineReplayRequest($request);
        if (
            $isOfflineReplay
            && $request->attributes->get(VerifyBotDetection::OFFLINE_REPLAY_ATTRIBUTE) !== true
            && $this->container->bound(OfflineSubmissionService::class)
        ) {
            try {
                $this->container->make(OfflineSubmissionService::class)->verifyGraceToken(
                    request: $request,
                    formKey: $formKey,
                    enforcePayloadSize: false,
                );
            } catch (FormBuilderException $exception) {
                return new JsonResponse($exception->toArray(), $exception->statusCode);
            }
        }

        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;

        $rules = [
            'file' => ['required', 'file'],
            'field' => ['required', 'string', 'max:255'],
        ];
        if ($isOfflineReplay) {
            $rules['sha256'] = ['nullable', 'string', 'regex:/\A[a-fA-F0-9]{64}\z/'];
        }

        $validator = $this->validatorFactory->make($request->all(), $rules);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $rawField = $request->input('field');
        $field = is_string($rawField) ? $rawField : '';
        $normalizedField = preg_replace('/\.\d+(?=\.)/', '', $field) ?? $field;

        $matchedFieldPath = null;
        if (in_array($field, $context->allowedUploads, true)) {
            $matchedFieldPath = $field;
        } elseif (in_array($normalizedField, $context->allowedUploads, true)) {
            $matchedFieldPath = $normalizedField;
        }

        if ($matchedFieldPath === null) {
            return $this->forbiddenUploadFieldResponse();
        }

        $uploadedFile = $request->file('file');
        if (! $uploadedFile instanceof UploadedFile) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => ['file' => ['A valid file upload is required.']],
            ], 422);
        }

        if ($isOfflineReplay) {
            $rawSha256 = $request->input('sha256');
            if (is_string($rawSha256) && trim($rawSha256) !== '') {
                $expectedSha256 = strtolower(trim($rawSha256));
                $realPath = $uploadedFile->getRealPath();
                $actualSha256 = is_string($realPath) && $realPath !== '' && is_file($realPath)
                    ? @hash_file('sha256', $realPath)
                    : false;

                if (! is_string($actualSha256) || ! hash_equals($expectedSha256, strtolower($actualSha256))) {
                    return new JsonResponse([
                        'error' => FormErrorCode::ChecksumMismatch->value,
                        'code' => FormErrorCode::ChecksumMismatch->value,
                        'message' => $this->translatedMessage(
                            'form-builder::form-builder.upload.checksum_mismatch',
                            'The uploaded file checksum did not match.',
                        ),
                    ], 422);
                }
            }
        }

        $authContext = [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        $effective = $this->container->make(SchemaSerializer::class)->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $authContext,
            tenantId: $context->tenantId,
            resolveTenant: false,
        );

        $uploadField = $this->findUploadField($effective['nodes'], $matchedFieldPath, null, $authContext);
        if ($uploadField === null) {
            return $this->forbiddenUploadFieldResponse();
        }

        $measuredDurationSeconds = null;
        if ($uploadField instanceof AudioRecorder || $uploadField instanceof VideoRecorder) {
            $durationCheck = $this->inspectRecorderDuration($uploadedFile, $uploadField);
            if ($durationCheck['exceeded']) {
                return $this->durationExceededResponse($durationCheck);
            }

            $measuredDurationSeconds = $durationCheck['durationSeconds'];
        }

        $stored = $this->uploads->store(
            file: $uploadedFile,
            ownerKey: $context->ownerKey,
            formId: $context->formId,
            fieldPath: $matchedFieldPath,
            acceptedTypes: $uploadField->getAcceptedTypes(),
            maxSizeKb: $uploadField->getMaxFileSizeKb(),
            minDimensions: $uploadField instanceof ImageUpload ? $uploadField->getMinDimensions() : null,
            tenantId: $context->tenantId,
            aspectRatio: $uploadField instanceof ImageUpload ? $uploadField->getAspectRatio() : null,
            aspectRatioTolerance: $uploadField instanceof ImageUpload ? $uploadField->getAspectRatioTolerance() : null,
            resizeMaxWidth: $uploadField instanceof ImageUpload ? $uploadField->getResizeMaxWidth() : null,
            resizeMaxHeight: $uploadField instanceof ImageUpload ? $uploadField->getResizeMaxHeight() : null,
            convertToWebp: $uploadField instanceof ImageUpload ? $uploadField->shouldConvertToWebp() : false,
            webpQuality: $uploadField instanceof ImageUpload ? $uploadField->getWebpQuality() : 85,
            stripExif: $uploadField instanceof ImageUpload ? $uploadField->shouldStripExif() : false,
            scanConfig: $effective['config']->getFileScanningConfig(),
            scanOverrides: $uploadField->getScanOverrides(),
        );

        if ($measuredDurationSeconds !== null && $this->uploads->isLedgerAvailable()) {
            $this->persistDurationMeta($stored['token'], $context->ownerKey, $context->formId, $context->tenantId, $measuredDurationSeconds);
        }

        $payload = [
            'token' => $stored['token'],
            'name' => $stored['name'],
            'size' => $stored['size'],
            'mime' => $stored['mime'],
            'width' => $stored['width'],
            'height' => $stored['height'],
            'previewUrl' => $stored['previewUrl'],
            'status' => $stored['status'],
            'scan' => $stored['scan'],
        ];

        $imageMeta = $this->cleanImageMeta(
            status: $stored['status'],
            mime: $stored['mime'],
            width: $stored['width'],
            height: $stored['height'],
            sha256: $stored['checksumSha256'],
        );
        if ($imageMeta !== null) {
            $payload['meta'] = $imageMeta;
        }

        return new JsonResponse($payload, 201);
    }

    public function status(Request $request, string $formKey, string $token): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;

        if (! $this->uploads->isLedgerAvailable()) {
            try {
                $meta = $this->uploads->find($token, $context->ownerKey, $formKey, $context->tenantId);
            } catch (InvalidUploadTokenException) {
                return $this->notFoundResponse();
            }

            $metaFieldPath = is_string($meta['fieldPath'] ?? null) ? $meta['fieldPath'] : '';
            [$scanConfig, $scanOverrides] = $this->resolveFieldScanSettings($request, $form, $context, $metaFieldPath);
            $scanFlags = $this->uploads->resolveEffectiveScanFlags($scanConfig, $scanOverrides);

            if ($scanFlags['enabled'] && $scanFlags['require_clean']) {
                return new JsonResponse([
                    'token' => $token,
                    'status' => TempUploadStatus::ScanFailed->value,
                    'scan' => [
                        'status' => ScanStatus::Error->value,
                        'message' => $this->translatedMessage(
                            'form-builder::form-builder.upload.scan_failed',
                            'This file could not be checked for viruses. Please retry the check or upload again.',
                        ),
                    ],
                    'previewUrl' => null,
                ], 200);
            }

            return new JsonResponse([
                'token' => $token,
                'status' => TempUploadStatus::Uploaded->value,
                'scan' => ['status' => ScanStatus::Skipped->value],
                'previewUrl' => $this->uploads->previewUrlFor($formKey, $token, $context->tenantId),
            ], 200);
        }

        $record = $this->uploads->findRecordForStatus($token, $context->ownerKey, $formKey, $context->tenantId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        $canPreview = $this->isRecordPreviewable(
            $record,
            fn (): array => $this->resolveFieldScanSettings($request, $form, $context, $record->field_path),
        );

        $payload = [
            'token' => $token,
            'status' => $record->status->value,
            'scan' => $this->uploads->formatScanState($record),
            'previewUrl' => $canPreview ? $this->uploads->previewUrlFor($formKey, $token, $context->tenantId) : null,
        ];

        $recordMeta = is_array($record->meta) ? $record->meta : [];
        $width = isset($recordMeta['width']) && is_int($recordMeta['width']) ? $recordMeta['width'] : null;
        $height = isset($recordMeta['height']) && is_int($recordMeta['height']) ? $recordMeta['height'] : null;
        $imageMeta = $this->cleanImageMeta(
            status: $record->status->value,
            mime: $record->detected_mime ?? $record->client_mime,
            width: $width,
            height: $height,
            sha256: $record->checksum_sha256,
        );
        if ($imageMeta !== null) {
            $payload['meta'] = $imageMeta;
        }

        return new JsonResponse($payload, 200);
    }

    public function rescan(Request $request, string $formKey, string $token): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;

        $record = $this->uploads->findRecordForStatus($token, $context->ownerKey, $formKey, $context->tenantId);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        if (! in_array($record->field_path, $context->allowedUploads, true)) {
            return $this->forbiddenUploadFieldResponse();
        }

        [$scanConfig, $scanOverrides, $uploadField] = $this->resolveFieldScanSettings($request, $form, $context, $record->field_path);
        if (! $uploadField instanceof FileUpload) {
            return $this->forbiddenUploadFieldResponse();
        }

        $scanCoordinator = $this->uploads->getScanCoordinator();
        if ($scanCoordinator === null) {
            return $this->rescanNotAllowedResponse();
        }

        try {
            $scanCoordinator->requestRescan($record, $scanConfig, $scanOverrides);
        } catch (InvalidUploadTokenException) {
            return $this->notFoundResponse();
        } catch (FormBuilderException $exception) {
            if ($exception->errorCode === FormErrorCode::RescanNotAllowed->value) {
                return $this->rescanNotAllowedResponse($exception->getMessage());
            }

            throw $exception;
        }

        return new JsonResponse([
            'status' => TempUploadStatus::Scanning->value,
        ], 202);
    }

    public function preview(Request $request, string $formKey, string $token): Response
    {
        $tenantContext = $this->tenantContext ?? new TenantContext($this->container);
        $allowStateless = $tenantContext->allowStatelessSignedPreviews();

        try {
            $resolvedTenantId = $tenantContext->resolveNormalized($request, enforceStrict: ! $allowStateless);
        } catch (InvalidTenantContextException) {
            return $this->invalidTenantContextResponse();
        }

        $rawTs = $request->query('ts');
        $tenantSegment = is_string($rawTs) && $rawTs !== '' ? $rawTs : null;
        $ledgerAvailable = $this->uploads->isLedgerAvailable();

        if ($ledgerAvailable) {
            $record = $this->uploads->findRecordForPreview(
                token: $token,
                formId: $formKey,
                tenantId: $resolvedTenantId,
                tenantSegment: $tenantSegment,
                allowStatelessSegment: $allowStateless,
            );

            if ($record === null) {
                return $this->notFoundResponse();
            }

            if (! $this->isRecordPreviewable(
                $record,
                fn (): array => $this->resolveRawScanSettingsForFormKey($formKey, $record->field_path),
            )) {
                return $this->notFoundResponse();
            }
        }

        try {
            $meta = $this->uploads->findForPreview(
                token: $token,
                formId: $formKey,
                tenantId: $resolvedTenantId,
                tenantSegment: $tenantSegment,
                allowStatelessSegment: $allowStateless,
            );
        } catch (InvalidUploadTokenException) {
            return $this->notFoundResponse();
        }

        if (! $ledgerAvailable) {
            $metaFieldPath = is_string($meta['fieldPath'] ?? null) ? $meta['fieldPath'] : '';
            [$scanConfig, $scanOverrides] = $this->resolveRawScanSettingsForFormKey($formKey, $metaFieldPath);
            $scanFlags = $this->uploads->resolveEffectiveScanFlags($scanConfig, $scanOverrides);
            if ($scanFlags['enabled'] && $scanFlags['require_clean']) {
                return $this->notFoundResponse();
            }
        }

        $disk = is_string($meta['disk'] ?? null) && $meta['disk'] !== '' ? $meta['disk'] : 'local';
        $storedPath = is_string($meta['storedPath'] ?? null) ? $meta['storedPath'] : '';
        $mime = is_string($meta['mime'] ?? null) && $meta['mime'] !== ''
            ? strtolower(trim($meta['mime']))
            : 'application/octet-stream';
        $originalName = is_string($meta['originalName'] ?? null) && $meta['originalName'] !== ''
            ? $meta['originalName']
            : 'download';

        $storage = Storage::disk($disk);
        if ($storedPath === '' || ! $storage->exists($storedPath)) {
            return $this->notFoundResponse();
        }

        // Force attachment for SVG and all non-raster-image MIME types.
        $isSafeInlineImage = in_array($mime, self::INLINE_IMAGE_MIMES, true);
        $disposition = $isSafeInlineImage ? 'inline' : 'attachment';
        $safeFilename = $this->sanitizeDownloadFilename($originalName);

        $headers = [
            'Content-Type' => $mime,
            'Content-Disposition' => "{$disposition}; filename=\"{$safeFilename}\"",
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; media-src 'self'; sandbox",
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'private, no-store',
        ];

        $stream = $storage->readStream($storedPath);
        if (! is_resource($stream)) {
            $contents = $storage->get($storedPath);
            if (! is_string($contents)) {
                return $this->notFoundResponse();
            }

            return new Response($contents, 200, $headers);
        }

        return new StreamedResponse(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }, 200, $headers);
    }

    public function destroy(Request $request, string $formKey, string $token): Response
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload) {
            return $this->invalidContextResponse();
        }

        if (! $this->uploads->delete($token, $context->ownerKey, $formKey, $context->tenantId)) {
            return $this->notFoundResponse();
        }

        return new Response('', 204);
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

    private function sanitizeDownloadFilename(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $sanitized = preg_replace('/["\\\\\r\n\x00-\x1F\x7F]+/', '_', $base);
        $trimmed = is_string($sanitized) ? trim($sanitized) : 'download';

        return $trimmed !== '' ? $trimmed : 'download';
    }

    /**
     * @return array{0: ContextTokenPayload, 1: AbstractForm}|null
     */
    private function resolveContextAndForm(Request $request): ?array
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload) {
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

    private function forbiddenUploadFieldResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => 'forbidden_upload_field',
            'code' => 'forbidden_upload_field',
            'message' => $this->translatedMessage(
                'form-builder::form-builder.errors.forbidden_upload_field',
                'You are not allowed to upload files for this field.',
            ),
        ], 403);
    }

    private function invalidContextResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => InvalidContextTokenException::ERROR_CODE,
            'code' => InvalidContextTokenException::ERROR_CODE,
            'message' => 'The form context token is invalid or has expired.',
        ], InvalidContextTokenException::STATUS_CODE);
    }

    private function invalidTenantContextResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => InvalidTenantContextException::ERROR_CODE,
            'code' => InvalidTenantContextException::ERROR_CODE,
            'message' => $this->translatedMessage(
                'form-builder::form-builder.errors.invalid_tenant_context',
                'A valid tenant context is required for this form.',
            ),
        ], InvalidTenantContextException::STATUS_CODE);
    }

    private function notFoundResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => InvalidUploadTokenException::ERROR_CODE,
            'code' => InvalidUploadTokenException::ERROR_CODE,
            'message' => $this->translatedMessage(
                'form-builder::form-builder.errors.upload_not_found',
                'The requested upload could not be found.',
            ),
        ], InvalidUploadTokenException::STATUS_CODE);
    }

    /**
     * @return array{0: FileScanningConfig|null, 1: array<string, bool|string>, 2: FileUpload|null}
     */
    private function resolveFieldScanSettings(
        Request $request,
        AbstractForm $form,
        ContextTokenPayload $context,
        string $fieldPath,
    ): array {
        $authContext = [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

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
     * @return array{0: FileScanningConfig|null, 1: array<string, bool|string>}
     */
    private function resolveRawScanSettingsForFormKey(string $formKey, string $fieldPath): array
    {
        if (! $this->container->bound(FormBuilderRegistry::class)) {
            return [null, []];
        }

        $registry = $this->container->make(FormBuilderRegistry::class);
        if (! $registry->hasForm($formKey)) {
            return [null, []];
        }

        $form = $registry->resolve($formKey);
        $field = $this->findRawUploadField($form->resolvedSchema(), $fieldPath, null);

        return [
            $form->getConfig()->getFileScanningConfig(),
            $field instanceof FileUpload ? $field->getScanOverrides() : [],
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    private function findRawUploadField(array $nodes, string $targetPath, ?string $prefix): ?FileUpload
    {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPrefix = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $dataKey = $node->getDataKey();
                foreach ($node->getBlocks() as $block) {
                    $blockPrefix = "{$containerPrefix}.{$block->getType()}.{$dataKey}";
                    $found = $this->findRawUploadField($block->getSchema(), $targetPath, $blockPrefix);
                    if ($found !== null) {
                        return $found;
                    }
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $nextPrefix = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $found = $this->findRawUploadField([...$node->getChildren(), ...$node->getPivotSchema()], $targetPath, $nextPrefix);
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

                $found = $this->findRawUploadField($node->getChildren(), $targetPath, $nextPrefix);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof FileUpload && CapabilityAllowlistCollector::joinPath($prefix, $node->getName()) === $targetPath) {
                return $node;
            }
        }

        return null;
    }

    /**
     * @param  callable(): array{0: FileScanningConfig|null, 1: array<string, bool|string>}  $scanSettingsResolver
     */
    private function isRecordPreviewable(TempUpload $record, callable $scanSettingsResolver): bool
    {
        if ($record->status === TempUploadStatus::Clean) {
            return true;
        }

        if ($record->status !== TempUploadStatus::Uploaded || $record->scan_status !== ScanStatus::Skipped->value) {
            return false;
        }

        [$scanConfig, $scanOverrides] = $scanSettingsResolver();
        $scanFlags = $this->uploads->resolveEffectiveScanFlags($scanConfig, $scanOverrides);

        return $this->uploads->canIssuePreview($record, $scanFlags['enabled'] && $scanFlags['require_clean']);
    }

    private function rescanNotAllowedResponse(?string $fallback = null): JsonResponse
    {
        return new JsonResponse([
            'error' => FormErrorCode::RescanNotAllowed->value,
            'code' => FormErrorCode::RescanNotAllowed->value,
            'message' => $this->translatedMessage(
                'form-builder::form-builder.errors.rescan_not_allowed',
                $fallback ?? 'This upload cannot be rescanned in its current state.',
            ),
        ], 409);
    }

    private function isOfflineReplayRequest(Request $request): bool
    {
        return $request->header(OfflineSubmissionService::REPLAY_HEADER) === '1'
            || $request->attributes->get(VerifyBotDetection::OFFLINE_REPLAY_ATTRIBUTE) === true;
    }

    private function translatedMessage(string $key, string $fallback): string
    {
        $translated = trans($key);

        return is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : $fallback;
    }

    /**
     * @return array{width: int, height: int, sha256: string}|null
     */
    private function cleanImageMeta(
        string $status,
        ?string $mime,
        ?int $width,
        ?int $height,
        ?string $sha256,
    ): ?array {
        if ($status !== TempUploadStatus::Clean->value) {
            return null;
        }

        $normalizedMime = $mime !== null ? strtolower(trim($mime)) : '';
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

    /**
     * @return array{
     *     durationSeconds: float|null,
     *     method: 'ffprobe'|'size_ceiling'|'unavailable',
     *     exceeded: bool,
     *     maxAllowedBytes: int|null,
     *     maxDurationSeconds: int,
     * }
     */
    private function inspectRecorderDuration(UploadedFile $uploadedFile, AudioRecorder|VideoRecorder $field): array
    {
        $maxDuration = $field->getMaxDuration();
        $realPath = $uploadedFile->getRealPath();
        if (! is_string($realPath) || $realPath === '') {
            return [
                'durationSeconds' => null,
                'method' => 'unavailable',
                'exceeded' => false,
                'maxAllowedBytes' => null,
                'maxDurationSeconds' => $maxDuration,
            ];
        }

        $bitsPerSecond = $field instanceof AudioRecorder
            ? $field->getAudioBitsPerSecond()
            : $field->getVideoBitsPerSecond();
        $rawSize = $uploadedFile->getSize();
        $fileSize = is_int($rawSize) && $rawSize >= 0 ? $rawSize : null;

        $inspector = $this->resolveDurationInspector();
        $result = $inspector->inspect(
            filePath: $realPath,
            maxDurationSeconds: $maxDuration,
            bitsPerSecond: $bitsPerSecond,
            fileSizeBytes: $fileSize,
        );

        return [
            ...$result,
            'maxDurationSeconds' => $maxDuration,
        ];
    }

    private function resolveDurationInspector(): MediaDurationInspector
    {
        if ($this->container->bound(MediaDurationInspector::class)) {
            return $this->container->make(MediaDurationInspector::class);
        }

        $ffprobePath = null;
        $toleranceSeconds = 1.0;

        if ($this->container->bound('config')) {
            $config = $this->container->make('config');
            $rawPath = $config->get('form-builder.media_capture.ffprobe_path');
            if (is_string($rawPath) && trim($rawPath) !== '') {
                $ffprobePath = trim($rawPath);
            }

            $rawTolerance = $config->get('form-builder.media_capture.duration_tolerance_seconds', 1.0);
            if (is_numeric($rawTolerance)) {
                $candidate = (float) $rawTolerance;
                if (is_finite($candidate) && $candidate >= 0.0) {
                    $toleranceSeconds = $candidate;
                }
            }
        }

        return new MediaDurationInspector(
            ffprobePath: $ffprobePath,
            toleranceSeconds: $toleranceSeconds,
        );
    }

    /**
     * @param  array{
     *     durationSeconds: float|null,
     *     method: 'ffprobe'|'size_ceiling'|'unavailable',
     *     exceeded: bool,
     *     maxAllowedBytes: int|null,
     *     maxDurationSeconds: int,
     * }  $check
     */
    private function durationExceededResponse(array $check): JsonResponse
    {
        $message = $this->translatedMessage(
            'form-builder::form-builder.upload.duration_exceeded',
            'The recording exceeds the maximum allowed duration.',
        );

        /** @var array<string, mixed> $details */
        $details = [
            'reason' => 'duration_exceeded',
            'method' => $check['method'],
            'maxDurationSeconds' => $check['maxDurationSeconds'],
        ];

        if ($check['durationSeconds'] !== null) {
            $details['durationSeconds'] = $check['durationSeconds'];
        }
        if ($check['maxAllowedBytes'] !== null) {
            $details['maxAllowedBytes'] = $check['maxAllowedBytes'];
        }

        return new JsonResponse([
            'error' => FormErrorCode::ValidationFailed->value,
            'code' => FormErrorCode::ValidationFailed->value,
            'message' => $message,
            'details' => $details,
            'errors' => [
                'file' => [$message],
            ],
        ], 422);
    }

    private function persistDurationMeta(
        string $token,
        string $ownerKey,
        string $formId,
        int|string|null $tenantId,
        float $durationSeconds,
    ): void {
        $record = $this->uploads->findRecordForStatus($token, $ownerKey, $formId, $tenantId);
        if ($record === null) {
            return;
        }

        $meta = is_array($record->meta) ? $record->meta : [];
        $meta['duration_seconds'] = $durationSeconds;
        $record->meta = $meta;
        $record->save();
    }
}

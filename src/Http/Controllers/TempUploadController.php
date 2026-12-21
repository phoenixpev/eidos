<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Exceptions\InvalidUploadTokenException;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextTokenPayload;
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
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;

        $validator = $this->validatorFactory->make($request->all(), [
            'file' => ['required', 'file'],
            'field' => ['required', 'string', 'max:255'],
        ]);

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
            return new JsonResponse([
                'error' => 'forbidden_upload_field',
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.errors.forbidden_upload_field',
                    'You are not allowed to upload files for this field.',
                ),
            ], 403);
        }

        $uploadedFile = $request->file('file');
        if (! $uploadedFile instanceof UploadedFile) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => ['file' => ['A valid file upload is required.']],
            ], 422);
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
        if (! $uploadField instanceof FileUpload) {
            return new JsonResponse([
                'error' => 'forbidden_upload_field',
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.errors.forbidden_upload_field',
                    'You are not allowed to upload files for this field.',
                ),
            ], 403);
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
        );

        return new JsonResponse([
            'token' => $stored['token'],
            'name' => $stored['name'],
            'size' => $stored['size'],
            'mime' => $stored['mime'],
            'width' => $stored['width'],
            'height' => $stored['height'],
            'previewUrl' => $stored['previewUrl'],
        ], 201);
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
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'private, max-age=300',
        ];

        if ($disposition === 'attachment') {
            $headers['Content-Security-Policy'] = 'sandbox';
        }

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
            if (! $this->nodeCanBeSeen($node, $authContext) || ! $this->nodeCanBeEdited($node, $authContext)) {
                continue;
            }

            if ($node instanceof BlockBuilder) {
                $containerPrefix = $this->joinPath($prefix, $node->getName());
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
                $nextPrefix = $this->joinPath($prefix, $node->getName());
                $found = $this->findUploadField([...$node->getChildren(), ...$node->getPivotSchema()], $targetPath, $nextPrefix, $authContext);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $found = $this->findUploadField($node->getChildren(), $targetPath, $nextPrefix, $authContext);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof FileUpload) {
                $path = $this->joinPath($prefix, $node->getName());
                if ($path === $targetPath) {
                    return $node;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function nodeCanBeSeen(NodeContract $node, array $context): bool
    {
        if (method_exists($node, 'canBeSeen')) {
            return $node->canBeSeen($context) !== false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function nodeCanBeEdited(NodeContract $node, array $context): bool
    {
        if (method_exists($node, 'canBeEdited')) {
            return $node->canBeEdited($context) !== false;
        }

        return true;
    }

    private function joinPath(?string $prefix, string $segment): string
    {
        if ($prefix === null || $prefix === '') {
            return $segment;
        }

        return $segment === '' ? $prefix : "{$prefix}.{$segment}";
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

    private function invalidContextResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => InvalidContextTokenException::ERROR_CODE,
            'message' => 'The form context token is invalid or has expired.',
        ], InvalidContextTokenException::STATUS_CODE);
    }

    private function invalidTenantContextResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => InvalidTenantContextException::ERROR_CODE,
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
            'message' => $this->translatedMessage(
                'form-builder::form-builder.errors.upload_not_found',
                'The requested upload could not be found.',
            ),
        ], InvalidUploadTokenException::STATUS_CODE);
    }

    private function translatedMessage(string $key, string $fallback): string
    {
        $translated = trans($key);

        return is_string($translated) ? $translated : $fallback;
    }
}

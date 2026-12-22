<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidPrivacyStateException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Privacy\Masking\RevealService;
use Eidos\Forms\Privacy\PrivacyDefaultsResolver;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use JsonException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class FieldRevealController
{
    private const FILE_URL_TTL_SECONDS = 60;

    /** @var array<string, string> */
    private const array REVEAL_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    /** @var list<string> */
    private const array INLINE_IMAGE_MIMES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/avif',
    ];

    public function __construct(
        private readonly RevealService $revealService,
        private readonly SchemaSerializer $serializer,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function reveal(Request $request, string $formKey, string $field): JsonResponse
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload || ! hash_equals($context->formId, $formKey)) {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'code' => InvalidContextTokenException::ERROR_CODE,
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.errors.invalid_context_token',
                    'The form context token is invalid or has expired.',
                ),
            ], InvalidContextTokenException::STATUS_CODE, $this->revealHeaders($request));
        }

        $form = $this->resolveForm($request, $context);
        if (! $form instanceof AbstractForm) {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'code' => InvalidContextTokenException::ERROR_CODE,
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.errors.invalid_context_token',
                    'The form context token references an invalid form class.',
                ),
            ], InvalidContextTokenException::STATUS_CODE, $this->revealHeaders($request));
        }

        if ($field === '' || str_contains($field, '..') || str_contains($field, "\0")) {
            return $this->unknownFieldResponse($request);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'maskToken' => ['required', 'string', 'max:8192'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => $validator->errors()->first() ?: 'The given data was invalid.',
                'details' => [
                    'errors' => $validator->errors()->toArray(),
                ],
            ], Response::HTTP_UNPROCESSABLE_ENTITY, $this->revealHeaders($request));
        }

        $user = $request->user();
        $viewer = $user instanceof Authenticatable ? $user : null;

        $authContext = [
            'user' => $viewer,
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        $effective = $this->serializer->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $authContext,
            tenantId: $context->tenantId,
            resolveTenant: false,
        );

        $subject = $form->getRecord();
        if ($subject === null && $context->submissionId !== null && $context->submissionId !== '') {
            $subject = FormSubmission::query()
                ->forTenant($context->tenantId)
                ->whereKey($context->submissionId)
                ->first();
        }

        $found = $this->findFieldWithVisibility($effective['nodes'], $field, null, null, $authContext, true, [], $subject);

        if ($found === null) {
            return $this->unknownFieldResponse($request);
        }

        [$targetField, $canSee, $inheritedCategories] = $found;

        $defaultsResolver = $this->container->bound(PrivacyDefaultsResolver::class)
            ? $this->container->make(PrivacyDefaultsResolver::class)
            : new PrivacyDefaultsResolver($this->container);

        $privacy = $defaultsResolver->resolve(
            field: $targetField,
            formDefaults: $this->resolveFormPrivacyDefaults($effective['config']),
            inheritedCategories: $inheritedCategories,
        );

        if ($privacy['masked'] === null || ! $privacy['revealable']) {
            return new JsonResponse([
                'error' => FormErrorCode::RevealForbidden->value,
                'code' => FormErrorCode::RevealForbidden->value,
                'message' => 'This field is not configured to allow reveal.',
            ], Response::HTTP_FORBIDDEN, $this->revealHeaders($request));
        }

        $rawMaskToken = $request->input('maskToken');
        $rawReason = $request->input('reason');
        $maskToken = is_string($rawMaskToken) ? $rawMaskToken : '';
        $reason = is_string($rawReason) ? $rawReason : null;

        $valueLoader = function (array $claims) use ($form, $context, $targetField, $field, $subject): mixed {
            if ($claims['submissionId'] !== null && $claims['submissionId'] !== '') {
                if (
                    $context->submissionId === null
                    || $context->submissionId === ''
                    || ! hash_equals($context->submissionId, $claims['submissionId'])
                ) {
                    throw InvalidPrivacyStateException::revealForbidden('Mask token submission does not match the current context.');
                }

                $submission = ($subject instanceof FormSubmission && hash_equals($subject->id, $claims['submissionId']))
                    ? $subject
                    : FormSubmission::query()
                        ->forTenant($context->tenantId)
                        ->whereKey($claims['submissionId'])
                        ->first();

                if (! $submission instanceof FormSubmission) {
                    return null;
                }

                $payload = $submission->getAttribute('payload');

                return is_array($payload) ? PathResolver::get($payload, $field) : null;
            }

            $record = $form->getRecord();
            if (! $record instanceof Model) {
                return null;
            }

            if (
                $claims['subjectType'] !== null
                && ($record::class !== $claims['subjectType'] || (string) $record->getKey() !== (string) $claims['subjectId'])
            ) {
                throw InvalidPrivacyStateException::revealForbidden('Mask token subject does not match the current record.');
            }

            return $this->readRecordValue($record, $targetField, $field);
        };

        try {
            $result = $this->revealService->reveal(
                maskToken: $maskToken,
                tenantId: $context->tenantId,
                formKey: $context->formId,
                fieldPath: $field,
                viewerKey: $context->ownerKey,
                viewer: $viewer,
                subject: $subject,
                canSee: $canSee,
                ability: $privacy['revealAbility'],
                reasonPolicy: $privacy['revealReason'],
                reason: $reason,
                remaskAfterSeconds: $privacy['remaskAfter'],
                categories: $privacy['categories'],
                valueLoader: $valueLoader,
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
                requestId: $this->resolveRequestId($request),
            );
        } catch (FormBuilderException $exception) {
            if ($exception->statusCode >= 500) {
                $this->reportException($exception);
            }

            return new JsonResponse(
                $exception->toArray(),
                $exception->statusCode,
                $this->revealHeaders($request),
            );
        }

        if ($targetField instanceof FileUpload) {
            $filePayload = $this->buildSignedFileReveal(
                field: $targetField,
                value: $result['value'],
                formKey: $context->formId,
                fieldPath: $field,
                viewer: $viewer,
                tenantId: $context->tenantId,
            );

            return new JsonResponse([
                'value' => null,
                'file' => $filePayload,
                'remaskAfterSeconds' => $result['remaskAfterSeconds'],
                'maxExtensions' => $result['maxExtensions'],
                'accessLogId' => $result['accessLogId'],
            ], Response::HTTP_OK, $this->revealHeaders($request));
        }

        return new JsonResponse([
            'value' => $result['value'],
            'remaskAfterSeconds' => $result['remaskAfterSeconds'],
            'maxExtensions' => $result['maxExtensions'],
            'accessLogId' => $result['accessLogId'],
        ], Response::HTTP_OK, $this->revealHeaders($request));
    }

    public function revealFile(Request $request, string $formKey, string $field): Response
    {
        if (! $request->hasValidSignature()) {
            return $this->forbiddenFileResponse($request);
        }

        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return new JsonResponse([
                'error' => FormErrorCode::Unauthenticated->value,
                'code' => FormErrorCode::Unauthenticated->value,
                'message' => 'Authentication is required to access this file.',
            ], Response::HTTP_UNAUTHORIZED, $this->revealHeaders($request));
        }

        try {
            $currentTenant = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse(
                $exception->toArray(),
                $exception->statusCode,
                $this->revealHeaders($request),
            );
        }

        $rawToken = $request->query('ft');
        if (! is_string($rawToken) || trim($rawToken) === '') {
            return $this->forbiddenFileResponse($request);
        }

        try {
            $json = Crypt::decryptString(trim($rawToken));
            $claims = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return $this->forbiddenFileResponse($request);
        }

        if (! is_array($claims) || ($claims['v'] ?? null) !== 1) {
            return $this->forbiddenFileResponse($request);
        }

        $tokenFormKey = $claims['formKey'] ?? null;
        $tokenFieldPath = $claims['fieldPath'] ?? null;
        $tokenViewerType = $claims['viewerType'] ?? null;
        $tokenViewerId = $claims['viewerId'] ?? null;
        $tokenTenantId = $claims['tenantId'] ?? null;
        $issuedAt = $claims['iat'] ?? null;
        $expiresAt = $claims['exp'] ?? null;
        $disk = $claims['disk'] ?? null;
        $path = $claims['path'] ?? null;
        $mime = $claims['mime'] ?? null;
        $name = $claims['name'] ?? null;

        if (
            ! is_string($tokenFormKey)
            || ! is_string($tokenFieldPath)
            || ! is_string($tokenViewerId)
            || ! is_string($tokenTenantId)
            || ! is_int($issuedAt)
            || ! is_int($expiresAt)
            || ! is_string($disk) || trim($disk) === ''
            || ! is_string($path) || trim($path) === ''
        ) {
            return $this->forbiddenFileResponse($request);
        }

        $now = CarbonImmutable::now('UTC')->getTimestamp();
        if ($expiresAt < $now || $expiresAt < $issuedAt || ($expiresAt - $issuedAt) > self::FILE_URL_TTL_SECONDS) {
            return new JsonResponse([
                'error' => FormErrorCode::MaskTokenExpired->value,
                'code' => FormErrorCode::MaskTokenExpired->value,
                'message' => 'This file reveal link has expired.',
            ], Response::HTTP_GONE, $this->revealHeaders($request));
        }

        $currentViewerId = (string) $user->getAuthIdentifier();
        if (
            ! is_string($tokenViewerType)
            || $tokenViewerType === ''
            || ! hash_equals($formKey, $tokenFormKey)
            || ! hash_equals($field, $tokenFieldPath)
            || ! hash_equals($user::class, $tokenViewerType)
            || ! hash_equals($currentViewerId, $tokenViewerId)
            || ! hash_equals($currentTenant ?? '', $tokenTenantId)
        ) {
            return $this->forbiddenFileResponse($request);
        }

        if (str_contains($path, "\0") || str_contains($path, '..')) {
            return $this->forbiddenFileResponse($request);
        }

        $storage = Storage::disk($disk);
        if (! $storage->exists($path)) {
            return new JsonResponse([
                'error' => FormErrorCode::RecordNotFound->value,
                'code' => FormErrorCode::RecordNotFound->value,
                'message' => 'The requested file could not be found.',
            ], Response::HTTP_NOT_FOUND, $this->revealHeaders($request));
        }

        $detectedMime = $storage->mimeType($path);
        $normalizedDetectedMime = is_string($detectedMime) && trim($detectedMime) !== ''
            ? strtolower(trim($detectedMime))
            : null;
        $normalizedClaimedMime = is_string($mime) && trim($mime) !== ''
            ? strtolower(trim($mime))
            : null;
        $resolvedMime = $normalizedDetectedMime ?? $normalizedClaimedMime ?? 'application/octet-stream';
        $isSafeInline = $normalizedDetectedMime !== null
            && in_array($normalizedDetectedMime, self::INLINE_IMAGE_MIMES, true);
        $disposition = $isSafeInline ? 'inline' : 'attachment';
        $safeFilename = $this->sanitizeDownloadFilename(
            is_string($name) && trim($name) !== '' ? $name : basename($path),
        );

        $headers = [
            ...$this->revealHeaders($request),
            'Content-Type' => $resolvedMime,
            'Content-Disposition' => "{$disposition}; filename=\"{$safeFilename}\"",
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; sandbox",
        ];

        $stream = $storage->readStream($path);
        if (! is_resource($stream)) {
            $contents = $storage->get($path);
            if (! is_string($contents)) {
                return new JsonResponse([
                    'error' => FormErrorCode::RecordNotFound->value,
                    'code' => FormErrorCode::RecordNotFound->value,
                    'message' => 'The requested file could not be found.',
                ], Response::HTTP_NOT_FOUND, $this->revealHeaders($request));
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
     * @return array{url: string, expiresAt: string}|null
     */
    private function buildSignedFileReveal(
        FileUpload $field,
        mixed $value,
        string $formKey,
        string $fieldPath,
        ?Authenticatable $viewer,
        int|string|null $tenantId,
    ): ?array {
        if ($viewer === null) {
            return null;
        }

        $entry = $this->extractFileEntry($field, $value);
        if ($entry === null) {
            return null;
        }

        $now = CarbonImmutable::now('UTC');
        $expiresAt = $now->addSeconds(self::FILE_URL_TTL_SECONDS);

        $tokenPayload = [
            'v' => 1,
            'formKey' => $formKey,
            'fieldPath' => $fieldPath,
            'viewerType' => $viewer::class,
            'viewerId' => (string) $viewer->getAuthIdentifier(),
            'tenantId' => TenantContext::normalize($tenantId) ?? '',
            'disk' => $entry['disk'],
            'path' => $entry['path'],
            'mime' => $entry['mime'],
            'name' => $entry['name'],
            'iat' => $now->getTimestamp(),
            'exp' => $expiresAt->getTimestamp(),
        ];

        $encrypted = Crypt::encryptString(json_encode($tokenPayload, JSON_THROW_ON_ERROR));

        $url = URL::temporarySignedRoute(
            'form-builder.fields.reveal-file',
            $expiresAt,
            [
                'formKey' => $formKey,
                'field' => $fieldPath,
                'ft' => $encrypted,
            ],
        );

        return [
            'url' => $url,
            'expiresAt' => $expiresAt->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array{disk: string, path: string, mime: string|null, name: string}|null
     */
    private function extractFileEntry(FileUpload $field, mixed $value): ?array
    {
        if (is_array($value) && array_is_list($value)) {
            $value = $value[0] ?? null;
        }

        $defaultDisk = $field->getDisk() ?? $this->readStringConfig('filesystems.default', 'local');

        if (is_string($value) && trim($value) !== '') {
            $path = trim($value);

            return [
                'disk' => $defaultDisk,
                'path' => $path,
                'mime' => null,
                'name' => basename($path),
            ];
        }

        if (is_array($value) && isset($value['path']) && is_string($value['path']) && trim($value['path']) !== '') {
            $disk = isset($value['disk']) && is_string($value['disk']) && trim($value['disk']) !== ''
                ? trim($value['disk'])
                : $defaultDisk;
            $path = trim($value['path']);
            $mime = isset($value['mime']) && is_string($value['mime']) && trim($value['mime']) !== ''
                ? trim($value['mime'])
                : null;
            $name = isset($value['name']) && is_string($value['name']) && trim($value['name']) !== ''
                ? trim($value['name'])
                : basename($path);

            return [
                'disk' => $disk,
                'path' => $path,
                'mime' => $mime,
                'name' => $name,
            ];
        }

        return null;
    }

    private function readRecordValue(Model $record, FieldContract $field, string $fieldPath): mixed
    {
        $direct = $record->getAttribute($fieldPath);
        if ($direct !== null) {
            return $direct;
        }

        $segments = explode('.', $fieldPath);
        if (count($segments) > 1) {
            $top = $record->getAttribute(array_shift($segments));
            if (is_array($top)) {
                return PathResolver::get($top, implode('.', $segments));
            }
        }

        return $record->getAttribute($field->getName());
    }

    private function resolveForm(Request $request, ContextTokenPayload $context): ?AbstractForm
    {
        $form = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);
        if ($form instanceof AbstractForm) {
            return $form;
        }

        $resolved = $this->container->make($context->formClass);

        return $resolved instanceof AbstractForm ? $resolved : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveFormPrivacyDefaults(FormConfig $config): array
    {
        return $config->getPrivacyDefaults();
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  list<PiiCategoryContract>  $inheritedCategories
     * @return array{0: FieldContract, 1: bool, 2: list<PiiCategoryContract>}|null
     */
    private function findFieldWithVisibility(
        array $nodes,
        string $exactPath,
        ?string $prefix,
        ?string $concretePrefix,
        array $authContext,
        bool $ancestorCanSee,
        array $inheritedCategories,
        ?Model $subject,
    ): ?array {
        foreach ($nodes as $node) {
            $canSee = $ancestorCanSee && CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext);
            $nodeCategories = $inheritedCategories;

            if ($node instanceof AbstractContainer) {
                if ($node->isNotPii()) {
                    $nodeCategories = [];
                } elseif ($node->getPiiCategories() !== []) {
                    $nodeCategories = $node->getPiiCategories();
                }
            }

            if ($node instanceof BlockBuilder) {
                $containerPrefix = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $concreteContainer = CapabilityAllowlistCollector::joinPath($concretePrefix, $node->getName());
                $dataKey = $node->getDataKey();
                $concreteLead = $concreteContainer.'.';

                if (str_starts_with($exactPath, $concreteLead)) {
                    $remainder = substr($exactPath, strlen($concreteLead));
                    $dotPos = strpos($remainder, '.');
                    if ($dotPos === false) {
                        return null;
                    }

                    $segment = substr($remainder, 0, $dotPos);
                    $afterSegment = substr($remainder, $dotPos + 1);

                    if (ctype_digit($segment)) {
                        if (! str_starts_with($afterSegment, $dataKey.'.')) {
                            return null;
                        }

                        $rows = $this->readContainerValue($subject, $concreteContainer);
                        if (! is_array($rows)) {
                            return null;
                        }

                        $row = array_key_exists($segment, $rows)
                            ? $rows[$segment]
                            : (array_key_exists((int) $segment, $rows) ? $rows[(int) $segment] : null);
                        if (! is_array($row)) {
                            return null;
                        }

                        $rawType = $row[$node->getTypeKey()] ?? null;
                        if (! is_string($rawType) || $rawType === '') {
                            return null;
                        }

                        foreach ($node->getBlocks() as $block) {
                            if ($block->getType() !== $rawType) {
                                continue;
                            }

                            return $this->findFieldWithVisibility(
                                $block->getSchema(),
                                $exactPath,
                                "{$containerPrefix}.{$rawType}.{$dataKey}",
                                "{$concreteContainer}.{$segment}.{$dataKey}",
                                $authContext,
                                $canSee && $block->canBeSeen($authContext),
                                $nodeCategories,
                                $subject,
                            );
                        }

                        return null;
                    }

                    foreach ($node->getBlocks() as $block) {
                        $blockType = $block->getType();
                        if ($blockType !== $segment || ! str_starts_with($afterSegment, $dataKey.'.')) {
                            continue;
                        }

                        return $this->findFieldWithVisibility(
                            $block->getSchema(),
                            $exactPath,
                            "{$containerPrefix}.{$blockType}.{$dataKey}",
                            "{$concreteContainer}.{$blockType}.{$dataKey}",
                            $authContext,
                            $canSee && $block->canBeSeen($authContext),
                            $nodeCategories,
                            $subject,
                        );
                    }

                    return null;
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $nextPrefix = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $nextConcrete = $this->resolveIndexedConcretePrefix(
                    $exactPath,
                    CapabilityAllowlistCollector::joinPath($concretePrefix, $node->getName()),
                );
                $found = $this->findFieldWithVisibility(
                    [...$node->getChildren(), ...$node->getPivotSchema()],
                    $exactPath,
                    $nextPrefix,
                    $nextConcrete,
                    $authContext,
                    $canSee,
                    $nodeCategories,
                    $subject,
                );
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
                $nextConcrete = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($concretePrefix, $groupPrefix)
                    : $concretePrefix;

                $found = $this->findFieldWithVisibility(
                    $node->getChildren(),
                    $exactPath,
                    $nextPrefix,
                    $nextConcrete,
                    $authContext,
                    $canSee,
                    $nodeCategories,
                    $subject,
                );
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof FieldContract) {
                $concretePath = CapabilityAllowlistCollector::joinPath($concretePrefix, $node->getName());
                if ($concretePath === $exactPath) {
                    return [$node, $canSee, $inheritedCategories];
                }

                if ($node instanceof MatrixField && $node->getExpandableDetailSchema() !== []) {
                    $detailCategories = $node->isNotPii()
                        ? []
                        : ($node->getPiiCategories() !== [] ? $node->getPiiCategories() : $inheritedCategories);
                    $detailConcrete = $this->resolveIndexedConcretePrefix($exactPath, $concretePath);
                    $found = $this->findFieldWithVisibility(
                        $node->getExpandableDetailSchema(),
                        $exactPath,
                        CapabilityAllowlistCollector::joinPath($prefix, $node->getName()),
                        $detailConcrete,
                        $authContext,
                        $canSee,
                        $detailCategories,
                        $subject,
                    );
                    if ($found !== null) {
                        return $found;
                    }
                }
            }
        }

        return null;
    }

    private function resolveIndexedConcretePrefix(string $exactPath, string $containerPrefix): string
    {
        $lead = $containerPrefix.'.';
        if (! str_starts_with($exactPath, $lead)) {
            return $containerPrefix;
        }

        $remainder = substr($exactPath, strlen($lead));
        $dotPos = strpos($remainder, '.');
        if ($dotPos === false) {
            return $containerPrefix;
        }

        $segment = substr($remainder, 0, $dotPos);

        return ctype_digit($segment) ? "{$containerPrefix}.{$segment}" : $containerPrefix;
    }

    private function readContainerValue(?Model $subject, string $path): mixed
    {
        if (! $subject instanceof Model) {
            return null;
        }

        if ($subject instanceof FormSubmission) {
            $payload = $subject->getAttribute('payload');

            return is_array($payload) ? PathResolver::get($payload, $path) : null;
        }

        $direct = $subject->getAttribute($path);
        if ($direct !== null) {
            return $direct;
        }

        $segments = explode('.', $path);
        if (count($segments) > 1) {
            $top = $subject->getAttribute(array_shift($segments));
            if (is_array($top)) {
                return PathResolver::get($top, implode('.', $segments));
            }
        }

        return null;
    }

    private function unknownFieldResponse(Request $request): JsonResponse
    {
        return new JsonResponse([
            'error' => FormErrorCode::UnknownField->value,
            'code' => FormErrorCode::UnknownField->value,
            'message' => 'The requested field could not be found.',
        ], Response::HTTP_NOT_FOUND, $this->revealHeaders($request));
    }

    private function forbiddenFileResponse(Request $request): JsonResponse
    {
        return new JsonResponse([
            'error' => FormErrorCode::RevealForbidden->value,
            'code' => FormErrorCode::RevealForbidden->value,
            'message' => 'You are not authorized to access this revealed file.',
        ], Response::HTTP_FORBIDDEN, $this->revealHeaders($request));
    }

    private function sanitizeDownloadFilename(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $sanitized = preg_replace('/["\\\\\r\n\x00-\x1F\x7F]+/', '_', $base);
        $trimmed = is_string($sanitized) ? trim($sanitized) : 'download';

        return $trimmed !== '' ? $trimmed : 'download';
    }

    private function resolveRequestId(Request $request): ?string
    {
        $raw = $request->headers->get('X-Request-Id');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
    }

    private function readStringConfig(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    /**
     * @return array<string, string>
     */
    private function revealHeaders(Request $request): array
    {
        $headers = self::REVEAL_HEADERS;

        if ($request->hasSession()) {
            $rawLifetime = $this->container->bound('config')
                ? $this->container->make('config')->get('session.lifetime', 120)
                : 120;
            $minutes = is_int($rawLifetime) && $rawLifetime > 0
                ? $rawLifetime
                : (is_numeric($rawLifetime) && (int) $rawLifetime > 0 ? (int) $rawLifetime : 120);

            $headers['X-Form-Session-Expires'] = CarbonImmutable::now('UTC')
                ->addMinutes($minutes)
                ->toIso8601ZuluString();
        }

        return $headers;
    }

    private function reportException(Throwable $exception): void
    {
        try {
            if ($this->container->bound(ExceptionHandler::class)) {
                $this->container->make(ExceptionHandler::class)->report($exception);
            }
        } catch (Throwable) {
            // Reporting failures must not suppress the fail-closed error response.
        }
    }

    private function translatedMessage(string $key, string $fallback): string
    {
        $translated = trans($key);

        return is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : $fallback;
    }
}

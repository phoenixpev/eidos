<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\LookupProviderContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\RichText;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FeatureFlagGate;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Response;

final class ContextRefreshController
{
    private const MAX_TOKEN_LENGTH = 16_384;

    public function __construct(
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function __invoke(Request $request, string $formKey): Response
    {
        if ($request->hasSession()) {
            $session = $request->session();
            if ($session instanceof Store) {
                // Keep flash data from a concurrent 302 submit intact for the follow-up GET.
                $session->reflash();
            }
        }

        $now = Carbon::now()->getTimestamp();

        try {
            $expectedTenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolve($request);
        } catch (InvalidTenantContextException) {
            return $this->errorResponse(
                errorCode: InvalidTenantContextException::ERROR_CODE,
                translationKey: 'form-builder::form-builder.errors.invalid_tenant_context',
                fallback: 'A valid tenant context is required for this form.',
                status: InvalidTenantContextException::STATUS_CODE,
                now: $now,
            );
        }

        $token = $this->extractToken($request);
        if ($token === '' || strlen($token) > self::MAX_TOKEN_LENGTH) {
            return $this->invalidContextResponse($now);
        }

        try {
            $payload = ContextSigner::verifyForRefreshWithResolvers(
                token: $token,
                expectedFormId: $formKey,
                expectedFormClassResolver: fn (ContextTokenPayload $candidate): ?string => $this->resolveExpectedFormClass($formKey, $candidate),
                expectedOwnerKeyResolver: static fn (ContextTokenPayload $candidate): string => str_starts_with($candidate->ownerKey, ContextSigner::GUEST_LINK_PREFIX)
                    ? $candidate->ownerKey
                    : ContextSigner::resolveOwnerKey($request),
                expectedTenantId: $expectedTenantId,
                graceMinutes: $this->refreshGraceMinutes(),
                request: $request,
                reportPreviewReadOnly: true,
            );
        } catch (InvalidContextTokenException $exception) {
            if ($exception->errorCode === FormErrorCode::GuestLinkConsumed->value) {
                return $this->errorResponse(
                    errorCode: FormErrorCode::GuestLinkConsumed->value,
                    translationKey: 'form-builder::form-builder.errors.guest_link_consumed',
                    fallback: 'This guest link has already been used.',
                    status: Response::HTTP_GONE,
                    now: $now,
                );
            }

            if ($exception->errorCode === FormErrorCode::ContextTokenExpired->value) {
                return $this->errorResponse(
                    errorCode: FormErrorCode::ContextTokenExpired->value,
                    translationKey: 'form-builder::form-builder.errors.context_token_expired',
                    fallback: 'The form context token has expired and can no longer be refreshed.',
                    status: Response::HTTP_FORBIDDEN,
                    now: $now,
                );
            }

            if ($exception->errorCode === FormErrorCode::PreviewTokenReadOnly->value) {
                return $this->errorResponse(
                    errorCode: FormErrorCode::PreviewTokenReadOnly->value,
                    translationKey: 'form-builder::form-builder.errors.preview_token_read_only',
                    fallback: 'Preview tokens are read-only and cannot access this endpoint.',
                    status: Response::HTTP_FORBIDDEN,
                    now: $now,
                );
            }

            return $this->invalidContextResponse($now);
        }

        $headers = $this->responseHeaders($now);
        $serializer = $this->container->make(SchemaSerializer::class);

        /**
         * @var array{
         *     rawNodes: list<NodeContract>,
         *     nodes: list<NodeContract>,
         *     config: FormConfig,
         *     version: int,
         *     driverFingerprint: string,
         *     prunedPaths: list<string>,
         *     featureGate: FeatureFlagGate|null,
         *     featureScope: mixed,
         * }|null $effective
         */
        $effective = null;

        $refresh = function (Request $req) use ($payload, $now, $serializer, &$effective, $headers): Response {
            $form = $req->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);
            if (! $form instanceof AbstractForm) {
                return $this->invalidContextResponse($now);
            }

            $expiresAt = $now + ($this->contextTtlMinutes() * 60);
            if (isset($payload->meta['guestExpiresAt']) && is_int($payload->meta['guestExpiresAt'])) {
                if ($payload->meta['guestExpiresAt'] < $now) {
                    return $this->invalidContextResponse($now);
                }

                $expiresAt = min($expiresAt, $payload->meta['guestExpiresAt']);
            }

            $resolvedEffective = $this->resolveEffective($serializer, $form, $req, $payload, $effective);
            $allowlists = $this->collectAllowlists(
                $resolvedEffective['nodes'],
                $this->buildAuthContext($form, $req, $payload),
            );
            $hashes = $serializer->computeHashes($form, $req, preResolvedEffective: $resolvedEffective);

            $newToken = ContextSigner::issue(new ContextTokenPayload(
                v: 1,
                purpose: $payload->purpose,
                formClass: $payload->formClass,
                formId: $payload->formId,
                version: $payload->version,
                subjectType: $payload->subjectType,
                subjectId: $payload->subjectId,
                tenantId: $payload->tenantId,
                ownerKey: $payload->ownerKey,
                idempotencyKey: $payload->idempotencyKey,
                optimisticLockHash: $payload->optimisticLockHash,
                allowedProviders: $allowlists['allowedProviders'],
                allowedUploads: $allowlists['allowedUploads'],
                issuedAt: $now,
                expiresAt: $expiresAt,
                meta: $payload->meta,
                allowedLookups: $allowlists['allowedLookups'],
                allowedCreateForms: $allowlists['allowedCreateForms'],
                tokenId: $payload->tokenId,
                schemaHash: $hashes['schemaHash'],
                tz: $payload->tz,
                submissionId: $payload->submissionId,
                editGrant: $payload->editGrant,
                offlineUntil: $payload->offlineUntil,
                offlineMulti: $payload->offlineMulti,
                authHash: $payload->authHash,
                invitationId: $payload->invitationId,
                locked: $payload->locked,
                seed: $payload->seed,
                attemptId: $payload->attemptId,
                vars: $payload->vars,
                varsHash: $payload->varsHash,
            ));

            return new JsonResponse([
                'contextToken' => $newToken,
                'expiresAt' => $expiresAt,
                'schemaHash' => $hashes['schemaHash'],
            ], Response::HTTP_OK, $headers);
        };

        // Run form-level middleware via RunFormMiddleware::runWithPayload() after refresh verification.
        $response = RunFormMiddleware::runWithPayload(
            request: $request,
            payload: $payload,
            container: $this->container,
            next: $refresh,
            responseHeaders: $headers,
            allowsGuestLinks: function (AbstractForm $form, Request $req, ContextTokenPayload $verified) use ($serializer, &$effective): bool {
                return $this->resolveEffective($serializer, $form, $req, $verified, $effective)['config']->allowsGuestLinks();
            },
        );

        foreach ($headers as $header => $value) {
            $response->headers->set($header, $value);
        }

        return $response;
    }

    private function extractToken(Request $request): string
    {
        $headerToken = $request->header('X-Form-Context-Token');
        if (is_string($headerToken) && trim($headerToken) !== '') {
            return trim($headerToken);
        }

        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            $bodyToken = $request->isJson()
                ? $request->json('contextToken', $request->json('_contextToken'))
                : $request->post('contextToken', $request->post('_contextToken'));
            if (is_string($bodyToken) && trim($bodyToken) !== '') {
                return trim($bodyToken);
            }
        }

        return '';
    }

    /**
     * @return class-string<AbstractForm>|null
     */
    private function resolveExpectedFormClass(string $formKey, ContextTokenPayload $candidate): ?string
    {
        if ($this->container->bound(FormBuilderRegistry::class)) {
            $forms = $this->container->make(FormBuilderRegistry::class)->all();
            if (array_key_exists($formKey, $forms)) {
                return $forms[$formKey];
            }
        }

        if (
            class_exists($candidate->formClass)
            && is_subclass_of($candidate->formClass, AbstractForm::class)
            && (new ReflectionClass($candidate->formClass))->isInstantiable()
        ) {
            return $candidate->formClass;
        }

        return null;
    }

    /**
     * @param  array{
     *     rawNodes: list<NodeContract>,
     *     nodes: list<NodeContract>,
     *     config: FormConfig,
     *     version: int,
     *     driverFingerprint: string,
     *     prunedPaths: list<string>,
     *     featureGate: FeatureFlagGate|null,
     *     featureScope: mixed,
     * }|null  $cached
     * @return array{
     *     rawNodes: list<NodeContract>,
     *     nodes: list<NodeContract>,
     *     config: FormConfig,
     *     version: int,
     *     driverFingerprint: string,
     *     prunedPaths: list<string>,
     *     featureGate: FeatureFlagGate|null,
     *     featureScope: mixed,
     * }
     */
    private function resolveEffective(
        SchemaSerializer $serializer,
        AbstractForm $form,
        Request $request,
        ContextTokenPayload $payload,
        ?array &$cached,
    ): array {
        if ($cached !== null) {
            return $cached;
        }

        $cached = $serializer->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $this->buildAuthContext($form, $request, $payload),
            tenantId: $payload->tenantId,
            resolveTenant: false,
        );

        return $cached;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAuthContext(AbstractForm $form, Request $request, ContextTokenPayload $payload): array
    {
        $authContext = [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        if (isset($payload->meta['guestContext']) && is_array($payload->meta['guestContext']) && $payload->meta['guestContext'] !== []) {
            $authContext['guestContext'] = $payload->meta['guestContext'];
        }

        if (isset($payload->meta['handoffStage']) && is_string($payload->meta['handoffStage']) && $payload->meta['handoffStage'] !== '') {
            $authContext['stage'] = $payload->meta['handoffStage'];
        }

        return $authContext;
    }

    /**
     * Recompute capability allowlists from effective schema nodes without serialization side effects.
     * Mirrors SchemaSerializer::serializeNodes() visibility and editability rules.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return array{
     *     allowedProviders: array<string, class-string<OptionProviderContract>>,
     *     allowedUploads: list<string>,
     *     allowedLookups: array<string, array{provider: class-string<LookupProviderContract>, mapsTo: list<string>}>,
     *     allowedCreateForms: array<string, class-string<AbstractForm>>,
     * }
     */
    private function collectAllowlists(array $nodes, array $authContext): array
    {
        /** @var array<string, bool> $fieldEditability */
        $fieldEditability = [];
        $this->collectFieldEditability(
            nodes: $nodes,
            authContext: $authContext,
            trackingPrefix: null,
            ancestorCannotSee: false,
            ancestorCannotEdit: false,
            editability: $fieldEditability,
        );

        /** @var array<string, class-string<OptionProviderContract>> $allowedProviders */
        $allowedProviders = [];
        /** @var list<string> $allowedUploads */
        $allowedUploads = [];
        /** @var array<string, array{provider: class-string<LookupProviderContract>, mapsTo: list<string>}> $allowedLookups */
        $allowedLookups = [];
        /** @var array<string, class-string<AbstractForm>> $allowedCreateForms */
        $allowedCreateForms = [];

        $this->walkAllowlists(
            nodes: $nodes,
            authContext: $authContext,
            trackingPrefix: null,
            uploadTrackingPrefix: null,
            repeaterFramePrefixes: [],
            ancestorCannotEdit: false,
            fieldEditability: $fieldEditability,
            allowedProviders: $allowedProviders,
            allowedUploads: $allowedUploads,
            allowedLookups: $allowedLookups,
            allowedCreateForms: $allowedCreateForms,
        );

        return [
            'allowedProviders' => $allowedProviders,
            'allowedUploads' => $allowedUploads,
            'allowedLookups' => $allowedLookups,
            'allowedCreateForms' => $allowedCreateForms,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, bool>  $editability
     */
    private function collectFieldEditability(
        array $nodes,
        array $authContext,
        ?string $trackingPrefix,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        array &$editability,
    ): void {
        foreach ($nodes as $node) {
            $cannotSee = $ancestorCannotSee || ! $this->nodeCanBeSeen($node, $authContext);

            if ($node instanceof ContainerContract) {
                $cannotEdit = $ancestorCannotEdit || ! $this->nodeCanBeEdited($node, $authContext);

                if ($node instanceof BlockBuilder) {
                    $containerPath = $this->joinPath($trackingPrefix, $node->getName());
                    $dataKey = $node->getDataKey();
                    foreach ($node->getBlocks() as $block) {
                        $this->collectFieldEditability(
                            nodes: $block->getSchema(),
                            authContext: $authContext,
                            trackingPrefix: "{$containerPath}.{$block->getType()}.{$dataKey}",
                            ancestorCannotSee: $cannotSee || ! $block->canBeSeen($authContext),
                            ancestorCannotEdit: $cannotEdit,
                            editability: $editability,
                        );
                    }

                    continue;
                }

                if ($node instanceof Repeater) {
                    $containerPath = $this->joinPath($trackingPrefix, $node->getName());
                    $this->collectFieldEditability(
                        nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                        authContext: $authContext,
                        trackingPrefix: $containerPath,
                        ancestorCannotSee: $cannotSee,
                        ancestorCannotEdit: $cannotEdit,
                        editability: $editability,
                    );

                    continue;
                }

                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($trackingPrefix, $groupPrefix)
                    : $trackingPrefix;

                $this->collectFieldEditability(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    trackingPrefix: $nextPrefix,
                    ancestorCannotSee: $cannotSee,
                    ancestorCannotEdit: $cannotEdit,
                    editability: $editability,
                );

                continue;
            }

            if ($node instanceof FieldContract) {
                $cannotEdit = $ancestorCannotEdit || ! $this->nodeCanBeEdited($node, $authContext);
                $path = $this->joinPath($trackingPrefix, $node->getName());
                if ($path !== '') {
                    $allowed = ! $cannotSee && ! $cannotEdit;
                    $editability[$path] = ($editability[$path] ?? true) && $allowed;
                }
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $repeaterFramePrefixes
     * @param  array<string, bool>  $fieldEditability
     * @param  array<string, class-string<OptionProviderContract>>  $allowedProviders
     * @param  list<string>  $allowedUploads
     * @param  array<string, array{provider: class-string<LookupProviderContract>, mapsTo: list<string>}>  $allowedLookups
     * @param  array<string, class-string<AbstractForm>>  $allowedCreateForms
     */
    private function walkAllowlists(
        array $nodes,
        array $authContext,
        ?string $trackingPrefix,
        ?string $uploadTrackingPrefix,
        array $repeaterFramePrefixes,
        bool $ancestorCannotEdit,
        array $fieldEditability,
        array &$allowedProviders,
        array &$allowedUploads,
        array &$allowedLookups,
        array &$allowedCreateForms,
    ): void {
        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $authContext)) {
                continue;
            }

            if ($node instanceof ContainerContract) {
                $containerCanEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($node, $authContext);

                if ($node instanceof BlockBuilder) {
                    $containerTrackingPath = $this->joinPath($trackingPrefix, $node->getName());
                    $containerUploadTrackingPath = $this->joinPath($uploadTrackingPrefix, $node->getName());
                    $dataKey = $node->getDataKey();

                    foreach ($node->getBlocks() as $block) {
                        if (! $block->canBeSeen($authContext)) {
                            continue;
                        }

                        $blockType = $block->getType();
                        $this->walkAllowlists(
                            nodes: $block->getSchema(),
                            authContext: $authContext,
                            trackingPrefix: "{$containerTrackingPath}.{$blockType}.{$dataKey}",
                            uploadTrackingPrefix: "{$containerUploadTrackingPath}.{$blockType}.{$dataKey}",
                            repeaterFramePrefixes: [...$repeaterFramePrefixes, $containerTrackingPath],
                            ancestorCannotEdit: ! $containerCanEdit,
                            fieldEditability: $fieldEditability,
                            allowedProviders: $allowedProviders,
                            allowedUploads: $allowedUploads,
                            allowedLookups: $allowedLookups,
                            allowedCreateForms: $allowedCreateForms,
                        );
                    }

                    continue;
                }

                if ($node instanceof Repeater) {
                    $containerTrackingPath = $this->joinPath($trackingPrefix, $node->getName());
                    $containerUploadTrackingPath = $this->joinPath($uploadTrackingPrefix, $node->getName());

                    $this->walkAllowlists(
                        nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                        authContext: $authContext,
                        trackingPrefix: $containerTrackingPath,
                        uploadTrackingPrefix: $containerUploadTrackingPath,
                        repeaterFramePrefixes: [...$repeaterFramePrefixes, $containerTrackingPath],
                        ancestorCannotEdit: ! $containerCanEdit,
                        fieldEditability: $fieldEditability,
                        allowedProviders: $allowedProviders,
                        allowedUploads: $allowedUploads,
                        allowedLookups: $allowedLookups,
                        allowedCreateForms: $allowedCreateForms,
                    );

                    continue;
                }

                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextTrackingPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($trackingPrefix, $groupPrefix)
                    : $trackingPrefix;
                $nextUploadTrackingPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($uploadTrackingPrefix, $groupPrefix)
                    : $uploadTrackingPrefix;

                $this->walkAllowlists(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    trackingPrefix: $nextTrackingPrefix,
                    uploadTrackingPrefix: $nextUploadTrackingPrefix,
                    repeaterFramePrefixes: $repeaterFramePrefixes,
                    ancestorCannotEdit: ! $containerCanEdit,
                    fieldEditability: $fieldEditability,
                    allowedProviders: $allowedProviders,
                    allowedUploads: $allowedUploads,
                    allowedLookups: $allowedLookups,
                    allowedCreateForms: $allowedCreateForms,
                );

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $fieldCanEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($node, $authContext);
            if (! $fieldCanEdit) {
                continue;
            }

            $trackingPath = $this->joinPath($trackingPrefix, $node->getName());

            if ($node instanceof AbstractOptionField) {
                $provider = $node->getOptionProvider();
                if ($provider !== null) {
                    $allowedProviders[$trackingPath] = $provider instanceof OptionProviderContract ? $provider::class : $provider;
                }
            }

            if ($node instanceof RichText) {
                $mentionsProvider = $node->getMentionsProvider();
                if ($mentionsProvider !== null) {
                    $mentionsProviderClass = $mentionsProvider instanceof OptionProviderContract
                        ? $mentionsProvider::class
                        : $mentionsProvider;

                    if (class_exists($mentionsProviderClass) && is_a($mentionsProviderClass, OptionProviderContract::class, true)) {
                        $allowedProviders["{$trackingPath}.__mentions"] = $mentionsProviderClass;
                    }
                }
            }

            if ($node instanceof FileUpload) {
                $uploadTrackingPath = $this->joinPath($uploadTrackingPrefix, $node->getName());
                if (! in_array($uploadTrackingPath, $allowedUploads, true)) {
                    $allowedUploads[] = $uploadTrackingPath;
                }
            }

            if ($node instanceof AbstractField) {
                $lookup = $node->getLookup();
                if ($lookup !== null) {
                    $prunedMapsTo = [];
                    foreach ($lookup['mapsTo'] as $target) {
                        $resolvedTarget = PathResolver::resolveAbsolutePath($target, $repeaterFramePrefixes);
                        if ($resolvedTarget === null) {
                            continue;
                        }

                        $normalizedTarget = preg_replace('/\.\d+(?=\.)/', '', $resolvedTarget) ?? $resolvedTarget;
                        $isEditable = array_key_exists($resolvedTarget, $fieldEditability)
                            ? $fieldEditability[$resolvedTarget] === true
                            : (array_key_exists($normalizedTarget, $fieldEditability) && $fieldEditability[$normalizedTarget] === true);

                        if ($isEditable) {
                            $prunedMapsTo[] = $target;
                        }
                    }

                    if ($prunedMapsTo !== []) {
                        $provider = $lookup['provider'];
                        $allowedLookups[$trackingPath] = [
                            'provider' => $provider instanceof LookupProviderContract ? $provider::class : $provider,
                            'mapsTo' => $prunedMapsTo,
                        ];
                    }
                }
            }

            if ($node instanceof AbstractOptionField) {
                $createOptionForm = $node->getCreateOptionForm();
                if ($createOptionForm !== null) {
                    $childFormClass = $createOptionForm['formClass'];
                    if (class_exists($childFormClass) && is_subclass_of($childFormClass, AbstractForm::class)) {
                        $allowedCreateForms[$trackingPath] = $childFormClass;
                    }
                }
            }
        }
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

    private function joinPath(?string $prefix, string $name): string
    {
        if ($prefix === null || $prefix === '') {
            return $name;
        }

        return "{$prefix}.{$name}";
    }

    private function refreshGraceMinutes(): int
    {
        $config = $this->container->bound('config') ? $this->container->make('config') : null;
        $raw = $config instanceof ConfigRepository
            ? $config->get('form-builder.security.refresh_grace_minutes', 60)
            : 60;

        return is_int($raw)
            ? max(0, $raw)
            : (is_numeric($raw) ? max(0, (int) $raw) : 60);
    }

    private function contextTtlMinutes(): int
    {
        $config = $this->container->bound('config') ? $this->container->make('config') : null;
        $raw = $config instanceof ConfigRepository
            ? $config->get('form-builder.security.context_ttl_minutes', 240)
            : 240;

        return is_int($raw) && $raw > 0
            ? $raw
            : (is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 240);
    }

    /**
     * @return array<string, string>
     */
    private function responseHeaders(int $now): array
    {
        return [
            'X-Form-Server-Time' => CarbonImmutable::createFromTimestampUTC($now)->toIso8601ZuluString(),
            'Cache-Control' => 'no-store',
        ];
    }

    private function invalidContextResponse(int $now): JsonResponse
    {
        return $this->errorResponse(
            errorCode: InvalidContextTokenException::ERROR_CODE,
            translationKey: 'form-builder::form-builder.errors.invalid_context_token',
            fallback: 'The form context token is invalid or has expired.',
            status: InvalidContextTokenException::STATUS_CODE,
            now: $now,
        );
    }

    private function errorResponse(
        string $errorCode,
        string $translationKey,
        string $fallback,
        int $status,
        int $now,
    ): JsonResponse {
        $translated = trans($translationKey);
        $message = is_string($translated) && $translated !== '' && $translated !== $translationKey
            ? $translated
            : $fallback;

        return new JsonResponse([
            'error' => $errorCode,
            'code' => $errorCode,
            'message' => $message,
        ], $status, $this->responseHeaders($now));
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Collaboration\DraftHandoffRecord;
use Eidos\Forms\Collaboration\DraftHandoffStore;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Draft\DraftRecord;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\MiddlewareNameResolver;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Traversable;

final class DraftHandoffController
{
    public const string HANDOFF_ATTRIBUTE = 'form_builder_handoff';

    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Referrer-Policy' => 'no-referrer',
        'Cache-Control' => 'no-store',
    ];

    public function __construct(
        private readonly DraftHandoffStore $handoffs,
        private readonly DraftManager $drafts,
        private readonly FormBuilderRegistry $registry,
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
        private readonly ConnectionResolverInterface $db,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function store(Request $request, string $formKey, string $draftId): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;

        $authContext = [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];
        $handoffStage = isset($context->meta['handoffStage']) && is_string($context->meta['handoffStage']) && trim($context->meta['handoffStage']) !== ''
            ? trim($context->meta['handoffStage'])
            : null;
        if ($handoffStage !== null) {
            $authContext['stage'] = $handoffStage;
        }
        if (isset($context->meta['guestContext']) && is_array($context->meta['guestContext'])) {
            $authContext['guestContext'] = $context->meta['guestContext'];
        }

        $serializer = $this->container->make(SchemaSerializer::class);
        $effective = $serializer->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $authContext,
            tenantId: $context->tenantId,
            resolveTenant: false,
        );
        $config = $effective['config'];
        if (! $config->handoffEnabled()) {
            return $this->errorResponse(
                'handoff_forbidden',
                'form-builder::form-builder.errors.handoff_forbidden',
                'You are not allowed to access this draft handoff.',
                403,
            );
        }

        if ($config->getDraftDriver() === 'database' && ! Str::isUuid($draftId)) {
            return $this->draftNotFoundResponse();
        }

        $draftKey = new DraftKey(
            formKey: $context->formId,
            ownerKey: $context->ownerKey,
            subjectId: $context->subjectId,
            tenantId: $context->tenantId,
        );

        /** @var DraftDriverContract $driver */
        $driver = $this->drafts->driver($config->getDraftDriver());
        $draft = $driver->find($draftKey, $draftId);
        if ($draft === null) {
            return $this->draftNotFoundResponse();
        }

        $stageRules = ['nullable', 'string', 'max:64'];
        $allowedStages = $config->getHandoffStages();
        if ($allowedStages !== []) {
            $stageRules[] = Rule::in($allowedStages);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'stage' => $stageRules,
            'toOwnerKey' => ['nullable', 'string', 'max:160'],
            'toRole' => ['nullable', 'string', 'max:64'],
            'expiresInHours' => ['nullable', 'integer', 'min:1', 'max:720'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422, self::SECURITY_HEADERS);
        }

        $validated = $validator->validated();
        $stage = isset($validated['stage']) && is_string($validated['stage']) && trim($validated['stage']) !== ''
            ? trim($validated['stage'])
            : null;
        $toOwnerKey = isset($validated['toOwnerKey']) && is_string($validated['toOwnerKey']) && trim($validated['toOwnerKey']) !== ''
            ? trim($validated['toOwnerKey'])
            : null;
        $toRole = isset($validated['toRole']) && is_string($validated['toRole']) && trim($validated['toRole']) !== ''
            ? trim($validated['toRole'])
            : null;

        if ($toOwnerKey === null && $toRole === null && ! $config->allowsAnonymousHandoffs()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => [
                    'toOwnerKey' => ['Either toOwnerKey or toRole is required for draft handoffs.'],
                ],
            ], 422, self::SECURITY_HEADERS);
        }

        $defaultTtlHours = $this->defaultHandoffTtlHours();
        $ttlHours = isset($validated['expiresInHours']) && is_numeric($validated['expiresInHours'])
            ? (int) $validated['expiresInHours']
            : $defaultTtlHours;
        $expiresAt = CarbonImmutable::now('UTC')->addHours(max(1, min(720, $ttlHours)));

        $handoffSubjectId = $draft->subjectId !== null && $draft->subjectId !== ''
            ? $draft->subjectId
            : ($context->subjectId !== null ? (string) $context->subjectId : null);

        $created = $this->handoffs->create(
            draftId: $draft->id,
            formKey: $context->formId,
            fromOwnerKey: $context->ownerKey,
            expiresAt: $expiresAt,
            stage: $stage,
            toOwnerKey: $toOwnerKey,
            toRole: $toRole,
            tenantId: $context->tenantId,
            subjectId: $handoffSubjectId,
        );

        /** @var DraftHandoffRecord $record */
        $record = $created['record'];
        $plainToken = $created['token'];

        $url = URL::temporarySignedRoute(
            'form-builder.handoff.show',
            $expiresAt,
            [
                'formKey' => $context->formId,
                'token' => $plainToken,
            ],
        );

        return new JsonResponse([
            'id' => $record->id,
            'url' => $url,
            'stage' => $record->stage,
            'expiresAt' => $record->expiresAt,
        ], 201, self::SECURITY_HEADERS);
    }

    public function show(Request $request, string $formKey, string $token): Response
    {
        if (! $request->hasValidSignature()) {
            return $this->errorResponse(
                'handoff_invalid',
                'form-builder::form-builder.errors.handoff_invalid',
                'This draft handoff link is invalid or has expired.',
                403,
            );
        }

        $tenantContext = $this->tenantContext ?? new TenantContext($this->container);

        try {
            $tenantId = $tenantContext->resolve($request);
        } catch (InvalidTenantContextException) {
            return $this->errorResponse(
                InvalidTenantContextException::ERROR_CODE,
                'form-builder::form-builder.errors.invalid_tenant_context',
                'A valid tenant context is required for this form.',
                InvalidTenantContextException::STATUS_CODE,
            );
        }

        try {
            $form = $this->registry->resolve($formKey);
        } catch (InvalidArgumentException) {
            return $this->errorResponse(
                'handoff_invalid',
                'form-builder::form-builder.errors.handoff_invalid',
                'This draft handoff link is invalid or has expired.',
                404,
            );
        }

        $request->attributes->set(RunFormMiddleware::FORM_ATTRIBUTE, $form);

        // Execute form middleware before handoff lookup, effective schema resolution, authentication, access checks, or draft decryption.
        $handle = function (Request $req) use ($form, $formKey, $token, $tenantId): Response {
            $handoff = $this->handoffs->findByToken($token, $formKey, $tenantId);
            if ($handoff === null) {
                if (! $form->getConfig()->handoffEnabled()) {
                    return $this->errorResponse(
                        'handoff_forbidden',
                        'form-builder::form-builder.errors.handoff_forbidden',
                        'You are not allowed to access this draft handoff.',
                        403,
                    );
                }

                return $this->errorResponse(
                    'handoff_invalid',
                    'form-builder::form-builder.errors.handoff_invalid',
                    'This draft handoff link is invalid or has expired.',
                    404,
                );
            }

            $serializer = $this->container->make(SchemaSerializer::class);
            $authContext = [
                'user' => $req->user(),
                'record' => $form->getRecord(),
                'form' => $form,
                'request' => $req,
            ];
            if ($handoff->stage !== null) {
                $authContext['stage'] = $handoff->stage;
            }

            $effective = $serializer->resolveEffectiveSchema(
                form: $form,
                request: $req,
                context: $authContext,
                tenantId: $tenantId,
                resolveTenant: false,
            );
            $effectiveConfig = $effective['config'];

            if (! $effectiveConfig->handoffEnabled()) {
                return $this->errorResponse(
                    'handoff_forbidden',
                    'form-builder::form-builder.errors.handoff_forbidden',
                    'You are not allowed to access this draft handoff.',
                    403,
                );
            }

            $user = $req->user();
            if (! $effectiveConfig->allowsAnonymousHandoffs() && $user === null) {
                return $this->errorResponse(
                    'handoff_forbidden',
                    'form-builder::form-builder.errors.handoff_forbidden',
                    'You are not allowed to access this draft handoff.',
                    403,
                );
            }

            $actorOwnerKey = $this->tryResolveOwnerKey($req);
            $actorRoles = is_object($user) ? $this->extractRolesFromUser($user) : [];
            if (! $this->handoffs->verifyAccess($handoff, $actorOwnerKey, $actorRoles)) {
                return $this->errorResponse(
                    'handoff_forbidden',
                    'form-builder::form-builder.errors.handoff_forbidden',
                    'You are not allowed to access this draft handoff.',
                    403,
                );
            }

            $draft = $this->findDraftForHandoff($form, $handoff, $effectiveConfig->getDraftDriver());
            if ($draft === null) {
                return $this->draftNotFoundResponse();
            }

            $draftKey = new DraftKey(
                formKey: $handoff->formKey,
                ownerKey: $handoff->fromOwnerKey,
                subjectId: $draft->subjectId ?? $handoff->subjectId,
                tenantId: $handoff->tenantId,
            );
            $encryptionContext = FieldEncryption::scopeContext($draftKey->scopeHash());
            $hydratedPayload = $form->hydrateDraftPayload($draft->payload, $draft->version, $encryptionContext);

            $form->withDraft($handoff->draftId);

            $req->attributes->set(self::HANDOFF_ATTRIBUTE, [
                'id' => $handoff->id,
                'draftId' => $handoff->draftId,
                'stage' => $handoff->stage,
                'fromOwnerKey' => $handoff->fromOwnerKey,
                'subjectId' => $handoff->subjectId ?? $draft->subjectId,
            ]);

            // GET/HEAD remain strictly read-only; claiming occurs on first draft save or form submit.
            // Re-evaluates recipient's canSee/canEdit with `stage` context and strips unauthorized values.
            $props = $serializer->serialize(
                form: $form,
                request: $req,
                activeDraftId: $handoff->draftId,
                draftOverrideValues: $hydratedPayload,
                preResolvedEffective: $effective,
            );

            $inertiaComponent = $this->handoffInertiaComponent();
            if (
                $inertiaComponent !== null
                && class_exists(Inertia::class)
                && ! ($req->expectsJson() && ! $req->header('X-Inertia'))
            ) {
                $response = Inertia::render($inertiaComponent, [
                    'form' => $props,
                ])->toResponse($req);

                foreach (self::SECURITY_HEADERS as $header => $value) {
                    $response->headers->set($header, $value);
                }

                return $response;
            }

            return new JsonResponse($props, 200, self::SECURITY_HEADERS);
        };

        $middleware = $this->resolveMiddlewareAliases($form->getEffectiveMiddleware());
        if ($middleware === []) {
            return $handle($request);
        }

        /** @var Response $response */
        $response = (new Pipeline($this->container))
            ->send($request)
            ->through($middleware)
            ->then($handle);

        foreach (self::SECURITY_HEADERS as $header => $value) {
            $response->headers->set($header, $value);
        }

        return $response;
    }

    private function findDraftForHandoff(AbstractForm $form, DraftHandoffRecord $handoff, ?string $driverOverride = null): ?DraftRecord
    {
        $driverName = $driverOverride ?? $form->getConfig()->getDraftDriver();

        if ($driverName === 'database') {
            if (! Str::isUuid($handoff->draftId)) {
                return null;
            }

            $table = $this->draftsTableName();
            $normalizedTenant = TenantContext::normalize($handoff->tenantId);
            $now = CarbonImmutable::now('UTC')->toDateTimeString();

            $query = $this->db->connection()->table($table)
                ->where('id', $handoff->draftId)
                ->where('form_key', $handoff->formKey)
                ->where('owner_key', $handoff->fromOwnerKey)
                ->where(static function ($nested) use ($now): void {
                    $nested->whereNull('expires_at')
                        ->orWhere('expires_at', '>', $now);
                });

            if ($normalizedTenant === null) {
                $query->whereNull('tenant_id');
            } else {
                $query->where('tenant_id', $normalizedTenant);
            }

            $row = $query->first();
            if ($row === null) {
                return null;
            }

            $rawPayload = property_exists($row, 'payload') ? $row->payload : '{}';
            $payload = [];
            if (is_string($rawPayload) && $rawPayload !== '') {
                $decoded = json_decode($rawPayload, true);
                if (is_array($decoded)) {
                    /** @var array<string, mixed> $decoded */
                    $payload = $decoded;
                }
            } elseif (is_array($rawPayload)) {
                /** @var array<string, mixed> $rawPayload */
                $payload = $rawPayload;
            }

            $rawVersion = property_exists($row, 'version') ? $row->version : 1;

            return DraftRecord::fromArray([
                'id' => property_exists($row, 'id') ? $row->id : '',
                'formKey' => property_exists($row, 'form_key') ? $row->form_key : '',
                'ownerKey' => property_exists($row, 'owner_key') ? $row->owner_key : '',
                'subjectId' => property_exists($row, 'subject_id') ? $row->subject_id : null,
                'tenantId' => property_exists($row, 'tenant_id') ? $row->tenant_id : null,
                'label' => property_exists($row, 'label') ? $row->label : null,
                'version' => is_int($rawVersion) ? $rawVersion : (is_numeric($rawVersion) ? (int) $rawVersion : 1),
                'schemaHash' => property_exists($row, 'schema_hash') ? $row->schema_hash : null,
                'lastActiveStep' => property_exists($row, 'last_active_step') ? $row->last_active_step : null,
                'payload' => $payload,
                'expiresAt' => property_exists($row, 'expires_at') ? $row->expires_at : null,
                'createdAt' => property_exists($row, 'created_at') ? $row->created_at : null,
                'updatedAt' => property_exists($row, 'updated_at') ? $row->updated_at : null,
            ]);
        }

        $draftKey = new DraftKey(
            formKey: $handoff->formKey,
            ownerKey: $handoff->fromOwnerKey,
            subjectId: $handoff->subjectId,
            tenantId: $handoff->tenantId,
        );

        /** @var DraftDriverContract $driver */
        $driver = $this->drafts->driver($driverName);

        return $driver->find($draftKey, $handoff->draftId);
    }

    private function handoffInertiaComponent(): ?string
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        $component = $this->container->make('config')->get('form-builder.drafts.handoff_inertia_component');

        return is_string($component) && trim($component) !== '' ? trim($component) : null;
    }

    /**
     * @param  list<string>  $middleware
     * @return list<string|Closure>
     */
    private function resolveMiddlewareAliases(array $middleware): array
    {
        if ($middleware === []) {
            return [];
        }

        $map = [];
        $groups = [];

        if ($this->container->bound('router')) {
            $router = $this->container->make('router');
            $map = $router->getMiddleware();
            $groups = $router->getMiddlewareGroups();
        }

        $resolved = [];
        foreach ($middleware as $entry) {
            $result = MiddlewareNameResolver::resolve($entry, $map, $groups);
            if (is_array($result)) {
                foreach ($result as $item) {
                    if (is_string($item) || $item instanceof Closure) {
                        $resolved[] = $item;
                    }
                }
            } else {
                $resolved[] = $result;
            }
        }

        return $resolved;
    }

    /**
     * @return list<string>
     */
    private function extractRolesFromUser(object $user): array
    {
        $roles = [];

        if (method_exists($user, 'getRoleNames')) {
            $rawRoleNames = $user->getRoleNames();
            if ($rawRoleNames instanceof Traversable || is_array($rawRoleNames)) {
                foreach ($rawRoleNames as $role) {
                    if (is_string($role) && trim($role) !== '') {
                        $roles[] = trim($role);
                    }
                }
            }
        }

        $rawRoles = null;
        $rawSingleRole = null;

        if ($user instanceof Model) {
            $rawRoles = $user->getAttribute('roles');
            $rawSingleRole = $user->getAttribute('role');
        } else {
            $vars = get_object_vars($user);
            $rawRoles = $vars['roles'] ?? null;
            $rawSingleRole = $vars['role'] ?? null;
        }

        if ($rawRoles instanceof Traversable || is_array($rawRoles)) {
            foreach ($rawRoles as $role) {
                if (is_string($role) && trim($role) !== '') {
                    $roles[] = trim($role);
                }
            }
        }

        if (is_string($rawSingleRole) && trim($rawSingleRole) !== '') {
            $roles[] = trim($rawSingleRole);
        }

        return array_values(array_unique($roles));
    }

    private function tryResolveOwnerKey(Request $request): ?string
    {
        try {
            return ContextSigner::resolveOwnerKey($request);
        } catch (InvalidContextTokenException) {
            return null;
        }
    }

    private function defaultHandoffTtlHours(): int
    {
        if (! $this->container->bound('config')) {
            return 72;
        }

        $raw = $this->container->make('config')->get('form-builder.drafts.handoff_ttl_hours', 72);

        return is_int($raw) && $raw > 0
            ? $raw
            : (is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 72);
    }

    private function draftsTableName(): string
    {
        if (! $this->container->bound('config')) {
            return 'form_drafts';
        }

        $raw = $this->container->make('config')->get('form-builder.drafts.table', 'form_drafts');

        return is_string($raw) && $raw !== '' ? $raw : 'form_drafts';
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
        return $this->errorResponse(
            InvalidContextTokenException::ERROR_CODE,
            'form-builder::form-builder.errors.invalid_context_token',
            'The form context token is invalid or has expired.',
            InvalidContextTokenException::STATUS_CODE,
        );
    }

    private function draftNotFoundResponse(): JsonResponse
    {
        return $this->errorResponse(
            'draft_not_found',
            'form-builder::form-builder.errors.draft_not_found',
            'The requested draft could not be found.',
            404,
        );
    }

    private function errorResponse(string $code, string $translationKey, string $fallback, int $status): JsonResponse
    {
        $translated = trans($translationKey);
        $message = is_string($translated) && $translated !== $translationKey ? $translated : $fallback;

        return new JsonResponse([
            'error' => $code,
            'message' => $message,
        ], $status, self::SECURITY_HEADERS);
    }
}

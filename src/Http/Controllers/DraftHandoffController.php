<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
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
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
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
        $config = $form->getConfig();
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
            ], 422);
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

        $defaultTtlHours = $this->defaultHandoffTtlHours();
        $ttlHours = isset($validated['expiresInHours']) && is_numeric($validated['expiresInHours'])
            ? (int) $validated['expiresInHours']
            : $defaultTtlHours;
        $expiresAt = CarbonImmutable::now('UTC')->addHours(max(1, min(720, $ttlHours)));

        $created = $this->handoffs->create(
            draftId: $draft->id,
            formKey: $context->formId,
            fromOwnerKey: $context->ownerKey,
            expiresAt: $expiresAt,
            stage: $stage,
            toOwnerKey: $toOwnerKey,
            toRole: $toRole,
            tenantId: $context->tenantId,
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
        ], 201);
    }

    public function show(Request $request, string $formKey, string $token): JsonResponse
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

        if (! $form->getConfig()->handoffEnabled()) {
            return $this->errorResponse(
                'handoff_forbidden',
                'form-builder::form-builder.errors.handoff_forbidden',
                'You are not allowed to access this draft handoff.',
                403,
            );
        }

        $handoff = $this->handoffs->findByToken($token, $formKey, $tenantId);
        if ($handoff === null) {
            return $this->errorResponse(
                'handoff_invalid',
                'form-builder::form-builder.errors.handoff_invalid',
                'This draft handoff link is invalid or has expired.',
                404,
            );
        }

        $actorOwnerKey = $this->tryResolveOwnerKey($request);
        $user = $request->user();
        $actorRoles = is_object($user) ? $this->extractRolesFromUser($user) : [];
        if (! $this->handoffs->verifyAccess($handoff, $actorOwnerKey, $actorRoles)) {
            return $this->errorResponse(
                'handoff_forbidden',
                'form-builder::form-builder.errors.handoff_forbidden',
                'You are not allowed to access this draft handoff.',
                403,
            );
        }

        $draft = $this->findDraftForHandoff($form, $handoff);
        if ($draft === null) {
            return $this->draftNotFoundResponse();
        }

        $this->handoffs->markClaimed($handoff->id, $tenantId);

        $draftKey = new DraftKey(
            formKey: $handoff->formKey,
            ownerKey: $handoff->fromOwnerKey,
            subjectId: $draft->subjectId,
            tenantId: $handoff->tenantId,
        );
        $encryptionContext = FieldEncryption::scopeContext($draftKey->scopeHash());
        $hydratedPayload = $form->hydrateDraftPayload($draft->payload, $draft->version, $encryptionContext);

        $form->withDraft($handoff->draftId);

        $request->attributes->set(self::HANDOFF_ATTRIBUTE, [
            'id' => $handoff->id,
            'draftId' => $handoff->draftId,
            'stage' => $handoff->stage,
            'fromOwnerKey' => $handoff->fromOwnerKey,
        ]);

        // Re-evaluates recipient's canSee/canEdit with `stage` context and strips unauthorized values.
        $props = $this->container->make(SchemaSerializer::class)->serialize(
            form: $form,
            request: $request,
            activeDraftId: $handoff->draftId,
            draftOverrideValues: $hydratedPayload,
        );

        return new JsonResponse($props, 200, self::SECURITY_HEADERS);
    }

    private function findDraftForHandoff(AbstractForm $form, DraftHandoffRecord $handoff): ?DraftRecord
    {
        $driverName = $form->getConfig()->getDraftDriver();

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
            subjectId: null,
            tenantId: $handoff->tenantId,
        );

        /** @var DraftDriverContract $driver */
        $driver = $this->drafts->driver($driverName);

        return $driver->find($draftKey, $handoff->draftId);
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

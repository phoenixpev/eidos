<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Eidos\Forms\Exceptions\InvalidPrivacyStateException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Models\FormLegalHold;
use Eidos\Forms\Privacy\Retention\LegalHoldScope;
use Eidos\Forms\Privacy\Retention\LegalHoldService;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class PrivacyHoldController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly LegalHoldService $holds,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'view', 'form-builder.privacy.view');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;

        $validator = $this->validatorFactory->make($request->query(), [
            'active' => ['nullable', 'boolean'],
            'scope_type' => ['nullable', 'string', 'in:submission,subject,form,tenant'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $query = FormLegalHold::query()
            ->forTenant($tenantId)
            ->orderByDesc('placed_at');

        if ($request->query->has('active') && $request->boolean('active')) {
            $query->active();
        }

        $scopeType = $request->query('scope_type');
        if (is_string($scopeType) && $scopeType !== '') {
            $query->where('scope_type', $scopeType);
        }

        $rawPerPage = $request->query('per_page', 25);
        $perPage = is_numeric($rawPerPage) ? max(1, min(100, (int) $rawPerPage)) : 25;
        $paginator = $query->paginate($perPage);

        $includeNotes = Gate::forUser($user)->allows($this->resolveAbility('holds', 'form-builder.privacy.holds'));

        $data = [];
        foreach ($paginator->items() as $item) {
            if ($item instanceof FormLegalHold) {
                $data[] = $this->serializeHold($item, includeNotes: $includeNotes);
            }
        }

        return new JsonResponse([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function store(Request $request): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'holds', 'form-builder.privacy.holds');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;

        $validator = $this->validatorFactory->make($request->all(), [
            'scope_type' => ['required', 'string', 'in:submission,subject,form,tenant'],
            'scope_ref' => ['nullable', 'string', 'max:150'],
            'subject' => ['nullable', 'array'],
            'subject.identifiers' => ['nullable', 'array', 'max:20'],
            'subject.identifiers.*.type' => ['required_with:subject.identifiers', 'string', 'max:32'],
            'subject.identifiers.*.value' => ['required_with:subject.identifiers', 'string', 'max:512'],
            'subject.user_type' => ['nullable', 'string', 'max:255'],
            'subject.user_id' => ['nullable', 'string', 'max:64'],
            'reason' => ['required', 'string', 'min:1', 'max:2000'],
            'expires_at' => ['nullable', 'date'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $scopeTypeRaw = $request->input('scope_type');
        $scopeType = is_string($scopeTypeRaw) ? $scopeTypeRaw : '';
        $scopeRef = $this->nullableTrimmedString($request->input('scope_ref'));
        $reasonRaw = $request->input('reason');
        $reason = is_string($reasonRaw) ? trim($reasonRaw) : '';
        $rawExpiresAt = $request->input('expires_at');
        $expiresAt = is_string($rawExpiresAt) && trim($rawExpiresAt) !== ''
            ? CarbonImmutable::parse($rawExpiresAt)
            : null;

        try {
            $scope = $this->buildScope($scopeType, $scopeRef, $request->input('subject'), $tenantId);
            if ($scope instanceof JsonResponse) {
                return $scope;
            }

            $hold = $this->holds->place(
                scope: $scope,
                reason: $reason,
                by: $user,
                expiresAt: $expiresAt,
                tenantId: $tenantId,
            );
        } catch (InvalidArgumentException $exception) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => $exception->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
        }

        return new JsonResponse([
            'data' => $this->serializeHold($hold, includeNotes: true),
        ], Response::HTTP_CREATED, self::SECURITY_HEADERS);
    }

    public function release(Request $request, string $hold): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'holds', 'form-builder.privacy.holds');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;

        $validator = $this->validatorFactory->make($request->all(), [
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $note = $this->nullableTrimmedString($request->input('note'));

        try {
            $released = $this->holds->release(
                holdId: $hold,
                by: $user,
                note: $note,
                tenantId: $tenantId,
                scopeByTenant: true,
            );
        } catch (ModelNotFoundException) {
            return new JsonResponse([
                'error' => FormErrorCode::RecordNotFound->value,
                'code' => FormErrorCode::RecordNotFound->value,
                'message' => 'The requested legal hold could not be found.',
            ], Response::HTTP_NOT_FOUND, self::SECURITY_HEADERS);
        } catch (InvalidPrivacyStateException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        return new JsonResponse([
            'data' => $this->serializeHold($released, includeNotes: true),
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    private function buildScope(
        string $scopeType,
        ?string $scopeRef,
        mixed $rawSubject,
        ?string $tenantId,
    ): LegalHoldScope|JsonResponse {
        if ($scopeType === LegalHoldScope::TYPE_SUBMISSION) {
            if ($scopeRef === null) {
                return $this->validationFailedResponse(['scope_ref' => ['A submission ID is required.']]);
            }

            return LegalHoldScope::submission($scopeRef);
        }

        if ($scopeType === LegalHoldScope::TYPE_FORM) {
            if ($scopeRef === null) {
                return $this->validationFailedResponse(['scope_ref' => ['A form key is required.']]);
            }

            return LegalHoldScope::form($scopeRef);
        }

        if ($scopeType === LegalHoldScope::TYPE_TENANT) {
            if ($tenantId !== null) {
                if ($scopeRef !== null && ! hash_equals($tenantId, $scopeRef)) {
                    return new JsonResponse([
                        'error' => FormErrorCode::Forbidden->value,
                        'code' => FormErrorCode::Forbidden->value,
                        'message' => 'Cannot place a legal hold on another tenant.',
                    ], Response::HTTP_FORBIDDEN, self::SECURITY_HEADERS);
                }

                return LegalHoldScope::tenant($tenantId);
            }

            if ($scopeRef === null) {
                return $this->validationFailedResponse(['scope_ref' => ['A tenant ID is required.']]);
            }

            return LegalHoldScope::tenant($scopeRef);
        }

        if (! is_array($rawSubject)) {
            return $this->validationFailedResponse(['subject' => ['Subject identifiers are required for subject-scoped holds.']]);
        }

        $identity = SubjectIdentity::make($tenantId);
        $identifiers = $rawSubject['identifiers'] ?? null;
        if (is_array($identifiers)) {
            foreach ($identifiers as $entry) {
                if (is_array($entry) && isset($entry['type'], $entry['value']) && is_string($entry['type']) && is_string($entry['value'])) {
                    $identity->identifier($entry['type'], $entry['value']);
                }
            }
        }

        $userType = $rawSubject['user_type'] ?? null;
        $userId = $rawSubject['user_id'] ?? null;
        if (is_string($userType) && trim($userType) !== '' && (is_string($userId) || is_int($userId)) && trim((string) $userId) !== '') {
            $identity->userReference($userType, (string) $userId);
        }

        if ($identity->isEmpty()) {
            return $this->validationFailedResponse(['subject' => ['At least one subject identifier is required.']]);
        }

        return LegalHoldScope::subject($identity);
    }

    /**
     * @return array{0: Authenticatable, 1: string|null}|JsonResponse
     */
    private function authorizeAndScope(Request $request, string $abilityKey, string $defaultAbility): array|JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return new JsonResponse([
                'error' => FormErrorCode::Unauthenticated->value,
                'code' => FormErrorCode::Unauthenticated->value,
                'message' => 'Authentication is required.',
            ], Response::HTTP_UNAUTHORIZED, self::SECURITY_HEADERS);
        }

        $ability = $this->resolveAbility($abilityKey, $defaultAbility);
        if (! Gate::forUser($user)->allows($ability)) {
            return new JsonResponse([
                'error' => FormErrorCode::MissingAbility->value,
                'code' => FormErrorCode::MissingAbility->value,
                'message' => 'You do not have permission to perform this privacy action.',
                'details' => [
                    'ability' => $ability,
                ],
            ], Response::HTTP_FORBIDDEN, self::SECURITY_HEADERS);
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        return [$user, $tenantId];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeHold(FormLegalHold $hold, bool $includeNotes): array
    {
        $payload = [
            'id' => $hold->id,
            'tenant_id' => $hold->tenant_id,
            'scope_type' => $hold->scope_type,
            'scope_ref' => $hold->scope_ref,
            'active' => $hold->isActive(),
            'placed_by_type' => $hold->placed_by_type,
            'placed_by_id' => $hold->placed_by_id,
            'placed_at' => $hold->placed_at->toIso8601String(),
            'expires_at' => $hold->expires_at?->toIso8601String(),
            'released_at' => $hold->released_at?->toIso8601String(),
            'released_by_type' => $hold->released_by_type,
            'released_by_id' => $hold->released_by_id,
        ];

        if ($includeNotes) {
            $payload['reason'] = $hold->reason;
            $payload['release_note'] = $hold->release_note;
        }

        return $payload;
    }

    private function resolveAbility(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $configured = $this->container->make('config')->get("form-builder.admin.abilities.privacy.{$key}", $default);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : $default;
    }

    private function nullableTrimmedString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param  array<int|string, array<int, string>>  $errors
     */
    private function validationFailedResponse(array $errors): JsonResponse
    {
        return new JsonResponse([
            'error' => FormErrorCode::ValidationFailed->value,
            'code' => FormErrorCode::ValidationFailed->value,
            'message' => 'The given data was invalid.',
            'details' => [
                'errors' => $errors,
            ],
        ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Admin;

use Eidos\Forms\Destinations\Connections\ConnectionManager;
use Eidos\Forms\Destinations\Models\FormDestinationConnection;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

final class IntegrationConnectionController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly ConnectionManager $connections,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'view', 'form-builder.integrations.view');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;

        $validator = $this->validatorFactory->make($request->query(), [
            'driver' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', 'string', 'in:active,needs_reauth,revoked'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The given data was invalid.',
                'details' => [
                    'errors' => $validator->errors()->toArray(),
                ],
            ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
        }

        $query = FormDestinationConnection::query()
            ->forTenant($tenantId)
            ->withCount('endpoints')
            ->orderBy('key');

        $driver = $request->query('driver');
        if (is_string($driver) && trim($driver) !== '') {
            $query->where('driver', trim($driver));
        }

        $status = $request->query('status');
        if (is_string($status) && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        $rawPerPage = $request->query('per_page', 25);
        $perPage = is_numeric($rawPerPage) ? max(1, min(100, (int) $rawPerPage)) : 25;
        $paginator = $query->paginate($perPage);

        $data = [];
        foreach ($paginator->items() as $item) {
            $data[] = $this->serializeSummary($item);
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

    public function revoke(Request $request, string $connection): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'manage', 'form-builder.integrations.manage');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;

        $record = FormDestinationConnection::query()
            ->forTenant($tenantId)
            ->withCount('endpoints')
            ->whereKey($connection)
            ->first();

        if (! $record instanceof FormDestinationConnection) {
            return new JsonResponse([
                'error' => FormErrorCode::RecordNotFound->value,
                'code' => FormErrorCode::RecordNotFound->value,
                'message' => 'The requested destination connection could not be found.',
            ], Response::HTTP_NOT_FOUND, self::SECURITY_HEADERS);
        }

        $revoked = $this->connections->revoke($record);
        $revoked->loadCount('endpoints');

        return new JsonResponse([
            'data' => $this->serializeSummary($revoked),
        ], Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSummary(FormDestinationConnection $connection): array
    {
        $rawEndpointsCount = $connection->getAttribute('endpoints_count');
        $endpointsCount = is_int($rawEndpointsCount)
            ? $rawEndpointsCount
            : (is_numeric($rawEndpointsCount) ? (int) $rawEndpointsCount : 0);

        return [
            'id' => $connection->id,
            'key' => $connection->key,
            'driver' => $connection->driver,
            'authType' => $connection->auth_type,
            'label' => $connection->label,
            'status' => $connection->status,
            'meta' => $this->sanitizeMeta($connection->meta),
            'tokenExpiresAt' => $connection->token_expires_at?->setTimezone('UTC')->toIso8601String(),
            'endpointsCount' => $endpointsCount,
        ];
    }

    /**
     * Expose only non-secret ConnectionMeta fields matching the frontend contract.
     *
     * @param  array<string, mixed>|null  $meta
     * @return array<string, mixed>|stdClass
     */
    private function sanitizeMeta(?array $meta): array|stdClass
    {
        if ($meta === null) {
            return new stdClass;
        }

        $safe = [];

        $email = $meta['serviceAccountEmail'] ?? ($meta['service_account_email'] ?? null);
        if (is_string($email) && $email !== '') {
            $safe['serviceAccountEmail'] = $email;
        }

        $instanceUrl = $meta['instanceUrl'] ?? ($meta['instance_url'] ?? null);
        if (is_string($instanceUrl) && $instanceUrl !== '') {
            $safe['instanceUrl'] = $instanceUrl;
        }

        $usage = $meta['apiUsage'] ?? ($meta['api_usage'] ?? null);
        if (is_array($usage) && is_numeric($usage['used'] ?? null) && is_numeric($usage['limit'] ?? null)) {
            $safe['apiUsage'] = [
                'used' => (int) $usage['used'],
                'limit' => (int) $usage['limit'],
            ];
        }

        return $safe === [] ? new stdClass : $safe;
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
                'message' => 'You do not have permission to perform this integration action.',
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

    private function resolveAbility(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $configured = $this->container->make('config')->get("form-builder.admin.abilities.integrations.{$key}", $default);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : $default;
    }
}

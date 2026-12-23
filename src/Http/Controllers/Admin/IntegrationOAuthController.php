<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Admin;

use Eidos\Forms\Destinations\OAuth\OAuthConnectionService;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class IntegrationOAuthController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly OAuthConnectionService $oauthService,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function authorize(Request $request, string $driver): JsonResponse
    {
        $authorized = $this->authorizeAndScope($request, 'manage', 'form-builder.integrations.manage');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;

        if (! $this->oauthService->isEnabled()) {
            return $this->errorResponse(
                FormErrorCode::OauthDisabled->value,
                'OAuth connection flows are disabled.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $input = $request->isJson() ? $request->json()->all() : $request->post();
        $validator = $this->validatorFactory->make($input, [
            'key' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}\z/'],
            'label' => ['nullable', 'string', 'max:150'],
            'scopes' => ['nullable', 'array'],
            'scopes.*' => ['string', 'max:255'],
        ]);

        if ($validator->fails()) {
            return $this->errorResponse(
                FormErrorCode::ValidationFailed->value,
                'The given data was invalid.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['errors' => $validator->errors()->toArray()],
            );
        }

        $validated = $validator->validated();
        $key = is_string($validated['key'] ?? null) ? trim($validated['key']) : '';
        $label = is_string($validated['label'] ?? null) && trim($validated['label']) !== ''
            ? trim($validated['label'])
            : null;
        $scopes = [];
        if (is_array($validated['scopes'] ?? null)) {
            foreach ($validated['scopes'] as $scope) {
                if (is_string($scope) && trim($scope) !== '') {
                    $scopes[] = trim($scope);
                }
            }
        }

        try {
            $result = $this->oauthService->startAuthorization(
                driver: $driver,
                key: $key,
                label: $label,
                tenantId: $tenantId,
                user: $user,
                scopes: $scopes,
            );
        } catch (FormBuilderException $exception) {
            return $this->errorResponse($exception->errorCode, $exception->getMessage(), $exception->statusCode);
        } catch (InvalidArgumentException) {
            return $this->errorResponse(
                FormErrorCode::ValidationFailed->value,
                "OAuth provider [{$driver}] is not registered.",
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        } catch (Throwable) {
            return $this->errorResponse(
                FormErrorCode::TokenExchangeFailed->value,
                'Unable to start OAuth authorization flow.',
                Response::HTTP_BAD_GATEWAY,
            );
        }

        return new JsonResponse($result, Response::HTTP_OK, self::SECURITY_HEADERS);
    }

    public function callback(Request $request, string $driver): Response
    {
        $authorized = $this->authorizeAndScope($request, 'manage', 'form-builder.integrations.manage');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [$user, $tenantId] = $authorized;

        if (! $this->oauthService->isEnabled()) {
            return $this->errorResponse(
                FormErrorCode::OauthDisabled->value,
                'OAuth connection flows are disabled.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $state = $request->query('state');
        $stateToken = is_string($state) ? trim($state) : '';

        $providerError = $request->query('error');
        if (is_string($providerError) && trim($providerError) !== '') {
            if ($stateToken !== '') {
                $this->oauthService->discardState($stateToken);
            }

            return $this->errorResponse(
                FormErrorCode::TokenExchangeFailed->value,
                'The OAuth provider declined the authorization request.',
                Response::HTTP_BAD_GATEWAY,
            );
        }

        $code = $request->query('code');
        $codeValue = is_string($code) ? trim($code) : '';

        if ($stateToken === '' || $codeValue === '') {
            if ($stateToken !== '') {
                $this->oauthService->discardState($stateToken);
            }

            return $this->errorResponse(
                FormErrorCode::Forbidden->value,
                'The OAuth state or authorization code is missing.',
                Response::HTTP_FORBIDDEN,
            );
        }

        try {
            $connection = $this->oauthService->handleCallback(
                driver: $driver,
                code: $codeValue,
                state: $stateToken,
                tenantId: $tenantId,
                user: $user,
            );
        } catch (FormBuilderException $exception) {
            $safeMessage = Redactor::scrub($exception->getMessage(), [$codeValue, $stateToken]);

            return $this->errorResponse($exception->errorCode, $safeMessage, $exception->statusCode);
        } catch (Throwable) {
            return $this->errorResponse(
                FormErrorCode::TokenExchangeFailed->value,
                'OAuth token exchange failed.',
                Response::HTTP_BAD_GATEWAY,
            );
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return new JsonResponse([
                'data' => [
                    'id' => $connection->id,
                    'key' => $connection->key,
                    'driver' => $connection->driver,
                    'authType' => $connection->auth_type,
                    'label' => $connection->label,
                    'status' => $connection->status,
                    'tokenExpiresAt' => $connection->token_expires_at?->setTimezone('UTC')->toIso8601String(),
                ],
            ], Response::HTTP_OK, self::SECURITY_HEADERS);
        }

        if ($request->hasSession()) {
            $request->session()->flash('form-builder.oauth_status', 'connected');
            $request->session()->flash('form-builder.oauth_connection_key', $connection->key);
        }

        return new RedirectResponse(
            $this->resolveConnectionsUrl(),
            Response::HTTP_FOUND,
            self::SECURITY_HEADERS,
        );
    }

    private function resolveConnectionsUrl(): string
    {
        if ($this->container->bound('router') && $this->container->bound('url')) {
            $router = $this->container->make('router');
            if ($router->has('form-builder.admin.integrations.connections.index')) {
                /** @var UrlGenerator $url */
                $url = $this->container->make('url');

                return $url->route('form-builder.admin.integrations.connections.index');
            }
        }

        $prefix = $this->container->bound('config')
            ? $this->container->make('config')->get('form-builder.admin.prefix', 'form-builder/admin')
            : 'form-builder/admin';
        $normalized = is_string($prefix) && trim($prefix) !== '' ? trim($prefix, '/') : 'form-builder/admin';

        return '/'.$normalized.'/integrations/connections';
    }

    /**
     * @return array{0: Authenticatable, 1: string|null}|JsonResponse
     */
    private function authorizeAndScope(Request $request, string $abilityKey, string $defaultAbility): array|JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->errorResponse(
                FormErrorCode::Unauthenticated->value,
                'Authentication is required.',
                Response::HTTP_UNAUTHORIZED,
            );
        }

        $ability = $this->resolveAbility($abilityKey, $defaultAbility);
        if (! Gate::forUser($user)->allows($ability)) {
            return $this->errorResponse(
                FormErrorCode::MissingAbility->value,
                'You do not have permission to perform this OAuth action.',
                Response::HTTP_FORBIDDEN,
                ['ability' => $ability],
            );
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

    /**
     * @param  array<string, mixed>  $details
     */
    private function errorResponse(string $code, string $message, int $status, array $details = []): JsonResponse
    {
        $body = [
            'error' => $code,
            'code' => $code,
            'message' => $message,
        ];

        if ($details !== []) {
            $body['details'] = $details;
        }

        return new JsonResponse($body, $status, self::SECURITY_HEADERS);
    }
}

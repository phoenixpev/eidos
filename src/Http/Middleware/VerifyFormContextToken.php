<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Middleware;

use Closure;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

final class VerifyFormContextToken
{
    public const CONTEXT_ATTRIBUTE = 'form_builder_context';

    /** @var list<string> */
    private const array PREVIEW_ALLOWED_ROUTES = [
        'form-builder.schema',
        'form-builder.validate',
        'form-builder.options',
        'form-builder.dev.preview-as',
    ];

    public function __construct(
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $purpose = 'form'): Response
    {
        $formKey = $request->route('formKey');
        if (! is_string($formKey) || $formKey === '') {
            return $this->invalidContextResponse();
        }

        try {
            $expectedTenantId = ($this->tenantContext ?? new TenantContext)->resolve($request);
        } catch (InvalidTenantContextException) {
            return $this->invalidTenantContextResponse();
        }

        $token = $this->extractToken($request);
        $allowSchemaLoad = $purpose === 'schema_load';

        try {
            $payload = ContextSigner::verify(
                token: $token,
                request: $request,
                expectedFormKey: $formKey,
                allowSchemaLoad: $allowSchemaLoad,
                expectedTenantId: $expectedTenantId,
                allowPreview: true,
            );
        } catch (InvalidContextTokenException) {
            return $this->invalidContextResponse();
        }

        if ($payload->purpose === 'preview') {
            $route = $request->route();
            $routeName = $route instanceof Route ? $route->getName() : null;
            if (! is_string($routeName) || ! in_array($routeName, self::PREVIEW_ALLOWED_ROUTES, true)) {
                return $this->previewReadOnlyResponse();
            }
        }

        $request->attributes->set(self::CONTEXT_ATTRIBUTE, $payload);

        return $next($request);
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

    private function invalidContextResponse(): JsonResponse
    {
        $key = 'form-builder::form-builder.errors.invalid_context_token';
        $translated = trans($key);
        $message = is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : 'The form context token is invalid or has expired.';

        return new JsonResponse([
            'error' => InvalidContextTokenException::ERROR_CODE,
            'code' => InvalidContextTokenException::ERROR_CODE,
            'message' => $message,
        ], InvalidContextTokenException::STATUS_CODE);
    }

    private function invalidTenantContextResponse(): JsonResponse
    {
        $key = 'form-builder::form-builder.errors.invalid_tenant_context';
        $translated = trans($key);
        $message = is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : 'A valid tenant context is required for this form.';

        return new JsonResponse([
            'error' => InvalidTenantContextException::ERROR_CODE,
            'code' => InvalidTenantContextException::ERROR_CODE,
            'message' => $message,
        ], InvalidTenantContextException::STATUS_CODE);
    }

    private function previewReadOnlyResponse(): JsonResponse
    {
        $key = 'form-builder::form-builder.errors.preview_token_read_only';
        $translated = trans($key);
        $message = is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : 'Preview tokens are read-only and cannot access this endpoint.';

        return new JsonResponse([
            'error' => FormErrorCode::PreviewTokenReadOnly->value,
            'code' => FormErrorCode::PreviewTokenReadOnly->value,
            'message' => $message,
        ], Response::HTTP_FORBIDDEN);
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Middleware;

use Closure;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifyFormContextToken
{
    public const CONTEXT_ATTRIBUTE = 'form_builder_context';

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
            );
        } catch (InvalidContextTokenException) {
            return $this->invalidContextResponse();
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
        $message = is_string($translated) && $translated !== $key
            ? $translated
            : 'The form context token is invalid or has expired.';

        return new JsonResponse([
            'error' => InvalidContextTokenException::ERROR_CODE,
            'message' => $message,
        ], InvalidContextTokenException::STATUS_CODE);
    }

    private function invalidTenantContextResponse(): JsonResponse
    {
        $key = 'form-builder::form-builder.errors.invalid_tenant_context';
        $translated = trans($key);
        $message = is_string($translated) && $translated !== $key
            ? $translated
            : 'A valid tenant context is required for this form.';

        return new JsonResponse([
            'error' => InvalidTenantContextException::ERROR_CODE,
            'message' => $message,
        ], InvalidTenantContextException::STATUS_CODE);
    }
}

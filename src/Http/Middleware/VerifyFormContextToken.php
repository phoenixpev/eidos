<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Middleware;

use Closure;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Support\ContextSigner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifyFormContextToken
{
    public const CONTEXT_ATTRIBUTE = 'form_builder_context';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $purpose = 'form'): Response
    {
        $formKey = $request->route('formKey');
        if (! is_string($formKey) || $formKey === '') {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'message' => 'The form context token is invalid or has expired.',
            ], InvalidContextTokenException::STATUS_CODE);
        }

        $token = $this->extractToken($request);
        $allowSchemaLoad = $purpose === 'schema_load';

        try {
            $payload = ContextSigner::verify(
                token: $token,
                request: $request,
                expectedFormKey: $formKey,
                allowSchemaLoad: $allowSchemaLoad,
            );
        } catch (InvalidContextTokenException $exception) {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'message' => $exception->getMessage(),
            ], InvalidContextTokenException::STATUS_CODE);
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

        $bodyToken = $request->input('contextToken', $request->input('_contextToken'));
        if (is_string($bodyToken) && trim($bodyToken) !== '') {
            return trim($bodyToken);
        }

        $queryToken = $request->query('token');
        if (is_string($queryToken) && trim($queryToken) !== '') {
            return trim($queryToken);
        }

        return '';
    }
}

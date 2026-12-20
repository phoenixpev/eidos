<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Support\ContextTokenPayload;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ValidateFormController
{
    public function __construct(
        private readonly Container $container,
    ) {}

    public function __invoke(Request $request, string $formKey): Response
    {
        $form = $this->resolveForm($request);
        if (! $form instanceof AbstractForm) {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'message' => 'The form context token is invalid or has expired.',
            ], InvalidContextTokenException::STATUS_CODE);
        }

        $result = $form->validateRequest($request, isSubmit: false);

        $headers = [
            'Precognition' => 'true',
            'Vary' => 'Precognition',
        ];

        $errorBag = $this->sanitizeErrorBag($request->header('X-Inertia-Error-Bag'));
        if ($errorBag !== null) {
            $headers['X-Inertia-Error-Bag'] = $errorBag;
        }

        if ($result['valid']) {
            $headers['Precognition-Success'] = 'true';

            return new Response('', 204, $headers);
        }

        return new JsonResponse([
            'message' => $this->summarizeErrors($result['errors']),
            'errors' => $result['errors'],
        ], 422, $headers);
    }

    private function resolveForm(Request $request): ?AbstractForm
    {
        $form = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);
        if ($form instanceof AbstractForm) {
            return $form;
        }

        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload) {
            return null;
        }

        $resolved = $this->container->make($context->formClass);

        return $resolved instanceof AbstractForm ? $resolved : null;
    }

    private function sanitizeErrorBag(mixed $raw): ?string
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $cleaned = preg_replace('/[^a-zA-Z0-9_-]/', '', $raw);
        if (! is_string($cleaned) || $cleaned === '') {
            return null;
        }

        return substr($cleaned, 0, 120);
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function summarizeErrors(array $errors): string
    {
        $first = null;
        $totalMessages = 0;

        foreach ($errors as $messages) {
            foreach ($messages as $message) {
                $first ??= $message;
                $totalMessages++;
            }
        }

        if ($first === null) {
            return 'The given data was invalid.';
        }

        $remaining = $totalMessages - 1;
        if ($remaining === 0) {
            return $first;
        }

        $plural = $remaining === 1 ? 'error' : 'errors';

        return "{$first} (and {$remaining} more {$plural}.)";
    }
}

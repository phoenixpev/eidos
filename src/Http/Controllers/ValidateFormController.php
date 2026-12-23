<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\PrecognitionResponse;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Symfony\Component\HttpFoundation\Response;

final class ValidateFormController
{
    public function __construct(
        private readonly Container $container,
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

        $form = $this->resolveForm($request);
        if (! $form instanceof AbstractForm) {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'message' => 'The form context token is invalid or has expired.',
            ], InvalidContextTokenException::STATUS_CODE);
        }

        $result = $form->validateRequest($request, isSubmit: false);

        $response = PrecognitionResponse::make($request, $result, formId: $form->id());
        if (! $response->headers->has('X-Form-Server-Time')) {
            $response->headers->set('X-Form-Server-Time', CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.v\Z'));
        }

        if ($response instanceof JsonResponse && isset($result['meta']) && $result['meta'] !== []) {
            $payload = $response->getData(true);
            if (is_array($payload)) {
                $payload['meta'] = $result['meta'];
                $response->setData($payload);
            }
        }

        return $response;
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
}

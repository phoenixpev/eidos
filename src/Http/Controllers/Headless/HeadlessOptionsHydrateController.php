<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Headless;

use Eidos\Forms\Headless\HeadlessErrorResponse;
use Eidos\Forms\Headless\HeadlessRequestGuard;
use Eidos\Forms\Headless\HeadlessSchemaFormat;
use Eidos\Forms\Http\Controllers\OptionsHydrateController;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class HeadlessOptionsHydrateController
{
    public function __construct(
        private readonly HeadlessRequestGuard $guard,
        private readonly OptionsHydrateController $hydrateController,
    ) {}

    public function __invoke(Request $request, string $formKey): JsonResponse
    {
        $prepared = $this->guard->prepare(
            request: $request,
            formKey: $formKey,
            requireContextToken: true,
            checkPayloadSize: true,
        );

        if ($prepared instanceof JsonResponse) {
            return $prepared;
        }

        $schemaFormat = $prepared['schemaFormat'];
        $context = $prepared['context'];
        $form = $prepared['form'];

        if (! $context instanceof ContextTokenPayload) {
            return HeadlessErrorResponse::make(
                FormErrorCode::InvalidContextToken,
                'A valid X-Form-Context header is required.',
                403,
                schemaFormat: $schemaFormat,
            );
        }

        $decoded = $this->guard->decodeJsonObject($request, $schemaFormat);
        if ($decoded instanceof JsonResponse) {
            return $decoded;
        }

        $subRequest = Request::create(
            uri: $request->getRequestUri(),
            method: 'POST',
            parameters: $decoded,
            cookies: $request->cookies->all(),
            files: [],
            server: $request->server->all(),
            content: json_encode($decoded, JSON_THROW_ON_ERROR),
        );
        $subRequest->headers->replace($request->headers->all());
        $subRequest->headers->set('Accept', 'application/json');
        $subRequest->headers->set('Content-Type', 'application/json');
        $subRequest->attributes->replace($request->attributes->all());
        $subRequest->setUserResolver($request->getUserResolver());
        if ($request->hasSession()) {
            $subRequest->setLaravelSession($request->session());
        }

        $outcome = $this->hydrateController->hydrateForForm($subRequest, $context, $form);

        if (isset($outcome['errorCode'])) {
            $details = isset($outcome['body']['details']) && is_array($outcome['body']['details'])
                ? $outcome['body']['details']
                : [];

            return HeadlessErrorResponse::make(
                $outcome['errorCode'],
                $outcome['errorMessage'] ?? 'Hydration request failed.',
                $outcome['status'],
                $details,
                schemaFormat: $schemaFormat,
            );
        }

        return new JsonResponse(
            $outcome['body'],
            $outcome['status'],
            [
                HeadlessSchemaFormat::HEADER => (string) $schemaFormat,
                'Cache-Control' => 'no-store',
            ],
        );
    }
}

<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Headless;

use Eidos\Forms\Headless\HeadlessErrorResponse;
use Eidos\Forms\Headless\HeadlessRequestGuard;
use Eidos\Forms\Headless\HeadlessSchemaFormat;
use Eidos\Forms\Http\Controllers\LookupController;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class HeadlessLookupController
{
    public function __construct(
        private readonly HeadlessRequestGuard $guard,
        private readonly LookupController $lookupController,
    ) {}

    public function __invoke(Request $request, string $formKey, string $field): JsonResponse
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

        $response = ($this->lookupController)($subRequest, $formKey, $field);
        $status = $response->getStatusCode();

        if ($status >= 400) {
            $data = $response->getData(true);
            $rawCode = is_array($data) && is_string($data['code'] ?? null)
                ? $data['code']
                : (is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : FormErrorCode::ValidationFailed->value);
            $message = is_array($data) && is_string($data['message'] ?? null)
                ? $data['message']
                : 'Lookup request failed.';
            $details = is_array($data) && isset($data['errors']) && is_array($data['errors'])
                ? ['errors' => $data['errors']]
                : [];

            return HeadlessErrorResponse::make(
                $rawCode,
                $message,
                $status,
                $details,
                schemaFormat: $schemaFormat,
            );
        }

        $response->headers->set(HeadlessSchemaFormat::HEADER, (string) $schemaFormat);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}

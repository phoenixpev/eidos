<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Headless;

use Eidos\Forms\Headless\HeadlessErrorResponse;
use Eidos\Forms\Headless\HeadlessRequestGuard;
use Eidos\Forms\Headless\HeadlessSchemaFormat;
use Eidos\Forms\Persistence\DeferredSubmissionStore;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class HeadlessSubmissionStatusController
{
    public function __construct(
        private readonly HeadlessRequestGuard $guard,
        private readonly DeferredSubmissionStore $submissions,
    ) {}

    public function __invoke(Request $request, string $formKey, string $submissionId): JsonResponse
    {
        $prepared = $this->guard->prepare(
            request: $request,
            formKey: $formKey,
            requireContextToken: true,
            checkPayloadSize: false,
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

        $ownerKey = $context->ownerKey;
        if (str_starts_with($context->ownerKey, HeadlessRequestGuard::GUEST_OWNER_PREFIX)) {
            $mappedOwnerKey = HeadlessRequestGuard::mapGuestOwnerKey($context, $this->guard->resolveConfig());
            if ($mappedOwnerKey === null) {
                return HeadlessErrorResponse::make(
                    FormErrorCode::InvalidContextToken,
                    'The form context token is invalid.',
                    403,
                    schemaFormat: $schemaFormat,
                );
            }
            $ownerKey = $mappedOwnerKey;
        }

        $row = $this->submissions->findScoped(
            submissionId: $submissionId,
            tenantId: $context->tenantId,
            formKey: $context->formId,
            ownerKey: $ownerKey,
        );

        if ($row === null) {
            return HeadlessErrorResponse::make(
                FormErrorCode::RecordNotFound,
                'The requested submission could not be found.',
                404,
                schemaFormat: $schemaFormat,
            );
        }

        return new JsonResponse(
            $this->submissions->toStatusArray($row),
            200,
            [
                HeadlessSchemaFormat::HEADER => (string) $schemaFormat,
                'Cache-Control' => 'no-store',
            ],
        );
    }
}

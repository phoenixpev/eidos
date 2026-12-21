<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Persistence\DeferredSubmissionStore;
use Eidos\Forms\Support\ContextTokenPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DeferredSubmissionStatusController
{
    public function __construct(
        private readonly DeferredSubmissionStore $submissions,
    ) {}

    public function __invoke(Request $request, string $formKey, string $submissionId): JsonResponse
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload) {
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

        $row = $this->submissions->findScoped(
            submissionId: $submissionId,
            tenantId: $context->tenantId,
            formKey: $context->formId,
            ownerKey: $context->ownerKey,
        );

        if ($row === null) {
            $key = 'form-builder::form-builder.errors.submission_not_found';
            $translated = trans($key);
            $message = is_string($translated) && $translated !== $key
                ? $translated
                : 'The requested submission could not be found.';

            return new JsonResponse([
                'error' => 'submission_not_found',
                'message' => $message,
            ], 404);
        }

        return new JsonResponse($this->submissions->toStatusArray($row), 200);
    }
}

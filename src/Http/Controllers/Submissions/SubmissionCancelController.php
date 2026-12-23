<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Submissions;

use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Submissions\UndoSendCoordinator;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SubmissionCancelController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly UndoSendCoordinator $undoSend,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function __invoke(Request $request, string $formKey, string $submission): JsonResponse
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload) {
            return new JsonResponse([
                'error' => FormErrorCode::InvalidContextToken->value,
                'code' => FormErrorCode::InvalidContextToken->value,
                'message' => 'The form context token is invalid or has expired.',
            ], 403, self::SECURITY_HEADERS);
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $query = FormSubmission::query()
            ->withoutGlobalScope('tenant')
            ->withTransient()
            ->where('form_key', $formKey)
            ->whereKey($submission);

        if ($tenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $tenantId);
        }

        $record = $query->first();
        if (! $record instanceof FormSubmission) {
            return new JsonResponse([
                'error' => FormErrorCode::RecordNotFound->value,
                'code' => FormErrorCode::RecordNotFound->value,
                'message' => 'The requested submission could not be found.',
            ], 404, self::SECURITY_HEADERS);
        }

        $rawDeferredId = $request->input('deferredSubmissionId');
        $deferredSubmissionId = is_string($rawDeferredId) && trim($rawDeferredId) !== '' ? trim($rawDeferredId) : null;

        try {
            $outcome = $this->undoSend->cancel($record, $context, $deferredSubmissionId);
        } catch (FormBuilderException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        return new JsonResponse([
            'processingStatus' => $outcome['processingStatus'],
        ], 200, self::SECURITY_HEADERS);
    }
}

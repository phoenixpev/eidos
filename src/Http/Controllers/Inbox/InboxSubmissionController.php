<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Inbox;

use Carbon\CarbonImmutable;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Models\FormSubmissionTransition;
use Eidos\Forms\Policies\FormSubmissionPolicy;
use Eidos\Forms\Schema\History\HistoricalSchemaResolver;
use Eidos\Forms\Submissions\EditGrant;
use Eidos\Forms\Submissions\SubmissionStore;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Workflows\SubmissionWorkflow;
use Eidos\Forms\Workflows\WorkflowEngine;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

final class InboxSubmissionController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly FormBuilderRegistry $registry,
        private readonly FormSubmissionPolicy $policy,
        private readonly HistoricalSchemaResolver $historicalResolver,
        private readonly WorkflowEngine $workflowEngine,
        private readonly SubmissionStore $store,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function show(Request $request, string $formKey, string $submission): Response
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->errorResponse(FormErrorCode::Unauthenticated, 'Authentication is required.', 401);
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $record = $this->findScopedSubmission($formKey, $submission, $tenantId);
        if ($record === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested submission could not be found.', 404);
        }

        if (! $this->policy->view($user, $record)) {
            return $this->errorResponse(FormErrorCode::Forbidden, 'You are not allowed to view this submission.', 403);
        }

        $form = $this->registry->hasForm($formKey) ? $this->registry->resolve($formKey) : null;
        $workflow = $this->resolveWorkflow($form);
        $historical = $this->historicalResolver->forSubmission($record, $user, $form);

        $transitions = [];
        if ($workflow !== null && ! $historical['formDefinitionMissing']) {
            $canForce = $this->policy->forceTransition($user, $record);
            foreach ($this->workflowEngine->available($record, $user, $workflow, canForce: $canForce) as $transition) {
                $transitions[] = $transition->toOptionArray();
            }
        }

        $timeline = FormSubmissionTransition::query()
            ->withoutGlobalScope('tenant')
            ->where('submission_id', $record->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(static function (FormSubmissionTransition $row) use ($workflow): array {
                $label = $workflow?->findTransition($row->transition)?->label;

                return $row->toTimelineEntry(includeComment: true, label: $label);
            })
            ->values()
            ->all();

        $summary = InboxController::summarizeSubmission($record, $workflow);
        $payload = [
            'submission' => [
                ...$summary,
                'formVersion' => $record->form_version,
                'schemaHash' => $record->schema_hash,
                'isHistoricalSchema' => $historical['meta']['isHistoricalSchema'],
                'editableUntil' => $record->editable_until?->toIso8601String(),
                'lockVersion' => $record->lock_version,
                'decryptionFailed' => $historical['decryptionFailed'],
                'formDefinitionMissing' => $historical['formDefinitionMissing'],
            ],
            'form' => [
                'nodes' => $historical['nodes'],
                'values' => $historical['values'],
                'historical' => $historical['meta'],
                'conditionAsts' => $historical['conditionAsts'],
                'formulaAsts' => $historical['formulaAsts'],
            ],
            'transitions' => $transitions,
            'timeline' => $timeline,
        ];

        if ($this->wantsJsonOnly($request) || ! class_exists(Inertia::class)) {
            return new JsonResponse($payload, 200, self::SECURITY_HEADERS);
        }

        $response = Inertia::render('FormBuilder/Inbox/Show', $payload)->toResponse($request);
        $response->headers->add(self::SECURITY_HEADERS);

        return $response;
    }

    public function editLink(Request $request, string $formKey, string $submission): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->errorResponse(FormErrorCode::Unauthenticated, 'Authentication is required.', 401);
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $record = $this->findScopedSubmission($formKey, $submission, $tenantId);
        if ($record === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested submission could not be found.', 404);
        }

        if (! $this->policy->manageEditLinks($user, $record)) {
            return $this->errorResponse(FormErrorCode::Forbidden, 'You are not allowed to manage edit links for this submission.', 403);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'action' => ['required', 'string', 'in:revoke,regenerate'],
            'extendUntil' => ['nullable', 'date'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The given data was invalid.',
                'details' => ['errors' => $validator->errors()->toArray()],
            ], 422, self::SECURITY_HEADERS);
        }

        $action = $request->string('action')->toString();
        if ($action === 'revoke') {
            $updated = EditGrant::revokeAll($record);

            return new JsonResponse([
                'editableUntil' => $updated->editable_until?->toIso8601String(),
            ], 200, self::SECURITY_HEADERS);
        }

        $extendUntil = $request->input('extendUntil');
        $expiresAt = is_string($extendUntil) && trim($extendUntil) !== ''
            ? CarbonImmutable::parse($extendUntil)->setTimezone('UTC')
            : ($record->editable_until !== null && $record->editable_until->isFuture()
                ? $record->editable_until
                : CarbonImmutable::now('UTC')->addHours(48));

        if ($expiresAt->isPast()) {
            return $this->errorResponse(
                FormErrorCode::ValidationFailed,
                'The edit link expiration timestamp must be in the future.',
                422,
            );
        }

        $record->edit_token_version = $record->edit_token_version + 1;
        $record->editable_until = $expiresAt;
        $record->save();

        $editUrl = $this->container->bound('router') && $this->container->make('router')->has('form-builder.submissions.edit')
            ? EditGrant::issueSignedEditUrl($record, $expiresAt)
            : null;

        return new JsonResponse([
            'editUrl' => $editUrl,
            'editableUntil' => $expiresAt->toIso8601String(),
        ], 200, self::SECURITY_HEADERS);
    }

    public function destroy(Request $request, string $formKey, string $submission): Response
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->errorResponse(FormErrorCode::Unauthenticated, 'Authentication is required.', 401);
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $record = $this->findScopedSubmission($formKey, $submission, $tenantId);
        if ($record === null) {
            return $this->errorResponse(FormErrorCode::RecordNotFound, 'The requested submission could not be found.', 404);
        }

        if (! $this->policy->delete($user, $record)) {
            return $this->errorResponse(FormErrorCode::Forbidden, 'You are not allowed to delete this submission.', 403);
        }

        $this->store->delete($record, permanent: false);

        if ($this->wantsJsonOnly($request)) {
            return new JsonResponse(['deleted' => true], 200, self::SECURITY_HEADERS);
        }

        $target = $this->container->bound('router') && $this->container->make('router')->has('form-builder.admin.inbox.index')
            ? route('form-builder.admin.inbox.index', ['formKey' => $formKey])
            : '/';

        return new RedirectResponse($target, 303, self::SECURITY_HEADERS);
    }

    private function findScopedSubmission(string $formKey, string $submissionId, ?string $tenantId): ?FormSubmission
    {
        $query = FormSubmission::query()
            ->withoutGlobalScope('tenant')
            ->where('form_key', $formKey)
            ->whereKey($submissionId);

        if ($tenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $tenantId);
        }

        $record = $query->first();

        return $record instanceof FormSubmission ? $record : null;
    }

    private function resolveWorkflow(?AbstractForm $form): ?SubmissionWorkflow
    {
        if ($form === null) {
            return null;
        }

        return $this->resolveWorkflowFromConfig($form->getConfig());
    }

    private function resolveWorkflowFromConfig(object $config): ?SubmissionWorkflow
    {
        if (method_exists($config, 'getWorkflow')) {
            $workflow = $config->getWorkflow();

            return $workflow instanceof SubmissionWorkflow ? $workflow : null;
        }

        return null;
    }

    private function wantsJsonOnly(Request $request): bool
    {
        return $request->expectsJson() && ! $request->headers->has('X-Inertia');
    }

    private function errorResponse(FormErrorCode $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'error' => $code->value,
            'code' => $code->value,
            'message' => $message,
        ], $status, self::SECURITY_HEADERS);
    }
}

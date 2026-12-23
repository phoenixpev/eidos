<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Inbox;

use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Exceptions\OptimisticLockException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Policies\FormSubmissionPolicy;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Workflows\SubmissionWorkflow;
use Eidos\Forms\Workflows\WorkflowEngine;
use Eidos\Forms\Workflows\WorkflowException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

final class InboxTransitionController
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
        private readonly WorkflowEngine $engine,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function store(Request $request, string $formKey, string $submission): Response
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

        if (! $this->policy->transition($user, $record)) {
            return $this->errorResponse(FormErrorCode::Forbidden, 'You are not allowed to transition this submission.', 403);
        }

        if (! $this->registry->hasForm($formKey)) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Form definition is missing; transitions are disabled.', 422);
        }

        $form = $this->registry->resolve($formKey);
        $workflow = $this->resolveWorkflow($form);
        if ($workflow === null) {
            return $this->errorResponse(FormErrorCode::TransitionNotAllowed, 'No workflow is configured for this form.', 422);
        }

        $maxCommentLength = $this->readPositiveIntConfig('form-builder.workflows.comments.max_length', 5000);
        $validator = $this->validatorFactory->make($request->all(), [
            'transition' => ['required', 'string', 'max:64'],
            'comment' => ['nullable', 'string', "max:{$maxCommentLength}"],
            'lockVersion' => ['required', 'integer', 'min:0'],
            'fieldComments' => ['nullable', 'array'],
            'fieldComments.*.path' => ['required_with:fieldComments', 'string', 'max:180'],
            'fieldComments.*.body' => ['nullable', 'string', "max:{$maxCommentLength}"],
            'fieldComments.*.flag' => ['required_with:fieldComments', 'string', 'in:comment,changes_requested'],
            'force' => ['nullable', 'boolean'],
            'targetStage' => ['nullable', 'string', 'max:64'],
            'targetStatus' => ['nullable', 'string', 'max:32'],
            'skipApproverType' => ['nullable', 'string', 'max:255'],
            'skipApproverId' => ['nullable', 'string', 'max:64'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The given data was invalid.',
                'details' => ['errors' => $validator->errors()->toArray()],
            ], 422, self::SECURITY_HEADERS);
        }

        $transitionName = $request->string('transition')->toString();
        $transitionDef = $workflow->findTransition($transitionName);
        $requestsForce = $request->boolean('force')
            || ($transitionDef !== null && $transitionDef->forceOnly)
            || in_array($transitionName, ['skip_approver', 'skip_stage', 'move_to'], true);

        if ($requestsForce && ! $this->policy->forceTransition($user, $record)) {
            return $this->errorResponse(
                FormErrorCode::Forbidden,
                'You lack permission to execute forced workflow transitions.',
                403,
            );
        }

        /** @var list<array{path: string, body: string, flag: 'comment'|'changes_requested'}> $fieldComments */
        $fieldComments = [];
        $rawFieldComments = $request->input('fieldComments');
        if (is_array($rawFieldComments)) {
            foreach ($rawFieldComments as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $path = isset($entry['path']) && is_string($entry['path']) ? $entry['path'] : '';
                $body = isset($entry['body']) && is_string($entry['body']) ? $entry['body'] : '';
                $flag = ($entry['flag'] ?? 'comment') === 'changes_requested' ? 'changes_requested' : 'comment';
                $fieldComments[] = [
                    'path' => $path,
                    'body' => $body,
                    'flag' => $flag,
                ];
            }
        }

        $rawComment = $request->input('comment');
        $comment = is_string($rawComment) ? $rawComment : null;
        $rawTargetStage = $request->input('targetStage');
        $rawTargetStatus = $request->input('targetStatus');
        $rawSkipType = $request->input('skipApproverType');
        $rawSkipId = $request->input('skipApproverId');

        try {
            $updated = $this->engine->apply(
                submission: $record,
                transitionName: $transitionName,
                workflow: $workflow,
                actor: $user,
                comment: $comment,
                expectedLockVersion: $request->integer('lockVersion'),
                fieldComments: $fieldComments,
                force: $requestsForce,
                targetStage: is_string($rawTargetStage) ? $rawTargetStage : null,
                targetStatus: is_string($rawTargetStatus) ? $rawTargetStatus : null,
                skipApproverType: is_string($rawSkipType) ? $rawSkipType : null,
                skipApproverId: is_string($rawSkipId) ? $rawSkipId : null,
            );
        } catch (OptimisticLockException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        } catch (WorkflowException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $summary = InboxController::summarizeSubmission($updated, $workflow);
        $summary['lockVersion'] = $updated->lock_version;

        if ($this->wantsJsonOnly($request)) {
            return new JsonResponse(['submission' => $summary], 200, self::SECURITY_HEADERS);
        }

        if ($request->hasSession()) {
            $request->session()->flash('form-builder.transition', [
                'transition' => $transitionName,
                'status' => $updated->status,
                'lockVersion' => $updated->lock_version,
            ]);
        }

        $backUrl = $this->resolveSafeRedirectUrl($request, $formKey, $updated->id);

        return new RedirectResponse($backUrl, 303, self::SECURITY_HEADERS);
    }

    private function resolveSafeRedirectUrl(Request $request, string $formKey, string $submissionId): string
    {
        $referer = $request->headers->get('Referer');
        if (is_string($referer)) {
            $trimmed = trim($referer);
            if ($trimmed !== '' && preg_match('/[\x00-\x1F\x7F]/', $trimmed) !== 1) {
                if (str_starts_with($trimmed, '/') && ! str_starts_with($trimmed, '//') && ! str_starts_with($trimmed, '/\\')) {
                    return $trimmed;
                }

                $parts = parse_url($trimmed);
                if (
                    is_array($parts)
                    && isset($parts['scheme'], $parts['host'])
                    && ! isset($parts['user'])
                    && ! isset($parts['pass'])
                ) {
                    $scheme = strtolower($parts['scheme']);
                    if ($scheme === 'http' || $scheme === 'https') {
                        $host = strtolower($parts['host']);
                        $port = $parts['port'] ?? null;
                        $defaultPort = $scheme === 'https' ? 443 : 80;
                        $origin = $scheme.'://'.$host.($port !== null && $port !== $defaultPort ? ':'.$port : '');
                        $expectedOrigin = strtolower($request->getSchemeAndHttpHost());

                        if (hash_equals($expectedOrigin, $origin)) {
                            return $trimmed;
                        }
                    }
                }
            }
        }

        if ($this->container->bound('router') && $this->container->make('router')->has('form-builder.admin.inbox.submissions.show')) {
            return URL::route('form-builder.admin.inbox.submissions.show', [
                'formKey' => $formKey,
                'submission' => $submissionId,
            ]);
        }

        return '/';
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

    private function resolveWorkflow(AbstractForm $form): ?SubmissionWorkflow
    {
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

    private function readPositiveIntConfig(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $raw = $this->container->make('config')->get($key, $default);

        return is_int($raw) && $raw >= 1 ? $raw : (is_numeric($raw) && (int) $raw >= 1 ? (int) $raw : $default);
    }
}

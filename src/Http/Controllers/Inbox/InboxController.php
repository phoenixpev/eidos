<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Inbox;

use Carbon\CarbonImmutable;
use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Exceptions\UnauthorizedFieldActionException;
use Eidos\Forms\Exceptions\UnknownInboxFieldException;
use Eidos\Forms\Exceptions\UnsupportedInboxOperatorException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Policies\FormSubmissionPolicy;
use Eidos\Forms\Submissions\SubmissionQuery;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Workflows\SubmissionWorkflow;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class InboxController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    /** @var list<string> */
    private const array LIST_COLUMNS = [
        'id',
        'tenant_id',
        'reference',
        'form_key',
        'status',
        'processing_status',
        'workflow_stage',
        'stage_due_at',
        'closed_at',
        'submitter_id',
        'guest_email_hash',
        'index_data',
        'submitted_at',
    ];

    public function __construct(
        private readonly FormBuilderRegistry $registry,
        private readonly FormSubmissionPolicy $policy,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function forms(Request $request): Response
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

        $authorized = [];
        foreach (array_keys($this->registry->all()) as $formKey) {
            if (! $this->policy->viewAny($user, $formKey)) {
                continue;
            }

            $label = $formKey;
            try {
                $label = $this->resolveInboxLabel($this->registry->resolve($formKey)->getConfig(), $formKey);
            } catch (Throwable) {
                // Keep fallback formKey label when form cannot be resolved.
            }

            $authorized[$formKey] = $label;
        }

        $counts = [];
        if ($authorized !== []) {
            $countQuery = FormSubmission::query()
                ->withoutGlobalScope('tenant')
                ->where('processing_status', 'completed')
                ->whereIn('form_key', array_keys($authorized));

            if ($tenantId === null) {
                $countQuery->whereNull('tenant_id');
            } else {
                $countQuery->where('tenant_id', $tenantId);
            }

            $rawCounts = $countQuery
                ->reorder()
                ->selectRaw('form_key, COUNT(*) as aggregate')
                ->groupBy('form_key')
                ->pluck('aggregate', 'form_key');

            foreach ($rawCounts as $key => $aggregate) {
                if (is_string($key)) {
                    $counts[$key] = is_int($aggregate) ? $aggregate : (is_numeric($aggregate) ? (int) $aggregate : 0);
                }
            }
        }

        $summaries = [];
        foreach ($authorized as $formKey => $label) {
            $summaries[] = [
                'key' => $formKey,
                'label' => $label,
                'count' => $counts[$formKey] ?? 0,
            ];
        }

        $props = ['forms' => $summaries];
        if ($this->wantsJsonOnly($request) || ! class_exists(Inertia::class)) {
            return new JsonResponse($props, 200, self::SECURITY_HEADERS);
        }

        $response = Inertia::render('FormBuilder/Inbox/Forms', $props)->toResponse($request);
        $response->headers->add(self::SECURITY_HEADERS);

        return $response;
    }

    public function index(Request $request, string $formKey): Response
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->errorResponse(FormErrorCode::Unauthenticated, 'Authentication is required.', 401);
        }

        if (! $this->policy->viewAny($user, $formKey)) {
            return $this->errorResponse(FormErrorCode::Forbidden, 'You are not allowed to view submissions for this form.', 403);
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $defaultPerPage = $this->readPositiveIntConfig('form-builder.inbox.per_page', 25);
        $maxPerPage = max($defaultPerPage, $this->readPositiveIntConfig('form-builder.inbox.max_per_page', 100));

        $validator = $this->validatorFactory->make($request->query(), [
            'status' => ['nullable', 'array'],
            'status.*' => ['string', 'max:32'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:200'],
            'filter' => ['nullable', 'array'],
            'sort' => ['nullable', 'string', 'max:191'],
            'dir' => ['nullable', 'string', 'in:asc,desc'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', "max:{$maxPerPage}"],
            'assigned' => ['nullable', 'string', 'in:me'],
            'overdue' => ['nullable', 'boolean'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The given filter parameters are invalid.',
                'details' => ['errors' => $validator->errors()->toArray()],
            ], 422, self::SECURITY_HEADERS);
        }

        $form = $this->registry->hasForm($formKey) ? $this->registry->resolve($formKey) : null;
        $workflow = $this->resolveWorkflow($form);
        $query = new SubmissionQuery(formKey: $formKey, form: $form, tenantId: $tenantId);

        try {
            $query = $query->authorizeFor($user);

            $rawStatuses = $request->query('status');
            if (is_array($rawStatuses)) {
                $statuses = [];
                foreach ($rawStatuses as $status) {
                    if (is_string($status) && trim($status) !== '') {
                        $statuses[] = trim($status);
                    }
                }
                if ($statuses !== []) {
                    $query = $query->status($statuses);
                }
            }

            $from = $request->query('from');
            $to = $request->query('to');
            $fromDate = is_string($from) && trim($from) !== '' ? CarbonImmutable::parse($from) : null;
            $toDate = is_string($to) && trim($to) !== '' ? CarbonImmutable::parse($to) : null;
            if ($fromDate !== null || $toDate !== null) {
                $query = $query->submittedBetween($fromDate, $toDate);
            }

            $search = $request->query('q');
            if (is_string($search) && trim($search) !== '') {
                $query = $query->search($search);
            }

            $rawFilters = $request->query('filter');
            if (is_array($rawFilters)) {
                foreach ($rawFilters as $path => $spec) {
                    if (! is_string($path) || ! is_array($spec)) {
                        continue;
                    }
                    $opString = isset($spec['op']) && is_string($spec['op']) ? $spec['op'] : '';
                    $operator = Operator::tryFrom($opString);
                    if ($operator === null) {
                        return $this->errorResponse(
                            FormErrorCode::ValidationFailed,
                            "Unsupported filter operator [{$opString}].",
                            422,
                        );
                    }
                    $query = $query->whereField($path, $operator, $spec['value'] ?? null);
                }
            }

            $sort = $request->query('sort', 'submitted_at');
            $dir = $request->query('dir', 'desc');
            if (is_string($sort) && is_string($dir)) {
                $query = $query->sortBy($sort, $dir);
            }
        } catch (UnknownInboxFieldException|UnsupportedInboxOperatorException|UnauthorizedFieldActionException|InvalidArgumentException $exception) {
            return $this->errorResponse(FormErrorCode::ValidationFailed, $exception->getMessage(), 422);
        }

        $builder = $query->toEloquent();
        if ($request->boolean('overdue')) {
            $builder->whereNotNull('stage_due_at')
                ->where('stage_due_at', '<', CarbonImmutable::now('UTC'))
                ->whereNull('closed_at');
        }

        $perPage = $request->integer('per_page', $defaultPerPage);
        $perPage = max(1, min($maxPerPage, $perPage));
        $page = max(1, $request->integer('page', 1));
        $paginator = $builder->paginate($perPage, self::LIST_COLUMNS, 'page', $page);

        $columns = array_map(
            static fn (array $col): array => [
                'path' => $col['path'],
                'label' => $col['label'] ?? ucwords(str_replace(['_', '.'], ' ', $col['path'])),
                'sortable' => true,
                'component' => 'text',
            ],
            $query->columns(),
        );

        $now = CarbonImmutable::now('UTC');
        $rows = [];
        foreach ($paginator->items() as $item) {
            $rows[] = self::summarizeSubmission($item, $workflow, $now);
        }

        $inboxLabel = $form !== null ? $this->resolveInboxLabel($form->getConfig(), $formKey) : $formKey;

        $payload = [
            'inbox' => [
                'form' => [
                    'key' => $formKey,
                    'label' => $inboxLabel,
                ],
                'columns' => $columns,
                'statuses' => $this->buildStatusCounts($formKey, $tenantId, $workflow),
                'filters' => $request->query(),
                'submissions' => [
                    'data' => $rows,
                    'meta' => [
                        'current_page' => $paginator->currentPage(),
                        'last_page' => $paginator->lastPage(),
                        'per_page' => $paginator->perPage(),
                        'total' => $paginator->total(),
                    ],
                ],
                'can' => [
                    'export' => $this->policy->export($user, $formKey),
                    'exportSensitive' => $this->policy->exportSensitive($user, $formKey),
                    'delete' => $this->policy->delete($user, new FormSubmission(['form_key' => $formKey])),
                ],
            ],
        ];

        if ($this->wantsJsonOnly($request) || ! class_exists(Inertia::class)) {
            return new JsonResponse($payload, 200, self::SECURITY_HEADERS);
        }

        $response = Inertia::render('FormBuilder/Inbox/Index', $payload)->toResponse($request);
        $response->headers->add(self::SECURITY_HEADERS);

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    public static function summarizeSubmission(
        FormSubmission $submission,
        ?SubmissionWorkflow $workflow,
        ?CarbonImmutable $now = null,
    ): array {
        $referenceNow = $now ?? CarbonImmutable::now('UTC');
        $stage = null;
        if ($submission->workflow_stage !== null && $submission->workflow_stage !== '') {
            $stageDef = $workflow?->findStage($submission->workflow_stage);
            $dueAt = $submission->stage_due_at;
            $stage = [
                'name' => $submission->workflow_stage,
                'label' => $stageDef !== null ? $stageDef->label : ucwords(str_replace('_', ' ', $submission->workflow_stage)),
                'dueAt' => $dueAt?->toIso8601String(),
                'overdue' => $dueAt !== null && $submission->closed_at === null && $dueAt->lt($referenceNow),
            ];
        }

        $submitter = null;
        if ($submission->submitter_id !== null && $submission->submitter_id !== '') {
            $submitter = [
                'label' => $submission->submitter_id,
                'type' => 'user',
            ];
        } elseif ($submission->guest_email_hash !== null && $submission->guest_email_hash !== '') {
            $submitter = [
                'label' => 'Guest',
                'type' => 'guest',
            ];
        }

        $indexData = $submission->getAttribute('index_data');

        return [
            'id' => $submission->id,
            'reference' => $submission->reference,
            'status' => $submission->status,
            'statusLabel' => $workflow?->stateLabel($submission->status) ?? ucwords(str_replace('_', ' ', $submission->status)),
            'processingStatus' => $submission->processing_status,
            'submittedAt' => $submission->submitted_at?->toIso8601String() ?? '',
            'submitter' => $submitter,
            'stage' => $stage,
            'columns' => is_array($indexData) ? $indexData : [],
        ];
    }

    /**
     * @return list<array{value: string, label: string, count: int}>
     */
    private function buildStatusCounts(string $formKey, ?string $tenantId, ?SubmissionWorkflow $workflow): array
    {
        $rawCounts = (new SubmissionQuery(formKey: $formKey, tenantId: $tenantId))
            ->toEloquent()
            ->reorder()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $counts = [];
        foreach ($rawCounts as $status => $aggregate) {
            if (is_string($status)) {
                $counts[$status] = is_int($aggregate) ? $aggregate : (is_numeric($aggregate) ? (int) $aggregate : 0);
            }
        }

        $result = [];
        if ($workflow !== null) {
            foreach ($workflow->statesMap() as $stateName => $state) {
                $result[] = [
                    'value' => $stateName,
                    'label' => $state->label,
                    'count' => $counts[$stateName] ?? 0,
                ];
            }

            return $result;
        }

        foreach ($counts as $status => $count) {
            $result[] = [
                'value' => $status,
                'label' => ucwords(str_replace('_', ' ', $status)),
                'count' => $count,
            ];
        }

        return $result;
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

    private function resolveInboxLabel(object $config, string $fallback): string
    {
        if (method_exists($config, 'getInboxLabel')) {
            $configuredLabel = $config->getInboxLabel();
            if (is_string($configuredLabel) && trim($configuredLabel) !== '') {
                return trim($configuredLabel);
            }
        }

        return $fallback;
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

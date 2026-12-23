<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Forms\AiAssistShowcaseForm;
use App\Forms\BrandingShowcaseForm;
use App\Forms\DevToolingShowcaseForm;
use App\Forms\EmbedContactForm;
use App\Forms\HeadlessContactForm;
use App\Forms\I18nShowcaseForm;
use App\Forms\TaskListClaimForm;
use App\Forms\WorkflowReviewForm;
use Carbon\CarbonImmutable;
use Eidos\Forms\Ai\Drivers\FakeAiDriver;
use Eidos\Forms\Analytics\AnalyticsManager;
use Eidos\Forms\Branding\BrandingResolver;
use Eidos\Forms\DevTools\Snapshot\SchemaSnapshotter;
use Eidos\Forms\Embed\EmbedPolicy;
use Eidos\Forms\Embed\OriginValidator;
use Eidos\Forms\Experiments\ExperimentDefinition;
use Eidos\Forms\Experiments\ExperimentsManager;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Http\Controllers\Inbox\InboxController;
use Eidos\Forms\Http\Controllers\PlaygroundController;
use Eidos\Forms\Models\FormFieldMetricDaily;
use Eidos\Forms\Models\FormFunnelMetricDaily;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Submissions\SubmissionQuery;
use Eidos\Forms\Support\DevToolsGate;
use Eidos\Forms\Support\Graph\DependencyGraph;
use Eidos\Forms\Workflows\SubmissionWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

final class DemoWave4FController
{
    public function taskList(Request $request): Response
    {
        $form = TaskListClaimForm::make();

        return Inertia::render('Demo/TaskList', [
            'form' => $form->toInertiaProps($request),
            'blankPrintUrl' => $this->signedBlankPrintUrl($form->id()),
        ]);
    }

    public function submitTaskList(Request $request): mixed
    {
        return TaskListClaimForm::make()->submit($request);
    }

    public function embed(Request $request): Response
    {
        $form = EmbedContactForm::make();
        $prefix = $this->routePrefix();
        $embedEnabled = config('form-builder.embed.enabled', false) === true;
        $embedEndpoint = "/{$prefix}/{$form->id()}/embed";
        $matchedOrigin = null;
        $embedUrl = null;

        if ($embedEnabled) {
            $policy = app(EmbedPolicy::class);
            $tenantId = FormBuilder::resolveTenantId($request);
            $candidateOrigin = OriginValidator::normalizeExactOrigin(
                $request->getSchemeAndHttpHost(),
                $policy->allowsHttpOrigins(),
            );

            if ($candidateOrigin !== null && $policy->allows($form, $candidateOrigin, $tenantId)) {
                $matchedOrigin = $candidateOrigin;
                $embedUrl = $embedEndpoint
                    .'?origin='.rawurlencode($candidateOrigin)
                    .'&instance=demo-instance-1';
            }
        }

        return Inertia::render('Demo/Embed', [
            'form' => $form->toInertiaProps($request),
            'formKey' => $form->id(),
            'embedFormKey' => $form->id(),
            'embedUrl' => $embedUrl,
            'parentOrigin' => $matchedOrigin,
            'embedHostUrl' => '/embed-host.html?form='.rawurlencode($form->id()),
            'embedEndpoint' => $embedEndpoint,
            'embedSessionEndpoint' => "/{$prefix}/{$form->id()}/embed/session",
            'embedEnabled' => $embedEnabled,
            'allowedOrigins' => EmbedContactForm::DEMO_ALLOWED_ORIGINS,
        ]);
    }

    public function submitEmbed(Request $request): mixed
    {
        return EmbedContactForm::make()->submit($request);
    }

    public function branding(Request $request): Response
    {
        $catalog = BrandingShowcaseForm::presetCatalog();
        $requested = $request->query('preset', BrandingShowcaseForm::DEFAULT_PRESET);
        $activePreset = is_string($requested) && array_key_exists($requested, $catalog)
            ? $requested
            : BrandingShowcaseForm::DEFAULT_PRESET;

        $form = BrandingShowcaseForm::make()->withPreset($activePreset);
        $brandingObject = BrandingShowcaseForm::buildBranding($activePreset);
        $resolvedBranding = app(BrandingResolver::class)->enforceAndSerialize($brandingObject, $form->id(), null);

        $presets = [];
        foreach ($catalog as $key => $meta) {
            $presets[] = [
                'key' => $key,
                'label' => $meta['label'],
                'description' => $meta['description'],
                'primary' => $meta['primary'],
            ];
        }

        return Inertia::render('Demo/Branding', [
            'form' => $form->toInertiaProps($request),
            'activePreset' => $activePreset,
            'presets' => $presets,
            'branding' => $resolvedBranding,
        ]);
    }

    public function submitBranding(Request $request): mixed
    {
        $requested = $request->query('preset', BrandingShowcaseForm::DEFAULT_PRESET);
        $preset = is_string($requested) ? $requested : BrandingShowcaseForm::DEFAULT_PRESET;

        return BrandingShowcaseForm::make()->withPreset($preset)->submit($request);
    }

    public function i18n(Request $request): Response
    {
        $requested = $request->query('locale', 'en');
        $activeLocale = is_string($requested) && in_array($requested, I18nShowcaseForm::AVAILABLE_LOCALES, true)
            ? $requested
            : 'en';

        $overlay = I18nShowcaseForm::overlayCatalog($activeLocale);
        $available = [];
        foreach (I18nShowcaseForm::AVAILABLE_LOCALES as $locale) {
            $entry = I18nShowcaseForm::overlayCatalog($locale);
            $available[] = [
                'code' => $entry['locale'],
                'label' => $entry['label'],
                'dir' => $entry['dir'],
            ];
        }

        $form = I18nShowcaseForm::make()->withLocale($activeLocale);
        $formProps = $form->toInertiaProps($request);
        if (isset($formProps['i18n']) && is_array($formProps['i18n'])) {
            $formProps['i18n']['locale'] = $activeLocale;
            $formProps['i18n']['dir'] = $overlay['dir'];
        }

        return Inertia::render('Demo/I18n', [
            'form' => $formProps,
            'activeLocale' => $activeLocale,
            'dir' => $overlay['dir'],
            'availableLocales' => $available,
            'rtlLocales' => I18nShowcaseForm::RTL_LOCALES,
            'overlay' => $overlay['strings'],
        ]);
    }

    public function submitI18n(Request $request): mixed
    {
        $requested = $request->query('locale', 'en');
        $locale = is_string($requested) ? $requested : 'en';

        return I18nShowcaseForm::make()->withLocale($locale)->submit($request);
    }

    public function headless(Request $request): Response
    {
        $form = HeadlessContactForm::make();
        $rawPrefix = config('form-builder.headless.prefix', 'api/_form-builder/v1');
        $apiPrefix = is_string($rawPrefix) && trim($rawPrefix) !== ''
            ? trim($rawPrefix, '/')
            : 'api/_form-builder/v1';

        $formKey = $form->id();
        $base = "/{$apiPrefix}/{$formKey}";
        $props = $form->toInertiaProps($request);

        return Inertia::render('Demo/Headless', [
            'form' => $props,
            'formKey' => $formKey,
            'headlessEnabled' => config('form-builder.headless.enabled', false) === true,
            'apiPrefix' => "/{$apiPrefix}",
            'endpoints' => [
                'schema' => "GET {$base}/schema",
                'validate' => "POST {$base}/validate",
                'submit' => "POST {$base}/submit",
                'options' => "POST {$base}/fields/{field}/options",
                'hydrate' => "POST {$base}/options/hydrate",
                'status' => "GET {$base}/submissions/{id}/status",
                'i18n' => "GET {$base}/i18n/{locale}",
            ],
            'curlExamples' => [
                'schema' => "curl -s http://127.0.0.1:8000{$base}/schema",
                'validate' => "curl -s -X POST http://127.0.0.1:8000{$base}/validate -H 'Content-Type: application/json' -d '{\"values\":{\"email\":\"robin@example.test\"}}'",
            ],
            'schemaPreview' => [
                'id' => $formKey,
                'fieldCount' => count($form->schema()),
                'botDetection' => 'honeypot',
                'guest' => true,
            ],
        ]);
    }

    public function submitHeadless(Request $request): mixed
    {
        return HeadlessContactForm::make()->submit($request);
    }

    public function analytics(Request $request): Response
    {
        $rawFormKey = $request->query('form', 'onboarding-wizard-form');
        $formKey = is_string($rawFormKey) && preg_match('/\A[a-z0-9_-]{1,120}\z/', $rawFormKey) === 1
            ? $rawFormKey
            : 'onboarding-wizard-form';

        $experimentKey = 'onboarding_v2';
        $tenantId = FormBuilder::resolveTenantId($request);
        $rawMinCohort = config('form-builder.analytics.min_cohort_size', 10);
        $minCohortSize = is_int($rawMinCohort) && $rawMinCohort >= 1 ? $rawMinCohort : 10;

        $seeded = false;
        $report = null;
        $experimentReport = null;

        try {
            $fieldTable = $this->tableName('form-builder.analytics.field_metrics_table', 'form_field_metrics_daily');
            $funnelTable = $this->tableName('form-builder.analytics.funnel_metrics_daily', 'form_funnel_metrics_daily');

            if (Schema::hasTable($fieldTable) && Schema::hasTable($funnelTable)) {
                $hasFieldRows = FormFieldMetricDaily::query()
                    ->forTenant($tenantId)
                    ->where('form_key', $formKey)
                    ->exists();
                $hasFunnelRows = FormFunnelMetricDaily::query()
                    ->forTenant($tenantId)
                    ->where('form_key', $formKey)
                    ->exists();

                if ($hasFieldRows || $hasFunnelRows) {
                    $seeded = true;
                    $to = CarbonImmutable::now('UTC')->startOfDay();
                    $from = $to->subDays(30);

                    $report = app(AnalyticsManager::class)
                        ->for($formKey)
                        ->between($from, $to)
                        ->tenant($tenantId)
                        ->toReport()
                        ->toArray();

                    $definition = new ExperimentDefinition(
                        key: $experimentKey,
                        feature: 'demo_onboarding_v2',
                        variants: ['control', 'v2'],
                        expectedSplit: ['control' => 0.5, 'v2' => 0.5],
                        primaryMetric: ExperimentDefinition::METRIC_COMPLETION,
                        minSamplePerVariant: 100,
                    );

                    $experimentReport = app(ExperimentsManager::class)
                        ->report($experimentKey)
                        ->for($formKey)
                        ->between($from, $to)
                        ->tenant($tenantId)
                        ->definition($definition)
                        ->build()
                        ->toArray();
                }
            }
        } catch (Throwable $exception) {
            Log::warning('Failed to load Wave 4F demo analytics report.', [
                'form_key' => $formKey,
                'exception' => $exception::class,
            ]);
        }

        if ($report === null) {
            $report = $this->fallbackAnalyticsReport($formKey);
        }

        if ($experimentReport === null) {
            $experimentReport = $this->fallbackExperimentReport($formKey, $experimentKey);
        }

        return Inertia::render('Demo/Analytics', [
            'formKey' => $formKey,
            'experimentKey' => $experimentKey,
            'analyticsEnabled' => config('form-builder.analytics.enabled', false) === true,
            'experimentsEnabled' => config('form-builder.experiments.enabled', false) === true,
            'seeded' => $seeded,
            'minCohortSize' => $minCohortSize,
            'report' => $report,
            'experimentReport' => $experimentReport,
            'seedCommand' => 'php demo/artisan demo:analytics-seed',
            'pulseSeedCommand' => 'php demo/artisan demo:pulse-seed',
        ]);
    }

    public function devTooling(Request $request): Response
    {
        $form = DevToolingShowcaseForm::make();
        $snapshot = null;
        $graph = ['nodes' => [], 'edges' => [], 'cycles' => []];

        try {
            $snapshotObj = app(SchemaSnapshotter::class)->snapshotObject($form);
            $graph = DependencyGraph::fromSnapshot($snapshotObj)->toArray();
            $snapshot = [
                'formKey' => $snapshotObj->formKey,
                'version' => $snapshotObj->version,
                'schemaHash' => $snapshotObj->schemaHash,
                'variant' => $snapshotObj->variant,
            ];
        } catch (Throwable $exception) {
            Log::warning('Failed to build Wave 4F demo dependency graph.', [
                'form_key' => $form->id(),
                'exception' => $exception::class,
            ]);
        }

        $personas = [
            ['key' => 'guest', 'label' => 'Guest Visitor', 'canSeeInternalNotes' => false],
            ['key' => 'reviewer', 'label' => 'Authenticated Reviewer', 'canSeeInternalNotes' => true],
            ['key' => 'admin', 'label' => 'Workspace Admin', 'canSeeInternalNotes' => true],
        ];
        $allowedPersonas = ['guest', 'reviewer', 'admin'];
        $rawPersona = $request->query('persona', 'guest');
        $activePersona = is_string($rawPersona) && in_array($rawPersona, $allowedPersonas, true)
            ? $rawPersona
            : 'guest';

        $playground = null;
        if (DevToolsGate::isPlaygroundEnabled(app())) {
            try {
                $jsonRequest = $request->duplicate();
                $jsonRequest->query->set('format', 'json');
                $jsonRequest->headers->remove('X-Inertia');
                $jsonRequest->headers->set('Accept', 'application/json');

                $response = app(PlaygroundController::class)($jsonRequest);
                if ($response instanceof JsonResponse) {
                    $decoded = $response->getData(false);
                    if (is_object($decoded)) {
                        $playground = get_object_vars($decoded);
                    }
                }
            } catch (Throwable $exception) {
                Log::warning('Failed to build Wave 4F demo playground payload.', [
                    'form_key' => $form->id(),
                    'exception' => $exception::class,
                ]);
            }
        }

        return Inertia::render('Demo/DevTooling', [
            'form' => $form->toInertiaProps($request),
            'playground' => $playground,
            'snapshot' => $snapshot,
            'graph' => $graph,
            'personas' => $personas,
            'activePersona' => $activePersona,
            'previewResult' => [
                'persona' => $activePersona,
                'visibleFields' => $activePersona === 'guest'
                    ? ['account_type', 'company_name', 'quantity', 'unit_price', 'subtotal', 'discount_code']
                    : ['account_type', 'company_name', 'quantity', 'unit_price', 'subtotal', 'discount_code', 'internal_notes'],
                'hiddenFields' => $activePersona === 'guest' ? ['internal_notes'] : [],
            ],
            'devEnabled' => config('form-builder.dev_tooling.preview_as.enabled', false) === true,
        ]);
    }

    public function submitDevTooling(Request $request): mixed
    {
        return DevToolingShowcaseForm::make()->submit($request);
    }

    public function aiAssist(Request $request): Response
    {
        $form = AiAssistShowcaseForm::make();
        // Run FakeAiDriver strictly locally with zero container mutation and zero external network calls.
        $driver = new FakeAiDriver(AiAssistShowcaseForm::fakeResponses());
        $classifyResult = $driver->classify([
            'field' => 'category',
            'sources' => ['ticket_subject', 'ticket_body'],
        ]);
        $extractResult = $driver->extract([
            'field' => 'intake_document',
            'targets' => ['ticket_subject', 'ticket_body'],
        ]);

        $rawPiiDefault = config('form-builder.ai.pii_policy.default', 'block');
        $piiPolicyDefault = is_string($rawPiiDefault) && $rawPiiDefault !== '' ? $rawPiiDefault : 'block';

        return Inertia::render('Demo/AiAssist', [
            'form' => $form->toInertiaProps($request),
            'aiEnabled' => config('form-builder.ai.enabled', false) === true,
            'driver' => 'fake',
            'piiPolicyDefault' => $piiPolicyDefault,
            'blockedFields' => ['national_id'],
            'suggestedCategories' => $classifyResult['suggestions'] ?? [],
            'extractedPreview' => $extractResult['values'] ?? [],
            'consentRequired' => true,
            'disclosure' => 'This demo uses FakeAiDriver exclusively — zero external network calls are made.',
        ]);
    }

    public function submitAiAssist(Request $request): mixed
    {
        return AiAssistShowcaseForm::make()->submit($request);
    }

    public function inbox(Request $request): Response
    {
        $workflow = SubmissionWorkflow::default();
        $states = [];
        foreach ($workflow->statesMap() as $state) {
            $states[] = [
                'name' => $state->name,
                'label' => $state->label,
                'isInitial' => $state->isInitial,
                'isTerminal' => $state->isTerminal,
            ];
        }

        $transitions = [];
        foreach ($workflow->transitions() as $transition) {
            $transitions[] = [
                'name' => $transition->name,
                'label' => $transition->label,
                'from' => $transition->from,
                'to' => $transition->to,
                'by' => $transition->by->value,
                'requiresComment' => $transition->requiresComment,
                'variant' => $transition->variant,
            ];
        }

        $form = WorkflowReviewForm::make();
        $formKey = $form->id();
        $formConfig = $form->getConfig();
        $inboxLabel = method_exists($formConfig, 'getInboxLabel') && is_string($formConfig->getInboxLabel()) && trim($formConfig->getInboxLabel()) !== ''
            ? trim($formConfig->getInboxLabel())
            : 'Workflow Reviews';
        $tenantId = FormBuilder::resolveTenantId($request);

        $inboxColumns = array_map(
            static fn (array $col): array => [
                'path' => $col['path'],
                'label' => $col['label'] ?? ucwords(str_replace(['_', '.'], ' ', $col['path'])),
                'sortable' => false,
                'component' => 'text',
            ],
            (new SubmissionQuery(formKey: $formKey, form: $form, tenantId: $tenantId))->columns(),
        );

        $rawStatus = $request->query('status');
        $selectedStatuses = [];
        if (is_string($rawStatus)) {
            $candidate = trim($rawStatus);
            if ($candidate !== '' && strlen($candidate) <= 64) {
                $selectedStatuses[] = $candidate;
            }
        } elseif (is_array($rawStatus)) {
            foreach ($rawStatus as $entry) {
                if (is_string($entry)) {
                    $candidate = trim($entry);
                    if ($candidate !== '' && strlen($candidate) <= 64 && ! in_array($candidate, $selectedStatuses, true)) {
                        $selectedStatuses[] = $candidate;
                    }
                }
            }
        }

        $rawSearch = $request->query('q');
        $searchTerm = is_string($rawSearch) && trim($rawSearch) !== '' ? substr(trim($rawSearch), 0, 200) : null;

        $rawFrom = $request->query('from');
        $fromValue = is_string($rawFrom) && trim($rawFrom) !== '' ? trim($rawFrom) : null;
        $fromDate = null;
        if ($fromValue !== null) {
            try {
                $fromDate = CarbonImmutable::parse($fromValue)->startOfDay();
            } catch (Throwable) {
                $fromValue = null;
            }
        }

        $rawTo = $request->query('to');
        $toValue = is_string($rawTo) && trim($rawTo) !== '' ? trim($rawTo) : null;
        $toDate = null;
        if ($toValue !== null) {
            try {
                $toDate = CarbonImmutable::parse($toValue)->endOfDay();
            } catch (Throwable) {
                $toValue = null;
            }
        }

        $overdue = $request->boolean('overdue');

        $allowedSorts = ['submitted_at', 'reference', 'status', 'stage_due_at'];
        $rawSort = $request->query('sort', 'submitted_at');
        $sort = is_string($rawSort) && in_array($rawSort, $allowedSorts, true) ? $rawSort : 'submitted_at';

        $dir = $request->query('dir') === 'asc' ? 'asc' : 'desc';
        $perPage = max(1, min(100, $request->integer('per_page', 25)));
        $page = max(1, $request->integer('page', 1));

        $inboxFilters = [];
        if ($selectedStatuses !== []) {
            $inboxFilters['status'] = $selectedStatuses;
        }
        if ($searchTerm !== null) {
            $inboxFilters['q'] = $searchTerm;
        }
        if ($fromValue !== null) {
            $inboxFilters['from'] = $fromValue;
        }
        if ($toValue !== null) {
            $inboxFilters['to'] = $toValue;
        }
        if ($overdue) {
            $inboxFilters['overdue'] = true;
        }
        if ($sort !== 'submitted_at') {
            $inboxFilters['sort'] = $sort;
        }
        if ($dir !== 'desc') {
            $inboxFilters['dir'] = $dir;
        }
        if ($page > 1) {
            $inboxFilters['page'] = $page;
        }

        $statusCounts = [];
        $inboxRows = [];
        $submissions = [];
        $seeded = false;
        $paginationMeta = [
            'current_page' => $page,
            'last_page' => 1,
            'per_page' => $perPage,
            'total' => 0,
        ];

        try {
            $table = $this->tableName('form-builder.submissions.table', 'form_submissions');
            if (Schema::hasTable($table)) {
                $baseQuery = FormSubmission::query()
                    ->forTenant($tenantId)
                    ->where('form_key', $formKey);

                $rawCounts = (clone $baseQuery)
                    ->selectRaw('status, COUNT(*) as aggregate')
                    ->groupBy('status')
                    ->pluck('aggregate', 'status');

                foreach ($rawCounts as $statusName => $aggregate) {
                    if (is_string($statusName)) {
                        $statusCounts[$statusName] = is_int($aggregate)
                            ? $aggregate
                            : (is_numeric($aggregate) ? (int) $aggregate : 0);
                    }
                }

                $seeded = array_sum($statusCounts) > 0;
                $filteredQuery = clone $baseQuery;

                if ($selectedStatuses !== []) {
                    $filteredQuery->whereIn('status', $selectedStatuses);
                }
                if ($searchTerm !== null) {
                    $pattern = '%'.addcslashes($searchTerm, '\\%_').'%';
                    $filteredQuery->where(static function (Builder $builder) use ($pattern): void {
                        $builder->whereRaw('reference LIKE ? ESCAPE ?', [$pattern, '\\'])
                            ->orWhereRaw('search_text LIKE ? ESCAPE ?', [$pattern, '\\']);
                    });
                }
                if ($fromDate !== null) {
                    $filteredQuery->where('submitted_at', '>=', $fromDate);
                }
                if ($toDate !== null) {
                    $filteredQuery->where('submitted_at', '<=', $toDate);
                }
                if ($overdue) {
                    $filteredQuery->whereNotNull('stage_due_at')
                        ->where('stage_due_at', '<', CarbonImmutable::now('UTC'))
                        ->whereNull('closed_at');
                }

                $paginator = $filteredQuery
                    ->orderBy($sort, $dir)
                    ->paginate(
                        $perPage,
                        [
                            'id',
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
                            'edit_count',
                            'lock_version',
                        ],
                        'page',
                        $page,
                    );

                $now = CarbonImmutable::now('UTC');
                foreach ($paginator->items() as $row) {
                    $inboxRows[] = InboxController::summarizeSubmission($row, $workflow, $now);
                    $submissions[] = [
                        'id' => $row->id,
                        'reference' => $row->reference,
                        'formKey' => $row->form_key,
                        'status' => $row->status,
                        'processingStatus' => $row->processing_status,
                        'workflowStage' => $row->workflow_stage,
                        'submittedAt' => $row->submitted_at?->toIso8601String(),
                        'editCount' => $row->edit_count,
                        'lockVersion' => $row->lock_version,
                    ];
                }

                $paginationMeta = [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ];
            }
        } catch (Throwable $exception) {
            Log::warning('Failed to load Wave 4F demo inbox submissions.', [
                'form_key' => $formKey,
                'exception' => $exception::class,
            ]);
        }

        $inboxStatuses = [];
        foreach ($workflow->statesMap() as $stateName => $state) {
            $inboxStatuses[] = [
                'value' => $stateName,
                'label' => $state->label,
                'count' => $statusCounts[$stateName] ?? 0,
            ];
        }

        $rawAdminPrefix = config('form-builder.admin.prefix', 'form-builder/admin');
        $adminPrefix = is_string($rawAdminPrefix) && trim($rawAdminPrefix) !== ''
            ? trim($rawAdminPrefix, '/')
            : 'form-builder/admin';

        return Inertia::render('Demo/Inbox', [
            'inbox' => [
                'form' => [
                    'key' => $formKey,
                    'label' => $inboxLabel,
                ],
                'columns' => $inboxColumns,
                'statuses' => $inboxStatuses,
                'filters' => $inboxFilters === [] ? (object) [] : $inboxFilters,
                'submissions' => [
                    'data' => $inboxRows,
                    'meta' => $paginationMeta,
                ],
                'can' => [
                    'export' => false,
                    'exportSensitive' => false,
                    'delete' => false,
                ],
            ],
            'reloadUrl' => '/demo/inbox',
            'formKey' => $formKey,
            'adminEnabled' => config('form-builder.admin.enabled', false) === true,
            'adminInboxUrl' => "/{$adminPrefix}/inbox/{$formKey}",
            'blankPrintUrl' => $this->signedBlankPrintUrl($formKey),
            'seeded' => $seeded,
            'submissions' => $submissions,
            'statuses' => $states,
            'workflow' => [
                'name' => $workflow->name(),
                'initialState' => $workflow->initialState(),
                'states' => $states,
                'transitions' => $transitions,
            ],
            'conflictDemo' => WorkflowReviewForm::conflictDemoState(),
        ]);
    }

    private function signedBlankPrintUrl(string $formKey): ?string
    {
        if (! Route::has('form-builder.print.blank')) {
            return null;
        }

        try {
            return URL::temporarySignedRoute(
                'form-builder.print.blank',
                now()->addMinutes(30),
                ['formKey' => $formKey],
            );
        } catch (Throwable) {
            return null;
        }
    }

    private function routePrefix(): string
    {
        $prefix = config('form-builder.route_prefix', '_form-builder');

        return is_string($prefix) && trim($prefix) !== '' ? trim($prefix, '/') : '_form-builder';
    }

    private function tableName(string $configKey, string $default): string
    {
        $table = config($configKey, $default);

        return is_string($table) && trim($table) !== '' ? trim($table) : $default;
    }

    /**
     * Deterministic offline preview report matching FormAnalyticsReport::toArray().
     *
     * @return array<string, mixed>
     */
    private function fallbackAnalyticsReport(string $formKey): array
    {
        $to = CarbonImmutable::now('UTC')->startOfDay();
        $from = $to->subDays(13);

        return [
            'formKey' => $formKey,
            'version' => 1,
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'summary' => [
                'views' => 612,
                'starts' => 514,
                'submissions' => 380,
                'completionRate' => 0.621,
                'medianCompletionMs' => 24500.0,
            ],
            'fields' => [
                [
                    'path' => 'full_name',
                    'label' => 'Full Name',
                    'sessions' => 420,
                    'medianDwellMs' => 2100.0,
                    'p90DwellMs' => 5200.0,
                    'errorRate' => 0.08,
                    'correctionRate' => 0.88,
                    'changeRate' => 1.08,
                    'blankOnSubmitRate' => 0.0,
                    'abandonedHere' => 13,
                    'topRules' => [
                        ['rule' => 'min', 'count' => 34],
                    ],
                    'suppressed' => false,
                ],
                [
                    'path' => 'email',
                    'label' => 'Email',
                    'sessions' => 408,
                    'medianDwellMs' => 3400.0,
                    'p90DwellMs' => 7800.0,
                    'errorRate' => 0.19,
                    'correctionRate' => 0.82,
                    'changeRate' => 1.21,
                    'blankOnSubmitRate' => 0.0,
                    'abandonedHere' => 37,
                    'topRules' => [
                        ['rule' => 'email', 'count' => 78],
                    ],
                    'suppressed' => false,
                ],
                [
                    'path' => 'rare_coupon_code',
                    'label' => 'Rare Coupon Code',
                    'sessions' => null,
                    'medianDwellMs' => null,
                    'p90DwellMs' => null,
                    'errorRate' => null,
                    'correctionRate' => null,
                    'changeRate' => null,
                    'blankOnSubmitRate' => null,
                    'abandonedHere' => null,
                    'topRules' => [],
                    'suppressed' => true,
                ],
            ],
            'funnel' => [
                ['step' => 'account', 'label' => 'Account', 'entered' => 514, 'completed' => 473, 'dropped' => 41, 'dropRate' => 0.08, 'medianMs' => 5400.0, 'suppressed' => false],
                ['step' => 'company', 'label' => 'Company', 'entered' => 473, 'completed' => 401, 'dropped' => 72, 'dropRate' => 0.152, 'medianMs' => 9200.0, 'suppressed' => false],
                ['step' => 'preferences', 'label' => 'Preferences', 'entered' => 401, 'completed' => 388, 'dropped' => 13, 'dropRate' => 0.032, 'medianMs' => 4100.0, 'suppressed' => false],
                ['step' => 'review', 'label' => 'Review', 'entered' => 388, 'completed' => 380, 'dropped' => 8, 'dropRate' => 0.021, 'medianMs' => 5800.0, 'suppressed' => false],
            ],
        ];
    }

    /**
     * Deterministic offline preview report matching ExperimentReport::toArray().
     *
     * @return array<string, mixed>
     */
    private function fallbackExperimentReport(string $formKey, string $experimentKey): array
    {
        return [
            'key' => $experimentKey,
            'formKey' => $formKey,
            'variants' => [
                [
                    'variant' => 'control',
                    'views' => 532,
                    'starts' => 436,
                    'submissions' => 298,
                    'completionRate' => 0.56,
                    'ci95' => [0.517, 0.603],
                    'medianCompletionMs' => 27400.0,
                ],
                [
                    'variant' => 'v2',
                    'views' => 528,
                    'starts' => 454,
                    'submissions' => 354,
                    'completionRate' => 0.67,
                    'ci95' => [0.629, 0.711],
                    'medianCompletionMs' => 21800.0,
                ],
            ],
            'comparisons' => [
                [
                    'metric' => 'completion',
                    'control' => 'control',
                    'treatment' => 'v2',
                    'diff' => 0.11,
                    'ci95' => [0.052, 0.168],
                    'pValue' => 0.0002,
                    'significant' => true,
                    'warnings' => [],
                    'adjustedAlpha' => 0.05,
                    'label' => 'v2 vs control completion rate',
                ],
            ],
            'funnelByVariant' => [
                'control' => [],
                'v2' => [],
            ],
            'srm' => [
                'chiSquare' => 0.015,
                'df' => 1,
                'pValue' => 0.902,
                'mismatch' => false,
            ],
            'warnings' => ['Preview data shown — run demo:analytics-seed to load persisted SQLite metrics.'],
        ];
    }
}

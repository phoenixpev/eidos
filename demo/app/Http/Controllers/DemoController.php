<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Forms\ConditionsAndRemoteForm;
use App\Forms\CustomExtensibilityForm;
use App\Forms\DraftsAndAutosaveForm;
use App\Forms\FreeformProjectForm;
use App\Forms\GuestIntakeForm;
use App\Forms\KitchenSinkForm;
use App\Forms\LocalStorageDraftsForm;
use App\Forms\ModalProjectForm;
use App\Forms\OnboardingWizardForm;
use App\Forms\PluginShowcaseForm;
use App\Forms\RepeatersForm;
use App\Forms\SecondaryValidationForm;
use App\Forms\ValidationModesForm;
use App\Forms\ViewAndFreeformForm;
use App\Forms\WorkflowReviewForm;
use App\Models\DemoProject;
use Eidos\Forms\Drivers\Telemetry\DatabaseTelemetryDriver;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Facades\FormBuilder;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

final class DemoController
{
    private const ALLOWED_VALIDATION_MODES = [
        'on_submit',
        'per_field',
        'on_blur',
        'blur_then_live',
    ];

    public function home(): Response
    {
        return Inertia::render('Home', [
            'routes' => [
                [
                    'title' => 'Kitchen Sink',
                    'href' => '/demo/kitchen-sink',
                    'description' => 'All 26 Tier 1 field and display elements with theme, density, and dark mode controls.',
                ],
                [
                    'title' => 'Conditions & Remote Data',
                    'href' => '/demo/conditions-and-remote',
                    'description' => 'Cascading Country → Region → City lookups, fetchWhen gating, overrideWhen, and pinned MultiSelect.',
                ],
                [
                    'title' => 'Multi-Step Wizard',
                    'href' => '/demo/wizard',
                    'description' => '4-step wizard with per_step Precognition, conditional step skipping, optional step, and confirm dialog.',
                ],
                [
                    'title' => 'Validation Modes & Isolation',
                    'href' => '/demo/validation-modes',
                    'description' => 'Switch between on_submit, per_field, on_blur, and blur_then_live alongside a second form proving errorBag isolation.',
                ],
                [
                    'title' => 'Modals & Slide-Overs',
                    'href' => '/demo/modals',
                    'description' => 'Preloaded and lazy-loaded dialogs with dirty guards and CloseAndRefreshParent partial reloads.',
                ],
                [
                    'title' => 'Drafts & Autosave',
                    'href' => '/demo/drafts-and-autosave',
                    'description' => 'Database and local_storage autosave variants proving PasswordInput exclusion and encrypted recovery notes.',
                ],
                [
                    'title' => 'Repeaters & TableRepeaters',
                    'href' => '/demo/repeaters',
                    'description' => 'Cloneable, reorderable repeaters using $. and ../ relative conditions plus a composite 100% allocation rule.',
                ],
                [
                    'title' => 'View & Freeform Modes',
                    'href' => '/demo/view-and-freeform',
                    'description' => 'Read-only hydrated project view paired with a slot-based Freeform editor backed by SQLite.',
                ],
                [
                    'title' => 'Workflows, Reviews & Guest Intake',
                    'href' => '/demo/workflows',
                    'description' => 'Comparison diffs, review comments with approval locks, draft handoff, consent snapshots, and signed guest links.',
                ],
                [
                    'title' => 'Extensibility & Telemetry',
                    'href' => '/demo/extensibility',
                    'description' => 'Custom plugin StarRatingField, feature flags, database telemetry summary, honeypot protection, and PDF export.',
                ],
                [
                    'title' => 'Tier 2 Plugin Fields',
                    'href' => '/demo/plugins',
                    'description' => 'All 10 Tier 2 plugin fields plus ImageUpload with 16:9 interactive cropping.',
                ],
            ],
        ]);
    }

    public function kitchenSink(Request $request): Response
    {
        return Inertia::render('KitchenSink', [
            'form' => KitchenSinkForm::make()->toInertiaProps($request),
        ]);
    }

    public function submitKitchenSink(Request $request): mixed
    {
        return KitchenSinkForm::make()->submit($request);
    }

    public function conditionsAndRemote(Request $request): Response
    {
        return Inertia::render('ConditionsAndRemote', [
            'form' => ConditionsAndRemoteForm::make()->toInertiaProps($request),
        ]);
    }

    public function submitConditionsAndRemote(Request $request): mixed
    {
        return ConditionsAndRemoteForm::make()->submit($request);
    }

    public function wizard(Request $request): Response
    {
        return Inertia::render('Wizard', [
            'form' => OnboardingWizardForm::make()->toInertiaProps($request),
        ]);
    }

    public function submitWizard(Request $request): mixed
    {
        return OnboardingWizardForm::make()->submit($request);
    }

    public function validationModes(Request $request): Response
    {
        $requested = $request->query('mode', 'on_blur');
        $activeMode = is_string($requested) && in_array($requested, self::ALLOWED_VALIDATION_MODES, true)
            ? $requested
            : 'on_blur';

        $modeEnum = ValidationMode::from($activeMode);

        return Inertia::render('ValidationModes', [
            'activeMode' => $activeMode,
            'primaryForm' => ValidationModesForm::make()->withMode($modeEnum)->toInertiaProps($request),
            'secondaryForm' => SecondaryValidationForm::make()->toInertiaProps($request),
        ]);
    }

    public function submitValidationModes(Request $request): mixed
    {
        return ValidationModesForm::make()->submit($request);
    }

    public function submitSecondaryValidation(Request $request): mixed
    {
        return SecondaryValidationForm::make()->submit($request);
    }

    public function modals(Request $request): Response
    {
        $refreshCounter = (int) $request->session()->get('demo.modals.refresh_counter', 0);
        $lastUpdatedAt = $request->session()->get('demo.modals.last_updated_at');

        return Inertia::render('Modals', [
            'preloadedForm' => ModalProjectForm::make()->toInertiaProps($request),
            'lazyFormKey' => ModalProjectForm::make()->id(),
            'lazySchemaToken' => FormBuilder::schemaToken(ModalProjectForm::class, null, $request),
            'refreshCounter' => $refreshCounter,
            'lastUpdatedAt' => is_string($lastUpdatedAt) ? $lastUpdatedAt : now()->toIso8601String(),
        ]);
    }

    public function submitModals(Request $request): mixed
    {
        return ModalProjectForm::make()->submit($request);
    }

    public function draftsAndAutosave(Request $request): Response
    {
        return Inertia::render('DraftsAndAutosave', [
            'databaseForm' => DraftsAndAutosaveForm::make()->toInertiaProps($request),
            'localStorageForm' => LocalStorageDraftsForm::make()->toInertiaProps($request),
        ]);
    }

    public function submitDraftsAndAutosave(Request $request): mixed
    {
        $databaseForm = DraftsAndAutosaveForm::make();
        $localForm = LocalStorageDraftsForm::make();

        $targetFormId = $this->resolveSubmittedFormId($request);
        $form = $targetFormId === $localForm->id() ? $localForm : $databaseForm;

        return $form->submit($request);
    }

    private function resolveSubmittedFormId(Request $request): ?string
    {
        $token = $request->header('X-Form-Context-Token');
        if (! is_string($token) || trim($token) === '') {
            if (in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
                $token = $request->query('contextToken');
                if (! is_string($token) || trim($token) === '') {
                    $token = $request->query('_contextToken', '');
                }
            } else {
                $token = $request->isJson() ? $request->json('contextToken') : $request->post('contextToken');
                if (! is_string($token) || trim($token) === '') {
                    $token = $request->isJson() ? $request->json('_contextToken') : $request->post('_contextToken');
                }
            }
        }

        if (is_string($token) && trim($token) !== '') {
            try {
                $decoded = json_decode(Crypt::decryptString(trim($token)), true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded) && isset($decoded['formId']) && is_string($decoded['formId'])) {
                    return $decoded['formId'];
                }
            } catch (DecryptException|\JsonException) {
                // Fall through to form_id / errorBag hints; submit() performs authoritative verification.
            }
        }

        $formId = $request->input('form_id');
        if (is_string($formId) && $formId !== '') {
            return $formId;
        }

        $errorBag = $request->header('X-Inertia-Error-Bag');
        if (is_string($errorBag) && $errorBag !== '') {
            return $errorBag;
        }

        return null;
    }

    public function repeaters(Request $request): Response
    {
        return Inertia::render('Repeaters', [
            'form' => RepeatersForm::make()->toInertiaProps($request),
        ]);
    }

    public function submitRepeaters(Request $request): mixed
    {
        return RepeatersForm::make()->submit($request);
    }

    public function viewAndFreeform(Request $request): Response
    {
        $project = $this->findSampleProject();

        $viewForm = ViewAndFreeformForm::make();
        $freeformForm = FreeformProjectForm::make();

        if ($project !== null) {
            $viewForm->forRecord($project);
            $freeformForm->forRecord($project);
        }

        return Inertia::render('ViewAndFreeform', [
            'viewForm' => $viewForm->toInertiaProps($request),
            'freeformForm' => $freeformForm->toInertiaProps($request),
        ]);
    }

    public function submitViewAndFreeform(Request $request): mixed
    {
        $project = $this->findSampleProject();
        $form = FreeformProjectForm::make();

        if ($project !== null) {
            $form->forRecord($project);
        }

        return $form->submit($request);
    }

    public function workflows(Request $request): Response
    {
        $project = $this->findSampleProject();

        $reviewForm = WorkflowReviewForm::make();
        if ($project !== null) {
            $reviewForm->forRecord($project);
        }

        $originalValues = [
            'project_name' => 'Q1 Platform Modernization',
            'department' => 'Platform Engineering',
            'budget_amount' => 95000,
            'priority' => 'medium',
            'scope_summary' => 'Roll out workflow collaboration and consent snapshots to internal pilot forms.',
            'consent_terms' => true,
        ];

        $proposedValues = [
            'project_name' => 'Q1 Platform Modernization',
            'department' => 'Platform Engineering',
            'budget_amount' => 120000,
            'priority' => 'high',
            'scope_summary' => 'Roll out Phase 3 workflow collaboration, review locks, and consent snapshots across all internal intake forms.',
            'consent_terms' => true,
        ];

        $comparisonForm = WorkflowReviewForm::make()
            ->withMode(FormMode::Comparison)
            ->compare($originalValues, $proposedValues);

        $guestExpiresAt = now()->toImmutable()->addHours(2);
        $guestUrl = FormBuilder::signedGuestUrl(
            formClass: GuestIntakeForm::class,
            expires: $guestExpiresAt,
            context: ['source' => 'demo-workflows'],
            singleUse: true,
        );

        $sampleReviewComments = [
            'budget_amount' => [
                [
                    'id' => 'sample-comment-budget-1',
                    'fieldPath' => 'budget_amount',
                    'authorName' => 'Finance Reviewer',
                    'status' => 'changes_requested',
                    'body' => 'Please break down the $25,000 delta before final approval.',
                    'createdAt' => '2026-12-20T09:15:00+00:00',
                    'resolvedAt' => null,
                ],
            ],
            'department' => [
                [
                    'id' => 'sample-comment-dept-1',
                    'fieldPath' => 'department',
                    'authorName' => 'Operations Lead',
                    'status' => 'approved',
                    'body' => 'Owning department confirmed and locked while budget revisions are pending.',
                    'createdAt' => '2026-12-20T09:30:00+00:00',
                    'resolvedAt' => null,
                ],
            ],
        ];

        $sampleReviewLocks = [
            'lockedFields' => ['department'],
            'flaggedFields' => ['budget_amount'],
        ];

        return Inertia::render('Demo/Workflows', [
            'reviewForm' => $reviewForm->toInertiaProps($request),
            'comparisonForm' => $comparisonForm->toInertiaProps($request),
            'guestForm' => GuestIntakeForm::make()->toInertiaProps($request),
            'guestUrl' => $guestUrl,
            'guestExpiresAt' => $guestExpiresAt->toIso8601String(),
            'guestSingleUse' => true,
            'sampleReviewComments' => $sampleReviewComments,
            'sampleReviewLocks' => $sampleReviewLocks,
        ]);
    }

    public function submitWorkflows(Request $request): mixed
    {
        $project = $this->findSampleProject();
        $form = WorkflowReviewForm::make();

        if ($project !== null) {
            $form->forRecord($project);
        }

        return $form->submit($request);
    }

    public function submitGuestIntake(Request $request): mixed
    {
        return GuestIntakeForm::make()->submit($request);
    }

    public function extensibility(Request $request): Response
    {
        $configuredFlags = config('form-builder.features.flags', []);
        $betaNotesEnabled = is_array($configuredFlags) && ($configuredFlags['beta_notes'] ?? false) === true;
        if ($request->query->has('beta_notes')) {
            $betaNotesEnabled = $request->boolean('beta_notes');
        }

        $featureFlags = [
            'beta_notes' => $betaNotesEnabled,
        ];

        $previousBetaNotes = config('form-builder.features.flags.beta_notes');
        config(['form-builder.features.flags.beta_notes' => $betaNotesEnabled]);

        try {
            $form = CustomExtensibilityForm::make();
            $formProps = $form->toInertiaProps($request);
        } finally {
            config(['form-builder.features.flags.beta_notes' => $previousBetaNotes]);
        }

        $tenantId = FormBuilder::resolveTenantId($request);

        return Inertia::render('Demo/Extensibility', [
            'form' => $formProps,
            'featureFlags' => $featureFlags,
            'telemetrySummary' => $this->queryTelemetrySummary(
                $form->id(),
                $tenantId !== null ? (string) $tenantId : null,
            ),
        ]);
    }

    public function submitExtensibility(Request $request): mixed
    {
        return CustomExtensibilityForm::make()->submit($request);
    }

    public function plugins(Request $request): Response
    {
        return Inertia::render('Demo/Plugins', [
            'form' => PluginShowcaseForm::make()->toInertiaProps($request),
        ]);
    }

    public function submitPlugins(Request $request): mixed
    {
        return PluginShowcaseForm::make()->submit($request);
    }

    /**
     * @return array{
     *     counts: array<string, int>,
     *     avgDurationMs: float|null,
     *     stepDropOffs: array<string, int>,
     *     topValidationFailures: list<array{fieldPath: string, ruleName: string, count: int}>,
     * }
     */
    private function queryTelemetrySummary(string $formKey, ?string $tenantId): array
    {
        $empty = [
            'counts' => [],
            'avgDurationMs' => null,
            'stepDropOffs' => [],
            'topValidationFailures' => [],
        ];

        $table = config('form-builder.telemetry.table', 'form_telemetry');
        $tableName = is_string($table) && $table !== '' ? $table : 'form_telemetry';

        if (! Schema::hasTable($tableName)) {
            return $empty;
        }

        $driver = FormBuilder::telemetryManager()->driver('database');
        if (! $driver instanceof DatabaseTelemetryDriver) {
            return $empty;
        }

        return $driver->summarize($formKey, $tenantId);
    }

    private function findSampleProject(): ?DemoProject
    {
        return DemoProject::query()
            ->with(['country', 'region', 'city', 'lineItems', 'tags'])
            ->orderBy('id')
            ->first();
    }
}

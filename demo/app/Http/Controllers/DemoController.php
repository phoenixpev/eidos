<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Forms\ConditionsAndRemoteForm;
use App\Forms\DraftsAndAutosaveForm;
use App\Forms\FreeformProjectForm;
use App\Forms\KitchenSinkForm;
use App\Forms\LocalStorageDraftsForm;
use App\Forms\ModalProjectForm;
use App\Forms\OnboardingWizardForm;
use App\Forms\RepeatersForm;
use App\Forms\SecondaryValidationForm;
use App\Forms\ValidationModesForm;
use App\Forms\ViewAndFreeformForm;
use App\Models\DemoProject;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Facades\FormBuilder;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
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

    private function findSampleProject(): ?DemoProject
    {
        return DemoProject::query()
            ->with(['country', 'region', 'city', 'lineItems', 'tags'])
            ->orderBy('id')
            ->first();
    }
}

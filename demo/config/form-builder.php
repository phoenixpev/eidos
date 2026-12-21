<?php

declare(strict_types=1);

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

return [
    'route_prefix' => '_form-builder',

    'middleware' => ['web'],

    'forms' => [
        KitchenSinkForm::class,
        ConditionsAndRemoteForm::class,
        OnboardingWizardForm::class,
        ValidationModesForm::class,
        SecondaryValidationForm::class,
        ModalProjectForm::class,
        DraftsAndAutosaveForm::class,
        LocalStorageDraftsForm::class,
        RepeatersForm::class,
        ViewAndFreeformForm::class,
        FreeformProjectForm::class,
    ],

    'defaults' => [
        'mode' => 'single_page',
        'columns' => 12,
        'gap' => 4,
        'density' => 'comfortable',
        'theme' => 'default',
        'label_position' => 'top',
        'clear_when_hidden' => 'on_submit',
        'timezone' => null,
        'wizard_navigation' => 'linear',
        'error_display' => [
            'strategy' => 'first',
            'placement' => 'inline',
        ],
    ],

    'validation' => [
        'mode' => 'on_submit',
        'use_precognition' => true,
        'debounce_ms' => 350,
        'bail_by_default' => false,
        'soft_mode' => 'informational',
        'precognition_feedback_max_bytes' => 4096,
    ],

    'drafts' => [
        'enabled' => true,
        'driver' => env('FORM_BUILDER_DRAFT_DRIVER', 'database'),
        'ttl_days' => 30,
        'table' => 'form_drafts',
        'purge_on_submit' => true,
    ],

    'autosave' => [
        'enabled' => true,
        'driver' => env('FORM_BUILDER_AUTOSAVE_DRIVER', 'local_storage'),
        'debounce_ms' => 1500,
        'ttl_hours' => 72,
        'table' => 'form_autosaves',
        'purge_on_submit' => true,
    ],

    'uploads' => [
        'temp_disk' => env('FORM_BUILDER_TEMP_DISK', 'local'),
        'temp_directory' => 'form-builder/tmp',
        'max_size_kb' => 10240,
        'prune_after_hours' => 24,
        'preview_ttl_minutes' => 30,
    ],

    'security' => [
        'context_ttl_minutes' => 240,
        'idempotency' => true,
        'idempotency_ttl_seconds' => 86400,
        'idempotency_lock_seconds' => 30,
        'idempotency_wait_seconds' => 5,
        'rate_limits' => [
            'options' => '120,1',
            'validate' => '60,1',
            'autosave' => '60,1',
            'drafts' => '60,1',
            'uploads' => '30,1',
        ],
    ],

    'chains' => [
        'store' => null,
        'ttl_minutes' => 120,
    ],
];

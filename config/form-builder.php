<?php

declare(strict_types=1);

use Eidos\Forms\Support\NullTenantResolver;

return [
    'route_prefix' => '_form-builder',

    'middleware' => ['web'],

    'forms' => [],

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
        'soft_mode' => 'informational', // 'informational' | 'require_acknowledgement'
        'precognition_feedback_max_bytes' => 4096, // Hard cap <= 4096 on encoded X-Form-Precognition-Feedback header
    ],

    'drafts' => [
        'enabled' => false,
        'driver' => env('FORM_BUILDER_DRAFT_DRIVER', 'database'),
        'ttl_days' => 30,
        'table' => 'form_drafts',
        'purge_on_submit' => true,
    ],

    'autosave' => [
        'enabled' => false,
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

    'tenancy' => [
        // Class-string implementing Eidos\Forms\Contracts\TenantResolverContract (or null for single-tenant mode).
        // Alternatively register a Closure at boot via FormBuilder::resolveTenantUsing(...).
        'resolver' => NullTenantResolver::class,

        // When true and tenancy is configured, reject requests whose resolved tenant ID is null with 403.
        'strict' => false,

        // When true, allow signed temp upload preview URLs to resolve the tenant segment when no request tenant
        // is present (for header-only multi-tenant apps where <img src> cannot send custom headers).
        'allow_stateless_signed_previews' => false,
    ],

    'shortcuts' => [
        'enabled' => true,
        'submit' => 'Mod+Enter',
        'save_draft' => 'Mod+S',
        'escape' => 'auto', // 'auto' | 'cancel' | false
    ],

    'chains' => [
        'store' => null, // Laravel cache store name (null = app default store)
        'ttl_minutes' => 120,
    ],
];

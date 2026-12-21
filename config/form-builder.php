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
        'offline_queue' => false,
        'cross_tab_sync' => false,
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
            'templates' => '60,1',
            'revisions' => '60,1',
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

    'revisions' => [
        'enabled' => false,
        'table' => 'form_revisions',
        'max_per_subject' => 100,
    ],

    'templates' => [
        'enabled' => false,
        'table' => 'form_templates',
        'allow_shared' => false,
        'max_per_owner' => 50,
    ],

    'deferred_submissions' => [
        'table' => 'form_deferred_submissions',
        'queue_connection' => env('FORM_BUILDER_QUEUE_CONNECTION'),
        'queue' => env('FORM_BUILDER_QUEUE'),
        'max_attempts' => 3,
        'backoff' => [10, 60, 300],
        'job_timeout_seconds' => 120,
    ],

    'destinations' => [
        'default' => 'eloquent',
        'webhook' => [
            'signature_header' => 'X-Form-Builder-Signature',
            'timestamp_tolerance_seconds' => 300,
            'timeout_seconds' => 10,
            'connect_timeout_seconds' => 5,
            'retries' => 2,
            'retry_delay_ms' => 250,
            'max_payload_bytes' => 1_048_576,
            'allow_http' => false,
            'allow_private_networks' => false,
            'allowed_ports' => [443],
            'allowed_hosts' => [],
            'blocked_cidrs' => [],
        ],
        'mail' => [
            'mailer' => null,
        ],
    ],

    'dev' => [
        // Enable <FormDebugInspector> metadata & autofill endpoint (active ONLY in allowed non-production environments).
        'inspector_enabled' => (bool) env('FORM_BUILDER_INSPECTOR_ENABLED', false),

        // Enable GET /_form-builder/playground (route is NOT even registered when false or outside allowed environments).
        'playground_enabled' => (bool) env('FORM_BUILDER_PLAYGROUND_ENABLED', false),

        // Allowed non-production environments. 'production' and 'prod' are ALWAYS rejected regardless of this list.
        'environments' => ['local', 'testing'],

        // Optional Inertia page component name for GET /_form-builder/playground browser visits (e.g. 'Playground').
        // When null, PlaygroundController serves a self-contained HTML summary (or JSON for Accept: application/json).
        'playground_inertia_component' => null,
    ],
];

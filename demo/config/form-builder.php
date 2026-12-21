<?php

declare(strict_types=1);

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
use App\Plugins\DemoShowcasePlugin;
use Eidos\Forms\Support\NullTenantResolver;
use Eidos\Forms\Support\PennantFeatureFlagResolver;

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
        WorkflowReviewForm::class,
        PluginShowcaseForm::class,
        CustomExtensibilityForm::class,
        GuestIntakeForm::class,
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
        'handoff_table' => 'form_draft_handoffs',
        'handoff_ttl_hours' => 72,
        'purge_on_submit' => true,
    ],

    'autosave' => [
        'enabled' => true,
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
        'ledger_table' => 'form_temp_uploads',
        'max_size_kb' => 10240,
        'prune_after_hours' => 24,
        'preview_ttl_minutes' => 30,
        'status_poll' => [
            'initial_ms' => 1000,
            'max_ms' => 5000,
            'timeout_seconds' => 300,
        ],
        'mime_sniff_bytes' => 4096,
        'media_adapter' => env('FORM_BUILDER_MEDIA_ADAPTER', 'default'),
        'image_aspect_tolerance' => 0.02,
        'spatie_collection' => 'default',
    ],

    'security' => [
        'context_ttl_minutes' => 240,
        'refresh_grace_minutes' => 60,
        'allow_legacy_query_token_on_submit' => false,
        'blind_index_key' => env('FORM_BUILDER_BLIND_INDEX_KEY'),
        'idempotency' => true,
        'idempotency_ttl_seconds' => 86400,
        'idempotency_lock_seconds' => 30,
        'idempotency_wait_seconds' => 5,
        'auto_encrypt_inertia_history' => true,
        'redact_logs' => true,
        'encrypt_eloquent_attributes' => false,
        'rate_limits' => [
            'options' => '120,1',
            'validate' => '60,1',
            'autosave' => '60,1',
            'drafts' => '60,1',
            'uploads' => '30,1',
            'upload-status' => '120,1',
            'templates' => '60,1',
            'revisions' => '60,1',
            'pdf' => '15,1',
            'telemetry' => '120,1',
            'guest' => '30,1',
            'reviews' => '60,1',
            'mcp' => '60,1',
            'context-refresh' => '30,1',
            'admin' => '60,1',
        ],
    ],

    'tenancy' => [
        'resolver' => NullTenantResolver::class,
        'strict' => false,
        'allow_stateless_signed_previews' => false,
    ],

    'chains' => [
        'store' => null,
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
        'inspector_enabled' => (bool) env('FORM_BUILDER_INSPECTOR_ENABLED', true),
        'playground_enabled' => (bool) env('FORM_BUILDER_PLAYGROUND_ENABLED', true),
        'environments' => ['local', 'testing'],
        'playground_inertia_component' => 'Playground',
    ],

    'plugins' => [
        DemoShowcasePlugin::class,
    ],

    'schema' => [
        'driver' => env('FORM_BUILDER_SCHEMA_DRIVER', 'php'),
        'table' => 'form_schema_definitions',
        'allow_global_fallback' => true,
    ],

    'cache' => [
        'enabled' => (bool) env('FORM_BUILDER_CACHE_SCHEMA', false),
        'store' => env('FORM_BUILDER_CACHE_STORE'),
        'ttl' => 3600,
        'prefix' => 'fb:schema:',
    ],

    'features' => [
        'resolver' => PennantFeatureFlagResolver::class,
        'flags' => [
            'beta_notes' => (bool) env('DEMO_FEATURE_BETA_NOTES', true),
        ],
    ],

    'spam' => [
        'default' => env('FORM_BUILDER_SPAM_DRIVER', 'null'),
        'failure_mode' => 'fail_closed',
        'timeout_seconds' => 5,
        'connect_timeout_seconds' => 3,
        'honeypot' => [
            'field_name' => '_fb_hp_website',
            'token_field' => '_fb_hp_token',
            'min_fill_seconds' => 2,
            'max_age_seconds' => 14400,
        ],
        'turnstile' => [
            'site_key' => env('FORM_BUILDER_TURNSTILE_SITE_KEY'),
            'secret_key' => env('FORM_BUILDER_TURNSTILE_SECRET_KEY'),
            'endpoint' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        ],
        'hcaptcha' => [
            'site_key' => env('FORM_BUILDER_HCAPTCHA_SITE_KEY'),
            'secret_key' => env('FORM_BUILDER_HCAPTCHA_SECRET_KEY'),
            'endpoint' => 'https://api.hcaptcha.com/siteverify',
        ],
        'recaptcha' => [
            'site_key' => env('FORM_BUILDER_RECAPTCHA_SITE_KEY'),
            'secret_key' => env('FORM_BUILDER_RECAPTCHA_SECRET_KEY'),
            'endpoint' => 'https://www.google.com/recaptcha/api/siteverify',
            'min_score' => 0.5,
            'version' => 'v3',
        ],
    ],

    'pdf' => [
        'driver' => env('FORM_BUILDER_PDF_DRIVER', 'null'),
        'paper' => 'a4',
        'orientation' => 'portrait',
        'timeout_seconds' => 30,
        'max_pdf_bytes' => 20_971_520,
        'dompdf' => [
            'enable_remote' => false,
        ],
        'browsershot' => [
            'node_binary' => env('FORM_BUILDER_NODE_BINARY'),
            'npm_binary' => env('FORM_BUILDER_NPM_BINARY'),
            'chrome_path' => env('FORM_BUILDER_CHROME_PATH'),
            'no_sandbox' => false,
        ],
        'gotenberg' => [
            'url' => env('FORM_BUILDER_GOTENBERG_URL'),
            'allow_http' => false,
            'allow_private_networks' => false,
            'allowed_ports' => [443, 3000],
            'allowed_hosts' => [],
            'blocked_cidrs' => [],
        ],
    ],

    'telemetry' => [
        'driver' => env('FORM_BUILDER_TELEMETRY_DRIVER', 'database'),
        'table' => 'form_telemetry',
        'retention_days' => 90,
    ],

    'availability' => [
        'table' => 'form_quota_counters',
    ],

    'compliance' => [
        'consent_table' => 'form_consent_snapshots',
        'ip_hash_salt' => env('FORM_BUILDER_CONSENT_SALT'),
    ],

    'guest' => [
        'inertia_component' => null,
        'single_use_store' => null,
    ],

    'reviews' => [
        'table' => 'form_review_comments',
        'lock_approved_on_changes_requested' => true,
    ],

    'presence' => [
        'enabled' => false,
        'channel_prefix' => 'form-builder.presence',
    ],

    'partial_capture' => [
        'enabled' => false,
        'table' => 'form_partial_submissions',
        'ttl_days' => 14,
    ],

    'mcp' => [
        'enabled' => (bool) env('FORM_BUILDER_MCP_ENABLED', false),
        'middleware' => ['auth'],
        'max_body_bytes' => 262_144,
        'server_name' => 'eidos-laravel-forms',
        'server_version' => '0.3.0',
    ],

    'admin' => [
        'enabled' => (bool) env('FORM_BUILDER_ADMIN_ENABLED', false),
        'prefix' => 'form-builder/admin',
        'middleware' => ['web', 'auth'],
        'abilities' => [
            'inbox' => [
                'view' => 'form-builder.inbox.view',
                'transition' => 'form-builder.inbox.transition',
                'export' => 'form-builder.inbox.export',
                'manage' => 'form-builder.inbox.manage',
            ],
            'integrations' => [
                'view' => 'form-builder.integrations.view',
                'replay' => 'form-builder.integrations.replay',
                'manage' => 'form-builder.integrations.manage',
            ],
            'privacy' => [
                'view' => 'form-builder.privacy.view',
                'retention' => 'form-builder.privacy.retention',
                'dsr' => 'form-builder.privacy.dsr',
                'erase' => 'form-builder.privacy.erase',
                'export_sensitive' => 'form-builder.privacy.export-sensitive',
                'holds' => 'form-builder.privacy.holds',
                'audit' => 'form-builder.privacy.audit',
            ],
            'analytics' => [
                'view' => 'form-builder.analytics.view',
                'export' => 'form-builder.analytics.export',
            ],
        ],
    ],
];

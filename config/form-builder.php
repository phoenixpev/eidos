<?php

declare(strict_types=1);

use Eidos\Forms\Support\NullTenantResolver;
use Eidos\Forms\Support\PennantFeatureFlagResolver;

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
        'handoff_table' => 'form_draft_handoffs',
        'handoff_ttl_hours' => 72,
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

    'file_scanning' => [
        'enabled' => (bool) env('FORM_BUILDER_SCAN_UPLOADS', false),
        'driver' => env('FORM_BUILDER_SCANNER', 'clamav'),
        'mode' => 'auto',
        'sync_max_bytes' => 10 * 1024 * 1024,
        'timeout_seconds' => 30,
        'queue' => env('FORM_BUILDER_SCAN_QUEUE'),
        'max_attempts' => 3,
        'require_clean' => true,
        'on_error' => 'reject',
        'on_oversize' => 'reject',
        'scan_on' => 'temp',
        'rescan_after_minutes' => 1440,
        'promotion_wait_seconds' => 5,
        'quarantine' => [
            'disk' => env('FORM_BUILDER_QUARANTINE_DISK', 'local'),
            'directory' => 'form-builder/quarantine',
            'retention_days' => 30,
        ],
        'drivers' => [
            'clamav' => [
                'socket' => env('FORM_BUILDER_CLAMAV_SOCKET', 'unix:///var/run/clamav/clamd.ctl'),
                'connect_timeout_seconds' => 2,
                'read_timeout_seconds' => 60,
                'chunk_bytes' => 65536,
                'stream_max_length' => 104857600,
            ],
        ],
    ],

    'submissions' => [
        'table' => 'form_submissions',
        'store_by_default' => false,
        'reference' => [
            'generator' => 'random',
            'prefix' => 'FB',
            'max_attempts' => 5,
        ],
        'search' => [
            'driver' => 'database',
            'postgres_config' => 'simple',
            'max_length' => 20000,
        ],
        'transient_ttl_hours' => 24,
    ],

    'schema_history' => [
        'enabled' => true,
        'table' => 'form_schema_versions',
        'known_hash_cache_ttl' => 86400,
        'compress' => true,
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

    'plugins' => [],

    'schema' => [
        'driver' => env('FORM_BUILDER_SCHEMA_DRIVER', 'php'), // 'php' | 'database'
        'table' => 'form_schema_definitions',
        'allow_global_fallback' => true,
    ],

    'cache' => [
        'enabled' => (bool) env('FORM_BUILDER_CACHE_SCHEMA', false),
        'store' => env('FORM_BUILDER_CACHE_STORE'), // null = default cache store
        'ttl' => 3600,
        'prefix' => 'fb:schema:',
    ],

    'features' => [
        'resolver' => PennantFeatureFlagResolver::class,
        'flags' => [],
    ],

    'spam' => [
        'default' => env('FORM_BUILDER_SPAM_DRIVER', 'null'), // 'null' | 'honeypot' | 'turnstile' | 'hcaptcha' | 'recaptcha'
        'failure_mode' => 'fail_closed', // 'fail_closed' | 'fail_open'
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
            'version' => 'v3', // 'v2' | 'v3'
        ],
    ],

    'pdf' => [
        'driver' => env('FORM_BUILDER_PDF_DRIVER', 'null'), // 'null' | 'dompdf' | 'browsershot' | 'gotenberg'
        'paper' => 'a4',
        'orientation' => 'portrait', // 'portrait' | 'landscape'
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
        'driver' => env('FORM_BUILDER_TELEMETRY_DRIVER', 'null'), // 'null' | 'database'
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

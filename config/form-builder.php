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
                'read_timeout_seconds' => 25,
                'chunk_bytes' => 65536,
                'stream_max_length' => 104857600,
            ],
            'virustotal' => [
                'key' => env('FORM_BUILDER_VIRUSTOTAL_API_KEY'),
                'base_url' => env('FORM_BUILDER_VIRUSTOTAL_BASE_URL', 'https://www.virustotal.com/api/v3'),
                'upload_unknown' => false,
                'malicious_threshold' => 1,
                'timeout_seconds' => 10,
                'connect_timeout_seconds' => 3,
                'max_upload_bytes' => 32 * 1024 * 1024,
            ],
            'stack' => [
                'drivers' => ['clamav'],
                'strategy' => 'any_infected',
            ],
        ],
    ],

    'submissions' => [
        'table' => 'form_submissions',
        'transitions_table' => 'form_submission_transitions',
        'approvals_table' => 'form_submission_approvals',
        'exports_table' => 'form_submission_exports',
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
        'edit' => [
            'default_statuses' => ['submitted', 'changes_requested'],
            'link_ttl_minutes' => 1440,
            'max_edits' => 10,
        ],
        'lookup' => [
            'enabled' => false,
            'min_response_ms' => 400,
            'link_ttl_minutes' => 60,
        ],
    ],

    'schema_history' => [
        'enabled' => true,
        'table' => 'form_schema_versions',
        'known_hash_cache_ttl' => 86400,
        'compress' => true,
        'removed_field_policy' => 'preserve',
    ],

    'security' => [
        'context_ttl_minutes' => 240,
        'refresh_grace_minutes' => 60,
        'allow_legacy_query_token_on_submit' => false,
        'blind_index_key' => env('FORM_BUILDER_BLIND_INDEX_KEY'),
        'idempotency' => true,
        'idempotency_store' => env('FORM_BUILDER_IDEMPOTENCY_STORE', 'cache'),
        'idempotency_table' => 'form_idempotency_records',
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
            'bot-verify' => '30,1',
            'access-unlock' => '10,1',
            'invitation-resend' => '5,1',
            'verification-send' => '5,1',
            'verification-confirm' => '20,1',
            'duplicates' => '30,1',
            'session-keepalive' => '6,1',
            'reveal' => '20,1',
            'privacy-admin' => '30,1',
            'resume' => '5,1',
            'resume-consume' => '20,1',
            'unsubscribe' => '30,1',
            'integrations-admin' => '60,1',
            'conditions' => '60,1',
            'address' => '60,1',
            'geocode' => '30,1',
            'payments' => '10,1',
            'payment-return' => '30,1',
            'upload-chunks' => '600,1',
            'capacity' => '30,1',
            'quiz' => '30,1',
            'timer' => '30,1',
            // Wave 4F
            'inbox' => '120,1',
            'export' => '10,1',
            'transitions' => '30,1',
            'submission-edit' => '20,1',
            'submission-lookup' => '5,1',
            'undo' => '10,1',
            'documents' => '30,1',
            'signing' => '30,1',
            'oauth' => '10,1',
            'offline' => '30,1',
            'print' => '10,1',
            'embed' => '30,1',
            'i18n' => '30,1',
            'conflicts' => '20,1',
            'filter-presets' => '30,1',
            'nodes' => '120,1',
            'hydrate' => '60,1',
            'analytics' => '120,1',
            'headless-schema' => '60,1',
            'headless-validate' => '60,1',
            'headless-submit' => '10,1',
            'headless-guest-submit' => '5,1',
            'dev' => '30,1',
            'ai' => '10,1',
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

        // When true, Debug Inspector may display PII values outside production (always suppressed in production).
        'inspector_show_pii' => false,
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

    'bot_detection' => [
        'enabled' => (bool) env('FORM_BUILDER_BOT_DETECTION_ENABLED', true),
        'apply_by_default' => false,
        'default' => env('FORM_BUILDER_BOT_DEFAULT', 'honeypot'),
        'strategy' => 'any_fails', // 'any_fails' | 'score_weighted'
        'fail_mode' => 'closed', // 'closed' (default) | 'open' — Misconfigured ALWAYS fails closed
        'on_low_score' => 'block', // 'block' | 'challenge' | 'flag'
        'observe_only' => false,
        'step_up' => null,
        'step_up_max_attempts' => 3,
        'step_up_auto_resubmit' => true,
        'score_weighted' => [
            'block_below' => 0.3,
            'challenge_below' => 0.5,
        ],
        'endpoints' => [
            'submit' => 'token',
            'verify' => 'token',
            'drafts' => 'clearance',
            'autosave' => 'clearance',
            'uploads' => 'clearance',
            'options' => 'off',
            'submission_lookup' => 'token',
            'guest_resume' => 'token',
            'otp_send' => 'token',
            'access_unlock' => 'token',
            'invitation_resend' => 'token',
            'address' => 'clearance',
            'payments' => 'token',
            'capacity_hold' => 'clearance',
            'quiz_attempt' => 'token',
        ],
        'clearance' => [
            'ttl_seconds' => 900,
        ],
        'circuit_breaker' => [
            'enabled' => true,
            'failures' => 5,
            'window_seconds' => 60,
            'cooldown_seconds' => 30,
        ],
        'escalation' => [
            'enabled' => false,
            'max_blocks' => 5,
            'decay_seconds' => 600,
            'then' => 'challenge',
        ],
        'payload' => [
            'max_bytes' => 8192,
            'max_token_length' => 4096,
        ],
        'http' => [
            'timeout_seconds' => 5,
            'connect_timeout_seconds' => 3,
        ],
        'client' => [
            'load' => 'interaction', // 'eager' | 'interaction' | 'submit'
            'timeout_ms' => 8000,
        ],
        'consent' => [
            'required' => false,
            'category' => 'functional',
        ],
        'skip' => [
            'authenticated' => false,
            'abilities' => [],
            'trusted_ips' => [],
            'rules' => [],
        ],
        'telemetry' => [
            'stats' => false,
            'table' => 'form_bot_detection_stats',
            'retention_days' => 90,
            'log_channel' => null,
        ],
        'detectors' => [
            'honeypot' => [
                'driver' => 'honeypot',
                'field_name' => '_fb_hp_website',
                'min_fill_seconds' => 2,
                'max_age_seconds' => 14400,
                'js_proof' => [
                    'enabled' => false,
                    'difficulty' => 3,
                ],
            ],
            'null' => [
                'driver' => 'null',
            ],
            'recaptcha' => [
                'driver' => 'recaptcha',
                'version' => 'v3', // 'v3' | 'v2_checkbox' | 'v2_invisible' | 'enterprise'
                'site_key' => env('FORM_BUILDER_RECAPTCHA_SITE_KEY'),
                'secret_key' => env('FORM_BUILDER_RECAPTCHA_SECRET_KEY'),
                'min_score' => 0.5,
                'disclosure' => 'auto', // 'auto' | 'always'
            ],
            'turnstile' => [
                'driver' => 'turnstile',
                'site_key' => env('FORM_BUILDER_TURNSTILE_SITE_KEY'),
                'secret_key' => env('FORM_BUILDER_TURNSTILE_SECRET_KEY'),
            ],
            'hcaptcha' => [
                'driver' => 'hcaptcha',
                'site_key' => env('FORM_BUILDER_HCAPTCHA_SITE_KEY'),
                'secret_key' => env('FORM_BUILDER_HCAPTCHA_SECRET_KEY'),
                'min_score' => 0.5,
            ],
        ],
    ],

    'access' => [
        'invitations' => [
            'table' => 'form_invitations',
            'expires_after_days' => 14,
            'max_submissions' => 1,
            'max_sends' => 5,
            'resend_cooldown_seconds' => 60,
            'import_max_rows' => 10_000,
            'notification' => null,
            'queue' => env('FORM_BUILDER_INVITATIONS_QUEUE'),
        ],
        'one_per_email' => [
            'table' => 'form_submission_claims',
        ],
    ],

    'verification' => [
        'table' => 'form_verifications',
        'code_length' => 6,
        'ttl_minutes' => 10,
        'max_attempts' => 5,
        'max_sends' => 5,
        'cooldowns' => [30, 60, 120, 300],
        'reuse_window_minutes' => 30,
        'prune_unconsumed_hours' => 24,
        'queue' => env('FORM_BUILDER_VERIFICATION_QUEUE'),
        'limits' => [
            'per_form_per_minute' => 60,
            'per_ip_per_hour' => 20,
            'per_target_per_day' => 10,
        ],
        'email' => [
            'notification' => null,
        ],
        'sms' => [
            'driver' => env('FORM_BUILDER_SMS_DRIVER', 'log'), // 'log' | 'null' | 'twilio' | 'notification' | 'fake'
            'allowed_countries' => [],
            'webotp' => true,
            'drivers' => [
                'log' => [
                    'channel' => null,
                ],
                'notification' => [
                    'channel' => '',
                ],
                'twilio' => [
                    'sid' => env('TWILIO_ACCOUNT_SID', ''),
                    'token' => env('TWILIO_AUTH_TOKEN', ''),
                    'from' => env('TWILIO_FROM'),
                    'messaging_service_sid' => env('TWILIO_MESSAGING_SERVICE_SID'),
                    'timeout_ms' => 5000,
                ],
            ],
        ],
    ],

    'moderation' => [
        'enabled' => true,
        'default_using' => ['wordlist'],
        'on_error' => 'allow', // 'allow' | 'flag' | 'block'
        'max_chars' => 20000,
        'cache_ttl' => 300,
        'redaction_placeholder' => '[removed]',
        'reveal_matches' => false,
        'remote_excludes' => [
            'encrypted',
            'sensitive',
            'redacted',
            'sensitivity:special',
            'pii:credential',
            'pii:credentials',
            'pii:financial',
            'pii:government_id',
        ],
        'drivers' => [
            'wordlist' => [
                'path' => null,
                'allowlist' => [],
            ],
            'openai' => [
                'api_key' => env('OPENAI_API_KEY'),
                'model' => 'omni-moderation-latest',
                'timeout_ms' => 3000,
            ],
        ],
    ],

    'duplicates' => [
        'cache_ttl' => 60,
        'max_candidates' => 200,
        'queue' => env('FORM_BUILDER_DUPLICATES_QUEUE'),
    ],

    'session_recovery' => [
        'login_url' => null,
        'reauth_mode' => 'popup', // 'popup' | 'modal' | 'redirect' | 'none'
        'idle_warning_seconds' => 120,
    ],

    'privacy' => [
        'pii' => [
            'defaults' => [],
            'categories' => [],
        ],
        'retention' => [
            'enabled' => false,
            'runs_table' => 'form_retention_runs',
            'actions_table' => 'form_retention_actions',
            'chunk' => 500,
            'max_seconds' => null,
            'anonymiser' => null,
            'tables' => [],
            'categories' => [],
        ],
        'legal_holds' => [
            'table' => 'form_legal_holds',
        ],
        'dsr' => [
            'table' => 'form_dsr_requests',
            'response_days' => 30,
            'dry_run_valid_minutes' => 1440,
            'require_second_approver' => false,
            'consent_snapshots_on_erasure' => 'anonymise', // 'anonymise' | 'delete'
            'index_mentions' => false,
            'clear_identifiers_after_days' => 30,
            'export_disk' => env('FORM_BUILDER_DSR_EXPORT_DISK', 'local'),
            'export_ttl_days' => 7,
            'zip_encryption' => 'aes256',
        ],
        'blind_index' => [
            'table' => 'form_subject_index',
            'key' => env('FORM_BUILDER_BLIND_INDEX_KEY'),
        ],
        'access_log' => [
            'enabled' => true,
            'table' => 'form_field_access_logs',
            'retention_days' => 365,
            'ip_hash' => true,
            'store_user_agent' => true,
            'show_reason_to_auditors' => true,
        ],
        'masking' => [
            'default_ability' => 'form-builder.reveal',
            'default_remask_seconds' => 30,
            'max_extensions' => 3,
            'reason_min_length' => 10,
        ],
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

    'guest_resume' => [
        'enabled' => true,
        'table' => 'form_guest_resumes',
        'ttl_days' => 30,
        'min_response_ms' => 250,
        'silent_email_limit' => '5,60',
        'show_link_on_screen' => false,
        'mailable' => null,
        'confirm_inertia_component' => null,
        'invalid_inertia_component' => null,
    ],

    'notifications' => [
        'enabled' => true,
        'log_table' => 'form_notification_logs',
        'suppressions_table' => 'form_notification_suppressions',
        'log_retention_days' => 180,
        'queue' => env('FORM_BUILDER_NOTIFICATIONS_QUEUE'),
        'default_channels' => ['mail'],
        'unsubscribe_inertia_component' => null,
        'slack_webhooks' => [],
        'teams_webhooks' => [],
        'mail' => [
            'from' => null,
            'attachments' => [
                'max_total_mb' => 10,
                'allowed_disks' => ['local'],
            ],
        ],
        'answer_recipients' => [
            'rate_limit_per_address' => '10,60',
        ],
    ],

    'receipts' => [
        'rate_limit_per_address' => '10,60',
        'pdf' => [
            'driver' => null,
            'include_encrypted' => false,
            'max_mb' => 10,
        ],
    ],

    'integrations' => [
        'enabled' => (bool) env('FORM_BUILDER_INTEGRATIONS_ENABLED', false),
        'tables' => [
            'connections' => 'form_destination_connections',
            'endpoints' => 'form_destination_endpoints',
            'deliveries' => 'form_webhook_deliveries',
            'attempts' => 'form_webhook_delivery_attempts',
        ],
        'queue' => [
            'connection' => env('FORM_BUILDER_INTEGRATIONS_QUEUE_CONNECTION'),
            'name' => env('FORM_BUILDER_INTEGRATIONS_QUEUE'),
        ],
        'webhooks' => [
            'signature_header' => 'X-Form-Builder-Signature',
            'timestamp_tolerance_seconds' => 300,
            'timeout_seconds' => 10,
            'connect_timeout_seconds' => 5,
            'max_payload_bytes' => 1_048_576,
            'file_url_ttl_minutes' => 60,
            'allowed_file_disks' => ['local'],
            'secret_overlap_hours' => 24,
        ],
        'ssrf' => [
            'allow_http' => false,
            'allow_private_networks' => false,
            'allowed_ports' => [443],
            'allowed_hosts' => [],
            'blocked_cidrs' => [],
        ],
        'retry' => [
            'max_attempts' => 8,
            'schedule' => [10, 60, 300, 1800, 7200, 21600, 43200],
            'jitter' => 0.2,
            'max_delay_seconds' => 43200,
            'max_retry_after_seconds' => 3600,
            'max_window_hours' => 72,
        ],
        'health' => [
            'circuit' => [
                'open_after' => 10,
                'cooldown_seconds' => 300,
            ],
            'auto_disable' => [
                'enabled' => true,
                'after_consecutive_failures' => 25,
                'min_failing_hours' => 24,
                'suppressed' => 'store',
            ],
        ],
        'replay' => [
            'max_bulk' => 100,
        ],
        'log' => [
            'store_request_body' => true,
            'retention_days' => 30,
            'response_excerpt_bytes' => 2048,
            'response_headers_allowlist' => [
                'content-type',
                'retry-after',
                'x-request-id',
                'sforce-limit-info',
                'x-hubspot-ratelimit-remaining',
            ],
        ],
        'oauth' => [
            'enabled' => (bool) env('FORM_BUILDER_OAUTH_ENABLED', false),
            'redirect_route' => 'form-builder.oauth.callback',
            'state_ttl_minutes' => 10,
        ],
        'offline' => [
            'enabled' => (bool) env('FORM_BUILDER_OFFLINE_ENABLED', false),
            'require_auth' => true,
            'allow_sensitive' => false,
            'encrypt_at_rest' => true,
            'default_window_hours' => 72,
            'max_window_hours' => 168,
            'max_queued' => 50,
            'max_upload_bytes' => 52_428_800,
            'max_payload_bytes' => 2_097_152,
            'background_sync_tag' => 'form-builder-outbox',
            'idempotency_retention_hours' => 192,
        ],
        'drivers' => [
            'teams' => [
                'allowed_hosts' => [
                    '*.logic.azure.com',
                    '*.api.powerplatform.com',
                ],
                'card_version' => '1.4',
                'max_body_bytes' => 27_648,
            ],
            'hubspot' => [
                'base_url' => env('FORM_BUILDER_HUBSPOT_BASE_URL', 'https://api.hubapi.com'),
                'api_version' => env('FORM_BUILDER_HUBSPOT_API_VERSION', '2026-09'),
                'allowed_hosts' => ['api.hubapi.com'],
                'path_template' => '/crm/objects/{version}/{object}/batch/upsert',
                'create_path_template' => '/crm/objects/{version}/{object}',
            ],
            'salesforce' => [
                'api_version' => env('FORM_BUILDER_SALESFORCE_API_VERSION', '64.0'),
                'pause_at_usage_ratio' => 0.9,
            ],
        ],
        'connections' => [],
        'endpoints' => [],
    ],

    'logic' => [
        'engine_version' => 2,
        'context_variables' => [
            'max_bytes' => 4096,
            'max_list_items' => 100,
            'expose_user_allowlist' => [],
        ],
        'server_conditions' => [
            'max_keys_per_request' => 50,
            'default_cache_ttl' => 60,
            'timeout_ms' => 3000,
            'dispatch_events' => false,
        ],
        'formulas' => [
            'client_functions' => [],
        ],
        'native_constraints' => [
            'mode' => 'hints',
            'autocomplete_heuristics' => true,
        ],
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

    // Wave 4E: E07 Additional Fields
    'enums' => [
        'filament_interop' => true,
        'label_lang_prefix' => 'forms.enums',
    ],

    'option_providers' => [
        'default_per_page' => 25,
        'max_per_page' => 100,
    ],

    'phone' => [
        'default_country' => env('FORM_BUILDER_PHONE_DEFAULT_COUNTRY', 'GB'),
    ],

    'tree_select' => [
        'max_static_nodes' => 1000,
    ],

    'address_lookup' => [
        'default' => env('FORM_BUILDER_ADDRESS_DRIVER', 'null'),
        'timeout_seconds' => 4,
        'max_suggestions' => 8,
        'drivers' => [
            'google_places' => [
                'key' => env('FORM_BUILDER_GOOGLE_PLACES_API_KEY'),
                'language' => null,
            ],
            'loqate' => [
                'key' => env('FORM_BUILDER_LOQATE_API_KEY'),
                'base_url' => 'https://api.addressy.com',
                'find_path' => '/Capture/Interactive/Find/v1.10/json3.ws',
                'retrieve_path' => '/Capture/Interactive/Retrieve/v1.2/json3.ws',
            ],
            'null' => [],
        ],
    ],

    'location' => [
        'geocoder' => [
            'default' => env('FORM_BUILDER_GEOCODER_DRIVER', 'null'),
            'timeout_seconds' => 4,
            'drivers' => [
                'google' => [
                    'key' => env('FORM_BUILDER_GOOGLE_MAPS_API_KEY'),
                ],
                'nominatim' => [
                    'base_url' => env('FORM_BUILDER_NOMINATIM_URL', 'https://nominatim.openstreetmap.org'),
                    'user_agent' => env('FORM_BUILDER_NOMINATIM_USER_AGENT'),
                    'email' => null,
                ],
                'null' => [],
            ],
        ],
    ],

    'payments' => [
        'default' => env('FORM_BUILDER_PAYMENT_DRIVER', 'stripe'),
        'currency' => env('FORM_BUILDER_PAYMENT_CURRENCY', 'gbp'),
        'allowed_currencies' => [],
        'allow_redirect_methods' => false,
        'webhook_path' => 'webhooks/payments/{gateway}',
        'webhook_middleware' => [],
        'intent_lock_seconds' => 45,
        'orphan_after_minutes' => 30,
        'orphan_action' => 'event',
        'queue' => env('FORM_BUILDER_PAYMENTS_QUEUE'),
        'retention_days' => 2555,
        'events_retention_days' => 90,
        'financial_hold' => false,
        'tables' => [
            'payments' => 'form_payments',
            'events' => 'form_payment_events',
        ],
        'drivers' => [
            'stripe' => [
                'secret' => env('STRIPE_SECRET'),
                'publishable_key' => env('STRIPE_KEY'),
                'webhook_secrets' => [],
                'stripe_version' => env('FORM_BUILDER_STRIPE_API_VERSION', '2024-12-18.acacia'),
                'webhook_tolerance' => 300,
                'timeout_seconds' => 10,
                'max_network_retries' => 2,
            ],
        ],
    ],

    'code_editor' => [
        'max_json_depth' => 32,
        'max_bytes' => 131_072,
    ],

    'calendar_units' => [
        'default_first_day_of_week' => 1,
        'duration_day_seconds' => 86_400,
        'month_native' => false,
    ],

    'recurrence' => [
        'max_rule_length' => 1000,
        'max_exdates' => 100,
        'max_expansion_ms' => 45,
    ],

    'units' => [
        'registry_path' => null,
    ],

    // Wave 4E: E08 Resumable Media, Capture & Annotation
    'resumable_uploads' => [
        'enabled' => false,
        'default_transport' => 'auto',
        'threshold_bytes' => 20 * 1024 * 1024,
        'table' => 'form_upload_sessions',
        'session_ttl_hours' => 24,
        'max_active_sessions_per_owner' => 5,
        'finalize_sync_max_bytes' => 52_428_800,
        'persist_blobs' => false,
        'tus' => [
            'staging_disk' => env('FORM_BUILDER_TUS_DISK', 'local'),
            'staging_directory' => 'form-builder/tus',
            'chunk_size' => 5 * 1024 * 1024,
            'max_size' => 5 * 1024 * 1024 * 1024,
            'checksum_algorithms' => ['sha1', 'sha256', 'md5'],
        ],
        's3_multipart' => [
            'enabled' => true,
            'disk' => env('FORM_BUILDER_S3_MULTIPART_DISK', 's3'),
            'part_size' => 8 * 1024 * 1024,
            'max_parts_per_presign_request' => 100,
            'presign_ttl_seconds' => 900,
            'checksum_algorithm' => 'SHA256',
        ],
    ],

    'media_capture' => [
        'ffprobe_path' => env('FORM_BUILDER_FFPROBE_BINARY', 'ffprobe'),
        'duration_tolerance_seconds' => 1.0,
        'transcoding' => [
            'driver' => env('FORM_BUILDER_TRANSCODER_DRIVER', 'null'),
            'ffmpeg_path' => env('FORM_BUILDER_FFMPEG_BINARY', 'ffmpeg'),
            'timeout_seconds' => 600,
            'profiles' => [],
        ],
    ],

    'image_annotation' => [
        'driver' => env('FORM_BUILDER_ANNOTATION_DRIVER', 'gd'),
        'renderer' => env('FORM_BUILDER_ANNOTATION_RENDERER', 'gd'),
        'font_path' => env('FORM_BUILDER_ANNOTATION_FONT_PATH'),
        'default_format' => 'image/webp',
        'default_quality' => 0.9,
        'max_pixels' => 50_000_000,
        'max_dimension' => 16_384,
        'max_blur_pixels' => 25_000_000,
        'max_shapes' => 200,
    ],

    // Wave 4E: E09 Surveys, Quizzes, Capacity, Timers, Randomization & Presets
    'choice' => [
        'other' => [
            'path_suffix' => '_other',
            'max_length' => 255,
            'required' => true,
        ],
    ],

    'capacity' => [
        'driver' => env('FORM_BUILDER_CAPACITY_DRIVER', 'database'),
        'connection' => null,
        'pools_table' => 'form_capacity_pools',
        'claims_table' => 'form_capacity_claims',
        'hold_minutes' => 10,
        'show_remaining_below' => 5,
        'auto_promote_waitlist' => true,
        'broadcast' => false,
        'poll' => true,
        'poll_seconds' => 30,
        'release_on' => ['rejected', 'withdrawn', 'deleted'],
    ],

    'quiz' => [
        'attempts_table' => 'form_quiz_attempts',
        'default_reveal' => 'never',
        'immediate_check' => true,
        'attempt_ttl_hours' => 72,
        'retention_days' => 365,
    ],

    'timers' => [
        'table' => 'form_timed_sessions',
        'enforce_wcag_extend' => true,
        'extend_prompt_seconds' => 30,
        'grace_seconds' => 30,
        'auto_submit_early_tolerance_seconds' => 5,
        'lock_submit_window_seconds' => 300,
        'finalize_from_autosave' => false,
        'warn_at' => [300, 60],
    ],

    'randomization' => [
        'default_seed_source' => 'per_respondent',
    ],

    'presets' => [
        'scales' => [
            'stack_breakpoint' => 'sm',
            'nps_colorize' => false,
        ],
    ],

    // Wave 4F: E01 Inbox, Workflows, Exports & Undo-Send
    'inbox' => [
        'per_page' => 25,
        'max_per_page' => 100,
    ],

    'export' => [
        'disk' => env('FORM_BUILDER_EXPORT_DISK', 'local'),
        'directory' => 'form-builder/exports',
        'download_ttl_minutes' => 60,
        'prune_after_days' => 7,
        'csv_injection_guard' => true,
    ],

    'workflows' => [
        'role_resolver' => null,
        'comments' => [
            'max_length' => 5000,
        ],
    ],

    'undo_send' => [
        'default_seconds' => 10,
        'min_seconds' => 3,
        'max_seconds' => 60,
        'clock_skew_ms' => 2000,
    ],

    // Wave 4F: E02 F4 Draft Reminders, F5 Generated Documents & F6 E-Signing
    'reminders' => [
        'enabled' => (bool) env('FORM_BUILDER_REMINDERS_ENABLED', false),
        'table' => 'form_draft_reminders',
        'chunk_size' => 200,
        'max_per_run' => 1000,
        'default_timezone' => null,
        'quiet_hours' => null,
        'retention_days' => 180,
        'unsubscribe' => [
            'link_ttl_days' => 30,
        ],
    ],

    'documents' => [
        'enabled' => (bool) env('FORM_BUILDER_DOCUMENTS_ENABLED', false),
        'table' => 'form_generated_documents',
        'default_driver' => env('FORM_BUILDER_DOCUMENTS_DRIVER', 'null'),
        'converter' => env('FORM_BUILDER_DOCUMENTS_CONVERTER', 'null'),
        'driver_map' => [],
        'template_disk' => env('FORM_BUILDER_DOCUMENTS_TEMPLATE_DISK', 'local'),
        'template_directory' => 'form-builder/templates',
        'output_disk' => env('FORM_BUILDER_DOCUMENTS_OUTPUT_DISK', 'local'),
        'queue' => env('FORM_BUILDER_DOCUMENTS_QUEUE'),
        'timeout_seconds' => 60,
        'retention_days' => 365,
        'strict_placeholders' => false,
        'download' => [
            'link_ttl_minutes' => 15,
        ],
        'drivers' => [
            'docx' => [
                'max_entries' => 1000,
                'max_uncompressed_bytes' => 52_428_800,
            ],
            'pdf_acroform' => [
                'binary' => env('FORM_BUILDER_PDFTK_BINARY', 'pdftk'),
            ],
        ],
        'converters' => [
            'libreoffice' => [
                'binary' => env('FORM_BUILDER_LIBREOFFICE_BINARY', 'soffice'),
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
    ],

    'signing' => [
        'enabled' => (bool) env('FORM_BUILDER_SIGNING_ENABLED', false),
        'envelopes_table' => 'form_signing_envelopes',
        'tables' => [
            'envelopes' => 'form_signing_envelopes',
            'signers' => 'form_signing_signers',
            'events' => 'form_signing_events',
        ],
        'link_ttl_days' => 14,
        'retention_days' => 2555,
        'record_ip' => 'encrypted',
        'consent_text_key' => 'form-builder::form-builder.signing.default_consent',
        'certificate' => [
            'pdf_driver' => null,
            'view' => 'form-builder::signing.certificate',
        ],
    ],

    // Wave 4F: E11 UX Patterns, Reach & Localization
    'task_list' => [
        'completion' => 'auto',
        'hidden_tasks' => 'omit',
        'check_answers_per_task' => false,
    ],

    'review' => [
        'show_change_links' => true,
    ],

    'downstream_warning' => [
        'enabled' => true,
    ],

    'print' => [
        'blank' => [
            'enabled' => (bool) env('FORM_BUILDER_BLANK_PRINT_ENABLED', true),
            'paper' => 'a4',
            'numbering' => 'hierarchical',
            'repeater_rows' => 3,
            'conditional_notes' => true,
            'remote_options' => 'write_in',
            'list_top_limit' => 10,
            'pdf_driver' => null,
        ],
    ],

    'embed' => [
        'enabled' => (bool) env('FORM_BUILDER_EMBED_ENABLED', false),
        'allowed_origins' => [],
        'bundle_url' => env('FORM_BUILDER_EMBED_BUNDLE_URL'),
        'session_ttl_minutes' => 60,
        'cors' => [
            'max_age' => 600,
            'expose_headers' => ['X-Form-Server-Time', 'X-Form-Session-Expires'],
        ],
    ],

    'branding' => [
        'enabled' => (bool) env('FORM_BUILDER_BRANDING_ENABLED', true),
        'defaults' => null,
        'tokens' => [],
        'fonts' => [],
        'logo' => [
            'allowed_hosts' => [],
        ],
        'contrast' => [
            'enforcement' => 'auto_fix',
            'text_min' => 4.5,
            'non_text_min' => 3.0,
        ],
    ],

    'i18n' => [
        'store' => env('FORM_BUILDER_I18N_STORE', 'lang_files'),
        'table' => 'form_translations',
        'available' => ['en'],
        'rtl_locales' => ['ar', 'fa', 'he', 'ur'],
        'persist' => 'session',
        'export_path' => null,
    ],

    'conflicts' => [
        'base_source' => 'revision_then_client',
        'resolution_token_ttl_minutes' => 30,
    ],

    'filter_presets' => [
        'enabled' => (bool) env('FORM_BUILDER_FILTER_PRESETS_ENABLED', false),
        'table' => 'form_filter_presets',
        'defaults_table' => 'form_filter_preset_defaults',
        'allow_shared' => true,
        'max_per_user' => 25,
        'show_owner' => true,
    ],

    'prefetch' => [
        'enabled' => true,
    ],

    'lazy' => [
        'enabled' => true,
    ],

    // Wave 4F: E12 Headless, Batching, Caching, Octane, Observability, Analytics & Experiments
    'headless' => [
        'enabled' => (bool) env('FORM_BUILDER_HEADLESS_ENABLED', false),
        'discovery_endpoint' => false,
        'prefix' => 'api/_form-builder/v1',
        'middleware' => ['api'],
        'guard' => 'sanctum',
        'forms' => [],
        'cache_path' => null,
        'context_token_ttl_minutes' => 60,
        'max_payload_kb' => 1024,
        'supported_schema_formats' => [1],
    ],

    'batching' => [
        'hydrate' => [
            'enabled' => true,
            'max_fields' => 50,
            'max_values_per_field' => 200,
        ],
    ],

    'http_cache' => [
        'options' => [
            'get_transport' => (bool) env('FORM_BUILDER_OPTIONS_GET_TRANSPORT', false),
            'default_max_age' => 300,
            'public_max_age_cap' => 3600,
        ],
    ],

    'octane' => [
        'freeze_registries' => (bool) env('FORM_BUILDER_FREEZE_REGISTRIES', true),
    ],

    'observability' => [
        'events' => false,
        'log_context' => true,
        'otel' => [
            'enabled' => (bool) env('FORM_BUILDER_OTEL_ENABLED', false),
            'hash_tenant' => true,
            'include_tenant' => false,
        ],
    ],

    'analytics' => [
        'enabled' => (bool) env('FORM_BUILDER_ANALYTICS_ENABLED', false),
        'field_metrics_table' => 'form_field_metrics_daily',
        'funnel_metrics_table' => 'form_funnel_metrics_daily',
        'min_cohort_size' => 10,
        'raw_retention_days' => 90,
        'require_consent' => false,
        'dwell_buckets_ms' => [500, 1000, 2000, 5000, 10000, 30000, 60000],
    ],

    'experiments' => [
        'enabled' => (bool) env('FORM_BUILDER_EXPERIMENTS_ENABLED', false),
        'alpha' => 0.05,
        'srm_alpha' => 0.001,
        'default_min_sample_per_variant' => 100,
        'guest_cookie' => 'fb_exp_id',
    ],

    // Wave 4F: E13 Dev Tooling, Snapshots, Diff, Docs, Preview-as & AI Helpers
    'dev_tooling' => [
        'preview_as' => [
            'enabled' => (bool) env('FORM_BUILDER_PREVIEW_AS_ENABLED', false),
            'feature_store' => null,
        ],
        'discovery' => [
            'paths' => ['app/Forms'],
        ],
        'snapshots' => [
            'path' => 'tests/Fixtures/forms',
            'locale' => 'en',
        ],
        'diff' => [
            'fail_on' => 'breaking',
            'ignore' => [],
            'rename_similarity' => 0.65,
        ],
        'docs' => [
            'output' => 'docs/forms',
            'format' => 'markdown',
            'include_graph' => true,
            'locale' => 'en',
            'max_graph_nodes' => 150,
        ],
    ],

    'ai' => [
        'enabled' => (bool) env('FORM_BUILDER_AI_ENABLED', false),
        'driver' => env('FORM_BUILDER_AI_DRIVER', 'null'),
        'timeout_seconds' => 20,
        'max_input_chars' => 4000,
        'pii_policy' => [
            'default' => 'block',
            'categories' => [],
        ],
        'classification' => [
            'cache_ttl' => 300,
            'max_candidates' => 200,
            'max_suggestions' => 3,
            'min_confidence' => 0.5,
        ],
        'extraction' => [
            'max_bytes' => 10 * 1024 * 1024,
            'mimes' => ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'],
            'require_clean_scan' => true,
            'require_consent' => true,
        ],
        'log' => [
            'enabled' => (bool) env('FORM_BUILDER_AI_LOG_ENABLED', true),
            'table' => 'form_ai_runs',
            'retention_days' => 90,
            'store_payloads' => false,
        ],
        'drivers' => [
            'laravel_ai' => [
                'provider' => env('FORM_BUILDER_AI_PROVIDER'),
                'model' => env('FORM_BUILDER_AI_MODEL'),
            ],
            'prism' => [
                'provider' => env('FORM_BUILDER_AI_PROVIDER'),
                'model' => env('FORM_BUILDER_AI_MODEL'),
            ],
        ],
    ],
];

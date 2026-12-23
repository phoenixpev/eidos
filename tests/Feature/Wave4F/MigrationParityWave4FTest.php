<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

/**
 * @return list<string>
 */
function w4fPreExistingStubs(): array
{
    return [
        'add_edition_columns_to_form_base_tables.php.stub',
        'create_form_autosaves_table.php.stub',
        'create_form_bot_detection_stats_table.php.stub',
        'create_form_capacity_claims_table.php.stub',
        'create_form_capacity_pools_table.php.stub',
        'create_form_consent_snapshots_table.php.stub',
        'create_form_deferred_submissions_table.php.stub',
        'create_form_destination_connections_table.php.stub',
        'create_form_destination_endpoints_table.php.stub',
        'create_form_draft_handoffs_table.php.stub',
        'create_form_drafts_table.php.stub',
        'create_form_dsr_requests_table.php.stub',
        'create_form_field_access_logs_table.php.stub',
        'create_form_guest_resumes_table.php.stub',
        'create_form_idempotency_records_table.php.stub',
        'create_form_invitations_table.php.stub',
        'create_form_legal_holds_table.php.stub',
        'create_form_notification_logs_table.php.stub',
        'create_form_notification_suppressions_table.php.stub',
        'create_form_partial_submissions_table.php.stub',
        'create_form_payment_events_table.php.stub',
        'create_form_payments_table.php.stub',
        'create_form_quiz_attempts_table.php.stub',
        'create_form_quota_counters_table.php.stub',
        'create_form_retention_actions_table.php.stub',
        'create_form_retention_runs_table.php.stub',
        'create_form_review_comments_table.php.stub',
        'create_form_revisions_table.php.stub',
        'create_form_schema_definitions_table.php.stub',
        'create_form_schema_versions_table.php.stub',
        'create_form_subject_index_table.php.stub',
        'create_form_submission_claims_table.php.stub',
        'create_form_submissions_table.php.stub',
        'create_form_telemetry_table.php.stub',
        'create_form_temp_uploads_table.php.stub',
        'create_form_templates_table.php.stub',
        'create_form_timed_sessions_table.php.stub',
        'create_form_upload_sessions_table.php.stub',
        'create_form_verifications_table.php.stub',
        'create_form_webhook_deliveries_table.php.stub',
        'create_form_webhook_delivery_attempts_table.php.stub',
    ];
}

/**
 * @return list<array{demo: string, stub: string, table: string}>
 */
function w4fNewWave4FMigrations(): array
{
    return [
        ['demo' => '2026_12_21_000037_create_form_submission_transitions_table.php', 'stub' => 'create_form_submission_transitions_table.php.stub', 'table' => 'form_submission_transitions'],
        ['demo' => '2026_12_21_000038_create_form_submission_approvals_table.php', 'stub' => 'create_form_submission_approvals_table.php.stub', 'table' => 'form_submission_approvals'],
        ['demo' => '2026_12_21_000039_create_form_submission_exports_table.php', 'stub' => 'create_form_submission_exports_table.php.stub', 'table' => 'form_submission_exports'],
        ['demo' => '2026_12_21_000040_create_form_draft_reminders_table.php', 'stub' => 'create_form_draft_reminders_table.php.stub', 'table' => 'form_draft_reminders'],
        ['demo' => '2026_12_21_000041_create_form_generated_documents_table.php', 'stub' => 'create_form_generated_documents_table.php.stub', 'table' => 'form_generated_documents'],
        ['demo' => '2026_12_21_000042_create_form_signing_envelopes_table.php', 'stub' => 'create_form_signing_envelopes_table.php.stub', 'table' => 'form_signing_envelopes'],
        ['demo' => '2026_12_21_000043_create_form_signing_signers_table.php', 'stub' => 'create_form_signing_signers_table.php.stub', 'table' => 'form_signing_signers'],
        ['demo' => '2026_12_21_000044_create_form_signing_events_table.php', 'stub' => 'create_form_signing_events_table.php.stub', 'table' => 'form_signing_events'],
        ['demo' => '2026_12_21_000045_create_form_filter_presets_table.php', 'stub' => 'create_form_filter_presets_table.php.stub', 'table' => 'form_filter_presets'],
        ['demo' => '2026_12_21_000046_create_form_filter_preset_defaults_table.php', 'stub' => 'create_form_filter_preset_defaults_table.php.stub', 'table' => 'form_filter_preset_defaults'],
        ['demo' => '2026_12_21_000047_create_form_translations_table.php', 'stub' => 'create_form_translations_table.php.stub', 'table' => 'form_translations'],
        ['demo' => '2026_12_21_000048_create_form_field_metrics_daily_table.php', 'stub' => 'create_form_field_metrics_daily_table.php.stub', 'table' => 'form_field_metrics_daily'],
        ['demo' => '2026_12_21_000049_create_form_funnel_metrics_daily_table.php', 'stub' => 'create_form_funnel_metrics_daily_table.php.stub', 'table' => 'form_funnel_metrics_daily'],
        ['demo' => '2026_12_21_000050_create_form_ai_runs_table.php', 'stub' => 'create_form_ai_runs_table.php.stub', 'table' => 'form_ai_runs'],
    ];
}

/**
 * @return list<array{demo: string, stub: string, indexes: list<array{table: string, name: string}>}>
 */
function w4fAdditiveIndexMigrations(): array
{
    return [
        [
            'demo' => '2026_12_23_000051_add_wave4f_performance_indexes.php',
            'stub' => 'add_wave4f_performance_indexes.php.stub',
            'indexes' => [
                ['table' => 'form_signing_signers', 'name' => 'fb_ss_status_notified_idx'],
                ['table' => 'form_ai_runs', 'name' => 'fb_ai_runs_created_at_idx'],
                ['table' => 'form_idempotency_records', 'name' => 'fb_idem_token_tenant_form_idx'],
            ],
        ],
    ];
}

it('preserves all 41 pre-existing stubs and keeps total stub count at 56', function (): void {
    $stubsDir = __DIR__.'/../../../database/migrations';
    $preExisting = w4fPreExistingStubs();
    $newMigrations = w4fNewWave4FMigrations();
    $indexMigrations = w4fAdditiveIndexMigrations();

    expect($preExisting)->toHaveCount(41)
        ->and($newMigrations)->toHaveCount(14)
        ->and($indexMigrations)->toHaveCount(1);

    foreach ($preExisting as $stub) {
        expect(is_file($stubsDir.'/'.$stub))->toBeTrue("Missing pre-existing stub [{$stub}].");
    }

    $allFiles = glob($stubsDir.'/*.stub');
    expect($allFiles)->toBeArray()->toHaveCount(56);
});

it('matches all 14 Wave 4F stubs and the additive 000051 index stub byte-for-byte with demo/database/migrations and forbids tenant_scope', function (): void {
    $stubsDir = __DIR__.'/../../../database/migrations';
    $demoDir = __DIR__.'/../../../demo/database/migrations';

    $entries = [
        ...w4fNewWave4FMigrations(),
        ...w4fAdditiveIndexMigrations(),
    ];

    foreach ($entries as $entry) {
        $stubPath = $stubsDir.'/'.$entry['stub'];
        $demoPath = $demoDir.'/'.$entry['demo'];

        expect(is_file($stubPath))->toBeTrue("Missing package stub [{$entry['stub']}].")
            ->and(is_file($demoPath))->toBeTrue("Missing demo migration [{$entry['demo']}].");

        $stubHash = hash_file('sha256', $stubPath);
        $demoHash = hash_file('sha256', $demoPath);
        expect($stubHash)->toBe($demoHash, "SHA-256 mismatch between {$entry['stub']} and {$entry['demo']}.");

        $contents = (string) file_get_contents($stubPath);
        expect($contents)->not->toContain('tenant_scope', "Forbidden tenant_scope column found in {$entry['stub']}.");
    }
});

it('supports SQLite up(), down(), and re-up() reversibility across all 14 Wave 4F tables with no tenant_scope column', function (): void {
    $stubsDir = __DIR__.'/../../../database/migrations';
    $migrations = w4fNewWave4FMigrations();

    // Ensure clean slate if a prior test loaded any subset.
    foreach (array_reverse($migrations) as $entry) {
        if (Schema::hasTable($entry['table'])) {
            $instance = require $stubsDir.'/'.$entry['stub'];
            $instance->down();
        }
    }

    // 1. up() in strict FK order.
    foreach ($migrations as $entry) {
        $instance = require $stubsDir.'/'.$entry['stub'];
        $instance->up();

        expect(Schema::hasTable($entry['table']))->toBeTrue("Table [{$entry['table']}] missing after up().");
        expect(Schema::hasColumn($entry['table'], 'tenant_scope'))->toBeFalse("Table [{$entry['table']}] must not contain tenant_scope.");
    }

    // 2. down() in reverse FK order.
    foreach (array_reverse($migrations) as $entry) {
        $instance = require $stubsDir.'/'.$entry['stub'];
        $instance->down();

        expect(Schema::hasTable($entry['table']))->toBeFalse("Table [{$entry['table']}] still exists after down().");
    }

    // 3. re-up() in strict FK order.
    foreach ($migrations as $entry) {
        $instance = require $stubsDir.'/'.$entry['stub'];
        $instance->up();

        expect(Schema::hasTable($entry['table']))->toBeTrue("Table [{$entry['table']}] missing after re-up().");
        expect(Schema::hasColumn($entry['table'], 'tenant_scope'))->toBeFalse();
    }
});

it('supports SQLite up(), down(), and re-up() reversibility for the additive 000051 Wave 4F performance indexes migration', function (): void {
    $stubsDir = __DIR__.'/../../../database/migrations';

    $prerequisites = [
        ['table' => 'form_signing_envelopes', 'stub' => 'create_form_signing_envelopes_table.php.stub'],
        ['table' => 'form_signing_signers', 'stub' => 'create_form_signing_signers_table.php.stub'],
        ['table' => 'form_ai_runs', 'stub' => 'create_form_ai_runs_table.php.stub'],
        ['table' => 'form_idempotency_records', 'stub' => 'create_form_idempotency_records_table.php.stub'],
    ];

    foreach ($prerequisites as $prereq) {
        if (! Schema::hasTable($prereq['table'])) {
            $migration = require $stubsDir.'/'.$prereq['stub'];
            $migration->up();
        }
    }

    foreach (w4fAdditiveIndexMigrations() as $entry) {
        $stubPath = $stubsDir.'/'.$entry['stub'];
        $expectedIndexes = $entry['indexes'];

        // Ensure clean slate if a prior test left any additive index in place.
        $hasAnyIndex = false;
        foreach ($expectedIndexes as $index) {
            if (Schema::hasIndex($index['table'], $index['name'])) {
                $hasAnyIndex = true;
                break;
            }
        }
        if ($hasAnyIndex) {
            $cleanup = require $stubPath;
            $cleanup->down();
        }

        // 1. up() creates all 3 additive indexes.
        $instance = require $stubPath;
        $instance->up();

        foreach ($expectedIndexes as $index) {
            expect(Schema::hasIndex($index['table'], $index['name']))
                ->toBeTrue("Index [{$index['name']}] on [{$index['table']}] missing after up().");
        }

        // 2. down() drops all 3 additive indexes.
        $instance = require $stubPath;
        $instance->down();

        foreach ($expectedIndexes as $index) {
            expect(Schema::hasIndex($index['table'], $index['name']))
                ->toBeFalse("Index [{$index['name']}] on [{$index['table']}] still exists after down().");
        }

        // 3. re-up() recreates all 3 additive indexes.
        $instance = require $stubPath;
        $instance->up();

        foreach ($expectedIndexes as $index) {
            expect(Schema::hasIndex($index['table'], $index['name']))
                ->toBeTrue("Index [{$index['name']}] on [{$index['table']}] missing after re-up().");
        }
    }
});

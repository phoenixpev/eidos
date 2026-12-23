<?php

declare(strict_types=1);

use Eidos\Forms\Analytics\AnalyticsAggregator;
use Eidos\Forms\Analytics\AnalyticsQueryBuilder;
use Eidos\Forms\Models\FormFieldMetricDaily;
use Eidos\Forms\Models\FormFunnelMetricDaily;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function (): void {
    if (! Schema::hasTable('form_field_metrics_daily')) {
        $fieldMigration = require __DIR__.'/../../../database/migrations/create_form_field_metrics_daily_table.php.stub';
        $fieldMigration->up();
    }
    if (! Schema::hasTable('form_funnel_metrics_daily')) {
        $funnelMigration = require __DIR__.'/../../../database/migrations/create_form_funnel_metrics_daily_table.php.stub';
        $funnelMigration->up();
    }

    config()->set('form-builder.analytics.enabled', true);
});

function insertW4FTelemetry(array $overrides): void
{
    DB::table('form_telemetry')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => 'tenant-a',
        'form_key' => 'signup',
        'form_version' => 1,
        'event_type' => 'field_focus',
        'step_name' => null,
        'field_path' => 'email',
        'rule_name' => null,
        'duration_ms' => null,
        'session_hash' => 'sess-1',
        'occurred_at' => '2026-06-15 10:00:00',
        ...$overrides,
    ]);
}

it('idempotently upserts daily aggregates by scope_hash, joins experiment_exposed, and excludes bot-flagged sessions', function (): void {
    // Session 1: exposed to variant v2, viewed, started, focused/blurred, submitted.
    insertW4FTelemetry(['event_type' => 'experiment_exposed', 'field_path' => 'checkout_exp', 'rule_name' => 'v2', 'session_hash' => 's1']);
    insertW4FTelemetry(['event_type' => 'form_viewed', 'field_path' => null, 'session_hash' => 's1']);
    insertW4FTelemetry(['event_type' => 'form_started', 'field_path' => null, 'session_hash' => 's1']);
    insertW4FTelemetry(['event_type' => 'field_focus', 'field_path' => 'email', 'session_hash' => 's1']);
    insertW4FTelemetry(['event_type' => 'field_blur', 'field_path' => 'email', 'duration_ms' => 1500, 'session_hash' => 's1']);
    insertW4FTelemetry(['event_type' => 'submit_succeeded', 'field_path' => null, 'duration_ms' => 5000, 'session_hash' => 's1']);

    // Session 2: bot-flagged -> excluded from aggregates.
    insertW4FTelemetry(['event_type' => 'bot_flagged', 'field_path' => null, 'session_hash' => 'bot-1']);
    insertW4FTelemetry(['event_type' => 'field_focus', 'field_path' => 'email', 'session_hash' => 'bot-1']);

    $aggregator = new AnalyticsAggregator;
    $firstRun = $aggregator->aggregateDate('2026-06-15');
    $secondRun = $aggregator->aggregateDate('2026-06-15');

    expect($firstRun['fieldRows'])->toBe(2); // overall + (checkout_exp, v2)
    expect($secondRun['fieldRows'])->toBe(2);
    expect(FormFieldMetricDaily::query()->count())->toBe(2); // idempotent upsert on scope_hash
    expect(FormFunnelMetricDaily::query()->count())->toBe(2);

    $overallField = FormFieldMetricDaily::query()
        ->where('experiment_key', '')
        ->where('variant', '')
        ->firstOrFail();
    expect($overallField->sessions)->toBe(1);
    expect($overallField->focus_count)->toBe(1);
    expect($overallField->submitted_sessions)->toBe(1);
    expect($overallField->dwell_ms_total)->toBe(1500);

    $expField = FormFieldMetricDaily::query()
        ->where('experiment_key', 'checkout_exp')
        ->where('variant', 'v2')
        ->firstOrFail();
    expect($expField->sessions)->toBe(1);
});

it('suppresses cohorts below min_cohort_size (10) and neutralizes CSV formula injection cells', function (): void {
    config()->set('form-builder.analytics.min_cohort_size', 10);

    FormFieldMetricDaily::query()->create([
        'tenant_id' => 'tenant-a',
        'form_key' => 'signup',
        'form_version' => 1,
        'field_path' => '=cmd|calc!A0',
        'experiment_key' => '',
        'variant' => '',
        'date' => '2026-06-15',
        'sessions' => 9, // < 10 -> suppressed
        'focus_count' => 9,
        'changes' => 2,
        'errors_shown' => 1,
        'corrections' => 1,
        'abandoned_here' => 0,
        'blank_on_submit' => 0,
        'submitted_sessions' => 5,
        'dwell_ms_total' => 9000,
        'dwell_histogram' => [0, 0, 9, 0, 0, 0, 0, 0],
        'error_rules' => ['email' => 1],
    ]);

    FormFieldMetricDaily::query()->create([
        'tenant_id' => 'tenant-a',
        'form_key' => 'signup',
        'form_version' => 1,
        'field_path' => '+visible_field',
        'experiment_key' => '',
        'variant' => '',
        'date' => '2026-06-15',
        'sessions' => 10, // == 10 -> NOT suppressed
        'focus_count' => 10,
        'changes' => 5,
        'errors_shown' => 2,
        'corrections' => 2,
        'abandoned_here' => 1,
        'blank_on_submit' => 0,
        'submitted_sessions' => 8,
        'dwell_ms_total' => 10000,
        'dwell_histogram' => [0, 10, 0, 0, 0, 0, 0, 0],
        'error_rules' => ['required' => 2],
    ]);

    $builder = (new AnalyticsQueryBuilder('signup'))
        ->tenant('tenant-a')
        ->between(now()->setDate(2026, 6, 1), now()->setDate(2026, 6, 30));

    $metrics = $builder->fields()->keyBy('path');
    expect($metrics['=cmd|calc!A0']->suppressed)->toBeTrue();
    expect($metrics['=cmd|calc!A0']->sessions)->toBeNull();
    expect($metrics['+visible_field']->suppressed)->toBeFalse();
    expect($metrics['+visible_field']->sessions)->toBe(10);

    $csv = $builder->toCsv();
    expect($csv)->toContain("'=cmd|calc!A0");
    expect($csv)->toContain("'+visible_field");
    expect($csv)->toContain('true');
    expect($csv)->toContain('false');
    expect($csv)->toContain('—');
});

it('returns zeroed aggregate stats without writing rollups when form-builder.analytics.enabled is false', function (): void {
    config()->set('form-builder.analytics.enabled', false);

    insertW4FTelemetry(['event_type' => 'field_focus', 'session_hash' => 'disabled-s1']);

    $result = (new AnalyticsAggregator)->aggregateDate('2026-06-15');
    expect($result)->toBe([
        'date' => '2026-06-15',
        'fieldRows' => 0,
        'funnelRows' => 0,
    ]);
    expect(FormFieldMetricDaily::query()->count())->toBe(0)
        ->and(FormFunnelMetricDaily::query()->count())->toBe(0);
});

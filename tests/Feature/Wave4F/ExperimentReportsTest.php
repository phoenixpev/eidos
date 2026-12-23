<?php

declare(strict_types=1);

use Eidos\Forms\Experiments\ExperimentDefinition;
use Eidos\Forms\Experiments\ExperimentsManager;
use Eidos\Forms\Models\FormFunnelMetricDaily;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    if (! Schema::hasTable('form_field_metrics_daily')) {
        $fieldMigration = require __DIR__.'/../../../database/migrations/create_form_field_metrics_daily_table.php.stub';
        $fieldMigration->up();
    }
    if (! Schema::hasTable('form_funnel_metrics_daily')) {
        $funnelMigration = require __DIR__.'/../../../database/migrations/create_form_funnel_metrics_daily_table.php.stub';
        $funnelMigration->up();
    }
});

it('builds experiment reports with significance, SRM warning, and Bonferroni adjustment for 3 variants', function (): void {
    config()->set('form-builder.experiments.alpha', 0.05);
    config()->set('form-builder.experiments.srm_alpha', 0.001);

    foreach ([
        ['variant' => 'control', 'entered' => 500, 'completed' => 500, 'dropped' => 200],
        ['variant' => 'v2', 'entered' => 500, 'completed' => 500, 'dropped' => 275],
        ['variant' => 'v3', 'entered' => 500, 'completed' => 500, 'dropped' => 210],
    ] as $row) {
        FormFunnelMetricDaily::query()->create([
            'tenant_id' => 'tenant-a',
            'form_key' => 'pricing',
            'form_version' => 1,
            'experiment_key' => 'layout_test',
            'variant' => $row['variant'],
            'date' => '2026-06-10',
            'step' => FormFunnelMetricDaily::FORM_STEP,
            'position' => 0,
            'entered' => $row['entered'],
            'completed' => $row['completed'],
            'dropped' => $row['dropped'],
            'duration_histogram' => [0, 0, 500, 0, 0, 0, 0, 0],
        ]);
    }

    $definition = new ExperimentDefinition(
        key: 'layout_test',
        feature: 'pricing-layout',
        variants: ['control', 'v2', 'v3'],
        minSamplePerVariant: 400,
    );

    $report = app(ExperimentsManager::class)->report('layout_test')
        ->for('pricing')
        ->tenant('tenant-a')
        ->between(now()->setDate(2026, 6, 1), now()->setDate(2026, 6, 30))
        ->definition($definition)
        ->build();

    expect($report->srm['mismatch'])->toBeFalse();
    expect($report->comparisons)->toHaveCount(2);
    expect($report->comparisons[0]['treatment'])->toBe('v2');
    expect($report->comparisons[0]['adjustedAlpha'])->toBe(0.025);
    expect($report->comparisons[0]['significant'])->toBeTrue();
    expect($report->comparisons[1]['treatment'])->toBe('v3');
    expect($report->comparisons[1]['significant'])->toBeFalse();
});

it('suppresses significance claims when sample ratio mismatch is detected', function (): void {
    foreach ([
        ['variant' => 'control', 'entered' => 1000, 'completed' => 1000, 'dropped' => 100],
        ['variant' => 'v2', 'entered' => 400, 'completed' => 400, 'dropped' => 300],
    ] as $row) {
        FormFunnelMetricDaily::query()->create([
            'tenant_id' => 'tenant-a',
            'form_key' => 'pricing',
            'form_version' => 1,
            'experiment_key' => 'srm_test',
            'variant' => $row['variant'],
            'date' => '2026-06-10',
            'step' => FormFunnelMetricDaily::FORM_STEP,
            'position' => 0,
            'entered' => $row['entered'],
            'completed' => $row['completed'],
            'dropped' => $row['dropped'],
            'duration_histogram' => [0, 0, 100, 0, 0, 0, 0, 0],
        ]);
    }

    $definition = new ExperimentDefinition(
        key: 'srm_test',
        feature: 'pricing-srm',
        variants: ['control', 'v2'],
        expectedSplit: ['control' => 0.5, 'v2' => 0.5],
        minSamplePerVariant: 100,
    );

    $report = app(ExperimentsManager::class)->report('srm_test')
        ->for('pricing')
        ->tenant('tenant-a')
        ->between(now()->setDate(2026, 6, 1), now()->setDate(2026, 6, 30))
        ->definition($definition)
        ->build();

    expect($report->srm['mismatch'])->toBeTrue();
    expect($report->comparison()['significant'])->toBeFalse();
    expect(implode(' ', $report->warnings))->toContain('Sample ratio mismatch');
});

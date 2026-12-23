<?php

declare(strict_types=1);

use Eidos\Forms\Experiments\ExperimentStatistics;

it('computes two-proportion z-test, p-value, and 95% confidence interval accurately', function (): void {
    $res = ExperimentStatistics::twoProportionZTest(200, 1000, 260, 1000, 0.05);

    expect($res['controlRate'])->toBe(0.2);
    expect($res['treatmentRate'])->toBe(0.26);
    expect(round((float) $res['diff'], 4))->toBe(0.06);
    expect(round((float) $res['z'], 3))->toBe(3.188);
    expect((float) $res['pValue'])->toBeLessThan(0.002)->toBeGreaterThan(0.001);
    expect($res['significant'])->toBeTrue();
    expect($res['ci95'])->not->toBeNull();
    expect($res['ci95'][0])->toBeGreaterThan(0.02)->toBeLessThan(0.03);
    expect($res['ci95'][1])->toBeGreaterThan(0.09)->toBeLessThan(0.10);

    // Zero trials return nulls safely without division by zero.
    $empty = ExperimentStatistics::twoProportionZTest(0, 0, 10, 100);
    expect($empty['z'])->toBeNull();
    expect($empty['pValue'])->toBeNull();
    expect($empty['ci95'])->toBeNull();
    expect($empty['significant'])->toBeFalse();
});

it('computes Wilson score 95% CI, SRM chi-square test, and Bonferroni adjustment', function (): void {
    $ci = ExperimentStatistics::proportionCi95(50, 100);
    expect($ci)->not->toBeNull();
    expect(round($ci[0], 3))->toBe(0.404);
    expect(round($ci[1], 3))->toBe(0.596);
    expect(ExperimentStatistics::proportionCi95(0, 0))->toBeNull();

    $balanced = ExperimentStatistics::sampleRatioMismatch(['a' => 505, 'b' => 495], ['a' => 0.5, 'b' => 0.5]);
    expect($balanced['df'])->toBe(1);
    expect($balanced['mismatch'])->toBeFalse();
    expect($balanced['pValue'])->toBeGreaterThan(0.5);

    $broken = ExperimentStatistics::sampleRatioMismatch(['a' => 600, 'b' => 400], ['a' => 0.5, 'b' => 0.5]);
    expect($broken['mismatch'])->toBeTrue();
    expect($broken['pValue'])->toBeLessThan(0.0001);

    expect(ExperimentStatistics::bonferroniAlpha(0.05, 1))->toBe(0.05);
    expect(ExperimentStatistics::bonferroniAlpha(0.05, 2))->toBe(0.025);
    expect(ExperimentStatistics::bonferroniAlpha(0.05, 0))->toBe(0.05);

    expect(round(ExperimentStatistics::normalCdf(0.0), 6))->toBe(0.5);
    expect(round(ExperimentStatistics::normalCdf(1.959963984540054), 3))->toBe(0.975);
});

<?php

declare(strict_types=1);

namespace Eidos\Forms\Experiments;

/**
 * Pure frequentist statistical engine for experiment reporting (E12 §7):
 * - Two-proportion z-test (pooled SE for test statistic, unpooled SE for 95% CI)
 * - Wilson score 95% confidence interval for individual variant rates
 * - Chi-square goodness-of-fit sample-ratio mismatch (SRM) test via regularized gamma Q(k/2, x/2)
 * - Bonferroni multiple-comparison alpha adjustment
 */
final class ExperimentStatistics
{
    private const Z_95 = 1.959963984540054;

    private const SQRT_2 = 1.4142135623730951;

    private const GAMMA_MAX_ITERATIONS = 200;

    private const GAMMA_EPSILON = 1e-12;

    /**
     * Two-sided two-proportion z-test comparing control ($x1 / $n1) vs treatment ($x2 / $n2).
     *
     * @return array{
     *     controlRate: float|null,
     *     treatmentRate: float|null,
     *     diff: float|null,
     *     z: float|null,
     *     pValue: float|null,
     *     ci95: array{0: float, 1: float}|null,
     *     significant: bool,
     * }
     */
    public static function twoProportionZTest(
        int $x1,
        int $n1,
        int $x2,
        int $n2,
        float $alpha = 0.05,
    ): array {
        if ($n1 <= 0 || $n2 <= 0) {
            return [
                'controlRate' => $n1 > 0 ? $x1 / $n1 : null,
                'treatmentRate' => $n2 > 0 ? $x2 / $n2 : null,
                'diff' => null,
                'z' => null,
                'pValue' => null,
                'ci95' => null,
                'significant' => false,
            ];
        }

        $safeX1 = max(0, min($n1, $x1));
        $safeX2 = max(0, min($n2, $x2));
        $p1 = $safeX1 / $n1;
        $p2 = $safeX2 / $n2;
        $diff = $p2 - $p1;

        $pooled = ($safeX1 + $safeX2) / ($n1 + $n2);
        $sePooled = sqrt($pooled * (1.0 - $pooled) * ((1.0 / $n1) + (1.0 / $n2)));

        if ($sePooled <= 0.0) {
            $z = 0.0;
            $pValue = 1.0;
        } else {
            $z = $diff / $sePooled;
            $pValue = max(0.0, min(1.0, 2.0 * (1.0 - self::normalCdf(abs($z)))));
        }

        $seUnpooled = sqrt((($p1 * (1.0 - $p1)) / $n1) + (($p2 * (1.0 - $p2)) / $n2));
        $margin = self::Z_95 * $seUnpooled;

        return [
            'controlRate' => $p1,
            'treatmentRate' => $p2,
            'diff' => $diff,
            'z' => $z,
            'pValue' => $pValue,
            'ci95' => [$diff - $margin, $diff + $margin],
            'significant' => $pValue < $alpha,
        ];
    }

    /**
     * Wilson score 95% confidence interval for a binomial proportion.
     *
     * @return array{0: float, 1: float}|null
     */
    public static function proportionCi95(int $successes, int $trials): ?array
    {
        if ($trials <= 0) {
            return null;
        }

        $x = max(0, min($trials, $successes));
        $p = $x / $trials;
        $z2 = self::Z_95 * self::Z_95;
        $denom = 1.0 + ($z2 / $trials);
        $center = ($p + ($z2 / (2.0 * $trials))) / $denom;
        $halfWidth = (self::Z_95 * sqrt((($p * (1.0 - $p)) + ($z2 / (4.0 * $trials))) / $trials)) / $denom;

        return [
            max(0.0, $center - $halfWidth),
            min(1.0, $center + $halfWidth),
        ];
    }

    /**
     * Chi-square goodness-of-fit test detecting sample-ratio mismatch (SRM).
     *
     * @param  array<string, int>  $observedViews
     * @param  array<string, float>  $expectedSplit
     * @return array{chiSquare: float, df: int, pValue: float, mismatch: bool}
     */
    public static function sampleRatioMismatch(
        array $observedViews,
        array $expectedSplit,
        float $srmAlpha = 0.001,
    ): array {
        $keys = array_keys($expectedSplit);
        if (count($keys) < 2) {
            return ['chiSquare' => 0.0, 'df' => 0, 'pValue' => 1.0, 'mismatch' => false];
        }

        $totalWeight = 0.0;
        foreach ($keys as $key) {
            $weight = (float) $expectedSplit[$key];
            if ($weight > 0.0) {
                $totalWeight += $weight;
            }
        }

        if ($totalWeight <= 0.0) {
            return ['chiSquare' => 0.0, 'df' => 0, 'pValue' => 1.0, 'mismatch' => false];
        }

        $totalObserved = 0;
        foreach ($keys as $key) {
            $totalObserved += max(0, $observedViews[$key] ?? 0);
        }

        if ($totalObserved <= 0) {
            return ['chiSquare' => 0.0, 'df' => count($keys) - 1, 'pValue' => 1.0, 'mismatch' => false];
        }

        $chiSquare = 0.0;
        foreach ($keys as $key) {
            $weight = max(0.0, (float) $expectedSplit[$key]);
            if ($weight <= 0.0) {
                continue;
            }

            $expected = $totalObserved * ($weight / $totalWeight);
            $observed = max(0, $observedViews[$key] ?? 0);
            $delta = $observed - $expected;
            $chiSquare += ($delta * $delta) / $expected;
        }

        $df = count($keys) - 1;
        $pValue = self::chiSquareUpperTail($chiSquare, $df);

        return [
            'chiSquare' => $chiSquare,
            'df' => $df,
            'pValue' => $pValue,
            'mismatch' => $pValue < $srmAlpha,
        ];
    }

    /**
     * Bonferroni-adjusted alpha for pairwise comparisons against control.
     */
    public static function bonferroniAlpha(float $alpha, int $comparisonCount): float
    {
        return $alpha / max(1, $comparisonCount);
    }

    /**
     * Standard normal cumulative distribution function Φ(z).
     */
    public static function normalCdf(float $z): float
    {
        return 0.5 * (1.0 + self::erf($z / self::SQRT_2));
    }

    /**
     * Upper-tail chi-square p-value: P(X >= chiSquare) = Q(df / 2, chiSquare / 2).
     */
    public static function chiSquareUpperTail(float $chiSquare, int $df): float
    {
        if ($df <= 0 || $chiSquare <= 0.0) {
            return 1.0;
        }

        $a = $df / 2.0;
        $x = $chiSquare / 2.0;

        return max(0.0, min(1.0, self::regularizedGammaQ($a, $x)));
    }

    /**
     * Error function via Abramowitz & Stegun 7.1.26 (max error <= 1.5e-7).
     */
    private static function erf(float $x): float
    {
        $sign = $x < 0.0 ? -1.0 : 1.0;
        $absX = abs($x);

        $t = 1.0 / (1.0 + (0.3275911 * $absX));
        $poly = (((((1.061405429 * $t) - 1.453152027) * $t) + 1.421413741) * $t - 0.284496736) * $t + 0.254829592;
        $approx = 1.0 - ($poly * $t * exp(-$absX * $absX));

        return $sign * $approx;
    }

    private static function regularizedGammaQ(float $a, float $x): float
    {
        if ($x < $a + 1.0) {
            return 1.0 - self::gammaSeriesP($a, $x);
        }

        return self::gammaContinuedFractionQ($a, $x);
    }

    private static function gammaSeriesP(float $a, float $x): float
    {
        $lnGammaA = self::logGamma($a);
        $ap = $a;
        $sum = 1.0 / $a;
        $del = $sum;

        for ($n = 1; $n <= self::GAMMA_MAX_ITERATIONS; $n++) {
            $ap += 1.0;
            $del *= $x / $ap;
            $sum += $del;
            if (abs($del) < abs($sum) * self::GAMMA_EPSILON) {
                break;
            }
        }

        return $sum * exp(-$x + ($a * log($x)) - $lnGammaA);
    }

    private static function gammaContinuedFractionQ(float $a, float $x): float
    {
        $lnGammaA = self::logGamma($a);
        $fpMin = 1e-30;

        $b = $x + 1.0 - $a;
        $c = 1.0 / $fpMin;
        $d = abs($b) < $fpMin ? 1.0 / $fpMin : 1.0 / $b;
        $h = $d;

        for ($i = 1; $i <= self::GAMMA_MAX_ITERATIONS; $i++) {
            $an = -$i * ($i - $a);
            $b += 2.0;

            $d = ($an * $d) + $b;
            if (abs($d) < $fpMin) {
                $d = $fpMin;
            }

            $c = $b + ($an / $c);
            if (abs($c) < $fpMin) {
                $c = $fpMin;
            }

            $d = 1.0 / $d;
            $del = $d * $c;
            $h *= $del;

            if (abs($del - 1.0) < self::GAMMA_EPSILON) {
                break;
            }
        }

        return exp(-$x + ($a * log($x)) - $lnGammaA) * $h;
    }

    /**
     * Lanczos approximation to ln(Γ(x)) for x > 0.
     */
    private static function logGamma(float $x): float
    {
        $coefficients = [
            76.18009172947146,
            -86.50532032941677,
            24.01409824083091,
            -1.231739572450155,
            0.001208650973866179,
            -0.000005395239384953,
        ];

        $y = $x;
        $tmp = $x + 5.5;
        $tmp -= ($x + 0.5) * log($tmp);
        $ser = 1.000000000190015;

        foreach ($coefficients as $coef) {
            $y += 1.0;
            $ser += $coef / $y;
        }

        return -$tmp + log((2.5066282746310005 * $ser) / $x);
    }
}

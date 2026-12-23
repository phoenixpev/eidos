<script setup lang="ts">
import { computed } from 'vue';
import type { ExperimentFieldErrorDelta, ExperimentReport } from '../../types/analytics';

interface LegacyExperimentFieldErrorDelta {
    path: string;
    label: string;
    controlRate: number | null;
    treatmentRate: number | null;
    delta: number | null;
    suppressed?: boolean;
}

type FieldErrorDeltaInput = ExperimentFieldErrorDelta | LegacyExperimentFieldErrorDelta;

interface ExperimentReportInput {
    key: string;
    formKey: string;
    variants: ExperimentReport['variants'];
    comparisons: ExperimentReport['comparisons'];
    funnelByVariant: ExperimentReport['funnelByVariant'];
    srm: ExperimentReport['srm'];
    fieldErrorDeltas?: FieldErrorDeltaInput[];
}

const props = defineProps<{
    report: ExperimentReportInput;
}>();

const integerFormatter = new Intl.NumberFormat(undefined, { maximumFractionDigits: 0 });
const percentFormatter = new Intl.NumberFormat(undefined, {
    style: 'percent',
    maximumFractionDigits: 1,
});
const signedPercentFormatter = new Intl.NumberFormat(undefined, {
    style: 'percent',
    maximumFractionDigits: 1,
    signDisplay: 'exceptZero',
});

const hasSignificantResult = computed<boolean>(
    () =>
        !props.report.srm.mismatch &&
        props.report.comparisons.some((comp) => comp.significant),
);

const allWarnings = computed<string[]>(() => {
    const unique = new Set<string>([
        'Peeking: repeated looks inflate false positives, so decide sample size in advance.',
        'Novelty effects may temporarily lift or depress engagement with a new variant.',
        'Consent filtering may bias the measured population.',
    ]);
    if (props.report.variants.length > 2) {
        unique.add('Multiple comparisons detected: pairwise results use a Bonferroni-adjusted alpha.');
    }
    for (const comp of props.report.comparisons) {
        for (const warn of comp.warnings) {
            unique.add(warn);
        }
    }
    return [...unique];
});

function normalizeErrorDelta(entry: FieldErrorDeltaInput): ExperimentFieldErrorDelta {
    if ('controlErrorRate' in entry) {
        return entry;
    }
    return {
        path: entry.path,
        label: entry.label,
        controlErrorRate: entry.controlRate,
        treatmentErrorRate: entry.treatmentRate,
        delta: entry.delta,
        suppressed: entry.suppressed,
    };
}

const topErrorDeltas = computed<ExperimentFieldErrorDelta[]>(() => {
    const list = (props.report.fieldErrorDeltas ?? []).map(normalizeErrorDelta);
    list.sort((a, b) => Math.abs(b.delta ?? 0) - Math.abs(a.delta ?? 0));
    return list.slice(0, 10);
});

function formatDuration(ms: number | null): string {
    if (ms === null) {
        return '—';
    }
    if (ms < 1000) {
        return `${Math.round(ms)} ms`;
    }
    const seconds = ms / 1000;
    if (seconds < 60) {
        return `${seconds.toFixed(1)} s`;
    }
    return `${Math.floor(seconds / 60)}m ${Math.round(seconds % 60)}s`;
}

function formatCi(ci: [number, number] | null): string {
    if (!ci) {
        return '—';
    }
    return `${percentFormatter.format(ci[0])} to ${percentFormatter.format(ci[1])}`;
}
</script>

<template>
    <div data-slot="experiment-report" class="space-y-6 text-fb-foreground">
        <div
            v-if="props.report.srm.mismatch"
            role="alert"
            class="rounded-[var(--radius-fb-card)] border border-fb-danger/50 bg-fb-danger/10 p-4 text-sm font-medium text-fb-danger"
        >
            Sample ratio mismatch — assignment or tracking may be broken; do not trust results.
            (p = {{ props.report.srm.pValue.toFixed(4) }})
        </div>

        <div
            role="status"
            class="rounded-[var(--radius-fb-card)] border p-4 text-sm"
            :class="
                hasSignificantResult
                    ? 'border-fb-success/40 bg-fb-success/10 text-fb-foreground'
                    : 'border-fb-warning/50 bg-fb-warning/10 text-fb-foreground'
            "
        >
            <p class="font-semibold">
                {{
                    hasSignificantResult
                        ? 'Statistically significant at 95%'
                        : 'Directional only'
                }}
            </p>
        </div>

        <aside
            role="note"
            aria-label="Statistical caveats"
            class="space-y-1.5 rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted p-4 text-xs text-fb-muted"
        >
            <p class="font-semibold text-fb-foreground">Interpretation warnings</p>
            <ul class="list-disc space-y-1 ps-4">
                <li v-for="(warning, idx) in allWarnings" :key="`w-${idx}`">{{ warning }}</li>
            </ul>
        </aside>

        <section class="space-y-2" aria-label="Variant comparison">
            <h2 class="text-base font-semibold">Variants</h2>
            <div class="overflow-x-auto rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface">
                <table class="min-w-full border-collapse text-start text-sm">
                    <caption class="sr-only">Experiment variant metrics</caption>
                    <thead class="border-b border-fb-border-subtle bg-fb-surface-muted text-xs font-semibold uppercase tracking-wide text-fb-muted">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-start">Variant</th>
                            <th scope="col" class="px-4 py-3 text-end">Views</th>
                            <th scope="col" class="px-4 py-3 text-end">Starts</th>
                            <th scope="col" class="px-4 py-3 text-end">Submissions</th>
                            <th scope="col" class="px-4 py-3 text-end">Completion rate</th>
                            <th scope="col" class="px-4 py-3 text-start">95% CI</th>
                            <th scope="col" class="px-4 py-3 text-end">Median time</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-fb-border-subtle">
                        <tr v-for="variant in props.report.variants" :key="variant.variant">
                            <th scope="row" class="px-4 py-3 text-start font-medium">{{ variant.variant }}</th>
                            <td class="px-4 py-3 text-end tabular-nums">{{ integerFormatter.format(variant.views) }}</td>
                            <td class="px-4 py-3 text-end tabular-nums">{{ integerFormatter.format(variant.starts) }}</td>
                            <td class="px-4 py-3 text-end tabular-nums">{{ integerFormatter.format(variant.submissions) }}</td>
                            <td class="px-4 py-3 text-end tabular-nums">
                                {{ variant.completionRate !== null ? percentFormatter.format(variant.completionRate) : '—' }}
                            </td>
                            <td class="px-4 py-3 text-xs text-fb-muted tabular-nums">{{ formatCi(variant.ci95) }}</td>
                            <td class="px-4 py-3 text-end tabular-nums">{{ formatDuration(variant.medianCompletionMs) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section
            v-for="(steps, variantKey) in props.report.funnelByVariant"
            :key="variantKey"
            class="space-y-2"
            :aria-label="`Drop-off funnel for variant ${variantKey}`"
        >
            <h2 class="text-sm font-semibold">Step drop-off — {{ variantKey }}</h2>
            <div class="overflow-x-auto rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface">
                <table class="min-w-full border-collapse text-start text-sm">
                    <caption class="sr-only">Step drop-off for variant {{ variantKey }}</caption>
                    <thead class="border-b border-fb-border-subtle bg-fb-surface-muted text-xs font-semibold uppercase tracking-wide text-fb-muted">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 text-start">Step</th>
                            <th scope="col" class="px-4 py-2.5 text-end">Entered</th>
                            <th scope="col" class="px-4 py-2.5 text-end">Dropped</th>
                            <th scope="col" class="px-4 py-2.5 text-end">Drop rate</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-fb-border-subtle">
                        <tr v-for="step in steps" :key="`${variantKey}-${step.step}`">
                            <th scope="row" class="px-4 py-2.5 text-start font-medium">{{ step.label }}</th>
                            <td class="px-4 py-2.5 text-end tabular-nums">
                                {{ step.suppressed || step.entered === null ? '—' : integerFormatter.format(step.entered) }}
                            </td>
                            <td class="px-4 py-2.5 text-end tabular-nums">
                                {{ step.suppressed || step.dropped === null ? '—' : integerFormatter.format(step.dropped) }}
                            </td>
                            <td class="px-4 py-2.5 text-end tabular-nums">
                                {{ step.suppressed || step.dropRate === null ? '—' : percentFormatter.format(step.dropRate) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section v-if="topErrorDeltas.length > 0" class="space-y-2" aria-label="Field error rate deltas">
            <h2 class="text-base font-semibold">Top field error-rate deltas</h2>
            <div class="overflow-x-auto rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface">
                <table class="min-w-full border-collapse text-start text-sm">
                    <caption class="sr-only">Top 10 field error-rate deltas between variants</caption>
                    <thead class="border-b border-fb-border-subtle bg-fb-surface-muted text-xs font-semibold uppercase tracking-wide text-fb-muted">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 text-start">Field</th>
                            <th scope="col" class="px-4 py-2.5 text-end">Control</th>
                            <th scope="col" class="px-4 py-2.5 text-end">Treatment</th>
                            <th scope="col" class="px-4 py-2.5 text-end">Delta</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-fb-border-subtle">
                        <tr v-for="delta in topErrorDeltas" :key="delta.path">
                            <th scope="row" class="px-4 py-2.5 text-start font-medium">{{ delta.label }}</th>
                            <td class="px-4 py-2.5 text-end tabular-nums">
                                {{ delta.suppressed || delta.controlErrorRate === null ? '—' : percentFormatter.format(delta.controlErrorRate) }}
                            </td>
                            <td class="px-4 py-2.5 text-end tabular-nums">
                                {{ delta.suppressed || delta.treatmentErrorRate === null ? '—' : percentFormatter.format(delta.treatmentErrorRate) }}
                            </td>
                            <td class="px-4 py-2.5 text-end font-medium tabular-nums">
                                <span v-if="delta.suppressed || delta.delta === null" tabindex="0" title="Not enough data" aria-label="Not enough data" class="text-fb-muted">—</span>
                                <span v-else>{{ signedPercentFormatter.format(delta.delta) }}</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>

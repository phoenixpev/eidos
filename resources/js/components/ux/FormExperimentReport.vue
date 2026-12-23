<script setup lang="ts">
import { computed } from 'vue';
import type { ExperimentReport } from '../../types/ux';

const { report } = defineProps<{
    report: ExperimentReport;
}>();

const intFmt = new Intl.NumberFormat();
const pctFmt = new Intl.NumberFormat(undefined, {
    style: 'percent',
    maximumFractionDigits: 1,
});
const deltaFmt = new Intl.NumberFormat(undefined, {
    style: 'percent',
    maximumFractionDigits: 1,
    signDisplay: 'exceptZero',
});

const hasSignificant = computed<boolean>(() =>
    report.comparisons.some((comp) => comp.significant),
);

const allWarnings = computed<string[]>(() => {
    const out = new Set<string>();
    if (report.srm.mismatch) {
        out.add(
            'Sample ratio mismatch — assignment or tracking may be broken; do not trust results.',
        );
    }
    for (const comp of report.comparisons) {
        for (const warning of comp.warnings) {
            out.add(warning);
        }
    }
    return Array.from(out);
});

function formatInt(val: number): string {
    return intFmt.format(val);
}

function formatPct(val: number | null): string {
    return val === null || !Number.isFinite(val) ? '—' : pctFmt.format(val);
}

function formatDelta(val: number | null): string {
    if (val === null || !Number.isFinite(val)) {
        return '—';
    }
    return deltaFmt.format(val);
}

function formatCi(ci: [number, number] | null): string {
    if (!ci) {
        return '—';
    }
    return `${formatPct(ci[0])} to ${formatPct(ci[1])}`;
}

function formatDuration(ms: number | null): string {
    if (ms === null || !Number.isFinite(ms)) {
        return '—';
    }
    return ms < 1000 ? `${Math.round(ms)} ms` : `${(ms / 1000).toFixed(1)} s`;
}
</script>

<template>
    <div data-slot="experiment-report" class="space-y-6 text-start text-fb-foreground">
        <div class="space-y-2">
            <h2 class="text-lg font-semibold">Experiment report: {{ report.key }}</h2>
            <p class="text-xs text-fb-muted">Form: {{ report.formKey }}</p>

            <div
                class="rounded-[var(--radius-fb-input)] border px-4 py-3 text-sm font-medium"
                :class="
                    report.srm.mismatch
                        ? 'border-fb-danger bg-fb-danger/10'
                        : hasSignificant
                          ? 'border-fb-success bg-fb-success/10'
                          : 'border-fb-warning bg-fb-warning/10'
                "
            >
                <span v-if="report.variants.length < 2">Insufficient data</span>
                <span v-else-if="report.srm.mismatch">
                    Sample ratio mismatch detected (p = {{ report.srm.pValue.toFixed(4) }})
                </span>
                <span v-else-if="hasSignificant">
                    Statistically significant at 95%
                </span>
                <span v-else>
                    Directional only
                </span>
            </div>

            <div
                v-if="allWarnings.length > 0"
                role="note"
                class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface-muted/40 p-3 text-xs text-fb-foreground"
            >
                <p class="font-semibold">Interpretation notes</p>
                <ul class="mt-1 list-disc space-y-0.5 ps-5">
                    <li v-for="warning in allWarnings" :key="warning">
                        {{ warning }}
                    </li>
                </ul>
            </div>
        </div>

        <section class="space-y-2">
            <h3 class="text-base font-semibold">Variant comparison</h3>
            <div class="overflow-x-auto rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface">
                <table class="w-full border-collapse text-sm">
                    <thead class="bg-fb-surface-muted text-xs font-semibold">
                        <tr>
                            <th scope="col" class="px-3 py-2 text-start">Variant</th>
                            <th scope="col" class="px-3 py-2 text-start">Views</th>
                            <th scope="col" class="px-3 py-2 text-start">Starts</th>
                            <th scope="col" class="px-3 py-2 text-start">Submissions</th>
                            <th scope="col" class="px-3 py-2 text-start">Completion rate</th>
                            <th scope="col" class="px-3 py-2 text-start">95% CI</th>
                            <th scope="col" class="px-3 py-2 text-start">Median time (approx.)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-fb-border-subtle">
                        <tr v-for="variant in report.variants" :key="variant.variant">
                            <th scope="row" class="px-3 py-2 text-start font-medium">
                                {{ variant.variant }}
                            </th>
                            <td class="px-3 py-2 tabular-nums">{{ formatInt(variant.views) }}</td>
                            <td class="px-3 py-2 tabular-nums">{{ formatInt(variant.starts) }}</td>
                            <td class="px-3 py-2 tabular-nums">{{ formatInt(variant.submissions) }}</td>
                            <td class="px-3 py-2 tabular-nums">{{ formatPct(variant.completionRate) }}</td>
                            <td class="px-3 py-2 tabular-nums">{{ formatCi(variant.ci95) }}</td>
                            <td class="px-3 py-2 tabular-nums">{{ formatDuration(variant.medianCompletionMs) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section v-if="report.fieldErrorDeltas && report.fieldErrorDeltas.length > 0" class="space-y-2">
            <h3 class="text-base font-semibold">Field error-rate deltas</h3>
            <div class="overflow-x-auto rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface">
                <table class="w-full border-collapse text-sm">
                    <thead class="bg-fb-surface-muted text-xs font-semibold">
                        <tr>
                            <th scope="col" class="px-3 py-2 text-start">Field</th>
                            <th scope="col" class="px-3 py-2 text-start">Control</th>
                            <th scope="col" class="px-3 py-2 text-start">Treatment</th>
                            <th scope="col" class="px-3 py-2 text-start">Delta</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-fb-border-subtle">
                        <tr v-for="row in report.fieldErrorDeltas" :key="row.path">
                            <th scope="row" class="px-3 py-2 text-start font-medium">
                                {{ row.label }}
                            </th>
                            <td class="px-3 py-2 tabular-nums">{{ formatPct(row.controlRate) }}</td>
                            <td class="px-3 py-2 tabular-nums">{{ formatPct(row.treatmentRate) }}</td>
                            <td class="px-3 py-2 tabular-nums">
                                {{ formatDelta(row.delta) }}
                                <span v-if="row.delta !== null && row.delta !== 0" class="ms-1 text-xs text-fb-muted">
                                    ({{ row.delta > 0 ? 'higher' : 'lower' }})
                                </span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>

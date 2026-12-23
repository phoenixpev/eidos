<script setup lang="ts">
import { computed, shallowRef } from 'vue';
import { isSafeActionUrl } from '../../engine/http';
import type { FieldMetric, FormAnalyticsReport } from '../../types/ux';

type SortKey =
    | 'label'
    | 'sessions'
    | 'medianDwellMs'
    | 'p90DwellMs'
    | 'errorRate'
    | 'correctionRate'
    | 'abandonedHere';

const { report } = defineProps<{
    report: FormAnalyticsReport;
}>();

const sortKey = shallowRef<SortKey>('sessions');
const sortDir = shallowRef<'asc' | 'desc'>('desc');

const safeExportUrl = computed<string | null>(() =>
    isSafeActionUrl(report.exportCsvUrl) ? (report.exportCsvUrl ?? null) : null,
);

const numberFormatter = new Intl.NumberFormat();
const percentFormatter = new Intl.NumberFormat(undefined, {
    style: 'percent',
    maximumFractionDigits: 1,
});

function formatInt(val: number | null): string {
    return val === null || !Number.isFinite(val) ? '—' : numberFormatter.format(val);
}

function formatPercent(val: number | null): string {
    return val === null || !Number.isFinite(val) ? '—' : percentFormatter.format(val);
}

function formatDuration(ms: number | null): string {
    if (ms === null || !Number.isFinite(ms)) {
        return '—';
    }
    if (ms < 1000) {
        return `${Math.round(ms)} ms`;
    }
    return `${(ms / 1000).toFixed(1)} s`;
}

function toggleSort(key: SortKey): void {
    if (sortKey.value === key) {
        sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
        return;
    }
    sortKey.value = key;
    sortDir.value = key === 'label' ? 'asc' : 'desc';
}

function ariaSortFor(key: SortKey): 'ascending' | 'descending' | 'none' {
    if (sortKey.value !== key) {
        return 'none';
    }
    return sortDir.value === 'asc' ? 'ascending' : 'descending';
}

const sortedFields = computed<FieldMetric[]>(() => {
    const dir = sortDir.value === 'asc' ? 1 : -1;
    const key = sortKey.value;
    return [...report.fields].sort((a, b) => {
        if (key === 'label') {
            return a.label.localeCompare(b.label) * dir;
        }
        const av = a[key];
        const bv = b[key];
        if (av === null && bv === null) {
            return 0;
        }
        if (av === null) {
            return 1;
        }
        if (bv === null) {
            return -1;
        }
        return (av - bv) * dir;
    });
});

const maxEntered = computed<number>(() => {
    let max = 1;
    for (const step of report.funnel) {
        if (step.entered !== null && step.entered > max) {
            max = step.entered;
        }
    }
    return max;
});

function funnelBarWidth(entered: number | null): string {
    if (entered === null || entered <= 0) {
        return '0%';
    }
    return `${Math.min(100, Math.round((entered / maxEntered.value) * 100))}%`;
}
</script>

<template>
    <div data-slot="analytics-dashboard" class="space-y-6 text-start text-fb-foreground">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-lg font-semibold">Field analytics: {{ report.formKey }}</h2>
                <p class="text-xs text-fb-muted">
                    {{ report.from }} to {{ report.to }}
                    <span v-if="report.mergedVersions"> · Merged across versions</span>
                    <span v-else> · Version {{ report.version }}</span>
                </p>
            </div>
            <a
                v-if="safeExportUrl"
                :href="safeExportUrl"
                class="fb-touch-target inline-flex items-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-sm font-medium hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
            >
                Export CSV
            </a>
        </div>

        <dl class="grid grid-cols-2 gap-3 sm:grid-cols-5">
            <div class="rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-3">
                <dt class="text-xs font-medium text-fb-muted">Views</dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums">
                    {{ formatInt(report.summary.views) }}
                </dd>
            </div>
            <div class="rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-3">
                <dt class="text-xs font-medium text-fb-muted">Starts</dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums">
                    {{ formatInt(report.summary.starts) }}
                </dd>
            </div>
            <div class="rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-3">
                <dt class="text-xs font-medium text-fb-muted">Submissions</dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums">
                    {{ formatInt(report.summary.submissions) }}
                </dd>
            </div>
            <div class="rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-3">
                <dt class="text-xs font-medium text-fb-muted">Completion rate</dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums">
                    {{ formatPercent(report.summary.completionRate) }}
                </dd>
            </div>
            <div class="rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-3">
                <dt class="text-xs font-medium text-fb-muted">Median time (approx.)</dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums">
                    {{ formatDuration(report.summary.medianCompletionMs) }}
                </dd>
            </div>
        </dl>

        <section class="space-y-2">
            <h3 class="text-base font-semibold">Step funnel</h3>
            <div class="overflow-x-auto rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface">
                <table class="w-full border-collapse text-sm">
                    <thead class="bg-fb-surface-muted text-xs font-semibold">
                        <tr>
                            <th scope="col" class="px-3 py-2 text-start">Step</th>
                            <th scope="col" class="px-3 py-2 text-start">Entered</th>
                            <th scope="col" class="px-3 py-2 text-start">Completed</th>
                            <th scope="col" class="px-3 py-2 text-start">Drop rate</th>
                            <th scope="col" class="px-3 py-2 text-start">Median time (approx.)</th>
                            <th scope="col" class="w-40 px-3 py-2 text-start">Share</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-fb-border-subtle">
                        <tr v-for="step in report.funnel" :key="step.step">
                            <th scope="row" class="px-3 py-2 text-start font-medium">
                                {{ step.label }}
                            </th>
                            <td class="px-3 py-2 tabular-nums">
                                <span v-if="step.suppressed" title="Not enough data">
                                    —<span class="sr-only"> Not enough data</span>
                                </span>
                                <span v-else>{{ formatInt(step.entered) }}</span>
                            </td>
                            <td class="px-3 py-2 tabular-nums">
                                <span v-if="step.suppressed" title="Not enough data">
                                    —<span class="sr-only"> Not enough data</span>
                                </span>
                                <span v-else>{{ formatInt(step.completed) }}</span>
                            </td>
                            <td class="px-3 py-2 tabular-nums">
                                <span v-if="step.suppressed" title="Not enough data">
                                    —<span class="sr-only"> Not enough data</span>
                                </span>
                                <span v-else>{{ formatPercent(step.dropRate) }}</span>
                            </td>
                            <td class="px-3 py-2 tabular-nums">
                                <span v-if="step.suppressed" title="Not enough data">
                                    —<span class="sr-only"> Not enough data</span>
                                </span>
                                <span v-else>{{ formatDuration(step.medianMs) }}</span>
                            </td>
                            <td class="px-3 py-2">
                                <div role="presentation" class="h-2.5 w-full overflow-hidden rounded-full bg-fb-surface-muted">
                                    <div
                                        v-if="!step.suppressed"
                                        class="h-full rounded-full bg-fb-primary"
                                        :style="{ width: funnelBarWidth(step.entered) }"
                                    />
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="space-y-2">
            <h3 class="text-base font-semibold">Field metrics</h3>
            <div class="overflow-x-auto rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface">
                <table class="w-full border-collapse text-sm">
                    <thead class="bg-fb-surface-muted text-xs font-semibold">
                        <tr>
                            <th scope="col" :aria-sort="ariaSortFor('label')" class="px-3 py-2 text-start">
                                <button type="button" class="font-semibold hover:underline" @click="toggleSort('label')">
                                    Field
                                </button>
                            </th>
                            <th scope="col" :aria-sort="ariaSortFor('sessions')" class="px-3 py-2 text-start">
                                <button type="button" class="font-semibold hover:underline" @click="toggleSort('sessions')">
                                    Sessions
                                </button>
                            </th>
                            <th scope="col" :aria-sort="ariaSortFor('medianDwellMs')" class="px-3 py-2 text-start">
                                <button type="button" class="font-semibold hover:underline" @click="toggleSort('medianDwellMs')">
                                    Median dwell (approx.)
                                </button>
                            </th>
                            <th scope="col" :aria-sort="ariaSortFor('p90DwellMs')" class="px-3 py-2 text-start">
                                <button type="button" class="font-semibold hover:underline" @click="toggleSort('p90DwellMs')">
                                    p90 dwell (approx.)
                                </button>
                            </th>
                            <th scope="col" :aria-sort="ariaSortFor('errorRate')" class="px-3 py-2 text-start">
                                <button type="button" class="font-semibold hover:underline" @click="toggleSort('errorRate')">
                                    Error rate
                                </button>
                            </th>
                            <th scope="col" :aria-sort="ariaSortFor('correctionRate')" class="px-3 py-2 text-start">
                                <button type="button" class="font-semibold hover:underline" @click="toggleSort('correctionRate')">
                                    Correction rate
                                </button>
                            </th>
                            <th scope="col" :aria-sort="ariaSortFor('abandonedHere')" class="px-3 py-2 text-start">
                                <button type="button" class="font-semibold hover:underline" @click="toggleSort('abandonedHere')">
                                    Abandoned
                                </button>
                            </th>
                            <th scope="col" class="px-3 py-2 text-start">Top rules</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-fb-border-subtle">
                        <tr v-for="field in sortedFields" :key="field.path">
                            <th scope="row" class="px-3 py-2 text-start font-medium">
                                {{ field.label }}
                            </th>
                            <td class="px-3 py-2 tabular-nums">
                                <span v-if="field.suppressed" title="Not enough data">
                                    —<span class="sr-only"> Not enough data</span>
                                </span>
                                <span v-else>{{ formatInt(field.sessions) }}</span>
                            </td>
                            <td class="px-3 py-2 tabular-nums">
                                <span v-if="field.suppressed" title="Not enough data">
                                    —<span class="sr-only"> Not enough data</span>
                                </span>
                                <span v-else>{{ formatDuration(field.medianDwellMs) }}</span>
                            </td>
                            <td class="px-3 py-2 tabular-nums">
                                <span v-if="field.suppressed" title="Not enough data">
                                    —<span class="sr-only"> Not enough data</span>
                                </span>
                                <span v-else>{{ formatDuration(field.p90DwellMs) }}</span>
                            </td>
                            <td class="px-3 py-2 tabular-nums">
                                <span v-if="field.suppressed" title="Not enough data">
                                    —<span class="sr-only"> Not enough data</span>
                                </span>
                                <span v-else>{{ formatPercent(field.errorRate) }}</span>
                            </td>
                            <td class="px-3 py-2 tabular-nums">
                                <span v-if="field.suppressed" title="Not enough data">
                                    —<span class="sr-only"> Not enough data</span>
                                </span>
                                <span v-else>{{ formatPercent(field.correctionRate) }}</span>
                            </td>
                            <td class="px-3 py-2 tabular-nums">
                                <span v-if="field.suppressed" title="Not enough data">
                                    —<span class="sr-only"> Not enough data</span>
                                </span>
                                <span v-else>{{ formatInt(field.abandonedHere) }}</span>
                            </td>
                            <td class="px-3 py-2 text-xs text-fb-muted">
                                <span v-if="field.suppressed" title="Not enough data">
                                    —<span class="sr-only"> Not enough data</span>
                                </span>
                                <span v-else-if="field.topRules.length === 0">—</span>
                                <span v-else>
                                    {{ field.topRules.map((entry) => `${entry.rule} (${entry.count})`).join(', ') }}
                                </span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>

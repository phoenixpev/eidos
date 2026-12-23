<script setup lang="ts">
import { computed, shallowRef, useId } from 'vue';
import { sanitizeSameOriginUrl } from '../../engine/urlSafety';
import type {
    AnalyticsQueryParams,
    FieldMetric,
    FormAnalyticsReport,
} from '../../types/analytics';

type FieldSortKey =
    | 'label'
    | 'sessions'
    | 'medianDwellMs'
    | 'p90DwellMs'
    | 'errorRate'
    | 'correctionRate'
    | 'abandonedHere';

const props = withDefaults(
    defineProps<{
        report: FormAnalyticsReport;
        availableVersions?: number[];
        exportUrl?: string | null;
    }>(),
    {
        availableVersions: () => [],
        exportUrl: null,
    },
);

const emit = defineEmits<{
    'filter-change': [params: AnalyticsQueryParams];
}>();

const idBase = useId();
const sortKey = shallowRef<FieldSortKey>('abandonedHere');
const sortDir = shallowRef<'asc' | 'desc'>('desc');

const localFrom = shallowRef(props.report.from);
const localTo = shallowRef(props.report.to);
const localVersion = shallowRef<string>(String(props.report.version));
const localVariant = shallowRef<string>('');

const integerFormatter = new Intl.NumberFormat(undefined, { maximumFractionDigits: 0 });
const percentFormatter = new Intl.NumberFormat(undefined, {
    style: 'percent',
    maximumFractionDigits: 1,
});

const safeExportUrl = computed<string | null>(() =>
    props.exportUrl ? sanitizeSameOriginUrl(props.exportUrl) : null,
);

const maxFunnelEntered = computed<number>(() => {
    let max = 0;
    for (const step of props.report.funnel) {
        if (!step.suppressed && typeof step.entered === 'number' && step.entered > max) {
            max = step.entered;
        }
    }
    return max;
});

const sortedFields = computed<FieldMetric[]>(() => {
    const rows = [...props.report.fields];
    const key = sortKey.value;
    const factor = sortDir.value === 'asc' ? 1 : -1;

    rows.sort((a, b) => {
        if (key === 'label') {
            return a.label.localeCompare(b.label) * factor;
        }
        const av = a.suppressed ? null : a[key];
        const bv = b.suppressed ? null : b[key];
        if (av === null && bv === null) {
            return 0;
        }
        if (av === null) {
            return 1;
        }
        if (bv === null) {
            return -1;
        }
        return (av - bv) * factor;
    });
    return rows;
});

function toggleSort(key: FieldSortKey): void {
    if (sortKey.value === key) {
        sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    } else {
        sortKey.value = key;
        sortDir.value = key === 'label' ? 'asc' : 'desc';
    }
}

function getAriaSort(key: FieldSortKey): 'ascending' | 'descending' | 'none' {
    if (sortKey.value !== key) {
        return 'none';
    }
    return sortDir.value === 'asc' ? 'ascending' : 'descending';
}

function formatCount(value: number | null, suppressed: boolean): string {
    if (suppressed || value === null) {
        return '—';
    }
    return integerFormatter.format(value);
}

function formatPercent(value: number | null, suppressed: boolean): string {
    if (suppressed || value === null) {
        return '—';
    }
    return percentFormatter.format(value);
}

function formatDuration(ms: number | null, suppressed: boolean = false): string {
    if (suppressed || ms === null) {
        return '—';
    }
    if (ms < 1000) {
        return `${Math.round(ms)} ms`;
    }
    const seconds = ms / 1000;
    if (seconds < 60) {
        return `${seconds.toFixed(1)} s`;
    }
    const minutes = Math.floor(seconds / 60);
    const remSec = Math.round(seconds % 60);
    return `${minutes}m ${remSec}s`;
}

function barWidthPercent(entered: number | null, suppressed: boolean): string {
    if (suppressed || entered === null || maxFunnelEntered.value <= 0) {
        return '0%';
    }
    return `${Math.max(0, Math.min(100, Math.round((entered / maxFunnelEntered.value) * 100)))}%`;
}

function applyFilters(): void {
    emit('filter-change', {
        from: localFrom.value || undefined,
        to: localTo.value || undefined,
        version: localVersion.value ? Number(localVersion.value) : null,
        variant: localVariant.value || null,
    });
}
</script>

<template>
    <div data-slot="analytics-dashboard" class="space-y-6 text-fb-foreground">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <form
                class="flex flex-wrap items-end gap-3"
                aria-label="Analytics filters"
                @submit.prevent="applyFilters"
            >
                <div class="space-y-1">
                    <label :for="`${idBase}-from`" class="block text-xs font-medium text-fb-muted">From</label>
                    <input
                        :id="`${idBase}-from`"
                        v-model="localFrom"
                        type="date"
                        class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    />
                </div>
                <div class="space-y-1">
                    <label :for="`${idBase}-to`" class="block text-xs font-medium text-fb-muted">To</label>
                    <input
                        :id="`${idBase}-to`"
                        v-model="localTo"
                        type="date"
                        class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    />
                </div>
                <div v-if="props.availableVersions.length > 0" class="space-y-1">
                    <label :for="`${idBase}-version`" class="block text-xs font-medium text-fb-muted">Version</label>
                    <select
                        :id="`${idBase}-version`"
                        v-model="localVersion"
                        class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    >
                        <option v-for="ver in props.availableVersions" :key="ver" :value="String(ver)">
                            v{{ ver }}
                        </option>
                    </select>
                </div>
                <div v-if="props.report.variants && props.report.variants.length > 0" class="space-y-1">
                    <label :for="`${idBase}-variant`" class="block text-xs font-medium text-fb-muted">Variant</label>
                    <select
                        :id="`${idBase}-variant`"
                        v-model="localVariant"
                        class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    >
                        <option value="">All variants</option>
                        <option v-for="variant in props.report.variants" :key="variant" :value="variant">
                            {{ variant }}
                        </option>
                    </select>
                </div>
                <button
                    type="submit"
                    class="rounded-[var(--radius-fb-input)] bg-fb-primary px-3.5 py-1.5 text-sm font-medium text-fb-primary-foreground fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                >
                    Apply
                </button>
            </form>

            <a
                v-if="safeExportUrl"
                :href="safeExportUrl"
                class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3.5 py-1.5 text-sm font-medium fb-touch-target hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
            >
                Export CSV
            </a>
        </div>

        <section aria-label="Summary metrics" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <div class="rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-4">
                <p class="text-xs font-medium text-fb-muted">Views</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">
                    {{ integerFormatter.format(props.report.summary.views) }}
                </p>
            </div>
            <div class="rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-4">
                <p class="text-xs font-medium text-fb-muted">Starts</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">
                    {{ integerFormatter.format(props.report.summary.starts) }}
                </p>
            </div>
            <div class="rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-4">
                <p class="text-xs font-medium text-fb-muted">Submissions</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">
                    {{ integerFormatter.format(props.report.summary.submissions) }}
                </p>
            </div>
            <div class="rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-4">
                <p class="text-xs font-medium text-fb-muted">Completion rate</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">
                    {{
                        props.report.summary.completionRate !== null
                            ? percentFormatter.format(props.report.summary.completionRate)
                            : '—'
                    }}
                </p>
            </div>
            <div class="rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-4">
                <p class="text-xs font-medium text-fb-muted">Median completion</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">
                    {{ formatDuration(props.report.summary.medianCompletionMs) }}
                </p>
            </div>
        </section>

        <section class="space-y-2" aria-label="Step funnel">
            <h2 class="text-base font-semibold">Funnel</h2>
            <div class="overflow-x-auto rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface">
                <table class="min-w-full border-collapse text-start text-sm">
                    <caption class="sr-only">Form step completion funnel</caption>
                    <thead class="border-b border-fb-border-subtle bg-fb-surface-muted text-xs font-semibold uppercase tracking-wide text-fb-muted">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-start">Step</th>
                            <th scope="col" class="w-40 px-4 py-3 text-start">Progress</th>
                            <th scope="col" class="px-4 py-3 text-end">Entered</th>
                            <th scope="col" class="px-4 py-3 text-end">Completed</th>
                            <th scope="col" class="px-4 py-3 text-end">Dropped</th>
                            <th scope="col" class="px-4 py-3 text-end">Drop rate</th>
                            <th scope="col" class="px-4 py-3 text-end">Median time</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-fb-border-subtle">
                        <tr v-if="props.report.funnel.length === 0">
                            <td colspan="7" class="px-4 py-8 text-center text-fb-muted">
                                No funnel data available for this range.
                            </td>
                        </tr>
                        <tr v-for="step in props.report.funnel" :key="step.step">
                            <th scope="row" class="px-4 py-3 text-start font-medium">{{ step.label }}</th>
                            <td class="px-4 py-3">
                                <div role="presentation" class="h-2.5 w-full overflow-hidden rounded-full bg-fb-surface-muted">
                                    <div
                                        role="presentation"
                                        class="h-full rounded-full bg-fb-primary"
                                        :style="{ width: barWidthPercent(step.entered, step.suppressed) }"
                                    />
                                </div>
                            </td>
                            <td class="px-4 py-3 text-end tabular-nums">
                                <span
                                    v-if="step.suppressed || step.entered === null"
                                    tabindex="0"
                                    title="Not enough data"
                                    aria-label="Not enough data"
                                    class="cursor-help text-fb-muted"
                                >—<span class="sr-only"> Not enough data</span></span>
                                <span v-else>{{ formatCount(step.entered, false) }}</span>
                            </td>
                            <td class="px-4 py-3 text-end tabular-nums">
                                <span
                                    v-if="step.suppressed || step.completed === null"
                                    tabindex="0"
                                    title="Not enough data"
                                    aria-label="Not enough data"
                                    class="cursor-help text-fb-muted"
                                >—<span class="sr-only"> Not enough data</span></span>
                                <span v-else>{{ formatCount(step.completed, false) }}</span>
                            </td>
                            <td class="px-4 py-3 text-end tabular-nums">
                                <span
                                    v-if="step.suppressed || step.dropped === null"
                                    tabindex="0"
                                    title="Not enough data"
                                    aria-label="Not enough data"
                                    class="cursor-help text-fb-muted"
                                >—<span class="sr-only"> Not enough data</span></span>
                                <span v-else>{{ formatCount(step.dropped, false) }}</span>
                            </td>
                            <td class="px-4 py-3 text-end tabular-nums">
                                <span
                                    v-if="step.suppressed || step.dropRate === null"
                                    tabindex="0"
                                    title="Not enough data"
                                    aria-label="Not enough data"
                                    class="cursor-help text-fb-muted"
                                >—<span class="sr-only"> Not enough data</span></span>
                                <span v-else>{{ formatPercent(step.dropRate, false) }}</span>
                            </td>
                            <td class="px-4 py-3 text-end tabular-nums">
                                <span
                                    v-if="step.suppressed || step.medianMs === null"
                                    tabindex="0"
                                    title="Not enough data"
                                    aria-label="Not enough data"
                                    class="cursor-help text-fb-muted"
                                >—<span class="sr-only"> Not enough data</span></span>
                                <span v-else>{{ formatDuration(step.medianMs) }}</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="space-y-2" aria-label="Field metrics">
            <h2 class="text-base font-semibold">Field performance</h2>
            <div class="overflow-x-auto rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface">
                <table class="min-w-full border-collapse text-start text-sm">
                    <caption class="sr-only">Per-field dwell time, error rate, and abandonment metrics</caption>
                    <thead class="border-b border-fb-border-subtle bg-fb-surface-muted text-xs font-semibold uppercase tracking-wide text-fb-muted">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-start" :aria-sort="getAriaSort('label')">
                                <button type="button" class="inline-flex items-center gap-1 fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring" @click="toggleSort('label')">
                                    <span>Field</span>
                                    <span aria-hidden="true">{{ sortKey === 'label' ? (sortDir === 'asc' ? '▲' : '▼') : '↕' }}</span>
                                </button>
                            </th>
                            <th scope="col" class="px-4 py-3 text-end" :aria-sort="getAriaSort('sessions')">
                                <button type="button" class="inline-flex items-center gap-1 fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring" @click="toggleSort('sessions')">
                                    <span>Sessions</span>
                                    <span aria-hidden="true">{{ sortKey === 'sessions' ? (sortDir === 'asc' ? '▲' : '▼') : '↕' }}</span>
                                </button>
                            </th>
                            <th scope="col" class="px-4 py-3 text-end" :aria-sort="getAriaSort('medianDwellMs')">
                                <button type="button" class="inline-flex items-center gap-1 fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring" @click="toggleSort('medianDwellMs')">
                                    <span>Median dwell</span>
                                    <span aria-hidden="true">{{ sortKey === 'medianDwellMs' ? (sortDir === 'asc' ? '▲' : '▼') : '↕' }}</span>
                                </button>
                            </th>
                            <th scope="col" class="px-4 py-3 text-end" :aria-sort="getAriaSort('p90DwellMs')">
                                <button type="button" class="inline-flex items-center gap-1 fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring" @click="toggleSort('p90DwellMs')">
                                    <span>P90 dwell</span>
                                    <span aria-hidden="true">{{ sortKey === 'p90DwellMs' ? (sortDir === 'asc' ? '▲' : '▼') : '↕' }}</span>
                                </button>
                            </th>
                            <th scope="col" class="px-4 py-3 text-end" :aria-sort="getAriaSort('errorRate')">
                                <button type="button" class="inline-flex items-center gap-1 fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring" @click="toggleSort('errorRate')">
                                    <span>Error rate</span>
                                    <span aria-hidden="true">{{ sortKey === 'errorRate' ? (sortDir === 'asc' ? '▲' : '▼') : '↕' }}</span>
                                </button>
                            </th>
                            <th scope="col" class="px-4 py-3 text-end" :aria-sort="getAriaSort('correctionRate')">
                                <button type="button" class="inline-flex items-center gap-1 fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring" @click="toggleSort('correctionRate')">
                                    <span>Correction rate</span>
                                    <span aria-hidden="true">{{ sortKey === 'correctionRate' ? (sortDir === 'asc' ? '▲' : '▼') : '↕' }}</span>
                                </button>
                            </th>
                            <th scope="col" class="px-4 py-3 text-end" :aria-sort="getAriaSort('abandonedHere')">
                                <button type="button" class="inline-flex items-center gap-1 fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring" @click="toggleSort('abandonedHere')">
                                    <span>Abandoned</span>
                                    <span aria-hidden="true">{{ sortKey === 'abandonedHere' ? (sortDir === 'asc' ? '▲' : '▼') : '↕' }}</span>
                                </button>
                            </th>
                            <th scope="col" class="px-4 py-3 text-start">Top rules</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-fb-border-subtle">
                        <tr v-if="sortedFields.length === 0">
                            <td colspan="8" class="px-4 py-8 text-center text-fb-muted">
                                No field analytics recorded for this range.
                            </td>
                        </tr>
                        <tr v-for="field in sortedFields" :key="field.path">
                            <th scope="row" class="px-4 py-3 text-start font-medium">
                                <span>{{ field.label }}</span>
                                <span class="block font-mono text-[11px] font-normal text-fb-muted">{{ field.path }}</span>
                            </th>
                            <td class="px-4 py-3 text-end tabular-nums">
                                <span v-if="field.suppressed || field.sessions === null" tabindex="0" title="Not enough data" aria-label="Not enough data" class="cursor-help text-fb-muted">—<span class="sr-only"> Not enough data</span></span>
                                <span v-else>{{ formatCount(field.sessions, false) }}</span>
                            </td>
                            <td class="px-4 py-3 text-end tabular-nums">
                                <span v-if="field.suppressed || field.medianDwellMs === null" tabindex="0" title="Not enough data" aria-label="Not enough data" class="cursor-help text-fb-muted">—<span class="sr-only"> Not enough data</span></span>
                                <span v-else>{{ formatDuration(field.medianDwellMs) }}</span>
                            </td>
                            <td class="px-4 py-3 text-end tabular-nums">
                                <span v-if="field.suppressed || field.p90DwellMs === null" tabindex="0" title="Not enough data" aria-label="Not enough data" class="cursor-help text-fb-muted">—<span class="sr-only"> Not enough data</span></span>
                                <span v-else>{{ formatDuration(field.p90DwellMs) }}</span>
                            </td>
                            <td class="px-4 py-3 text-end tabular-nums">
                                <span v-if="field.suppressed || field.errorRate === null" tabindex="0" title="Not enough data" aria-label="Not enough data" class="cursor-help text-fb-muted">—<span class="sr-only"> Not enough data</span></span>
                                <span v-else>{{ formatPercent(field.errorRate, false) }}</span>
                            </td>
                            <td class="px-4 py-3 text-end tabular-nums">
                                <span v-if="field.suppressed || field.correctionRate === null" tabindex="0" title="Not enough data" aria-label="Not enough data" class="cursor-help text-fb-muted">—<span class="sr-only"> Not enough data</span></span>
                                <span v-else>{{ formatPercent(field.correctionRate, false) }}</span>
                            </td>
                            <td class="px-4 py-3 text-end tabular-nums">
                                <span v-if="field.suppressed || field.abandonedHere === null" tabindex="0" title="Not enough data" aria-label="Not enough data" class="cursor-help text-fb-muted">—<span class="sr-only"> Not enough data</span></span>
                                <span v-else>{{ formatCount(field.abandonedHere, false) }}</span>
                            </td>
                            <td class="px-4 py-3 text-xs text-fb-muted">
                                <span v-if="field.suppressed || field.topRules.length === 0" tabindex="0" title="Not enough data" class="cursor-help">—<span v-if="field.suppressed" class="sr-only"> Not enough data</span></span>
                                <ul v-else class="space-y-0.5">
                                    <li v-for="rule in field.topRules.slice(0, 3)" :key="rule.rule">
                                        {{ rule.rule }} ({{ integerFormatter.format(rule.count) }})
                                    </li>
                                </ul>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>

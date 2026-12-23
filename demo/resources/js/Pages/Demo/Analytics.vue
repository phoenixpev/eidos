<script setup lang="ts">
import {
    FormAnalyticsDashboard,
    FormExperimentReport,
    type AnalyticsQueryParams,
    type ExperimentReport,
    type FormAnalyticsReport,
} from '@eidos/laravel-forms/admin';
import { Head, router } from '@inertiajs/vue3';
import { computed, shallowRef, useTemplateRef } from 'vue';
import DemoLayout from '../../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

type AnalyticsTabId = 'overview' | 'experiment';

const props = defineProps<{
    report?: FormAnalyticsReport | null;
    experimentReport?: ExperimentReport | null;
    availableVersions?: number[] | null;
    exportUrl?: string | null;
}>();

const SAMPLE_REPORT: FormAnalyticsReport = {
    formKey: 'onboarding-intake',
    version: 3,
    from: '2026-03-01',
    to: '2026-03-31',
    summary: {
        views: 1240,
        starts: 912,
        submissions: 648,
        completionRate: 0.711,
        medianCompletionMs: 142000,
    },
    variants: ['control', 'concise-copy'],
    funnel: [
        {
            step: 'account',
            label: '1. Account details',
            entered: 912,
            completed: 834,
            dropped: 78,
            dropRate: 0.086,
            medianMs: 38000,
            suppressed: false,
        },
        {
            step: 'organisation',
            label: '2. Organisation profile',
            entered: 834,
            completed: 710,
            dropped: 124,
            dropRate: 0.149,
            medianMs: 64000,
            suppressed: false,
        },
        {
            step: 'confirmation',
            label: '3. Check & submit',
            entered: 710,
            completed: 648,
            dropped: 62,
            dropRate: 0.087,
            medianMs: 29000,
            suppressed: false,
        },
    ],
    fields: [
        {
            path: 'tax_identifier',
            label: 'Tax identifier',
            sessions: 760,
            medianDwellMs: 14200,
            p90DwellMs: 41000,
            errorRate: 0.214,
            correctionRate: 0.78,
            changeRate: 0.34,
            blankOnSubmitRate: 0.02,
            abandonedHere: 51,
            topRules: [
                { rule: 'regex', count: 96 },
                { rule: 'required', count: 44 },
            ],
            suppressed: false,
        },
        {
            path: 'contact_email',
            label: 'Work email',
            sessions: 904,
            medianDwellMs: 6400,
            p90DwellMs: 12800,
            errorRate: 0.062,
            correctionRate: 0.91,
            changeRate: 0.12,
            blankOnSubmitRate: 0,
            abandonedHere: 14,
            topRules: [{ rule: 'email', count: 38 }],
            suppressed: false,
        },
        {
            path: 'legacy_fax',
            label: 'Fax number (low volume)',
            sessions: null,
            medianDwellMs: null,
            p90DwellMs: null,
            errorRate: null,
            correctionRate: null,
            changeRate: null,
            blankOnSubmitRate: null,
            abandonedHere: null,
            topRules: [],
            suppressed: true,
        },
    ],
};

const SAMPLE_EXPERIMENT: ExperimentReport = {
    key: 'onboarding-copy-v3',
    formKey: 'onboarding-intake',
    warnings: [],
    srm: {
        chiSquare: 0,
        df: 1,
        pValue: 0.4821,
        mismatch: false,
    },
    variants: [
        {
            variant: 'control',
            views: 622,
            starts: 454,
            submissions: 309,
            completionRate: 0.681,
            ci95: [0.638, 0.723],
            medianCompletionMs: 151000,
        },
        {
            variant: 'concise-copy',
            views: 618,
            starts: 458,
            submissions: 339,
            completionRate: 0.74,
            ci95: [0.699, 0.779],
            medianCompletionMs: 132000,
        },
    ],
    comparisons: [
        {
            metric: 'completion',
            control: 'control',
            treatment: 'concise-copy',
            diff: 0.059,
            ci95: [0.001, 0.118],
            pValue: 0.047,
            significant: true,
            warnings: [],
            label: 'Completion rate',
        },
    ],
    funnelByVariant: {
        control: [
            { step: 'account', label: '1. Account', entered: 454, completed: 410, dropped: 44, dropRate: 0.097, medianMs: 41000, suppressed: false },
            { step: 'organisation', label: '2. Organisation', entered: 410, completed: 342, dropped: 68, dropRate: 0.166, medianMs: 71000, suppressed: false },
        ],
        'concise-copy': [
            { step: 'account', label: '1. Account', entered: 458, completed: 424, dropped: 34, dropRate: 0.074, medianMs: 35000, suppressed: false },
            { step: 'organisation', label: '2. Organisation', entered: 424, completed: 368, dropped: 56, dropRate: 0.132, medianMs: 57000, suppressed: false },
        ],
    },
    fieldErrorDeltas: [
        {
            path: 'tax_identifier',
            label: 'Tax identifier',
            controlErrorRate: 0.242,
            treatmentErrorRate: 0.186,
            delta: -0.056,
        },
        {
            path: 'contact_email',
            label: 'Work email',
            controlErrorRate: 0.064,
            treatmentErrorRate: 0.06,
            delta: -0.004,
        },
    ],
};

const activeTab = shallowRef<AnalyticsTabId>('overview');
const filterNotice = shallowRef<string | null>(null);
const overviewTabRef = useTemplateRef<HTMLButtonElement>('overviewTabEl');
const experimentTabRef = useTemplateRef<HTMLButtonElement>('experimentTabEl');

const usingSampleReport = computed<boolean>(() => !props.report);
const usingSampleExperiment = computed<boolean>(() => !props.experimentReport);

const effectiveReport = computed<FormAnalyticsReport>(() => props.report ?? SAMPLE_REPORT);
const effectiveExperiment = computed<ExperimentReport>(
    () => props.experimentReport ?? SAMPLE_EXPERIMENT,
);
const effectiveVersions = computed<number[]>(() =>
    props.availableVersions && props.availableVersions.length > 0
        ? props.availableVersions
        : [3, 2, 1],
);

function handleTabKeydown(event: KeyboardEvent): void {
    if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight' && event.key !== 'Home' && event.key !== 'End') {
        return;
    }
    event.preventDefault();
    const next: AnalyticsTabId =
        event.key === 'Home'
            ? 'overview'
            : event.key === 'End'
              ? 'experiment'
              : activeTab.value === 'overview'
                ? 'experiment'
                : 'overview';
    activeTab.value = next;
    if (next === 'overview') {
        overviewTabRef.value?.focus();
    } else {
        experimentTabRef.value?.focus();
    }
}

function handleFilterChange(params: AnalyticsQueryParams): void {
    if (!usingSampleReport.value) {
        if (typeof window === 'undefined') {
            return;
        }
        const query: Record<string, string | number> = {};
        if (params.from) {
            query.from = params.from;
        }
        if (params.to) {
            query.to = params.to;
        }
        if (params.version !== null && params.version !== undefined) {
            query.version = params.version;
        }
        if (params.variant) {
            query.variant = params.variant;
        }
        router.get(window.location.pathname, query, {
            preserveState: true,
            preserveScroll: true,
        });
        return;
    }

    const parts: string[] = [];
    if (params.from || params.to) {
        parts.push(`${params.from ?? 'start'} to ${params.to ?? 'now'}`);
    }
    if (params.version !== null && params.version !== undefined) {
        parts.push(`v${params.version}`);
    }
    if (params.variant) {
        parts.push(`variant "${params.variant}"`);
    }
    filterNotice.value =
        parts.length > 0
            ? `Sample preview filters updated (${parts.join(', ')}). Connect backend analytics to query live aggregates.`
            : 'Sample preview filters reset.';
}
</script>

<template>
    <Head title="Analytics" />

    <div class="min-w-0 space-y-8">
        <header class="space-y-2">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                Analytics
            </h1>
            <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                Drop-off funnels, k-anonymity-suppressed field metrics, and A/B experiment reports
                rendered from <code class="font-mono text-xs">@eidos/laravel-forms/admin</code>.
            </p>
        </header>

        <div
            v-if="usingSampleReport || usingSampleExperiment"
            role="note"
            class="rounded-lg border border-fb-border-subtle bg-white px-4 py-3 text-xs text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-400"
        >
            Showing illustrative sample metrics because backend analytics props were not supplied
            for this request. Low-volume rows remain k-anonymity suppressed (<span class="font-mono">—</span>).
        </div>

        <div
            role="tablist"
            aria-label="Analytics views"
            class="flex flex-wrap gap-1 border-b border-slate-200 dark:border-slate-800"
            @keydown="handleTabKeydown"
        >
            <button
                id="analytics-tab-overview"
                ref="overviewTabEl"
                type="button"
                role="tab"
                :aria-selected="activeTab === 'overview'"
                aria-controls="analytics-panel-overview"
                :tabindex="activeTab === 'overview' ? 0 : -1"
                class="fb-touch-target border-b-2 px-4 py-2 text-sm font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-fb-ring"
                :class="
                    activeTab === 'overview'
                        ? 'border-fb-primary text-fb-primary'
                        : 'border-transparent text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-slate-100'
                "
                @click="activeTab = 'overview'"
            >
                Overview &amp; funnel
            </button>
            <button
                id="analytics-tab-experiment"
                ref="experimentTabEl"
                type="button"
                role="tab"
                :aria-selected="activeTab === 'experiment'"
                aria-controls="analytics-panel-experiment"
                :tabindex="activeTab === 'experiment' ? 0 : -1"
                class="fb-touch-target border-b-2 px-4 py-2 text-sm font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-fb-ring"
                :class="
                    activeTab === 'experiment'
                        ? 'border-fb-primary text-fb-primary'
                        : 'border-transparent text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-slate-100'
                "
                @click="activeTab = 'experiment'"
            >
                Experiment report
            </button>
        </div>

        <p
            v-if="filterNotice"
            role="status"
            aria-live="polite"
            class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-white px-4 py-2.5 text-xs text-slate-700 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300"
        >
            {{ filterNotice }}
        </p>

        <section
            v-if="activeTab === 'overview'"
            id="analytics-panel-overview"
            role="tabpanel"
            aria-labelledby="analytics-tab-overview"
            class="min-w-0 overflow-x-auto"
        >
            <FormAnalyticsDashboard
                :report="effectiveReport"
                :available-versions="effectiveVersions"
                :export-url="props.exportUrl ?? null"
                @filter-change="handleFilterChange"
            />
        </section>

        <section
            v-else
            id="analytics-panel-experiment"
            role="tabpanel"
            aria-labelledby="analytics-tab-experiment"
            class="min-w-0 overflow-x-auto"
        >
            <FormExperimentReport :report="effectiveExperiment" />
        </section>
    </div>
</template>

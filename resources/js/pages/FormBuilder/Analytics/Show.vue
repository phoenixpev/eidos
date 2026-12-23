<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import FormAnalyticsDashboard from '../../../components/analytics/FormAnalyticsDashboard.vue';
import { sanitizeSameOriginUrl } from '../../../engine/urlSafety';
import type { AnalyticsPageProps, AnalyticsQueryParams } from '../../../types/analytics';

const props = defineProps<AnalyticsPageProps>();

function handleFilterChange(params: AnalyticsQueryParams): void {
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
    const target =
        typeof window !== 'undefined' && window.location
            ? (sanitizeSameOriginUrl(window.location.pathname) ?? window.location.pathname)
            : `/form-builder/admin/analytics/${encodeURIComponent(props.report.formKey)}`;

    router.get(target, query, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}
</script>

<template>
    <Head :title="`Analytics — ${props.report.formKey}`" />

    <main class="mx-auto max-w-7xl space-y-6 p-6 text-fb-foreground">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div class="space-y-1">
                <h1 class="text-2xl font-semibold">Form Analytics</h1>
                <p class="font-mono text-xs text-fb-muted">
                    {{ props.report.formKey }} · v{{ props.report.version }}
                </p>
            </div>
            <nav v-if="props.experimentLinks && props.experimentLinks.length > 0" aria-label="Experiments" class="flex flex-wrap gap-2">
                <Link
                    v-for="link in props.experimentLinks"
                    :key="link.key"
                    :href="sanitizeSameOriginUrl(link.url) ?? '#'"
                    class="rounded-[var(--radius-fb-input)] border border-fb-border px-3 py-1.5 text-xs font-medium fb-touch-target hover:bg-fb-surface-muted"
                >
                    {{ link.label }}
                </Link>
            </nav>
        </header>

        <FormAnalyticsDashboard
            :report="props.report"
            :available-versions="props.availableVersions"
            :export-url="props.exportUrl"
            @filter-change="handleFilterChange"
        />
    </main>
</template>

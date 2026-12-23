<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import FormExperimentReport from '../../../components/analytics/FormExperimentReport.vue';
import { sanitizeSameOriginUrl } from '../../../engine/urlSafety';
import type { ExperimentPageProps } from '../../../types/analytics';

const props = defineProps<ExperimentPageProps>();

const safeBackUrl = computed<string | null>(() =>
    props.backUrl ? sanitizeSameOriginUrl(props.backUrl) : null,
);
</script>

<template>
    <Head :title="`Experiment: ${props.report.key}`" />

    <main class="mx-auto max-w-6xl space-y-6 p-6 text-fb-foreground">
        <header class="space-y-1.5">
            <Link
                v-if="safeBackUrl"
                :href="safeBackUrl"
                class="inline-flex items-center gap-1 text-xs font-medium text-fb-primary underline-offset-4 fb-touch-target hover:underline"
            >
                <span aria-hidden="true" class="inline-block rtl:scale-x-[-1]">←</span>
                <span>Back to analytics</span>
            </Link>
            <h1 class="text-2xl font-semibold">Experiment: {{ props.report.key }}</h1>
            <p class="font-mono text-xs text-fb-muted">
                {{ props.report.formKey }}
                <span v-if="props.from && props.to"> · {{ props.from }} to {{ props.to }}</span>
            </p>
        </header>

        <FormExperimentReport :report="props.report" />
    </main>
</template>

<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import DemoLayout from '../Layouts/DemoLayout.vue';
import type { DemoRouteItem } from '../types/demo';

defineOptions({ layout: DemoLayout });

const props = defineProps<{
    routes: DemoRouteItem[];
}>();

const PHASE_3_ROUTES: readonly DemoRouteItem[] = [
    {
        title: 'Workflows',
        href: '/demo/workflows',
        description:
            'Side-by-side comparison mode, field-level review comments and handoff, consent flows, and signed guest intake.',
    },
    {
        title: 'Extensibility',
        href: '/demo/extensibility',
        description:
            'Custom StarRatingField plugin, honeypot spam protection, feature-flagged sections, telemetry summary, and PDF export.',
    },
    {
        title: 'Plugins',
        href: '/demo/plugins',
        description:
            'All 10 Tier 2 plugin fields (slider, rating, color, OTP, key-value, ranking, matrix, markdown, signature, rich-text) and 16:9 image cropper.',
    },
];

const phase3RoutesToAppend = computed<DemoRouteItem[]>(() => {
    const existing = new Set(props.routes.map((item) => item.href));
    return PHASE_3_ROUTES.filter((item) => !existing.has(item.href));
});
</script>

<template>
    <Head title="Overview" />

    <div class="space-y-8">
        <section class="max-w-2xl space-y-3 border-b border-slate-200 pb-6 dark:border-slate-800">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl dark:text-slate-100">
                Interactive showcase
            </h1>
            <p class="text-sm leading-relaxed text-slate-600 sm:text-base dark:text-slate-400">
                Every form below is defined in Laravel and rendered by Vue 3, Inertia.js, Reka UI, and
                Tailwind CSS v4. Use the sidebar or choose a scenario to exercise schema rendering,
                live Precognition validation, remote options, drafts, repeaters, modals, workflows,
                and plugins.
            </p>
        </section>

        <section
            v-if="props.routes.length > 0"
            aria-label="Available demos"
            class="grid grid-cols-1 gap-px overflow-hidden rounded-lg border border-slate-200 bg-slate-200 sm:grid-cols-2 dark:border-slate-800 dark:bg-slate-800"
        >
            <Link
                v-for="item in props.routes"
                :key="item.href"
                :href="item.href"
                class="group flex flex-col justify-between gap-2 bg-white p-5 motion-safe:transition-colors hover:bg-slate-50 focus-visible:z-10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-fb-ring dark:bg-slate-900 dark:hover:bg-slate-800/80"
            >
                <div class="space-y-1.5">
                    <h2 class="text-sm font-semibold text-slate-900 group-hover:text-fb-primary dark:text-slate-100">
                        {{ item.title }}
                    </h2>
                    <p class="text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                        {{ item.description }}
                    </p>
                </div>
                <span class="text-xs font-medium text-slate-500 dark:text-slate-400">
                    {{ item.href }}
                </span>
            </Link>
        </section>

        <div
            v-else
            class="rounded-lg border border-dashed border-slate-300 bg-white p-8 text-center text-sm text-slate-600 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-400"
        >
            No demo routes were registered.
        </div>

        <section
            v-if="phase3RoutesToAppend.length > 0"
            aria-labelledby="phase-3-showcases-heading"
            class="space-y-4"
        >
            <div class="space-y-1">
                <h2
                    id="phase-3-showcases-heading"
                    class="text-base font-semibold tracking-tight text-slate-900 dark:text-slate-100"
                >
                    Phase 3 showcases
                </h2>
                <p class="text-sm text-slate-600 dark:text-slate-400">
                    Workflow collaboration, extensibility hooks, and Tier 2 plugin field packages.
                </p>
            </div>

            <div
                class="grid grid-cols-1 gap-px overflow-hidden rounded-lg border border-slate-200 bg-slate-200 sm:grid-cols-2 lg:grid-cols-3 dark:border-slate-800 dark:bg-slate-800"
            >
                <Link
                    v-for="item in phase3RoutesToAppend"
                    :key="item.href"
                    :href="item.href"
                    class="group flex flex-col justify-between gap-2 bg-white p-5 motion-safe:transition-colors hover:bg-slate-50 focus-visible:z-10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-fb-ring dark:bg-slate-900 dark:hover:bg-slate-800/80"
                >
                    <div class="space-y-1.5">
                        <h3 class="text-sm font-semibold text-slate-900 group-hover:text-fb-primary dark:text-slate-100">
                            {{ item.title }}
                        </h3>
                        <p class="text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                            {{ item.description }}
                        </p>
                    </div>
                    <span class="text-xs font-medium text-slate-500 dark:text-slate-400">
                        {{ item.href }}
                    </span>
                </Link>
            </div>
        </section>
    </div>
</template>

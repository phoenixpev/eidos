<script setup lang="ts">
import { FormModal, type FormSchema, type LazySchemaRequest } from '@eidos/laravel-forms';
import { Head } from '@inertiajs/vue3';
import { computed, shallowRef } from 'vue';
import DemoLayout from '../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

const props = defineProps<{
    preloadedForm: FormSchema;
    lazyFormKey: string;
    lazySchemaToken: string;
    refreshCounter: number;
    lastUpdatedAt: string;
}>();

const centeredModalOpen = shallowRef<boolean>(false);
const slideOverOpen = shallowRef<boolean>(false);
const lazyModalOpen = shallowRef<boolean>(false);

const lazyRequest = computed<LazySchemaRequest>(() => ({
    url: `/_form-builder/${encodeURIComponent(props.lazyFormKey)}/schema`,
    token: props.lazySchemaToken,
}));

const parentReloadKeys = ['refreshCounter', 'lastUpdatedAt'];
</script>

<template>
    <Head title="Modals and slide-overs" />

    <div class="space-y-6">
        <header class="space-y-2">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                Modals and slide-overs
            </h1>
            <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                Open preloaded dialogs, a slide-over drawer, or a lazily fetched form schema. Edit a
                field and press Escape to test the dirty guard, or submit to trigger a partial parent
                reload via CloseAndRefreshParent.
            </p>
        </header>

        <section
            aria-label="Parent refresh state"
            class="grid grid-cols-1 gap-4 rounded-lg border border-slate-200 bg-white p-5 sm:grid-cols-2 dark:border-slate-800 dark:bg-slate-900"
        >
            <div class="space-y-1">
                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Refresh counter</p>
                <p
                    data-testid="refresh-counter"
                    class="text-2xl font-semibold tabular-nums text-slate-900 dark:text-slate-100"
                >
                    {{ props.refreshCounter }}
                </p>
            </div>
            <div class="space-y-1">
                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Last updated at</p>
                <p
                    data-testid="last-updated-at"
                    class="text-sm font-medium tabular-nums text-slate-900 dark:text-slate-100"
                >
                    <time :datetime="props.lastUpdatedAt">{{ props.lastUpdatedAt }}</time>
                </p>
            </div>
        </section>

        <section
            aria-label="Launch dialog forms"
            class="grid grid-cols-1 gap-4 md:grid-cols-3"
        >
            <div class="flex flex-col justify-between gap-4 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                <div class="space-y-1.5">
                    <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">
                        Preloaded modal
                    </h2>
                    <p class="text-sm text-slate-600 dark:text-slate-400">
                        Opens immediately with schema props already delivered by Inertia.
                    </p>
                </div>
                <button
                    type="button"
                    data-demo-trigger="preloaded-modal"
                    class="inline-flex w-full items-center justify-center rounded-[var(--radius-fb-input)] bg-fb-primary px-4 py-2 text-sm font-medium text-fb-primary-foreground motion-safe:transition-opacity hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2"
                    @click="centeredModalOpen = true"
                >
                    Open modal
                </button>
            </div>

            <div class="flex flex-col justify-between gap-4 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                <div class="space-y-1.5">
                    <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">
                        Slide-over drawer
                    </h2>
                    <p class="text-sm text-slate-600 dark:text-slate-400">
                        Renders the preloaded schema anchored to the trailing edge of the viewport.
                    </p>
                </div>
                <button
                    type="button"
                    data-demo-trigger="slide-over-modal"
                    class="inline-flex w-full items-center justify-center rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-800 motion-safe:transition-colors hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 dark:hover:bg-slate-700"
                    @click="slideOverOpen = true"
                >
                    Open slide-over
                </button>
            </div>

            <div class="flex flex-col justify-between gap-4 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                <div class="space-y-1.5">
                    <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">
                        Lazy-loaded modal
                    </h2>
                    <p class="text-sm text-slate-600 dark:text-slate-400">
                        Fetches schema from the signed endpoint on open and shows a loading skeleton.
                    </p>
                </div>
                <button
                    type="button"
                    data-demo-trigger="lazy-modal"
                    class="inline-flex w-full items-center justify-center rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-800 motion-safe:transition-colors hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 dark:hover:bg-slate-700"
                    @click="lazyModalOpen = true"
                >
                    Load lazy modal
                </button>
            </div>
        </section>

        <FormModal
            v-model:open="centeredModalOpen"
            :schema="props.preloadedForm"
            mode="modal"
            title="Edit item"
            description="Preloaded centered dialog with dirty close guard and parent refresh."
            :reload-only="parentReloadKeys"
        />

        <FormModal
            v-model:open="slideOverOpen"
            :schema="props.preloadedForm"
            mode="slide_over"
            side="right"
            title="Quick edit"
            description="Preloaded slide-over drawer sharing the same dialog lifecycle."
            :reload-only="parentReloadKeys"
        />

        <FormModal
            v-model:open="lazyModalOpen"
            :lazy="lazyRequest"
            mode="modal"
            title="Lazy form"
            description="Loaded on demand from the package schema endpoint."
            :reload-only="parentReloadKeys"
        />
    </div>
</template>

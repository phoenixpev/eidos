<script setup lang="ts">
import { FormRenderer, type FormSchema } from '@eidos/laravel-forms';
import { Head } from '@inertiajs/vue3';
import { shallowRef } from 'vue';
import DemoLayout from '../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

interface RemoteEventEntry {
    id: number;
    path: string;
    count: number;
    page: number;
    hasMore: boolean;
}

const props = defineProps<{
    form: FormSchema;
}>();

const remoteEvents = shallowRef<RemoteEventEntry[]>([]);
let eventSeq = 0;

function handleRemoteLoaded(payload: {
    path: string;
    count: number;
    page: number;
    hasMore: boolean;
}): void {
    eventSeq += 1;
    remoteEvents.value = [{ id: eventSeq, ...payload }, ...remoteEvents.value.slice(0, 4)];
}

function clearLog(): void {
    remoteEvents.value = [];
}
</script>

<template>
    <Head title="Conditions and remote options" />

    <div class="space-y-6">
        <header class="space-y-2">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                Conditions and remote options
            </h1>
            <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                Test cascading Country, Region, and City remote selects, visibility and fetch gating,
                and pinned multi-select options. Confirm that changing Country cancels stale requests,
                hidden or blocked fields do not fetch, and searching preserves selected chips.
            </p>
        </header>

        <section
            class="rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800"
        >
            <FormRenderer :schema="props.form" @remote-loaded="handleRemoteLoaded" />
        </section>

        <section
            aria-label="Recent remote option requests"
            class="rounded-lg border border-slate-200 bg-white px-4 py-3 text-xs dark:border-slate-800 dark:bg-slate-900"
        >
            <div class="flex items-center justify-between gap-2">
                <h2 class="font-medium text-slate-900 dark:text-slate-100">
                    Remote load log
                    <span class="ms-1 tabular-nums text-slate-500 dark:text-slate-400">
                        ({{ remoteEvents.length }})
                    </span>
                </h2>
                <button
                    v-if="remoteEvents.length > 0"
                    type="button"
                    class="rounded px-2 py-1 text-slate-600 hover:bg-slate-100 hover:text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-slate-100"
                    @click="clearLog"
                >
                    Clear
                </button>
            </div>
            <ul
                v-if="remoteEvents.length > 0"
                class="mt-2 divide-y divide-slate-100 text-slate-600 dark:divide-slate-800 dark:text-slate-400"
            >
                <li
                    v-for="entry in remoteEvents"
                    :key="entry.id"
                    class="flex flex-wrap items-center justify-between gap-2 py-1.5"
                >
                    <span class="font-medium text-slate-800 dark:text-slate-200">{{ entry.path }}</span>
                    <span class="tabular-nums">
                        {{ entry.count }} items, page {{ entry.page
                        }}{{ entry.hasMore ? ', more available' : '' }}
                    </span>
                </li>
            </ul>
            <p v-else class="mt-1.5 text-slate-500 dark:text-slate-400">
                No remote option responses recorded yet.
            </p>
        </section>
    </div>
</template>

<script setup lang="ts">
import { FormRenderer, type FormBuilderEvents, type FormSchema } from '@eidos/laravel-forms';
import { Head } from '@inertiajs/vue3';
import { reactive } from 'vue';
import DemoLayout from '../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

type AutosaveStateStatus = FormBuilderEvents['autosave-status'][0]['status'];

const props = defineProps<{
    databaseForm: FormSchema;
    localStorageForm: FormSchema;
}>();

const autosaveState = reactive<
    Record<'database' | 'local', { status: AutosaveStateStatus; savedAt: string | null }>
>({
    database: { status: 'idle', savedAt: null },
    local: { status: 'idle', savedAt: null },
});

function handleAutosaveStatus(
    driver: 'database' | 'local',
    payload: FormBuilderEvents['autosave-status'][0],
): void {
    autosaveState[driver] = {
        status: payload.status,
        savedAt: payload.savedAt,
    };
}
</script>

<template>
    <Head title="Drafts and autosave" />

    <div class="space-y-6">
        <header class="space-y-2">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                Drafts and autosave
            </h1>
            <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                Edit fields in either form, wait for autosave to complete, then reload the page to test
                the restore and discard banner. Password inputs are excluded from both autosave and
                draft payloads.
            </p>
        </header>

        <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
            <section
                aria-labelledby="database-autosave-heading"
                class="flex flex-col gap-4 rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800"
            >
                <div class="space-y-1 border-b border-slate-200 pb-3 dark:border-slate-800">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h2
                            id="database-autosave-heading"
                            class="text-base font-semibold text-slate-900 dark:text-slate-100"
                        >
                            Database driver
                        </h2>
                        <span class="text-xs capitalize text-slate-500 dark:text-slate-400">
                            {{ autosaveState.database.status }}
                        </span>
                    </div>
                    <p class="text-xs text-slate-600 dark:text-slate-400">
                        Persists snapshots to the server database table and supports named drafts.
                    </p>
                </div>

                <FormRenderer
                    :schema="props.databaseForm"
                    @autosave-status="handleAutosaveStatus('database', $event)"
                />
            </section>

            <section
                aria-labelledby="local-autosave-heading"
                class="flex flex-col gap-4 rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800"
            >
                <div class="space-y-1 border-b border-slate-200 pb-3 dark:border-slate-800">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h2
                            id="local-autosave-heading"
                            class="text-base font-semibold text-slate-900 dark:text-slate-100"
                        >
                            Local storage driver
                        </h2>
                        <span class="text-xs capitalize text-slate-500 dark:text-slate-400">
                            {{ autosaveState.local.status }}
                        </span>
                    </div>
                    <p class="text-xs text-slate-600 dark:text-slate-400">
                        Stores snapshots directly in browser localStorage with corrupt JSON recovery.
                    </p>
                </div>

                <FormRenderer
                    :schema="props.localStorageForm"
                    @autosave-status="handleAutosaveStatus('local', $event)"
                />
            </section>
        </div>
    </div>
</template>

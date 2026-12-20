<script setup lang="ts">
import { FormRenderer, type FormSchema } from '@eidos/laravel-forms';
import { Head } from '@inertiajs/vue3';
import { shallowRef } from 'vue';
import DemoLayout from '../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

const props = defineProps<{
    form: FormSchema;
}>();

const currentStepLabel = shallowRef<string | null>(null);

function handleStepChange(payload: { from: string | null; to: string; index: number }): void {
    currentStepLabel.value = `Step ${payload.index + 1}: ${payload.to}`;
}
</script>

<template>
    <Head title="Multi-step wizard" />

    <div class="space-y-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div class="space-y-2">
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                    Multi-step wizard
                </h1>
                <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                    Validates each step through Precognition before advancing, skips conditional steps
                    when their rules do not match, prompts for confirmation before final submission, and
                    warns before leaving with unsaved changes.
                </p>
            </div>

            <p
                v-if="currentStepLabel"
                class="rounded-md border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium tabular-nums text-slate-700 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300"
            >
                {{ currentStepLabel }}
            </p>
        </header>

        <section
            class="rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800"
        >
            <FormRenderer :schema="props.form" @step-change="handleStepChange" />
        </section>
    </div>
</template>

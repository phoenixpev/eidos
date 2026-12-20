<script setup lang="ts">
import { FormRenderer, type FormSchema } from '@eidos/laravel-forms';
import { Head } from '@inertiajs/vue3';
import DemoLayout from '../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

const props = defineProps<{
    form: FormSchema;
}>();
</script>

<template>
    <Head title="Repeaters" />

    <div class="space-y-6">
        <header class="space-y-2">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                Repeaters
            </h1>
            <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                Add, remove, clone, and reorder rows inside both Repeater and TableRepeater layouts.
                Test row-scoped conditions referencing sibling fields, parent-scoped conditions from
                outer fields, and composite container errors on submit.
            </p>
        </header>

        <section
            class="rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800"
        >
            <FormRenderer :schema="props.form" />
        </section>
    </div>
</template>

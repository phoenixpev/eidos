<script setup lang="ts">
import {
    FormActions,
    FormErrorSummary,
    FormField,
    FormProvider,
    FormRenderer,
    type FieldSchema,
    type FormSchema,
    type SchemaNode,
} from '@eidos/laravel-forms';
import { Head } from '@inertiajs/vue3';
import { Printer } from '@lucide/vue';
import { computed } from 'vue';
import DemoLayout from '../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

const props = defineProps<{
    viewForm: FormSchema;
    freeformForm: FormSchema;
}>();

function collectFields(nodes: readonly SchemaNode[]): FieldSchema[] {
    const result: FieldSchema[] = [];
    for (const node of nodes) {
        if (node.nodeType === 'field') {
            result.push(node);
        } else if (
            node.nodeType === 'container' &&
            node.component !== 'repeater' &&
            node.component !== 'table_repeater'
        ) {
            result.push(...collectFields(node.children));
        }
    }
    return result;
}

const freeformFields = computed<FieldSchema[]>(() =>
    collectFields(props.freeformForm.schema),
);

function printRecord(): void {
    if (typeof window !== 'undefined') {
        window.print();
    }
}
</script>

<template>
    <Head title="View and freeform" />

    <div class="space-y-10">
        <header class="space-y-2 print:hidden">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                View and freeform
            </h1>
            <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                Compare read-only FormMode::View output (with print layout support) against a custom
                freeform composition built directly from FormProvider, FormField, and FormActions.
            </p>
        </header>

        <section aria-labelledby="view-mode-heading" class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="space-y-1">
                    <h2
                        id="view-mode-heading"
                        class="text-base font-semibold text-slate-900 dark:text-slate-100 print:text-black"
                    >
                        Read-only view mode
                    </h2>
                    <p class="text-xs text-slate-600 dark:text-slate-400 print:hidden">
                        Renders the schema without editable controls and strips navigation chrome when
                        printing.
                    </p>
                </div>

                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 dark:hover:bg-slate-700 print:hidden"
                    @click="printRecord"
                >
                    <Printer class="size-3.5" aria-hidden="true" />
                    <span>Print</span>
                </button>
            </div>

            <div
                class="rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800 print:border-0 print:bg-white print:p-0"
            >
                <FormRenderer :schema="props.viewForm" />
            </div>
        </section>

        <section
            aria-labelledby="freeform-mode-heading"
            class="space-y-4 border-t border-slate-200 pt-8 dark:border-slate-800 print:hidden"
        >
            <div class="space-y-1">
                <h2
                    id="freeform-mode-heading"
                    class="text-base font-semibold text-slate-900 dark:text-slate-100"
                >
                    Custom freeform layout
                </h2>
                <p class="text-xs text-slate-600 dark:text-slate-400">
                    Bespoke two-column composition using FormProvider scoped state, individual FormField
                    placements, and FormActions.
                </p>
            </div>

            <FormProvider
                v-slot="{ state, isDirty, processing, errors }"
                :schema="props.freeformForm"
            >
                <div class="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    <aside
                        class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 lg:col-span-4 dark:border-slate-800 dark:bg-slate-900"
                    >
                        <h3 class="text-sm font-semibold text-slate-900 dark:text-slate-100">
                            Live form state
                        </h3>
                        <dl class="divide-y divide-slate-100 text-sm dark:divide-slate-800">
                            <div class="flex items-center justify-between py-2">
                                <dt class="text-slate-600 dark:text-slate-400">Status</dt>
                                <dd class="font-medium capitalize text-slate-900 dark:text-slate-100">
                                    {{ state }}
                                </dd>
                            </div>
                            <div class="flex items-center justify-between py-2">
                                <dt class="text-slate-600 dark:text-slate-400">Dirty</dt>
                                <dd class="font-medium text-slate-900 dark:text-slate-100">
                                    {{ isDirty ? 'Yes' : 'No' }}
                                </dd>
                            </div>
                            <div class="flex items-center justify-between py-2">
                                <dt class="text-slate-600 dark:text-slate-400">Processing</dt>
                                <dd class="font-medium text-slate-900 dark:text-slate-100">
                                    {{ processing ? 'Yes' : 'No' }}
                                </dd>
                            </div>
                            <div class="flex items-center justify-between py-2">
                                <dt class="text-slate-600 dark:text-slate-400">Errors</dt>
                                <dd class="font-medium tabular-nums text-slate-900 dark:text-slate-100">
                                    {{ Object.keys(errors).length }}
                                </dd>
                            </div>
                        </dl>
                        <p class="text-xs leading-relaxed text-slate-500 dark:text-slate-400">
                            This panel reads reactive runtime state straight from the FormProvider slot
                            without modifying package components.
                        </p>
                    </aside>

                    <div
                        class="space-y-5 rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 lg:col-span-8 dark:border-slate-800"
                    >
                        <FormErrorSummary />

                        <div
                            v-if="freeformFields.length > 0"
                            class="grid grid-cols-1 gap-4 sm:grid-cols-2"
                        >
                            <div
                                v-for="field in freeformFields"
                                :key="field.path"
                                :class="
                                    field.component === 'textarea' ? 'sm:col-span-2' : 'sm:col-span-1'
                                "
                            >
                                <FormField :field="field" :name="field.path" />
                            </div>
                        </div>

                        <p
                            v-else
                            class="rounded-md border border-dashed border-slate-300 p-4 text-sm text-slate-600 dark:border-slate-700 dark:text-slate-400"
                        >
                            No editable fields were provided in this freeform schema.
                        </p>

                        <div class="border-t border-slate-200 pt-4 dark:border-slate-800">
                            <FormActions :actions="props.freeformForm.actions" />
                        </div>
                    </div>
                </div>
            </FormProvider>
        </section>
    </div>
</template>

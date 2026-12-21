<script setup lang="ts">
import { computed, provide } from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import { collectFieldNodes } from '../../engine/path';
import { resolveGapClass, resolveGridColsClass } from '../../engine/theme';
import type { FormSchema } from '../../types';
import FormComparisonView from '../modes/FormComparisonView.vue';
import FormNode from './FormNode.vue';
import FormProvider, { FORM_VIEW_MODE_KEY } from './FormProvider.vue';

const props = defineProps<{
    schema?: FormSchema;
}>();

const existingRuntime = useOptionalFormRuntime();

provide(
    FORM_VIEW_MODE_KEY,
    computed(() => true),
);

const activeSchema = computed<FormSchema | null>(
    () => props.schema ?? existingRuntime?.schema.value ?? null,
);

const isComparisonMode = computed<boolean>(() => activeSchema.value?.mode === 'comparison');

const comparisonLabels = computed<Record<string, string>>(() => {
    const schema = activeSchema.value;
    if (!schema || schema.mode !== 'comparison') {
        return {};
    }
    const labels: Record<string, string> = {};
    for (const field of collectFieldNodes(schema.schema, { includeRepeaters: false })) {
        if (field.path && field.label) {
            labels[field.path] = field.label;
        }
    }
    return labels;
});

const gridClasses = computed(() =>
    cn(
        'grid',
        resolveGridColsClass(activeSchema.value?.ui.columns),
        resolveGapClass(activeSchema.value?.ui.gap),
    ),
);
</script>

<template>
    <div
        v-if="existingRuntime"
        :data-mode="isComparisonMode ? 'comparison' : 'view'"
        class="space-y-4 print:space-y-3 print:bg-white print:text-black"
    >
        <FormComparisonView
            v-if="isComparisonMode"
            :original-values="existingRuntime.schema.value.originalValues ?? {}"
            :proposed-values="existingRuntime.schema.value.proposedValues ?? {}"
            :labels="comparisonLabels"
        />
        <div v-else :class="gridClasses">
            <FormNode
                v-for="node in existingRuntime.schema.value.schema"
                :key="node.path || node.name"
                :node="node"
                :parent-readonly="true"
            />
        </div>
    </div>

    <FormProvider v-else-if="props.schema" :schema="props.schema">
        <div
            :data-mode="isComparisonMode ? 'comparison' : 'view'"
            class="space-y-4 print:space-y-3 print:bg-white print:text-black"
        >
            <FormComparisonView
                v-if="isComparisonMode"
                :original-values="props.schema.originalValues ?? {}"
                :proposed-values="props.schema.proposedValues ?? {}"
                :labels="comparisonLabels"
            />
            <div v-else :class="gridClasses">
                <FormNode
                    v-for="node in props.schema.schema"
                    :key="node.path || node.name"
                    :node="node"
                    :parent-readonly="true"
                />
            </div>
        </div>
    </FormProvider>
</template>

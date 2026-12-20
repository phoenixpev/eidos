<script setup lang="ts">
import { computed, provide } from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import { resolveGapClass, resolveGridColsClass } from '../../engine/theme';
import type { FormSchema } from '../../types';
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
        data-mode="view"
        class="space-y-4 print:space-y-3 print:bg-white print:text-black"
    >
        <div :class="gridClasses">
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
            data-mode="view"
            class="space-y-4 print:space-y-3 print:bg-white print:text-black"
        >
            <div :class="gridClasses">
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

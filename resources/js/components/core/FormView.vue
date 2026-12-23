<script setup lang="ts">
import { computed, provide, type InjectionKey } from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import { collectFieldNodes } from '../../engine/path';
import { resolveGapClass, resolveGridColsClass } from '../../engine/theme';
import type {
    FieldRemaskedEventPayload,
    FieldRevealedEventPayload,
    FormAvailabilityState,
    FormSchema,
} from '../../types';
import FormComparisonView from '../modes/FormComparisonView.vue';
import FormClosedView from './FormClosedView.vue';
import FormNode from './FormNode.vue';
import FormProvider, { FORM_VIEW_MODE_KEY } from './FormProvider.vue';

interface ViewMaskedEventBridge {
    onRevealed: (payload: FieldRevealedEventPayload) => void;
    onRemasked: (payload: FieldRemaskedEventPayload) => void;
}

const VIEW_MASKED_EVENTS_KEY: InjectionKey<ViewMaskedEventBridge> = Symbol.for(
    'eidos:form-builder:view-masked-events',
);

const props = defineProps<{
    schema?: FormSchema;
}>();

const emit = defineEmits<{
    'field-revealed': [payload: FieldRevealedEventPayload];
    'field-remasked': [payload: FieldRemaskedEventPayload];
}>();

const existingRuntime = useOptionalFormRuntime();

provide(
    FORM_VIEW_MODE_KEY,
    computed(() => true),
);

provide(VIEW_MASKED_EVENTS_KEY, {
    onRevealed: (payload) => {
        emit('field-revealed', payload);
    },
    onRemasked: (payload) => {
        emit('field-remasked', payload);
    },
});

const activeSchema = computed<FormSchema | null>(
    () => props.schema ?? existingRuntime?.schema.value ?? null,
);

const closedAvailability = computed<FormAvailabilityState | null>(() =>
    activeSchema.value?.availability && activeSchema.value.availability.open === false
        ? activeSchema.value.availability
        : null,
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
        v-if="closedAvailability"
        :data-mode="isComparisonMode ? 'comparison' : 'view'"
        data-status="closed"
        class="space-y-4 print:space-y-3 print:bg-white print:text-black"
    >
        <FormClosedView :availability="closedAvailability" />
    </div>

    <div
        v-else-if="isComparisonMode && activeSchema"
        data-mode="comparison"
        class="space-y-4 print:space-y-3 print:bg-white print:text-black"
    >
        <FormComparisonView
            :original-values="activeSchema.originalValues ?? {}"
            :proposed-values="activeSchema.proposedValues ?? {}"
            :labels="comparisonLabels"
        />
    </div>

    <div
        v-else-if="existingRuntime"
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

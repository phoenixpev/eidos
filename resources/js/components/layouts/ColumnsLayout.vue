<script setup lang="ts">
import { computed } from 'vue';
import { useFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import { resolveGapClass, resolveGridColsClass } from '../../engine/theme';
import { DATA_SLOT } from '../../registry/constants';
import type { ContainerSchema, RepeaterRowScope } from '../../types';
import FormNode from '../core/FormNode.vue';

const RESPONSIVE_COLUMN_CLASSES: Record<number, string> = {
    1: 'grid-cols-1',
    2: 'grid-cols-1 md:grid-cols-2',
    3: 'grid-cols-1 md:grid-cols-3',
    4: 'grid-cols-1 sm:grid-cols-2 lg:grid-cols-4',
    5: 'grid-cols-1 sm:grid-cols-2 lg:grid-cols-5',
    6: 'grid-cols-1 sm:grid-cols-2 lg:grid-cols-6',
};

const props = withDefaults(
    defineProps<{
        node: ContainerSchema;
        parentVisible?: boolean;
        parentDisabled?: boolean;
        parentReadonly?: boolean;
        rowScope?: RepeaterRowScope | null;
    }>(),
    {
        parentVisible: true,
        parentDisabled: false,
        parentReadonly: false,
        rowScope: undefined,
    },
);

const runtime = useFormRuntime();

const containerState = computed(() =>
    runtime.getContainerState(
        props.node,
        props.rowScope ?? null,
        props.parentVisible,
        props.parentDisabled,
        props.parentReadonly,
    ),
);

const columnCount = computed<number>(() => {
    const raw = props.node.props.columns ?? props.node.props.count;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : 2;
});

const gap = computed<number>(() => {
    const raw = props.node.props.gap;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : runtime.schema.value.ui.gap;
});

const gridClasses = computed<string>(() =>
    cn(
        'grid',
        RESPONSIVE_COLUMN_CLASSES[columnCount.value] ?? resolveGridColsClass(columnCount.value),
        resolveGapClass(gap.value),
    ),
);
</script>

<template>
    <div v-if="containerState.visible" class="space-y-3">
        <div
            v-if="containerState.compositeErrors.length > 0"
            :data-slot="DATA_SLOT.fieldError"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3 py-2 text-start text-sm text-fb-danger"
        >
            <p v-for="(err, idx) in containerState.compositeErrors" :key="idx">
                {{ err }}
            </p>
        </div>

        <div :class="gridClasses">
            <div
                v-for="child in props.node.children"
                :key="child.path || child.name"
                class="min-w-0"
            >
                <FormNode
                    :node="child"
                    :parent-visible="containerState.visible"
                    :parent-disabled="containerState.disabled"
                    :parent-readonly="containerState.readonly"
                    :row-scope="props.rowScope"
                />
            </div>
        </div>
    </div>
</template>

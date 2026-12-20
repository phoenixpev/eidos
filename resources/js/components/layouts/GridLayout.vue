<script setup lang="ts">
import { computed } from 'vue';
import { useFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import { resolveGapClass, resolveGridColsClass } from '../../engine/theme';
import { DATA_SLOT } from '../../registry/constants';
import type { ContainerSchema, RepeaterRowScope } from '../../types';
import FormNode from '../core/FormNode.vue';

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

const columns = computed<number>(() => {
    const raw = props.node.props.columns;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : runtime.schema.value.ui.columns;
});

const gap = computed<number>(() => {
    const raw = props.node.props.gap;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : runtime.schema.value.ui.gap;
});

const gridClasses = computed<string>(() =>
    cn('grid', resolveGridColsClass(columns.value), resolveGapClass(gap.value)),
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
            <FormNode
                v-for="child in props.node.children"
                :key="child.path || child.name"
                :node="child"
                :parent-visible="containerState.visible"
                :parent-disabled="containerState.disabled"
                :parent-readonly="containerState.readonly"
                :row-scope="props.rowScope"
            />
        </div>
    </div>
</template>

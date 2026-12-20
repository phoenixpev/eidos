<script setup lang="ts">
import { computed } from 'vue';
import { useFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import { resolveGapClass } from '../../engine/theme';
import { DATA_SLOT } from '../../registry/constants';
import type { ContainerSchema, RepeaterRowScope } from '../../types';
import FormNode from '../core/FormNode.vue';

const DIRECTION_CLASSES: Record<string, string> = {
    row: 'flex-row',
    column: 'flex-col',
    col: 'flex-col',
    'row-reverse': 'flex-row-reverse',
    'col-reverse': 'flex-col-reverse',
};

const JUSTIFY_CLASSES: Record<string, string> = {
    start: 'justify-start',
    center: 'justify-center',
    end: 'justify-end',
    between: 'justify-between',
    around: 'justify-around',
    evenly: 'justify-evenly',
};

const ALIGN_CLASSES: Record<string, string> = {
    start: 'items-start',
    center: 'items-center',
    end: 'items-end',
    stretch: 'items-stretch',
    baseline: 'items-baseline',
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

const direction = computed<string>(() => {
    const raw = props.node.props.direction;
    return typeof raw === 'string' && DIRECTION_CLASSES[raw] ? raw : 'row';
});

const wrap = computed<boolean>(() => props.node.props.wrap !== false);

const justify = computed<string>(() => {
    const raw = props.node.props.justify;
    return typeof raw === 'string' && JUSTIFY_CLASSES[raw] ? raw : 'start';
});

const align = computed<string>(() => {
    const raw = props.node.props.align;
    return typeof raw === 'string' && ALIGN_CLASSES[raw] ? raw : 'start';
});

const gap = computed<number>(() => {
    const raw = props.node.props.gap;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : runtime.schema.value.ui.gap;
});

const isRow = computed<boolean>(() => direction.value === 'row' || direction.value === 'row-reverse');
const shouldGrow = computed<boolean>(() => props.node.props.grow === true);

const flexClasses = computed<string>(() =>
    cn(
        'flex',
        DIRECTION_CLASSES[direction.value] ?? 'flex-row',
        wrap.value ? 'flex-wrap' : 'flex-nowrap',
        JUSTIFY_CLASSES[justify.value] ?? 'justify-start',
        ALIGN_CLASSES[align.value] ?? 'items-start',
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

        <div :class="flexClasses">
            <div
                v-for="child in props.node.children"
                :key="child.path || child.name"
                :class="cn('min-w-0', isRow && shouldGrow ? 'flex-1' : '')"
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

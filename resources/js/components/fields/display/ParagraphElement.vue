<script setup lang="ts">
import { computed } from 'vue';
import { useOptionalFormRuntime, useRepeaterRow } from '../../../composables/context';
import { cn } from '../../../engine/cn';
import type { DisplaySchema } from '../../../types';

const props = defineProps<{
    node: DisplaySchema;
}>();

const runtime = useOptionalFormRuntime();
const rowScope = useRepeaterRow();

const SIZE_CLASSES: Record<string, string> = {
    sm: 'text-xs',
    base: 'text-sm',
    lg: 'text-base',
};

const text = computed(() => {
    const p = props.node.props;
    const raw = p.text ?? p.body ?? p.content;
    if (typeof raw !== 'string') {
        return '';
    }
    return runtime ? runtime.interpolate(raw, rowScope.value) : raw;
});

const muted = computed(() => props.node.props.muted === true);

const sizeClass = computed(() => {
    const raw = props.node.props.size;
    if (typeof raw === 'string' && raw in SIZE_CLASSES) {
        return SIZE_CLASSES[raw];
    }
    return SIZE_CLASSES.base;
});
</script>

<template>
    <p
        :data-form-field="node.path"
        :class="
            cn(
                'max-w-[72ch] text-start leading-relaxed',
                sizeClass,
                muted ? 'text-fb-muted' : 'text-fb-foreground',
            )
        "
    >
        {{ text }}
    </p>
</template>

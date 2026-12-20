<script setup lang="ts">
import { computed } from 'vue';
import { cn } from '../../../engine/cn';
import type { DisplaySchema } from '../../../types';

const props = defineProps<{
    node: DisplaySchema;
}>();

const SPACING_CLASSES: Record<string, string> = {
    sm: 'my-2',
    md: 'my-4',
    lg: 'my-6',
};

const label = computed<string | null>(() => {
    const raw = props.node.props.label ?? props.node.props.text;
    return typeof raw === 'string' && raw.trim().length > 0 ? raw.trim() : null;
});

const spacingClass = computed(() => {
    const raw = props.node.props.spacing;
    if (typeof raw === 'string' && raw in SPACING_CLASSES) {
        return SPACING_CLASSES[raw];
    }
    return SPACING_CLASSES.md;
});
</script>

<template>
    <div
        v-if="label"
        role="separator"
        :data-form-field="node.path"
        :class="cn('flex items-center gap-3', spacingClass)"
    >
        <span class="bg-fb-border h-px flex-1" aria-hidden="true" />
        <span class="text-fb-muted text-xs font-medium whitespace-nowrap">{{ label }}</span>
        <span class="bg-fb-border h-px flex-1" aria-hidden="true" />
    </div>
    <hr
        v-else
        :data-form-field="node.path"
        :class="cn('border-fb-border border-0 border-t', spacingClass)"
    />
</template>

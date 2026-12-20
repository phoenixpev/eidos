<script setup lang="ts">
import { computed } from 'vue';
import { cn } from '../../engine/cn';
import { ACTION_ALIGN_CLASSES } from '../../engine/theme';
import { DATA_SLOT } from '../../registry/constants';
import type { ActionAreaSchema, ActionSchema } from '../../types';
import ActionButton from './ActionButton.vue';

const {
    actions,
    sticky = false,
    disabled = false,
    parentVisible = true,
    parentDisabled = false,
    className = '',
} = defineProps<{
    actions: ActionAreaSchema;
    sticky?: boolean;
    disabled?: boolean;
    parentVisible?: boolean;
    parentDisabled?: boolean;
    className?: string;
}>();

const emit = defineEmits<{
    trigger: [action: ActionSchema];
}>();

const isSticky = computed(() => sticky || actions.position === 'footer_sticky');

const containerClasses = computed(() =>
    cn(
        'flex flex-wrap items-center gap-2 print:hidden',
        ACTION_ALIGN_CLASSES[actions.align] ?? ACTION_ALIGN_CLASSES.end,
        isSticky.value
            ? 'sticky bottom-0 z-10 -mx-1 border-t border-fb-border bg-fb-surface/95 px-1 py-3 backdrop-blur-xs'
            : 'pt-2',
        className,
    ),
);
</script>

<template>
    <div
        v-if="actions.items.length > 0"
        :data-slot="DATA_SLOT.actionArea"
        :class="containerClasses"
    >
        <slot :actions="actions.items">
            <ActionButton
                v-for="item in actions.items"
                :key="item.name"
                :action="item"
                :disabled="disabled"
                :parent-visible="parentVisible"
                :parent-disabled="parentDisabled"
                @trigger="emit('trigger', $event)"
            />
        </slot>
    </div>
</template>

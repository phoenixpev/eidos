<script setup lang="ts">
import { computed } from 'vue';

const props = withDefaults(
    defineProps<{
        count: number;
    }>(),
    {},
);

const emit = defineEmits<{
    click: [];
}>();

const label = computed<string>(() =>
    props.count === 1 ? '1 waiting' : `${props.count} waiting`,
);

const ariaLabel = computed<string>(() =>
    props.count === 1
        ? '1 offline submission waiting to send'
        : `${props.count} offline submissions waiting to send`,
);
</script>

<template>
    <span class="inline-flex items-center">
        <span role="status" aria-live="polite" aria-atomic="true" class="sr-only">
            {{ props.count > 0 ? ariaLabel : '' }}
        </span>
        <button
            v-if="props.count > 0"
            type="button"
            data-slot="outbox-indicator"
            :aria-label="ariaLabel"
            class="inline-flex items-center gap-1.5 rounded-full border border-fb-warning/50 bg-fb-warning/10 px-2.5 py-1 text-xs font-medium text-fb-warning fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
            @click="emit('click')"
        >
            <svg class="size-3.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <circle cx="12" cy="12" r="9" />
                <path d="M12 7v5l3 2" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
            <span aria-hidden="true" class="tabular-nums">{{ label }}</span>
        </button>
    </span>
</template>

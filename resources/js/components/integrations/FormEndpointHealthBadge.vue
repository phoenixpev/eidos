<script setup lang="ts">
import { computed } from 'vue';
import { cn } from '../../engine/cn';
import type { EndpointHealth } from '../../types/integrations';

const props = defineProps<{
    health: EndpointHealth;
}>();

const meta = computed<{ label: string; classes: string }>(() => {
    switch (props.health) {
        case 'healthy':
            return {
                label: 'Healthy',
                classes: 'border-fb-success/40 bg-fb-success/10 text-fb-success',
            };
        case 'degraded':
            return {
                label: 'Degraded',
                classes: 'border-fb-warning/50 bg-fb-warning/10 text-fb-warning',
            };
        case 'circuit_open':
            return {
                label: 'Circuit open',
                classes: 'border-fb-danger/50 bg-fb-danger/10 text-fb-danger',
            };
        default:
            return {
                label: 'Disabled',
                classes: 'border-fb-border bg-fb-surface-muted text-fb-muted',
            };
    }
});
</script>

<template>
    <span
        data-slot="endpoint-health-badge"
        :data-state="props.health"
        :class="
            cn(
                'inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-medium whitespace-nowrap',
                meta.classes,
            )
        "
    >
        <svg
            v-if="props.health === 'healthy'"
            class="size-3.5 shrink-0"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            aria-hidden="true"
        >
            <path d="M20 6 9 17l-5-5" stroke-linecap="round" stroke-linejoin="round" />
        </svg>
        <svg
            v-else-if="props.health === 'degraded'"
            class="size-3.5 shrink-0"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            aria-hidden="true"
        >
            <path d="M12 9v4m0 4h.01" stroke-linecap="round" />
            <path d="M10.3 3.9 2.6 17.5A2 2 0 0 0 4.3 20h15.4a2 2 0 0 0 1.7-2.5L13.7 3.9a2 2 0 0 0-3.4 0Z" />
        </svg>
        <svg
            v-else-if="props.health === 'circuit_open'"
            class="size-3.5 shrink-0"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            aria-hidden="true"
        >
            <circle cx="12" cy="12" r="9" />
            <path d="m15 9-6 6m0-6 6 6" stroke-linecap="round" />
        </svg>
        <svg
            v-else
            class="size-3.5 shrink-0"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            aria-hidden="true"
        >
            <circle cx="12" cy="12" r="9" />
            <path d="M8 12h8" stroke-linecap="round" />
        </svg>
        <span>{{ meta.label }}</span>
    </span>
</template>

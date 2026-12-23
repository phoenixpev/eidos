<script setup lang="ts">
import { computed } from 'vue';
import { cn } from '../../engine/cn';
import type { OptionCapacity } from '../../types/choice';

const props = withDefaults(
    defineProps<{
        capacity: OptionCapacity;
        id?: string;
        compact?: boolean;
        availableLabel?: string;
    }>(),
    {
        id: undefined,
        compact: false,
        availableLabel: 'Available',
    },
);

const labelText = computed<string>(() => {
    const { state, remaining } = props.capacity;
    if (state === 'full') {
        return 'Full';
    }
    if (state === 'waitlist') {
        return 'Full: join waitlist';
    }
    if (state === 'low') {
        if (remaining !== null) {
            return `${remaining} ${remaining === 1 ? 'place' : 'places'} left`;
        }
        return 'Limited availability';
    }
    if (remaining !== null) {
        return `${remaining} ${remaining === 1 ? 'place' : 'places'} left`;
    }
    return props.availableLabel;
});

const badgeClasses = computed<string>(() => {
    const base = 'inline-flex shrink-0 items-center gap-1 rounded-full border font-medium';
    const size = props.compact ? 'px-2 py-0.5 text-[11px] leading-tight' : 'px-2.5 py-0.5 text-xs';
    switch (props.capacity.state) {
        case 'full':
            return cn(base, size, 'border-fb-danger/50 bg-fb-danger/10 text-fb-foreground');
        case 'waitlist':
            return cn(base, size, 'border-fb-warning/50 bg-fb-warning/15 text-fb-foreground');
        case 'low':
            return cn(base, size, 'border-fb-warning/50 bg-fb-warning/10 text-fb-foreground');
        default:
            return cn(base, size, 'border-fb-success/40 bg-fb-success/10 text-fb-foreground');
    }
});

const iconClasses = computed<string>(() => {
    switch (props.capacity.state) {
        case 'full':
            return 'text-fb-danger';
        case 'waitlist':
        case 'low':
            return 'text-fb-warning';
        default:
            return 'text-fb-success';
    }
});
</script>

<template>
    <span
        :id="props.id"
        data-slot="option-capacity"
        :data-state="props.capacity.state"
        :class="badgeClasses"
    >
        <svg
            v-if="props.capacity.state === 'full'"
            :class="cn('size-3.5 shrink-0', iconClasses)"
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
            v-else-if="props.capacity.state === 'waitlist'"
            :class="cn('size-3.5 shrink-0', iconClasses)"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            aria-hidden="true"
        >
            <circle cx="12" cy="12" r="9" />
            <path d="M12 7v5l3 2" stroke-linecap="round" stroke-linejoin="round" />
        </svg>
        <svg
            v-else-if="props.capacity.state === 'low'"
            :class="cn('size-3.5 shrink-0', iconClasses)"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            aria-hidden="true"
        >
            <path
                d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"
                stroke-linejoin="round"
            />
            <path d="M12 9v4m0 4h.01" stroke-linecap="round" />
        </svg>
        <svg
            v-else
            :class="cn('size-3.5 shrink-0', iconClasses)"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            aria-hidden="true"
        >
            <circle cx="12" cy="12" r="9" />
            <path d="m8.5 12 2.5 2.5 4.5-5" stroke-linecap="round" stroke-linejoin="round" />
        </svg>

        <span>{{ labelText }}</span>
    </span>
</template>

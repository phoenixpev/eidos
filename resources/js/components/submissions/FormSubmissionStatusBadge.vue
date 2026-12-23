<script setup lang="ts">
import { computed } from 'vue';
import { cn } from '../../engine/cn';

const props = withDefaults(
    defineProps<{
        status: string;
        label?: string;
        overdue?: boolean;
    }>(),
    {
        label: undefined,
        overdue: false,
    },
);

const normalizedLabel = computed<string>(() => {
    if (props.label && props.label.trim().length > 0) {
        return props.label;
    }
    return props.status.replace(/_/g, ' ').replace(/\b\w/g, (ch) => ch.toUpperCase());
});

const badgeClasses = computed<string>(() => {
    if (props.overdue) {
        return 'border-fb-danger/40 bg-fb-danger/10 text-fb-danger';
    }
    switch (props.status) {
        case 'approved':
        case 'completed':
        case 'succeeded':
            return 'border-fb-success/40 bg-fb-success/10 text-fb-success';
        case 'rejected':
        case 'failed':
        case 'declined':
        case 'cancelled':
            return 'border-fb-danger/40 bg-fb-danger/10 text-fb-danger';
        case 'changes_requested':
        case 'pending':
        case 'retrying':
        case 'withdrawn':
            return 'border-fb-warning/40 bg-fb-warning/10 text-fb-warning';
        case 'in_review':
        case 'resubmitted':
        case 'submitted':
        case 'queued':
        case 'processing':
            return 'border-fb-primary/40 bg-fb-primary/10 text-fb-primary';
        default:
            return 'border-fb-border bg-fb-surface-muted text-fb-foreground';
    }
});

const iconKind = computed<'check' | 'x' | 'alert' | 'clock' | 'dot'>(() => {
    if (props.overdue) {
        return 'alert';
    }
    switch (props.status) {
        case 'approved':
        case 'completed':
        case 'succeeded':
            return 'check';
        case 'rejected':
        case 'failed':
        case 'declined':
        case 'cancelled':
            return 'x';
        case 'changes_requested':
        case 'withdrawn':
            return 'alert';
        case 'pending':
        case 'queued':
        case 'processing':
        case 'in_review':
        case 'retrying':
            return 'clock';
        default:
            return 'dot';
    }
});
</script>

<template>
    <span
        data-slot="submission-status-badge"
        :data-state="props.status"
        :class="
            cn(
                'inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-medium whitespace-nowrap',
                badgeClasses,
            )
        "
    >
        <svg
            v-if="iconKind === 'check'"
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
            v-else-if="iconKind === 'x'"
            class="size-3.5 shrink-0"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            aria-hidden="true"
        >
            <path d="M18 6 6 18M6 6l12 12" stroke-linecap="round" />
        </svg>
        <svg
            v-else-if="iconKind === 'alert'"
            class="size-3.5 shrink-0"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            aria-hidden="true"
        >
            <circle cx="12" cy="12" r="9" />
            <path d="M12 8v4m0 4h.01" stroke-linecap="round" />
        </svg>
        <svg
            v-else-if="iconKind === 'clock'"
            class="size-3.5 shrink-0"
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
            v-else
            class="size-2 shrink-0 fill-current"
            viewBox="0 0 8 8"
            aria-hidden="true"
        >
            <circle cx="4" cy="4" r="3" />
        </svg>
        <span>{{ normalizedLabel }}</span>
        <span v-if="props.overdue" class="sr-only"> (overdue)</span>
    </span>
</template>

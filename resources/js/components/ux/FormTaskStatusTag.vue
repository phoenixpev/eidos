<script setup lang="ts">
import { computed } from 'vue';
import { cn } from '../../engine/cn';
import type { TaskStatus } from '../../types/ux';

const STATUS_META: Record<TaskStatus, { label: string; classes: string }> = {
    not_started: {
        label: 'Not started',
        classes: 'border-fb-border bg-fb-surface-muted text-fb-foreground',
    },
    in_progress: {
        label: 'In progress',
        classes: 'border-fb-warning/60 bg-fb-warning/10 text-fb-foreground',
    },
    completed: {
        label: 'Completed',
        classes: 'border-fb-success/60 bg-fb-success/10 text-fb-foreground',
    },
    cannot_start_yet: {
        label: 'Cannot start yet',
        classes: 'border-fb-border-subtle bg-fb-surface-muted/70 text-fb-muted',
    },
    not_applicable: {
        label: 'Not applicable',
        classes: 'border-fb-border-subtle bg-fb-surface text-fb-muted',
    },
};

const { status, id } = defineProps<{
    status: TaskStatus;
    id?: string;
}>();

const meta = computed(() => STATUS_META[status] ?? STATUS_META.not_started);
</script>

<template>
    <span
        :id="id"
        data-slot="task-status-tag"
        :data-state="status"
        :class="
            cn(
                'inline-flex shrink-0 items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-medium whitespace-nowrap',
                meta.classes,
            )
        "
    >
        <svg
            v-if="status === 'completed'"
            class="size-3.5 shrink-0 text-fb-success"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2.25"
            stroke-linecap="round"
            stroke-linejoin="round"
            aria-hidden="true"
        >
            <path d="M20 6 9 17l-5-5" />
        </svg>
        <svg
            v-else-if="status === 'in_progress'"
            class="size-3.5 shrink-0 text-fb-warning"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            stroke-linecap="round"
            stroke-linejoin="round"
            aria-hidden="true"
        >
            <circle cx="12" cy="12" r="9" />
            <path d="M12 7v5l3 2" />
        </svg>
        <svg
            v-else-if="status === 'cannot_start_yet'"
            class="size-3.5 shrink-0 text-fb-muted"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            stroke-linecap="round"
            stroke-linejoin="round"
            aria-hidden="true"
        >
            <rect width="14" height="10" x="5" y="11" rx="2" />
            <path d="M8 11V7a4 4 0 0 1 8 0v4" />
        </svg>
        <svg
            v-else-if="status === 'not_applicable'"
            class="size-3.5 shrink-0 text-fb-muted"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            stroke-linecap="round"
            stroke-linejoin="round"
            aria-hidden="true"
        >
            <path d="M5 12h14" />
        </svg>
        <svg
            v-else
            class="size-3.5 shrink-0 text-fb-muted"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            aria-hidden="true"
        >
            <circle cx="12" cy="12" r="8" />
        </svg>
        <span>{{ meta.label }}</span>
    </span>
</template>

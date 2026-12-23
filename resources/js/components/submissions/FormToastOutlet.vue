<script setup lang="ts">
import type { FormToastItem, FormToastTone } from '../../types/submissions';

const props = defineProps<{
    toasts: FormToastItem[];
}>();

const emit = defineEmits<{
    dismiss: [id: string];
}>();

function toneClasses(tone: FormToastTone = 'info'): string {
    switch (tone) {
        case 'success':
            return 'border-fb-success/40 bg-fb-surface text-fb-foreground';
        case 'warning':
            return 'border-fb-warning/50 bg-fb-surface text-fb-foreground';
        case 'danger':
            return 'border-fb-danger/50 bg-fb-surface text-fb-danger';
        default:
            return 'border-fb-border bg-fb-surface text-fb-foreground';
    }
}
</script>

<template>
    <div
        role="region"
        data-slot="toast-outlet"
        aria-label="Notifications"
        aria-live="polite"
        class="pointer-events-none fixed end-4 bottom-4 z-50 flex w-[calc(100vw-2rem)] max-w-sm flex-col gap-2"
    >
        <div
            v-for="toast in props.toasts"
            :key="toast.id"
            :role="toast.tone === 'danger' ? 'alert' : 'status'"
            :aria-live="toast.tone === 'danger' ? 'assertive' : 'polite'"
            :class="[
                'pointer-events-auto flex items-start justify-between gap-3 rounded-[var(--radius-fb-card)] border px-4 py-3 text-sm shadow-lg',
                toneClasses(toast.tone),
            ]"
        >
            <div class="min-w-0 flex-1 space-y-0.5">
                <p class="font-medium text-fb-foreground">{{ toast.title }}</p>
                <p v-if="toast.description" class="text-xs text-fb-muted">
                    {{ toast.description }}
                </p>
                <button
                    v-if="toast.actionLabel && toast.onAction"
                    type="button"
                    class="mt-1 inline-flex items-center text-xs font-semibold text-fb-primary underline underline-offset-4 fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    @click="toast.onAction?.()"
                >
                    {{ toast.actionLabel }}
                </button>
            </div>
            <button
                v-if="toast.dismissible !== false"
                type="button"
                aria-label="Dismiss notification"
                class="inline-flex shrink-0 items-center justify-center rounded-[var(--radius-fb-input)] p-1 text-fb-muted fb-touch-target hover:bg-fb-surface-muted hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                @click="emit('dismiss', toast.id)"
            >
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M18 6 6 18M6 6l12 12" stroke-linecap="round" />
                </svg>
            </button>
        </div>
    </div>
</template>

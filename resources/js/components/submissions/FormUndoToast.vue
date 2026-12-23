<script setup lang="ts">
import { computed } from 'vue';
import { useUndoSend } from '../../composables/useUndoSend';
import type { QueuedSubmissionState } from '../../types/submissions';

const props = withDefaults(
    defineProps<{
        queuedState: QueuedSubmissionState | null;
        contextToken?: string | null;
        clockSkewMs?: number;
    }>(),
    {
        contextToken: null,
        clockSkewMs: 500,
    },
);

const emit = defineEmits<{
    cancelled: [payload: { id: string }];
    expired: [payload: { id: string; reference: string }];
    conflict: [payload: { id: string }];
}>();

const stateRef = computed(() => props.queuedState);

const undoState = useUndoSend(stateRef, {
    contextToken: computed(() => props.contextToken),
    clockSkewMs: props.clockSkewMs,
    onCancelled: (payload) => emit('cancelled', payload),
    onExpired: (payload) => emit('expired', payload),
    onConflict: (payload) => emit('conflict', payload),
});
</script>

<template>
    <div>
        <!-- Single persistent start + 3-second polite announcement; never moves focus -->
        <span role="status" aria-live="polite" aria-atomic="true" class="sr-only">
            {{ undoState.announcement.value }}
        </span>

        <div
            v-if="props.queuedState && undoState.status.value !== 'idle'"
            data-slot="undo-toast"
            :data-state="undoState.status.value"
            class="flex flex-wrap items-center justify-between gap-3 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface px-4 py-3 text-sm text-fb-foreground shadow-md motion-safe:transition-transform motion-safe:duration-150"
        >

        <div class="min-w-0 flex-1">
            <template v-if="undoState.status.value === 'pending' || undoState.status.value === 'cancelling'">
                <span>Submission sent.</span>
                <span aria-hidden="true" class="ms-1 text-fb-muted tabular-nums">
                    Undo ({{ undoState.remainingSeconds.value }}s)
                </span>
            </template>
            <template v-else-if="undoState.status.value === 'cancelled'">
                <span>Submission cancelled. Your answers are still here.</span>
            </template>
            <template v-else-if="undoState.status.value === 'expired'">
                <span>{{ undoState.error.value ?? 'Too late to undo — your submission is being processed.' }}</span>
            </template>
            <template v-else>
                <span class="text-fb-danger">{{ undoState.error.value ?? 'Unable to cancel submission.' }}</span>
            </template>
        </div>

        <button
            v-if="undoState.canUndo.value"
            type="button"
            data-slot="undo-send-button"
            :disabled="undoState.status.value === 'cancelling'"
            class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface-muted px-3 py-1.5 text-xs font-semibold text-fb-foreground fb-touch-target hover:bg-fb-border/40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:opacity-50"
            @click="undoState.undo()"
        >
            {{ undoState.status.value === 'cancelling' ? 'Cancelling…' : 'Undo' }}
        </button>
        </div>
    </div>
</template>

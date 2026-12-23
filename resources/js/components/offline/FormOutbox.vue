<script setup lang="ts">
import {
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogRoot,
    DialogTitle,
} from 'reka-ui';
import { shallowRef } from 'vue';
import type { OfflineQueueItem, OfflineQueueStatus } from '../../types/offline';

const props = withDefaults(
    defineProps<{
        items: OfflineQueueItem[];
        replaying?: boolean;
    }>(),
    {
        replaying: false,
    },
);

const emit = defineEmits<{
    replay: [];
    discard: [clientItemId: string];
    export: [clientItemId: string];
    open: [clientItemId: string];
}>();

const discardTarget = shallowRef<OfflineQueueItem | null>(null);
const discardDialogOpen = shallowRef(false);

const STATUS_LABELS: Record<OfflineQueueStatus, string> = {
    queued: 'Queued',
    uploading: 'Uploading files',
    submitting: 'Sending',
    submitted: 'Sent',
    retry_wait: 'Waiting to retry',
    auth_required: 'Sign in required',
    needs_attention: 'Needs attention',
    conflict: 'Conflict',
    failed: 'Failed',
};

function statusClasses(status: OfflineQueueStatus): string {
    switch (status) {
        case 'submitted':
            return 'border-fb-success/40 bg-fb-success/10 text-fb-success';
        case 'failed':
        case 'conflict':
            return 'border-fb-danger/40 bg-fb-danger/10 text-fb-danger';
        case 'auth_required':
        case 'needs_attention':
        case 'retry_wait':
            return 'border-fb-warning/50 bg-fb-warning/10 text-fb-warning';
        default:
            return 'border-fb-primary/40 bg-fb-primary/10 text-fb-primary';
    }
}

function promptDiscard(item: OfflineQueueItem): void {
    discardTarget.value = item;
    discardDialogOpen.value = true;
}

function confirmDiscard(): void {
    if (discardTarget.value) {
        emit('discard', discardTarget.value.clientItemId);
    }
    discardDialogOpen.value = false;
    discardTarget.value = null;
}
</script>

<template>
    <section
        data-form-outbox
        data-slot="outbox"
        class="space-y-4 rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-4 text-fb-foreground"
        aria-label="Offline submission outbox"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-sm font-semibold">Outbox ({{ props.items.length }})</h2>
            <button
                v-if="props.items.length > 0"
                type="button"
                :disabled="props.replaying"
                class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-xs font-medium fb-touch-target hover:bg-fb-surface-muted disabled:opacity-50"
                @click="emit('replay')"
            >
                {{ props.replaying ? 'Sending…' : 'Retry all' }}
            </button>
        </div>

        <p v-if="props.items.length === 0" class="text-sm text-fb-muted">
            Your offline outbox is empty.
        </p>

        <ul v-else class="divide-y divide-fb-border-subtle">
            <li
                v-for="item in props.items"
                :key="item.clientItemId"
                :data-form-outbox-item="item.clientItemId"
                :data-state="item.status"
                class="flex flex-wrap items-start justify-between gap-3 py-3 text-sm"
            >
                <div class="min-w-0 flex-1 space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-medium">{{ item.formLabel }}</span>
                        <span
                            :class="[
                                'inline-flex items-center rounded-full border px-2 py-0.5 text-xs font-medium',
                                statusClasses(item.status),
                            ]"
                        >
                            {{ STATUS_LABELS[item.status] }}
                        </span>
                    </div>
                    <p class="text-xs text-fb-muted">
                        <code class="font-mono font-semibold text-fb-foreground tabular-nums">
                            {{ item.serverReference ?? item.localReference }}
                        </code>
                        · Saved <time :datetime="item.capturedAt">{{ item.capturedAt }}</time>
                    </p>
                    <p v-if="item.lastError" class="text-xs text-fb-danger">
                        {{ item.lastError.message }}
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-1.5">
                    <button
                        v-if="item.status === 'needs_attention' || item.status === 'conflict'"
                        type="button"
                        class="rounded-[var(--radius-fb-input)] bg-fb-primary px-2.5 py-1 text-xs font-medium text-fb-primary-foreground fb-touch-target"
                        @click="emit('open', item.clientItemId)"
                    >
                        Open
                    </button>
                    <button
                        type="button"
                        class="rounded-[var(--radius-fb-input)] border border-fb-border px-2.5 py-1 text-xs font-medium fb-touch-target hover:bg-fb-surface-muted"
                        @click="emit('export', item.clientItemId)"
                    >
                        Export
                    </button>
                    <button
                        v-if="item.status !== 'submitted'"
                        type="button"
                        class="rounded-[var(--radius-fb-input)] border border-fb-danger px-2.5 py-1 text-xs font-medium text-fb-danger fb-touch-target hover:bg-fb-danger/10"
                        @click="promptDiscard(item)"
                    >
                        Discard
                    </button>
                </div>
            </li>
        </ul>

        <DialogRoot v-model:open="discardDialogOpen">
            <DialogPortal>
                <DialogOverlay class="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px]" />
                <DialogContent
                    class="fixed start-1/2 top-1/2 z-50 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-fb-foreground shadow-xl focus:outline-none rtl:translate-x-1/2"
                >
                    <DialogTitle class="text-base font-semibold">Discard queued submission?</DialogTitle>
                    <DialogDescription class="mt-1 text-sm text-fb-muted">
                        This permanently removes "{{ discardTarget?.localReference }}" and any attached offline files from this device.
                    </DialogDescription>
                    <div class="mt-5 flex justify-end gap-2">
                        <DialogClose as-child>
                            <button type="button" class="rounded-[var(--radius-fb-input)] border border-fb-border px-3.5 py-2 text-sm fb-touch-target">
                                Cancel
                            </button>
                        </DialogClose>
                        <button
                            type="button"
                            class="rounded-[var(--radius-fb-input)] bg-fb-danger px-3.5 py-2 text-sm font-medium text-fb-danger-foreground fb-touch-target"
                            @click="confirmDiscard"
                        >
                            Discard
                        </button>
                    </div>
                </DialogContent>
            </DialogPortal>
        </DialogRoot>
    </section>
</template>

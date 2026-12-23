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

const props = defineProps<{
    open: boolean;
    pendingCount: number;
}>();

const emit = defineEmits<{
    'update:open': [value: boolean];
    'clear-and-logout': [];
    'keep-and-stay': [];
    'export-first': [];
}>();
</script>

<template>
    <DialogRoot :open="props.open" @update:open="emit('update:open', $event)">
        <DialogPortal>
            <DialogOverlay class="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px]" />
            <DialogContent
                data-slot="outbox-logout-guard"
                class="fixed start-1/2 top-1/2 z-50 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-fb-foreground shadow-xl focus:outline-none rtl:translate-x-1/2"
            >
                <DialogTitle class="text-base font-semibold text-fb-foreground">
                    Unsent offline submissions
                </DialogTitle>
                <DialogDescription class="mt-1.5 text-sm text-fb-muted">
                    You have {{ props.pendingCount }}
                    {{ props.pendingCount === 1 ? 'submission' : 'submissions' }}
                    waiting in your offline outbox. Signing out and clearing local data will permanently delete them from this browser.
                </DialogDescription>

                <div class="mt-5 flex flex-wrap justify-end gap-2">
                    <DialogClose as-child>
                        <button
                            type="button"
                            class="rounded-[var(--radius-fb-input)] border border-fb-border px-3.5 py-2 text-sm font-medium fb-touch-target hover:bg-fb-surface-muted"
                            @click="emit('keep-and-stay')"
                        >
                            Stay signed in
                        </button>
                    </DialogClose>
                    <button
                        type="button"
                        class="rounded-[var(--radius-fb-input)] border border-fb-border px-3.5 py-2 text-sm font-medium fb-touch-target hover:bg-fb-surface-muted"
                        @click="emit('export-first')"
                    >
                        Export first
                    </button>
                    <button
                        type="button"
                        class="rounded-[var(--radius-fb-input)] bg-fb-danger px-3.5 py-2 text-sm font-medium text-fb-danger-foreground fb-touch-target hover:opacity-90"
                        @click="emit('clear-and-logout')"
                    >
                        Clear &amp; sign out
                    </button>
                </div>
            </DialogContent>
        </DialogPortal>
    </DialogRoot>
</template>

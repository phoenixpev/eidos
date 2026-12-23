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
import { shallowRef, useId, useTemplateRef, watch } from 'vue';

const props = withDefaults(
    defineProps<{
        open: boolean;
        reasonRequired?: boolean;
        processing?: boolean;
        error?: string | null;
    }>(),
    {
        reasonRequired: false,
        processing: false,
        error: null,
    },
);

const emit = defineEmits<{
    'update:open': [value: boolean];
    decline: [reason: string];
}>();

const idBase = useId();
const reasonId = `${idBase}-reason`;
const errorId = `${idBase}-error`;
const reasonInputRef = useTemplateRef<HTMLTextAreaElement>('reasonInput');

const reason = shallowRef('');
const localError = shallowRef<string | null>(null);
let lastTriggerEl: HTMLElement | null = null;

watch(
    () => props.open,
    (nextOpen, prevOpen) => {
        if (nextOpen && !prevOpen) {
            if (typeof document !== 'undefined' && document.activeElement instanceof HTMLElement) {
                lastTriggerEl = document.activeElement;
            }
            reason.value = '';
            localError.value = null;
        }
    },
);

function handleCloseAutoFocus(event: Event): void {
    if (lastTriggerEl && lastTriggerEl.isConnected) {
        event.preventDefault();
        lastTriggerEl.focus();
    }
    lastTriggerEl = null;
}

function handleSubmit(): void {
    if (props.processing) {
        return;
    }
    const trimmed = reason.value.trim();
    if (props.reasonRequired && trimmed.length === 0) {
        localError.value = 'Please enter a reason for declining.';
        reasonInputRef.value?.focus();
        return;
    }
    if (trimmed.length > 2000) {
        localError.value = 'Reason must not exceed 2000 characters.';
        reasonInputRef.value?.focus();
        return;
    }
    localError.value = null;
    emit('decline', trimmed);
}
</script>

<template>
    <DialogRoot :open="props.open" @update:open="(v) => { if (!v && props.processing) return; emit('update:open', v); }">
        <DialogPortal>
            <DialogOverlay class="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px]" />
            <DialogContent
                data-slot="decline-dialog"
                class="fixed start-1/2 top-1/2 z-50 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-fb-foreground shadow-xl focus:outline-none rtl:translate-x-1/2"
                @close-auto-focus="handleCloseAutoFocus"
                @escape-key-down="(event) => { if (props.processing) event.preventDefault(); }"
                @pointer-down-outside="(event) => { if (props.processing) event.preventDefault(); }"
            >
                <DialogTitle class="text-base font-semibold text-fb-foreground">
                    Decline to sign
                </DialogTitle>
                <DialogDescription class="mt-1 text-sm text-fb-muted">
                    This stops the signing request and notifies the sender.
                </DialogDescription>

                <form class="mt-4 space-y-4" novalidate @submit.prevent="handleSubmit">
                    <div
                        v-if="localError || props.error"
                        :id="errorId"
                        role="alert"
                        class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3 py-2 text-sm text-fb-danger"
                    >
                        {{ localError || props.error }}
                    </div>

                    <div class="space-y-1.5">
                        <label :for="reasonId" class="block text-sm font-medium text-fb-foreground">
                            Reason
                            <span v-if="props.reasonRequired" class="text-fb-danger"> (required)</span>
                            <span v-else class="text-fb-muted"> (optional)</span>
                        </label>
                        <textarea
                            :id="reasonId"
                            ref="reasonInput"
                            v-model="reason"
                            rows="4"
                            maxlength="2000"
                            :aria-required="props.reasonRequired ? 'true' : undefined"
                            :aria-invalid="localError ? 'true' : undefined"
                            :aria-describedby="localError || props.error ? errorId : undefined"
                            class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        />
                        <p class="text-end text-xs text-fb-muted tabular-nums">
                            {{ reason.length }} / 2000
                        </p>
                    </div>

                    <div class="flex justify-end gap-2">
                        <DialogClose as-child>
                            <button
                                type="button"
                                class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-4 py-2 text-sm font-medium fb-touch-target hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            >
                                Cancel
                            </button>
                        </DialogClose>
                        <button
                            type="submit"
                            :disabled="props.processing"
                            class="rounded-[var(--radius-fb-input)] bg-fb-danger px-4 py-2 text-sm font-medium text-fb-danger-foreground fb-touch-target hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-danger disabled:opacity-50"
                        >
                            {{ props.processing ? 'Declining…' : 'Decline to sign' }}
                        </button>
                    </div>
                </form>
            </DialogContent>
        </DialogPortal>
    </DialogRoot>
</template>

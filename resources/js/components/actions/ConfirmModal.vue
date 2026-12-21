<script setup lang="ts">
import {
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogRoot,
    DialogTitle,
} from 'reka-ui';
import { computed, getCurrentInstance, inject, type InjectionKey } from 'vue';
import { useFormBuilderRegistry } from '../../composables/context';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import { DATA_SLOT } from '../../registry/constants';

// Shared via Symbol.for() to avoid circular module imports with FormModal.vue.
const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

const {
    open,
    title,
    description,
    confirmLabel = 'Confirm',
    cancelLabel = 'Cancel',
    destructive = false,
    loading = false,
} = defineProps<{
    open: boolean;
    title: string;
    description: string;
    confirmLabel?: string;
    cancelLabel?: string;
    destructive?: boolean;
    loading?: boolean;
}>();

const emit = defineEmits<{
    'update:open': [value: boolean];
    confirm: [];
    cancel: [];
}>();

const registry = useFormBuilderRegistry();
const loaderIcon = computed(() => registry.resolveIcon('loader-circle'));
const parentModalDepth = getCurrentInstance() ? inject(FORM_MODAL_DEPTH_KEY, 0) : 0;
const modalZIndexStyle = { zIndex: 50 + parentModalDepth * 10 };

const confirmClasses = computed(() =>
    cn(
        'inline-flex items-center justify-center gap-2 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target',
        'motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
        destructive ? ACTION_VARIANT_CLASSES.destructive : ACTION_VARIANT_CLASSES.primary,
    ),
);

const cancelClasses = computed(() =>
    cn(
        'inline-flex items-center justify-center gap-2 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target',
        'motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
        ACTION_VARIANT_CLASSES.outline,
    ),
);

function handleOpenChange(nextOpen: boolean): void {
    if (loading && !nextOpen) {
        return;
    }
    emit('update:open', nextOpen);
    if (!nextOpen) {
        emit('cancel');
    }
}

function handleEscapeOrOutside(event: Event): void {
    if (loading) {
        event.preventDefault();
    }
}

function handleCancel(): void {
    if (loading) {
        return;
    }
    emit('update:open', false);
    emit('cancel');
}

function handleConfirm(): void {
    if (loading) {
        return;
    }
    emit('confirm');
}
</script>

<template>
    <DialogRoot :open="open" @update:open="handleOpenChange">
        <DialogPortal>
            <DialogOverlay
                :style="modalZIndexStyle"
                class="fixed inset-0 bg-black/50 backdrop-blur-[1px] motion-safe:transition-opacity"
            />
            <DialogContent
                :data-slot="DATA_SLOT.modalContent"
                :data-state="open ? 'open' : 'closed'"
                :style="modalZIndexStyle"
                class="fixed start-1/2 top-1/2 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-fb-foreground shadow-xl focus:outline-none rtl:translate-x-1/2"
                @escape-key-down="handleEscapeOrOutside"
                @pointer-down-outside="handleEscapeOrOutside"
            >
                <div class="space-y-2 text-start">
                    <DialogTitle class="text-base font-semibold text-fb-foreground">
                        {{ title }}
                    </DialogTitle>
                    <DialogDescription class="text-sm text-fb-muted">
                        {{ description }}
                    </DialogDescription>
                </div>

                <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button
                        type="button"
                        :disabled="loading"
                        :class="cancelClasses"
                        @click="handleCancel"
                    >
                        {{ cancelLabel }}
                    </button>
                    <button
                        type="button"
                        :disabled="loading"
                        :class="confirmClasses"
                        @click="handleConfirm"
                    >
                        <component
                            :is="loaderIcon"
                            v-if="loading && loaderIcon"
                            class="size-4 motion-safe:animate-spin"
                            aria-hidden="true"
                        />
                        <svg
                            v-else-if="loading"
                            class="size-4 motion-safe:animate-spin"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            aria-hidden="true"
                        >
                            <circle cx="12" cy="12" r="9" class="opacity-25" />
                            <path d="M21 12a9 9 0 0 0-9-9" stroke-linecap="round" />
                        </svg>
                        <span>{{ confirmLabel }}</span>
                    </button>
                </div>
            </DialogContent>
        </DialogPortal>
    </DialogRoot>
</template>

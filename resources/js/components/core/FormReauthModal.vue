<script setup lang="ts">
import {
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogRoot,
    DialogTitle,
} from 'reka-ui';
import {
    computed,
    getCurrentInstance,
    inject,
    nextTick,
    useTemplateRef,
    watch,
    type Component,
    type InjectionKey,
} from 'vue';
import { useFormBuilderRegistry } from '../../composables/context';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import { sanitizeSameOriginUrl } from '../../engine/urlSafety';

const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

const props = withDefaults(
    defineProps<{
        open: boolean;
        title?: string;
        description?: string;
        reauthComponent?: Component | null;
        reauthStartUrl?: string | null;
        popupBlocked?: boolean;
        resubmitConfirm?: boolean;
        returnFocusTo?: HTMLElement | null;
    }>(),
    {
        title: 'Sign in to continue',
        description: 'Your session expired. Sign in again to keep your answers and continue.',
        reauthComponent: null,
        reauthStartUrl: null,
        popupBlocked: false,
        resubmitConfirm: false,
        returnFocusTo: null,
    },
);

const emit = defineEmits<{
    'update:open': [value: boolean];
    success: [];
    cancel: [];
    resubmit: [];
    dismissResubmit: [];
    retryPopup: [];
}>();

const registry = useFormBuilderRegistry();
const submitButtonRef = useTemplateRef<HTMLButtonElement>('submitButton');

const parentModalDepth = getCurrentInstance() ? inject(FORM_MODAL_DEPTH_KEY, 0) : 0;
const modalZIndexStyle = computed(() => ({ zIndex: 50 + parentModalDepth * 10 }));

const resolvedReauthComponent = computed<Component | null>(
    () => props.reauthComponent ?? registry.resolveComponent('reauth'),
);

const safeReauthStartUrl = computed<string | null>(() =>
    sanitizeSameOriginUrl(props.reauthStartUrl ?? null),
);

const liveAnnouncement = computed<string>(() => {
    if (props.resubmitConfirm) {
        return "You're signed in again. Submit your form now?";
    }
    if (props.popupBlocked) {
        return 'Pop-up blocked — continue sign-in in this window.';
    }
    return '';
});

watch(
    () => props.resubmitConfirm,
    async (next, prev) => {
        if (next && !prev && props.open) {
            await nextTick();
            submitButtonRef.value?.focus();
        }
    },
);

function handleOpenAutoFocus(event: Event): void {
    if (props.resubmitConfirm) {
        event.preventDefault();
        void nextTick(() => {
            submitButtonRef.value?.focus();
        });
    }
}

function handleOpenChange(nextOpen: boolean): void {
    emit('update:open', nextOpen);
    if (!nextOpen) {
        if (props.resubmitConfirm) {
            emit('dismissResubmit');
        } else {
            emit('cancel');
        }
    }
}

function handleSuccess(): void {
    emit('success');
}

function handleCancel(): void {
    emit('update:open', false);
    emit('cancel');
}

function handleResubmit(): void {
    emit('resubmit');
}

function handleDismissResubmit(): void {
    emit('update:open', false);
    emit('dismissResubmit');
}

function handleCloseAutoFocus(event: Event): void {
    const target = props.returnFocusTo;
    if (target && target.isConnected) {
        event.preventDefault();
        target.focus();
    }
}
</script>

<template>
    <DialogRoot :open="props.open" @update:open="handleOpenChange">
        <DialogPortal>
            <DialogOverlay
                :style="modalZIndexStyle"
                class="fixed inset-0 bg-black/50 backdrop-blur-[1px] motion-safe:transition-opacity"
            />
            <DialogContent
                data-slot="reauth-modal"
                :data-state="props.open ? 'open' : 'closed'"
                :style="modalZIndexStyle"
                class="fixed start-1/2 top-1/2 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-5 text-start text-fb-foreground shadow-xl focus:outline-none sm:p-6 rtl:translate-x-1/2 motion-safe:transition-opacity motion-safe:duration-150"
                @open-auto-focus="handleOpenAutoFocus"
                @close-auto-focus="handleCloseAutoFocus"
            >
                <div class="space-y-2">
                    <DialogTitle class="text-base font-semibold text-fb-foreground">
                        {{ props.resubmitConfirm ? 'Signed in' : props.title }}
                    </DialogTitle>
                    <DialogDescription class="text-sm text-fb-muted">
                        {{
                            props.resubmitConfirm
                                ? "You're signed in again. Submit your form now?"
                                : props.description
                        }}
                    </DialogDescription>
                </div>

                <span
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                    class="sr-only"
                >
                    {{ liveAnnouncement }}
                </span>

                <p
                    v-if="props.popupBlocked && !props.resubmitConfirm"
                    class="mt-3 rounded-[var(--radius-fb-input)] border border-fb-warning/40 bg-fb-warning/10 px-3 py-2 text-sm text-fb-foreground"
                >
                    Pop-up blocked — continue sign-in in this window.
                </p>

                <div v-if="props.resubmitConfirm" class="mt-6 flex flex-wrap items-center justify-end gap-2">
                    <button
                        type="button"
                        :class="
                            cn(
                                'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                                ACTION_VARIANT_CLASSES.outline,
                            )
                        "
                        @click="handleDismissResubmit"
                    >
                        Not now
                    </button>
                    <button
                        ref="submitButton"
                        type="button"
                        :class="
                            cn(
                                'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                                ACTION_VARIANT_CLASSES.primary,
                            )
                        "
                        @click="handleResubmit"
                    >
                        Submit
                    </button>
                </div>

                <div v-else class="mt-5 space-y-4">
                    <component
                        :is="resolvedReauthComponent"
                        v-if="resolvedReauthComponent"
                        :on-success="handleSuccess"
                        :on-cancel="handleCancel"
                    />
                    <div
                        v-else
                        class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted p-3 text-sm text-fb-muted"
                    >
                        No inline sign-in component is registered. Please sign in in another tab or reload this page to continue.
                    </div>

                    <div v-if="!resolvedReauthComponent" class="flex flex-wrap justify-end gap-2">
                        <a
                            v-if="props.popupBlocked && safeReauthStartUrl"
                            :href="safeReauthStartUrl"
                            target="_blank"
                            rel="noopener noreferrer"
                            :class="
                                cn(
                                    'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                                    ACTION_VARIANT_CLASSES.primary,
                                )
                            "
                        >
                            Open sign-in window<span class="sr-only"> (opens in a new tab)</span>
                        </a>
                        <button
                            v-else-if="props.popupBlocked"
                            type="button"
                            :class="
                                cn(
                                    'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                                    ACTION_VARIANT_CLASSES.primary,
                                )
                            "
                            @click="emit('retryPopup')"
                        >
                            Open sign-in window
                        </button>
                        <button
                            type="button"
                            :class="
                                cn(
                                    'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                                    ACTION_VARIANT_CLASSES.outline,
                                )
                            "
                            @click="handleCancel"
                        >
                            Cancel
                        </button>
                    </div>
                </div>
            </DialogContent>
        </DialogPortal>
    </DialogRoot>
</template>

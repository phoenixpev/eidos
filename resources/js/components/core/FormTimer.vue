<script setup lang="ts">
import {
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogOverlay,
    AlertDialogPortal,
    AlertDialogRoot,
    AlertDialogTitle,
} from 'reka-ui';
import {
    computed,
    getCurrentInstance,
    inject,
    nextTick,
    onBeforeUnmount,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
    type InjectionKey,
} from 'vue';
import {
    FINAL_ASSERTIVE_THRESHOLD_SECONDS,
    computeTimerVisualState,
    formatRemainingAnnouncement,
    formatTimerDuration,
    getEffectivePromptSeconds,
} from '../../composables/useFormTimer';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import type { TimerScope, TimerState, TimerVisualState } from '../../types/timer';

const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

const props = withDefaults(
    defineProps<{
        timer: TimerState;
        remainingMs: number;
        label?: string;
        stepLabel?: string | null;
        secondary?: boolean;
        suppressLiveRegions?: boolean;
        extensionPromptOpen?: boolean;
        pendingAction?: boolean;
        politeAnnouncement?: string;
        assertiveAnnouncement?: string;
        returnFocusTo?: HTMLElement | null;
    }>(),
    {
        label: 'Time remaining',
        stepLabel: null,
        secondary: false,
        suppressLiveRegions: false,
        extensionPromptOpen: undefined,
        pendingAction: false,
        politeAnnouncement: undefined,
        assertiveAnnouncement: undefined,
        returnFocusTo: null,
    },
);

const emit = defineEmits<{
    extend: [scope: TimerScope];
    'dismiss-extend': [scope: TimerScope];
    pause: [scope: TimerScope];
    resume: [scope: TimerScope];
}>();

const dialogTitleId = useId();
const extendButtonRef = useTemplateRef<HTMLButtonElement>('extendButton');

const parentModalDepth = getCurrentInstance() ? inject(FORM_MODAL_DEPTH_KEY, 0) : 0;
const modalZIndexStyle = computed(() => ({ zIndex: 50 + parentModalDepth * 10 }));

const internalPolite = shallowRef<string>('');
const internalAssertive = shallowRef<string>('');
const dismissedDeadlineKeys = shallowRef<ReadonlySet<string>>(new Set());

const announcedThresholds = new Map<string, Set<number>>();
const assertiveFiredKeys = new Set<string>();
let lastFocusedBeforeDialog: HTMLElement | null = null;
let pendingFocusRestore = false;

const currentKey = computed<string>(() => `${props.timer.id}|${props.timer.deadlineAt ?? 'none'}`);

const visualState = computed<TimerVisualState>(() =>
    computeTimerVisualState(props.timer, props.remainingMs),
);

const formattedTime = computed<string>(() => formatTimerDuration(props.remainingMs));

const effectiveLabel = computed<string>(() =>
    props.stepLabel ? `${props.stepLabel}: ${props.label}` : props.label,
);

const statusText = computed<string | null>(() => {
    switch (visualState.value) {
        case 'paused':
            return 'Paused';
        case 'warning':
            return 'Low time';
        case 'critical':
            return 'Almost up';
        case 'expired':
            return 'Time expired';
        case 'committed':
            return 'Step saved';
        case 'submitted':
            return 'Submitted';
        default:
            return null;
    }
});

const extensionMinutesLabel = computed<string>(() => {
    const extSeconds = props.timer.extension?.seconds ?? 0;
    const mins = Math.round(extSeconds / 60);
    if (mins >= 1 && extSeconds % 60 === 0) {
        return mins === 1 ? '1 minute' : `${mins} minutes`;
    }
    return extSeconds === 1 ? '1 second' : `${extSeconds} seconds`;
});

const isPromptOpen = computed<boolean>(() => {
    if (props.extensionPromptOpen !== undefined) {
        return props.extensionPromptOpen;
    }
    const ext = props.timer.extension;
    if (props.timer.status !== 'running' || !ext || ext.remaining <= 0) {
        return false;
    }
    if (dismissedDeadlineKeys.value.has(currentKey.value)) {
        return false;
    }
    const promptMs = getEffectivePromptSeconds(props.timer) * 1000;
    return props.remainingMs > 0 && props.remainingMs <= promptMs;
});

const effectivePoliteAnnouncement = computed<string>(() =>
    props.politeAnnouncement !== undefined ? props.politeAnnouncement : internalPolite.value,
);

const effectiveAssertiveAnnouncement = computed<string>(() =>
    props.assertiveAnnouncement !== undefined
        ? props.assertiveAnnouncement
        : internalAssertive.value,
);

watch(
    () => [props.remainingMs, props.timer.status, currentKey.value] as const,
    ([nextMs, nextStatus, key]) => {
        if (props.politeAnnouncement !== undefined && props.assertiveAnnouncement !== undefined) {
            return;
        }
        if (nextStatus !== 'running') {
            return;
        }
        if (nextMs <= 0) {
            if (!assertiveFiredKeys.has(key)) {
                assertiveFiredKeys.add(key);
                internalAssertive.value = formatRemainingAnnouncement(0);
            }
            return;
        }
        const remSeconds = Math.ceil(nextMs / 1000);
        const seen = announcedThresholds.get(key) ?? new Set<number>();
        const sorted = [...props.timer.warnAt]
            .filter((val) => Number.isFinite(val) && val > 0)
            .sort((a, b) => b - a);

        let mostUrgent: number | null = null;
        for (const threshold of sorted) {
            if (remSeconds <= threshold && !seen.has(threshold)) {
                seen.add(threshold);
                mostUrgent = threshold;
            }
        }
        announcedThresholds.set(key, seen);

        if (mostUrgent !== null) {
            const message = formatRemainingAnnouncement(mostUrgent);
            if (
                mostUrgent <= FINAL_ASSERTIVE_THRESHOLD_SECONDS &&
                !assertiveFiredKeys.has(key)
            ) {
                assertiveFiredKeys.add(key);
                if (props.assertiveAnnouncement === undefined) {
                    internalAssertive.value = message;
                }
            } else if (props.politeAnnouncement === undefined) {
                internalPolite.value = message;
            }
        }
    },
    { immediate: true },
);

watch(
    isPromptOpen,
    (open, wasOpen) => {
        if (open && !wasOpen) {
            if (typeof document !== 'undefined') {
                const active = document.activeElement;
                lastFocusedBeforeDialog =
                    active instanceof HTMLElement && active !== document.body ? active : null;
            }
            pendingFocusRestore = true;
            return;
        }
        if (!open && wasOpen) {
            void nextTick(() => {
                restoreFocus();
            });
        }
    },
    { immediate: true },
);

onBeforeUnmount(() => {
    lastFocusedBeforeDialog = null;
    pendingFocusRestore = false;
});

function handleOpenAutoFocus(event: Event): void {
    event.preventDefault();
    extendButtonRef.value?.focus();
}

function restoreFocus(clearOnFail = false): void {
    if (!pendingFocusRestore || isPromptOpen.value) {
        return;
    }
    const target = props.returnFocusTo ?? lastFocusedBeforeDialog;
    if (!target || !target.isConnected) {
        pendingFocusRestore = false;
        lastFocusedBeforeDialog = null;
        return;
    }
    target.focus();
    const isFocused = typeof document !== 'undefined' && document.activeElement === target;
    if (clearOnFail || isFocused) {
        pendingFocusRestore = false;
        lastFocusedBeforeDialog = null;
    }
}

function handleCloseAutoFocus(event: Event): void {
    event.preventDefault();
    restoreFocus(true);
}

function handleDismiss(): void {
    if (props.pendingAction) {
        return;
    }
    const next = new Set(dismissedDeadlineKeys.value);
    next.add(currentKey.value);
    dismissedDeadlineKeys.value = next;
    emit('dismiss-extend', props.timer.scope);
}

function handleExtend(): void {
    if (props.pendingAction) {
        return;
    }
    emit('extend', props.timer.scope);
}

function handleEscapeKeyDown(event: KeyboardEvent): void {
    event.preventDefault();
    handleDismiss();
}

function handleDialogOpenChange(nextOpen: boolean): void {
    if (!nextOpen) {
        handleDismiss();
    }
}

const containerClasses = computed<string>(() => {
    const base = cn(
        'flex flex-wrap items-center justify-between gap-2 rounded-[var(--radius-fb-card)] border text-start text-fb-foreground',
        props.secondary ? 'px-3 py-1.5 text-xs' : 'px-4 py-2.5 text-sm',
    );
    switch (visualState.value) {
        case 'critical':
        case 'expired':
            return cn(base, 'border-fb-danger/60 bg-fb-danger/10');
        case 'warning':
            return cn(base, 'border-fb-warning/60 bg-fb-warning/10');
        case 'paused':
            return cn(base, 'border-fb-border bg-fb-surface-muted');
        default:
            return cn(base, 'border-fb-border bg-fb-surface');
    }
});

const iconColorClasses = computed<string>(() => {
    switch (visualState.value) {
        case 'critical':
        case 'expired':
            return 'text-fb-danger';
        case 'warning':
            return 'text-fb-warning';
        case 'paused':
            return 'text-fb-muted';
        default:
            return 'text-fb-primary';
    }
});

const buttonBase =
    'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60';
</script>

<template>
    <div
        data-slot="form-timer"
        :data-state="visualState"
        :data-scope="props.timer.scope"
        :class="containerClasses"
    >
        <div class="flex min-w-0 items-center gap-2">
            <svg
                v-if="visualState === 'critical' || visualState === 'warning' || visualState === 'expired'"
                :class="
                    cn(
                        'size-4 shrink-0',
                        iconColorClasses,
                        visualState === 'critical' && 'motion-safe:animate-pulse',
                    )
                "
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
                v-else-if="visualState === 'paused'"
                :class="cn('size-4 shrink-0', iconColorClasses)"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <rect x="6" y="4" width="4" height="16" rx="1" />
                <rect x="14" y="4" width="4" height="16" rx="1" />
            </svg>
            <svg
                v-else
                :class="cn('size-4 shrink-0', iconColorClasses)"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <circle cx="12" cy="12" r="9" />
                <path d="M12 7v5l3 2" stroke-linecap="round" stroke-linejoin="round" />
            </svg>

            <span v-if="props.stepLabel" class="font-medium text-fb-muted">
                {{ props.stepLabel }}
            </span>

            <div
                role="timer"
                :aria-label="effectiveLabel"
                aria-live="off"
                class="font-semibold text-fb-foreground tabular-nums"
            >
                {{ formattedTime }}
            </div>

            <span
                v-if="statusText"
                class="rounded-full border border-fb-border-subtle bg-fb-surface px-2 py-0.5 text-[11px] font-medium text-fb-foreground"
            >
                {{ statusText }}
            </span>
        </div>

        <div class="flex items-center gap-2">
            <button
                v-if="
                    props.timer.status === 'running' &&
                    props.timer.pause &&
                    props.timer.pause.remainingPauses > 0 &&
                    props.timer.pause.remainingSeconds > 0
                "
                type="button"
                data-form-action="timer-pause"
                :disabled="props.pendingAction"
                :class="cn(buttonBase, ACTION_VARIANT_CLASSES.outline)"
                @click="emit('pause', props.timer.scope)"
            >
                Pause
            </button>
            <button
                v-else-if="props.timer.status === 'paused'"
                type="button"
                data-form-action="timer-resume"
                :disabled="props.pendingAction"
                :class="cn(buttonBase, ACTION_VARIANT_CLASSES.primary)"
                @click="emit('resume', props.timer.scope)"
            >
                Resume
            </button>
        </div>

        <template v-if="!props.suppressLiveRegions">
            <span
                role="status"
                aria-live="polite"
                aria-atomic="true"
                data-slot="timer-live-polite"
                class="sr-only"
            >
                {{ effectivePoliteAnnouncement }}
            </span>
            <span
                role="alert"
                aria-live="assertive"
                aria-atomic="true"
                data-slot="timer-live-assertive"
                class="sr-only"
            >
                {{ effectiveAssertiveAnnouncement }}
            </span>
        </template>

        <AlertDialogRoot
            v-if="props.timer.extension"
            :open="isPromptOpen"
            @update:open="handleDialogOpenChange"
        >
            <AlertDialogPortal>
                <AlertDialogOverlay
                    :style="modalZIndexStyle"
                    class="fixed inset-0 bg-black/50 backdrop-blur-[1px] motion-safe:transition-opacity"
                />
                <AlertDialogContent
                    data-slot="timer-extend-dialog"
                    :aria-labelledby="dialogTitleId"
                    :style="modalZIndexStyle"
                    class="fixed start-1/2 top-1/2 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-5 text-start text-fb-foreground shadow-xl focus:outline-none sm:p-6 rtl:translate-x-1/2"
                    @open-auto-focus="handleOpenAutoFocus"
                    @close-auto-focus="handleCloseAutoFocus"
                    @escape-key-down="handleEscapeKeyDown"
                    @pointer-down-outside="(event) => event.preventDefault()"
                >
                    <AlertDialogTitle
                        :id="dialogTitleId"
                        class="text-base font-semibold text-fb-foreground"
                    >
                        Time is almost up
                    </AlertDialogTitle>
                    <AlertDialogDescription class="mt-2 text-sm text-fb-muted">
                        Do you need more time? You currently have
                        <span class="font-semibold text-fb-foreground tabular-nums">
                            {{ formattedTime }}
                        </span>
                        remaining.
                    </AlertDialogDescription>

                    <div class="mt-6 flex flex-wrap items-center justify-end gap-2">
                        <button
                            type="button"
                            data-form-action="timer-extend-dismiss"
                            :disabled="props.pendingAction"
                            :class="
                                cn(
                                    'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60',
                                    ACTION_VARIANT_CLASSES.outline,
                                )
                            "
                            @click="handleDismiss"
                        >
                            Continue without extra time
                        </button>
                        <button
                            ref="extendButton"
                            type="button"
                            data-form-action="timer-extend-confirm"
                            :disabled="props.pendingAction"
                            :aria-busy="props.pendingAction ? 'true' : undefined"
                            :class="
                                cn(
                                    'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60',
                                    ACTION_VARIANT_CLASSES.primary,
                                )
                            "
                            @click="handleExtend"
                        >
                            {{ props.pendingAction ? 'Adding time…' : `Add ${extensionMinutesLabel}` }}
                        </button>
                    </div>
                </AlertDialogContent>
            </AlertDialogPortal>
        </AlertDialogRoot>
    </div>
</template>

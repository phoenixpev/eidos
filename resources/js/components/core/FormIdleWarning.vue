<script setup lang="ts">
import {
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogOverlay,
    AlertDialogPortal,
    AlertDialogRoot,
    AlertDialogTitle,
} from 'reka-ui';
import { computed, shallowRef, useTemplateRef, watch } from 'vue';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';

const ANNOUNCEMENT_THRESHOLDS = [120, 60, 30, 10] as const;

const props = withDefaults(
    defineProps<{
        open: boolean;
        secondsRemaining: number;
        draftsEnabled?: boolean;
        pending?: boolean;
        guest?: boolean;
        title?: string;
        stayLabel?: string;
        saveDraftLabel?: string;
    }>(),
    {
        draftsEnabled: false,
        pending: false,
        guest: false,
        title: 'Are you still there?',
        stayLabel: undefined,
        saveDraftLabel: 'Save draft',
    },
);

const emit = defineEmits<{
    'update:open': [value: boolean];
    stay: [];
    saveDraft: [];
}>();

const stayButtonRef = useTemplateRef<HTMLButtonElement>('stayButton');
const announcement = shallowRef('');
let lastAnnouncedThreshold: number | null = null;

const clampedSeconds = computed<number>(() =>
    Math.max(0, Math.floor(Number.isFinite(props.secondsRemaining) ? props.secondsRemaining : 0)),
);

const formattedCountdown = computed<string>(() => {
    const minutes = Math.floor(clampedSeconds.value / 60);
    const seconds = clampedSeconds.value % 60;
    return `${minutes}:${String(seconds).padStart(2, '0')}`;
});

const effectiveStayLabel = computed<string>(
    () => props.stayLabel ?? (props.guest ? 'Continue' : 'Stay signed in'),
);

function formatAnnouncement(seconds: number): string {
    if (seconds === 120) {
        return 'Your session will end in 2 minutes.';
    }
    if (seconds === 60) {
        return 'Your session will end in 60 seconds.';
    }
    if (seconds === 30) {
        return 'Your session will end in 30 seconds.';
    }
    if (seconds === 10) {
        return 'Your session will end in 10 seconds.';
    }
    return seconds === 1
        ? 'Your session will end in 1 second.'
        : `Your session will end in ${seconds} seconds.`;
}

function maybeAnnounce(seconds: number, isInitialOpen: boolean): void {
    const matchingThreshold = ANNOUNCEMENT_THRESHOLDS.find((threshold) => seconds === threshold);
    if (matchingThreshold !== undefined) {
        if (lastAnnouncedThreshold !== matchingThreshold) {
            lastAnnouncedThreshold = matchingThreshold;
            announcement.value = formatAnnouncement(matchingThreshold);
        }
        return;
    }

    if (isInitialOpen) {
        lastAnnouncedThreshold = null;
        announcement.value = formatAnnouncement(seconds);
    }
}

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            lastAnnouncedThreshold = null;
            maybeAnnounce(clampedSeconds.value, true);
        } else {
            lastAnnouncedThreshold = null;
            announcement.value = '';
        }
    },
    { immediate: true },
);

watch(clampedSeconds, (nextSeconds) => {
    if (!props.open) {
        return;
    }
    maybeAnnounce(nextSeconds, false);
});

function handleOpenAutoFocus(event: Event): void {
    event.preventDefault();
    stayButtonRef.value?.focus();
}

function handleEscapeKeyDown(event: KeyboardEvent): void {
    event.preventDefault();
    handleStay();
}

function handleOpenChange(nextOpen: boolean): void {
    if (!nextOpen) {
        handleStay();
        return;
    }
    emit('update:open', true);
}

function handleStay(): void {
    if (props.pending) {
        return;
    }
    emit('stay');
}

function handleSaveDraft(): void {
    if (props.pending) {
        return;
    }
    emit('saveDraft');
}
</script>

<template>
    <AlertDialogRoot :open="props.open" @update:open="handleOpenChange">
        <AlertDialogPortal>
            <AlertDialogOverlay
                class="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px] motion-safe:transition-opacity"
            />
            <AlertDialogContent
                data-slot="idle-warning"
                :data-state="props.open ? 'open' : 'closed'"
                class="fixed start-1/2 top-1/2 z-50 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-5 text-start text-fb-foreground shadow-xl focus:outline-none sm:p-6 rtl:translate-x-1/2 motion-safe:transition-opacity motion-safe:duration-150"
                @open-auto-focus="handleOpenAutoFocus"
                @escape-key-down="handleEscapeKeyDown"
                @pointer-down-outside="(event) => event.preventDefault()"
            >
                <div class="space-y-2">
                    <AlertDialogTitle class="text-base font-semibold text-fb-foreground">
                        {{ props.title }}
                    </AlertDialogTitle>
                    <AlertDialogDescription class="text-sm text-fb-muted">
                        For your security, your session will end in
                        <span
                            aria-hidden="true"
                            class="font-semibold text-fb-foreground tabular-nums"
                        >
                            {{ formattedCountdown }}
                        </span>.
                    </AlertDialogDescription>
                </div>

                <span
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                    class="sr-only"
                >
                    {{ announcement }}
                </span>

                <div class="mt-6 flex flex-wrap items-center justify-end gap-2">
                    <button
                        v-if="props.draftsEnabled && !props.guest"
                        type="button"
                        :disabled="props.pending"
                        :class="
                            cn(
                                'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                                ACTION_VARIANT_CLASSES.outline,
                            )
                        "
                        @click="handleSaveDraft"
                    >
                        {{ props.saveDraftLabel }}
                    </button>
                    <button
                        ref="stayButton"
                        type="button"
                        :disabled="props.pending"
                        :class="
                            cn(
                                'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                                ACTION_VARIANT_CLASSES.primary,
                            )
                        "
                        @click="handleStay"
                    >
                        {{ props.pending ? 'Extending…' : effectiveStayLabel }}
                    </button>
                </div>
            </AlertDialogContent>
        </AlertDialogPortal>
    </AlertDialogRoot>
</template>

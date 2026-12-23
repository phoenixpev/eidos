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
    shallowRef,
    useTemplateRef,
    watch,
    type InjectionKey,
} from 'vue';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';

const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');
const ANNOUNCEMENT_THRESHOLDS = [120, 60, 30, 10] as const;

const props = withDefaults(
    defineProps<{
        open: boolean;
        secondsRemaining: number;
        draftsEnabled?: boolean;
        pending?: boolean;
        savingDraft?: boolean;
        draftSaved?: boolean;
        guest?: boolean;
        title?: string;
        stayLabel?: string;
        saveDraftLabel?: string;
    }>(),
    {
        draftsEnabled: false,
        pending: false,
        savingDraft: false,
        draftSaved: false,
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
const initialOpenAnnouncement = shallowRef('');
const announcedThresholds = new Set<number>();

const parentModalDepth = getCurrentInstance() ? inject(FORM_MODAL_DEPTH_KEY, 0) : 0;
const modalZIndexStyle = computed(() => ({ zIndex: 50 + parentModalDepth * 10 }));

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

function handleThresholdCrossing(seconds: number): void {
    let mostUrgent: number | null = null;
    for (const threshold of ANNOUNCEMENT_THRESHOLDS) {
        if (seconds <= threshold && !announcedThresholds.has(threshold)) {
            announcedThresholds.add(threshold);
            if (mostUrgent === null || threshold < mostUrgent) {
                mostUrgent = threshold;
            }
        }
    }
    if (mostUrgent !== null) {
        announcement.value = formatAnnouncement(mostUrgent);
    }
}

watch(
    () => props.open,
    (isOpen) => {
        announcedThresholds.clear();
        announcement.value = '';
        if (isOpen) {
            const initial = clampedSeconds.value;
            const stayActionPhrase = props.guest
                ? effectiveStayLabel.value.toLowerCase()
                : 'stay signed in';
            initialOpenAnnouncement.value = `For your security, ${formatAnnouncement(initial).replace(/^Your /, 'your ')} Choose to ${stayActionPhrase}${props.draftsEnabled && !props.guest ? ' or save a draft' : ''}.`;
            for (const threshold of ANNOUNCEMENT_THRESHOLDS) {
                if (initial <= threshold) {
                    announcedThresholds.add(threshold);
                }
            }
        } else {
            initialOpenAnnouncement.value = '';
        }
    },
    { immediate: true },
);

watch(
    () => props.draftSaved,
    (saved) => {
        if (saved && props.open) {
            announcement.value = 'Draft saved.';
        }
    },
);

watch(clampedSeconds, (nextSeconds) => {
    if (!props.open) {
        return;
    }
    handleThresholdCrossing(nextSeconds);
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
    if (props.pending || props.savingDraft) {
        return;
    }
    emit('saveDraft');
}
</script>

<template>
    <AlertDialogRoot :open="props.open" @update:open="handleOpenChange">
        <AlertDialogPortal>
            <AlertDialogOverlay
                :style="modalZIndexStyle"
                class="fixed inset-0 bg-black/50 backdrop-blur-[1px] motion-safe:transition-opacity"
            />
            <AlertDialogContent
                data-slot="idle-warning"
                :data-state="props.open ? 'open' : 'closed'"
                :style="modalZIndexStyle"
                class="fixed start-1/2 top-1/2 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-5 text-start text-fb-foreground shadow-xl focus:outline-none sm:p-6 rtl:translate-x-1/2 motion-safe:transition-opacity motion-safe:duration-150"
                @open-auto-focus="handleOpenAutoFocus"
                @escape-key-down="handleEscapeKeyDown"
                @pointer-down-outside="(event) => event.preventDefault()"
            >
                <div class="space-y-2">
                    <AlertDialogTitle class="text-base font-semibold text-fb-foreground">
                        {{ props.title }}
                    </AlertDialogTitle>
                    <AlertDialogDescription class="text-sm text-fb-muted">
                        {{ initialOpenAnnouncement }}
                    </AlertDialogDescription>
                    <p aria-hidden="true" class="text-sm text-fb-muted">
                        Time remaining:
                        <span
                            aria-hidden="true"
                            class="font-semibold text-fb-foreground tabular-nums"
                        >
                            {{ formattedCountdown }}
                        </span>
                    </p>
                </div>

                <p
                    v-if="props.draftSaved"
                    data-slot="idle-draft-saved"
                    class="mt-3 text-sm font-medium text-fb-success"
                >
                    Draft saved.
                </p>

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
                        :aria-disabled="props.pending || props.savingDraft ? 'true' : undefined"
                        :aria-busy="props.savingDraft ? 'true' : undefined"
                        :class="
                            cn(
                                'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 aria-disabled:cursor-not-allowed aria-disabled:opacity-50',
                                ACTION_VARIANT_CLASSES.outline,
                            )
                        "
                        @click="handleSaveDraft"
                    >
                        {{ props.savingDraft ? 'Saving draft…' : props.saveDraftLabel }}
                    </button>
                    <button
                        ref="stayButton"
                        type="button"
                        :aria-disabled="props.pending ? 'true' : undefined"
                        :aria-busy="props.pending ? 'true' : undefined"
                        :class="
                            cn(
                                'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 aria-disabled:cursor-not-allowed aria-disabled:opacity-50',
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

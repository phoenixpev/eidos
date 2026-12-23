<script setup lang="ts">
import { computed, nextTick, useId, useTemplateRef, watch } from 'vue';
import { clampHeadingLevel, useHeadingLevel } from '../../composables/context';
import { formatTimerDuration } from '../../composables/useFormTimer';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import type { TimerScope, TimerState } from '../../types/timer';

const props = withDefaults(
    defineProps<{
        timer: TimerState;
        pending?: boolean;
        pauseLabel?: string;
        resumeLabel?: string;
        pausedTitle?: string;
        pausedMessage?: string;
    }>(),
    {
        pending: false,
        pauseLabel: 'Pause',
        resumeLabel: 'Resume',
        pausedTitle: 'Timer paused',
        pausedMessage: 'Your questions are hidden while the timer is paused.',
    },
);

const emit = defineEmits<{
    pause: [scope: TimerScope];
    resume: [scope: TimerScope];
}>();

const headingId = useId();
const resumeButtonRef = useTemplateRef<HTMLButtonElement>('resumeButton');
const inheritedHeadingLevel = useHeadingLevel();
const headingTag = computed<string>(() => `h${clampHeadingLevel(inheritedHeadingLevel.value)}`);

const isPaused = computed<boolean>(() => props.timer.status === 'paused');

const canPause = computed<boolean>(() => {
    const pause = props.timer.pause;
    return (
        props.timer.status === 'running' &&
        pause !== null &&
        pause.remainingPauses > 0 &&
        pause.remainingSeconds > 0
    );
});

const remainingBudgetText = computed<string | null>(() => {
    const pause = props.timer.pause;
    if (!pause) {
        return null;
    }
    return formatTimerDuration(pause.remainingSeconds * 1000);
});

const remainingPausesText = computed<string | null>(() => {
    const pause = props.timer.pause;
    if (!pause) {
        return null;
    }
    return pause.remainingPauses === 1
        ? '1 pause remaining'
        : `${pause.remainingPauses} pauses remaining`;
});

watch(
    isPaused,
    async (paused, wasPaused) => {
        if (paused && !wasPaused) {
            await nextTick();
            resumeButtonRef.value?.focus();
        }
    },
    { immediate: true },
);

const buttonBase =
    'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60';
</script>

<template>
    <div
        data-slot="form-timer-pause"
        :data-state="isPaused ? 'paused' : props.timer.status"
        class="space-y-4"
    >
        <div
            v-if="isPaused"
            role="region"
            :aria-labelledby="headingId"
            data-slot="form-timer-pause-overlay"
            class="flex flex-col items-center justify-center gap-4 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface-muted p-8 text-center text-fb-foreground"
        >
            <svg
                class="size-8 text-fb-muted"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <rect x="6" y="4" width="4" height="16" rx="1" />
                <rect x="14" y="4" width="4" height="16" rx="1" />
            </svg>

            <div class="space-y-1">
                <component
                    :is="headingTag"
                    :id="headingId"
                    class="text-lg font-semibold text-fb-foreground"
                >
                    {{ props.pausedTitle }}
                </component>
                <slot name="paused">
                    <p class="text-sm text-fb-muted">
                        {{ props.pausedMessage }}
                    </p>
                </slot>
            </div>

            <div
                v-if="remainingPausesText || remainingBudgetText"
                class="flex flex-wrap items-center justify-center gap-4 text-xs text-fb-muted"
            >
                <span v-if="remainingPausesText">{{ remainingPausesText }}</span>
                <span v-if="remainingBudgetText" class="tabular-nums">
                    Pause budget: {{ remainingBudgetText }}
                </span>
            </div>

            <button
                ref="resumeButton"
                type="button"
                data-form-action="timer-resume"
                :disabled="props.pending"
                :aria-busy="props.pending ? 'true' : undefined"
                :class="cn(buttonBase, ACTION_VARIANT_CLASSES.primary)"
                @click="emit('resume', props.timer.scope)"
            >
                {{ props.pending ? 'Resuming…' : props.resumeLabel }}
            </button>
        </div>

        <template v-else>
            <div v-if="props.timer.pause" class="flex flex-wrap items-center justify-end gap-2">
                <span v-if="remainingPausesText" class="text-xs text-fb-muted">
                    {{ remainingPausesText }}
                </span>
                <button
                    type="button"
                    data-form-action="timer-pause"
                    :disabled="!canPause || props.pending"
                    :aria-busy="props.pending ? 'true' : undefined"
                    :class="cn(buttonBase, ACTION_VARIANT_CLASSES.outline)"
                    @click="emit('pause', props.timer.scope)"
                >
                    {{ props.pending ? 'Pausing…' : props.pauseLabel }}
                </button>
            </div>

            <slot />
        </template>
    </div>
</template>

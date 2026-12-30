<script setup lang="ts">
import { computed, shallowRef, useId, watch } from 'vue';
import { clampHeadingLevel, useHeadingLevel } from '../../composables/context';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import type { TimerFormSpec, TimerState } from '../../types/timer';

const PRESET_MULTIPLIERS = [1, 1.5, 2, 3, 5, 10] as const;

const props = withDefaults(
    defineProps<{
        spec: TimerFormSpec;
        title?: string;
        instructions?: string | null;
        attemptsRemaining?: number | null;
        attemptsAllowed?: number | null;
        multiplier?: number;
        pending?: boolean;
        error?: string | null;
        startLabel?: string;
        baseHeadingLevel?: number;
    }>(),
    {
        title: 'Timed form',
        instructions: null,
        attemptsRemaining: null,
        attemptsAllowed: null,
        multiplier: 1,
        pending: false,
        error: null,
        startLabel: 'Start',
        baseHeadingLevel: undefined,
    },
);

const emit = defineEmits<{
    start: [payload: { adjustMultiplier: number | null }];
}>();

const headingId = useId();
const multiplierSelectId = useId();
const inheritedHeadingLevel = useHeadingLevel();
const selectedMultiplier = shallowRef<number>(
    Number.isFinite(props.multiplier) && props.multiplier > 0 ? props.multiplier : 1,
);

watch(
    () => props.multiplier,
    (next) => {
        if (Number.isFinite(next) && next > 0) {
            selectedMultiplier.value = next;
        }
    },
);

const headingTag = computed<string>(() => {
    const level =
        props.baseHeadingLevel !== undefined
            ? clampHeadingLevel(props.baseHeadingLevel)
            : clampHeadingLevel(inheritedHeadingLevel.value);
    return `h${level}`;
});

const primaryTimer = computed<TimerState | null>(
    () => props.spec.timers.find((timer) => timer.scope === 'form') ?? props.spec.timers[0] ?? null,
);

const multiplierOptions = computed<number[]>(() => {
    const adjustable = props.spec.adjustable;
    if (!adjustable) {
        return [];
    }
    const max = Math.max(1, adjustable.maxMultiplier);
    const values = new Set<number>();
    for (const candidate of PRESET_MULTIPLIERS) {
        if (candidate <= max) {
            values.add(candidate);
        }
    }
    values.add(max);
    return Array.from(values).sort((a, b) => a - b);
});

const effectiveDurationSeconds = computed<number>(() => {
    const timer = primaryTimer.value;
    if (!timer) {
        return 0;
    }
    const mult = props.spec.adjustable ? selectedMultiplier.value : timer.multiplier;
    return Math.max(0, Math.round(timer.durationSeconds * mult));
});

const effectiveDurationLabel = computed<string>(() => {
    const total = effectiveDurationSeconds.value;
    if (total <= 0) {
        return 'Untimed';
    }
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const seconds = total % 60;
    const parts: string[] = [];
    if (hours > 0) {
        parts.push(hours === 1 ? '1 hour' : `${hours} hours`);
    }
    if (minutes > 0) {
        parts.push(minutes === 1 ? '1 minute' : `${minutes} minutes`);
    }
    if (seconds > 0 && hours === 0) {
        parts.push(seconds === 1 ? '1 second' : `${seconds} seconds`);
    }
    return parts.join(' ');
});

const attemptsText = computed<string | null>(() => {
    if (props.attemptsRemaining !== null && props.attemptsAllowed !== null) {
        return `${props.attemptsRemaining} of ${props.attemptsAllowed} ${props.attemptsAllowed === 1 ? 'attempt' : 'attempts'} remaining`;
    }
    if (props.attemptsRemaining !== null) {
        return props.attemptsRemaining === 1
            ? '1 attempt remaining'
            : `${props.attemptsRemaining} attempts remaining`;
    }
    if (props.attemptsAllowed !== null) {
        return props.attemptsAllowed === 1
            ? '1 attempt allowed'
            : `${props.attemptsAllowed} attempts allowed`;
    }
    return null;
});

function handleMultiplierChange(event: Event): void {
    const target = event.target as HTMLSelectElement;
    const numeric = Number(target.value);
    if (Number.isFinite(numeric) && numeric >= 1) {
        selectedMultiplier.value = numeric;
    }
}

function handleStart(): void {
    if (props.pending) {
        return;
    }
    emit('start', {
        adjustMultiplier: props.spec.adjustable ? selectedMultiplier.value : null,
    });
}
</script>

<template>
    <div
        data-slot="form-timer-start"
        role="region"
        :aria-labelledby="headingId"
        class="space-y-5 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-start text-fb-foreground shadow-xs"
    >
        <div class="space-y-2">
            <component
                :is="headingTag"
                :id="headingId"
                class="text-lg font-semibold text-fb-foreground"
            >
                {{ props.title }}
            </component>
            <p v-if="props.instructions" class="text-sm text-fb-muted">
                {{ props.instructions }}
            </p>
        </div>

        <dl class="grid grid-cols-1 gap-3 rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/40 p-4 text-sm sm:grid-cols-2">
            <div>
                <dt class="text-xs font-medium text-fb-muted">Time limit</dt>
                <dd class="mt-0.5 font-semibold text-fb-foreground tabular-nums">
                    {{ effectiveDurationLabel }}
                </dd>
            </div>
            <div v-if="attemptsText">
                <dt class="text-xs font-medium text-fb-muted">Attempts</dt>
                <dd class="mt-0.5 font-semibold text-fb-foreground">
                    {{ attemptsText }}
                </dd>
            </div>
        </dl>

        <div v-if="props.spec.adjustable && multiplierOptions.length > 0" class="space-y-1.5">
            <label
                :for="multiplierSelectId"
                class="block text-sm font-medium text-fb-foreground"
            >
                Time adjustment
            </label>
            <select
                :id="multiplierSelectId"
                :value="selectedMultiplier"
                :disabled="props.pending"
                class="w-full max-w-xs rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm text-fb-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-fb-ring disabled:cursor-not-allowed disabled:opacity-60"
                @change="handleMultiplierChange"
            >
                <option
                    v-for="mult in multiplierOptions"
                    :key="mult"
                    :value="mult"
                >
                    {{ mult === 1 ? 'Standard time (1×)' : `${mult}× time` }}
                </option>
            </select>
        </div>

        <p
            v-if="props.error"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/50 bg-fb-danger/10 px-3 py-2 text-sm text-fb-foreground"
        >
            {{ props.error }}
        </p>

        <div class="pt-1">
            <button
                type="button"
                data-form-action="timer-start"
                :disabled="props.pending"
                :aria-busy="props.pending ? 'true' : undefined"
                :class="
                    cn(
                        'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-5 py-2.5 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60',
                        ACTION_VARIANT_CLASSES.primary,
                    )
                "
                @click="handleStart"
            >
                {{ props.pending ? 'Starting…' : props.startLabel }}
            </button>
        </div>
    </div>
</template>

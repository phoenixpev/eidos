<script setup lang="ts">
import { computed } from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { formatQuizOutcomeLabel } from '../../composables/useQuiz';
import { cn } from '../../engine/cn';
import type { QuizCheckResult } from '../../types/quiz';

const props = withDefaults(
    defineProps<{
        result: QuizCheckResult;
        maxPoints?: number | null;
        showPoints?: boolean;
    }>(),
    {
        maxPoints: null,
        showPoints: true,
    },
);

const runtime = useOptionalFormRuntime();
const hasCentralizedLiveRegion = computed<boolean>(() => Boolean(runtime?.quiz));

const outcomeLabel = computed<string>(() => formatQuizOutcomeLabel(props.result.outcome));

const pointsText = computed<string | null>(() => {
    if (!props.showPoints || props.result.awarded === null) {
        return null;
    }
    if (props.maxPoints !== null && Number.isFinite(props.maxPoints)) {
        return `${props.result.awarded} / ${props.maxPoints} pts`;
    }
    const unit = Math.abs(props.result.awarded) === 1 ? 'pt' : 'pts';
    return `${props.result.awarded} ${unit}`;
});

const containerClasses = computed<string>(() => {
    const base =
        'space-y-1.5 rounded-[var(--radius-fb-input)] border p-3 text-start text-sm text-fb-foreground';
    switch (props.result.outcome) {
        case 'correct':
            return cn(base, 'border-fb-success/50 bg-fb-success/10');
        case 'incorrect':
            return cn(base, 'border-fb-danger/50 bg-fb-danger/10');
        case 'partial':
            return cn(base, 'border-fb-warning/50 bg-fb-warning/10');
        default:
            return cn(base, 'border-fb-border bg-fb-surface-muted');
    }
});

const iconColorClasses = computed<string>(() => {
    switch (props.result.outcome) {
        case 'correct':
            return 'text-fb-success';
        case 'incorrect':
            return 'text-fb-danger';
        case 'partial':
            return 'text-fb-warning';
        default:
            return 'text-fb-muted';
    }
});

const correctLabels = computed<readonly string[]>(() =>
    (props.result.correctAnswerLabels ?? []).filter((label) => label.trim().length > 0),
);
</script>

<template>
    <div
        data-slot="quiz-feedback"
        :data-state="props.result.outcome"
        :role="hasCentralizedLiveRegion ? undefined : 'status'"
        :aria-live="hasCentralizedLiveRegion ? undefined : 'polite'"
        :aria-atomic="hasCentralizedLiveRegion ? undefined : 'true'"
        :class="containerClasses"
    >
        <div class="flex flex-wrap items-center gap-2">
            <span class="inline-flex items-center gap-1.5 font-semibold">
                <svg
                    v-if="props.result.outcome === 'correct'"
                    :class="cn('size-4 shrink-0', iconColorClasses)"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    aria-hidden="true"
                >
                    <circle cx="12" cy="12" r="9" />
                    <path d="m8.5 12 2.5 2.5 4.5-5" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
                <svg
                    v-else-if="props.result.outcome === 'incorrect'"
                    :class="cn('size-4 shrink-0', iconColorClasses)"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    aria-hidden="true"
                >
                    <circle cx="12" cy="12" r="9" />
                    <path d="m15 9-6 6m0-6 6 6" stroke-linecap="round" />
                </svg>
                <svg
                    v-else-if="props.result.outcome === 'partial'"
                    :class="cn('size-4 shrink-0', iconColorClasses)"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    aria-hidden="true"
                >
                    <circle cx="12" cy="12" r="9" />
                    <path d="M8 12h8" stroke-linecap="round" />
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
                    <path d="M12 8v4m0 4h.01" stroke-linecap="round" />
                </svg>
                <span>{{ outcomeLabel }}</span>
            </span>

            <span
                v-if="pointsText"
                class="rounded-full border border-fb-border-subtle bg-fb-surface px-2 py-0.5 text-xs font-medium text-fb-foreground tabular-nums"
            >
                {{ pointsText }}
            </span>
        </div>

        <p v-if="props.result.feedback" class="text-sm text-fb-foreground">
            {{ props.result.feedback }}
        </p>

        <p v-if="correctLabels.length > 0" class="text-xs text-fb-muted">
            <span class="font-medium text-fb-foreground">Correct answer:</span>
            {{ correctLabels.join(', ') }}
        </p>

        <p v-if="props.result.explanation" class="border-t border-fb-border-subtle pt-1.5 text-xs text-fb-muted">
            <span class="font-medium text-fb-foreground">Explanation:</span>
            {{ props.result.explanation }}
        </p>
    </div>
</template>

<script setup lang="ts">
import {
    computed,
    onBeforeUnmount,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
} from 'vue';
import { clampHeadingLevel, useHeadingLevel } from '../../composables/context';
import { formatQuizOutcomeLabel } from '../../composables/useQuiz';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import { sanitizeSameOriginUrl } from '../../engine/urlSafety';
import type { QuizQuestionResult, QuizResult } from '../../types/quiz';

const RING_RADIUS = 36;
const RING_CIRCUMFERENCE = 2 * Math.PI * RING_RADIUS;

const props = withDefaults(
    defineProps<{
        result: QuizResult;
        heading?: string;
        tryAgainLabel?: string;
        baseHeadingLevel?: number;
        autoFocus?: boolean;
        now?: number;
    }>(),
    {
        heading: 'Your result',
        tryAgainLabel: 'Try again',
        baseHeadingLevel: undefined,
        autoFocus: false,
        now: undefined,
    },
);

const emit = defineEmits<{
    retry: [];
}>();

const headingId = useId();
const headingRef = useTemplateRef<HTMLElement>('heading');
const inheritedHeadingLevel = useHeadingLevel();
const currentNowMs = shallowRef<number>(props.now ?? Date.now());
let unlockTimer: ReturnType<typeof setTimeout> | null = null;

const resolvedHeadingLevel = computed<number>(() =>
    props.baseHeadingLevel !== undefined
        ? clampHeadingLevel(props.baseHeadingLevel)
        : clampHeadingLevel(inheritedHeadingLevel.value),
);
const headingTag = computed<string>(() => `h${resolvedHeadingLevel.value}`);
const subHeadingTag = computed<string>(() => `h${Math.min(6, resolvedHeadingLevel.value + 1)}`);

const clampedPercent = computed<number>(() => {
    if (!Number.isFinite(props.result.scorePercent)) {
        return 0;
    }
    return Math.min(100, Math.max(0, props.result.scorePercent));
});

const ringDashOffset = computed<number>(
    () => RING_CIRCUMFERENCE * (1 - clampedPercent.value / 100),
);

const scoreSummaryText = computed<string>(
    () => `${props.result.scoreRaw} / ${props.result.scoreMax}, ${props.result.scorePercent}%`,
);

const showSections = computed<boolean>(
    () =>
        (props.result.view === 'summary' || props.result.view === 'detailed') &&
        props.result.sections.length > 0,
);

const showQuestions = computed<boolean>(
    () => props.result.view === 'detailed' && props.result.questions.length > 0,
);

const canAttemptAgain = computed<boolean>(
    () => props.result.attemptsRemaining === null || props.result.attemptsRemaining > 0,
);

const retryAvailableMs = computed<number | null>(() => {
    const raw = props.result.retryAvailableAt;
    if (!raw) {
        return null;
    }
    const parsed = Date.parse(raw);
    return Number.isFinite(parsed) ? parsed : null;
});

const isRetryCoolingDown = computed<boolean>(() => {
    const target = retryAvailableMs.value;
    if (target === null) {
        return false;
    }
    return target > currentNowMs.value;
});

const retryTimeLabel = computed<string>(() => {
    const raw = props.result.retryAvailableAt;
    const ms = retryAvailableMs.value;
    if (!raw || ms === null) {
        return '';
    }
    try {
        return new Intl.DateTimeFormat(undefined, {
            hour: '2-digit',
            minute: '2-digit',
        }).format(new Date(ms));
    } catch {
        return raw;
    }
});

const safeRetryUrl = computed<string | null>(() => sanitizeSameOriginUrl(props.result.retryUrl));

const attemptsLabel = computed<string | null>(() => {
    const remaining = props.result.attemptsRemaining;
    if (remaining === null) {
        return null;
    }
    if (remaining <= 0) {
        return 'No attempts remaining';
    }
    return remaining === 1 ? '1 attempt remaining' : `${remaining} attempts remaining`;
});

function clearUnlockTimer(): void {
    if (unlockTimer !== null) {
        clearTimeout(unlockTimer);
        unlockTimer = null;
    }
}

function scheduleCooldownUnlock(): void {
    clearUnlockTimer();
    if (props.now !== undefined) {
        return;
    }
    const target = retryAvailableMs.value;
    if (target === null) {
        return;
    }
    const delta = target - Date.now();
    if (delta <= 0) {
        return;
    }
    // Cap timeout delay at 24h to stay safely within 32-bit timer bounds.
    const delay = Math.min(delta + 50, 86_400_000);
    unlockTimer = setTimeout(() => {
        unlockTimer = null;
        currentNowMs.value = Date.now();
        scheduleCooldownUnlock();
    }, delay);
}

watch(
    () => [props.result.retryAvailableAt, props.now] as const,
    ([, explicitNow]) => {
        currentNowMs.value = explicitNow ?? Date.now();
        scheduleCooldownUnlock();
    },
    { immediate: true },
);

watch(
    () => props.autoFocus,
    (shouldFocus) => {
        if (shouldFocus) {
            headingRef.value?.focus();
        }
    },
    { immediate: true, flush: 'post' },
);

onBeforeUnmount(() => {
    clearUnlockTimer();
});

function outcomeBadgeClasses(outcome: QuizQuestionResult['outcome']): string {
    const base = 'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-xs font-medium';
    switch (outcome) {
        case 'correct':
            return cn(base, 'border-fb-success/50 bg-fb-success/10 text-fb-foreground');
        case 'incorrect':
            return cn(base, 'border-fb-danger/50 bg-fb-danger/10 text-fb-foreground');
        case 'partial':
            return cn(base, 'border-fb-warning/50 bg-fb-warning/10 text-fb-foreground');
        default:
            return cn(base, 'border-fb-border bg-fb-surface-muted text-fb-foreground');
    }
}

function formatQuestionPoints(question: QuizQuestionResult): string | null {
    if (question.awarded === null) {
        return null;
    }
    if (question.max !== null) {
        return `${question.awarded} / ${question.max}`;
    }
    return `${question.awarded}`;
}

function formatCorrectAnswer(question: QuizQuestionResult): string | null {
    if (!props.result.revealed) {
        return null;
    }
    if (question.correctAnswerLabels && question.correctAnswerLabels.length > 0) {
        return question.correctAnswerLabels.join(', ');
    }
    if (question.correctAnswer !== undefined && question.correctAnswer !== null) {
        if (Array.isArray(question.correctAnswer)) {
            return question.correctAnswer.map(String).join(', ');
        }
        return String(question.correctAnswer);
    }
    return null;
}

const buttonBase =
    'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2';
</script>

<template>
    <div
        data-slot="quiz-result"
        :data-view="props.result.view"
        :data-passed="props.result.passed === null ? undefined : String(props.result.passed)"
        role="region"
        :aria-labelledby="headingId"
        class="space-y-6 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-start text-fb-foreground shadow-xs"
    >
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div class="space-y-2">
                <component
                    :is="headingTag"
                    :id="headingId"
                    ref="heading"
                    tabindex="-1"
                    class="text-xl font-semibold text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                >
                    {{ props.heading }}
                </component>

                <p class="text-lg font-semibold text-fb-foreground tabular-nums">
                    {{ scoreSummaryText }}
                </p>

                <div class="flex flex-wrap items-center gap-2">
                    <span
                        v-if="props.result.passed === true"
                        data-slot="quiz-pass-badge"
                        data-state="passed"
                        class="inline-flex items-center gap-1.5 rounded-full border border-fb-success/50 bg-fb-success/10 px-3 py-1 text-xs font-semibold text-fb-foreground"
                    >
                        <svg
                            class="size-4 shrink-0 text-fb-success"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            aria-hidden="true"
                        >
                            <circle cx="12" cy="12" r="9" />
                            <path
                                d="m8.5 12 2.5 2.5 4.5-5"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            />
                        </svg>
                        <span>Passed</span>
                    </span>
                    <span
                        v-else-if="props.result.passed === false"
                        data-slot="quiz-pass-badge"
                        data-state="failed"
                        class="inline-flex items-center gap-1.5 rounded-full border border-fb-danger/50 bg-fb-danger/10 px-3 py-1 text-xs font-semibold text-fb-foreground"
                    >
                        <svg
                            class="size-4 shrink-0 text-fb-danger"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            aria-hidden="true"
                        >
                            <circle cx="12" cy="12" r="9" />
                            <path d="m15 9-6 6m0-6 6 6" stroke-linecap="round" />
                        </svg>
                        <span>Did not pass</span>
                    </span>

                    <span
                        v-if="props.result.passMark !== null"
                        class="text-xs text-fb-muted tabular-nums"
                    >
                        Pass mark: {{ props.result.passMark }}%
                    </span>
                </div>
            </div>

            <div class="relative size-24 shrink-0" aria-hidden="true">
                <svg viewBox="0 0 96 96" class="size-full -rotate-90">
                    <circle
                        cx="48"
                        cy="48"
                        :r="RING_RADIUS"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="8"
                        class="text-fb-surface-muted"
                    />
                    <circle
                        cx="48"
                        cy="48"
                        :r="RING_RADIUS"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="8"
                        stroke-linecap="round"
                        :stroke-dasharray="RING_CIRCUMFERENCE"
                        :stroke-dashoffset="ringDashOffset"
                        :class="
                            props.result.passed === false
                                ? 'text-fb-danger'
                                : props.result.passed === true
                                  ? 'text-fb-success'
                                  : 'text-fb-primary'
                        "
                    />
                </svg>
                <span
                    class="absolute inset-0 flex items-center justify-center text-sm font-semibold text-fb-foreground tabular-nums"
                >
                    {{ Math.round(clampedPercent) }}%
                </span>
            </div>
        </div>

        <section v-if="showSections" data-slot="quiz-result-sections" class="space-y-2">
            <component :is="subHeadingTag" class="text-sm font-semibold text-fb-foreground">
                Section breakdown
            </component>
            <div class="overflow-x-auto rounded-[var(--radius-fb-input)] border border-fb-border-subtle">
                <table class="w-full border-collapse text-start text-sm">
                    <thead class="bg-fb-surface-muted text-xs font-medium text-fb-muted">
                        <tr>
                            <th scope="col" class="px-3 py-2 text-start">Section</th>
                            <th scope="col" class="px-3 py-2 text-end">Score</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-fb-border-subtle">
                        <tr v-for="section in props.result.sections" :key="section.name">
                            <td class="px-3 py-2 text-fb-foreground">{{ section.label }}</td>
                            <td class="px-3 py-2 text-end text-fb-foreground tabular-nums">
                                {{ section.raw }} / {{ section.max }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section v-if="showQuestions" data-slot="quiz-result-questions" class="space-y-3">
            <component :is="subHeadingTag" class="text-sm font-semibold text-fb-foreground">
                Question review
            </component>
            <ol class="space-y-3">
                <li
                    v-for="(question, idx) in props.result.questions"
                    :key="`${question.question}-${idx}`"
                    class="space-y-2 rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/30 p-4"
                >
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <p class="font-medium text-fb-foreground">{{ question.label }}</p>
                        <div class="flex items-center gap-2">
                            <span :class="outcomeBadgeClasses(question.outcome)">
                                <svg
                                    v-if="question.outcome === 'correct'"
                                    class="size-3.5 shrink-0 text-fb-success"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    aria-hidden="true"
                                >
                                    <circle cx="12" cy="12" r="9" />
                                    <path
                                        d="m8.5 12 2.5 2.5 4.5-5"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                    />
                                </svg>
                                <svg
                                    v-else-if="question.outcome === 'incorrect'"
                                    class="size-3.5 shrink-0 text-fb-danger"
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
                                    v-else-if="question.outcome === 'partial'"
                                    class="size-3.5 shrink-0 text-fb-warning"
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
                                    class="size-3.5 shrink-0 text-fb-muted"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    aria-hidden="true"
                                >
                                    <circle cx="12" cy="12" r="9" />
                                    <path d="M12 8v4m0 4h.01" stroke-linecap="round" />
                                </svg>
                                <span>{{ formatQuizOutcomeLabel(question.outcome) }}</span>
                            </span>

                            <span
                                v-if="formatQuestionPoints(question)"
                                class="text-xs font-medium text-fb-muted tabular-nums"
                            >
                                {{ formatQuestionPoints(question) }} pts
                            </span>
                        </div>
                    </div>

                    <dl class="space-y-1 text-xs">
                        <div>
                            <dt class="inline font-medium text-fb-muted">Your answer: </dt>
                            <dd class="inline text-fb-foreground">
                                {{
                                    question.yourAnswerLabels.length > 0
                                        ? question.yourAnswerLabels.join(', ')
                                        : 'No answer'
                                }}
                            </dd>
                        </div>
                        <div v-if="formatCorrectAnswer(question)">
                            <dt class="inline font-medium text-fb-muted">Correct answer: </dt>
                            <dd class="inline text-fb-foreground">
                                {{ formatCorrectAnswer(question) }}
                            </dd>
                        </div>
                    </dl>

                    <p v-if="question.feedback" class="text-xs text-fb-foreground">
                        {{ question.feedback }}
                    </p>
                    <p
                        v-if="question.explanation"
                        class="border-t border-fb-border-subtle pt-1.5 text-xs text-fb-muted"
                    >
                        <span class="font-medium text-fb-foreground">Explanation:</span>
                        {{ question.explanation }}
                    </p>
                </li>
            </ol>
        </section>

        <div
            v-if="attemptsLabel || canAttemptAgain"
            class="flex flex-wrap items-center justify-between gap-3 border-t border-fb-border-subtle pt-4"
        >
            <p v-if="attemptsLabel" class="text-sm text-fb-muted">
                {{ attemptsLabel }}
            </p>

            <div v-if="canAttemptAgain" class="flex flex-wrap items-center gap-2">
                <button
                    v-if="isRetryCoolingDown && props.result.retryAvailableAt"
                    type="button"
                    disabled
                    aria-disabled="true"
                    data-slot="quiz-retry-button"
                    :class="
                        cn(
                            buttonBase,
                            ACTION_VARIANT_CLASSES.outline,
                            'cursor-not-allowed opacity-60',
                        )
                    "
                >
                    <span>
                        {{ props.tryAgainLabel }} — Available at
                        <time :datetime="props.result.retryAvailableAt">{{ retryTimeLabel }}</time>
                    </span>
                </button>
                <a
                    v-else-if="safeRetryUrl"
                    :href="safeRetryUrl"
                    data-slot="quiz-retry-button"
                    :class="cn(buttonBase, ACTION_VARIANT_CLASSES.primary)"
                >
                    {{ props.tryAgainLabel }}
                </a>
                <button
                    v-else
                    type="button"
                    data-slot="quiz-retry-button"
                    :class="cn(buttonBase, ACTION_VARIANT_CLASSES.primary)"
                    @click="emit('retry')"
                >
                    {{ props.tryAgainLabel }}
                </button>
            </div>
        </div>
    </div>
</template>

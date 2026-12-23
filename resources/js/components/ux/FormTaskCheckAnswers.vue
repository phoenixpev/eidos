<script setup lang="ts">
import { computed, nextTick, shallowRef, useId, useTemplateRef, watch } from 'vue';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import type { ReviewSummaryGroup, ReviewSummaryRow } from '../../types/ux';
import FormReviewSummary from './FormReviewSummary.vue';
import FormTaskCompletionQuestion from './FormTaskCompletionQuestion.vue';

const {
    taskLabel,
    groups,
    explicitCompletion = true,
    initialCompleted = null,
    submitting = false,
    changeLabel = 'Change',
} = defineProps<{
    taskLabel: string;
    groups: ReviewSummaryGroup[];
    explicitCompletion?: boolean;
    initialCompleted?: boolean | null;
    submitting?: boolean;
    changeLabel?: string;
}>();

const emit = defineEmits<{
    change: [row: ReviewSummaryRow];
    save: [completed: boolean];
    back: [];
}>();

const markedComplete = shallowRef<boolean | null>(initialCompleted);
const validationNotice = shallowRef<string>('');
const validationNoticeId = useId();
const completionWrapRef = useTemplateRef<HTMLElement>('completionWrapEl');

watch(
    () => [taskLabel, initialCompleted] as const,
    ([, nextCompleted]) => {
        markedComplete.value = nextCompleted;
        validationNotice.value = '';
    },
);

const title = computed<string>(() => `Check your answers: ${taskLabel}`);

async function handleSave(): Promise<void> {
    if (explicitCompletion && markedComplete.value === null) {
        validationNotice.value = 'Select whether you have completed this section.';
        await nextTick();
        const firstRadio = completionWrapRef.value?.querySelector<HTMLElement>('[role="radio"]');
        firstRadio?.focus();
        return;
    }
    validationNotice.value = '';
    emit('save', explicitCompletion ? markedComplete.value === true : true);
}
</script>

<template>
    <div data-slot="task-check-answers" class="space-y-6 text-start">
        <FormReviewSummary
            :groups="groups"
            :title="title"
            :change-label="changeLabel"
            @change="emit('change', $event)"
        />

        <div v-if="explicitCompletion" ref="completionWrapEl" class="space-y-2">
            <FormTaskCompletionQuestion
                v-model="markedComplete"
                :disabled="submitting"
                :aria-invalid="validationNotice ? 'true' : undefined"
                :aria-describedby="validationNotice ? validationNoticeId : undefined"
            />
            <p v-if="validationNotice" :id="validationNoticeId" role="alert" class="text-sm font-medium text-fb-danger">
                {{ validationNotice }}
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <button
                type="button"
                :disabled="submitting"
                :class="
                    cn(
                        'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60',
                        ACTION_VARIANT_CLASSES.primary,
                    )
                "
                @click="handleSave"
            >
                {{ submitting ? 'Saving…' : 'Save and return to task list' }}
            </button>
            <button
                type="button"
                :disabled="submitting"
                :class="
                    cn(
                        'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                        ACTION_VARIANT_CLASSES.ghost,
                    )
                "
                @click="emit('back')"
            >
                Return to task list
            </button>
        </div>
    </div>
</template>

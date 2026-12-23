<script setup lang="ts">
import { computed, nextTick, useId, useTemplateRef } from 'vue';
import { clampHeadingLevel, useHeadingLevel } from '../../composables/context';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import type { ResolvedTaskGroup, ResolvedTaskItem } from '../../types/ux';
import FormTaskListItem from './FormTaskListItem.vue';

const {
    groups,
    progressSummary,
    incompleteTasks = [],
    submitAttempted = false,
    submitting = false,
    draftsEnabled = true,
    showProgressSummary = true,
    urlSync = true,
    submitLabel = 'Submit application',
    announcement = '',
    baseHeadingLevel = undefined,
} = defineProps<{
    groups: ResolvedTaskGroup[];
    progressSummary: string;
    incompleteTasks?: ResolvedTaskItem[];
    submitAttempted?: boolean;
    submitting?: boolean;
    draftsEnabled?: boolean;
    showProgressSummary?: boolean;
    urlSync?: boolean;
    submitLabel?: string;
    announcement?: string;
    baseHeadingLevel?: number;
}>();

const emit = defineEmits<{
    open: [taskName: string];
    submit: [];
}>();

const inheritedLevel = useHeadingLevel();
const errorSummaryRef = useTemplateRef<HTMLElement>('errorSummaryEl');
const errorTitleId = useId();

const groupHeadingTag = computed<string>(() => {
    const level =
        baseHeadingLevel !== undefined
            ? clampHeadingLevel(baseHeadingLevel)
            : inheritedLevel.value;
    return `h${level}`;
});

const showIncompleteSummary = computed<boolean>(
    () => submitAttempted && incompleteTasks.length > 0,
);

async function handleSubmit(): Promise<void> {
    if (submitting) {
        return;
    }
    emit('submit');
    if (incompleteTasks.length > 0) {
        await nextTick();
        errorSummaryRef.value?.focus();
    }
}

function handleIncompleteClick(event: MouseEvent, task: ResolvedTaskItem): void {
    event.preventDefault();
    if (task.status === 'cannot_start_yet') {
        return;
    }
    emit('open', task.name);
}
</script>

<template>
    <div data-slot="task-list-hub" class="space-y-6 text-start text-fb-foreground">
        <slot name="task-list-header" />

        <div
            v-if="!draftsEnabled"
            role="note"
            class="rounded-[var(--radius-fb-input)] border border-fb-warning/60 bg-fb-warning/10 px-4 py-3 text-sm text-fb-foreground"
        >
            Your progress will be lost if you leave this page.
        </div>

        <div
            v-if="showProgressSummary"
            data-slot="task-list-progress"
            class="text-sm font-medium text-fb-foreground"
            aria-live="polite"
            aria-atomic="true"
        >
            {{ progressSummary }}
        </div>

        <span role="status" aria-live="polite" aria-atomic="true" class="sr-only">
            {{ announcement }}
        </span>

        <div
            v-if="showIncompleteSummary"
            ref="errorSummaryEl"
            tabindex="-1"
            role="alert"
            :aria-labelledby="errorTitleId"
            data-slot="task-list-error-summary"
            class="rounded-[var(--radius-fb-card)] border-2 border-fb-danger bg-fb-danger/5 p-4 focus:outline-none focus:ring-2 focus:ring-fb-danger"
        >
            <p :id="errorTitleId" class="text-sm font-semibold text-fb-foreground">
                Complete all required sections before submitting
            </p>
            <ul class="mt-2 list-disc space-y-1 ps-5 text-sm">
                <li v-for="task in incompleteTasks" :key="task.name">
                    <span v-if="task.status === 'cannot_start_yet'" class="text-fb-muted">
                        {{ task.label }} — {{ task.prerequisiteMessage || 'Cannot start yet' }}
                    </span>
                    <a
                        v-else
                        :href="`?task=${encodeURIComponent(task.name)}`"
                        class="font-medium text-fb-danger underline underline-offset-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-danger"
                        @click="handleIncompleteClick($event, task)"
                    >
                        {{ task.label }}
                    </a>
                </li>
            </ul>
        </div>

        <section
            v-for="group in groups"
            :key="group.name"
            class="space-y-2"
        >
            <component
                :is="groupHeadingTag"
                class="text-base font-semibold text-fb-foreground"
            >
                {{ group.label }}
            </component>

            <ol
                data-slot="task-list"
                class="divide-y divide-fb-border-subtle rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface px-4"
            >
                <FormTaskListItem
                    v-for="task in group.tasks"
                    :key="task.name"
                    :task="task"
                    :url-sync="urlSync"
                    @open="emit('open', $event)"
                >
                    <template #status="slotProps">
                        <slot
                            :name="`task-${task.name}-status`"
                            v-bind="slotProps"
                        />
                    </template>
                </FormTaskListItem>
            </ol>
        </section>

        <div data-slot="task-list-submit" class="pt-2">
            <slot
                name="task-list-submit"
                :submit="handleSubmit"
                :can-submit="incompleteTasks.length === 0"
                :submitting="submitting"
            >
                <!-- Submit stays intentionally enabled so clicking reveals incomplete tasks. -->
                <button
                    type="button"
                    :disabled="submitting"
                    :aria-busy="submitting ? 'true' : undefined"
                    :class="
                        cn(
                            'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-5 py-2.5 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                            ACTION_VARIANT_CLASSES.primary,
                            submitting && 'cursor-not-allowed opacity-70',
                        )
                    "
                    @click="handleSubmit"
                >
                    {{ submitting ? 'Submitting…' : submitLabel }}
                </button>
            </slot>
        </div>
    </div>
</template>

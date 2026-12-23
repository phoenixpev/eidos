<script setup lang="ts">
import { computed, useId } from 'vue';
import { clampHeadingLevel, useHeadingLevel } from '../../composables/context';
import type { ReviewSummaryGroup, ReviewSummaryRow } from '../../types/ux';

const {
    groups,
    title = 'Check your answers',
    changeLabel = 'Change',
    enterLabel = 'Enter',
    emptyMessage = 'No answers to review yet.',
    readonly = false,
    announcement = '',
    baseHeadingLevel = undefined,
} = defineProps<{
    groups: ReviewSummaryGroup[];
    title?: string | null;
    changeLabel?: string;
    enterLabel?: string;
    emptyMessage?: string;
    readonly?: boolean;
    announcement?: string;
    baseHeadingLevel?: number;
}>();

const emit = defineEmits<{
    change: [row: ReviewSummaryRow];
}>();

const inheritedLevel = useHeadingLevel();
const titleId = useId();

const headingTag = computed<string>(() => {
    const level =
        baseHeadingLevel !== undefined
            ? clampHeadingLevel(baseHeadingLevel)
            : inheritedLevel.value;
    return `h${level}`;
});

const subHeadingTag = computed<string>(() => {
    const base =
        baseHeadingLevel !== undefined
            ? clampHeadingLevel(baseHeadingLevel)
            : inheritedLevel.value;
    return `h${clampHeadingLevel(base + 1)}`;
});

const hasRows = computed<boolean>(() => groups.some((group) => group.rows.length > 0));

function actionText(row: ReviewSummaryRow): string {
    return row.empty && row.required ? enterLabel : changeLabel;
}

function handleChangeClick(event: MouseEvent, row: ReviewSummaryRow): void {
    if (
        event.defaultPrevented ||
        event.button !== 0 ||
        event.metaKey ||
        event.ctrlKey ||
        event.shiftKey ||
        event.altKey
    ) {
        return;
    }
    event.preventDefault();
    emit('change', row);
}
</script>

<template>
    <section
        data-slot="review-summary"
        :aria-labelledby="title ? titleId : undefined"
        class="space-y-5 text-start text-fb-foreground"
    >
        <component
            :is="headingTag"
            v-if="title"
            :id="titleId"
            class="text-lg font-semibold text-fb-foreground"
        >
            {{ title }}
        </component>

        <span role="status" aria-live="polite" aria-atomic="true" class="sr-only">
            {{ announcement }}
        </span>

        <p
            v-if="!hasRows"
            class="rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface-muted/40 p-4 text-sm text-fb-muted"
        >
            {{ emptyMessage }}
        </p>

        <div
            v-for="group in groups"
            v-else
            :key="group.key"
            class="space-y-2"
        >
            <component
                :is="subHeadingTag"
                v-if="group.heading"
                class="text-base font-semibold text-fb-foreground"
            >
                {{ group.heading }}
            </component>

            <dl class="divide-y divide-fb-border-subtle rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface">
                <div
                    v-for="row in group.rows"
                    :key="row.path"
                    :data-review-row="row.path"
                    class="grid grid-cols-1 gap-1 px-4 py-3 sm:grid-cols-12 sm:items-start sm:gap-4"
                >
                    <dt class="text-sm font-medium text-fb-foreground sm:col-span-4">
                        {{ row.label }}
                    </dt>

                    <dd class="min-w-0 break-words text-sm text-fb-foreground sm:col-span-6">
                        <span v-if="row.redacted" class="font-mono tracking-widest text-fb-muted">
                            ••••
                            <span class="sr-only">Redacted</span>
                        </span>
                        <span v-else-if="row.empty" class="text-fb-muted">
                            Not provided
                        </span>
                        <span v-else>
                            {{ row.displayValue }}
                        </span>
                    </dd>

                    <dd class="flex sm:col-span-2 sm:justify-end">
                        <a
                            v-if="!readonly && row.canChange"
                            :href="row.href"
                            data-slot="change-link"
                            :data-form-change-link="row.path"
                            class="fb-touch-target inline-flex items-center text-sm font-medium text-fb-primary underline underline-offset-4 hover:opacity-80 focus-visible:rounded-[var(--radius-fb-input)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            @click="handleChangeClick($event, row)"
                        >
                            {{ actionText(row) }}<span class="sr-only"> {{ row.label }}</span>
                        </a>
                    </dd>
                </div>
            </dl>
        </div>
    </section>
</template>

<script setup lang="ts">
import { computed, useId } from 'vue';
import { buildQueryParamUrl } from '../../engine/urlSafety';
import type { ResolvedTaskItem } from '../../types/ux';
import FormTaskStatusTag from './FormTaskStatusTag.vue';

const { task, urlSync = true } = defineProps<{
    task: ResolvedTaskItem;
    urlSync?: boolean;
}>();

const emit = defineEmits<{
    open: [taskName: string];
}>();

const statusId = useId();
const prereqId = useId();
const hintId = useId();

const isLocked = computed<boolean>(
    () => task.status === 'cannot_start_yet' || task.status === 'not_applicable',
);

const describedBy = computed<string>(() => {
    const ids = [statusId];
    if (task.status === 'cannot_start_yet' && task.prerequisiteMessage) {
        ids.push(prereqId);
    }
    if (task.hint) {
        ids.push(hintId);
    }
    return ids.join(' ');
});

const taskHref = computed<string>(() => {
    if (!urlSync || typeof window === 'undefined') {
        return `?task=${encodeURIComponent(task.name)}`;
    }
    return (
        buildQueryParamUrl(window.location.href, 'task', task.name) ??
        `?task=${encodeURIComponent(task.name)}`
    );
});

function handleLinkClick(event: MouseEvent): void {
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
    emit('open', task.name);
}
</script>

<template>
    <li
        data-slot="task-list-item"
        :data-form-task="task.name"
        :data-state="task.status"
        class="flex flex-col gap-2 py-3 sm:flex-row sm:items-start sm:justify-between sm:gap-4"
    >
        <div class="min-w-0 flex-1 space-y-1 text-start">
            <div class="flex flex-wrap items-center gap-2">
                <!-- Plain text (NOT a link or disabled button) when prerequisite is unmet or task is N/A. -->
                <span
                    v-if="isLocked"
                    :aria-describedby="describedBy"
                    class="text-sm font-medium text-fb-muted"
                >
                    {{ task.label }}
                </span>
                <a
                    v-else
                    :href="taskHref"
                    :aria-describedby="describedBy"
                    class="fb-touch-target inline-flex items-center text-sm font-medium text-fb-primary underline underline-offset-4 hover:opacity-80 focus-visible:rounded-[var(--radius-fb-input)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    @click="handleLinkClick"
                >
                    {{ task.label }}
                </a>

                <span
                    v-if="task.optional"
                    class="text-xs text-fb-muted"
                >
                    (Optional)
                </span>
            </div>

            <p v-if="task.hint" :id="hintId" class="text-xs text-fb-muted">
                {{ task.hint }}
            </p>

            <p
                v-if="task.status === 'cannot_start_yet' && task.prerequisiteMessage"
                :id="prereqId"
                class="text-xs text-fb-muted"
            >
                {{ task.prerequisiteMessage }}
            </p>
        </div>

        <div class="shrink-0">
            <slot name="status" :task="task" :status-id="statusId">
                <FormTaskStatusTag :id="statusId" :status="task.status" />
            </slot>
        </div>
    </li>
</template>

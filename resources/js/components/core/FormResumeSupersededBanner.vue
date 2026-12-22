<script setup lang="ts">
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';

const props = withDefaults(
    defineProps<{
        message?: string;
        reloadLabel?: string;
        reloadHandler?: () => void;
    }>(),
    {
        message: 'This form was opened from a newer link. Reload to continue there.',
        reloadLabel: 'Reload',
        reloadHandler: undefined,
    },
);

const emit = defineEmits<{
    reload: [];
}>();

function handleReload(): void {
    if (props.reloadHandler) {
        props.reloadHandler();
    }
    emit('reload');
}
</script>

<template>
    <div
        role="alert"
        data-slot="resume-superseded-banner"
        class="flex flex-wrap items-center justify-between gap-3 rounded-[var(--radius-fb-card)] border border-fb-warning/40 bg-fb-warning/10 px-4 py-3 text-start text-sm text-fb-foreground print:hidden"
    >
        <div class="flex min-w-0 flex-1 items-start gap-2.5">
            <svg
                class="mt-0.5 size-4 shrink-0 text-fb-warning"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <path
                    d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"
                    stroke-linejoin="round"
                />
                <path d="M12 9v4m0 4h.01" stroke-linecap="round" />
            </svg>
            <p class="min-w-0 flex-1 font-medium text-fb-foreground">
                {{ props.message }}
            </p>
        </div>

        <button
            type="button"
            data-slot="resume-superseded-reload"
            :class="
                cn(
                    'inline-flex shrink-0 items-center justify-center rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                    ACTION_VARIANT_CLASSES.outline,
                )
            "
            @click="handleReload"
        >
            {{ props.reloadLabel }}
        </button>
    </div>
</template>

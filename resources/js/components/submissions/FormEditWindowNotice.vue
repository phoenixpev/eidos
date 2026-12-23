<script setup lang="ts">
import { computed } from 'vue';
import { useEditWindow } from '../../composables/useEditWindow';

const props = defineProps<{
    editableUntil: string | null;
    reference?: string | null;
}>();

const windowState = useEditWindow(() => ({ editableUntil: props.editableUntil }));

const dateFormatter = (() => {
    try {
        return new Intl.DateTimeFormat(undefined, {
            day: 'numeric',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        });
    } catch {
        return null;
    }
})();

const formattedDeadline = computed<string>(() => {
    if (!props.editableUntil) {
        return '';
    }
    const parsed = new Date(props.editableUntil);
    if (Number.isNaN(parsed.getTime()) || !dateFormatter) {
        return props.editableUntil;
    }
    return dateFormatter.format(parsed);
});
</script>

<template>
    <div
        v-if="props.editableUntil"
        data-slot="edit-window-notice"
        :data-state="windowState.isOpen.value ? 'open' : 'closed'"
        class="flex flex-wrap items-center justify-between gap-2 rounded-[var(--radius-fb-input)] border px-4 py-3 text-sm"
        :class="
            windowState.isOpen.value
                ? 'border-fb-primary/40 bg-fb-primary/10 text-fb-foreground'
                : 'border-fb-warning/50 bg-fb-warning/10 text-fb-foreground'
        "
    >
        <p class="min-w-0 flex-1">
            <template v-if="windowState.isOpen.value">
                You can edit this submission until
                <time :datetime="props.editableUntil" class="font-semibold">{{ formattedDeadline }}</time>.
            </template>
            <template v-else>
                The edit window closed on
                <time :datetime="props.editableUntil" class="font-semibold">{{ formattedDeadline }}</time>.
            </template>
        </p>

        <div class="flex items-center gap-3 text-xs text-fb-muted">
            <span v-if="windowState.isOpen.value" class="tabular-nums">
                {{ windowState.remaining.value }} left
            </span>
            <code v-if="props.reference" class="font-mono font-semibold text-fb-foreground tabular-nums">
                {{ props.reference }}
            </code>
        </div>
    </div>
</template>

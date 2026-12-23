<script setup lang="ts">
import { computed } from 'vue';

const props = withDefaults(
    defineProps<{
        label: string;
        value: unknown;
        removed?: boolean;
        path?: string;
    }>(),
    {
        removed: false,
        path: undefined,
    },
);

const isStructured = computed<boolean>(
    () => props.value !== null && typeof props.value === 'object',
);

const formattedValue = computed<string>(() => {
    if (props.value === null || props.value === undefined || props.value === '') {
        return '—';
    }
    if (typeof props.value === 'boolean') {
        return props.value ? 'Yes' : 'No';
    }
    if (typeof props.value === 'string' || typeof props.value === 'number') {
        return String(props.value);
    }
    try {
        return JSON.stringify(props.value, null, 2);
    } catch {
        return String(props.value);
    }
});
</script>

<template>
    <div
        data-slot="value-display"
        :data-field-path="props.path"
        :data-state="props.removed ? 'removed' : 'active'"
        class="space-y-1 rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface px-3.5 py-2.5 text-sm"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <dt class="text-xs font-medium text-fb-muted">{{ props.label }}</dt>
            <span
                v-if="props.removed"
                data-state="removed"
                class="inline-flex items-center rounded-full border border-fb-border bg-fb-surface-muted px-2 py-0.5 text-[11px] font-medium text-fb-muted"
            >
                No longer in form
            </span>
        </div>
        <dd class="text-fb-foreground">
            <pre
                v-if="isStructured"
                tabindex="0"
                class="max-h-48 overflow-auto rounded bg-fb-surface-muted p-2 font-mono text-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
            >{{ formattedValue }}</pre>
            <span v-else class="whitespace-pre-wrap break-words">{{ formattedValue }}</span>
        </dd>
    </div>
</template>

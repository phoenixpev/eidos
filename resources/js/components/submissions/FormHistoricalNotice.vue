<script setup lang="ts">
import { computed } from 'vue';
import type { HistoricalSchemaMeta } from '../../types/submissions';

const props = defineProps<{
    historical: HistoricalSchemaMeta;
}>();

const showVersionNotice = computed<boolean>(
    () => props.historical.formVersion !== props.historical.currentFormVersion,
);

const showFallbackNotice = computed<boolean>(
    () => props.historical.fallbackReason !== null,
);
</script>

<template>
    <div
        v-if="showVersionNotice || showFallbackNotice"
        data-slot="historical-notice"
        role="note"
        class="space-y-1 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface-muted px-4 py-3 text-xs text-fb-foreground"
    >
        <p v-if="showVersionNotice" class="font-medium">
            Submitted with version {{ props.historical.formVersion }} of this form
            <span class="font-normal text-fb-muted">
                (current version is {{ props.historical.currentFormVersion }}).
            </span>
        </p>
        <p v-if="props.historical.fallbackReason === 'missing_archive'" class="text-fb-muted">
            Displayed with the current form layout; some fields may differ.
        </p>
        <p v-else-if="props.historical.fallbackReason === 'unsupported_format'" class="text-fb-muted">
            This archived layout uses a newer format; displayed with the current form layout.
        </p>
    </div>
</template>

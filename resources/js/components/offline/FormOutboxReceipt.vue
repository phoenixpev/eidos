<script setup lang="ts">
import { onMounted, useId, useTemplateRef } from 'vue';

const props = withDefaults(
    defineProps<{
        localReference: string;
        formLabel?: string;
        multiSubmit?: boolean;
        capturedAt?: string | null;
    }>(),
    {
        formLabel: 'Submission',
        multiSubmit: false,
        capturedAt: null,
    },
);

const emit = defineEmits<{
    'start-another': [];
    'view-outbox': [];
}>();

const headingId = useId();
const headingRef = useTemplateRef<HTMLHeadingElement>('heading');

onMounted(() => {
    headingRef.value?.focus();
});
</script>

<template>
    <section
        data-slot="outbox-receipt"
        data-form-state="queued_offline"
        role="region"
        :aria-labelledby="headingId"
        class="space-y-4 rounded-[var(--radius-fb-card)] border border-fb-warning/50 bg-fb-surface p-6 text-fb-foreground shadow-xs"
    >
        <div class="flex items-start gap-3">
            <svg
                class="mt-0.5 size-6 shrink-0 text-fb-warning"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <circle cx="12" cy="12" r="9" />
                <path d="M12 7v5l3 2" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
            <div class="space-y-1">
                <p class="text-xs font-medium uppercase tracking-wide text-fb-warning">
                    Waiting to send
                </p>
                <h2
                    :id="headingId"
                    ref="heading"
                    tabindex="-1"
                    class="text-lg font-semibold focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                >
                    {{ props.formLabel }} saved offline
                </h2>
                <p class="text-sm text-fb-muted">
                    It will be sent automatically once your connection is restored.
                </p>
            </div>
        </div>

        <div class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted px-4 py-3 text-sm">
            <span class="block text-xs font-medium text-fb-muted">Local reference</span>
            <code class="font-mono text-sm font-semibold text-fb-foreground tabular-nums">
                {{ props.localReference }}
            </code>
            <p v-if="props.capturedAt" class="mt-1 text-xs text-fb-muted">
                Saved <time :datetime="props.capturedAt">{{ props.capturedAt }}</time>
            </p>
        </div>

        <div class="flex flex-wrap gap-2">
            <button
                v-if="props.multiSubmit"
                type="button"
                class="rounded-[var(--radius-fb-input)] bg-fb-primary px-4 py-2 text-sm font-medium text-fb-primary-foreground fb-touch-target hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                @click="emit('start-another')"
            >
                Start another
            </button>
            <button
                type="button"
                class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-4 py-2 text-sm font-medium text-fb-foreground fb-touch-target hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                @click="emit('view-outbox')"
            >
                View outbox
            </button>
        </div>
    </section>
</template>

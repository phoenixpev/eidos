<script setup lang="ts">
const props = withDefaults(
    defineProps<{
        online: boolean;
        offlineEnabled?: boolean;
        message?: string;
    }>(),
    {
        offlineEnabled: true,
        message: "You're offline. Submissions will be saved to your outbox and sent automatically.",
    },
);
</script>

<template>
    <div role="status" aria-live="polite" aria-atomic="true">
        <div
            v-if="!props.online && props.offlineEnabled"
            data-slot="offline-banner"
            class="flex items-start gap-2.5 rounded-[var(--radius-fb-input)] border border-fb-warning/50 bg-fb-warning/10 px-4 py-3 text-sm text-fb-foreground"
        >
            <svg
                class="mt-0.5 size-4 shrink-0 text-fb-warning"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <path d="M12 9v4m0 4h.01" stroke-linecap="round" />
                <path d="M10.3 3.9 2.6 17.5A2 2 0 0 0 4.3 20h15.4a2 2 0 0 0 1.7-2.5L13.7 3.9a2 2 0 0 0-3.4 0Z" />
            </svg>
            <p class="min-w-0 flex-1">{{ props.message }}</p>
        </div>
    </div>
</template>

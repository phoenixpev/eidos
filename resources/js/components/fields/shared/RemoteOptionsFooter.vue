<script setup lang="ts">
import { computed } from 'vue';

const props = withDefaults(
    defineProps<{
        loading: boolean;
        loadingMore?: boolean;
        error?: string | null;
        hasMore?: boolean;
        empty?: boolean;
        count?: number;
        isWaiting?: boolean;
        waitingPlaceholder?: string | null;
        emptyMessage?: string;
        loadMoreLabel?: string;
        retryLabel?: string;
        hasLoaded?: boolean;
    }>(),
    {
        loadingMore: false,
        error: null,
        hasMore: false,
        empty: false,
        count: 0,
        isWaiting: false,
        waitingPlaceholder: null,
        emptyMessage: 'No options found.',
        loadMoreLabel: 'Load more',
        retryLabel: 'Retry',
        hasLoaded: true,
    },
);

const emit = defineEmits<{
    retry: [];
    loadMore: [];
}>();

const liveAnnouncement = computed(() => {
    if (props.isWaiting) {
        return props.waitingPlaceholder ?? 'Select a parent option first.';
    }
    if (props.loading) {
        return 'Loading options...';
    }
    if (props.error) {
        return props.error;
    }
    if (!props.hasLoaded) {
        return '';
    }
    if (props.empty || props.count === 0) {
        return props.emptyMessage;
    }
    return props.count === 1 ? '1 option available.' : `${props.count} options available.`;
});
</script>

<template>
    <div class="w-full">
        <span class="sr-only" aria-live="polite" aria-atomic="true">
            {{ liveAnnouncement }}
        </span>

        <div
            v-if="isWaiting"
            class="text-fb-muted px-3 py-2 text-start text-xs"
        >
            {{ waitingPlaceholder ?? 'Select a parent option first.' }}
        </div>

        <div
            v-else-if="loading && !loadingMore"
            class="text-fb-muted flex items-center gap-2 px-3 py-2.5 text-xs"
        >
            <svg
                aria-hidden="true"
                class="size-3.5 shrink-0 motion-safe:animate-spin"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
            >
                <path d="M21 12a9 9 0 1 1-6.219-8.56" />
            </svg>
            <span>Loading options...</span>
        </div>

        <div
            v-if="error"
            role="alert"
            class="border-fb-danger/30 bg-fb-danger/5 text-fb-danger flex items-center justify-between gap-2 border-t px-3 py-2 text-xs"
        >
            <span class="min-w-0 flex-1 text-start">{{ error }}</span>
            <button
                type="button"
                class="fb-touch-target border-fb-danger/40 hover:bg-fb-danger/10 focus-visible:ring-fb-danger inline-flex shrink-0 items-center rounded-[var(--radius-fb-input)] border px-2 py-1 text-xs font-medium focus-visible:outline-none focus-visible:ring-2"
                @click="emit('retry')"
            >
                {{ retryLabel }}
            </button>
        </div>

        <div
            v-if="!isWaiting && !loading && !error && hasLoaded && empty"
            class="text-fb-muted px-3 py-2.5 text-center text-xs"
        >
            {{ emptyMessage }}
        </div>

        <div
            v-if="hasMore && !isWaiting && !loading && !error"
            class="border-fb-border border-t p-1.5"
        >
            <button
                type="button"
                class="fb-touch-target text-fb-primary hover:bg-fb-surface-muted focus-visible:ring-fb-ring flex w-full items-center justify-center gap-2 rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                :disabled="loadingMore"
                @click="emit('loadMore')"
            >
                <svg
                    v-if="loadingMore"
                    aria-hidden="true"
                    class="size-3.5 shrink-0 motion-safe:animate-spin"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                >
                    <path d="M21 12a9 9 0 1 1-6.219-8.56" />
                </svg>
                <span>{{ loadingMore ? 'Loading more...' : loadMoreLabel }}</span>
            </button>
        </div>
    </div>
</template>

<script setup lang="ts">
import { computed } from 'vue';
import { cn } from '../../engine/cn';
import { isSafeActionUrl } from '../../engine/http';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';

const {
    url,
    label = 'Print a blank copy',
} = defineProps<{
    url: string | null | undefined;
    label?: string;
}>();

const safeUrl = computed<string | null>(() => (isSafeActionUrl(url) ? (url ?? null) : null));
</script>

<template>
    <a
        v-if="safeUrl"
        :href="safeUrl"
        target="_blank"
        rel="noopener noreferrer"
        data-slot="blank-print-button"
        :class="
            cn(
                'fb-touch-target inline-flex items-center gap-2 rounded-[var(--radius-fb-input)] px-3 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 print:hidden',
                ACTION_VARIANT_CLASSES.outline,
            )
        "
    >
        <svg
            class="size-4 shrink-0"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            stroke-linecap="round"
            stroke-linejoin="round"
            aria-hidden="true"
        >
            <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2" />
            <path d="M6 9V3a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v6" />
            <rect width="12" height="8" x="6" y="14" rx="1" />
        </svg>
        <span>{{ label }}</span>
        <span class="sr-only"> (opens in new tab)</span>
    </a>
</template>

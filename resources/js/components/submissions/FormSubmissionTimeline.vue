<script setup lang="ts">
import type { SubmissionTimelineEntry } from '../../types/submissions';

const props = withDefaults(
    defineProps<{
        entries: SubmissionTimelineEntry[];
        heading?: string;
    }>(),
    {
        heading: 'Activity timeline',
    },
);

const absoluteFormatter = (() => {
    try {
        return new Intl.DateTimeFormat(undefined, {
            year: 'numeric',
            month: 'short',
            day: 'numeric',
            hour: 'numeric',
            minute: '2-digit',
            second: '2-digit',
        });
    } catch {
        return null;
    }
})();

function formatAbsolute(iso: string): string {
    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime()) || !absoluteFormatter) {
        return iso;
    }
    return absoluteFormatter.format(parsed);
}

function formatRelative(iso: string): string {
    const parsed = Date.parse(iso);
    if (Number.isNaN(parsed)) {
        return iso;
    }
    const diffSec = Math.round((Date.now() - parsed) / 1000);
    if (diffSec < 60) {
        return 'Just now';
    }
    const diffMin = Math.round(diffSec / 60);
    if (diffMin < 60) {
        return `${diffMin}m ago`;
    }
    const diffHours = Math.round(diffMin / 60);
    if (diffHours < 24) {
        return `${diffHours}h ago`;
    }
    const diffDays = Math.round(diffHours / 24);
    if (diffDays < 30) {
        return `${diffDays}d ago`;
    }
    return formatAbsolute(iso);
}
</script>

<template>
    <section
        data-slot="submission-timeline"
        class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-4"
        :aria-label="props.heading"
    >
        <h2 class="text-sm font-semibold text-fb-foreground">{{ props.heading }}</h2>

        <p v-if="props.entries.length === 0" class="text-sm text-fb-muted">
            No workflow activity recorded yet.
        </p>

        <ol v-else class="space-y-4 border-s border-fb-border-subtle ps-4">
            <li
                v-for="entry in props.entries"
                :key="entry.id"
                class="relative space-y-1 text-sm"
            >
                <span
                    aria-hidden="true"
                    class="absolute -start-[1.3125rem] top-1.5 size-2.5 rounded-full border-2 border-fb-surface bg-fb-primary"
                />
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <p class="font-medium text-fb-foreground">
                        {{ entry.label }}
                        <span v-if="entry.fromStatus && entry.toStatus && entry.fromStatus !== entry.toStatus" class="font-normal text-fb-muted">
                            ({{ entry.fromStatus }} <span aria-hidden="true" class="inline-block rtl:scale-x-[-1]">→</span><span class="sr-only">to</span> {{ entry.toStatus }})
                        </span>
                    </p>
                    <time
                        :datetime="entry.createdAt"
                        :title="formatAbsolute(entry.createdAt)"
                        class="text-xs text-fb-muted tabular-nums"
                    >
                        {{ formatRelative(entry.createdAt) }}
                    </time>
                </div>
                <p class="text-xs text-fb-muted">
                    <span>{{ entry.actor ?? 'System' }}</span>
                    <span v-if="entry.stage"> · Stage: {{ entry.stage }}</span>
                    <span v-if="entry.round > 0"> · Round {{ entry.round }}</span>
                </p>
                <p
                    v-if="entry.comment"
                    class="mt-1 rounded-[var(--radius-fb-input)] bg-fb-surface-muted px-3 py-2 text-xs text-fb-foreground whitespace-pre-wrap"
                >
                    {{ entry.comment }}
                </p>
            </li>
        </ol>
    </section>
</template>

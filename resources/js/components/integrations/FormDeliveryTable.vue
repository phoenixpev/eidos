<script setup lang="ts">
import type { DeliverySummary } from '../../types/integrations';

const props = withDefaults(
    defineProps<{
        deliveries: DeliverySummary[];
        loading?: boolean;
        announcement?: string;
        caption?: string;
    }>(),
    {
        loading: false,
        announcement: '',
        caption: 'Webhook and destination deliveries',
    },
);

const emit = defineEmits<{
    select: [delivery: DeliverySummary];
}>();

const dateFormatter = (() => {
    try {
        return new Intl.DateTimeFormat(undefined, {
            month: 'short',
            day: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        });
    } catch {
        return null;
    }
})();

function formatDate(iso: string): string {
    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime()) || !dateFormatter) {
        return iso;
    }
    return dateFormatter.format(parsed);
}

function statusChipClasses(status: DeliverySummary['status']): string {
    switch (status) {
        case 'succeeded':
            return 'border-fb-success/40 bg-fb-success/10 text-fb-success';
        case 'failed':
            return 'border-fb-danger/40 bg-fb-danger/10 text-fb-danger';
        case 'retrying':
        case 'pending':
        case 'in_flight':
            return 'border-fb-warning/50 bg-fb-warning/10 text-fb-warning';
        default:
            return 'border-fb-border bg-fb-surface-muted text-fb-muted';
    }
}
</script>

<template>
    <div data-slot="delivery-table" class="space-y-2">
        <span role="status" aria-live="polite" class="sr-only">
            {{ props.announcement }}
        </span>

        <div class="overflow-x-auto rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface">
            <table
                :aria-busy="props.loading ? 'true' : undefined"
                class="min-w-full border-collapse text-start text-sm text-fb-foreground"
            >
                <caption class="sr-only">{{ props.caption }}</caption>
                <thead class="border-b border-fb-border-subtle bg-fb-surface-muted text-xs font-semibold uppercase tracking-wide text-fb-muted">
                    <tr>
                        <th scope="col" class="px-4 py-3 text-start">Endpoint</th>
                        <th scope="col" class="px-4 py-3 text-start">Driver</th>
                        <th scope="col" class="px-4 py-3 text-start">Event</th>
                        <th scope="col" class="px-4 py-3 text-start">Submission</th>
                        <th scope="col" class="px-4 py-3 text-start">Status</th>
                        <th scope="col" class="px-4 py-3 text-end">Attempts</th>
                        <th scope="col" class="px-4 py-3 text-end">HTTP</th>
                        <th scope="col" class="px-4 py-3 text-start">Created</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-fb-border-subtle">
                    <template v-if="props.loading">
                        <tr v-for="idx in 5" :key="`skel-${idx}`" aria-hidden="true">
                            <td colspan="8" class="px-4 py-3">
                                <div class="h-4 w-full rounded bg-fb-surface-muted motion-safe:animate-pulse" />
                            </td>
                        </tr>
                    </template>
                    <template v-else-if="props.deliveries.length === 0">
                        <tr>
                            <td colspan="8" class="px-4 py-10 text-center text-sm text-fb-muted">
                                No deliveries match the selected filters.
                            </td>
                        </tr>
                    </template>
                    <template v-else>
                        <tr
                            v-for="row in props.deliveries"
                            :key="row.id"
                            class="hover:bg-fb-surface-muted/40"
                        >
                            <th scope="row" class="px-4 py-3 text-start font-medium">
                                <button
                                    type="button"
                                    class="inline-flex items-center text-fb-primary underline-offset-4 fb-touch-target hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                    @click="emit('select', row)"
                                >
                                    {{ row.endpointKey }}
                                </button>
                            </th>
                            <td class="px-4 py-3 text-xs text-fb-muted">{{ row.driver }}</td>
                            <td class="px-4 py-3 text-xs">{{ row.event }}</td>
                            <td class="px-4 py-3 font-mono text-xs tabular-nums">
                                {{ row.submissionReference ?? '—' }}
                            </td>
                            <td class="px-4 py-3">
                                <span
                                    :data-state="row.status"
                                    :class="[
                                        'inline-flex items-center rounded-full border px-2 py-0.5 text-xs font-medium',
                                        statusChipClasses(row.status),
                                    ]"
                                >
                                    {{ row.status.replace(/_/g, ' ') }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-end text-xs tabular-nums">
                                {{ row.attemptCount }} / {{ row.maxAttempts }}
                            </td>
                            <td class="px-4 py-3 text-end font-mono text-xs tabular-nums">
                                {{ row.lastHttpStatus ?? '—' }}
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-xs text-fb-muted">
                                <time :datetime="row.createdAt">{{ formatDate(row.createdAt) }}</time>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </div>
</template>

<script setup lang="ts">
import { computed } from 'vue';
import { sanitizeSameOriginUrl } from '../../engine/urlSafety';
import type { InboxColumn, SubmissionSummary } from '../../types/submissions';
import FormSubmissionStatusBadge from './FormSubmissionStatusBadge.vue';

const props = withDefaults(
    defineProps<{
        formKey: string;
        columns: InboxColumn[];
        rows: SubmissionSummary[];
        sort?: string;
        dir?: 'asc' | 'desc';
        loading?: boolean;
        detailUrlBuilder?: (submission: SubmissionSummary) => string;
        caption?: string;
    }>(),
    {
        sort: 'submitted_at',
        dir: 'desc',
        loading: false,
        detailUrlBuilder: undefined,
        caption: 'Form submissions',
    },
);

const emit = defineEmits<{
    sort: [column: string];
}>();

const dateFormatter = (() => {
    try {
        return new Intl.DateTimeFormat(undefined, {
            year: 'numeric',
            month: 'short',
            day: 'numeric',
            hour: 'numeric',
            minute: '2-digit',
        });
    } catch {
        return null;
    }
})();

const totalColumns = computed<number>(() => 5 + props.columns.length);

function getAriaSort(column: string): 'ascending' | 'descending' | 'none' {
    if (props.sort !== column) {
        return 'none';
    }
    return props.dir === 'asc' ? 'ascending' : 'descending';
}

function resolveDetailUrl(row: SubmissionSummary): string {
    const raw = props.detailUrlBuilder
        ? props.detailUrlBuilder(row)
        : `/form-builder/admin/inbox/${encodeURIComponent(props.formKey)}/submissions/${encodeURIComponent(row.id)}`;
    return sanitizeSameOriginUrl(raw) ?? '#';
}

function formatDate(iso: string): string {
    if (!iso) {
        return '—';
    }
    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime()) || !dateFormatter) {
        return iso;
    }
    return dateFormatter.format(parsed);
}

function formatCellValue(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }
    if (typeof value === 'boolean') {
        return value ? 'Yes' : 'No';
    }
    if (typeof value === 'string' || typeof value === 'number') {
        return String(value);
    }
    if (Array.isArray(value)) {
        return value.map((item) => (typeof item === 'object' ? JSON.stringify(item) : String(item))).join(', ');
    }
    try {
        return JSON.stringify(value);
    } catch {
        return '—';
    }
}
</script>

<template>
    <div class="relative overflow-x-auto rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface">
        <table
            :aria-busy="props.loading ? 'true' : undefined"
            class="min-w-full border-collapse text-start text-sm text-fb-foreground"
        >
            <caption class="sr-only">{{ props.caption }}</caption>
            <thead class="border-b border-fb-border-subtle bg-fb-surface-muted text-xs font-semibold uppercase tracking-wide text-fb-muted">
                <tr>
                    <th scope="col" class="px-4 py-3 text-start" :aria-sort="getAriaSort('reference')">
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 rounded-sm fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            @click="emit('sort', 'reference')"
                        >
                            <span>Reference</span>
                            <span aria-hidden="true" class="text-[10px]">
                                {{ props.sort === 'reference' ? (props.dir === 'asc' ? '▲' : '▼') : '↕' }}
                            </span>
                        </button>
                    </th>
                    <th scope="col" class="px-4 py-3 text-start" :aria-sort="getAriaSort('status')">
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 rounded-sm fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            @click="emit('sort', 'status')"
                        >
                            <span>Status</span>
                            <span aria-hidden="true" class="text-[10px]">
                                {{ props.sort === 'status' ? (props.dir === 'asc' ? '▲' : '▼') : '↕' }}
                            </span>
                        </button>
                    </th>
                    <th scope="col" class="px-4 py-3 text-start" :aria-sort="getAriaSort('submitted_at')">
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 rounded-sm fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            @click="emit('sort', 'submitted_at')"
                        >
                            <span>Submitted</span>
                            <span aria-hidden="true" class="text-[10px]">
                                {{ props.sort === 'submitted_at' ? (props.dir === 'asc' ? '▲' : '▼') : '↕' }}
                            </span>
                        </button>
                    </th>
                    <th scope="col" class="px-4 py-3 text-start">Submitter</th>
                    <th
                        v-for="col in props.columns"
                        :key="col.path"
                        scope="col"
                        class="px-4 py-3 text-start"
                        :aria-sort="col.sortable ? getAriaSort(col.path) : undefined"
                    >
                        <button
                            v-if="col.sortable"
                            type="button"
                            class="inline-flex items-center gap-1 rounded-sm fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            @click="emit('sort', col.path)"
                        >
                            <span>{{ col.label }}</span>
                            <span aria-hidden="true" class="text-[10px]">
                                {{ props.sort === col.path ? (props.dir === 'asc' ? '▲' : '▼') : '↕' }}
                            </span>
                        </button>
                        <span v-else>{{ col.label }}</span>
                    </th>
                    <th scope="col" class="px-4 py-3 text-end">
                        <span class="sr-only">Actions</span>
                    </th>
                </tr>
            </thead>
            <tbody class="divide-y divide-fb-border-subtle">
                <template v-if="props.loading">
                    <tr v-for="rowIndex in 5" :key="`skeleton-${rowIndex}`" aria-hidden="true">
                        <td :colspan="totalColumns" class="px-4 py-3">
                            <div class="h-4 w-full rounded bg-fb-surface-muted motion-safe:animate-pulse" />
                        </td>
                    </tr>
                </template>
                <template v-else-if="props.rows.length === 0">
                    <tr>
                        <td :colspan="totalColumns" class="px-4 py-10 text-center text-sm text-fb-muted">
                            <slot name="empty">
                                No submissions match the current filters.
                            </slot>
                        </td>
                    </tr>
                </template>
                <template v-else>
                    <tr
                        v-for="row in props.rows"
                        :key="row.id"
                        :data-form-submission="row.reference"
                        class="hover:bg-fb-surface-muted/50"
                    >
                        <th scope="row" class="px-4 py-3 text-start font-mono text-xs font-semibold tabular-nums">
                            <a
                                :href="resolveDetailUrl(row)"
                                class="inline-flex items-center text-fb-primary underline-offset-4 fb-touch-target hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            >
                                {{ row.reference }}
                            </a>
                        </th>
                        <td class="px-4 py-3">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <FormSubmissionStatusBadge
                                    :status="row.status"
                                    :label="row.statusLabel"
                                    :overdue="row.stage?.overdue === true"
                                />
                                <span
                                    v-if="row.stage?.overdue"
                                    aria-hidden="true"
                                    class="text-xs font-medium text-fb-danger"
                                >
                                    Overdue
                                </span>
                            </div>
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap text-xs text-fb-muted">
                            <time :datetime="row.submittedAt || undefined">
                                {{ formatDate(row.submittedAt) }}
                            </time>
                        </td>
                        <td class="px-4 py-3 text-xs text-fb-foreground">
                            {{ row.submitter?.label ?? '—' }}
                        </td>
                        <td
                            v-for="col in props.columns"
                            :key="`${row.id}-${col.path}`"
                            class="max-w-[16rem] truncate px-4 py-3 text-xs text-fb-foreground"
                        >
                            <slot
                                :name="`cell-${col.path}`"
                                :row="row"
                                :value="row.columns[col.path]"
                            >
                                {{ formatCellValue(row.columns[col.path]) }}
                            </slot>
                        </td>
                        <td class="px-4 py-3 text-end">
                            <slot name="row-actions" :row="row" />
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
    </div>
</template>

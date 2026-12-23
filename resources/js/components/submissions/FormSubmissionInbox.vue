<script setup lang="ts">
import { computed, shallowRef } from 'vue';
import { useSubmissionExport } from '../../composables/useSubmissionExport';
import { useSubmissionInbox } from '../../composables/useSubmissionInbox';
import type {
    ExportRequestOptions,
    InboxPageProps,
    SubmissionSummary,
} from '../../types/submissions';
import FormExportDialog from './FormExportDialog.vue';
import FormExportStatus from './FormExportStatus.vue';
import FormSubmissionFilters from './FormSubmissionFilters.vue';
import FormSubmissionTable from './FormSubmissionTable.vue';

const props = withDefaults(
    defineProps<{
        inbox: InboxPageProps;
        reloadUrl?: string;
        exportEndpoint?: string;
        detailUrlBuilder?: (submission: SubmissionSummary) => string;
        baseHeadingLevel?: number;
    }>(),
    {
        reloadUrl: undefined,
        exportEndpoint: undefined,
        detailUrlBuilder: undefined,
        baseHeadingLevel: 1,
    },
);

const headingTag = computed<string>(() => {
    const level = Number.isFinite(props.baseHeadingLevel)
        ? Math.round(props.baseHeadingLevel)
        : 1;
    return `h${Math.min(6, Math.max(1, level))}`;
});

const inboxState = useSubmissionInbox(() => props.inbox, {
    reloadUrl: props.reloadUrl,
});

const exportState = useSubmissionExport(() => props.inbox.form.key, {
    endpointBase: props.exportEndpoint,
});

const exportDialogOpen = shallowRef(false);

const activeStatus = computed<string | null>(() =>
    inboxState.filters.value.status.length === 1
        ? (inboxState.filters.value.status[0] ?? null)
        : null,
);

const meta = computed(() => props.inbox.submissions.meta);

function selectStatusTab(statusValue: string | null): void {
    inboxState.setStatuses(statusValue ? [statusValue] : []);
}

async function handleExport(options: ExportRequestOptions): Promise<void> {
    const result = await exportState.startExport({
        ...options,
        filters: {
            status: inboxState.filters.value.status,
            q: inboxState.filters.value.q || undefined,
            from: inboxState.filters.value.from || undefined,
            to: inboxState.filters.value.to || undefined,
            overdue: inboxState.filters.value.overdue || undefined,
            filter:
                Object.keys(inboxState.filters.value.filter).length > 0
                    ? inboxState.filters.value.filter
                    : undefined,
        },
    });
    if (result) {
        exportDialogOpen.value = false;
    }
}
</script>

<template>
    <div data-slot="inbox" class="space-y-5 text-fb-foreground">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <component :is="headingTag" class="text-xl font-semibold text-fb-foreground">
                    {{ props.inbox.form.label }}
                </component>
                <p
                    role="status"
                    aria-live="polite"
                    class="text-sm text-fb-muted"
                >
                    {{
                        inboxState.announcement.value ||
                        `${meta.total} ${meta.total === 1 ? 'submission' : 'submissions'}`
                    }}
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <slot name="toolbar" />
                <button
                    v-if="props.inbox.can.export"
                    type="button"
                    data-slot="inbox-export-button"
                    class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3.5 py-2 text-sm font-medium text-fb-foreground fb-touch-target hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    @click="exportDialogOpen = true"
                >
                    Export
                </button>
            </div>
        </div>

        <FormExportStatus
            :status="exportState.exportStatus.value"
            :announcement="exportState.announcement.value"
            :error="exportState.error.value"
            @dismiss="exportState.clear()"
        />

        <div
            v-if="inboxState.error.value"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-4 py-3 text-sm text-fb-danger"
        >
            {{ inboxState.error.value }}
        </div>

        <nav
            v-if="props.inbox.statuses.length > 0"
            aria-label="Filter by status"
            class="flex flex-wrap gap-2 border-b border-fb-border-subtle pb-3"
        >
            <button
                type="button"
                :aria-pressed="activeStatus === null && inboxState.filters.value.status.length === 0"
                class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-medium fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                :class="
                    activeStatus === null && inboxState.filters.value.status.length === 0
                        ? 'border-fb-primary bg-fb-primary text-fb-primary-foreground'
                        : 'border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted'
                "
                @click="selectStatusTab(null)"
            >
                <span>All</span>
            </button>
            <button
                v-for="statusOption in props.inbox.statuses"
                :key="statusOption.value"
                type="button"
                :aria-pressed="activeStatus === statusOption.value"
                class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-medium fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                :class="
                    activeStatus === statusOption.value
                        ? 'border-fb-primary bg-fb-primary text-fb-primary-foreground'
                        : 'border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted'
                "
                @click="selectStatusTab(statusOption.value)"
            >
                <span>{{ statusOption.label }}</span>
                <span class="tabular-nums opacity-80">({{ statusOption.count }})</span>
            </button>
        </nav>

        <FormSubmissionFilters
            :filters="inboxState.filters.value"
            :filter-schema="props.inbox.filterSchema"
            :disabled="inboxState.loading.value"
            @search="inboxState.setSearch($event)"
            @date-range="(from, to) => inboxState.setDateRange(from, to)"
            @overdue="inboxState.setOverdue($event)"
            @assigned="inboxState.setAssigned($event)"
            @reset="inboxState.resetFilters()"
        />

        <FormSubmissionTable
            :form-key="props.inbox.form.key"
            :columns="props.inbox.columns"
            :rows="props.inbox.submissions.data"
            :sort="inboxState.filters.value.sort"
            :dir="inboxState.filters.value.dir"
            :loading="inboxState.loading.value"
            :detail-url-builder="props.detailUrlBuilder"
            :caption="`${props.inbox.form.label} submissions`"
            @sort="inboxState.setSort($event)"
        >
            <template #empty>
                <slot name="empty">No submissions found.</slot>
            </template>
            <template #row-actions="slotProps">
                <slot name="row-actions" v-bind="slotProps" />
            </template>
        </FormSubmissionTable>

        <nav
            v-if="meta.last_page > 1"
            aria-label="Pagination"
            class="flex items-center justify-between gap-3 text-sm"
        >
            <p class="text-xs text-fb-muted tabular-nums">
                Page {{ meta.current_page }} of {{ meta.last_page }} ({{ meta.total }} total)
            </p>
            <div class="flex items-center gap-2">
                <button
                    type="button"
                    :disabled="meta.current_page <= 1 || inboxState.loading.value"
                    class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-xs font-medium fb-touch-target hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:opacity-50"
                    @click="inboxState.setPage(meta.current_page - 1)"
                >
                    Previous
                </button>
                <button
                    type="button"
                    :disabled="meta.current_page >= meta.last_page || inboxState.loading.value"
                    class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-xs font-medium fb-touch-target hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:opacity-50"
                    @click="inboxState.setPage(meta.current_page + 1)"
                >
                    Next
                </button>
            </div>
        </nav>

        <FormExportDialog
            v-model:open="exportDialogOpen"
            :columns="props.inbox.columns"
            :can-export-sensitive="props.inbox.can.exportSensitive"
            :submitting="exportState.submitting.value"
            @export="handleExport"
        />
    </div>
</template>

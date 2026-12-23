<script setup lang="ts">
import {
    FormSubmissionInbox,
    type InboxPageProps,
    type InboxStatusOption,
    type ProcessingStatus,
    type SubmissionSummary,
} from '@eidos/laravel-forms/admin';
import {
    FormBlankPrintButton,
    FormConflictResolver,
    FormFilterPresets,
    sanitizeSameOriginUrl,
    type ConflictChoice,
    type ConflictField,
    type ConflictPayload,
    type FilterPresetSummary,
    type FilterPresetVisibility,
} from '@eidos/laravel-forms';
import { Head } from '@inertiajs/vue3';
import { computed, ref, shallowRef } from 'vue';
import DemoLayout from '../../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

interface ServerWorkflowState {
    name: string;
    label: string;
    isInitial?: boolean;
    isTerminal?: boolean;
}

interface ServerWorkflowTransition {
    name: string;
    label: string;
    from: string[];
    to: string | null;
    by: string;
    requiresComment?: boolean;
    variant?: string;
}

interface ServerWorkflowMeta {
    name: string;
    initialState: string;
    states?: ServerWorkflowState[];
    transitions?: ServerWorkflowTransition[];
}

interface ServerSubmissionRow {
    id: string | number;
    reference: string;
    formKey?: string;
    status: string;
    processingStatus?: string | null;
    workflowStage?: string | null;
    submittedAt?: string | null;
    editCount?: number;
    lockVersion?: number;
}

interface ServerConflictDemo {
    base?: Record<string, unknown>;
    mine?: Record<string, unknown>;
    theirs?: Record<string, unknown>;
}

const props = defineProps<{
    inbox?: InboxPageProps | null;
    presets?: FilterPresetSummary[] | null;
    conflict?: ConflictPayload | null;
    reloadUrl?: string | null;
    exportEndpoint?: string | null;
    formKey?: string | null;
    adminEnabled?: boolean;
    adminInboxUrl?: string | null;
    blankPrintUrl?: string | null;
    seeded?: boolean;
    submissions?: ServerSubmissionRow[] | null;
    statuses?: ServerWorkflowState[] | null;
    workflow?: ServerWorkflowMeta | null;
    conflictDemo?: ServerConflictDemo | null;
}>();

const EMPTY_INBOX: InboxPageProps = {
    form: { key: 'demo-intake', label: 'Inbox & lifecycle' },
    columns: [
        { path: 'applicant_name', label: 'Applicant', sortable: true, component: 'text' },
        { path: 'department', label: 'Department', sortable: false, component: 'select' },
    ],
    statuses: [
        { value: 'submitted', label: 'Submitted', count: 0 },
        { value: 'in_review', label: 'In review', count: 0 },
        { value: 'approved', label: 'Approved', count: 0 },
    ],
    filters: {},
    submissions: {
        data: [],
        meta: {
            current_page: 1,
            last_page: 1,
            per_page: 10,
            total: 0,
        },
    },
    can: {
        export: false,
        exportSensitive: false,
        delete: false,
    },
};

const DEFAULT_SYSTEM_PRESETS: readonly FilterPresetSummary[] = [
    {
        ref: 'sys-overdue',
        name: 'Overdue reviews',
        source: 'system',
        visibility: 'shared',
        values: { overdue: true, status: ['in_review'] },
        stale: false,
        editable: false,
    },
];

const DEFAULT_OWN_PRESETS: readonly FilterPresetSummary[] = [
    {
        ref: 'own-week',
        name: 'My open queue',
        source: 'own',
        visibility: 'private',
        values: { assigned: 'me', status: ['submitted', 'in_review'] },
        stale: false,
        editable: true,
    },
];

const DEFAULT_CONFLICT: ConflictPayload = {
    theirs: {
        updatedAt: '2026-04-12T14:22:00Z',
        updatedBy: { id: 42, name: 'Casey Rivera' },
    },
    baseSource: 'revision',
    resolutionToken: 'demo-resolution-token',
    fields: [
        {
            path: 'budget_amount',
            label: 'Approved budget',
            status: 'conflict',
            base: '95000',
            mine: '115000',
            theirs: '120000',
            masked: false,
            editable: true,
            suggested: 'theirs',
        },
        {
            path: 'bank_account',
            label: 'Settlement account',
            status: 'conflict',
            base: '••••',
            mine: '••••',
            theirs: '••••',
            masked: true,
            editable: false,
            suggested: 'mine',
        },
        {
            path: 'department',
            label: 'Department',
            status: 'theirs_only',
            base: 'Operations',
            mine: 'Operations',
            theirs: 'Platform Engineering',
            masked: false,
            editable: false,
            suggested: 'theirs',
        },
    ],
};

function normalizeProcessingStatus(raw: string | null | undefined): ProcessingStatus {
    switch (raw) {
        case 'pending':
        case 'queued':
        case 'processing':
        case 'completed':
        case 'failed':
        case 'cancelled':
            return raw;
        default:
            return 'completed';
    }
}

function readConflictValue(
    record: Record<string, unknown> | undefined,
    key: string,
    fallback: unknown,
): unknown {
    if (record && Object.prototype.hasOwnProperty.call(record, key)) {
        return record[key];
    }
    return fallback;
}

const EMPTY_FILTERS: Record<string, unknown> = Object.freeze({});

function readInitialFallbackFilters(): Record<string, unknown> {
    if (typeof window === 'undefined' || !window.location?.search) {
        return EMPTY_FILTERS;
    }
    const params = new URLSearchParams(window.location.search);
    const filters: Record<string, unknown> = {};
    const statuses = [...params.getAll('status'), ...params.getAll('status[]')].filter(
        (entry) => entry.length > 0,
    );
    if (statuses.length > 0) {
        filters.status = statuses;
    }
    for (const key of ['q', 'from', 'to', 'sort', 'dir', 'page', 'overdue', 'assigned'] as const) {
        const val = params.get(key);
        if (val !== null && val.length > 0) {
            filters[key] = val;
        }
    }
    return Object.freeze(filters);
}

// Stable reference across props.inbox undefined -> null transitions so useSubmissionInbox
// does not reset active status tabs on partial reloads that omit `inbox`.
const stableFallbackFilters = readInitialFallbackFilters();

const serverInbox = computed<InboxPageProps | null>(() => props.inbox ?? null);

const hasControllerMetadata = computed<boolean>(() =>
    Boolean(
        props.formKey ||
            (props.statuses && props.statuses.length > 0) ||
            (props.submissions && props.submissions.length > 0) ||
            props.workflow,
    ),
);

const effectiveInbox = computed<InboxPageProps>(() => {
    const incoming = serverInbox.value;
    if (incoming) {
        if (incoming.filters && typeof incoming.filters === 'object' && !Array.isArray(incoming.filters)) {
            return incoming;
        }
        return {
            ...incoming,
            filters: EMPTY_FILTERS,
        };
    }
    if (!hasControllerMetadata.value) {
        return EMPTY_INBOX;
    }

    const states = props.statuses ?? props.workflow?.states ?? [];
    const statusLabelMap = new Map<string, string>();
    for (const state of states) {
        statusLabelMap.set(state.name, state.label);
    }

    const rawRows = props.submissions ?? [];
    const statusCounts = new Map<string, number>();
    const rows: SubmissionSummary[] = rawRows.map((row) => {
        statusCounts.set(row.status, (statusCounts.get(row.status) ?? 0) + 1);
        return {
            id: String(row.id),
            reference: row.reference,
            status: row.status,
            statusLabel: statusLabelMap.get(row.status) ?? row.status,
            processingStatus: normalizeProcessingStatus(row.processingStatus),
            submittedAt: row.submittedAt ?? '',
            submitter: null,
            stage: row.workflowStage
                ? {
                      name: row.workflowStage,
                      label: row.workflowStage,
                      dueAt: null,
                      overdue: false,
                  }
                : null,
            columns: {},
        };
    });

    const statusOptions: InboxStatusOption[] =
        states.length > 0
            ? states.map((state) => ({
                  value: state.name,
                  label: state.label,
                  count: statusCounts.get(state.name) ?? 0,
              }))
            : EMPTY_INBOX.statuses;

    return {
        form: {
            key: props.formKey ?? EMPTY_INBOX.form.key,
            label: EMPTY_INBOX.form.label,
        },
        columns: [],
        statuses: statusOptions,
        filters: stableFallbackFilters,
        submissions: {
            data: rows,
            meta: {
                current_page: 1,
                last_page: 1,
                per_page: Math.max(10, rows.length),
                total: rows.length,
            },
        },
        can: EMPTY_INBOX.can,
    };
});

const usingFallbackInbox = computed<boolean>(
    () => !serverInbox.value && !hasControllerMetadata.value,
);
const usingControllerMetadata = computed<boolean>(
    () => !serverInbox.value && hasControllerMetadata.value,
);
const safeAdminInboxUrl = computed<string | null>(() =>
    props.adminEnabled ? sanitizeSameOriginUrl(props.adminInboxUrl) : null,
);
const seededCount = computed<number>(() => props.submissions?.length ?? 0);

const ownPresets = ref<FilterPresetSummary[]>(
    props.presets ? props.presets.filter((p) => p.source === 'own') : [...DEFAULT_OWN_PRESETS],
);
const sharedPresets = ref<FilterPresetSummary[]>(
    props.presets ? props.presets.filter((p) => p.source === 'shared') : [],
);
const systemPresets = computed<readonly FilterPresetSummary[]>(() =>
    props.presets
        ? props.presets.filter((p) => p.source === 'system')
        : DEFAULT_SYSTEM_PRESETS,
);
const activePresetRef = shallowRef<string | null>(null);
const defaultPresetRef = shallowRef<string | null>(null);
const presetAnnouncement = shallowRef<string>('');
let presetSeq = 0;

const conflictOpen = shallowRef<boolean>(false);
const conflictSubmitAttempted = shallowRef<boolean>(false);
const conflictChoices = ref<Record<string, ConflictChoice>>({});
const conflictEdits = ref<Record<string, string>>({});
const conflictNotice = shallowRef<string>('Open the conflict resolver to inspect 3-way field merging.');

const effectiveConflict = computed<ConflictPayload>(() => {
    if (props.conflict) {
        return props.conflict;
    }
    if (!props.conflictDemo) {
        return DEFAULT_CONFLICT;
    }
    const { base, mine, theirs } = props.conflictDemo;
    return {
        ...DEFAULT_CONFLICT,
        fields: DEFAULT_CONFLICT.fields.map((field) => {
            if (field.masked) {
                return field;
            }
            return {
                ...field,
                base: readConflictValue(base, field.path, field.base),
                mine: readConflictValue(mine, field.path, field.mine),
                theirs: readConflictValue(theirs, field.path, field.theirs),
            };
        }),
    };
});
const conflictFields = computed<ConflictField[]>(() =>
    effectiveConflict.value.fields.filter((field) => field.status === 'conflict'),
);
const autoMergedFields = computed<ConflictField[]>(() =>
    effectiveConflict.value.fields.filter((field) => field.status !== 'conflict'),
);
const unresolvedConflicts = computed<ConflictField[]>(() =>
    conflictFields.value.filter((field) => !conflictChoices.value[field.path]),
);

function handleApplyPreset(presetRef: string): void {
    activePresetRef.value = presetRef;
    presetAnnouncement.value = `Applied filter preset "${presetRef}".`;
}

function handleSavePreset(name: string, visibility: FilterPresetVisibility): void {
    presetSeq += 1;
    const newRef = `own-custom-${presetSeq}`;
    ownPresets.value = [
        ...ownPresets.value,
        {
            ref: newRef,
            name,
            source: 'own',
            visibility,
            values: {},
            stale: false,
            editable: true,
        },
    ];
    activePresetRef.value = newRef;
    presetAnnouncement.value = `Saved preset "${name}" (${visibility}).`;
}

function handleRenamePreset(presetRef: string, name: string): void {
    ownPresets.value = ownPresets.value.map((item) =>
        item.ref === presetRef ? { ...item, name } : item,
    );
    presetAnnouncement.value = `Renamed preset to "${name}".`;
}

function handleDuplicatePreset(presetRef: string, name: string): void {
    const source = [...systemPresets.value, ...ownPresets.value, ...sharedPresets.value].find(
        (item) => item.ref === presetRef,
    );
    if (!source) {
        return;
    }
    presetSeq += 1;
    const newRef = `own-copy-${presetSeq}`;
    ownPresets.value = [
        ...ownPresets.value,
        { ...source, ref: newRef, name, source: 'own', editable: true },
    ];
    presetAnnouncement.value = `Duplicated preset as "${name}".`;
}

function handleRemovePreset(presetRef: string): void {
    ownPresets.value = ownPresets.value.filter((item) => item.ref !== presetRef);
    if (activePresetRef.value === presetRef) {
        activePresetRef.value = null;
    }
    if (defaultPresetRef.value === presetRef) {
        defaultPresetRef.value = null;
    }
    presetAnnouncement.value = 'Removed filter preset.';
}

function handleSetDefaultPreset(presetRef: string | null): void {
    defaultPresetRef.value = presetRef;
    presetAnnouncement.value = presetRef ? 'Updated default filter preset.' : 'Cleared default filter preset.';
}

function handleToggleVisibility(presetRef: string, visibility: FilterPresetVisibility): void {
    ownPresets.value = ownPresets.value.map((item) =>
        item.ref === presetRef ? { ...item, visibility } : item,
    );
    presetAnnouncement.value = `Changed preset visibility to ${visibility}.`;
}

function handleConflictChoose(path: string, choice: ConflictChoice): void {
    conflictChoices.value = {
        ...conflictChoices.value,
        [path]: choice,
    };
}

function handleConflictEdit(path: string, value: string): void {
    conflictEdits.value = {
        ...conflictEdits.value,
        [path]: value,
    };
}

function handleConflictApply(): void {
    conflictSubmitAttempted.value = true;
    if (unresolvedConflicts.value.length > 0) {
        return;
    }
    conflictOpen.value = false;
    conflictSubmitAttempted.value = false;
    conflictNotice.value = `Resolved ${conflictFields.value.length} conflicting field(s) using 3-way merge choices.`;
}

function handleConflictDiscard(): void {
    conflictOpen.value = false;
    conflictSubmitAttempted.value = false;
    conflictChoices.value = {};
    conflictEdits.value = {};
    conflictNotice.value = 'Discarded local edits and reloaded server snapshot.';
}
</script>

<template>
    <Head title="Inbox & lifecycle" />

    <div class="min-w-0 space-y-8">
        <div
            v-if="usingFallbackInbox"
            role="note"
            class="rounded-lg border border-fb-border-subtle bg-white px-4 py-3 text-xs text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-400"
        >
            No backend submissions inbox prop was supplied for this request, so an empty inbox shell
            is rendered cleanly alongside interactive filter-preset and conflict-resolution demos.
        </div>

        <div
            v-else-if="usingControllerMetadata"
            role="note"
            class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-fb-border-subtle bg-white px-4 py-3 text-xs text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-400"
        >
            <span class="min-w-0">
                Form <code class="break-all font-mono text-slate-900 dark:text-slate-100">{{ effectiveInbox.form.key }}</code>
                <template v-if="props.workflow">
                    · Workflow "{{ props.workflow.name }}"
                    ({{ props.workflow.states?.length ?? props.statuses?.length ?? 0 }} states,
                    {{ props.workflow.transitions?.length ?? 0 }} transitions)
                </template>
                ·
                {{
                    props.seeded || seededCount > 0
                        ? `${seededCount} seeded ${seededCount === 1 ? 'submission' : 'submissions'}`
                        : 'No seeded submissions yet'
                }}
            </span>
            <a
                v-if="safeAdminInboxUrl"
                :href="safeAdminInboxUrl"
                class="font-medium text-fb-primary underline underline-offset-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
            >
                Open admin inbox
            </a>
        </div>

        <div class="min-w-0 overflow-x-auto px-0.5 py-0.5">
            <FormSubmissionInbox
                :inbox="effectiveInbox"
                :reload-url="props.reloadUrl ?? undefined"
                :export-endpoint="props.exportEndpoint ?? undefined"
            >
                <template #toolbar>
                    <a
                        v-if="serverInbox && safeAdminInboxUrl"
                        :href="safeAdminInboxUrl"
                        class="fb-touch-target inline-flex items-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-xs font-medium text-fb-foreground hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    >
                        Open admin inbox
                    </a>
                    <FormBlankPrintButton
                        v-if="props.blankPrintUrl"
                        :url="props.blankPrintUrl"
                    />
                    <span class="rounded-full border border-fb-border-subtle bg-fb-surface-muted px-2.5 py-1 text-xs font-medium text-fb-muted">
                        Wave 4F showcase
                    </span>
                </template>
                <template #empty>
                    No submissions match the current filters. Submit a demo form or connect backend
                    submission storage to inspect live rows, timelines, and exports.
                </template>
            </FormSubmissionInbox>
        </div>

        <div class="grid min-w-0 grid-cols-1 gap-6 border-t border-slate-200 pt-8 lg:grid-cols-2 dark:border-slate-800">
            <section
                aria-labelledby="filter-presets-heading"
                class="min-w-0 space-y-4 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
            >
                <div class="space-y-1">
                    <h2
                        id="filter-presets-heading"
                        class="text-base font-semibold text-slate-900 dark:text-slate-100"
                    >
                        Saved filter presets
                    </h2>
                    <p class="text-xs text-slate-600 dark:text-slate-400">
                        Manage system, personal, and shared filter views using
                        <code class="font-mono">FormFilterPresets</code> (local demo state).
                    </p>
                </div>

                <FormFilterPresets
                    :system-presets="systemPresets"
                    :own-presets="ownPresets"
                    :shared-presets="sharedPresets"
                    :active-ref="activePresetRef"
                    :default-ref="defaultPresetRef"
                    :allow-shared="true"
                    :announcement="presetAnnouncement"
                    @apply="handleApplyPreset"
                    @save="handleSavePreset"
                    @rename="handleRenamePreset"
                    @duplicate="handleDuplicatePreset"
                    @remove="handleRemovePreset"
                    @set-default="handleSetDefaultPreset"
                    @toggle-visibility="handleToggleVisibility"
                />

                <p
                    v-if="presetAnnouncement"
                    class="text-xs text-slate-600 dark:text-slate-400"
                >
                    {{ presetAnnouncement }}
                </p>
            </section>

            <section
                aria-labelledby="conflict-resolution-heading"
                class="min-w-0 space-y-4 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
            >
                <div class="space-y-1">
                    <h2
                        id="conflict-resolution-heading"
                        class="text-base font-semibold text-slate-900 dark:text-slate-100"
                    >
                        Field-level conflict resolution
                    </h2>
                    <p class="text-xs text-slate-600 dark:text-slate-400">
                        Exercises 3-way merge choices (mine, theirs, edit), masked field safety, and
                        auto-merged field summaries via <code class="font-mono">FormConflictResolver</code>.
                    </p>
                </div>

                <button
                    type="button"
                    class="fb-touch-target inline-flex items-center rounded-[var(--radius-fb-input)] bg-fb-primary px-4 py-2 text-sm font-medium text-fb-primary-foreground hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2"
                    @click="conflictOpen = true"
                >
                    Open conflict resolver
                </button>

                <p
                    role="status"
                    aria-live="polite"
                    class="text-xs text-slate-600 dark:text-slate-400"
                >
                    {{ conflictNotice }}
                </p>
            </section>
        </div>

        <FormConflictResolver
            :open="conflictOpen"
            :conflict="effectiveConflict"
            :choices="conflictChoices"
            :edited-values="conflictEdits"
            :conflict-fields="conflictFields"
            :auto-merged-fields="autoMergedFields"
            :unresolved="unresolvedConflicts"
            :submit-attempted="conflictSubmitAttempted"
            @choose="handleConflictChoose"
            @edit="handleConflictEdit"
            @apply="handleConflictApply"
            @close="conflictOpen = false"
            @discard="handleConflictDiscard"
        />
    </div>
</template>

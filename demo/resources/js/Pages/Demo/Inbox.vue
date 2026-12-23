<script setup lang="ts">
import {
    FormSubmissionInbox,
    type InboxPageProps,
} from '@eidos/laravel-forms/admin';
import {
    FormConflictResolver,
    FormFilterPresets,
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

const props = defineProps<{
    inbox?: InboxPageProps | null;
    presets?: FilterPresetSummary[] | null;
    conflict?: ConflictPayload | null;
    reloadUrl?: string | null;
    exportEndpoint?: string | null;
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

const effectiveInbox = computed<InboxPageProps>(() => props.inbox ?? EMPTY_INBOX);
const usingFallbackInbox = computed<boolean>(() => !props.inbox);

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

const effectiveConflict = computed<ConflictPayload>(() => props.conflict ?? DEFAULT_CONFLICT);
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

    <div class="space-y-8">
        <div
            v-if="usingFallbackInbox"
            role="note"
            class="rounded-lg border border-fb-border-subtle bg-white px-4 py-3 text-xs text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-400"
        >
            No backend submissions inbox prop was supplied for this request, so an empty inbox shell
            is rendered cleanly alongside interactive filter-preset and conflict-resolution demos.
        </div>

        <FormSubmissionInbox
            :inbox="effectiveInbox"
            :reload-url="props.reloadUrl ?? undefined"
            :export-endpoint="props.exportEndpoint ?? undefined"
        >
            <template #toolbar>
                <span class="rounded-full border border-fb-border-subtle bg-fb-surface-muted px-2.5 py-1 text-xs font-medium text-fb-muted">
                    Wave 4F showcase
                </span>
            </template>
            <template #empty>
                No submissions match the current filters. Submit a demo form or connect backend
                submission storage to inspect live rows, timelines, and exports.
            </template>
        </FormSubmissionInbox>

        <div class="grid grid-cols-1 gap-6 border-t border-slate-200 pt-8 lg:grid-cols-2 dark:border-slate-800">
            <section
                aria-labelledby="filter-presets-heading"
                class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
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
                    role="status"
                    aria-live="polite"
                    class="text-xs text-slate-600 dark:text-slate-400"
                >
                    {{ presetAnnouncement }}
                </p>
            </section>

            <section
                aria-labelledby="conflict-resolution-heading"
                class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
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

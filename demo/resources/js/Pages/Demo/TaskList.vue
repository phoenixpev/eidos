<script setup lang="ts">
import {
    FormBlankPrintButton,
    FormDownstreamClearDialog,
    FormRenderer,
    FormTaskCheckAnswers,
    FormTaskList,
    useTaskList,
    type DownstreamImpact,
    type FormSchema,
    type ReviewSummaryGroup,
    type ReviewSummaryRow,
    type TaskListSchema,
} from '@eidos/laravel-forms';
import { Head } from '@inertiajs/vue3';
import { computed, nextTick, ref, shallowRef, useTemplateRef } from 'vue';
import DemoLayout from '../../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

const props = defineProps<{
    form?: FormSchema | null;
    taskListSchema?: TaskListSchema | null;
    initialValues?: Record<string, unknown> | null;
    blankPrintUrl?: string | null;
}>();

const DEFAULT_TASK_LIST_SCHEMA: TaskListSchema = {
    completion: 'explicit',
    hiddenTasks: 'not_applicable',
    checkAnswersPerTask: true,
    showProgressSummary: true,
    urlSync: false,
    groups: [
        {
            name: 'organisation',
            label: '1. Organisation details',
            tasks: ['org_profile', 'primary_contact'],
        },
        {
            name: 'compliance',
            label: '2. Compliance & risk review',
            tasks: ['data_handling', 'security_attestation'],
        },
        {
            name: 'optional',
            label: '3. Supporting materials',
            tasks: ['references'],
        },
    ],
    tasks: {
        org_profile: {
            label: 'Organisation profile',
            hint: 'Legal name, registration number, and operating region.',
            optional: false,
            dependsOn: [],
            pages: ['org_profile_step'],
            fieldPaths: ['org_name', 'org_region'],
        },
        primary_contact: {
            label: 'Primary contact',
            hint: 'Named sponsor accountable for this application.',
            optional: false,
            dependsOn: [],
            pages: ['primary_contact_step'],
            fieldPaths: ['contact_name', 'contact_email'],
        },
        data_handling: {
            label: 'Data handling summary',
            hint: 'Storage location and retention schedule.',
            optional: false,
            dependsOn: ['org_profile'],
            prerequisiteMessage: 'Complete Organisation profile first',
            pages: ['data_handling_step'],
            fieldPaths: ['data_region', 'retention_months'],
        },
        security_attestation: {
            label: 'Security attestation',
            hint: 'Confirm encryption in transit and incident contact.',
            optional: false,
            dependsOn: ['data_handling'],
            prerequisiteMessage: 'Complete Data handling summary first',
            pages: ['security_attestation_step'],
            fieldPaths: ['encryption_standard'],
        },
        references: {
            label: 'Client references',
            hint: 'Optional supporting references for faster review.',
            optional: true,
            dependsOn: [],
            pages: ['references_step'],
            fieldPaths: ['reference_note'],
        },
    },
    initialStates: {
        org_profile: {
            status: 'completed',
            markedComplete: true,
            validatedHash: null,
            completedAt: '2026-04-01T09:15:00Z',
        },
        primary_contact: {
            status: 'in_progress',
            markedComplete: false,
            validatedHash: null,
            completedAt: null,
        },
    },
};

const DEFAULT_VALUES: Record<string, unknown> = {
    org_name: 'Northwind Civic Labs Ltd',
    org_region: 'United Kingdom',
    contact_name: 'Jordan Ellis',
    contact_email: 'jordan.ellis@example.org',
    data_region: 'eu-west-1',
    retention_months: 24,
    encryption_standard: 'TLS 1.3 & AES-256-GCM',
    reference_note: '',
};

const DEMO_DOWNSTREAM_IMPACT: DownstreamImpact = {
    serverDependent: false,
    items: [
        {
            path: 'data_region',
            label: 'Primary hosting region',
            step: 'Compliance & risk review',
            reason: 'dependency_cleared',
        },
        {
            path: 'retention_months',
            label: 'Data retention period',
            step: 'Compliance & risk review',
            reason: 'hidden_cleared',
        },
        {
            path: 'security_contact',
            label: 'Regional security officer',
            step: 'Security attestation',
            reason: 'container_hidden_cleared',
        },
    ],
};

const FIELD_LABELS: Readonly<Record<string, string>> = {
    org_name: 'Organisation name',
    org_region: 'Operating region',
    contact_name: 'Contact full name',
    contact_email: 'Contact email',
    data_region: 'Data hosting region',
    retention_months: 'Retention period (months)',
    encryption_standard: 'Encryption standard',
    reference_note: 'Supporting reference note',
};

const effectiveTaskSchema = computed<TaskListSchema>(
    () => props.taskListSchema ?? props.form?.taskList ?? DEFAULT_TASK_LIST_SCHEMA,
);

const localValues = ref<Record<string, unknown>>({
    ...DEFAULT_VALUES,
    ...(props.form?.initialValues ?? {}),
    ...(props.initialValues ?? {}),
});

const hubSectionRef = useTemplateRef<HTMLElement>('hubSectionEl');
const taskHeadingRef = useTemplateRef<HTMLHeadingElement>('taskHeadingEl');
const inlineEditInputRef = useTemplateRef<HTMLInputElement>('inlineEditInputEl');

const statusMessage = shallowRef<string>('Select any available section to inspect Check your answers.');
const downstreamDialogOpen = shallowRef<boolean>(false);
const savingTask = shallowRef<boolean>(false);
const submissionBanner = shallowRef<string | null>(null);
const editingRow = shallowRef<ReviewSummaryRow | null>(null);
const editingValue = shallowRef<string>('');
let lastOpenedTaskName: string | null = null;
let lastEditedRowPath: string | null = null;

function escapeCssSelector(value: string): string {
    if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
        return CSS.escape(value);
    }
    return value.replace(/["\\]/g, '\\$&');
}

function formatList(items: string[]): string {
    if (items.length <= 1) {
        return items[0] ?? '';
    }
    if (items.length === 2) {
        return `${items[0]} and ${items[1]}`;
    }
    return `${items.slice(0, -1).join(', ')}, and ${items[items.length - 1]}`;
}

const hubSubtitle = computed<string>(() => {
    if (activeTaskItem.value) {
        return (
            activeTaskItem.value.hint ??
            'Review your answers below before returning to the task list.'
        );
    }
    const defs = effectiveTaskSchema.value.tasks;
    const byPrereq = new Map<string, string[]>();
    for (const [taskKey, taskDef] of Object.entries(defs)) {
        if (!taskDef.dependsOn || taskDef.dependsOn.length === 0) {
            continue;
        }
        const prereqLabels = taskDef.dependsOn
            .map((depKey) => defs[depKey]?.label ?? depKey)
            .filter((label) => label.length > 0);
        if (prereqLabels.length === 0) {
            continue;
        }
        const groupKey = formatList(prereqLabels);
        const list = byPrereq.get(groupKey) ?? [];
        list.push(taskDef.label || taskKey);
        byPrereq.set(groupKey, list);
    }
    if (byPrereq.size === 0) {
        return 'Select any section below to review and mark it complete.';
    }
    const clauses: string[] = [];
    for (const [prereqs, dependents] of byPrereq.entries()) {
        clauses.push(`complete ${prereqs} to unlock ${formatList(dependents)}`);
    }
    const sentence = clauses.join('; then ');
    return `${sentence.charAt(0).toUpperCase()}${sentence.slice(1)}.`;
});

const effectiveBlankPrintUrl = computed<string | null>(
    () => props.blankPrintUrl ?? props.form?.print?.blankUrl ?? '/demo/task-list?print=blank',
);

const usingFallbackData = computed<boolean>(
    () => !props.form?.taskList && !props.taskListSchema,
);

const taskList = useTaskList({
    schema: () => effectiveTaskSchema.value,
    values: () => localValues.value,
    urlSync: false,
    emitEvent: (event, ...args) => {
        if (event === 'task-status-change') {
            const payload = args[0] as { task: string; from: string; to: string };
            statusMessage.value = `Task "${payload.task}" changed from ${payload.from.replace(/_/g, ' ')} to ${payload.to.replace(/_/g, ' ')}.`;
        } else if (event === 'task-list-submit-blocked') {
            const payload = args[0] as { tasks: string[] };
            statusMessage.value = `Submission blocked: ${payload.tasks.length} required section(s) remain incomplete.`;
        }
    },
});

const activeTaskItem = computed(() => {
    const key = taskList.activeTask.value;
    if (!key) {
        return null;
    }
    return taskList.tasks.value[key] ?? null;
});

const activeReviewGroups = computed<ReviewSummaryGroup[]>(() => {
    const task = activeTaskItem.value;
    if (!task) {
        return [];
    }
    const rows: ReviewSummaryRow[] = task.fieldPaths.map((fieldPath) => {
        const raw = localValues.value[fieldPath];
        const empty = raw === null || raw === undefined || raw === '';
        return {
            path: fieldPath,
            label: FIELD_LABELS[fieldPath] ?? fieldPath.replace(/_/g, ' '),
            displayValue: empty ? '' : String(raw),
            empty,
            required: !task.optional,
            redacted: false,
            canChange: true,
            stepName: task.pages[0] ?? null,
            sectionName: task.label,
            href: `#edit-${encodeURIComponent(fieldPath)}`,
        };
    });
    return [
        {
            key: task.name,
            heading: task.label,
            rows,
        },
    ];
});

const incompleteResolvedTasks = computed(() =>
    taskList.incompleteRequired.value
        .map((key) => taskList.tasks.value[key])
        .filter((item): item is NonNullable<typeof item> => item !== undefined),
);

async function restoreChangeLinkFocus(path: string | null): Promise<void> {
    await nextTick();
    if (!path) {
        return;
    }
    const selector = `[data-form-change-link="${escapeCssSelector(path)}"]`;
    const target = hubSectionRef.value?.querySelector<HTMLElement>(selector);
    if (target) {
        target.focus();
        return;
    }
    taskHeadingRef.value?.focus();
}

async function restoreHubFocus(taskName: string | null): Promise<void> {
    await nextTick();
    if (taskName) {
        const selector = `[data-form-task="${escapeCssSelector(taskName)}"] a`;
        const link = hubSectionRef.value?.querySelector<HTMLElement>(selector);
        if (link) {
            link.focus();
            return;
        }
    }
    taskHeadingRef.value?.focus();
}

async function handleOpenTask(taskName: string): Promise<void> {
    submissionBanner.value = null;
    editingRow.value = null;
    lastEditedRowPath = null;
    const opened = taskList.openTask(taskName);
    if (!opened) {
        statusMessage.value = `Task "${taskName}" is locked until its prerequisites are completed.`;
        return;
    }
    lastOpenedTaskName = taskName;
    const label = taskList.tasks.value[taskName]?.label ?? taskName;
    statusMessage.value = `Opened "${label}" in Check your answers mode.`;
    await nextTick();
    taskHeadingRef.value?.focus();
}

async function handleChangeRow(row: ReviewSummaryRow): Promise<void> {
    lastEditedRowPath = row.path;
    editingRow.value = row;
    editingValue.value = row.displayValue;
    statusMessage.value = `Editing "${row.label}". Save or cancel below.`;
    await nextTick();
    const input = inlineEditInputRef.value ?? document.getElementById('task-inline-edit-input');
    input?.focus();
}

async function commitRowEdit(): Promise<void> {
    const row = editingRow.value;
    if (!row) {
        return;
    }
    const rowPath = row.path;
    localValues.value = {
        ...localValues.value,
        [rowPath]: editingValue.value,
    };
    statusMessage.value = `Updated "${row.label}" for review.`;
    editingRow.value = null;
    editingValue.value = '';
    lastEditedRowPath = null;
    await restoreChangeLinkFocus(rowPath);
}

async function cancelRowEdit(): Promise<void> {
    const rowPath = editingRow.value?.path ?? lastEditedRowPath;
    editingRow.value = null;
    editingValue.value = '';
    lastEditedRowPath = null;
    statusMessage.value = 'Cancelled field edit; kept existing answer.';
    await restoreChangeLinkFocus(rowPath);
}

async function handleSaveTask(completed: boolean): Promise<void> {
    const key = taskList.activeTask.value;
    if (!key) {
        return;
    }
    editingRow.value = null;
    lastEditedRowPath = null;
    savingTask.value = true;
    try {
        await taskList.markComplete(key, completed);
        const label = taskList.tasks.value[key]?.label ?? key;
        statusMessage.value = completed
            ? `Marked "${label}" as completed and returned to task list.`
            : `Saved "${label}" as in progress and returned to task list.`;
        taskList.returnToHub();
        await restoreHubFocus(key);
    } finally {
        savingTask.value = false;
    }
}

async function handleBackToHub(): Promise<void> {
    const prevTask = taskList.activeTask.value ?? lastOpenedTaskName;
    editingRow.value = null;
    lastEditedRowPath = null;
    taskList.returnToHub();
    await restoreHubFocus(prevTask);
}

function handleTaskListSubmit(): void {
    const result = taskList.attemptSubmit();
    if (result.allowed) {
        submissionBanner.value = 'All required sections are complete. Ready to submit.';
        statusMessage.value = submissionBanner.value;
    } else {
        submissionBanner.value = null;
    }
}

function handleDownstreamConfirm(): void {
    downstreamDialogOpen.value = false;
    statusMessage.value = 'Downstream clear confirmed: 3 dependent answers would be cleared.';
}

function handleDownstreamCancel(): void {
    downstreamDialogOpen.value = false;
    statusMessage.value = 'Kept existing answer; no downstream fields were cleared.';
}
</script>

<template>
    <Head title="Task list & review" />

    <div class="space-y-8">
        <header class="flex flex-wrap items-start justify-between gap-4">
            <div class="space-y-2">
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                    Task list &amp; review
                </h1>
                <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                    Demonstrates GOV.UK-style task-list orchestration with dependency locking,
                    explicit section check-your-answers confirmation, downstream clear warnings, and
                    a blank printable form link.
                </p>
            </div>

            <FormBlankPrintButton
                :url="effectiveBlankPrintUrl"
                label="Print blank copy"
            />
        </header>

        <div
            v-if="usingFallbackData"
            role="note"
            class="rounded-lg border border-fb-border-subtle bg-white px-4 py-3 text-xs text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-400"
        >
            Showing built-in interactive task-list state because no backend task-list schema prop
            was supplied for this request.
        </div>

        <section
            ref="hubSectionEl"
            aria-labelledby="task-list-hub-heading"
            class="space-y-4 rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800"
        >
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 pb-3 dark:border-slate-800">
                <div>
                    <h2
                        id="task-list-hub-heading"
                        ref="taskHeadingEl"
                        tabindex="-1"
                        class="text-base font-semibold text-slate-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:text-slate-100"
                    >
                        {{ activeTaskItem ? activeTaskItem.label : 'Application task list' }}
                    </h2>
                    <p class="text-xs text-slate-600 dark:text-slate-400">
                        {{ hubSubtitle }}
                    </p>
                </div>

                <button
                    type="button"
                    class="fb-touch-target inline-flex items-center rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-800 motion-safe:transition-colors hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 dark:hover:bg-slate-700"
                    @click="downstreamDialogOpen = true"
                >
                    Preview downstream clear warning
                </button>
            </div>

            <div
                v-if="submissionBanner"
                role="status"
                class="rounded-[var(--radius-fb-input)] border border-fb-success/40 bg-fb-success/10 px-4 py-3 text-sm font-medium text-fb-foreground"
            >
                {{ submissionBanner }}
            </div>

            <div
                v-if="activeTaskItem && editingRow"
                class="space-y-3 rounded-[var(--radius-fb-input)] border border-fb-border bg-white p-4 dark:bg-slate-900"
            >
                <form class="space-y-3" @submit.prevent="commitRowEdit">
                    <div class="space-y-1">
                        <label
                            for="task-inline-edit-input"
                            class="block text-sm font-medium text-slate-900 dark:text-slate-100"
                        >
                            Update {{ editingRow.label }}
                        </label>
                        <input
                            id="task-inline-edit-input"
                            ref="inlineEditInputEl"
                            v-model="editingValue"
                            type="text"
                            class="w-full rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100"
                        />
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button
                            type="submit"
                            class="fb-touch-target rounded-[var(--radius-fb-input)] bg-fb-primary px-3 py-1.5 text-xs font-medium text-fb-primary-foreground hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        >
                            Apply change
                        </button>
                        <button
                            type="button"
                            class="fb-touch-target rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 dark:hover:bg-slate-700"
                            @click="cancelRowEdit"
                        >
                            Cancel
                        </button>
                    </div>
                </form>
            </div>

            <FormTaskCheckAnswers
                v-if="activeTaskItem"
                :task-label="activeTaskItem.label"
                :groups="activeReviewGroups"
                :explicit-completion="effectiveTaskSchema.completion === 'explicit'"
                :initial-completed="activeTaskItem.markedComplete ? true : null"
                :submitting="savingTask"
                @change="handleChangeRow"
                @save="handleSaveTask"
                @back="handleBackToHub"
            />

            <FormTaskList
                v-else
                :groups="taskList.groups.value"
                :progress-summary="taskList.progressSummary.value"
                :incomplete-tasks="incompleteResolvedTasks"
                :submit-attempted="taskList.submitAttempted.value"
                :drafts-enabled="true"
                :show-progress-summary="true"
                :url-sync="false"
                :announcement="taskList.announcement.value"
                :base-heading-level="3"
                submit-label="Submit application"
                @open="handleOpenTask"
                @submit="handleTaskListSubmit"
            />

            <p
                role="status"
                aria-live="polite"
                class="border-t border-slate-100 pt-3 text-xs text-slate-600 dark:border-slate-800 dark:text-slate-400"
            >
                {{ statusMessage }}
            </p>
        </section>

        <section
            v-if="props.form"
            aria-labelledby="backend-task-form-heading"
            class="space-y-4 rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800"
        >
            <div class="space-y-1">
                <h2
                    id="backend-task-form-heading"
                    class="text-base font-semibold text-slate-900 dark:text-slate-100"
                >
                    Server-provided form schema
                </h2>
                <p class="text-xs text-slate-600 dark:text-slate-400">
                    Rendered via FormRenderer using the active backend form definition.
                </p>
            </div>

            <FormRenderer :schema="props.form" :base-heading-level="3" />
        </section>

        <FormDownstreamClearDialog
            :open="downstreamDialogOpen"
            :impact="DEMO_DOWNSTREAM_IMPACT"
            title="Change operating region?"
            @confirm="handleDownstreamConfirm"
            @cancel="handleDownstreamCancel"
        />
    </div>
</template>

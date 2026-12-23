import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    ref,
    shallowRef,
    toValue,
    watch,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { evaluateCondition, isEmptyValue } from '../engine/evaluateCondition';
import { cloneValue, deepEqual, getByPath } from '../engine/path';
import { buildQueryParamUrl } from '../engine/urlSafety';
import type { ConditionAst } from '../types/schema';
import type {
    ResolvedTaskGroup,
    ResolvedTaskItem,
    TaskDefinitionSchema,
    TaskListSchema,
    TaskState,
    TaskStatus,
    UxEmitEvent,
} from '../types/ux';

export interface UseTaskListOptions {
    schema: MaybeRefOrGetter<TaskListSchema | null | undefined>;
    values: MaybeRefOrGetter<Record<string, unknown>>;
    initialValues?: MaybeRefOrGetter<Record<string, unknown>>;
    requiredPaths?: MaybeRefOrGetter<readonly string[]>;
    errors?: MaybeRefOrGetter<Record<string, string[]>>;
    variables?: MaybeRefOrGetter<Record<string, unknown>>;
    validateTask?: (taskName: string, fieldPaths: string[]) => Promise<boolean>;
    persistStates?: (states: Record<string, TaskState>) => void;
    emitEvent?: UxEmitEvent;
    urlSync?: MaybeRefOrGetter<boolean>;
    evaluateAst?: (
        ast: ConditionAst,
        values: Record<string, unknown>,
        variables: Record<string, unknown>,
    ) => boolean;
}

export interface TaskListAttemptResult {
    allowed: boolean;
    incompleteTasks: string[];
}

export interface UseTaskListReturn {
    enabled: ComputedRef<boolean>;
    tasks: ComputedRef<Record<string, ResolvedTaskItem>>;
    groups: ComputedRef<ResolvedTaskGroup[]>;
    activeTask: Readonly<Ref<string | null>>;
    activePage: Readonly<Ref<string | null>>;
    progress: ComputedRef<{ completed: number; total: number }>;
    progressSummary: ComputedRef<string>;
    canSubmit: ComputedRef<boolean>;
    incompleteRequired: ComputedRef<string[]>;
    submitAttempted: Readonly<Ref<boolean>>;
    announcement: Readonly<Ref<string>>;
    taskStates: ComputedRef<Record<string, TaskState>>;
    statusOf: (name: string) => TaskStatus;
    openTask: (name: string, page?: string | null) => boolean;
    setActivePage: (page: string | null) => void;
    returnToHub: () => void;
    markComplete: (name: string, completed?: boolean) => Promise<boolean>;
    attemptSubmit: () => TaskListAttemptResult;
    exportTaskStates: () => Record<string, TaskState>;
}

const VALID_STATUSES = new Set<TaskStatus>([
    'not_started',
    'in_progress',
    'completed',
    'cannot_start_yet',
    'not_applicable',
]);

function stableStringify(value: unknown): string {
    if (value === null || value === undefined) {
        return 'null';
    }
    if (typeof value === 'boolean' || typeof value === 'number' || typeof value === 'string') {
        return JSON.stringify(value);
    }
    if (Array.isArray(value)) {
        return `[${value.map((item) => stableStringify(item)).join(',')}]`;
    }
    if (typeof value === 'object') {
        const record = value as Record<string, unknown>;
        const keys = Object.keys(record).sort();
        return `{${keys.map((key) => `${JSON.stringify(key)}:${stableStringify(record[key])}`).join(',')}}`;
    }
    return 'null';
}

/**
 * Computes a deterministic FNV-1a hex digest for a task's visible field values
 * so completed tasks automatically invalidate when any contained answer changes.
 */
export function hashTaskValues(
    values: Record<string, unknown>,
    fieldPaths: readonly string[],
): string {
    const sorted = [...fieldPaths].sort();
    const parts: string[] = [];
    for (const path of sorted) {
        parts.push(`${JSON.stringify(path)}:${stableStringify(getByPath(values, path, null))}`);
    }
    const payload = parts.join('|');
    let hash = 0x811c9dc5;
    for (let i = 0; i < payload.length; i += 1) {
        hash ^= payload.charCodeAt(i);
        hash = Math.imul(hash, 0x01000193);
    }
    return (hash >>> 0).toString(16).padStart(8, '0');
}

function normalizeInitialState(raw: TaskState | undefined): TaskState {
    if (!raw || typeof raw !== 'object') {
        return {
            status: 'not_started',
            markedComplete: false,
            validatedHash: null,
            completedAt: null,
        };
    }
    const status: TaskStatus = VALID_STATUSES.has(raw.status) ? raw.status : 'not_started';
    return {
        status,
        markedComplete: raw.markedComplete === true,
        validatedHash: typeof raw.validatedHash === 'string' ? raw.validatedHash : null,
        completedAt: typeof raw.completedAt === 'string' ? raw.completedAt : null,
    };
}

function buildPrerequisiteMessage(
    task: TaskDefinitionSchema,
    unmetLabels: readonly string[],
): string {
    if (typeof task.prerequisiteMessage === 'string' && task.prerequisiteMessage.trim().length > 0) {
        return task.prerequisiteMessage.trim();
    }
    if (unmetLabels.length > 0) {
        return `Complete ${unmetLabels.join(', ')} before starting this section.`;
    }
    return 'Complete the required earlier questions before starting this section.';
}

function readTaskQueryParams(): { task: string | null; page: string | null } {
    if (typeof window === 'undefined') {
        return { task: null, page: null };
    }
    const params = new URLSearchParams(window.location.search);
    const task = params.get('task');
    const page = params.get('page');
    return {
        task: task && task.trim().length > 0 ? task.trim() : null,
        page: page && page.trim().length > 0 ? page.trim() : null,
    };
}

function syncTaskUrl(task: string | null, page: string | null, replace = false): void {
    if (typeof window === 'undefined' || !window.history) {
        return;
    }
    let nextUrl = buildQueryParamUrl(window.location.href, 'task', task);
    if (nextUrl === null) {
        return;
    }
    nextUrl = buildQueryParamUrl(nextUrl, 'page', task ? page : null);
    if (nextUrl === null) {
        return;
    }
    const state = {
        ...(typeof window.history.state === 'object' && window.history.state !== null
            ? (window.history.state as Record<string, unknown>)
            : {}),
        fbTask: task,
        fbTaskPage: task ? page : null,
    };
    if (replace) {
        window.history.replaceState(state, '', nextUrl);
    } else {
        window.history.pushState(state, '', nextUrl);
    }
}

export function useTaskList(options: UseTaskListOptions): UseTaskListReturn {
    const taskSchema = computed<TaskListSchema | null>(() => toValue(options.schema) ?? null);
    const enabled = computed<boolean>(() => taskSchema.value !== null);

    const storedStates = ref<Record<string, TaskState>>({});
    const declinedTasks = ref<Record<string, boolean>>({});
    const failedValidationHashes = ref<Record<string, string>>({});
    const activeTask = shallowRef<string | null>(null);
    const activePage = shallowRef<string | null>(null);
    const submitAttempted = shallowRef<boolean>(false);
    const announcement = shallowRef<string>('');
    const previousStatuses = new Map<string, TaskStatus>();

    const shouldSyncUrl = computed<boolean>(() => {
        const override = toValue(options.urlSync);
        if (typeof override === 'boolean') {
            return override;
        }
        return taskSchema.value?.urlSync !== false;
    });

    function evalCondition(ast: ConditionAst | undefined): boolean {
        if (!ast) {
            return true;
        }
        const values = toValue(options.values);
        const variables = toValue(options.variables) ?? {};
        if (options.evaluateAst) {
            return options.evaluateAst(ast, values, variables);
        }
        return evaluateCondition(ast, values, null, true, variables);
    }

    function seedStates(schema: TaskListSchema | null): void {
        if (!schema) {
            storedStates.value = {};
            previousStatuses.clear();
            return;
        }
        const next: Record<string, TaskState> = {};
        for (const taskName of Object.keys(schema.tasks)) {
            next[taskName] = normalizeInitialState(schema.initialStates[taskName]);
        }
        storedStates.value = next;
    }

    watch(
        taskSchema,
        (next) => {
            seedStates(next);
            if (next && shouldSyncUrl.value) {
                const { task, page } = readTaskQueryParams();
                if (task && Object.prototype.hasOwnProperty.call(next.tasks, task)) {
                    activeTask.value = task;
                    activePage.value = page;
                }
            }
        },
        { immediate: true },
    );

    const resolvedTasks = computed<Record<string, ResolvedTaskItem>>(() => {
        const schema = taskSchema.value;
        if (!schema) {
            return {};
        }

        const values = toValue(options.values);
        const initialValues = toValue(options.initialValues) ?? {};
        const requiredSet = new Set(toValue(options.requiredPaths) ?? []);
        const errorMap = toValue(options.errors) ?? {};
        const cache = new Map<string, ResolvedTaskItem>();
        const visiting = new Set<string>();

        const resolveOne = (name: string): ResolvedTaskItem | null => {
            const def = schema.tasks[name];
            if (!def) {
                return null;
            }
            const cached = cache.get(name);
            if (cached) {
                return cached;
            }

            const persisted = normalizeInitialState(storedStates.value[name]);
            const currentHash = hashTaskValues(values, def.fieldPaths);
            const isVisible = evalCondition(def.visibleWhen);

            if (!isVisible) {
                const hiddenItem: ResolvedTaskItem = {
                    name,
                    label: def.label,
                    hint: def.hint ?? null,
                    optional: def.optional,
                    dependsOn: [...def.dependsOn],
                    unmetDependencies: [],
                    prerequisiteMessage: '',
                    pages: [...def.pages],
                    fieldPaths: [...def.fieldPaths],
                    status: 'not_applicable',
                    markedComplete: persisted.markedComplete,
                    validatedHash: persisted.validatedHash,
                    completedAt: persisted.completedAt,
                };
                cache.set(name, hiddenItem);
                return hiddenItem;
            }

            // Detect circular dependencies defensively at runtime.
            const unmetDependencies: string[] = [];
            const unmetLabels: string[] = [];
            if (!visiting.has(name)) {
                visiting.add(name);
                for (const depName of def.dependsOn) {
                    const dep = resolveOne(depName);
                    if (dep && dep.status !== 'completed' && dep.status !== 'not_applicable') {
                        unmetDependencies.push(depName);
                        unmetLabels.push(dep.label);
                    }
                }
                visiting.delete(name);
            }

            const available = evalCondition(def.availability);
            const hasFieldErrors = def.fieldPaths.some((path) => {
                const errs = errorMap[path];
                return Array.isArray(errs) && errs.length > 0;
            });
            const hasDiffFromInitial = def.fieldPaths.some((path) => {
                const current = getByPath(values, path, null);
                const initial = getByPath(initialValues, path, null);
                return !deepEqual(current, initial);
            });
            const requiredFilled = def.fieldPaths.every((path) => {
                if (!requiredSet.has(path)) {
                    return true;
                }
                return !isEmptyValue(getByPath(values, path, null));
            });

            let status: TaskStatus;
            if (unmetDependencies.length > 0 || !available) {
                status = 'cannot_start_yet';
            } else if (schema.completion === 'explicit') {
                const hashMatches =
                    persisted.validatedHash !== null && persisted.validatedHash === currentHash;
                if (persisted.markedComplete && hashMatches && !hasFieldErrors) {
                    status = 'completed';
                } else if (
                    hasDiffFromInitial ||
                    declinedTasks.value[name] === true ||
                    persisted.markedComplete ||
                    hasFieldErrors
                ) {
                    status = 'in_progress';
                } else {
                    status = 'not_started';
                }
            } else {
                const failedHash = failedValidationHashes.value[name];
                const lastValidationPassed = failedHash !== currentHash && !hasFieldErrors;
                if (requiredFilled && lastValidationPassed && def.fieldPaths.length > 0 && hasDiffFromInitial) {
                    status = 'completed';
                } else if (
                    requiredFilled &&
                    lastValidationPassed &&
                    persisted.markedComplete &&
                    persisted.validatedHash === currentHash
                ) {
                    status = 'completed';
                } else if (hasDiffFromInitial || declinedTasks.value[name] === true || hasFieldErrors) {
                    status = 'in_progress';
                } else {
                    status = 'not_started';
                }
            }

            const item: ResolvedTaskItem = {
                name,
                label: def.label,
                hint: def.hint ?? null,
                optional: def.optional,
                dependsOn: [...def.dependsOn],
                unmetDependencies,
                prerequisiteMessage:
                    status === 'cannot_start_yet'
                        ? buildPrerequisiteMessage(def, unmetLabels)
                        : '',
                pages: [...def.pages],
                fieldPaths: [...def.fieldPaths],
                status,
                markedComplete: persisted.markedComplete,
                validatedHash: persisted.validatedHash,
                completedAt: persisted.completedAt,
            };
            cache.set(name, item);
            return item;
        };

        const out: Record<string, ResolvedTaskItem> = {};
        for (const name of Object.keys(schema.tasks)) {
            const item = resolveOne(name);
            if (item) {
                out[name] = item;
            }
        }
        return out;
    });

    const groups = computed<ResolvedTaskGroup[]>(() => {
        const schema = taskSchema.value;
        if (!schema) {
            return [];
        }
        const map = resolvedTasks.value;
        return schema.groups
            .map((group) => ({
                name: group.name,
                label: group.label,
                tasks: group.tasks
                    .map((taskName) => map[taskName])
                    .filter((item): item is ResolvedTaskItem => {
                        if (!item) {
                            return false;
                        }
                        if (item.status === 'not_applicable' && schema.hiddenTasks === 'omit') {
                            return false;
                        }
                        return true;
                    }),
            }))
            .filter((group) => group.tasks.length > 0);
    });

    const progress = computed<{ completed: number; total: number }>(() => {
        const applicable = Object.values(resolvedTasks.value).filter(
            (task) => task.status !== 'not_applicable',
        );
        const completed = applicable.filter((task) => task.status === 'completed').length;
        return { completed, total: applicable.length };
    });

    const progressSummary = computed<string>(() => {
        const { completed, total } = progress.value;
        return `You have completed ${completed} of ${total} ${total === 1 ? 'section' : 'sections'}`;
    });

    const incompleteRequired = computed<string[]>(() =>
        Object.values(resolvedTasks.value)
            .filter(
                (task) =>
                    !task.optional &&
                    task.status !== 'completed' &&
                    task.status !== 'not_applicable',
            )
            .map((task) => task.name),
    );

    const canSubmit = computed<boolean>(() => incompleteRequired.value.length === 0);

    const taskStates = computed<Record<string, TaskState>>(() => {
        const out: Record<string, TaskState> = {};
        for (const [name, task] of Object.entries(resolvedTasks.value)) {
            out[name] = {
                status: task.status,
                markedComplete: task.markedComplete,
                validatedHash: task.validatedHash,
                completedAt: task.completedAt,
            };
        }
        return out;
    });

    watch(
        resolvedTasks,
        (next) => {
            for (const [name, task] of Object.entries(next)) {
                const prev = previousStatuses.get(name);
                if (prev !== undefined && prev !== task.status) {
                    options.emitEvent?.('task-status-change', {
                        task: name,
                        from: prev,
                        to: task.status,
                    });
                }
                previousStatuses.set(name, task.status);
            }
        },
        { immediate: true },
    );

    const onPopState = (): void => {
        if (!shouldSyncUrl.value) {
            return;
        }
        const schema = taskSchema.value;
        const { task, page } = readTaskQueryParams();
        if (task && schema && Object.prototype.hasOwnProperty.call(schema.tasks, task)) {
            const resolved = resolvedTasks.value[task];
            if (resolved && resolved.status !== 'cannot_start_yet' && resolved.status !== 'not_applicable') {
                activeTask.value = task;
                activePage.value = page;
                return;
            }
        }
        activeTask.value = null;
        activePage.value = null;
        announcement.value = progressSummary.value;
    };

    if (getCurrentScope() && typeof window !== 'undefined') {
        window.addEventListener('popstate', onPopState);
        onScopeDispose(() => {
            window.removeEventListener('popstate', onPopState);
        });
    }

    function statusOf(name: string): TaskStatus {
        return resolvedTasks.value[name]?.status ?? 'not_started';
    }

    function openTask(name: string, page: string | null = null): boolean {
        const task = resolvedTasks.value[name];
        if (!task || task.status === 'cannot_start_yet' || task.status === 'not_applicable') {
            return false;
        }
        const targetPage = page ?? (task.pages.length > 0 ? (task.pages[0] ?? null) : null);
        activeTask.value = name;
        activePage.value = targetPage;
        if (shouldSyncUrl.value) {
            syncTaskUrl(name, targetPage);
        }
        options.emitEvent?.('task-open', { task: name });
        return true;
    }

    function setActivePage(page: string | null): void {
        activePage.value = page;
        if (shouldSyncUrl.value && activeTask.value) {
            syncTaskUrl(activeTask.value, page, true);
        }
    }

    function returnToHub(): void {
        activeTask.value = null;
        activePage.value = null;
        if (shouldSyncUrl.value) {
            syncTaskUrl(null, null);
        }
        announcement.value = progressSummary.value;
    }

    async function markComplete(name: string, completed = true): Promise<boolean> {
        const task = resolvedTasks.value[name];
        if (!task || task.status === 'cannot_start_yet' || task.status === 'not_applicable') {
            return false;
        }

        const values = toValue(options.values);
        const currentHash = hashTaskValues(values, task.fieldPaths);

        if (!completed) {
            declinedTasks.value = {
                ...declinedTasks.value,
                [name]: true,
            };
            storedStates.value = {
                ...storedStates.value,
                [name]: {
                    status: 'in_progress',
                    markedComplete: false,
                    validatedHash: null,
                    completedAt: null,
                },
            };
            options.persistStates?.(exportTaskStates());
            return true;
        }

        if (options.validateTask) {
            const ok = await options.validateTask(name, task.fieldPaths);
            if (!ok) {
                failedValidationHashes.value = {
                    ...failedValidationHashes.value,
                    [name]: currentHash,
                };
                storedStates.value = {
                    ...storedStates.value,
                    [name]: {
                        status: 'in_progress',
                        markedComplete: false,
                        validatedHash: null,
                        completedAt: null,
                    },
                };
                return false;
            }
        }

        const nextFailed = { ...failedValidationHashes.value };
        delete nextFailed[name];
        failedValidationHashes.value = nextFailed;

        const nextDeclined = { ...declinedTasks.value };
        delete nextDeclined[name];
        declinedTasks.value = nextDeclined;

        storedStates.value = {
            ...storedStates.value,
            [name]: {
                status: 'completed',
                markedComplete: true,
                validatedHash: currentHash,
                completedAt: new Date().toISOString(),
            },
        };
        options.persistStates?.(exportTaskStates());
        return true;
    }

    function attemptSubmit(): TaskListAttemptResult {
        submitAttempted.value = true;
        const missing = [...incompleteRequired.value];
        if (missing.length > 0) {
            options.emitEvent?.('task-list-submit-blocked', { tasks: missing });
            return { allowed: false, incompleteTasks: missing };
        }
        return { allowed: true, incompleteTasks: [] };
    }

    function exportTaskStates(): Record<string, TaskState> {
        return cloneValue(taskStates.value);
    }

    return {
        enabled,
        tasks: resolvedTasks,
        groups,
        activeTask: readonly(activeTask),
        activePage: readonly(activePage),
        progress,
        progressSummary,
        canSubmit,
        incompleteRequired,
        submitAttempted: readonly(submitAttempted),
        announcement: readonly(announcement),
        taskStates,
        statusOf,
        openTask,
        setActivePage,
        returnToHub,
        markComplete,
        attemptSubmit,
        exportTaskStates,
    };
}

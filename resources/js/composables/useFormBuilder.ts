import { router, useForm, usePage } from '@inertiajs/vue3';
import {
    computed,
    getCurrentScope,
    onScopeDispose,
    reactive,
    readonly,
    ref,
    shallowRef,
    toValue,
    watch,
    type DeepReadonly,
    type MaybeRefOrGetter,
} from 'vue';
import { REPEATER_COMPONENTS } from '../registry/constants';
import {
    MAX_CASCADE_PASSES,
    applyClearHiddenToSnapshot,
    collectHiddenFieldsToClear,
} from '../engine/clearHidden';
import { formFetch, FormHttpError } from '../engine/http';
import {
    cloneValue,
    collectFieldNodes,
    deepEqual,
    getByPath,
    isDescendantPath,
    isPlainObject,
    setByPathMutable,
} from '../engine/path';
import type {
    ActionSchema,
    ContainerEffectiveState,
    ContainerSchema,
    DraftRecord,
    DraftSummary,
    FieldEffectiveState,
    FieldSchema,
    FormBuilderEventEmitter,
    FormBuilderEvents,
    FormBuilderRuntime,
    FormFlashPayload,
    FormSchema,
    FormState,
    PendingAutosaveRestore,
    PostSubmitBehavior,
    RepeaterRowScope,
    SchemaNode,
    StepRuntimeState,
    StepStatus,
} from '../types';
import {
    clearSubmitActionReloaded,
    markSubmitActionReloaded,
} from './internal/formModalSync';
import { stripExcludedPaths } from './internal/stripExcludedPaths';
import { useAutosave } from './useAutosave';
import { useConditions } from './useConditions';
import { useDirtyGuard } from './useDirtyGuard';

export interface UseFormBuilderOptions {
    onEvent?: <K extends keyof FormBuilderEvents>(
        event: K,
        ...args: FormBuilderEvents[K]
    ) => void;
    onCloseModal?: () => void;
    referenceUpdatedAt?: MaybeRefOrGetter<string | null>;
}

type RawFormErrors = Record<string, string | string[] | undefined>;

interface InertiaMethodPair {
    method: 'get' | 'post' | 'put' | 'patch' | 'delete';
}

interface PrecognitionValidateOptions {
    only?: string[];
    headers?: Record<string, string>;
    onPrecognitionSuccess?: () => void;
    onValidationError?: (response: { status?: number; data?: { errors?: RawFormErrors } }) => void;
    onForbidden?: (response: { status?: number }) => void;
    onUnauthorized?: (response: { status?: number }) => void;
    onFinish?: () => void;
}

type InertiaScalar = Blob | File | Date | string | number | boolean | null | undefined;
// Keep InertiaFormData non-recursive so Inertia's FormDataType<T> never hits TS2589.
type InertiaFormData = Record<string, InertiaScalar>;

interface InertiaSubmitCallbacks {
    errorBag?: string;
    preserveScroll?: boolean;
    preserveState?: boolean;
    headers?: Record<string, string>;
    onBefore?: (visit?: unknown) => boolean | void;
    onStart?: () => void;
    onCancel?: () => void;
    onFinish?: () => void;
    onSuccess?: (page: unknown) => void;
    onError?: (errors: Record<string, unknown>) => void;
}

function normalizeHttpMethod(method: string): InertiaMethodPair['method'] {
    const lower = method.toLowerCase();
    if (
        lower === 'get' ||
        lower === 'post' ||
        lower === 'put' ||
        lower === 'patch' ||
        lower === 'delete'
    ) {
        return lower;
    }
    return 'post';
}

function normalizeErrorValue(value: unknown): string[] {
    if (Array.isArray(value)) {
        return value.filter((item): item is string => typeof item === 'string');
    }
    if (typeof value === 'string' && value.length > 0) {
        return [value];
    }
    return [];
}

function normalizeErrorsMap(raw: Record<string, unknown>): Record<string, string[]> {
    const out: Record<string, string[]> = {};
    for (const [key, val] of Object.entries(raw)) {
        const list = normalizeErrorValue(val);
        if (list.length > 0) {
            out[key] = list;
        }
    }
    return out;
}

function readFlashPayload(pageInput: unknown, formId: string): FormFlashPayload | null {
    const extractFromPage = (candidate: unknown): FormFlashPayload | null => {
        if (!isPlainObject(candidate)) {
            return null;
        }
        const props = isPlainObject(candidate.props) ? candidate.props : null;
        const propsFlash = props && isPlainObject(props.flash) ? props.flash : null;
        const topFlash = isPlainObject(candidate.flash) ? candidate.flash : null;
        const raw = (propsFlash?.formBuilder ?? topFlash?.formBuilder) as unknown;

        if (!isPlainObject(raw) || raw.formId !== formId) {
            return null;
        }

        return {
            formId: raw.formId,
            postSubmit:
                typeof raw.postSubmit === 'string'
                    ? (raw.postSubmit as PostSubmitBehavior)
                    : undefined,
            initialValues: isPlainObject(raw.initialValues) ? raw.initialValues : undefined,
            contextToken: typeof raw.contextToken === 'string' ? raw.contextToken : undefined,
            message: typeof raw.message === 'string' ? raw.message : undefined,
            reloadOnly: Array.isArray(raw.reloadOnly)
                ? raw.reloadOnly.filter((item): item is string => typeof item === 'string')
                : undefined,
        };
    };

    const fromArg = extractFromPage(pageInput);
    if (fromArg) {
        return fromArg;
    }

    try {
        return extractFromPage(usePage());
    } catch {
        return null;
    }
}

function collectStepContainers(nodes: SchemaNode[]): ContainerSchema[] {
    const steps: ContainerSchema[] = [];

    const walk = (list: SchemaNode[]): void => {
        for (const node of list) {
            if (node.nodeType === 'container') {
                if (node.component === 'step') {
                    steps.push(node);
                } else {
                    walk(node.children);
                }
            }
        }
    };

    walk(nodes);
    return steps;
}

function collectContainerFieldPaths(container: ContainerSchema): string[] {
    const paths: string[] = [];

    const walk = (nodes: SchemaNode[]): void => {
        for (const node of nodes) {
            if (node.nodeType === 'field') {
                paths.push(node.path);
            } else if (node.nodeType === 'container') {
                paths.push(node.path);
                walk(node.children);
            }
        }
    };

    paths.push(container.path);
    walk(container.children);
    return paths;
}

function collectVisibleFieldPaths(
    nodes: SchemaNode[],
    state: Record<string, unknown>,
    evaluateCond: (condition: ContainerSchema['conditions']['visible'], def: boolean) => boolean,
): string[] {
    const paths: string[] = [];

    const walk = (list: SchemaNode[], parentVisible: boolean): void => {
        for (const node of list) {
            if (node.nodeType === 'display') {
                continue;
            }
            if (node.nodeType === 'container') {
                const visible = parentVisible && evaluateCond(node.conditions.visible, true);
                if (!visible) {
                    continue;
                }
                if (node.component === 'repeater' || node.component === 'table_repeater') {
                    paths.push(node.path);
                    continue;
                }
                walk(node.children, visible);
                continue;
            }
            if (parentVisible && evaluateCond(node.conditions.visible, true)) {
                paths.push(node.path);
            }
        }
    };

    walk(nodes, true);
    return paths;
}

function collectExcludedPaths(
    nodes: SchemaNode[],
    predicate: (field: FieldSchema) => boolean,
    prefix = '',
): string[] {
    const excluded: string[] = [];

    const walk = (list: SchemaNode[], currentPrefix: string): void => {
        for (const node of list) {
            if (node.nodeType === 'field') {
                if (predicate(node)) {
                    if (currentPrefix) {
                        const rel = node.path.startsWith('$.')
                            ? node.path.slice(2)
                            : node.path || node.name;
                        excluded.push(`${currentPrefix}.${rel}`);
                    } else {
                        excluded.push(node.path);
                    }
                }
            } else if (node.nodeType === 'container') {
                if (REPEATER_COMPONENTS.has(node.component)) {
                    const rel = node.path.startsWith('$.')
                        ? node.path.slice(2)
                        : node.path || node.name;
                    const containerPath = currentPrefix ? `${currentPrefix}.${rel}` : node.path;
                    walk(node.children, `${containerPath}.*`);
                } else {
                    walk(node.children, currentPrefix);
                }
            }
        }
    };

    walk(nodes, prefix);
    return excluded;
}

function seedInitialValues(schema: FormSchema): Record<string, unknown> {
    const seeded = isPlainObject(schema.initialValues) ? cloneValue(schema.initialValues) : {};
    const topLevelFields = collectFieldNodes(schema.schema, { includeRepeaters: false });

    for (const field of topLevelFields) {
        if (field.path.startsWith('$.') || field.path.includes('.*.')) {
            continue;
        }
        // Only seed missing non-repeater fields so initialValues stays authoritative
        if (getByPath(seeded, field.path) === null) {
            const parts = field.path.split('.');
            let cursor: Record<string, unknown> | undefined = seeded;
            let exists = true;
            for (const part of parts) {
                if (!cursor || !Object.prototype.hasOwnProperty.call(cursor, part)) {
                    exists = false;
                    break;
                }
                const next: unknown = cursor[part];
                cursor = isPlainObject(next) ? next : undefined;
            }
            if (!exists) {
                setByPathMutable(
                    seeded,
                    field.path,
                    field.default !== undefined ? cloneValue(field.default) : null,
                );
            }
        }
    }

    return seeded;
}

function replaceReactiveObject(
    target: Record<string, unknown>,
    source: Record<string, unknown>,
): void {
    const cloned = isPlainObject(source) ? cloneValue(source) : {};
    for (const key of Object.keys(target)) {
        if (!Object.prototype.hasOwnProperty.call(cloned, key)) {
            delete target[key];
        }
    }
    for (const [key, val] of Object.entries(cloned)) {
        target[key] = val;
    }
}

export function useFormBuilder(
    schemaSource: MaybeRefOrGetter<FormSchema>,
    options: UseFormBuilderOptions = {},
): FormBuilderRuntime {
    const schema = computed(() => toValue(schemaSource));
    const initialSnapshot = shallowRef<Record<string, unknown>>(seedInitialValues(schema.value));
    const values = reactive<Record<string, unknown>>(cloneValue(initialSnapshot.value));
    const contextToken = shallowRef(schema.value.contextToken);

    const touchedSet = shallowRef<Set<string>>(new Set());
    const visitedSteps = ref<Set<string>>(new Set());
    const blurValidatedFields = new Set<string>();
    const fieldIndexMap = computed(() => {
        const map = new Map<string, FieldSchema>();
        for (const field of collectFieldNodes(schema.value.schema, { includeRepeaters: false })) {
            map.set(field.path, field);
        }
        return map;
    });

    const submitting = shallowRef(false);
    const savingDraft = shallowRef(false);
    const activeDraftId = shallowRef<string | null>(schema.value.drafts.activeDraftId);
    const availableDrafts = shallowRef<readonly DraftSummary[]>([
        ...schema.value.drafts.availableDrafts,
    ]);
    const localErrors = ref<Record<string, string[]>>({});
    const activeActionName = shallowRef<string | null>(null);
    const activeStep = shallowRef<string | null>(null);
    const pendingConfirmAction = shallowRef<ActionSchema | null>(null);
    let pendingConfirmCallback: (() => void) | null = null;
    let confirmingPending = false;

    const liveValidationTimers = new Map<string, ReturnType<typeof setTimeout>>();
    const pendingValidateResolvers = new Set<(ok: boolean) => void>();
    const pendingSubmitSettles = new Set<() => void>();
    const pendingDraftAborts = new Set<AbortController>();
    let loadDraftSeq = 0;
    let disposed = false;

    const emitEvent: FormBuilderEventEmitter = (event, ...args) => {
        options.onEvent?.(event, ...args);
    };

    const conditions = useConditions(() => values);

    // Initialize Inertia form (+ native Precognition when enabled)
    const usePrecognition =
        schema.value.validation.usePrecognition && Boolean(schema.value.validation.endpoint);

    const rawInertiaForm = useForm<InertiaFormData>(
        cloneValue(initialSnapshot.value) as InertiaFormData,
    );

    const precogForm = usePrecognition
        ? rawInertiaForm
              .withPrecognition('post', () => schema.value.validation.endpoint)
              .withAllErrors()
              .setValidationTimeout(schema.value.validation.debounceMs)
        : null;

    const activeForm = precogForm ?? rawInertiaForm;

    // Seed payload transformer so full reactive `values` + `contextToken` + `clearWhenHidden(on_submit)` are always sent
    activeForm.transform(() => {
        const snapshot = applyClearHiddenToSnapshot(
            schema.value.schema,
            values,
            schema.value.ui.clearWhenHidden,
        );
        snapshot.contextToken = contextToken.value;
        if (activeActionName.value) {
            snapshot._action = activeActionName.value;
        }
        return snapshot as InertiaFormData;
    });

    const validating = computed(() => Boolean(precogForm?.validating));

    // Synchronize normalized errors from Inertia / Precognition form errors
    const errors = computed<Record<string, string[]>>(() => {
        const fromForm = normalizeErrorsMap(
            (activeForm.errors ?? {}) as Record<string, unknown>,
        );
        const fromLocal = localErrors.value;
        const merged: Record<string, string[]> = { ...fromForm };
        for (const [key, list] of Object.entries(fromLocal)) {
            if (list.length > 0 && !merged[key]) {
                merged[key] = list;
            }
        }
        return merged;
    });

    const hasErrors = computed(() => Object.keys(errors.value).length > 0);

    const dirtyFields = computed<string[]>(() => {
        const keys = new Set<string>([
            ...Object.keys(initialSnapshot.value),
            ...Object.keys(values),
        ]);
        const dirty: string[] = [];
        for (const key of keys) {
            if (!deepEqual(values[key], initialSnapshot.value[key])) {
                dirty.push(key);
            }
        }
        return dirty;
    });

    const isDirty = computed(() => dirtyFields.value.length > 0);

    const allSteps = computed(() => collectStepContainers(schema.value.schema));

    const visibleSteps = computed<StepRuntimeState[]>(() => {
        return allSteps.value
            .map((step, index) => {
                const visible = conditions.evaluateContainer(step).visible;
                const errorCount = getErrorCountForContainer(step);
                const status = resolveStepStatus(step.name, visible, errorCount);
                return {
                    name: step.name,
                    label: step.label ?? step.name,
                    index,
                    visible,
                    status,
                    errorCount,
                    skippable: step.props.skippable === true,
                    optional: step.props.optional === true,
                };
            })
            .filter((step) => step.visible);
    });

    const stepStates = computed<StepRuntimeState[]>(() => {
        return allSteps.value.map((step, index) => {
            const visible = conditions.evaluateContainer(step).visible;
            const errorCount = getErrorCountForContainer(step);
            const status = resolveStepStatus(step.name, visible, errorCount);
            return {
                name: step.name,
                label: step.label ?? step.name,
                index,
                visible,
                status,
                errorCount,
                skippable: step.props.skippable === true,
                optional: step.props.optional === true,
            };
        });
    });

    const currentStepIndex = computed(() => {
        if (!activeStep.value) {
            return visibleSteps.value.length > 0 ? 0 : -1;
        }
        return visibleSteps.value.findIndex((step) => step.name === activeStep.value);
    });

    const excludeFromAutosavePaths = computed<string[]>(() => {
        return collectExcludedPaths(
            schema.value.schema,
            (field) => field.excludeFromAutosave === true,
        );
    });

    const excludeFromDraftPaths = computed<string[]>(() => {
        return collectExcludedPaths(
            schema.value.schema,
            (field) => field.excludeFromDrafts === true || field.component === 'password',
        );
    });

    const autosave = useAutosave({
        formId: () => schema.value.id,
        version: () => schema.value.version,
        config: () => schema.value.autosave,
        contextToken: () => contextToken.value,
        getValues: () => values,
        getActiveStep: () => activeStep.value,
        excludePaths: excludeFromAutosavePaths,
        referenceUpdatedAt: options.referenceUpdatedAt,
        onRestore: (entry: PendingAutosaveRestore) => {
            replaceReactiveObject(values, {
                ...cloneValue(initialSnapshot.value),
                ...cloneValue(entry.values),
            });
            if (entry.lastActiveStep) {
                activeStep.value = entry.lastActiveStep;
            }
        },
        onStatusChange: (payload) => {
            emitEvent('autosave-status', payload);
        },
    });

    const formState = computed<FormState>(() => {
        if (submitting.value) {
            return 'submitting';
        }
        if (savingDraft.value || autosave.status.value === 'saving') {
            return 'saving';
        }
        if (hasErrors.value) {
            return 'invalid';
        }
        return 'idle';
    });

    const dirtyGuard = useDirtyGuard({
        enabled: () => schema.value.ui.dirtyGuard,
        isDirty,
        shouldBypass: () => submitting.value,
    });

    // Initialize active step for multi_step forms
    if (allSteps.value.length > 0) {
        const firstVisible = visibleSteps.value[0];
        if (firstVisible) {
            activeStep.value = firstVisible.name;
            visitedSteps.value.add(firstVisible.name);
        }
    }

    function resolveStepStatus(stepName: string, visible: boolean, errorCount: number): StepStatus {
        if (!visible) {
            return 'incomplete';
        }
        if (errorCount > 0) {
            return 'has-errors';
        }
        if (activeStep.value === stepName) {
            return 'active';
        }
        if (visitedSteps.value.has(stepName)) {
            return 'complete';
        }
        return 'incomplete';
    }

    function getErrorCountForContainer(container: ContainerSchema): number {
        const paths = new Set(collectContainerFieldPaths(container));
        let count = 0;
        for (const [key, list] of Object.entries(errors.value)) {
            if (list.length === 0) {
                continue;
            }
            let matched = paths.has(key);
            if (!matched) {
                for (const path of paths) {
                    if (isDescendantPath(key, path)) {
                        matched = true;
                        break;
                    }
                }
            }
            if (matched) {
                count += 1;
            }
        }
        return count;
    }

    function getValue(path: string): unknown {
        return getByPath(values, path);
    }

    function getErrors(path: string): string[] {
        return errors.value[path] ?? [];
    }

    function getCompositeErrors(path: string): string[] {
        return errors.value[path] ?? [];
    }

    function getErrorCountForPath(path: string): number {
        let count = 0;
        for (const [key, list] of Object.entries(errors.value)) {
            if (list.length > 0 && isDescendantPath(key, path)) {
                count += 1;
            }
        }
        return count;
    }

    function setErrors(nextErrors: Record<string, string | string[]>): void {
        const normalized = normalizeErrorsMap(nextErrors);
        localErrors.value = normalized;
        if (precogForm) {
            precogForm.setErrors(normalized);
        } else {
            rawInertiaForm.clearErrors();
            rawInertiaForm.setError(
                Object.fromEntries(
                    Object.entries(normalized).map(([key, list]) => [key, list[0] ?? '']),
                ) as Record<string, string>,
            );
        }
    }

    function setSingleError(path: string, message: string | string[]): void {
        // GATE-0 GOTCHA #2: Never call form.setError(field, msg) on a Precognitive form
        // because it wipes sibling errors via validatorRef.setErrors({ [field]: msg }).
        const normalizedList = normalizeErrorValue(message);
        const merged: Record<string, string[]> = { ...errors.value };
        if (normalizedList.length > 0) {
            merged[path] = normalizedList;
        } else {
            delete merged[path];
        }
        setErrors(merged);
    }

    function clearErrors(...paths: string[]): void {
        if (paths.length === 0) {
            localErrors.value = {};
            activeForm.clearErrors();
            return;
        }
        const nextLocal = { ...localErrors.value };
        for (const path of paths) {
            delete nextLocal[path];
        }
        localErrors.value = nextLocal;
        activeForm.clearErrors(...paths);
    }

    function markTouched(path: string): void {
        if (touchedSet.value.has(path)) {
            return;
        }
        const next = new Set(touchedSet.value);
        next.add(path);
        touchedSet.value = next;
    }

    function isTouched(path: string): boolean {
        return touchedSet.value.has(path);
    }

    function isFieldDirty(path: string): boolean {
        return !deepEqual(getByPath(values, path), getByPath(initialSnapshot.value, path));
    }

    function isContainerDirty(container: ContainerSchema): boolean {
        const paths = collectContainerFieldPaths(container);
        return paths.some((path) => isFieldDirty(path));
    }

    function getFieldState(
        field: FieldSchema,
        rowScope: RepeaterRowScope | null = null,
        parentVisible = true,
        parentDisabled = false,
        parentReadonly = false,
    ): FieldEffectiveState {
        return conditions.evaluateField(field, {
            rowScope,
            parentVisible,
            parentDisabled,
            parentReadonly,
        });
    }

    function getContainerState(
        container: ContainerSchema,
        rowScope: RepeaterRowScope | null = null,
        parentVisible = true,
        parentDisabled = false,
        parentReadonly = false,
    ): ContainerEffectiveState {
        const cond = conditions.evaluateContainer(container, {
            rowScope,
            parentVisible,
            parentDisabled,
            parentReadonly,
        });
        return {
            ...cond,
            errorCount: getErrorCountForContainer(container),
            compositeErrors: getCompositeErrors(container.path),
            isDirty: isContainerDirty(container),
        };
    }

    function runLiveClearHidden(): void {
        for (let pass = 0; pass < MAX_CASCADE_PASSES; pass += 1) {
            const toClear = collectHiddenFieldsToClear(schema.value.schema, values, {
                formDefault: schema.value.ui.clearWhenHidden,
                phase: 'live',
            });

            let changed = false;
            for (const entry of toClear) {
                const current = getByPath(values, entry.path);
                if (!deepEqual(current, entry.clearedValue)) {
                    setByPathMutable(values, entry.path, cloneValue(entry.clearedValue));
                    changed = true;
                }
            }

            if (!changed) {
                break;
            }
        }
    }

    function clearLiveValidationTimers(): void {
        for (const timer of liveValidationTimers.values()) {
            clearTimeout(timer);
        }
        liveValidationTimers.clear();
    }

    function scheduleLiveValidation(path: string, field?: FieldSchema): void {
        const existingTimer = liveValidationTimers.get(path);
        if (existingTimer !== undefined) {
            clearTimeout(existingTimer);
        }
        const delay = Math.max(
            0,
            field?.validationDebounceMs ?? schema.value.validation.debounceMs,
        );
        const timer = setTimeout(() => {
            liveValidationTimers.delete(path);
            if (!disposed) {
                void validateFields([path]);
            }
        }, delay);
        liveValidationTimers.set(path, timer);
    }

    function resolveEffectiveValidationMode(field?: FieldSchema) {
        return field?.validateOn ?? schema.value.validation.mode;
    }

    function setValue(path: string, nextValue: unknown, field?: FieldSchema): void {
        const previousValue = cloneValue(getByPath(values, path));
        setByPathMutable(values, path, nextValue);
        markTouched(path);

        emitEvent('field-change', { path, value: nextValue, previousValue });

        runLiveClearHidden();

        const targetField = field ?? fieldIndexMap.value.get(path);
        const mode = resolveEffectiveValidationMode(targetField);

        if (mode === 'per_field') {
            scheduleLiveValidation(path, targetField);
        } else if (
            mode === 'blur_then_live' &&
            blurValidatedFields.has(path) &&
            getErrors(path).length > 0
        ) {
            scheduleLiveValidation(path, targetField);
        }

        if (schema.value.autosave.enabled) {
            autosave.scheduleSave();
        }
    }

    function handleFieldBlur(path: string, field?: FieldSchema): void {
        markTouched(path);
        const targetField = field ?? fieldIndexMap.value.get(path);
        const mode = resolveEffectiveValidationMode(targetField);

        if (mode === 'on_blur' || mode === 'per_field') {
            void validateFields([path]);
        } else if (mode === 'blur_then_live') {
            blurValidatedFields.add(path);
            void validateFields([path]);
        }
    }

    function buildPrecognitionHeaders(): Record<string, string> {
        return {
            'X-Form-Context-Token': contextToken.value,
            'X-Inertia-Error-Bag': schema.value.errorBag,
        };
    }

    function validateFields(paths?: string[]): Promise<boolean> {
        if (!precogForm) {
            return Promise.resolve(true);
        }

        const headers = buildPrecognitionHeaders();
        const targetPaths =
            paths && paths.length > 0
                ? paths
                : collectVisibleFieldPaths(schema.value.schema, values, (cond, def) =>
                      conditions.evaluate(cond, def),
                  );

        if (targetPaths.length === 0) {
            return Promise.resolve(true);
        }

        // Precognition cancels superseded requests without invoking onFinish on them;
        // settle prior pending resolvers so Promises never hang indefinitely.
        for (const settlePrior of pendingValidateResolvers) {
            settlePrior(false);
        }
        pendingValidateResolvers.clear();

        return new Promise<boolean>((resolve) => {
            let settled = false;
            let passed = true;

            const finish = (ok: boolean): void => {
                if (settled) {
                    return;
                }
                settled = true;
                pendingValidateResolvers.delete(finish);
                resolve(ok);
            };
            pendingValidateResolvers.add(finish);

            const config: PrecognitionValidateOptions = {
                only: targetPaths,
                headers,
                onPrecognitionSuccess: () => {
                    // Clear stale local errors for validated fields and descendants on success
                    const nextLocal = { ...localErrors.value };
                    for (const key of Object.keys(nextLocal)) {
                        if (targetPaths.some((path) => isDescendantPath(key, path))) {
                            delete nextLocal[key];
                        }
                    }
                    localErrors.value = nextLocal;
                    passed = true;
                },
                onValidationError: (response) => {
                    passed = false;
                    const responseErrors = normalizeErrorsMap(
                        (response?.data?.errors ?? {}) as Record<string, unknown>,
                    );
                    const nextLocal = { ...localErrors.value };
                    for (const key of Object.keys(nextLocal)) {
                        if (targetPaths.some((path) => isDescendantPath(key, path))) {
                            delete nextLocal[key];
                        }
                    }
                    localErrors.value = { ...nextLocal, ...responseErrors };
                    emitEvent('validation-failed', {
                        errors: errors.value,
                        source: 'precognition',
                    });
                },
                onForbidden: () => {
                    passed = false;
                    emitEvent('submit-error', {
                        formId: schema.value.id,
                        errors: errors.value,
                        status: 403,
                    });
                },
                onUnauthorized: () => {
                    passed = false;
                    emitEvent('submit-error', {
                        formId: schema.value.id,
                        errors: errors.value,
                        status: 401,
                    });
                },
                onFinish: () => {
                    finish(passed);
                },
            };

            // GATE-0 GOTCHA #1 & #3: Always use validate({ only, headers }) so
            // X-Form-Context-Token + X-Inertia-Error-Bag are sent AND unchanged fields still validate.
            try {
                precogForm.validate(config);
            } catch {
                finish(false);
            }
        });
    }

    function reset(preserveFields: string[] = []): void {
        clearLiveValidationTimers();
        const preserved = new Map<string, unknown>();
        for (const path of preserveFields) {
            preserved.set(path, cloneValue(getByPath(values, path)));
        }

        const fresh = cloneValue(initialSnapshot.value);
        for (const [path, val] of preserved.entries()) {
            setByPathMutable(fresh, path, val);
        }

        replaceReactiveObject(values, fresh);
        touchedSet.value = new Set();
        blurValidatedFields.clear();
        clearErrors();
        if (allSteps.value.length > 0) {
            const firstVisible = visibleSteps.value[0];
            if (firstVisible) {
                activeStep.value = firstVisible.name;
                visitedSteps.value = new Set([firstVisible.name]);
            } else {
                activeStep.value = null;
                visitedSteps.value = new Set();
            }
        }
        dirtyGuard.resetBypass();
        if (!confirmingPending) {
            pendingConfirmAction.value = null;
            pendingConfirmCallback = null;
        }
    }

    function applyPostSubmit(behavior: PostSubmitBehavior, action: ActionSchema | null | undefined, pageArg: unknown): void {
        clearLiveValidationTimers();
        const flash = readFlashPayload(pageArg, schema.value.id);
        if (flash?.contextToken) {
            contextToken.value = flash.contextToken;
        }

        void autosave.clear();
        clearErrors();
        dirtyGuard.bypass();

        let didReload = false;

        if (behavior === 'stay_and_rehydrate') {
            if (flash?.initialValues) {
                initialSnapshot.value = cloneValue(flash.initialValues);
                replaceReactiveObject(values, flash.initialValues);
            } else {
                initialSnapshot.value = cloneValue(values);
            }
            touchedSet.value = new Set();
            blurValidatedFields.clear();
            dirtyGuard.resetBypass();
        } else if (behavior === 'reset_and_stay') {
            if (flash?.initialValues) {
                initialSnapshot.value = cloneValue(flash.initialValues);
            }
            reset(action?.preserveFields ?? []);
        } else if (behavior === 'close_and_refresh_parent') {
            options.onCloseModal?.();
            const actionReloadOnly = action?.reloadOnly ?? [];
            const reloadOnly =
                actionReloadOnly.length > 0 ? actionReloadOnly : (flash?.reloadOnly ?? []);
            if (reloadOnly.length > 0 && typeof router?.reload === 'function') {
                router.reload({ only: reloadOnly });
                didReload = true;
            }
        }

        if (didReload) {
            markSubmitActionReloaded(schema.value.id);
        }
        try {
            emitEvent('submit-success', {
                formId: schema.value.id,
                postSubmit: behavior,
            });
        } finally {
            if (didReload) {
                clearSubmitActionReloaded(schema.value.id);
            }
        }
    }

    function submit(action: ActionSchema | null = null): Promise<void> {
        clearLiveValidationTimers();
        const targetUrl = action?.url ?? schema.value.endpoint.url;
        const method = normalizeHttpMethod(schema.value.endpoint.method);
        const defaultPostSubmit: PostSubmitBehavior = action?.postSubmit ?? 'redirect';
        activeActionName.value = action?.name ?? null;

        return new Promise<void>((resolve) => {
            let settled = false;
            const finishSubmit = (): void => {
                if (settled) {
                    return;
                }
                settled = true;
                pendingSubmitSettles.delete(finishSubmit);
                submitting.value = false;
                activeActionName.value = null;
                resolve();
            };

            let currentVisit: unknown = null;
            let beforeCalled = false;
            let started = false;
            let visitCanceled = false;
            const onInertiaBefore = (event: Event): void => {
                if (!event.defaultPrevented) {
                    return;
                }
                const detailVisit = (event as CustomEvent<{ visit?: unknown }>).detail?.visit;
                if (currentVisit === null || detailVisit === currentVisit) {
                    visitCanceled = true;
                }
            };

            pendingSubmitSettles.add(finishSubmit);
            submitting.value = true;

            const callbacks: InertiaSubmitCallbacks = {
                errorBag: schema.value.errorBag,
                preserveScroll: true,
                preserveState: true,
                headers: {
                    'X-Form-Context-Token': contextToken.value,
                },
                onBefore: (visit) => {
                    beforeCalled = true;
                    currentVisit = visit;
                    if (disposed) {
                        finishSubmit();
                        return false;
                    }
                },
                onStart: () => {
                    started = true;
                },
                onSuccess: (page) => {
                    const flash = readFlashPayload(page, schema.value.id);
                    const behavior = flash?.postSubmit ?? defaultPostSubmit;
                    applyPostSubmit(behavior, action, page);
                },
                onError: (rawErrors) => {
                    // GATE-0 GOTCHA #5: Cross-bag onError({}) quirk in @inertiajs/core.
                    // When another form's errorBag has errors while ours is empty, Inertia invokes
                    // onError({}) instead of onSuccess(). Treat empty error map as non-error.
                    if (Object.keys(rawErrors).length === 0) {
                        localErrors.value = {};
                        const flash = readFlashPayload(undefined, schema.value.id);
                        if (flash) {
                            applyPostSubmit(flash.postSubmit ?? defaultPostSubmit, action, undefined);
                        }
                        return;
                    }

                    const normalized = normalizeErrorsMap(rawErrors);
                    localErrors.value = normalized;
                    emitEvent('validation-failed', {
                        errors: normalized,
                        source: 'submit',
                    });
                    emitEvent('submit-error', {
                        formId: schema.value.id,
                        errors: normalized,
                        status: 422,
                    });
                },
                onCancel: finishSubmit,
                onFinish: finishSubmit,
            };

            if (typeof document !== 'undefined') {
                document.addEventListener('inertia:before', onInertiaBefore);
            }
            try {
                activeForm.submit(method, targetUrl, callbacks);
            } catch {
                finishSubmit();
            } finally {
                if (typeof document !== 'undefined') {
                    document.removeEventListener('inertia:before', onInertiaBefore);
                }
            }

            if (visitCanceled || (beforeCalled && !started && method !== 'get')) {
                finishSubmit();
            }
        });
    }

    async function goToStep(stepName: string): Promise<boolean> {
        const targetIdx = visibleSteps.value.findIndex((step) => step.name === stepName);
        if (targetIdx === -1) {
            return false;
        }

        const currentIdx = currentStepIndex.value;
        const movingForward = currentIdx !== -1 && targetIdx > currentIdx;

        if (
            movingForward &&
            schema.value.ui.wizardNavigation === 'linear' &&
            schema.value.validation.mode === 'per_step'
        ) {
            const currentStepDef = allSteps.value.find((step) => step.name === activeStep.value);
            if (currentStepDef) {
                const stepFields = collectVisibleFieldPaths(
                    currentStepDef.children,
                    values,
                    (cond, def) => conditions.evaluate(cond, def),
                );
                const valid = await validateFields(stepFields);
                if (!valid) {
                    return false;
                }
            }
        }

        const from = activeStep.value;
        activeStep.value = stepName;
        const nextVisited = new Set(visitedSteps.value);
        if (from) {
            nextVisited.add(from);
        }
        nextVisited.add(stepName);
        visitedSteps.value = nextVisited;

        emitEvent('step-change', { from, to: stepName, index: targetIdx });
        return true;
    }

    async function nextStep(): Promise<boolean> {
        const next = visibleSteps.value[currentStepIndex.value + 1];
        if (!next) {
            return false;
        }
        return goToStep(next.name);
    }

    function previousStep(): void {
        const prev = visibleSteps.value[currentStepIndex.value - 1];
        if (!prev) {
            return;
        }
        const from = activeStep.value;
        activeStep.value = prev.name;
        emitEvent('step-change', {
            from,
            to: prev.name,
            index: Math.max(0, currentStepIndex.value),
        });
    }

    async function withDraftAbort<T>(fn: (signal: AbortSignal) => Promise<T>): Promise<T> {
        const controller = new AbortController();
        pendingDraftAborts.add(controller);
        try {
            return await fn(controller.signal);
        } finally {
            pendingDraftAborts.delete(controller);
        }
    }

    async function refreshDrafts(): Promise<readonly DraftSummary[]> {
        const endpoint = schema.value.drafts.endpoint;
        if (!schema.value.drafts.enabled || !endpoint) {
            return availableDrafts.value;
        }

        try {
            const response = await withDraftAbort((signal) =>
                formFetch<{ data: DraftSummary[] }>(endpoint, {
                    method: 'GET',
                    contextToken: contextToken.value,
                    signal,
                }),
            );
            availableDrafts.value = Array.isArray(response?.data) ? response.data : [];
            return availableDrafts.value;
        } catch {
            return availableDrafts.value;
        }
    }

    async function saveDraft(label?: string): Promise<DraftRecord | null> {
        const endpoint = schema.value.drafts.endpoint;
        if (!schema.value.drafts.enabled || !endpoint) {
            return null;
        }

        savingDraft.value = true;
        try {
            const response = await withDraftAbort((signal) =>
                formFetch<{ draft: DraftRecord }>(endpoint, {
                    method: 'POST',
                    contextToken: contextToken.value,
                    signal,
                    body: {
                        contextToken: contextToken.value,
                        ...(activeDraftId.value ? { draftId: activeDraftId.value } : {}),
                        ...(label !== undefined ? { label } : {}),
                        lastActiveStep: activeStep.value,
                        values: stripExcludedPaths(values, excludeFromDraftPaths.value),
                    },
                }),
            );

            const draft = response?.draft ?? null;
            if (draft) {
                activeDraftId.value = draft.id;
                const summary: DraftSummary = {
                    id: draft.id,
                    label: draft.label,
                    version: draft.version,
                    lastActiveStep: draft.lastActiveStep,
                    updatedAt: draft.updatedAt,
                };
                const existingIdx = availableDrafts.value.findIndex((item) => item.id === draft.id);
                if (existingIdx >= 0) {
                    const updated = [...availableDrafts.value];
                    updated[existingIdx] = summary;
                    availableDrafts.value = updated;
                } else {
                    availableDrafts.value = [summary, ...availableDrafts.value];
                }
                emitEvent('draft-saved', { draft });
            }
            return draft;
        } catch (err) {
            if (err instanceof FormHttpError) {
                emitEvent('submit-error', {
                    formId: schema.value.id,
                    errors: errors.value,
                    status: err.status,
                });
            }
            return null;
        } finally {
            savingDraft.value = false;
        }
    }

    async function loadDraft(draftId: string): Promise<DraftRecord | null> {
        const endpoint = schema.value.drafts.endpoint;
        if (!schema.value.drafts.enabled || !endpoint) {
            return null;
        }

        const seq = ++loadDraftSeq;
        savingDraft.value = true;
        try {
            const response = await withDraftAbort((signal) =>
                formFetch<{ draft: DraftRecord }>(`${endpoint}/${encodeURIComponent(draftId)}`, {
                    method: 'GET',
                    contextToken: contextToken.value,
                    signal,
                }),
            );
            if (disposed || seq !== loadDraftSeq) {
                return null;
            }
            const draft = response?.draft ?? null;
            if (draft) {
                activeDraftId.value = draft.id;
                replaceReactiveObject(values, {
                    ...cloneValue(initialSnapshot.value),
                    ...cloneValue(draft.values),
                });
                if (draft.lastActiveStep) {
                    activeStep.value = draft.lastActiveStep;
                }
            }
            return draft;
        } catch {
            return null;
        } finally {
            if (!disposed && seq === loadDraftSeq) {
                savingDraft.value = false;
            }
        }
    }

    async function deleteDraft(draftId: string): Promise<boolean> {
        const endpoint = schema.value.drafts.endpoint;
        if (!schema.value.drafts.enabled || !endpoint) {
            return false;
        }

        try {
            await withDraftAbort((signal) =>
                formFetch<void>(`${endpoint}/${encodeURIComponent(draftId)}`, {
                    method: 'DELETE',
                    contextToken: contextToken.value,
                    signal,
                    body: {
                        contextToken: contextToken.value,
                    },
                }),
            );
            availableDrafts.value = availableDrafts.value.filter((item) => item.id !== draftId);
            if (activeDraftId.value === draftId) {
                activeDraftId.value = null;
            }
            return true;
        } catch {
            return false;
        }
    }

    async function discardDraft(): Promise<void> {
        if (activeDraftId.value) {
            const deleted = await deleteDraft(activeDraftId.value);
            if (!deleted) {
                return;
            }
        }
        await autosave.clear();
        reset();
    }

    async function requestAction(
        action: ActionSchema,
        requestOptions?: { onConfirmed?: () => void },
    ): Promise<void> {
        if (schema.value.mode === 'view') {
            return;
        }
        if (action.confirm) {
            if (pendingConfirmAction.value !== null) {
                return;
            }
            pendingConfirmAction.value = action;
            pendingConfirmCallback = requestOptions?.onConfirmed ?? null;
            return;
        }
        requestOptions?.onConfirmed?.();
        await executeAction(action);
    }

    async function confirmPendingAction(): Promise<void> {
        const action = pendingConfirmAction.value;
        if (!action || confirmingPending) {
            return;
        }
        const onConfirmed = pendingConfirmCallback;
        pendingConfirmCallback = null;
        confirmingPending = true;
        try {
            onConfirmed?.();
            await executeAction(action);
        } finally {
            confirmingPending = false;
            if (pendingConfirmAction.value === action) {
                pendingConfirmAction.value = null;
            }
        }
    }

    function cancelPendingAction(): void {
        if (confirmingPending) {
            return;
        }
        pendingConfirmAction.value = null;
        pendingConfirmCallback = null;
    }

    async function executeAction(action: ActionSchema): Promise<void> {
        switch (action.type) {
            case 'submit':
                await submit(action);
                break;
            case 'save_draft':
                await saveDraft();
                break;
            case 'discard_draft':
                await discardDraft();
                break;
            case 'reset':
                reset(action.preserveFields);
                break;
            case 'next_step':
                await nextStep();
                break;
            case 'previous_step':
                previousStep();
                break;
            case 'cancel':
                options.onCloseModal?.();
                break;
            case 'custom':
                if (action.url) {
                    await submit(action);
                }
                break;
        }
    }

    // Keep active step pointing to a visible step when conditional steps flip visibility
    watch(visibleSteps, (steps) => {
        if (steps.length === 0) {
            activeStep.value = null;
            return;
        }
        if (!activeStep.value || !steps.some((step) => step.name === activeStep.value)) {
            const first = steps[0];
            if (first) {
                activeStep.value = first.name;
            }
        }
    });

    // React to external schema prop replacement (e.g., Inertia re-render with updated token/values)
    watch(
        () => schema.value.contextToken,
        (nextToken) => {
            if (nextToken && nextToken !== contextToken.value) {
                contextToken.value = nextToken;
            }
        },
    );

    watch(
        () => schema.value.validation.debounceMs,
        (nextDebounce) => {
            precogForm?.setValidationTimeout(nextDebounce);
        },
    );

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            clearLiveValidationTimers();
            for (const settlePrior of pendingValidateResolvers) {
                settlePrior(false);
            }
            pendingValidateResolvers.clear();
            for (const settleSubmit of pendingSubmitSettles) {
                settleSubmit();
            }
            pendingSubmitSettles.clear();
            for (const controller of pendingDraftAborts) {
                controller.abort();
            }
            pendingDraftAborts.clear();
            pendingConfirmAction.value = null;
            pendingConfirmCallback = null;
        });
    }

    return {
        schema,
        contextToken: readonly(contextToken),
        values,
        initialValues: readonly(initialSnapshot),
        isDirty,
        dirtyFields,
        errors,
        hasErrors,
        touched: readonly(touchedSet),
        submitting: readonly(submitting),
        validating,
        savingDraft: readonly(savingDraft),
        formState,
        activeStep: readonly(activeStep),
        visibleSteps,
        stepStates,
        currentStepIndex,
        availableDrafts: readonly(availableDrafts),
        activeDraftId: readonly(activeDraftId),
        pendingConfirmAction: computed(() => pendingConfirmAction.value),
        autosave,
        emitEvent,
        getValue,
        setValue,
        getErrors,
        getCompositeErrors,
        getErrorCountForPath,
        setErrors,
        setSingleError,
        clearErrors,
        markTouched,
        isTouched,
        isFieldDirty,
        isContainerDirty,
        getFieldState,
        getContainerState,
        handleFieldBlur,
        validateFields,
        submit,
        reset,
        goToStep,
        nextStep,
        previousStep,
        saveDraft,
        loadDraft,
        deleteDraft,
        discardDraft,
        refreshDrafts,
        requestAction,
        confirmPendingAction,
        cancelPendingAction,
        executeAction,
        bypassDirtyGuard: dirtyGuard.bypass,
        snapshotValues: () => cloneValue(values) as DeepReadonly<Record<string, unknown>>,
    };
}

import {
    computed,
    readonly,
    shallowRef,
    toValue,
    type ComputedRef,
    type DeepReadonly,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import {
    collectHiddenFieldsToClear,
    MAX_CASCADE_PASSES,
    resolveEffectiveClearWhenHidden,
    type ConditionEvaluateDelegate,
} from '../engine/clearHidden';
import { evaluateCondition, isEmptyValue } from '../engine/evaluateCondition';
import {
    cloneValue,
    collectFieldNodes,
    deepEqual,
    getByPath,
    isPlainObject,
    setByPathMutable,
} from '../engine/path';
import { REPEATER_COMPONENTS } from '../registry/constants';
import type {
    ClearWhenHidden,
    ConditionAst,
    ConditionAstV2,
    ContainerSchema,
    FieldSchema,
    SchemaNode,
} from '../types';
import type {
    DownstreamImpact,
    DownstreamImpactItem,
    DownstreamImpactReason,
    DownstreamWarningConfig,
    FieldDownstreamWarningConfig,
    UxEmitEvent,
} from '../types/ux';

const DEFAULT_CONFIG: DownstreamWarningConfig = {
    enabled: true,
    minAffected: 1,
    scope: 'later_steps',
    includeStrippedOnSubmit: true,
    maxListed: 10,
};

export interface ComputeDownstreamImpactInput {
    nodes: SchemaNode[];
    state: Record<string, unknown>;
    initialValues?: Record<string, unknown>;
    touchedByUser?: ReadonlySet<string>;
    path: string;
    nextValue: unknown;
    formDefault?: ClearWhenHidden;
    config?: Partial<DownstreamWarningConfig>;
    currentStep?: string | null;
    visitedSteps?: ReadonlySet<string>;
    variables?: Record<string, unknown>;
    evaluateCondition?: ConditionEvaluateDelegate;
}

interface FieldMeta {
    node: FieldSchema;
    step?: string;
    containerPath?: string;
    hasServerCondition: boolean;
}

function astUsesServerCondition(
    ast: ConditionAst | ConditionAstV2 | null | undefined,
): boolean {
    if (!ast || typeof ast !== 'object') {
        return false;
    }
    if ('and' in ast && Array.isArray(ast.and)) {
        return ast.and.some((child) => astUsesServerCondition(child));
    }
    if ('or' in ast && Array.isArray(ast.or)) {
        return ast.or.some((child) => astUsesServerCondition(child));
    }
    if ('not' in ast) {
        return astUsesServerCondition(ast.not);
    }
    const record = ast as unknown as Record<string, unknown>;
    if (record.op === 'server') {
        return true;
    }
    if (Array.isArray(record.rules)) {
        return record.rules.some((child) =>
            astUsesServerCondition(child as ConditionAst | ConditionAstV2),
        );
    }
    if (record.rule && typeof record.rule === 'object') {
        return astUsesServerCondition(record.rule as ConditionAst | ConditionAstV2);
    }
    return false;
}

function collectFieldMeta(nodes: SchemaNode[]): {
    fields: Map<string, FieldMeta>;
    repeaters: Array<{ node: ContainerSchema; step?: string }>;
} {
    const fields = new Map<string, FieldMeta>();
    const repeaters: Array<{ node: ContainerSchema; step?: string }> = [];

    const walk = (list: SchemaNode[], activeStep?: string, containerPath?: string): void => {
        for (const node of list) {
            if (node.nodeType === 'display') {
                continue;
            }
            if (node.nodeType === 'container') {
                const nextStep = node.component === 'step' ? node.name : activeStep;
                if (REPEATER_COMPONENTS.has(node.component)) {
                    repeaters.push({ node, step: nextStep });
                }
                walk(node.children, nextStep, node.path || containerPath);
                continue;
            }
            const hasServerCondition =
                astUsesServerCondition(node.conditions.visible) ||
                node.props.visibleWhenServer !== undefined;
            fields.set(node.path, {
                node,
                step: activeStep,
                containerPath,
                hasServerCondition,
            });
        }
    };

    walk(nodes);
    return { fields, repeaters };
}

function isUserEnteredValue(
    path: string,
    currentValue: unknown,
    initialValues: Record<string, unknown> | undefined,
    touchedByUser: ReadonlySet<string> | undefined,
): boolean {
    if (isEmptyValue(currentValue)) {
        return false;
    }
    if (touchedByUser?.has(path)) {
        return true;
    }
    const defaultValue = initialValues ? getByPath(initialValues, path, null) : undefined;
    return !deepEqual(currentValue, defaultValue);
}

function resolveRepeaterCountTarget(
    repeater: ContainerSchema,
    state: Record<string, unknown>,
    variables: Record<string, unknown>,
): number | null {
    const countFrom = repeater.countFrom;
    if (!countFrom || countFrom.shrink === 'silent') {
        return null;
    }
    const source = countFrom.field;
    if (typeof source !== 'string' || source.length === 0) {
        return null;
    }
    const raw: unknown = source.startsWith('$')
        ? (variables[source.slice(1)] ?? null)
        : getByPath(state, source, null);
    const parsed = typeof raw === 'number' ? raw : Number(raw);
    if (!Number.isFinite(parsed) || parsed < 0) {
        return null;
    }
    const min = typeof repeater.props.minItems === 'number' ? repeater.props.minItems : 0;
    const max =
        typeof repeater.props.maxItems === 'number'
            ? repeater.props.maxItems
            : Number.POSITIVE_INFINITY;
    return Math.min(max, Math.max(min, Math.floor(parsed)));
}

function collectVisibleFieldSet(
    nodes: SchemaNode[],
    state: Record<string, unknown>,
    variables: Record<string, unknown>,
    evalDelegate?: ConditionEvaluateDelegate,
): Set<string> {
    const visible = new Set<string>();
    const check = (
        ast: ConditionAst | ConditionAstV2 | null | undefined,
        defaultWhenNull: boolean,
    ): boolean => {
        if (!ast) {
            return defaultWhenNull;
        }
        if (evalDelegate) {
            return evalDelegate(ast, state, null, defaultWhenNull, variables);
        }
        return evaluateCondition(ast, state, null, defaultWhenNull, variables);
    };

    const walk = (list: SchemaNode[], parentVisible: boolean): void => {
        for (const node of list) {
            if (node.nodeType === 'display') {
                continue;
            }
            if (node.nodeType === 'container') {
                const nextVisible = parentVisible && check(node.conditions.visible, true);
                walk(node.children, nextVisible);
                continue;
            }
            if (parentVisible && check(node.conditions.visible, true)) {
                visible.add(node.path);
            }
        }
    };

    walk(nodes, true);
    return visible;
}

function astMentionsPath(
    ast: ConditionAst | ConditionAstV2 | null | undefined,
    targetPath: string,
): boolean {
    if (!ast || typeof ast !== 'object') {
        return false;
    }
    if ('and' in ast && Array.isArray(ast.and)) {
        return ast.and.some((child) => astMentionsPath(child, targetPath));
    }
    if ('or' in ast && Array.isArray(ast.or)) {
        return ast.or.some((child) => astMentionsPath(child, targetPath));
    }
    if ('not' in ast) {
        return astMentionsPath(ast.not, targetPath);
    }
    const record = ast as unknown as Record<string, unknown>;
    if (record.field === targetPath || record.valueField === targetPath) {
        return true;
    }
    if (Array.isArray(record.rules)) {
        return record.rules.some((child) =>
            astMentionsPath(child as ConditionAst | ConditionAstV2, targetPath),
        );
    }
    if (record.rule && typeof record.rule === 'object') {
        return astMentionsPath(record.rule as ConditionAst | ConditionAstV2, targetPath);
    }
    return false;
}

/**
 * Pure dry-run downstream impact calculation with zero network round-trips.
 * Never returns field values — only paths, labels, optional step names, and destruction reasons.
 */
export function computeDownstreamImpact(
    input: ComputeDownstreamImpactInput,
): DownstreamImpact {
    const cfg: DownstreamWarningConfig = {
        enabled: input.config?.enabled ?? DEFAULT_CONFIG.enabled,
        minAffected: input.config?.minAffected ?? DEFAULT_CONFIG.minAffected,
        scope: input.config?.scope ?? DEFAULT_CONFIG.scope,
        includeStrippedOnSubmit:
            input.config?.includeStrippedOnSubmit ?? DEFAULT_CONFIG.includeStrippedOnSubmit,
        maxListed: input.config?.maxListed ?? DEFAULT_CONFIG.maxListed,
    };

    const formDefault: ClearWhenHidden = input.formDefault ?? 'on_hidden';
    const variables = input.variables ?? {};
    const currentStep = input.currentStep ?? null;
    const { fields, repeaters } = collectFieldMeta(input.nodes);

    const beforeVisible = collectVisibleFieldSet(
        input.nodes,
        input.state,
        variables,
        input.evaluateCondition,
    );

    const nextState = cloneValue(input.state);
    setByPathMutable(nextState, input.path, cloneValue(input.nextValue));

    const destroyed = new Map<string, DownstreamImpactItem>();
    const addImpact = (
        path: string,
        label: string,
        reason: DownstreamImpactReason,
        step?: string,
    ): void => {
        if (path === input.path || destroyed.has(path)) {
            return;
        }
        if (cfg.scope === 'later_steps' && currentStep !== null && step === currentStep) {
            return;
        }
        destroyed.set(path, {
            path,
            label,
            ...(step !== undefined ? { step } : {}),
            reason,
        });
    };

    // Fixpoint pass for chained visibility destruction (A hides B, B clearing hides C).
    for (let pass = 0; pass < MAX_CASCADE_PASSES; pass += 1) {
        const liveCleared = collectHiddenFieldsToClear(input.nodes, nextState, {
            formDefault,
            phase: 'live',
            variables,
            evaluateCondition: input.evaluateCondition,
        });

        let changed = false;
        for (const entry of liveCleared) {
            if (!deepEqual(getByPath(nextState, entry.path, null), entry.clearedValue)) {
                setByPathMutable(nextState, entry.path, cloneValue(entry.clearedValue));
                changed = true;
            }
            if (!beforeVisible.has(entry.path)) {
                continue;
            }
            const meta = fields.get(entry.path);
            if (!meta) {
                continue;
            }
            const originalValue = getByPath(input.state, entry.path, null);
            if (
                !isUserEnteredValue(
                    entry.path,
                    originalValue,
                    input.initialValues,
                    input.touchedByUser,
                )
            ) {
                continue;
            }
            const policy = resolveEffectiveClearWhenHidden(meta.node, formDefault);
            if (policy === 'never') {
                continue;
            }
            const reason: DownstreamImpactReason =
                policy === 'on_hidden_container'
                    ? 'container_hidden_cleared'
                    : 'hidden_cleared';
            addImpact(entry.path, meta.node.label, reason, meta.step);
        }

        if (!changed) {
            break;
        }
    }

    // Check `on_submit` policy fields inside already-visited steps.
    if (cfg.includeStrippedOnSubmit) {
        const submitCleared = collectHiddenFieldsToClear(input.nodes, nextState, {
            formDefault,
            phase: 'submit',
            variables,
            evaluateCondition: input.evaluateCondition,
        });
        const afterVisible = collectVisibleFieldSet(
            input.nodes,
            nextState,
            variables,
            input.evaluateCondition,
        );

        for (const entry of submitCleared) {
            if (destroyed.has(entry.path)) {
                continue;
            }
            if (!beforeVisible.has(entry.path) || afterVisible.has(entry.path)) {
                continue;
            }
            const meta = fields.get(entry.path);
            if (!meta) {
                continue;
            }
            const policy = resolveEffectiveClearWhenHidden(meta.node, formDefault);
            if (policy !== 'on_submit') {
                continue;
            }
            if (
                input.visitedSteps &&
                meta.step &&
                !input.visitedSteps.has(meta.step)
            ) {
                continue;
            }
            const originalValue = getByPath(input.state, entry.path, null);
            if (
                isUserEnteredValue(
                    entry.path,
                    originalValue,
                    input.initialValues,
                    input.touchedByUser,
                )
            ) {
                addImpact(entry.path, meta.node.label, 'stripped_on_submit', meta.step);
            }
        }
    }

    // Check remote option dependents with `clear_and_refetch`.
    for (const meta of fields.values()) {
        const remote = meta.node.remote;
        if (!remote || remote.dependencyBehavior !== 'clear_and_refetch') {
            continue;
        }
        const dependsOnSource = remote.dependsOn.some(
            (dep) => dep === input.path || destroyed.has(dep),
        );
        if (!dependsOnSource) {
            continue;
        }
        const originalValue = getByPath(input.state, meta.node.path, null);
        if (
            isUserEnteredValue(
                meta.node.path,
                originalValue,
                input.initialValues,
                input.touchedByUser,
            )
        ) {
            addImpact(meta.node.path, meta.node.label, 'dependency_cleared', meta.step);
        }
    }

    // Check repeater `countFrom` shrink removing filled rows.
    for (const { node: repeater, step } of repeaters) {
        const beforeCount = resolveRepeaterCountTarget(repeater, input.state, variables);
        const afterCount = resolveRepeaterCountTarget(repeater, nextState, variables);
        const rows = getByPath(input.state, repeater.path, null);
        if (!Array.isArray(rows) || afterCount === null) {
            continue;
        }
        const currentLen = beforeCount !== null ? Math.min(rows.length, beforeCount) : rows.length;
        if (afterCount >= currentLen) {
            continue;
        }
        const singular =
            typeof repeater.props.itemLabel === 'string' && repeater.props.itemLabel.length > 0
                ? repeater.props.itemLabel
                : (repeater.label ?? repeater.name);
        for (let idx = afterCount; idx < rows.length; idx += 1) {
            const row = rows[idx];
            if (!isPlainObject(row)) {
                continue;
            }
            const hasFilled = Object.values(row).some((val) => !isEmptyValue(val));
            if (hasFilled) {
                addImpact(`${repeater.path}.${idx}`, `${singular} ${idx + 1}`, 'repeater_shrink', step);
            }
        }
    }

    // Detect reachable server-evaluated conditions.
    const allFields = collectFieldNodes(input.nodes);
    const serverDependent = allFields.some((field) => {
        const meta = fields.get(field.path);
        if (!meta?.hasServerCondition) {
            return false;
        }
        if (astMentionsPath(field.conditions.visible, input.path)) {
            return true;
        }
        const serverDeps = Array.isArray(field.props.serverConditionDeps)
            ? field.props.serverConditionDeps
            : [];
        return serverDeps.includes(input.path);
    });

    return {
        items: Array.from(destroyed.values()),
        serverDependent,
    };
}

interface PendingChange {
    field: string;
    impact: DownstreamImpact;
    customMessage: string | null;
    commit: () => void;
    revert?: () => void;
}

export interface UseDownstreamWarningOptions {
    nodes: MaybeRefOrGetter<SchemaNode[]>;
    state: MaybeRefOrGetter<Record<string, unknown>>;
    initialValues?: MaybeRefOrGetter<Record<string, unknown>>;
    touchedByUser?: MaybeRefOrGetter<ReadonlySet<string> | undefined>;
    formDefault?: MaybeRefOrGetter<ClearWhenHidden>;
    config?: MaybeRefOrGetter<Partial<DownstreamWarningConfig> | null | undefined>;
    currentStep?: MaybeRefOrGetter<string | null | undefined>;
    visitedSteps?: MaybeRefOrGetter<ReadonlySet<string> | undefined>;
    variables?: MaybeRefOrGetter<Record<string, unknown>>;
    fieldOverrides?: MaybeRefOrGetter<Record<string, FieldDownstreamWarningConfig | undefined>>;
    evaluateCondition?: ConditionEvaluateDelegate;
    emitEvent?: UxEmitEvent;
}

export interface RequestChangeMeta {
    source?: 'user' | 'program' | 'server' | 'restore';
    revert?: () => void;
}

export interface UseDownstreamWarningReturn {
    pending: ComputedRef<boolean>;
    impact: Readonly<Ref<DeepReadonly<DownstreamImpact> | null>>;
    message: ComputedRef<string | null>;
    maxListed: ComputedRef<number>;
    announcement: Readonly<Ref<string>>;
    requestChange: (
        path: string,
        nextValue: unknown,
        commit: () => void,
        meta?: RequestChangeMeta,
    ) => boolean;
    confirm: () => void;
    cancel: () => void;
}

export function useDownstreamWarning(
    options: UseDownstreamWarningOptions,
): UseDownstreamWarningReturn {
    const pendingChange = shallowRef<PendingChange | null>(null);
    const impact = shallowRef<DownstreamImpact | null>(null);
    const announcement = shallowRef<string>('');

    const resolvedConfig = computed<DownstreamWarningConfig>(() => {
        const raw = toValue(options.config);
        return {
            enabled: raw?.enabled ?? DEFAULT_CONFIG.enabled,
            minAffected: raw?.minAffected ?? DEFAULT_CONFIG.minAffected,
            scope: raw?.scope ?? DEFAULT_CONFIG.scope,
            includeStrippedOnSubmit:
                raw?.includeStrippedOnSubmit ?? DEFAULT_CONFIG.includeStrippedOnSubmit,
            maxListed: raw?.maxListed ?? DEFAULT_CONFIG.maxListed,
        };
    });

    const pending = computed<boolean>(() => pendingChange.value !== null);
    const maxListed = computed<number>(() => resolvedConfig.value.maxListed);
    const message = computed<string | null>(() => {
        const current = pendingChange.value;
        if (!current) {
            return null;
        }
        if (current.customMessage) {
            return current.customMessage;
        }
        const count = current.impact.items.length;
        const noun = count === 1 ? 'answer' : 'answers';
        const scopeLabel =
            resolvedConfig.value.scope === 'later_steps' ? ' in later steps' : '';
        return `Changing this will clear ${count} ${noun}${scopeLabel}.`;
    });

    function requestChange(
        path: string,
        nextValue: unknown,
        commit: () => void,
        meta?: RequestChangeMeta,
    ): boolean {
        // Programmatic updates (lookups, template apply, locale switch) never prompt.
        if (meta?.source && meta.source !== 'user') {
            commit();
            return true;
        }

        const cfg = resolvedConfig.value;
        if (!cfg.enabled) {
            commit();
            return true;
        }

        const fieldOverride = toValue(options.fieldOverrides)?.[path];
        if (fieldOverride && fieldOverride.enabled === false) {
            commit();
            return true;
        }

        const computedImpact = computeDownstreamImpact({
            nodes: toValue(options.nodes),
            state: toValue(options.state),
            initialValues: toValue(options.initialValues),
            touchedByUser: toValue(options.touchedByUser),
            path,
            nextValue,
            formDefault: toValue(options.formDefault),
            config: cfg,
            currentStep: toValue(options.currentStep) ?? null,
            visitedSteps: toValue(options.visitedSteps),
            variables: toValue(options.variables),
            evaluateCondition: options.evaluateCondition,
        });

        if (computedImpact.items.length < cfg.minAffected) {
            commit();
            return true;
        }

        pendingChange.value = {
            field: path,
            impact: computedImpact,
            customMessage: fieldOverride?.message ?? null,
            commit,
            revert: meta?.revert,
        };
        impact.value = computedImpact;
        options.emitEvent?.('downstream-clear-prompted', {
            field: path,
            impact: computedImpact,
        });
        return false;
    }

    function confirm(): void {
        const current = pendingChange.value;
        if (!current) {
            return;
        }
        const clearedPaths = current.impact.items.map((item) => item.path);
        const count = clearedPaths.length;
        pendingChange.value = null;
        impact.value = null;
        current.commit();
        announcement.value = `${count} ${count === 1 ? 'answer' : 'answers'} cleared`;
        options.emitEvent?.('downstream-clear-confirmed', {
            field: current.field,
            cleared: clearedPaths,
        });
    }

    function cancel(): void {
        const current = pendingChange.value;
        if (!current) {
            return;
        }
        pendingChange.value = null;
        impact.value = null;
        current.revert?.();
        options.emitEvent?.('downstream-clear-cancelled', {
            field: current.field,
        });
    }

    return {
        pending,
        impact: readonly(impact),
        message,
        maxListed,
        announcement: readonly(announcement),
        requestChange,
        confirm,
        cancel,
    };
}

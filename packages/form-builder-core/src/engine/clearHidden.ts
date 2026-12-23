import { MULTI_VALUE_COMPONENTS, REPEATER_COMPONENTS } from '../constants';
import type {
    ClearWhenHidden,
    ConditionAst,
    ConditionAstV2,
    ContainerSchemaLike,
    EvaluationContext,
    FieldSchemaLike,
    RepeaterRowScope,
    SchemaNodeLike,
} from '../types';
import { evaluateCondition } from './evaluateCondition';
import {
    cloneValue,
    deepEqual,
    getBlockBuilderKeys,
    getBlockDefinitions,
    getByPath,
    isBlockBuilderNode,
    isPlainObject,
    resolveFieldModelPath,
    setByPathMutable,
} from './path';
import { MAX_STEP_TRANSITIONS, resolveNextStepTransition } from './stepNavigation';

export const MAX_CASCADE_PASSES = 10;

export interface ClearHiddenEntry {
    path: string;
    clearedValue: unknown;
}

export type ConditionEvaluateDelegate = (
    condition: ConditionAst | ConditionAstV2 | null | undefined,
    state: Record<string, unknown>,
    rowScope: RepeaterRowScope | null,
    defaultWhenNull: boolean,
    variables: Record<string, unknown>,
) => boolean;

export interface ClearHiddenOptions {
    formDefault: ClearWhenHidden;
    phase: 'live' | 'submit';
    variables?: Record<string, unknown>;
    evaluationContext?: (
        rowScope: RepeaterRowScope | null,
        state: Record<string, unknown>,
    ) => EvaluationContext;
    evaluateCondition?: ConditionEvaluateDelegate;
}

function evalCondWithOptions(
    condition: ConditionAst | ConditionAstV2 | null | undefined,
    state: Record<string, unknown>,
    rowScope: RepeaterRowScope | null,
    defaultWhenNull: boolean,
    variables: Record<string, unknown>,
    evalOptions: Pick<ClearHiddenOptions, 'evaluationContext' | 'evaluateCondition'>,
): boolean {
    if (!condition) {
        return defaultWhenNull;
    }
    if (evalOptions.evaluateCondition) {
        return evalOptions.evaluateCondition(condition, state, rowScope, defaultWhenNull, variables);
    }
    if (evalOptions.evaluationContext) {
        return evaluateCondition(condition, evalOptions.evaluationContext(rowScope, state));
    }
    return evaluateCondition(condition, state, rowScope, defaultWhenNull, variables);
}

export function getClearedValue(field: FieldSchemaLike): unknown {
    if (MULTI_VALUE_COMPONENTS.has(field.component)) {
        return [];
    }
    if (
        (field.component === 'file' || field.component === 'image') &&
        field.props?.multiple === true
    ) {
        return [];
    }
    return null;
}

export function resolveEffectiveClearWhenHidden(
    field: FieldSchemaLike,
    formDefault: ClearWhenHidden,
): ClearWhenHidden {
    return field.clearWhenHidden ?? formDefault;
}

function shouldClearField(
    policy: ClearWhenHidden,
    containerVisible: boolean,
    fieldVisible: boolean,
    phase: 'live' | 'submit',
): boolean {
    if (fieldVisible) {
        return false;
    }

    switch (policy) {
        case 'never':
            return false;
        case 'on_hidden':
            return true;
        case 'on_hidden_container':
            return phase === 'submit' || !containerVisible;
        case 'on_submit':
            return phase === 'submit';
    }
}

function collectStepContainersForReplay(nodes: SchemaNodeLike[]): ContainerSchemaLike[] {
    const steps: ContainerSchemaLike[] = [];

    const walk = (list: SchemaNodeLike[]): void => {
        for (const node of list) {
            if (node.nodeType !== 'container') {
                continue;
            }
            if (node.component === 'step') {
                steps.push(node);
                continue;
            }
            if (REPEATER_COMPONENTS.has(node.component) || isBlockBuilderNode(node)) {
                continue;
            }
            walk(node.children);
        }
    };

    walk(nodes);
    return steps;
}

function computeSkippedStepNames(
    nodes: SchemaNodeLike[],
    state: Record<string, unknown>,
    variables: Record<string, unknown>,
    evalOptions: Pick<ClearHiddenOptions, 'evaluationContext' | 'evaluateCondition'>,
): ReadonlySet<string> {
    const allSteps = collectStepContainersForReplay(nodes);
    if (allSteps.length === 0) {
        return new Set();
    }

    const visibleSteps = allSteps.filter((step) =>
        evalCondWithOptions(step.conditions.visible, state, null, true, variables, evalOptions),
    );
    if (visibleSteps.length === 0) {
        return new Set(allSteps.map((step) => step.name));
    }

    const first = visibleSteps[0];
    if (!first) {
        return new Set();
    }

    const reachable = new Set<string>([first.name]);
    const history: string[] = [first.name];
    let current: ContainerSchemaLike = first;
    const maxHops = Math.min(visibleSteps.length, MAX_STEP_TRANSITIONS);
    const stepTransitionOptions =
        evalOptions.evaluationContext || evalOptions.evaluateCondition
            ? {
                  ...(evalOptions.evaluateCondition
                      ? { evaluateCondition: evalOptions.evaluateCondition }
                      : {}),
                  ...(evalOptions.evaluationContext
                      ? {
                            evaluationContext: (scope?: RepeaterRowScope | null) =>
                                evalOptions.evaluationContext!(scope ?? null, state),
                        }
                      : {}),
              }
            : undefined;

    for (let hop = 0; hop < maxHops; hop += 1) {
        const transition = resolveNextStepTransition(
            current,
            visibleSteps,
            history,
            state,
            variables,
            stepTransitionOptions,
        );
        if (transition.kind === 'end_early' || transition.kind === 'complete') {
            break;
        }
        const nextStep = visibleSteps.find((step) => step.name === transition.target);
        if (!nextStep || reachable.has(nextStep.name)) {
            break;
        }
        reachable.add(nextStep.name);
        history.push(nextStep.name);
        current = nextStep;
    }

    const skipped = new Set<string>();
    for (const step of visibleSteps) {
        if (!reachable.has(step.name)) {
            skipped.add(step.name);
        }
    }
    return skipped;
}

/**
 * Computes concrete field paths that should be cleared under the active `clearWhenHidden` policy.
 * Walks containers recursively (including repeater row frames, block_builder items, and skipped steps on submit).
 */
export function collectHiddenFieldsToClear(
    nodes: SchemaNodeLike[],
    state: Record<string, unknown>,
    options: ClearHiddenOptions,
): ClearHiddenEntry[] {
    const entries: ClearHiddenEntry[] = [];
    const variables = options.variables ?? {};
    const skippedSteps =
        options.phase === 'submit'
            ? computeSkippedStepNames(nodes, state, variables, options)
            : null;

    const walk = (
        list: SchemaNodeLike[],
        containerVisible: boolean,
        rowScope: RepeaterRowScope | null,
    ): void => {
        for (const node of list) {
            if (node.nodeType === 'display') {
                continue;
            }

            if (node.nodeType === 'container') {
                const ownVisible = evalCondWithOptions(
                    node.conditions.visible,
                    state,
                    rowScope,
                    true,
                    variables,
                    options,
                );
                const skippedByBranch =
                    node.component === 'step' &&
                    skippedSteps !== null &&
                    skippedSteps.has(node.name);
                const effectiveVisible = containerVisible && ownVisible && !skippedByBranch;
                const containerPath = rowScope
                    ? resolveFieldModelPath(node.path, rowScope)
                    : node.path;

                if (REPEATER_COMPONENTS.has(node.component)) {
                    const rows = getByPath(state, containerPath, null);
                    if (!effectiveVisible) {
                        // Treat hidden repeater container as cleared according to policy
                        if (
                            options.phase === 'submit' ||
                            options.formDefault === 'on_hidden' ||
                            options.formDefault === 'on_hidden_container'
                        ) {
                            entries.push({ path: containerPath, clearedValue: [] });
                        }
                        continue;
                    }
                    if (Array.isArray(rows)) {
                        rows.forEach((rawRow, idx) => {
                            if (!isPlainObject(rawRow)) {
                                return;
                            }
                            const nextScope: RepeaterRowScope = {
                                path: `${containerPath}.${idx}`,
                                index: idx,
                                row: rawRow,
                                parent: rowScope,
                            };
                            walk(node.children, effectiveVisible, nextScope);
                        });
                    }
                    continue;
                }

                if (isBlockBuilderNode(node)) {
                    const rows = getByPath(state, containerPath, null);
                    if (!effectiveVisible) {
                        if (
                            options.phase === 'submit' ||
                            options.formDefault === 'on_hidden' ||
                            options.formDefault === 'on_hidden_container'
                        ) {
                            entries.push({ path: containerPath, clearedValue: [] });
                        }
                        continue;
                    }
                    if (Array.isArray(rows)) {
                        const { typeKey, dataKey } = getBlockBuilderKeys(node);
                        const blockMap = new Map(
                            getBlockDefinitions(node).map((def) => [def.type, def]),
                        );
                        rows.forEach((rawItem, idx) => {
                            if (!isPlainObject(rawItem)) {
                                return;
                            }
                            const blockType = rawItem[typeKey];
                            if (typeof blockType !== 'string') {
                                return;
                            }
                            const blockDef = blockMap.get(blockType);
                            if (!blockDef) {
                                return;
                            }
                            const blockVisible = evalCondWithOptions(
                                blockDef.conditions.visible,
                                state,
                                rowScope,
                                true,
                                variables,
                                options,
                            );
                            const rawData = rawItem[dataKey];
                            const itemData = isPlainObject(rawData) ? rawData : {};
                            const nextScope: RepeaterRowScope = {
                                path: `${containerPath}.${idx}.${dataKey}`,
                                index: idx,
                                row: itemData,
                                parent: rowScope,
                            };
                            walk(blockDef.children, effectiveVisible && blockVisible, nextScope);
                        });
                    }
                    continue;
                }

                walk(node.children, effectiveVisible, rowScope);
                continue;
            }

            // Field node
            const concretePath = resolveFieldModelPath(node.path, rowScope);

            const ownVisible = evalCondWithOptions(
                node.conditions.visible,
                state,
                rowScope,
                true,
                variables,
                options,
            );
            const effectiveVisible = containerVisible && ownVisible;
            const policy = resolveEffectiveClearWhenHidden(node, options.formDefault);

            if (shouldClearField(policy, containerVisible, effectiveVisible, options.phase)) {
                entries.push({
                    path: concretePath,
                    clearedValue: getClearedValue(node),
                });
            }
        }
    };

    walk(nodes, true, null);
    return entries;
}

/**
 * Returns a cloned snapshot with `clearWhenHidden` applied (used on submit/validate transforms
 * so `on_submit` never wipes the user's in-memory inputs).
 */
export function applyClearHiddenToSnapshot(
    nodes: SchemaNodeLike[],
    state: Record<string, unknown>,
    formDefault: ClearWhenHidden,
    variables?: Record<string, unknown>,
    evalOptions?: Pick<ClearHiddenOptions, 'evaluationContext' | 'evaluateCondition'>,
): Record<string, unknown> {
    const snapshot = cloneValue(state);

    for (let pass = 0; pass < MAX_CASCADE_PASSES; pass += 1) {
        const toClear = collectHiddenFieldsToClear(nodes, snapshot, {
            formDefault,
            phase: 'submit',
            variables,
            ...(evalOptions ?? {}),
        });

        let changed = false;
        for (const entry of toClear) {
            if (!deepEqual(getByPath(snapshot, entry.path), entry.clearedValue)) {
                setByPathMutable(snapshot, entry.path, cloneValue(entry.clearedValue));
                changed = true;
            }
        }

        if (!changed) {
            break;
        }
    }

    return snapshot;
}

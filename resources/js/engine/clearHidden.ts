import { MULTI_VALUE_COMPONENTS, REPEATER_COMPONENTS } from '../registry/constants';
import type {
    ClearWhenHidden,
    FieldSchema,
    RepeaterRowScope,
    SchemaNode,
} from '../types';
import { evaluateCondition } from './evaluateCondition';
import {
    cloneValue,
    deepEqual,
    getByPath,
    isPlainObject,
    resolveFieldModelPath,
    setByPathMutable,
} from './path';

export const MAX_CASCADE_PASSES = 10;

export interface ClearHiddenEntry {
    path: string;
    clearedValue: unknown;
}

export interface ClearHiddenOptions {
    formDefault: ClearWhenHidden;
    phase: 'live' | 'submit';
    variables?: Record<string, unknown>;
}

export function getClearedValue(field: FieldSchema): unknown {
    if (MULTI_VALUE_COMPONENTS.has(field.component)) {
        return [];
    }
    if (
        (field.component === 'file' || field.component === 'image') &&
        field.props.multiple === true
    ) {
        return [];
    }
    return null;
}

export function resolveEffectiveClearWhenHidden(
    field: FieldSchema,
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

/**
 * Computes concrete field paths that should be cleared under the active `clearWhenHidden` policy.
 * Walks containers recursively (including repeater row frames for `$.` and `../` conditions).
 */
export function collectHiddenFieldsToClear(
    nodes: SchemaNode[],
    state: Record<string, unknown>,
    options: ClearHiddenOptions,
): ClearHiddenEntry[] {
    const entries: ClearHiddenEntry[] = [];
    const variables = options.variables ?? {};

    const walk = (
        list: SchemaNode[],
        containerVisible: boolean,
        rowScope: RepeaterRowScope | null,
    ): void => {
        for (const node of list) {
            if (node.nodeType === 'display') {
                continue;
            }

            if (node.nodeType === 'container') {
                const ownVisible = evaluateCondition(
                    node.conditions.visible,
                    state,
                    rowScope,
                    true,
                    variables,
                );
                const effectiveVisible = containerVisible && ownVisible;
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

                walk(node.children, effectiveVisible, rowScope);
                continue;
            }

            // Field node
            const concretePath = resolveFieldModelPath(node.path, rowScope);

            const ownVisible = evaluateCondition(
                node.conditions.visible,
                state,
                rowScope,
                true,
                variables,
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
    nodes: SchemaNode[],
    state: Record<string, unknown>,
    formDefault: ClearWhenHidden,
    variables?: Record<string, unknown>,
): Record<string, unknown> {
    const snapshot = cloneValue(state);

    for (let pass = 0; pass < MAX_CASCADE_PASSES; pass += 1) {
        const toClear = collectHiddenFieldsToClear(nodes, snapshot, {
            formDefault,
            phase: 'submit',
            variables,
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

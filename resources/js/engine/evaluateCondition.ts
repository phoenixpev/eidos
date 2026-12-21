import { MAX_REGEX_LENGTH, MAX_REGEX_SUBJECT_LENGTH } from '../registry/constants';
import type { ConditionAst, ConditionLeaf, RepeaterRowScope } from '../types';
import { getByPath, isSafeKey } from './path';

const ISO_DATE_RE = /^\d{4}-\d{2}-\d{2}$/;
const VARIABLE_REF_RE = /^\$([A-Za-z_][A-Za-z0-9_]*)$/;

function readVariable(variables: Record<string, unknown>, name: string): unknown {
    if (!isSafeKey(name) || !Object.prototype.hasOwnProperty.call(variables, name)) {
        return null;
    }
    const value = variables[name];
    return value === undefined ? null : value;
}

function normalizeNullish(value: unknown): unknown {
    return value === undefined ? null : value;
}

export function valuesEqual(a: unknown, b: unknown): boolean {
    const left = normalizeNullish(a);
    const right = normalizeNullish(b);

    if (typeof left === 'number' && typeof right === 'number') {
        return Number.isFinite(left) && Number.isFinite(right) && left === right;
    }

    return left === right;
}

export function isEmptyValue(value: unknown): boolean {
    if (value === null || value === undefined) {
        return true;
    }
    if (typeof value === 'string') {
        return value.trim() === '';
    }
    if (Array.isArray(value)) {
        return value.length === 0;
    }
    return false;
}

function isTrueValue(value: unknown): boolean {
    return value === true || value === 1 || value === '1' || value === 'true';
}

function isFalseValue(value: unknown): boolean {
    return (
        value === false ||
        value === 0 ||
        value === '0' ||
        value === 'false' ||
        value === null ||
        value === undefined
    );
}

function toFiniteNumber(value: unknown): number | null {
    if (typeof value === 'number') {
        return Number.isFinite(value) ? value : null;
    }
    if (typeof value === 'string') {
        const trimmed = value.trim();
        if (trimmed === '') {
            return null;
        }
        const parsed = Number(trimmed);
        return Number.isFinite(parsed) ? parsed : null;
    }
    return null;
}

function compareOrdered(
    left: unknown,
    right: unknown,
    comparator: (a: number | string, b: number | string) => boolean,
): boolean {
    const leftNum = toFiniteNumber(left);
    const rightNum = toFiniteNumber(right);

    if (leftNum !== null && rightNum !== null) {
        return comparator(leftNum, rightNum);
    }

    if (
        typeof left === 'string' &&
        typeof right === 'string' &&
        ISO_DATE_RE.test(left) &&
        ISO_DATE_RE.test(right)
    ) {
        return comparator(left, right);
    }

    return false;
}

function containsValue(fieldValue: unknown, target: unknown): boolean {
    if (Array.isArray(fieldValue)) {
        return fieldValue.some((item) => valuesEqual(item, target));
    }
    if (typeof fieldValue === 'string' && typeof target === 'string') {
        return fieldValue.includes(target);
    }
    return false;
}

function inArray(fieldValue: unknown, target: unknown): boolean {
    if (!Array.isArray(target) || Array.isArray(fieldValue)) {
        return false;
    }
    return target.some((item) => valuesEqual(fieldValue, item));
}

function evaluateLeaf(
    leaf: ConditionLeaf,
    state: Record<string, unknown>,
    rowScope: RepeaterRowScope | null,
    variables: Record<string, unknown>,
): boolean {
    const varMatch = VARIABLE_REF_RE.exec(leaf.field);
    const fieldValue =
        varMatch && varMatch[1] !== undefined
            ? readVariable(variables, varMatch[1])
            : getByPath(state, leaf.field, rowScope);
    const target = leaf.value;

    switch (leaf.op) {
        case 'equals':
            return valuesEqual(fieldValue, target);
        case 'not_equals':
            return !valuesEqual(fieldValue, target);
        case 'in':
            return inArray(fieldValue, target);
        case 'not_in':
            return !inArray(fieldValue, target);
        case 'gt':
            return compareOrdered(fieldValue, target, (a, b) => a > b);
        case 'gte':
            return compareOrdered(fieldValue, target, (a, b) => a >= b);
        case 'lt':
            return compareOrdered(fieldValue, target, (a, b) => a < b);
        case 'lte':
            return compareOrdered(fieldValue, target, (a, b) => a <= b);
        case 'filled':
            return !isEmptyValue(fieldValue);
        case 'empty':
            return isEmptyValue(fieldValue);
        case 'is_true':
            return isTrueValue(fieldValue);
        case 'is_false':
            return isFalseValue(fieldValue);
        case 'contains':
            return containsValue(fieldValue, target);
        case 'not_contains':
            return !containsValue(fieldValue, target);
        case 'starts_with':
            return (
                typeof fieldValue === 'string' &&
                typeof target === 'string' &&
                fieldValue.startsWith(target)
            );
        case 'ends_with':
            return (
                typeof fieldValue === 'string' &&
                typeof target === 'string' &&
                fieldValue.endsWith(target)
            );
        case 'regex':
            if (
                typeof fieldValue !== 'string' ||
                typeof target !== 'string' ||
                target.length > MAX_REGEX_LENGTH ||
                fieldValue.length > MAX_REGEX_SUBJECT_LENGTH
            ) {
                return false;
            }
            try {
                return new RegExp(target, 'u').test(fieldValue);
            } catch {
                return false;
            }
        default:
            return false;
    }
}

/**
 * Evaluates a Condition AST node against form `state`, optional repeater `rowScope`,
 * and optional computed `variables` (for `$varName` references).
 * Parity-locked with PHP `Eidos\Forms\Conditions\ConditionEvaluator` (Spec §6.1, Addendum §3.1.6).
 */
export function evaluateCondition(
    condition: ConditionAst | null | undefined,
    state: Record<string, unknown>,
    rowScope: RepeaterRowScope | null = null,
    defaultWhenNull = true,
    variables: Record<string, unknown> = {},
): boolean {
    if (!condition) {
        return defaultWhenNull;
    }

    if ('and' in condition) {
        return condition.and.every((child) =>
            evaluateCondition(child, state, rowScope, true, variables),
        );
    }

    if ('or' in condition) {
        return condition.or.some((child) =>
            evaluateCondition(child, state, rowScope, false, variables),
        );
    }

    if ('not' in condition) {
        return !evaluateCondition(condition.not, state, rowScope, true, variables);
    }

    return evaluateLeaf(condition, state, rowScope, variables);
}

export function collectConditionDependencies(condition: ConditionAst | null | undefined): string[] {
    if (!condition) {
        return [];
    }

    const deps = new Set<string>();

    const walk = (node: ConditionAst): void => {
        if ('and' in node) {
            node.and.forEach(walk);
            return;
        }
        if ('or' in node) {
            node.or.forEach(walk);
            return;
        }
        if ('not' in node) {
            walk(node.not);
            return;
        }
        if (node.field) {
            deps.add(node.field);
        }
    };

    walk(condition);
    return Array.from(deps);
}

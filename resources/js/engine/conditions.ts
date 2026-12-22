import type {
    ComparisonOp,
    ConditionAstV2,
    EvaluateConditionV2Options,
    EvaluationContext,
    EvaluationScope,
} from '../types/engine';
import {
    compareTemporal,
    epochMsToLocalParts,
    isRelativeDate,
    resolveDateOperand,
    todayInTimezone,
    toDate,
} from './dates';
import { canonicalNumberToString } from './numbers';
import { readPathValue, resolveQuantifierTarget } from './paths';
import { testPortableRegex } from './regex';
import {
    codePointLength,
    eq,
    isBlank,
    isEmptyMap,
    isListLike,
    isPlainMap,
    toBool,
    toNumber,
} from './values';

function compareNumbers(a: number, b: number, cmp: ComparisonOp): boolean {
    switch (cmp) {
        case 'equals':
            return a === b;
        case 'not_equals':
            return a !== b;
        case 'gt':
            return a > b;
        case 'gte':
            return a >= b;
        case 'lt':
            return a < b;
        case 'lte':
            return a <= b;
    }
}

function scalarOperandToString(value: unknown): string | null {
    if (typeof value === 'string') {
        return value;
    }
    if (typeof value === 'number') {
        return Number.isFinite(value) ? canonicalNumberToString(value) : null;
    }
    if (typeof value === 'boolean') {
        return value ? 'true' : 'false';
    }
    return null;
}

function evalContains(fieldValue: unknown, operand: unknown, ci: boolean): boolean {
    if (isListLike(fieldValue)) {
        const list = Array.isArray(fieldValue) ? fieldValue : [];
        return list.some((item) => eq(item, operand, ci));
    }

    if (typeof fieldValue === 'string') {
        const needle = scalarOperandToString(operand);
        if (needle === null) {
            return false;
        }
        return ci
            ? fieldValue.toLowerCase().includes(needle.toLowerCase())
            : fieldValue.includes(needle);
    }

    return false;
}

function evalOrdered(
    fieldValue: unknown,
    operand: unknown,
    op: 'gt' | 'gte' | 'lt' | 'lte',
    timezone: string,
): boolean {
    const leftNum = toNumber(fieldValue);
    const rightNum = toNumber(operand);
    if (leftNum !== null && rightNum !== null) {
        return compareNumbers(leftNum, rightNum, op);
    }

    const leftDate = toDate(fieldValue, timezone);
    const rightDate = toDate(operand, timezone);
    if (leftDate !== null && rightDate !== null) {
        const cmp = compareTemporal(leftDate, rightDate, timezone);
        if (cmp === null) {
            return false;
        }
        return compareNumbers(cmp, 0, op);
    }

    return false;
}

function evalDateComparison(
    fieldValue: unknown,
    operand: unknown,
    isFieldOperand: boolean,
    op: 'before' | 'after' | 'on_or_before' | 'on_or_after',
    nowMs: number,
    timezone: string,
): boolean {
    const left = toDate(fieldValue, timezone);
    const right = isFieldOperand
        ? toDate(operand, timezone)
        : resolveDateOperand(operand, nowMs, timezone);
    if (left === null || right === null) {
        return false;
    }
    const cmp = compareTemporal(left, right, timezone);
    if (cmp === null) {
        return false;
    }
    switch (op) {
        case 'before':
            return cmp < 0;
        case 'after':
            return cmp > 0;
        case 'on_or_before':
            return cmp <= 0;
        case 'on_or_after':
            return cmp >= 0;
    }
}

function evalWindow(
    fieldValue: unknown,
    rawDays: unknown,
    direction: 'last' | 'next',
    nowMs: number,
    timezone: string,
): boolean {
    const days = toNumber(rawDays);
    if (days === null || !Number.isInteger(days) || days < 0) {
        return false;
    }
    const parsed = toDate(fieldValue, timezone);
    if (parsed === null || parsed.kind === 'time') {
        return false;
    }
    const fieldDays =
        parsed.kind === 'date'
            ? parsed.epochDays
            : epochMsToLocalParts(parsed.epochMs, timezone).epochDays;
    const todayDays = todayInTimezone(nowMs, timezone).epochDays;

    if (direction === 'last') {
        return fieldDays >= todayDays - days && fieldDays <= todayDays;
    }
    return fieldDays >= todayDays && fieldDays <= todayDays + days;
}

function evalBetween(
    fieldValue: unknown,
    bounds: unknown,
    nowMs: number,
    timezone: string,
): boolean {
    if (!Array.isArray(bounds) || bounds.length !== 2) {
        return false;
    }
    const rawLo: unknown = bounds[0];
    const rawHi: unknown = bounds[1];

    // Numeric mode if field and every non-null bound are numeric.
    const fieldNum = toNumber(fieldValue);
    if (fieldNum !== null) {
        const loNum = rawLo === null ? null : toNumber(rawLo);
        const hiNum = rawHi === null ? null : toNumber(rawHi);
        const loOk = rawLo === null || loNum !== null;
        const hiOk = rawHi === null || hiNum !== null;
        if (loOk && hiOk) {
            if (loNum !== null && hiNum !== null && loNum > hiNum) {
                return false;
            }
            if (loNum !== null && fieldNum < loNum) {
                return false;
            }
            if (hiNum !== null && fieldNum > hiNum) {
                return false;
            }
            return true;
        }
    }

    // Date mode if field and every non-null bound are valid date operands.
    const fieldDate = toDate(fieldValue, timezone);
    if (fieldDate !== null) {
        const loDate = rawLo === null ? null : resolveDateOperand(rawLo, nowMs, timezone);
        const hiDate = rawHi === null ? null : resolveDateOperand(rawHi, nowMs, timezone);
        const loOk = rawLo === null || loDate !== null;
        const hiOk = rawHi === null || hiDate !== null;
        if (loOk && hiOk) {
            if (loDate !== null && hiDate !== null) {
                const boundsCmp = compareTemporal(loDate, hiDate, timezone);
                if (boundsCmp === null || boundsCmp > 0) {
                    return false;
                }
            }
            if (loDate !== null) {
                const loCmp = compareTemporal(fieldDate, loDate, timezone);
                if (loCmp === null || loCmp < 0) {
                    return false;
                }
            }
            if (hiDate !== null) {
                const hiCmp = compareTemporal(fieldDate, hiDate, timezone);
                if (hiCmp === null || hiCmp > 0) {
                    return false;
                }
            }
            return true;
        }
    }

    return false;
}

function getValueLength(value: unknown): number | null {
    if (value === null || value === undefined) {
        return 0;
    }
    if (typeof value === 'string') {
        return codePointLength(value);
    }
    if (Array.isArray(value)) {
        return value.length;
    }
    if (isPlainMap(value)) {
        return Object.keys(value).length;
    }
    // E10 §2: number / boolean -> operator returns false
    return null;
}

function toRecord(value: unknown): Record<string, unknown> | null {
    return typeof value === 'object' && value !== null && !Array.isArray(value)
        ? (value as Record<string, unknown>)
        : null;
}

function evalNode(
    ast: unknown,
    ctx: EvaluationContext,
    scope: EvaluationScope | undefined,
    nowMs: number,
    options?: EvaluateConditionV2Options,
): boolean {
    const record = toRecord(ast);
    if (record === null) {
        return false;
    }
    const op = record.op;

    if (typeof op !== 'string') {
        return false;
    }

    switch (op) {
        case 'and': {
            if (!Array.isArray(record.rules)) {
                return false;
            }
            for (const rule of record.rules) {
                if (!evalNode(rule, ctx, scope, nowMs, options)) {
                    return false;
                }
            }
            return true;
        }

        case 'or': {
            if (!Array.isArray(record.rules)) {
                return false;
            }
            for (const rule of record.rules) {
                if (evalNode(rule, ctx, scope, nowMs, options)) {
                    return true;
                }
            }
            return false;
        }

        case 'not': {
            if (toRecord(record.rule) === null) {
                return false;
            }
            return !evalNode(record.rule, ctx, scope, nowMs, options);
        }

        case 'const':
            return Boolean(record.value);

        case 'server': {
            const key = record.key;
            if (typeof key !== 'string') {
                return false;
            }
            if (scope !== undefined) {
                const scopedKey = `${key}@${scope.rowPath}`;
                if (Object.prototype.hasOwnProperty.call(ctx.serverFlags, scopedKey)) {
                    return Boolean(ctx.serverFlags[scopedKey]);
                }
            }
            if (Object.prototype.hasOwnProperty.call(ctx.serverFlags, key)) {
                return Boolean(ctx.serverFlags[key]);
            }
            return false;
        }

        case 'any': {
            const field = record.field;
            const where = record.where;
            if (typeof field !== 'string' || toRecord(where) === null) {
                return false;
            }
            const target = resolveQuantifierTarget(field, ctx, scope);
            if (target === null) {
                return false;
            }
            for (let i = 0; i < target.rows.length; i += 1) {
                const childScope: EvaluationScope = {
                    rowPath: `${target.concretePath}.${i}`,
                    index: i,
                    parent: scope,
                };
                if (evalNode(where, ctx, childScope, nowMs, options)) {
                    return true;
                }
            }
            return false;
        }

        case 'all': {
            const field = record.field;
            const where = record.where;
            if (typeof field !== 'string' || toRecord(where) === null) {
                return false;
            }
            const target = resolveQuantifierTarget(field, ctx, scope);
            // Vacuous truth on empty/null/non-list repeater (E10 §1).
            if (target === null) {
                return true;
            }
            for (let i = 0; i < target.rows.length; i += 1) {
                const childScope: EvaluationScope = {
                    rowPath: `${target.concretePath}.${i}`,
                    index: i,
                    parent: scope,
                };
                if (!evalNode(where, ctx, childScope, nowMs, options)) {
                    return false;
                }
            }
            return true;
        }

        case 'none': {
            const field = record.field;
            const where = record.where;
            if (typeof field !== 'string' || toRecord(where) === null) {
                return false;
            }
            const target = resolveQuantifierTarget(field, ctx, scope);
            // Vacuous truth on empty/null/non-list repeater (E10 §1).
            if (target === null) {
                return true;
            }
            for (let i = 0; i < target.rows.length; i += 1) {
                const childScope: EvaluationScope = {
                    rowPath: `${target.concretePath}.${i}`,
                    index: i,
                    parent: scope,
                };
                if (evalNode(where, ctx, childScope, nowMs, options)) {
                    return false;
                }
            }
            return true;
        }

        case 'count': {
            const field = record.field;
            const cmp = record.cmp;
            if (typeof field !== 'string' || typeof cmp !== 'string') {
                return false;
            }
            const target = resolveQuantifierTarget(field, ctx, scope);
            let matchCount = 0;
            if (target !== null) {
                if (toRecord(record.where) !== null) {
                    for (let i = 0; i < target.rows.length; i += 1) {
                        const childScope: EvaluationScope = {
                            rowPath: `${target.concretePath}.${i}`,
                            index: i,
                            parent: scope,
                        };
                        if (evalNode(record.where, ctx, childScope, nowMs, options)) {
                            matchCount += 1;
                        }
                    }
                } else {
                    matchCount = target.rows.length;
                }
            }

            if (cmp === 'between') {
                const bounds = record.value;
                if (!Array.isArray(bounds) || bounds.length !== 2) {
                    return false;
                }
                const rawLo: unknown = bounds[0];
                const rawHi: unknown = bounds[1];
                const lo = rawLo === null ? null : toNumber(rawLo);
                const hi = rawHi === null ? null : toNumber(rawHi);
                if ((rawLo !== null && lo === null) || (rawHi !== null && hi === null)) {
                    return false;
                }
                if (lo !== null && hi !== null && lo > hi) {
                    return false;
                }
                if (lo !== null && matchCount < lo) {
                    return false;
                }
                if (hi !== null && matchCount > hi) {
                    return false;
                }
                return true;
            }

            if (
                cmp !== 'equals' &&
                cmp !== 'not_equals' &&
                cmp !== 'gt' &&
                cmp !== 'gte' &&
                cmp !== 'lt' &&
                cmp !== 'lte'
            ) {
                return false;
            }

            const rawTarget =
                typeof record.valueField === 'string'
                    ? readPathValue(record.valueField, ctx, scope)
                    : record.value;
            const targetNum = toNumber(rawTarget);
            if (targetNum === null) {
                return false;
            }
            return compareNumbers(matchCount, targetNum, cmp);
        }

        default:
            break;
    }

    const field = record.field;
    if (typeof field !== 'string') {
        options?.onUnknownOperator?.(op);
        return false;
    }

    const fieldValue = readPathValue(field, ctx, scope);
    const hasValueField = typeof record.valueField === 'string';
    const operand: unknown = hasValueField
        ? readPathValue(record.valueField as string, ctx, scope)
        : record.value;
    const ci = Boolean(record.ci);
    const timezone = ctx.engine.timezone;

    switch (op) {
        case 'equals':
            return eq(fieldValue, operand, ci);

        case 'not_equals':
            return !eq(fieldValue, operand, ci);

        case 'gt':
        case 'gte':
        case 'lt':
        case 'lte':
            return evalOrdered(fieldValue, operand, op, timezone);

        case 'in': {
            if (!Array.isArray(record.value) && !isEmptyMap(record.value)) {
                return false;
            }
            if (Array.isArray(fieldValue) || isPlainMap(fieldValue)) {
                return false;
            }
            const list = Array.isArray(record.value) ? record.value : [];
            return list.some((item) => eq(fieldValue, item, ci));
        }

        case 'not_in': {
            if (!Array.isArray(record.value) && !isEmptyMap(record.value)) {
                return false;
            }
            if (Array.isArray(fieldValue) || isPlainMap(fieldValue)) {
                return true;
            }
            const list = Array.isArray(record.value) ? record.value : [];
            return !list.some((item) => eq(fieldValue, item, ci));
        }

        case 'contains':
            return evalContains(fieldValue, operand, ci);

        case 'not_contains':
            return !evalContains(fieldValue, operand, ci);

        case 'starts_with': {
            if (typeof fieldValue !== 'string') {
                return false;
            }
            const prefix = scalarOperandToString(operand);
            if (prefix === null) {
                return false;
            }
            return ci
                ? fieldValue.toLowerCase().startsWith(prefix.toLowerCase())
                : fieldValue.startsWith(prefix);
        }

        case 'ends_with': {
            if (typeof fieldValue !== 'string') {
                return false;
            }
            const suffix = scalarOperandToString(operand);
            if (suffix === null) {
                return false;
            }
            return ci
                ? fieldValue.toLowerCase().endsWith(suffix.toLowerCase())
                : fieldValue.endsWith(suffix);
        }

        case 'regex': {
            if (typeof fieldValue !== 'string' || typeof record.value !== 'string') {
                return false;
            }
            const rawFlags = record.flags;
            if (rawFlags !== undefined && rawFlags !== 'i') {
                return false;
            }
            return testPortableRegex(record.value, fieldValue, rawFlags);
        }

        case 'filled':
            return !isBlank(fieldValue);

        case 'empty':
            return isBlank(fieldValue);

        case 'is_true':
            return toBool(fieldValue) === true;

        case 'is_false':
            return toBool(fieldValue) === false;

        case 'before':
        case 'after':
        case 'on_or_before':
        case 'on_or_after':
            return evalDateComparison(fieldValue, operand, hasValueField, op, nowMs, timezone);

        case 'within_last_days':
            return evalWindow(fieldValue, record.value, 'last', nowMs, timezone);

        case 'within_next_days':
            return evalWindow(fieldValue, record.value, 'next', nowMs, timezone);

        case 'between':
            return evalBetween(fieldValue, record.value, nowMs, timezone);

        case 'length_eq':
        case 'length_gt':
        case 'length_gte':
        case 'length_lt':
        case 'length_lte': {
            const len = getValueLength(fieldValue);
            const targetLen = toNumber(operand);
            if (len === null || targetLen === null) {
                return false;
            }
            const cmp: ComparisonOp =
                op === 'length_eq'
                    ? 'equals'
                    : op === 'length_gt'
                      ? 'gt'
                      : op === 'length_gte'
                        ? 'gte'
                        : op === 'length_lt'
                          ? 'lt'
                          : 'lte';
            return compareNumbers(len, targetLen, cmp);
        }

        default:
            options?.onUnknownOperator?.(op);
            return false;
    }
}

/**
 * Evaluates a normative Engine v2 ConditionAst against `EvaluationContext`.
 * Never throws at runtime (E10 §0.10).
 */
export function evaluateConditionV2(
    ast: ConditionAstV2 | null | undefined,
    ctx: EvaluationContext,
    options?: EvaluateConditionV2Options,
): boolean {
    if (!ast) {
        return true;
    }
    try {
        return evalNode(ast, ctx, ctx.scope, ctx.engine.now(), options);
    } catch {
        return false;
    }
}

/**
 * Collects all field/variable template paths referenced by a ConditionAstV2,
 * including quantifier fields, `where` nested paths, and `valueField` references.
 */
export function collectConditionV2Dependencies(
    ast: ConditionAstV2 | null | undefined,
): string[] {
    if (!ast) {
        return [];
    }

    const deps = new Set<string>();

    const walk = (node: unknown, rowPrefix: string | null): void => {
        const record = toRecord(node);
        if (record === null) {
            return;
        }
        const op = record.op;

        if (op === 'and' || op === 'or') {
            if (Array.isArray(record.rules)) {
                for (const rule of record.rules) {
                    walk(rule, rowPrefix);
                }
            }
            return;
        }

        if (op === 'not') {
            walk(record.rule, rowPrefix);
            return;
        }

        if (op === 'const' || op === 'server') {
            return;
        }

        const resolveTemplate = (raw: string): string => {
            if (raw.startsWith('$context.') || raw.startsWith('$user.') || raw === '$index') {
                return raw;
            }
            if (raw.startsWith('$') && !raw.startsWith('$.')) {
                return raw;
            }
            if (raw.startsWith('$.') && rowPrefix !== null) {
                return `${rowPrefix}.*.${raw.slice(2)}`;
            }
            if (raw.startsWith('../') && rowPrefix !== null) {
                let remaining = raw;
                let prefixParts = rowPrefix.split('.').filter((part) => part !== '*');
                while (remaining.startsWith('../')) {
                    remaining = remaining.slice(3);
                    if (prefixParts.length > 0) {
                        prefixParts = prefixParts.slice(0, -1);
                    }
                }
                return prefixParts.length > 0
                    ? `${prefixParts.join('.*.')}.${remaining}`
                    : remaining;
            }
            return raw;
        };

        if (typeof record.field === 'string' && record.field !== '') {
            const fieldTemplate = resolveTemplate(record.field);
            deps.add(fieldTemplate);

            if (op === 'any' || op === 'all' || op === 'none' || op === 'count') {
                if (typeof record.valueField === 'string' && record.valueField !== '') {
                    deps.add(resolveTemplate(record.valueField));
                }
                if (toRecord(record.where) !== null) {
                    walk(record.where, fieldTemplate);
                }
                return;
            }
        }

        if (typeof record.valueField === 'string' && record.valueField !== '') {
            deps.add(resolveTemplate(record.valueField));
        }
    };

    walk(ast, null);
    return Array.from(deps);
}

/**
 * Returns true if the AST depends on the clock (`RelativeDate`, `within_last_days`, or `within_next_days`),
 * so `useConditions` can schedule a midnight rollover re-evaluation timer (E10 §2).
 */
export function conditionHasRelativeDate(ast: unknown): boolean {
    const record = toRecord(ast);
    if (record === null) {
        return false;
    }
    const op = record.op;

    if (op === 'and' || op === 'or') {
        return (
            Array.isArray(record.rules) &&
            record.rules.some((rule) => conditionHasRelativeDate(rule))
        );
    }

    if (op === 'not') {
        return conditionHasRelativeDate(record.rule);
    }

    if (op === 'any' || op === 'all' || op === 'none' || op === 'count') {
        return conditionHasRelativeDate(record.where);
    }

    if (op === 'within_last_days' || op === 'within_next_days') {
        return true;
    }

    if (op === 'before' || op === 'after' || op === 'on_or_before' || op === 'on_or_after') {
        return isRelativeDate(record.value);
    }

    if (op === 'between' && Array.isArray(record.value)) {
        return record.value.some((bound) => isRelativeDate(bound));
    }

    return false;
}

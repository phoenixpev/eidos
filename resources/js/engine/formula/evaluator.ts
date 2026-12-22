import type {
    EngineValue,
    EvaluateFormulaV2Options,
    EvaluationContext,
    FormulaAstV2,
} from '../../types/engine';
import {
    addDaysToValue,
    diffDaysBetween,
    diffYearsBetween,
    formatDateValue,
    formatIsoDate,
    formatUtcIsoMs,
    todayInTimezone,
} from '../dates';
import {
    canonicalNumberToString,
    formatNumber,
    roundHalfAway,
    valueToCanonicalString,
} from '../numbers';
import { readPathValue, readWildcardPath } from '../paths';
import {
    codePointLength,
    eq,
    isBlank,
    isPlainMap,
    isTruthy,
    normalizeZero,
    toNumber,
    trimT,
} from '../values';
import { ENGINE_LIMITS } from '../version';
import { normalizeFunctionName } from './functions';
import { parseFormula } from './parser';

function toEngineValue(raw: unknown): EngineValue {
    if (raw === null || raw === undefined) {
        return null;
    }
    if (typeof raw === 'string' || typeof raw === 'boolean') {
        return raw;
    }
    if (typeof raw === 'number') {
        return Number.isFinite(raw) ? normalizeZero(raw) : null;
    }
    if (Array.isArray(raw)) {
        return raw.map((item) => toEngineValue(item));
    }
    return null;
}

function flattenNumericValues(values: readonly EngineValue[]): number[] {
    const out: number[] = [];
    const visit = (value: EngineValue): void => {
        if (Array.isArray(value)) {
            for (const item of value) {
                visit(item);
            }
            return;
        }
        const num = toNumber(value);
        if (num !== null) {
            out.push(num);
        }
    };
    for (const value of values) {
        visit(value);
    }
    return out;
}

function readLookupKey(value: EngineValue): string | null {
    if (value === null || Array.isArray(value)) {
        return null;
    }
    if (typeof value === 'string') {
        return value;
    }
    if (typeof value === 'number') {
        return canonicalNumberToString(value);
    }
    return value ? 'true' : 'false';
}

function evalRef(
    path: string,
    ctx: EvaluationContext,
    options?: EvaluateFormulaV2Options,
): EngineValue {
    if (path.split('.').includes('*')) {
        const list = readWildcardPath(
            path,
            ctx,
            ctx.scope,
            options?.maxWildcardItems ?? ENGINE_LIMITS.maxWildcardItems,
        );
        return list === null ? null : toEngineValue(list);
    }

    const raw = readPathValue(path, ctx, ctx.scope);
    if (isPlainMap(raw)) {
        return null;
    }
    return toEngineValue(raw);
}

function evalCall(
    name: string,
    argNodes: readonly FormulaAstV2[],
    ctx: EvaluationContext,
    options?: EvaluateFormulaV2Options,
): EngineValue {
    const canonical = normalizeFunctionName(name);

    // Lazy functions
    if (canonical === 'iif') {
        const condNode = argNodes[0];
        const thenNode = argNodes[1];
        const elseNode = argNodes[2];
        if (!condNode || !thenNode || !elseNode) {
            return null;
        }
        const condVal = evalNode(condNode, ctx, options);
        return isTruthy(condVal)
            ? evalNode(thenNode, ctx, options)
            : evalNode(elseNode, ctx, options);
    }

    if (canonical === 'coalesce') {
        for (const node of argNodes) {
            const val = evalNode(node, ctx, options);
            if (!isBlank(val)) {
                return val;
            }
        }
        return null;
    }

    // Lookup functions keep arg 0 as table name literal
    if (canonical === 'lookup') {
        const tableNode = argNodes[0];
        const keyNode = argNodes[1];
        if (!tableNode || tableNode.type !== 'literal' || typeof tableNode.value !== 'string' || !keyNode) {
            return null;
        }
        const tableName = tableNode.value;
        if (!Object.prototype.hasOwnProperty.call(ctx.lookupTables, tableName)) {
            return null;
        }
        const table = ctx.lookupTables[tableName];
        if (table === undefined) {
            return null;
        }
        const defaultNode = argNodes[2];
        const fallbackVal = defaultNode
            ? evalNode(defaultNode, ctx, options)
            : toEngineValue(table.default);
        if (table.type !== 'map') {
            return fallbackVal;
        }
        const keyVal = evalNode(keyNode, ctx, options);
        const keyStr = readLookupKey(keyVal);
        if (keyStr === null || !Object.prototype.hasOwnProperty.call(table.entries, keyStr)) {
            return fallbackVal;
        }
        return toEngineValue(table.entries[keyStr]);
    }

    if (canonical === 'lookuprange') {
        const tableNode = argNodes[0];
        const xNode = argNodes[1];
        if (!tableNode || tableNode.type !== 'literal' || typeof tableNode.value !== 'string' || !xNode) {
            return null;
        }
        const tableName = tableNode.value;
        if (!Object.prototype.hasOwnProperty.call(ctx.lookupTables, tableName)) {
            return null;
        }
        const table = ctx.lookupTables[tableName];
        if (table === undefined || table.type !== 'ranges') {
            return null;
        }
        const defaultNode = argNodes[2];
        const fallbackVal = defaultNode
            ? evalNode(defaultNode, ctx, options)
            : toEngineValue(table.default);
        const x = toNumber(evalNode(xNode, ctx, options));
        if (x === null || table.entries.length === 0) {
            return fallbackVal;
        }
        let matched: EngineValue | undefined;
        for (const entry of table.entries) {
            if (entry[0] <= x) {
                matched = toEngineValue(entry[1]);
            } else {
                break;
            }
        }
        return matched !== undefined ? matched : fallbackVal;
    }

    if (canonical === 'countfilled') {
        const targetNode = argNodes[0];
        if (!targetNode) {
            return 0;
        }
        // Preserve map rows inside non-wildcard repeater arrays before checking isBlank().
        const rawTarget =
            targetNode.type === 'ref' && !targetNode.path.split('.').includes('*')
                ? readPathValue(targetNode.path, ctx, ctx.scope)
                : evalNode(targetNode, ctx, options);
        if (!Array.isArray(rawTarget)) {
            return 0;
        }
        let count = 0;
        for (const item of rawTarget) {
            if (!isBlank(item)) {
                count += 1;
            }
        }
        return count;
    }

    // Eager evaluation for all remaining functions
    const args = argNodes.map((node) => evalNode(node, ctx, options));

    switch (canonical) {
        case 'round': {
            const x = toNumber(args[0]);
            if (x === null) return null;
            const p = args.length >= 2 ? toNumber(args[1]) : 0;
            if (p === null) return null;
            return roundHalfAway(x, p);
        }

        case 'floor': {
            const x = toNumber(args[0]);
            return x === null ? null : normalizeZero(Math.floor(x));
        }

        case 'ceil': {
            const x = toNumber(args[0]);
            return x === null ? null : normalizeZero(Math.ceil(x));
        }

        case 'abs': {
            const x = toNumber(args[0]);
            return x === null ? null : normalizeZero(Math.abs(x));
        }

        case 'min': {
            const nums = flattenNumericValues(args);
            const first = nums[0];
            if (first === undefined) return null;
            let best = first;
            for (let i = 1; i < nums.length; i += 1) {
                const n = nums[i];
                if (n !== undefined && n < best) best = n;
            }
            return normalizeZero(best);
        }

        case 'max': {
            const nums = flattenNumericValues(args);
            const first = nums[0];
            if (first === undefined) return null;
            let best = first;
            for (let i = 1; i < nums.length; i += 1) {
                const n = nums[i];
                if (n !== undefined && n > best) best = n;
            }
            return normalizeZero(best);
        }

        case 'sum': {
            const nums = flattenNumericValues(args);
            let total = 0;
            for (const n of nums) {
                total += n;
            }
            return Number.isFinite(total) ? normalizeZero(total) : null;
        }

        case 'avg': {
            const nums = flattenNumericValues(args);
            if (nums.length === 0) return null;
            let total = 0;
            for (const n of nums) {
                total += n;
            }
            const result = total / nums.length;
            return Number.isFinite(result) ? normalizeZero(result) : null;
        }

        case 'count': {
            const target = args[0];
            if (target === null || target === undefined) return 0;
            return Array.isArray(target) ? target.length : 0;
        }

        case 'countfilled': {
            const target = args[0];
            if (!Array.isArray(target)) return 0;
            let count = 0;
            for (const item of target) {
                if (!isBlank(item)) {
                    count += 1;
                }
            }
            return count;
        }

        case 'today': {
            const today = todayInTimezone(ctx.engine.now(), ctx.engine.timezone);
            return formatIsoDate(today.year, today.month, today.day);
        }

        case 'now':
            return formatUtcIsoMs(ctx.engine.now());

        case 'adddays': {
            const d = args[0];
            const n = toNumber(args[1]);
            if (n === null) return null;
            return addDaysToValue(d, n, ctx.engine.timezone);
        }

        case 'diffdays':
            return diffDaysBetween(args[0], args[1], ctx.engine.timezone);

        case 'diffyears':
            return diffYearsBetween(args[0], args[1], ctx.engine.timezone);

        case 'concat': {
            let result = '';
            for (const arg of args) {
                result += valueToCanonicalString(arg);
            }
            return result;
        }

        case 'upper': {
            const val = args[0];
            if (val === null || val === undefined) return null;
            return valueToCanonicalString(val).toUpperCase();
        }

        case 'lower': {
            const val = args[0];
            if (val === null || val === undefined) return null;
            return valueToCanonicalString(val).toLowerCase();
        }

        case 'trim': {
            const val = args[0];
            if (val === null || val === undefined) return null;
            return trimT(valueToCanonicalString(val));
        }

        case 'len': {
            const val = args[0];
            if (val === null || val === undefined) return 0;
            if (typeof val === 'string') return codePointLength(val);
            if (Array.isArray(val)) return val.length;
            if (typeof val === 'number') return codePointLength(canonicalNumberToString(val));
            return null;
        }

        case 'substr': {
            const raw = args[0];
            if (raw === null || raw === undefined) return null;
            const str = valueToCanonicalString(raw);
            const rawStart = toNumber(args[1]);
            if (rawStart === null) return null;
            let lenTrunc: number | null = null;
            if (args.length >= 3) {
                const rawLen = toNumber(args[2]);
                if (rawLen === null) return null;
                lenTrunc = Math.trunc(rawLen);
            }
            const chars = Array.from(str);
            const total = chars.length;
            const startTrunc = Math.trunc(rawStart);
            const startIdx = startTrunc < 0 ? Math.max(0, total + startTrunc) : startTrunc;
            if (startIdx >= total) {
                return '';
            }
            if (lenTrunc === null) {
                return chars.slice(startIdx).join('');
            }
            if (lenTrunc === 0) {
                return '';
            }
            if (lenTrunc < 0) {
                const endIdx = total + lenTrunc;
                return endIdx <= startIdx ? '' : chars.slice(startIdx, endIdx).join('');
            }
            return chars.slice(startIdx, startIdx + lenTrunc).join('');
        }

        case 'formatnumber': {
            const x = toNumber(args[0]);
            if (x === null) return null;
            const decimals = args.length >= 2 ? toNumber(args[1]) : 0;
            if (decimals === null) return null;
            const locale =
                args.length >= 3 && typeof args[2] === 'string' && args[2] !== ''
                    ? args[2]
                    : ctx.engine.locale;
            return formatNumber(x, decimals, locale);
        }

        case 'formatdate': {
            let pattern = 'yyyy-MM-dd';
            if (args.length >= 2 && args[1] !== null && args[1] !== undefined) {
                if (typeof args[1] !== 'string') {
                    return null;
                }
                pattern = args[1];
            }
            const locale =
                args.length >= 3 && typeof args[2] === 'string' && args[2] !== ''
                    ? args[2]
                    : ctx.engine.locale;
            return formatDateValue(args[0], pattern, ctx.engine.timezone, locale);
        }

        default: {
            if (options?.customFunctions !== undefined) {
                for (const [fnName, fn] of Object.entries(options.customFunctions)) {
                    if (normalizeFunctionName(fnName) === canonical) {
                        return toEngineValue(fn(...args));
                    }
                }
            }
            return null;
        }
    }
}

function evalNode(
    node: FormulaAstV2,
    ctx: EvaluationContext,
    options?: EvaluateFormulaV2Options,
): EngineValue {
    switch (node.type) {
        case 'literal':
            return node.value;

        case 'ref':
            return evalRef(node.path, ctx, options);

        case 'unary': {
            const val = evalNode(node.arg, ctx, options);
            if (node.op === '!') {
                return !isTruthy(val);
            }
            const num = toNumber(val);
            return num === null ? null : normalizeZero(-num);
        }

        case 'binary': {
            if (node.op === '&&') {
                const left = evalNode(node.left, ctx, options);
                if (!isTruthy(left)) return false;
                return isTruthy(evalNode(node.right, ctx, options));
            }
            if (node.op === '||') {
                const left = evalNode(node.left, ctx, options);
                if (isTruthy(left)) return true;
                return isTruthy(evalNode(node.right, ctx, options));
            }

            const left = evalNode(node.left, ctx, options);
            const right = evalNode(node.right, ctx, options);

            if (node.op === '==') {
                return eq(left, right, false);
            }
            if (node.op === '!=') {
                return !eq(left, right, false);
            }

            const leftNum = toNumber(left);
            const rightNum = toNumber(right);

            if (
                node.op === '<' ||
                node.op === '<=' ||
                node.op === '>' ||
                node.op === '>='
            ) {
                if (leftNum === null || rightNum === null) {
                    return false;
                }
                switch (node.op) {
                    case '<':
                        return leftNum < rightNum;
                    case '<=':
                        return leftNum <= rightNum;
                    case '>':
                        return leftNum > rightNum;
                    case '>=':
                        return leftNum >= rightNum;
                }
            }

            if (leftNum === null || rightNum === null) {
                return null;
            }

            let res: number;
            switch (node.op) {
                case '+':
                    res = leftNum + rightNum;
                    break;
                case '-':
                    res = leftNum - rightNum;
                    break;
                case '*':
                    res = leftNum * rightNum;
                    break;
                case '/':
                    if (rightNum === 0) return null;
                    res = leftNum / rightNum;
                    break;
                case '%':
                    if (rightNum === 0) return null;
                    res = leftNum % rightNum;
                    break;
            }

            return Number.isFinite(res) ? normalizeZero(res) : null;
        }

        case 'call':
            return evalCall(node.name, node.args, ctx, options);
    }
}

/**
 * Evaluates a pre-parsed FormulaAstV2 against `EvaluationContext`.
 * Never throws at runtime (E10 §0.10).
 */
export function evaluateFormulaAst(
    ast: FormulaAstV2,
    ctx: EvaluationContext,
    options?: EvaluateFormulaV2Options,
): EngineValue {
    try {
        return evalNode(ast, ctx, options);
    } catch (error) {
        if (error instanceof Error) {
            options?.onError?.(error);
        }
        return null;
    }
}

/**
 * Parses and evaluates an Engine v2 formula expression against `EvaluationContext`.
 * Never throws at runtime (returns `null` on compile or evaluation error per E10 §0.10).
 */
export function evaluateFormulaV2(
    expression: string,
    ctx: EvaluationContext,
    options?: EvaluateFormulaV2Options,
): EngineValue {
    try {
        const customNames =
            options?.customFunctions !== undefined
                ? Object.keys(options.customFunctions)
                : undefined;
        const ast = parseFormula(expression, {
            lookupTables: ctx.lookupTables,
            customFunctions: customNames,
        });
        return evalNode(ast, ctx, options);
    } catch (error) {
        if (error instanceof Error) {
            options?.onError?.(error);
        }
        return null;
    }
}

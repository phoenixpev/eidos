import type { EngineJsonValue } from '../types/engine';

const FORBIDDEN_KEYS = new Set<string>(['__proto__', 'constructor', 'prototype']);
const NUMBER_LITERAL_RE = /^-?\d+(\.\d+)?([eE][+-]?\d+)?$/;

const TRUE_STRINGS = new Set<string>(['1', 'true', 'on', 'yes']);
const FALSE_STRINGS = new Set<string>(['0', 'false', 'off', 'no']);

/**
 * Exact E10 §0.4 N2 character set T:
 * U+0009–U+000D, U+0020, U+0085, U+00A0, U+1680, U+2000–U+200A,
 * U+200B, U+200E, U+2028, U+2029, U+202F, U+205F, U+3000, U+FEFF.
 */
export function isTWhitespace(code: number): boolean {
    if (code >= 0x0009 && code <= 0x000d) return true;
    if (code === 0x0020) return true;
    if (code === 0x0085) return true;
    if (code === 0x00a0) return true;
    if (code === 0x1680) return true;
    if (code >= 0x2000 && code <= 0x200a) return true;
    if (code === 0x200b) return true;
    if (code === 0x200e) return true;
    if (code === 0x2028) return true;
    if (code === 0x2029) return true;
    if (code === 0x202f) return true;
    if (code === 0x205f) return true;
    if (code === 0x3000) return true;
    if (code === 0xfeff) return true;
    return false;
}

/**
 * Trims leading and trailing characters from the normative E10 set T only.
 * Never calls String.prototype.trim().
 */
export function trimT(input: string): string {
    let start = 0;
    let end = input.length;

    while (start < end && isTWhitespace(input.charCodeAt(start))) {
        start += 1;
    }

    while (end > start && isTWhitespace(input.charCodeAt(end - 1))) {
        end -= 1;
    }

    if (start === 0 && end === input.length) {
        return input;
    }

    return input.slice(start, end);
}

export function normalizeZero(value: number): number {
    return Object.is(value, -0) || value === 0 ? 0 : value;
}

export function isSafeEngineKey(key: string): boolean {
    return key.length > 0 && !FORBIDDEN_KEYS.has(key);
}

export function isPlainMap(value: unknown): value is Record<string, unknown> {
    if (typeof value !== 'object' || value === null || Array.isArray(value)) {
        return false;
    }
    const proto: unknown = Object.getPrototypeOf(value);
    return proto === Object.prototype || proto === null;
}

export function isEmptyMap(value: unknown): boolean {
    return isPlainMap(value) && Object.keys(value).length === 0;
}

/**
 * E10 §0.3: `[]` and `{}` are both treated as an empty list in both engines.
 */
export function isListLike(value: unknown): value is unknown[] | Record<string, never> {
    return Array.isArray(value) || isEmptyMap(value);
}

export function isNonEmptyMap(value: unknown): value is Record<string, unknown> {
    return isPlainMap(value) && Object.keys(value).length > 0;
}

/**
 * Applies E10 §0.4 rules N2–N4 recursively when reading state, variables, or computed results.
 * Empty objects `{}` become `[]` per E10 §0.3.
 */
export function normalizeValue(value: unknown): EngineJsonValue {
    if (value === null || value === undefined) {
        return null;
    }

    if (typeof value === 'boolean') {
        return value;
    }

    if (typeof value === 'number') {
        if (!Number.isFinite(value)) {
            return null;
        }
        return normalizeZero(value);
    }

    if (typeof value === 'string') {
        const trimmed = trimT(value);
        return trimmed === '' ? null : trimmed;
    }

    if (Array.isArray(value)) {
        return value.map((item) => normalizeValue(item));
    }

    if (isPlainMap(value)) {
        const keys = Object.keys(value);
        if (keys.length === 0) {
            return [];
        }
        const result: Record<string, EngineJsonValue> = {};
        for (const key of keys) {
            if (!isSafeEngineKey(key)) {
                continue;
            }
            result[key] = normalizeValue(value[key]);
        }
        return Object.keys(result).length === 0 ? [] : result;
    }

    return null;
}

/**
 * E10 §0.5: true iff value is null or an empty list/map. `false`, `0`, and `"0"` are NOT blank.
 */
export function isBlank(value: unknown): boolean {
    if (value === null || value === undefined) {
        return true;
    }
    if (Array.isArray(value)) {
        return value.length === 0;
    }
    if (isPlainMap(value)) {
        return Object.keys(value).length === 0;
    }
    return false;
}

/**
 * E10 §0.5: false for null, false, 0, and empty list/map; true for everything else (incl. `"0"`).
 */
export function isTruthy(value: unknown): boolean {
    if (value === null || value === undefined || value === false) {
        return false;
    }
    if (typeof value === 'number') {
        return value !== 0 && !Number.isNaN(value);
    }
    if (Array.isArray(value)) {
        return value.length > 0;
    }
    if (isPlainMap(value)) {
        return Object.keys(value).length > 0;
    }
    return true;
}

/**
 * E10 §0.5: strict numeric conversion without trimming.
 * Rejects "+5", ".5", "5.", "1,5", hex, booleans, and non-finite numbers.
 */
export function toNumber(value: unknown): number | null {
    if (typeof value === 'number') {
        return Number.isFinite(value) ? normalizeZero(value) : null;
    }
    if (typeof value === 'string') {
        if (!NUMBER_LITERAL_RE.test(value)) {
            return null;
        }
        const parsed = Number(value);
        return Number.isFinite(parsed) ? normalizeZero(parsed) : null;
    }
    return null;
}

/**
 * E10 §0.5: case-sensitive boolean conversion matching Laravel accepted/declined sets.
 */
export function toBool(value: unknown): boolean | null {
    if (value === true || value === 1) {
        return true;
    }
    if (value === false || value === 0) {
        return false;
    }
    if (typeof value === 'string') {
        if (TRUE_STRINGS.has(value)) {
            return true;
        }
        if (FALSE_STRINGS.has(value)) {
            return false;
        }
    }
    return null;
}

/**
 * E10 §0.6 canonical equality evaluated top-to-bottom.
 */
export function eq(a: unknown, b: unknown, ci = false): boolean {
    const left = a === undefined ? null : a;
    const right = b === undefined ? null : b;

    // 1. Either side null
    if (left === null || right === null) {
        return left === null && right === null;
    }

    const leftIsList = isListLike(left);
    const rightIsList = isListLike(right);

    // 2. Both lists -> set equality (order and duplicates ignored)
    if (leftIsList && rightIsList) {
        const listA = Array.isArray(left) ? left : [];
        const listB = Array.isArray(right) ? right : [];
        return (
            listA.every((itemA) => listB.some((itemB) => eq(itemA, itemB, ci))) &&
            listB.every((itemB) => listA.some((itemA) => eq(itemA, itemB, ci)))
        );
    }

    const leftIsMap = isNonEmptyMap(left);
    const rightIsMap = isNonEmptyMap(right);

    // 3. Both maps -> same key set and eq on every value
    if (leftIsMap && rightIsMap) {
        const keysA = Object.keys(left);
        const keysB = Object.keys(right);
        if (keysA.length !== keysB.length) {
            return false;
        }
        return keysA.every(
            (key) => Object.prototype.hasOwnProperty.call(right, key) && eq(left[key], right[key], ci),
        );
    }

    // 4. One side is list/map and the other is scalar
    if (leftIsList || rightIsList || leftIsMap || rightIsMap) {
        return false;
    }

    // 5. Either side boolean
    if (typeof left === 'boolean') {
        return toBool(right) === left;
    }
    if (typeof right === 'boolean') {
        return toBool(left) === right;
    }

    // 6. Either side number
    if (typeof left === 'number' || typeof right === 'number') {
        const leftNum = toNumber(left);
        const rightNum = toNumber(right);
        return leftNum !== null && rightNum !== null && leftNum === rightNum;
    }

    // 7. Both strings (code-point equality, or locale-independent lowercasing with ci)
    if (typeof left === 'string' && typeof right === 'string') {
        return ci ? left.toLowerCase() === right.toLowerCase() : left === right;
    }

    return false;
}

/**
 * Counts Unicode code points in a string (matching PHP mb_strlen).
 */
export function codePointLength(value: string): number {
    let count = 0;
    for (let i = 0; i < value.length; i += 1) {
        const code = value.charCodeAt(i);
        count += 1;
        if (code >= 0xd800 && code <= 0xdbff && i + 1 < value.length) {
            const next = value.charCodeAt(i + 1);
            if (next >= 0xdc00 && next <= 0xdfff) {
                i += 1;
            }
        }
    }
    return count;
}

import { REPEATER_COMPONENTS } from '../registry/constants';
import type { FieldSchema, RepeaterRowScope, SchemaNode } from '../types';

const FORBIDDEN_KEYS = new Set<string>(['__proto__', 'constructor', 'prototype']);

export function isPlainObject(value: unknown): value is Record<string, unknown> {
    if (typeof value !== 'object' || value === null || Array.isArray(value)) {
        return false;
    }
    const proto: unknown = Object.getPrototypeOf(value);
    return proto === Object.prototype || proto === null;
}

export function isSafeKey(key: string): boolean {
    return key.length > 0 && !FORBIDDEN_KEYS.has(key);
}

export function getPathSegments(path: string): string[] {
    if (!path) {
        return [];
    }
    return path.split('.').filter((segment) => segment.length > 0);
}

export function joinPath(parent: string, child: string): string {
    if (!parent) {
        return child;
    }
    if (!child) {
        return parent;
    }
    return `${parent}.${child}`;
}

/**
 * Resolves a field's own storage/validation dot-path inside a repeater row scope.
 * Supports `$.qty`, bare `qty`, group-relative `address.city`, template `items.qty`,
 * and already-concrete `items.0.qty`.
 */
export function resolveFieldModelPath(
    fieldPath: string,
    rowScope: RepeaterRowScope | null = null,
): string {
    if (!rowScope) {
        return fieldPath.startsWith('$.') ? fieldPath.slice(2) : fieldPath;
    }

    if (fieldPath === rowScope.path || fieldPath.startsWith(`${rowScope.path}.`)) {
        return fieldPath;
    }

    if (fieldPath.startsWith('$.')) {
        return joinPath(rowScope.path, fieldPath.slice(2));
    }

    const lastDot = rowScope.path.lastIndexOf('.');
    if (lastDot > 0) {
        const containerPath = rowScope.path.slice(0, lastDot);
        if (fieldPath.startsWith(`${containerPath}.`)) {
            return joinPath(rowScope.path, fieldPath.slice(containerPath.length + 1));
        }
        const segDot = containerPath.lastIndexOf('.');
        const containerName = segDot >= 0 ? containerPath.slice(segDot + 1) : containerPath;
        if (fieldPath.startsWith(`${containerName}.`)) {
            return joinPath(rowScope.path, fieldPath.slice(containerName.length + 1));
        }
    }

    return joinPath(rowScope.path, fieldPath);
}

/**
 * Resolves a field path or relative repeater template path (`$.qty`, `qty`, `../currency`)
 * to a concrete dot-path relative to the root form state.
 */
export function resolveFieldPath(
    fieldPath: string,
    rowScope: RepeaterRowScope | null = null,
): string {
    if (!rowScope) {
        return fieldPath.startsWith('$.') ? fieldPath.slice(2) : fieldPath;
    }

    if (fieldPath.startsWith('$.')) {
        return joinPath(rowScope.path, fieldPath.slice(2));
    }

    if (fieldPath.startsWith('../')) {
        let current: RepeaterRowScope | null = rowScope;
        let remaining = fieldPath;
        while (remaining.startsWith('../')) {
            remaining = remaining.slice(3);
            current = current?.parent ?? null;
        }
        return current ? joinPath(current.path, remaining) : remaining;
    }

    return fieldPath;
}

function readSegments(target: unknown, segments: string[]): unknown {
    let current: unknown = target;

    for (const segment of segments) {
        if (!isSafeKey(segment)) {
            return null;
        }
        if (current === null || current === undefined) {
            return null;
        }
        if (Array.isArray(current)) {
            if (!/^\d+$/.test(segment)) {
                return null;
            }
            const idx = Number(segment);
            current = current[idx];
            continue;
        }
        if (typeof current === 'object') {
            const record = current as Record<string, unknown>;
            current = Object.prototype.hasOwnProperty.call(record, segment)
                ? record[segment]
                : undefined;
            continue;
        }
        return null;
    }

    return current === undefined ? null : current;
}

function resolveParentFrame(
    root: Record<string, unknown>,
    rowScope: RepeaterRowScope | null,
    upSteps: number,
): Record<string, unknown> | null {
    if (!rowScope) {
        return null;
    }

    // `../field` from a repeater row reads one frame above the row:
    // - If nested inside another repeater row, that is `rowScope.parent.row`.
    // - If at the top-level repeater row (parent === null), that is `root`.
    // - Stepping any further past `root` returns `null`.
    let target: Record<string, unknown> | null = null;
    let cursor: RepeaterRowScope | null = rowScope;
    let stepsLeft = upSteps;

    while (stepsLeft > 0) {
        if (!cursor) {
            return null;
        }
        if (cursor.parent) {
            cursor = cursor.parent;
            stepsLeft -= 1;
            if (stepsLeft === 0) {
                target = cursor.row;
            }
        } else {
            stepsLeft -= 1;
            if (stepsLeft === 0) {
                target = root;
            } else {
                return null;
            }
        }
    }

    return target;
}

/**
 * Reads a value from root state using dot notation (`foo.bar`, `items.0.qty`)
 * or repeater-relative notation (`$.qty`, `../currency`, `../../field`).
 * Stepping past the root frame returns `null`.
 */
export function getByPath(
    root: Record<string, unknown>,
    path: string,
    rowScope: RepeaterRowScope | null = null,
): unknown {
    if (!path) {
        return null;
    }

    if (path === '$') {
        return rowScope ? rowScope.row : root;
    }

    if (path.startsWith('$.')) {
        const segments = getPathSegments(path.slice(2));
        return readSegments(rowScope ? rowScope.row : root, segments);
    }

    if (path.startsWith('../')) {
        let remaining = path;
        let upSteps = 0;
        while (remaining.startsWith('../')) {
            remaining = remaining.slice(3);
            upSteps += 1;
        }

        const target = resolveParentFrame(root, rowScope, upSteps);
        if (!target) {
            return null;
        }

        return remaining ? readSegments(target, getPathSegments(remaining)) : target;
    }

    return readSegments(root, getPathSegments(path));
}

function collectWildcard(
    current: unknown,
    segments: string[],
    index: number,
    results: unknown[],
    maxItems: number,
): boolean {
    if (index >= segments.length) {
        if (results.length >= maxItems) {
            return false;
        }
        results.push(current === undefined ? null : current);
        return true;
    }

    const segment = segments[index];
    if (segment === undefined) {
        return true;
    }

    if (segment === '*') {
        if (!Array.isArray(current)) {
            return true;
        }

        for (const item of current) {
            if (!collectWildcard(item, segments, index + 1, results, maxItems)) {
                return false;
            }
        }

        return true;
    }

    let next: unknown = null;
    if (isSafeKey(segment) && current !== null && current !== undefined) {
        if (Array.isArray(current)) {
            if (/^\d+$/.test(segment)) {
                const idx = Number(segment);
                const raw = idx < current.length ? current[idx] : null;
                next = raw === undefined ? null : raw;
            }
        } else if (typeof current === 'object') {
            const record = current as Record<string, unknown>;
            if (Object.prototype.hasOwnProperty.call(record, segment)) {
                const raw = record[segment];
                next = raw === undefined ? null : raw;
            }
        }
    }

    return collectWildcard(next, segments, index + 1, results, maxItems);
}

/**
 * Resolves a path containing wildcard (`*`) segments against root state and optional row scope.
 * Preserves `null` for missing leaves on existing rows and returns `null` when expanded count
 * exceeds `maxItems`. Parity-locked with PHP `Eidos\Forms\Support\PathResolver::resolveWildcard()`.
 */
export function getWildcardByPath(
    root: Record<string, unknown>,
    path: string,
    rowScope: RepeaterRowScope | null = null,
    maxItems = 10000,
): unknown[] | null {
    if (maxItems < 0) {
        return null;
    }

    if (!path) {
        return [];
    }

    let base: Record<string, unknown>;
    let remainder: string;

    if (path.startsWith('$.')) {
        base = rowScope ? rowScope.row : root;
        remainder = path.slice(2);
    } else if (path.startsWith('../')) {
        remainder = path;
        let upSteps = 0;
        while (remainder.startsWith('../')) {
            remainder = remainder.slice(3);
            upSteps += 1;
        }

        const target = resolveParentFrame(root, rowScope, upSteps);
        if (!target) {
            return [];
        }
        base = target;
    } else {
        base = root;
        remainder = path;
    }

    if (remainder === '') {
        return [];
    }

    const results: unknown[] = [];
    const ok = collectWildcard(base, remainder.split('.'), 0, results, maxItems);

    return ok ? results : null;
}

/**
 * Mutates `target` along dot-separated `path`, creating intermediate objects/arrays as needed.
 * Ignores prototype-pollution keys.
 */
export function setByPathMutable(
    target: Record<string, unknown>,
    path: string,
    value: unknown,
): void {
    const segments = getPathSegments(path);
    if (segments.length === 0) {
        return;
    }

    let cursor: Record<string, unknown> | unknown[] = target;

    for (let i = 0; i < segments.length - 1; i += 1) {
        const segment = segments[i];
        const nextSegment = segments[i + 1];
        if (segment === undefined || nextSegment === undefined || !isSafeKey(segment)) {
            return;
        }

        const nextIsIndex = /^\d+$/.test(nextSegment);

        if (Array.isArray(cursor)) {
            if (!/^\d+$/.test(segment)) {
                return;
            }
            const idx = Number(segment);
            const existing = cursor[idx];
            if (typeof existing !== 'object' || existing === null) {
                cursor[idx] = nextIsIndex ? [] : {};
            }
            cursor = cursor[idx] as Record<string, unknown> | unknown[];
        } else {
            const existing = cursor[segment];
            if (typeof existing !== 'object' || existing === null) {
                cursor[segment] = nextIsIndex ? [] : {};
            }
            cursor = cursor[segment] as Record<string, unknown> | unknown[];
        }
    }

    const last = segments[segments.length - 1];
    if (last === undefined || !isSafeKey(last)) {
        return;
    }

    if (Array.isArray(cursor)) {
        if (!/^\d+$/.test(last)) {
            return;
        }
        cursor[Number(last)] = value;
    } else {
        cursor[last] = value;
    }
}

export function deleteByPathMutable(target: Record<string, unknown>, path: string): void {
    const segments = getPathSegments(path);
    if (segments.length === 0) {
        return;
    }

    let cursor: unknown = target;
    for (let i = 0; i < segments.length - 1; i += 1) {
        const segment = segments[i];
        if (segment === undefined || !isSafeKey(segment) || typeof cursor !== 'object' || cursor === null) {
            return;
        }
        if (Array.isArray(cursor)) {
            if (!/^\d+$/.test(segment)) {
                return;
            }
            cursor = cursor[Number(segment)];
        } else {
            cursor = (cursor as Record<string, unknown>)[segment];
        }
    }

    const last = segments[segments.length - 1];
    if (last === undefined || !isSafeKey(last) || typeof cursor !== 'object' || cursor === null) {
        return;
    }

    if (Array.isArray(cursor)) {
        if (/^\d+$/.test(last)) {
            cursor.splice(Number(last), 1);
        }
    } else {
        delete (cursor as Record<string, unknown>)[last];
    }
}

export function isDescendantPath(path: string, ancestorPath: string): boolean {
    if (!ancestorPath) {
        return false;
    }
    return path === ancestorPath || path.startsWith(`${ancestorPath}.`);
}

export function cloneValue<T>(value: T): T {
    if (value === null || typeof value !== 'object') {
        return value;
    }
    if (typeof Blob !== 'undefined' && value instanceof Blob) {
        return value;
    }
    if (value instanceof Date) {
        return new Date(value.getTime()) as T;
    }
    if (Array.isArray(value)) {
        return value.map((item) => cloneValue(item)) as T;
    }
    if (isPlainObject(value)) {
        const out: Record<string, unknown> = {};
        for (const [k, v] of Object.entries(value)) {
            if (isSafeKey(k)) {
                out[k] = cloneValue(v);
            }
        }
        return out as T;
    }
    // Vue reactive proxies or non-plain objects fall back to enumerable own-property copy
    const out: Record<string, unknown> = {};
    for (const [k, v] of Object.entries(value as Record<string, unknown>)) {
        if (isSafeKey(k)) {
            out[k] = cloneValue(v);
        }
    }
    return out as T;
}

export function deepEqual(a: unknown, b: unknown): boolean {
    if (Object.is(a, b)) {
        return true;
    }
    if (a instanceof Date && b instanceof Date) {
        return a.getTime() === b.getTime();
    }
    if (typeof a !== 'object' || a === null || typeof b !== 'object' || b === null) {
        return false;
    }
    if (Array.isArray(a) || Array.isArray(b)) {
        if (!Array.isArray(a) || !Array.isArray(b) || a.length !== b.length) {
            return false;
        }
        return a.every((item, idx) => deepEqual(item, b[idx]));
    }
    const recA = a as Record<string, unknown>;
    const recB = b as Record<string, unknown>;
    const keysA = Object.keys(recA);
    const keysB = Object.keys(recB);
    if (keysA.length !== keysB.length) {
        return false;
    }
    return keysA.every(
        (key) =>
            Object.prototype.hasOwnProperty.call(recB, key) && deepEqual(recA[key], recB[key]),
    );
}

export function collectFieldNodes(
    nodes: SchemaNode[],
    options: { includeRepeaters?: boolean } = {},
): FieldSchema[] {
    const includeRepeaters = options.includeRepeaters ?? true;
    const fields: FieldSchema[] = [];

    const visit = (list: SchemaNode[]): void => {
        for (const node of list) {
            if (node.nodeType === 'field') {
                fields.push(node);
            } else if (node.nodeType === 'container') {
                if (!includeRepeaters && REPEATER_COMPONENTS.has(node.component)) {
                    continue;
                }
                visit(node.children);
            }
        }
    };

    visit(nodes);
    return fields;
}

export function collectFieldPaths(nodes: SchemaNode[]): string[] {
    return collectFieldNodes(nodes).map((field) => field.path);
}

/**
 * Remaps index-keyed validation errors under `repeaterPath` after row removal, clone, or reorder.
 * Returning `null` from `mapIndex` drops errors belonging to the removed row.
 */
export function remapRepeaterErrors(
    currentErrors: Record<string, string[]>,
    repeaterPath: string,
    mapIndex: (oldIndex: number) => number | null,
): { nextErrors: Record<string, string[]>; changed: boolean } {
    const prefix = `${repeaterPath}.`;
    const nextErrors: Record<string, string[]> = {};
    let changed = false;

    for (const [key, messages] of Object.entries(currentErrors)) {
        if (!key.startsWith(prefix)) {
            nextErrors[key] = messages;
            continue;
        }
        const match = key.slice(prefix.length).match(/^(\d+)(\..*)?$/);
        if (!match) {
            nextErrors[key] = messages;
            continue;
        }
        const oldIndex = Number(match[1]);
        const suffix = match[2] ?? '';
        const newIndex = mapIndex(oldIndex);
        if (newIndex === null) {
            changed = true;
            continue;
        }
        const nextKey = `${prefix}${newIndex}${suffix}`;
        if (nextKey !== key) {
            changed = true;
        }
        nextErrors[nextKey] = messages;
    }

    return { nextErrors, changed };
}

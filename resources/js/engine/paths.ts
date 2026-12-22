import type { EngineJsonValue, EvaluationContext, EvaluationScope } from '../types/engine';
import { isSafeEngineKey, normalizeValue } from './values';
import { ENGINE_LIMITS } from './version';

const NON_NEG_INT_SEGMENT_RE = /^\d+$/;

function isPathOrAncestorHidden(
    concretePath: string,
    isHidden: (path: string) => boolean,
): boolean {
    if (concretePath === '') {
        return false;
    }

    let dotIndex = concretePath.indexOf('.');
    while (dotIndex !== -1) {
        if (isHidden(concretePath.slice(0, dotIndex))) {
            return true;
        }
        dotIndex = concretePath.indexOf('.', dotIndex + 1);
    }

    return isHidden(concretePath);
}

/**
 * Resolves a field path against an optional repeater row scope to a concrete root-relative path.
 * Returns null if the path cannot be resolved (e.g., `$.x` outside a row scope, or stepping past root).
 */
export function resolveConcretePath(
    path: string,
    scope?: EvaluationScope,
): string | null {
    if (path === '') {
        return null;
    }

    if (path.startsWith('$.')) {
        if (!scope) {
            return null;
        }
        const tail = path.slice(2);
        return tail === '' ? null : `${scope.rowPath}.${tail}`;
    }

    if (path.startsWith('../')) {
        if (!scope) {
            return null;
        }
        let remaining = path;
        let current: EvaluationScope | undefined = scope;
        let atRoot = false;

        while (remaining.startsWith('../')) {
            remaining = remaining.slice(3);
            if (atRoot) {
                return null;
            }
            if (current?.parent) {
                current = current.parent;
            } else {
                current = undefined;
                atRoot = true;
            }
        }

        if (remaining === '') {
            return atRoot ? null : (current?.rowPath ?? null);
        }

        if (atRoot) {
            return remaining;
        }
        return current !== undefined ? `${current.rowPath}.${remaining}` : null;
    }

    return path;
}

function readRawFromObject(target: unknown, segments: readonly string[]): unknown {
    let current: unknown = target;

    for (const segment of segments) {
        if (!isSafeEngineKey(segment) || current === null || current === undefined) {
            return null;
        }

        if (Array.isArray(current)) {
            if (!NON_NEG_INT_SEGMENT_RE.test(segment)) {
                return null;
            }
            const index = Number(segment);
            current = index < current.length ? current[index] : null;
            continue;
        }

        if (typeof current === 'object') {
            const record = current as Record<string, unknown>;
            current = Object.prototype.hasOwnProperty.call(record, segment)
                ? record[segment]
                : null;
            continue;
        }

        // Rule N1: walking through a scalar yields null.
        return null;
    }

    return current === undefined ? null : current;
}

function readSafeMapEntry(map: Record<string, unknown>, key: string): EngineJsonValue {
    if (!isSafeEngineKey(key) || !Object.prototype.hasOwnProperty.call(map, key)) {
        return null;
    }
    return normalizeValue(map[key]);
}

/**
 * Reads a single (non-wildcard) path from `ctx` with E10 §0.4 normalisation (N1–N4)
 * and E10 §0.9 effective-value masking (hidden -> null).
 */
export function readPathValue(
    path: string,
    ctx: EvaluationContext,
    scope: EvaluationScope | undefined = ctx.scope,
): EngineJsonValue {
    if (path === '') {
        return null;
    }

    if (path === '$index') {
        return scope !== undefined ? scope.index : null;
    }

    if (path.startsWith('$context.')) {
        const key = path.slice('$context.'.length);
        return readSafeMapEntry(ctx.variables.context, key);
    }

    if (path.startsWith('$user.')) {
        const key = path.slice('$user.'.length);
        return readSafeMapEntry(ctx.variables.user, key);
    }

    // Server-only reserved namespaces are never available on the client.
    if (path.startsWith('$submission.') || path.startsWith('$quiz.')) {
        return null;
    }

    // Computed variable reference ($name)
    if (path.startsWith('$') && !path.startsWith('$.')) {
        const name = path.slice(1);
        return readSafeMapEntry(ctx.computed, name);
    }

    const concretePath = resolveConcretePath(path, scope);
    if (concretePath === null) {
        return null;
    }

    if (isPathOrAncestorHidden(concretePath, ctx.isHidden)) {
        return null;
    }

    const raw = readRawFromObject(ctx.state, concretePath.split('.'));
    return normalizeValue(raw);
}

function collectWildcardValues(
    current: unknown,
    concretePrefix: string,
    segments: readonly string[],
    index: number,
    isHidden: (path: string) => boolean,
    results: EngineJsonValue[],
    maxItems: number,
): boolean {
    if (index >= segments.length) {
        if (results.length >= maxItems) {
            return false;
        }
        if (concretePrefix !== '' && isHidden(concretePrefix)) {
            results.push(null);
        } else {
            results.push(normalizeValue(current));
        }
        return true;
    }

    if (concretePrefix !== '' && isHidden(concretePrefix)) {
        if (segments.slice(index).includes('*')) {
            return true;
        }
        if (results.length >= maxItems) {
            return false;
        }
        results.push(null);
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
        for (let i = 0; i < current.length; i += 1) {
            const nextPath = concretePrefix === '' ? String(i) : `${concretePrefix}.${i}`;
            if (
                !collectWildcardValues(
                    current[i],
                    nextPath,
                    segments,
                    index + 1,
                    isHidden,
                    results,
                    maxItems,
                )
            ) {
                return false;
            }
        }
        return true;
    }

    const nextPath = concretePrefix === '' ? segment : `${concretePrefix}.${segment}`;
    let nextValue: unknown = null;
    if (isSafeEngineKey(segment) && current !== null && current !== undefined) {
        if (Array.isArray(current)) {
            if (NON_NEG_INT_SEGMENT_RE.test(segment)) {
                const idx = Number(segment);
                nextValue = idx < current.length ? current[idx] : null;
            }
        } else if (typeof current === 'object') {
            const record = current as Record<string, unknown>;
            if (Object.prototype.hasOwnProperty.call(record, segment)) {
                nextValue = record[segment];
            }
        }
    }

    return collectWildcardValues(
        nextValue,
        nextPath,
        segments,
        index + 1,
        isHidden,
        results,
        maxItems,
    );
}

/**
 * Resolves a path containing wildcard (`*`) segments with E10 §0.4 normalisation
 * and E10 §0.9 effective-value masking on every ancestor and leaf.
 * Returns null if expanded item count exceeds `maxItems`.
 */
export function readWildcardPath(
    path: string,
    ctx: EvaluationContext,
    scope: EvaluationScope | undefined = ctx.scope,
    maxItems: number = ENGINE_LIMITS.maxWildcardItems,
): EngineJsonValue[] | null {
    if (maxItems < 0) {
        return null;
    }

    const concretePath = resolveConcretePath(path, scope);
    if (concretePath === null) {
        return [];
    }

    const segments = concretePath.split('.');
    const results: EngineJsonValue[] = [];
    const ok = collectWildcardValues(
        ctx.state,
        '',
        segments,
        0,
        ctx.isHidden,
        results,
        maxItems,
    );
    return ok ? results : null;
}

/**
 * Returns the concrete path of a repeater array for quantifier iteration,
 * returning null if hidden or non-list.
 */
export function resolveQuantifierTarget(
    path: string,
    ctx: EvaluationContext,
    scope: EvaluationScope | undefined = ctx.scope,
): { concretePath: string; rows: unknown[] } | null {
    const concretePath = resolveConcretePath(path, scope);
    if (concretePath === null) {
        return null;
    }

    if (isPathOrAncestorHidden(concretePath, ctx.isHidden)) {
        return null;
    }

    const raw = readRawFromObject(ctx.state, concretePath.split('.'));
    if (!Array.isArray(raw)) {
        return null;
    }

    return { concretePath, rows: raw };
}

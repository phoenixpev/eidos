import { REPEATER_COMPONENTS } from '../registry/constants';
import type { FormSchema, SchemaNode } from '../types';
import {
    getBlockBuilderKeys,
    getBlockDefinitions,
    isBlockBuilderNode,
    isPlainObject,
    isSafeKey,
} from './path';

export const REDACTED_MASK = '[REDACTED]' as const;

/**
 * Local standalone contract mirroring §3.7 `FormDevConfig` until Wave 2D.5a
 * adds `dev?: FormDevConfig | null` to `resources/js/types/schema.ts`.
 */
export interface FormDevConfig {
    inspectorEnabled: boolean;
    redactedPaths: string[];
    fakeDataEndpoint: string | null;
}

export type FormSchemaWithDev = FormSchema & {
    dev?: FormDevConfig | null;
};

export interface EncryptedEnvelope {
    __fb_enc: string;
}

function splitSegments(path: string): string[] {
    if (!path) {
        return [];
    }
    return path.split('.').filter((segment) => segment.length > 0);
}

function isValidPattern(path: string): boolean {
    const segments = splitSegments(path);
    return segments.length > 0 && segments.every((segment) => segment === '*' || isSafeKey(segment));
}

function resolveWildcardNodePath(
    nodePath: string,
    parentWildcardPrefix: string,
    containerPath: string,
    containerName: string,
): string {
    const trimmed = nodePath.startsWith('$.') ? nodePath.slice(2) : nodePath;
    if (!parentWildcardPrefix) {
        return trimmed;
    }

    let relative = trimmed;
    if (containerPath && relative.startsWith(`${containerPath}.`)) {
        relative = relative.slice(containerPath.length + 1);
    } else if (containerName && relative.startsWith(`${containerName}.`)) {
        relative = relative.slice(containerName.length + 1);
    }

    if (!relative) {
        return parentWildcardPrefix;
    }
    return `${parentWildcardPrefix}.${relative}`;
}

export function isEncryptedEnvelope(value: unknown): value is EncryptedEnvelope {
    if (!isPlainObject(value)) {
        return false;
    }
    const keys = Object.keys(value);
    return (
        keys.length === 1 &&
        keys[0] === '__fb_enc' &&
        typeof value.__fb_enc === 'string'
    );
}

/**
 * Merges server-provided `schema.dev.redactedPaths` with every recursive
 * `component === 'password'` field path (emitting `*` wildcard segments inside
 * repeaters and `block_builder` containers).
 */
export function collectRedactedPaths(schema: FormSchemaWithDev): string[] {
    const collected = new Set<string>();

    const serverPaths = schema.dev?.redactedPaths;
    if (Array.isArray(serverPaths)) {
        for (const raw of serverPaths) {
            if (typeof raw !== 'string') {
                continue;
            }
            const trimmed = raw.trim();
            if (trimmed && isValidPattern(trimmed)) {
                collected.add(trimmed);
            }
        }
    }

    const walk = (
        nodes: readonly SchemaNode[],
        wildcardPrefix: string,
        containerPath: string,
        containerName: string,
    ): void => {
        for (const node of nodes) {
            if (node.nodeType === 'display') {
                continue;
            }

            if (node.nodeType === 'field') {
                if (node.component === 'password') {
                    const resolved = resolveWildcardNodePath(
                        node.path,
                        wildcardPrefix,
                        containerPath,
                        containerName,
                    );
                    if (resolved && isValidPattern(resolved)) {
                        collected.add(resolved);
                    }
                }
                continue;
            }

            if (node.nodeType === 'container') {
                const resolvedContainerPath = resolveWildcardNodePath(
                    node.path,
                    wildcardPrefix,
                    containerPath,
                    containerName,
                );

                if (REPEATER_COMPONENTS.has(node.component)) {
                    const nextPrefix = resolvedContainerPath ? `${resolvedContainerPath}.*` : '*';
                    const concreteContainerPath = node.path.startsWith('$.')
                        ? node.path.slice(2)
                        : node.path;
                    walk(node.children, nextPrefix, concreteContainerPath, node.name);
                    continue;
                }

                if (isBlockBuilderNode(node)) {
                    const { dataKey } = getBlockBuilderKeys(node);
                    const nextPrefix = resolvedContainerPath
                        ? `${resolvedContainerPath}.*.${dataKey}`
                        : `*.${dataKey}`;
                    const concreteContainerPath = node.path.startsWith('$.')
                        ? node.path.slice(2)
                        : node.path;
                    for (const block of getBlockDefinitions(node)) {
                        walk(block.children, nextPrefix, concreteContainerPath, node.name);
                    }
                    continue;
                }

                walk(node.children, wildcardPrefix, containerPath, containerName);
            }
        }
    };

    if (Array.isArray(schema.schema)) {
        walk(schema.schema, '', '', '');
    }

    return Array.from(collected);
}

function segmentsMatchPattern(targetSegs: readonly string[], patternSegs: readonly string[]): boolean {
    if (patternSegs.length === 0 || patternSegs.length > targetSegs.length) {
        return false;
    }

    for (let i = 0; i < patternSegs.length; i += 1) {
        const patternSeg = patternSegs[i];
        const targetSeg = targetSegs[i];
        if (patternSeg === undefined || targetSeg === undefined) {
            return false;
        }
        if (patternSeg !== '*' && patternSeg !== targetSeg) {
            return false;
        }
    }

    return true;
}

/**
 * Checks whether a concrete dot-path matches any exact, `*` wildcard, or parent
 * prefix redaction pattern (segment-wise, so `password` never matches `password_confirmation`).
 */
export function isPathRedacted(path: string, redactedPaths: readonly string[]): boolean {
    if (!path || redactedPaths.length === 0) {
        return false;
    }

    const targetSegs = splitSegments(path);
    if (targetSegs.length === 0) {
        return false;
    }

    for (const rawPattern of redactedPaths) {
        if (typeof rawPattern !== 'string' || !rawPattern.trim()) {
            continue;
        }
        const patternSegs = splitSegments(rawPattern.trim());
        if (segmentsMatchPattern(targetSegs, patternSegs)) {
            return true;
        }
    }

    return false;
}

function matchesAnyCompiledPattern(
    targetPath: string,
    compiledPatterns: readonly (readonly string[])[],
): boolean {
    if (!targetPath || compiledPatterns.length === 0) {
        return false;
    }
    const targetSegs = splitSegments(targetPath);
    if (targetSegs.length === 0) {
        return false;
    }
    return compiledPatterns.some((patternSegs) => segmentsMatchPattern(targetSegs, patternSegs));
}

function redactNode(
    value: unknown,
    currentPath: string,
    compiledPatterns: readonly (readonly string[])[],
    ancestors: WeakSet<object>,
): unknown {
    if (value === null || typeof value !== 'object') {
        return value;
    }

    if (isEncryptedEnvelope(value)) {
        return REDACTED_MASK;
    }

    if (typeof Blob !== 'undefined' && value instanceof Blob) {
        return value;
    }

    if (value instanceof Date) {
        return new Date(value.getTime());
    }

    if (ancestors.has(value)) {
        return '[Circular]';
    }

    ancestors.add(value);
    try {
        if (Array.isArray(value)) {
            return value.map((item, idx) => {
                const childPath = currentPath ? `${currentPath}.${idx}` : String(idx);
                if (matchesAnyCompiledPattern(childPath, compiledPatterns)) {
                    return REDACTED_MASK;
                }
                return redactNode(item, childPath, compiledPatterns, ancestors);
            });
        }

        const out: Record<string, unknown> = {};
        for (const [key, entryValue] of Object.entries(value as Record<string, unknown>)) {
            if (!isSafeKey(key)) {
                continue;
            }
            const childPath = currentPath ? `${currentPath}.${key}` : key;
            if (matchesAnyCompiledPattern(childPath, compiledPatterns)) {
                out[key] = REDACTED_MASK;
            } else {
                out[key] = redactNode(entryValue, childPath, compiledPatterns, ancestors);
            }
        }
        return out;
    } finally {
        ancestors.delete(value);
    }
}

/**
 * Returns a deep-cloned copy of `data` with exact paths, `*` wildcard repeater paths,
 * and `{ __fb_enc: string }` envelopes replaced by `REDACTED_MASK` (`'[REDACTED]'`).
 * Never mutates the input object or arrays.
 */
export function redactValues<T>(data: T, redactedPaths: readonly string[]): T {
    const compiledPatterns: string[][] = [];
    for (const raw of redactedPaths) {
        if (typeof raw !== 'string') {
            continue;
        }
        const segs = splitSegments(raw.trim());
        if (segs.length > 0 && segs.every((seg) => seg === '*' || isSafeKey(seg))) {
            compiledPatterns.push(segs);
        }
    }

    const ancestors = new WeakSet<object>();
    return redactNode(data, '', compiledPatterns, ancestors) as T;
}

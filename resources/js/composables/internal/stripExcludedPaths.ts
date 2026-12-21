import { cloneValue, deleteByPathMutable, isSafeKey } from '../../engine/path';

function deleteWildcardPath(target: unknown, segments: string[], idx: number): void {
    const segment = segments[idx];
    if (segment === undefined || typeof target !== 'object' || target === null) {
        return;
    }
    const isLast = idx === segments.length - 1;
    if (segment === '*') {
        if (Array.isArray(target)) {
            if (isLast) {
                target.length = 0;
            } else {
                for (const item of target) {
                    deleteWildcardPath(item, segments, idx + 1);
                }
            }
        }
        return;
    }
    if (Array.isArray(target) || !isSafeKey(segment)) {
        return;
    }
    const rec = target as Record<string, unknown>;
    if (isLast) {
        delete rec[segment];
        return;
    }
    deleteWildcardPath(rec[segment], segments, idx + 1);
}

export function stripExcludedPaths(
    values: Record<string, unknown>,
    excludePaths: string[],
): Record<string, unknown> {
    const cloned = cloneValue(values);
    for (const path of excludePaths) {
        if (path.includes('.*')) {
            deleteWildcardPath(cloned, path.split('.').filter(Boolean), 0);
        } else {
            deleteByPathMutable(cloned, path);
        }
    }
    return cloned;
}

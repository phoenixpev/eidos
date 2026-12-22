import type { FormulaErrorCodeV2 } from '../../types/engine';

export interface FormulaFunctionMeta {
    readonly canonical: string;
    readonly minArgs: number;
    readonly maxArgs: number | null;
    readonly allowsWildcard: boolean;
    readonly lazy: boolean;
}

export class FormulaCompileError extends Error {
    public readonly code: FormulaErrorCodeV2;

    constructor(code: FormulaErrorCodeV2, message: string) {
        super(message);
        this.name = 'FormulaCompileError';
        this.code = code;
        Object.setPrototypeOf(this, new.target.prototype);
    }
}

export function normalizeFunctionName(name: string): string {
    return name.toLowerCase().replaceAll('_', '');
}

const FUNCTION_META_LIST: readonly FormulaFunctionMeta[] = [
    { canonical: 'round', minArgs: 1, maxArgs: 2, allowsWildcard: false, lazy: false },
    { canonical: 'floor', minArgs: 1, maxArgs: 1, allowsWildcard: false, lazy: false },
    { canonical: 'ceil', minArgs: 1, maxArgs: 1, allowsWildcard: false, lazy: false },
    { canonical: 'abs', minArgs: 1, maxArgs: 1, allowsWildcard: false, lazy: false },
    { canonical: 'min', minArgs: 1, maxArgs: null, allowsWildcard: true, lazy: false },
    { canonical: 'max', minArgs: 1, maxArgs: null, allowsWildcard: true, lazy: false },
    { canonical: 'iif', minArgs: 3, maxArgs: 3, allowsWildcard: false, lazy: true },
    { canonical: 'sum', minArgs: 1, maxArgs: null, allowsWildcard: true, lazy: false },
    { canonical: 'avg', minArgs: 1, maxArgs: null, allowsWildcard: true, lazy: false },
    { canonical: 'count', minArgs: 1, maxArgs: 1, allowsWildcard: true, lazy: false },
    { canonical: 'countFilled', minArgs: 1, maxArgs: 1, allowsWildcard: true, lazy: false },
    { canonical: 'today', minArgs: 0, maxArgs: 0, allowsWildcard: false, lazy: false },
    { canonical: 'now', minArgs: 0, maxArgs: 0, allowsWildcard: false, lazy: false },
    { canonical: 'addDays', minArgs: 2, maxArgs: 2, allowsWildcard: false, lazy: false },
    { canonical: 'diffDays', minArgs: 2, maxArgs: 2, allowsWildcard: false, lazy: false },
    { canonical: 'diffYears', minArgs: 2, maxArgs: 2, allowsWildcard: false, lazy: false },
    { canonical: 'concat', minArgs: 1, maxArgs: null, allowsWildcard: false, lazy: false },
    { canonical: 'upper', minArgs: 1, maxArgs: 1, allowsWildcard: false, lazy: false },
    { canonical: 'lower', minArgs: 1, maxArgs: 1, allowsWildcard: false, lazy: false },
    { canonical: 'trim', minArgs: 1, maxArgs: 1, allowsWildcard: false, lazy: false },
    { canonical: 'len', minArgs: 1, maxArgs: 1, allowsWildcard: false, lazy: false },
    { canonical: 'substr', minArgs: 2, maxArgs: 3, allowsWildcard: false, lazy: false },
    { canonical: 'format_number', minArgs: 1, maxArgs: 3, allowsWildcard: false, lazy: false },
    { canonical: 'format_date', minArgs: 1, maxArgs: 3, allowsWildcard: false, lazy: false },
    { canonical: 'coalesce', minArgs: 1, maxArgs: null, allowsWildcard: false, lazy: true },
    { canonical: 'lookup', minArgs: 2, maxArgs: 3, allowsWildcard: false, lazy: false },
    { canonical: 'lookup_range', minArgs: 2, maxArgs: 3, allowsWildcard: false, lazy: false },
    { canonical: 'field', minArgs: 1, maxArgs: 1, allowsWildcard: true, lazy: false },
];

export const FORMULA_FUNCTION_META: ReadonlyMap<string, FormulaFunctionMeta> = new Map(
    FUNCTION_META_LIST.map((meta) => [normalizeFunctionName(meta.canonical), meta]),
);

export function resolveFunctionMeta(name: string): FormulaFunctionMeta | undefined {
    return FORMULA_FUNCTION_META.get(normalizeFunctionName(name));
}

export function listCanonicalFunctions(): string[] {
    return FUNCTION_META_LIST.map((meta) => meta.canonical).sort();
}

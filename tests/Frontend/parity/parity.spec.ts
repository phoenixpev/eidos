import { readdirSync, readFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import { evaluateConditionV2 } from '@/engine/conditions';
import {
    CONDITION_AST_OPERATORS,
    CONDITION_LEAF_OPERATORS,
    FORMULA_ERROR_CODES,
    FORMULA_FUNCTIONS,
} from '@/engine/engineRegistry';
import {
    FormulaCompileError,
    evaluateFormulaAst,
    parseFormula,
} from '@/engine/formula';
import { canonicalNumberToString } from '@/engine/numbers';
import { convertUnitByKey, getUnitDefinition } from '@/engine/units';
import { normalizeValue } from '@/engine/values';
import { ENGINE_VERSION } from '@/engine/version';
import { summarizeRecurrence } from '@/plugins/recurrence';
import type {
    ContextScalar,
    ContextValue,
    EngineJsonValue,
    EvaluationContext,
    EvaluationScope,
    LookupTableSpec,
    SchemaVariables,
} from '@/types/engine';
import type {
    ParityCase,
    ParityEnv,
    ParityFixtureFile,
    ParityRegistryFile,
} from '../../parity/types';

const REPO_ROOT = resolve(__dirname, '..', '..', '..');
const PARITY_ROOT = resolve(REPO_ROOT, 'tests/parity');
const FIXTURES_ROOT = resolve(PARITY_ROOT, 'fixtures');
const REGISTRY_PATH = resolve(PARITY_ROOT, 'registry.json');
const EMAIL_PATTERN = /[A-Za-z0-9._%+\-]+@([A-Za-z0-9.\-]+\.[A-Za-z]{2,})/g;

interface LoadedParityEntry {
    file: string;
    suite: string;
    caseData: ParityCase;
    env: ParityEnv;
}

function collectFixtureFiles(dir: string): string[] {
    const files: string[] = [];
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
        const fullPath = join(dir, entry.name);
        if (entry.isDirectory()) {
            files.push(...collectFixtureFiles(fullPath));
        } else if (entry.isFile() && entry.name.endsWith('.json')) {
            files.push(fullPath);
        }
    }
    return files.sort();
}

function loadRegistry(): ParityRegistryFile {
    const raw = readFileSync(REGISTRY_PATH, 'utf8');
    return JSON.parse(raw) as ParityRegistryFile;
}

function loadCorpus(): LoadedParityEntry[] {
    const files = collectFixtureFiles(FIXTURES_ROOT);
    const loaded: LoadedParityEntry[] = [];

    for (const file of files) {
        const raw = readFileSync(file, 'utf8');
        const parsed = JSON.parse(raw) as ParityFixtureFile;
        expect(parsed.format, `${file}: format`).toBe('fb-parity/1');
        expect(typeof parsed.suite, `${file}: suite`).toBe('string');
        expect(parsed.suite.length, `${file}: suite non-empty`).toBeGreaterThan(0);
        expect(Number.isInteger(parsed.engineVersion), `${file}: engineVersion`).toBe(true);
        expect(Array.isArray(parsed.cases), `${file}: cases`).toBe(true);

        const defaults = parsed.defaults ?? {};
        for (const caseData of parsed.cases) {
            if (caseData.since !== undefined && caseData.since > ENGINE_VERSION) {
                continue;
            }
            if (caseData.until !== undefined && caseData.until < ENGINE_VERSION) {
                continue;
            }
            loaded.push({
                file,
                suite: parsed.suite,
                caseData,
                env: {
                    ...defaults,
                    ...(caseData.env ?? {}),
                },
            });
        }
    }

    return loaded;
}

function buildScopeChain(rowPath: string): EvaluationScope {
    const segments = rowPath.split('.');
    let scope: EvaluationScope | undefined;
    let built = '';

    for (const segment of segments) {
        built = built === '' ? segment : `${built}.${segment}`;
        if (/^\d+$/.test(segment)) {
            scope = {
                rowPath: built,
                index: Number(segment),
                parent: scope,
            };
        }
    }

    return scope ?? { rowPath, index: 0 };
}

function isContextScalar(value: EngineJsonValue): value is ContextScalar {
    return (
        value === null ||
        typeof value === 'string' ||
        typeof value === 'number' ||
        typeof value === 'boolean'
    );
}

function toContextMap(
    source?: Record<string, EngineJsonValue>,
): Record<string, ContextValue> {
    const out: Record<string, ContextValue> = {};
    if (source === undefined) {
        return out;
    }
    for (const [key, value] of Object.entries(source)) {
        if (isContextScalar(value)) {
            out[key] = value;
        } else if (Array.isArray(value)) {
            out[key] = value.map((item) => (isContextScalar(item) ? item : null));
        } else {
            out[key] = null;
        }
    }
    return out;
}

function toVariables(raw?: ParityEnv['variables']): SchemaVariables {
    const userVars = toContextMap(raw?.user);
    return {
        context: toContextMap(raw?.context),
        user: {
            ...userVars,
            authenticated: userVars.authenticated === true,
        },
    };
}

function buildContext(state: Record<string, EngineJsonValue>, env: ParityEnv): EvaluationContext {
    const hiddenSet = new Set(env.hidden ?? []);
    const nowMs = Date.parse(env.now ?? '2026-01-15T12:00:00.000Z');
    const lookupTables: Record<string, LookupTableSpec> = {};

    if (env.lookupTables !== undefined) {
        for (const [name, spec] of Object.entries(env.lookupTables)) {
            if (spec.type === 'map') {
                lookupTables[name] = {
                    type: 'map',
                    entries: spec.entries as Record<string, string | number | boolean | null>,
                    default: spec.default,
                };
            } else {
                lookupTables[name] = {
                    type: 'ranges',
                    entries: spec.entries as Array<[number, string | number | boolean | null]>,
                    default: spec.default,
                };
            }
        }
    }

    return {
        state,
        scope: env.scope !== undefined ? buildScopeChain(env.scope.row) : undefined,
        computed: env.computed ?? {},
        variables: toVariables(env.variables),
        lookupTables,
        serverFlags: env.serverFlags ?? {},
        isHidden: (concretePath: string): boolean => hiddenSet.has(concretePath),
        engine: {
            timezone: env.timezone ?? 'UTC',
            locale: env.locale ?? 'en',
            now: (): number => nowMs,
        },
    };
}

function strictParityEqual(actual: unknown, expected: unknown): boolean {
    if (actual === null || expected === null) {
        return actual === null && expected === null;
    }

    if (typeof actual === 'number' && typeof expected === 'number') {
        if (Object.is(actual, -0) !== Object.is(expected, -0)) {
            return false;
        }
        return Number.isFinite(actual) && Number.isFinite(expected) && actual === expected;
    }

    if (typeof actual !== typeof expected) {
        return false;
    }

    if (Array.isArray(actual) || Array.isArray(expected)) {
        if (!Array.isArray(actual) || !Array.isArray(expected)) {
            return false;
        }
        if (actual.length !== expected.length) {
            return false;
        }
        return actual.every((item, idx) => strictParityEqual(item, expected[idx]));
    }

    if (typeof actual === 'object' && typeof expected === 'object') {
        const aRec = actual as Record<string, unknown>;
        const bRec = expected as Record<string, unknown>;
        const aKeys = Object.keys(aRec).sort();
        const bKeys = Object.keys(bRec).sort();
        if (aKeys.length !== bKeys.length) {
            return false;
        }
        return aKeys.every(
            (key, idx) => key === bKeys[idx] && strictParityEqual(aRec[key], bRec[key]),
        );
    }

    return actual === expected;
}

function countAstOps(node: unknown, counts: Record<string, number>): void {
    if (typeof node !== 'object' || node === null || Array.isArray(node)) {
        return;
    }
    const rec = node as Record<string, unknown>;
    if (typeof rec.op === 'string' && Object.prototype.hasOwnProperty.call(counts, rec.op)) {
        counts[rec.op] = (counts[rec.op] ?? 0) + 1;
    }
    if (Array.isArray(rec.rules)) {
        for (const child of rec.rules) {
            countAstOps(child, counts);
        }
    }
    if (rec.rule !== undefined) {
        countAstOps(rec.rule, counts);
    }
    if (rec.where !== undefined) {
        countAstOps(rec.where, counts);
    }
}

function findRealEmails(value: unknown, caseId: string, hits: string[]): void {
    if (typeof value === 'string') {
        EMAIL_PATTERN.lastIndex = 0;
        let match: RegExpExecArray | null;
        while ((match = EMAIL_PATTERN.exec(value)) !== null) {
            const domain = (match[1] ?? '').toLowerCase();
            if (!domain.startsWith('example.')) {
                hits.push(`${caseId}: ${match[0]}`);
            }
        }
        return;
    }
    if (Array.isArray(value)) {
        for (const item of value) {
            findRealEmails(item, caseId, hits);
        }
        return;
    }
    if (typeof value === 'object' && value !== null) {
        for (const item of Object.values(value)) {
            findRealEmails(item, caseId, hits);
        }
    }
}

function runSingleCase(entry: LoadedParityEntry): string | null {
    const { suite, caseData, env } = entry;
    const label = `${suite} › [${caseData.id}]`;
    const tzSuffix = caseData.tags?.includes('tzdata') ? ' (possible tzdata skew)' : '';

    if (caseData.kind === 'normalize') {
        const actual = normalizeValue(caseData.input);
        if (!strictParityEqual(actual, caseData.expect)) {
            return `${label} expected ${JSON.stringify(caseData.expect)}, got ${JSON.stringify(actual)}${tzSuffix}`;
        }
        return null;
    }

    if (caseData.kind === 'canonical_number') {
        const actual = canonicalNumberToString(caseData.input);
        if (actual !== caseData.expect) {
            return `${label} expected ${JSON.stringify(caseData.expect)}, got ${JSON.stringify(actual)}${tzSuffix}`;
        }
        return null;
    }

    if (caseData.kind === 'unit_convert') {
        if (caseData.dimension !== undefined) {
            const fromDef = getUnitDefinition(caseData.from);
            const toDef = getUnitDefinition(caseData.to);
            if (fromDef === null || fromDef.dimension !== caseData.dimension) {
                return `${label} unit [${caseData.from}] does not belong to dimension [${caseData.dimension}]${tzSuffix}`;
            }
            if (toDef === null || toDef.dimension !== caseData.dimension) {
                return `${label} unit [${caseData.to}] does not belong to dimension [${caseData.dimension}]${tzSuffix}`;
            }
        }
        const outcome = convertUnitByKey(caseData.value, caseData.from, caseData.to, {
            precision: caseData.precision,
        });
        if (!outcome.ok) {
            return `${label} unexpected error [${outcome.reason}]${tzSuffix}`;
        }
        const tolerance = caseData.tolerance ?? 1e-9;
        if (Math.abs(outcome.value - caseData.expect) > tolerance) {
            return `${label} expected ${JSON.stringify(caseData.expect)}, got ${JSON.stringify(outcome.value)}${tzSuffix}`;
        }
        return null;
    }

    if (caseData.kind === 'recurrence_summary') {
        const actual = summarizeRecurrence(caseData.rrule, {
            allDay: caseData.allDay ?? false,
            tzid: caseData.tzid ?? null,
            exdatesCount: caseData.exdatesCount ?? 0,
        });
        if (actual !== caseData.expect) {
            return `${label} expected ${JSON.stringify(caseData.expect)}, got ${JSON.stringify(actual)}${tzSuffix}`;
        }
        return null;
    }

    const ctx = buildContext(caseData.state, env);

    if (caseData.kind === 'condition') {
        const actual = evaluateConditionV2(caseData.ast, ctx);
        if (actual !== caseData.expect) {
            return `${label} expected ${String(caseData.expect)}, got ${String(actual)}${tzSuffix}`;
        }
        return null;
    }

    const serverOnlyTables = env.allowServerOnly
        ? []
        : Object.entries(env.lookupTables ?? {})
              .filter(([, spec]) => spec.serverOnly === true)
              .map(([name]) => name);

    try {
        const ast = parseFormula(caseData.expression, {
            inRowScope: ctx.scope !== undefined,
            lookupTables: ctx.lookupTables,
            serverOnlyTables,
            knownReferences: env.knownReferences,
        });
        const actual = evaluateFormulaAst(ast, ctx);

        if ('expectError' in caseData && caseData.expectError !== undefined) {
            return `${label} expected error [${caseData.expectError}], got value ${JSON.stringify(actual)}${tzSuffix}`;
        }

        if (!strictParityEqual(actual, caseData.expect)) {
            return `${label} expected ${JSON.stringify(caseData.expect)}, got ${JSON.stringify(actual)}${tzSuffix}`;
        }

        if (caseData.expectCanonical !== undefined) {
            if (typeof actual !== 'number') {
                return `${label} expectCanonical requires numeric result, got ${typeof actual}${tzSuffix}`;
            }
            const canonical = canonicalNumberToString(actual);
            if (canonical !== caseData.expectCanonical) {
                return `${label} expected canonical [${caseData.expectCanonical}], got [${canonical}]${tzSuffix}`;
            }
        }

        return null;
    } catch (error) {
        if (error instanceof FormulaCompileError) {
            if (!('expectError' in caseData) || caseData.expectError === undefined) {
                return `${label} unexpected error [${error.code}]: ${error.message}${tzSuffix}`;
            }
            if (error.code !== caseData.expectError) {
                return `${label} expected error [${caseData.expectError}], got [${error.code}]: ${error.message}${tzSuffix}`;
            }
            return null;
        }
        throw error;
    }
}

describe('Engine v2 cross-language parity corpus (fb-parity/1)', () => {
    const registry = loadRegistry();
    const corpus = loadCorpus();

    it('keeps registry.json strictly synced with TS engineRegistry.ts', () => {
        expect(registry.engineVersion).toBe(ENGINE_VERSION);
        expect([...registry.operators].sort()).toEqual([...CONDITION_LEAF_OPERATORS].sort());
        expect(
            [...registry.operators, ...registry.quantifiers, ...registry.combinators].sort(),
        ).toEqual([...CONDITION_AST_OPERATORS].sort());
        expect([...registry.functions].sort()).toEqual([...FORMULA_FUNCTIONS].sort());
        expect([...registry.errorCodes].sort()).toEqual([...FORMULA_ERROR_CODES].sort());
    });

    it('meets all corpus size, uniqueness, PII, and coverage minimums with zero skips', () => {
        const seenIds = new Set<string>();
        const duplicates: string[] = [];
        const badEmails: string[] = [];
        const suiteCounts: Record<string, number> = {};
        const opCounts: Record<string, number> = {};
        const fnCounts: Record<string, number> = {};
        const fnByNormalized = new Map<string, string>();
        const errorCounts: Record<string, number> = {};
        const formatLocales = new Set<string>();
        let skipCount = 0;

        for (const op of [...registry.operators, ...registry.quantifiers, ...registry.combinators]) {
            opCounts[op] = 0;
        }
        for (const fn of registry.functions) {
            fnCounts[fn] = 0;
            fnByNormalized.set(fn.toLowerCase().replaceAll('_', ''), fn);
        }
        for (const code of registry.errorCodes) {
            errorCounts[code] = 0;
        }

        const fnCallRe = /\b([A-Za-z_][A-Za-z0-9_]*)\s*\(/g;
        const localeArgRe = /'([a-z]{2}(?:[-_][A-Za-z]{2})?)'\s*\)/;

        for (const entry of corpus) {
            const { suite, caseData, env } = entry;
            suiteCounts[suite] = (suiteCounts[suite] ?? 0) + 1;

            if (seenIds.has(caseData.id)) {
                duplicates.push(caseData.id);
            }
            seenIds.add(caseData.id);

            if (caseData.skip !== undefined) {
                skipCount += 1;
            }

            findRealEmails(caseData, caseData.id, badEmails);

            if (caseData.kind === 'condition') {
                countAstOps(caseData.ast, opCounts);
            }

            if (caseData.kind === 'formula') {
                fnCallRe.lastIndex = 0;
                let match: RegExpExecArray | null;
                while ((match = fnCallRe.exec(caseData.expression)) !== null) {
                    const rawName = match[1] ?? '';
                    const canonical = fnByNormalized.get(rawName.toLowerCase().replaceAll('_', ''));
                    if (canonical !== undefined) {
                        fnCounts[canonical] = (fnCounts[canonical] ?? 0) + 1;
                    }
                }

                if ('expectError' in caseData && caseData.expectError !== undefined) {
                    errorCounts[caseData.expectError] =
                        (errorCounts[caseData.expectError] ?? 0) + 1;
                }

                if (suite === 'formulas/format') {
                    if (env.locale !== undefined) {
                        formatLocales.add(env.locale);
                    }
                    const locMatch = localeArgRe.exec(caseData.expression);
                    if (locMatch?.[1] !== undefined) {
                        formatLocales.add(locMatch[1].replaceAll('_', '-'));
                    }
                }
            }
        }

        expect(seenIds.size).toBeGreaterThanOrEqual(1100);
        expect(duplicates).toEqual([]);
        expect(skipCount).toBe(0);
        expect(badEmails).toEqual([]);

        const lowOps = Object.entries(opCounts).filter(([, count]) => count < 5);
        const lowFns = Object.entries(fnCounts).filter(([, count]) => count < 5);
        const missingErrors = Object.entries(errorCounts).filter(([, count]) => count < 1);
        expect(lowOps).toEqual([]);
        expect(lowFns).toEqual([]);
        expect(missingErrors).toEqual([]);

        expect(suiteCounts['conditions/quantifiers'] ?? 0).toBeGreaterThanOrEqual(60);
        expect(
            (suiteCounts['conditions/dates'] ?? 0) + (suiteCounts['formulas/dates'] ?? 0),
        ).toBeGreaterThanOrEqual(120);
        expect(suiteCounts['conditions/length'] ?? 0).toBeGreaterThanOrEqual(30);
        expect(suiteCounts['formulas/arithmetic'] ?? 0).toBeGreaterThanOrEqual(80);
        expect(suiteCounts['formulas/functions'] ?? 0).toBeGreaterThanOrEqual(150);
        expect(suiteCounts['formulas/strings-unicode'] ?? 0).toBeGreaterThanOrEqual(40);
        expect(suiteCounts['formulas/format'] ?? 0).toBeGreaterThanOrEqual(60);
        expect(formatLocales.size).toBeGreaterThanOrEqual(8);
        expect(suiteCounts['formulas/errors'] ?? 0).toBeGreaterThanOrEqual(40);
    });

    it('passes every fb-parity/1 fixture case in TS Engine v2', () => {
        const failures: string[] = [];
        for (const entry of corpus) {
            const failure = runSingleCase(entry);
            if (failure !== null) {
                failures.push(failure);
            }
        }

        expect(
            failures,
            `TS Engine v2 parity failures (${failures.length}/${corpus.length}):\n${failures.slice(0, 50).join('\n')}`,
        ).toEqual([]);
    });
});

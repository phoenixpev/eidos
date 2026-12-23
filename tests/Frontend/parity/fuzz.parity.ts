import { spawnSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import { evaluateConditionV2 } from '@/engine/conditions';
import { FORMULA_ERROR_CODES } from '@/engine/engineRegistry';
import {
    FormulaCompileError,
    evaluateFormulaAst,
    parseFormula,
} from '@/engine/formula';
import { canonicalNumberToString } from '@/engine/numbers';
import { normalizeValue } from '@/engine/values';
import type {
    ConditionAstV2,
    ContextScalar,
    ContextValue,
    EngineJsonValue,
    EvaluationContext,
    FormulaErrorCodeV2,
    LookupTableSpec,
    SchemaVariables,
} from '@/types/engine';
import type {
    ParityEnv,
    ParityEvalResponse,
    ParityFixtureFile,
} from '../../parity/types';

const REPO_ROOT = resolve(__dirname, '..', '..', '..');
const ENGINE_EVAL_SCRIPT = resolve(REPO_ROOT, 'scripts/engine-eval.php');
const REGRESSIONS_DIR = resolve(REPO_ROOT, 'tests/parity/fixtures/regressions');

const DEFAULT_SEED = 20261220;
const DEFAULT_RUNS = 2000;

const TIMEZONES = ['UTC', 'Europe/London', 'America/New_York', 'Australia/Lord_Howe'] as const;
const LOCALES = ['en', 'en-GB', 'en-US', 'de-DE', 'fr-FR', 'es-ES', 'hi-IN', 'ja-JP'] as const;
const NOW_INSTANTS = [
    '2026-01-15T12:00:00.000Z',
    '2026-03-08T06:30:00.000Z',
    '2026-03-29T00:45:00.000Z',
    '2026-04-04T14:45:00.000Z',
    '2026-06-15T23:30:00.000Z',
    '2026-10-03T15:30:00.000Z',
    '2026-10-25T00:30:00.000Z',
    '2026-11-01T05:30:00.000Z',
] as const;

const SAMPLE_STRINGS = [
    'alpha',
    'BETA',
    '  spaced  ',
    '\u00A0nbsp\u200B',
    'café',
    'CAFÉ',
    'MÜLLER',
    '😀🚀',
    'e\u0301',
    '日本語',
    '',
    '0',
    '1',
    '42',
    '1e2',
    'yes',
    'no',
    'true',
    'false',
] as const;

const SAMPLE_DATES = [
    '2024-02-29',
    '2026-01-01',
    '2026-02-28',
    '2026-03-08T02:30:00',
    '2026-03-29T01:30:00',
    '2026-04-05T01:45:00',
    '2026-06-15',
    '2026-06-15T23:00:00Z',
    '2026-10-04T02:15:00',
    '2026-10-25T01:30:00',
    '2026-11-01T01:30:00',
    '2026-12-31',
    '09:30',
    '17:00:00',
] as const;

const SAMPLE_NUMBERS = [0, -0, 1, -1, 2, -2.5, 0.5, 1.005, 10, 42, -17, 100, 1234.567, 1e-7, 1e5] as const;

const SAFE_REGEXES = [
    '^\\d+$',
    '^\\w+$',
    '^\\p{L}+$',
    '^[a-z]+$',
    '^(alpha|beta)$',
    '^café$',
    '\\d{2}',
] as const;

const DATE_PATTERNS = [
    'yyyy-MM-dd',
    'dd MMM yyyy',
    'EEEE d MMMM yyyy',
    'HH:mm:ss',
    'h:mm a',
    "yyyy''MM''dd",
] as const;

type FuzzPayload =
    | {
          kind: 'condition';
          ast: ConditionAstV2;
          state: Record<string, EngineJsonValue>;
          env: ParityEnv;
      }
    | {
          kind: 'formula';
          expression: string;
          state: Record<string, EngineJsonValue>;
          env: ParityEnv;
      }
    | {
          kind: 'normalize';
          input: EngineJsonValue;
          state: Record<string, EngineJsonValue>;
          env: ParityEnv;
      }
    | {
          kind: 'canonical_number';
          input: number;
          state: Record<string, EngineJsonValue>;
          env: ParityEnv;
      };

class SeededRng {
    private state: number;

    constructor(seed: number) {
        this.state = seed >>> 0;
    }

    next(): number {
        this.state = (this.state + 0x6d2b79f5) >>> 0;
        let t = Math.imul(this.state ^ (this.state >>> 15), 1 | this.state);
        t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    }

    int(min: number, maxInclusive: number): number {
        return min + Math.floor(this.next() * (maxInclusive - min + 1));
    }

    bool(probability = 0.5): boolean {
        return this.next() < probability;
    }

    pick<T>(items: readonly T[]): T {
        const idx = this.int(0, items.length - 1);
        const item = items[idx];
        if (item === undefined) {
            throw new Error('Cannot pick from empty array.');
        }
        return item;
    }
}

function defaultLookupTables(): NonNullable<ParityEnv['lookupTables']> {
    return {
        rates: { type: 'map', entries: { GB: 0.2, US: 0.08, DE: 0.19, '10': 0.1 }, default: 0 },
        tiers: { type: 'ranges', entries: [[0, 'bronze'], [10, 'silver'], [50, 'gold']], default: 'none' },
    };
}

function genScalar(rng: SeededRng): EngineJsonValue {
    const kind = rng.int(0, 4);
    switch (kind) {
        case 0:
            return null;
        case 1:
            return rng.bool();
        case 2:
            return rng.pick(SAMPLE_NUMBERS);
        case 3:
            return rng.pick(SAMPLE_STRINGS);
        default:
            return rng.pick(SAMPLE_DATES);
    }
}

function genEnv(rng: SeededRng): ParityEnv {
    const hidden: string[] = [];
    if (rng.bool(0.2)) hidden.push('n');
    if (rng.bool(0.15)) hidden.push('s');
    if (rng.bool(0.1)) hidden.push('items.0');

    return {
        timezone: rng.pick(TIMEZONES),
        locale: rng.pick(LOCALES),
        now: rng.pick(NOW_INSTANTS),
        hidden,
        serverFlags: {
            flagA: rng.bool(),
            flagB: rng.bool(),
            'flagA@items.0': rng.bool(),
        },
        variables: {
            context: {
                tier: rng.pick(['free', 'pro']),
                limit: rng.pick([5, 10, 50]),
            },
            user: {
                authenticated: rng.bool(),
            },
        },
        lookupTables: defaultLookupTables(),
    };
}

function genState(rng: SeededRng): Record<string, EngineJsonValue> {
    const rowCount = rng.int(0, 4);
    const items: EngineJsonValue[] = [];
    for (let i = 0; i < rowCount; i += 1) {
        items.push({
            qty: rng.bool(0.8) ? rng.int(0, 10) : null,
            price: rng.pick(SAMPLE_NUMBERS),
            active: rng.bool(),
            name: rng.pick(SAMPLE_STRINGS),
        });
    }

    return {
        n: rng.bool(0.85) ? rng.pick(SAMPLE_NUMBERS) : null,
        m: rng.bool(0.85) ? rng.pick(SAMPLE_NUMBERS) : null,
        s: rng.bool(0.85) ? rng.pick(SAMPLE_STRINGS) : null,
        b: rng.bool(0.85) ? rng.bool() : null,
        d: rng.bool(0.85) ? rng.pick(SAMPLE_DATES) : null,
        tags: Array.from({ length: rng.int(0, 3) }, () => rng.pick(['a', 'b', 'c', 'ALPHA', '1'])),
        items,
    };
}

function genLeafCondition(rng: SeededRng, inRow: boolean): ConditionAstV2 {
    const field = inRow
        ? rng.pick(['$.qty', '$.price', '$.active', '$.name', '$index', '../n'])
        : rng.pick(['n', 'm', 's', 'b', 'd', 'tags', '$context.tier', '$user.authenticated']);

    const choice = rng.int(0, 16);
    switch (choice) {
        case 0:
            return { op: 'equals', field, value: genScalar(rng), ...(rng.bool(0.3) ? { ci: true } : {}) };
        case 1:
            return { op: 'not_equals', field, value: genScalar(rng), ...(rng.bool(0.3) ? { ci: true } : {}) };
        case 2:
            return { op: 'gt', field: inRow ? '$.price' : 'n', value: rng.pick(SAMPLE_NUMBERS) };
        case 3:
            return { op: 'gte', field: inRow ? '$.price' : 'n', value: rng.pick(SAMPLE_NUMBERS) };
        case 4:
            return { op: 'lt', field: inRow ? '$.price' : 'n', value: rng.pick(SAMPLE_NUMBERS) };
        case 5:
            return { op: 'lte', field: inRow ? '$.price' : 'n', value: rng.pick(SAMPLE_NUMBERS) };
        case 6:
            return { op: 'filled', field };
        case 7:
            return { op: 'empty', field };
        case 8:
            return { op: 'is_true', field: inRow ? '$.active' : 'b' };
        case 9:
            return { op: 'is_false', field: inRow ? '$.active' : 'b' };
        case 10:
            return {
                op: rng.pick(['in', 'not_in'] as const),
                field: 's',
                value: [rng.pick(SAMPLE_STRINGS), rng.pick(SAMPLE_STRINGS)],
                ...(rng.bool(0.3) ? { ci: true } : {}),
            };
        case 11:
            return {
                op: rng.pick(['contains', 'not_contains', 'starts_with', 'ends_with'] as const),
                field: inRow ? '$.name' : 's',
                value: rng.pick(['a', 'A', 'e', 'é', '😀', '']),
                ...(rng.bool(0.4) ? { ci: true } : {}),
            };
        case 12:
            return {
                op: 'regex',
                field: inRow ? '$.name' : 's',
                value: rng.pick(SAFE_REGEXES),
                ...(rng.bool(0.4) ? { flags: 'i' as const } : {}),
            };
        case 13:
            return {
                op: rng.pick(['before', 'after', 'on_or_before', 'on_or_after'] as const),
                field: 'd',
                value: rng.bool(0.6)
                    ? rng.pick(SAMPLE_DATES)
                    : { relative: 'today' as const, offsetDays: rng.int(-5, 5) },
            };
        case 14:
            return {
                op: rng.pick(['within_last_days', 'within_next_days'] as const),
                field: 'd',
                value: rng.int(0, 14),
            };
        case 15:
            return {
                op: rng.pick(['length_eq', 'length_gt', 'length_gte', 'length_lt', 'length_lte'] as const),
                field: inRow ? '$.name' : rng.pick(['s', 'tags']),
                value: rng.int(0, 8),
            };
        default:
            return { op: 'server', key: rng.pick(['flagA', 'flagB', 'missing']) };
    }
}

function genConditionAst(rng: SeededRng, depth: number, inRow: boolean): ConditionAstV2 {
    if (depth <= 0) {
        return genLeafCondition(rng, inRow);
    }

    const roll = rng.int(0, 8);
    if (roll <= 3) {
        return genLeafCondition(rng, inRow);
    }
    if (roll === 4) {
        return {
            op: rng.pick(['and', 'or'] as const),
            rules: Array.from({ length: rng.int(1, 3) }, () => genConditionAst(rng, depth - 1, inRow)),
        };
    }
    if (roll === 5) {
        return { op: 'not', rule: genConditionAst(rng, depth - 1, inRow) };
    }
    if (roll === 6 && !inRow) {
        return {
            op: rng.pick(['any', 'all', 'none'] as const),
            field: 'items',
            where: genConditionAst(rng, Math.min(depth - 1, 1), true),
        };
    }
    if (roll === 7 && !inRow) {
        return {
            op: 'count',
            field: 'items',
            cmp: rng.pick(['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte'] as const),
            value: rng.int(0, 4),
            where: genLeafCondition(rng, true),
        };
    }
    return { op: 'const', value: rng.bool() };
}

function quoteStr(s: string): string {
    return `'${s
        .replaceAll('\\', '\\\\')
        .replaceAll("'", "\\'")
        .replaceAll('\n', '\\n')
        .replaceAll('\t', '\\t')}'`;
}

function genFormulaAtom(rng: SeededRng): string {
    const kind = rng.int(0, 6);
    switch (kind) {
        case 0:
            return rng.pick(['0', '1', '2', '3.5', '10', '1.005', '1e2', '42', '0.1', '0.2']);
        case 1:
            return quoteStr(rng.pick(SAMPLE_STRINGS));
        case 2:
            return rng.pick(['true', 'false', 'null']);
        case 3:
            return rng.pick(['n', 'm', 's', 'b', 'd', '$context.limit']);
        case 4:
            return rng.pick([
                'sum(items.*.price)',
                'avg(items.*.price)',
                'min(items.*.price)',
                'max(items.*.price)',
                'count(items)',
                'countFilled(items.*.qty)',
            ]);
        case 5:
            return rng.pick(['today()', 'now()']);
        default:
            return quoteStr(rng.pick(SAMPLE_DATES));
    }
}

function genFormulaExpr(rng: SeededRng, depth: number): string {
    if (depth <= 0) {
        return genFormulaAtom(rng);
    }

    const roll = rng.int(0, 14);
    switch (roll) {
        case 0:
        case 1:
            return `(${genFormulaExpr(rng, depth - 1)} ${rng.pick(['+', '-', '*', '/', '%'])} ${genFormulaExpr(rng, depth - 1)})`;
        case 2:
            return `(${genFormulaExpr(rng, depth - 1)} ${rng.pick(['==', '!=', '<', '<=', '>', '>='])} ${genFormulaExpr(rng, depth - 1)})`;
        case 3:
            return `(${genFormulaExpr(rng, depth - 1)} ${rng.pick(['&&', '||'])} ${genFormulaExpr(rng, depth - 1)})`;
        case 4:
            return `${rng.pick(['-', '!'])}${genFormulaAtom(rng)}`;
        case 5:
            return `round(${genFormulaExpr(rng, depth - 1)}, ${rng.int(-2, 3)})`;
        case 6:
            return `${rng.pick(['floor', 'ceil', 'abs'])}(${genFormulaExpr(rng, depth - 1)})`;
        case 7:
            return `iif(${genFormulaExpr(rng, depth - 1)}, ${genFormulaExpr(rng, depth - 1)}, ${genFormulaExpr(rng, depth - 1)})`;
        case 8:
            return `coalesce(${genFormulaExpr(rng, depth - 1)}, ${genFormulaExpr(rng, depth - 1)})`;
        case 9:
            return `${rng.pick(['upper', 'lower', 'trim', 'len'])}(${genFormulaAtom(rng)})`;
        case 10:
            return `substr(${quoteStr(rng.pick(SAMPLE_STRINGS))}, ${rng.int(-3, 4)}, ${rng.int(-1, 4)})`;
        case 11:
            return `concat(${genFormulaAtom(rng)}, ${genFormulaAtom(rng)})`;
        case 12:
            return `${rng.pick(['diffDays', 'diffYears'])}(${quoteStr(rng.pick(SAMPLE_DATES))}, ${quoteStr(rng.pick(SAMPLE_DATES))})`;
        case 13:
            return `addDays(${quoteStr(rng.pick(SAMPLE_DATES))}, ${rng.int(-10, 10)})`;
        default:
            if (rng.bool()) {
                return `format_number(${rng.pick(SAMPLE_NUMBERS)}, ${rng.int(-2, 3)}, ${quoteStr(rng.pick(LOCALES))})`;
            }
            if (rng.bool()) {
                return `format_date(${quoteStr(rng.pick(SAMPLE_DATES))}, ${quoteStr(rng.pick(DATE_PATTERNS))}, ${quoteStr(rng.pick(LOCALES))})`;
            }
            return rng.bool()
                ? `lookup('rates', ${quoteStr(rng.pick(['GB', 'US', 'XX', '10']))})`
                : `lookup_range('tiers', ${rng.pick(SAMPLE_NUMBERS)})`;
    }
}

function genPayload(rng: SeededRng): FuzzPayload {
    const state = genState(rng);
    const env = genEnv(rng);
    const roll = rng.next();

    if (roll < 0.45) {
        return { kind: 'condition', ast: genConditionAst(rng, 2, false), state, env };
    }
    if (roll < 0.9) {
        return { kind: 'formula', expression: genFormulaExpr(rng, 2), state, env };
    }
    if (roll < 0.96) {
        return {
            kind: 'normalize',
            input: rng.bool() ? genScalar(rng) : [genScalar(rng), genScalar(rng)],
            state: {},
            env: {},
        };
    }
    return {
        kind: 'canonical_number',
        input: rng.pick(SAMPLE_NUMBERS),
        state: {},
        env: {},
    };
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

function evalTs(payload: FuzzPayload): ParityEvalResponse {
    if (payload.kind === 'normalize') {
        return { ok: true, value: normalizeValue(payload.input) };
    }
    if (payload.kind === 'canonical_number') {
        return { ok: true, value: canonicalNumberToString(payload.input) };
    }

    const hiddenSet = new Set(payload.env.hidden ?? []);
    const nowMs = Date.parse(payload.env.now ?? '2026-01-15T12:00:00.000Z');
    const lookupTables: Record<string, LookupTableSpec> = {};
    for (const [name, spec] of Object.entries(payload.env.lookupTables ?? {})) {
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

    const ctx: EvaluationContext = {
        state: payload.state,
        computed: payload.env.computed ?? {},
        variables: toVariables(payload.env.variables),
        lookupTables,
        serverFlags: payload.env.serverFlags ?? {},
        isHidden: (path: string): boolean => hiddenSet.has(path),
        engine: {
            timezone: payload.env.timezone ?? 'UTC',
            locale: payload.env.locale ?? 'en',
            now: (): number => nowMs,
        },
    };

    if (payload.kind === 'condition') {
        return { ok: true, value: evaluateConditionV2(payload.ast, ctx) };
    }

    try {
        const ast = parseFormula(payload.expression, {
            inRowScope: false,
            lookupTables: ctx.lookupTables,
        });
        return { ok: true, value: evaluateFormulaAst(ast, ctx) };
    } catch (error) {
        if (error instanceof FormulaCompileError) {
            return { ok: false, error: error.code, message: error.message };
        }
        return {
            ok: false,
            error: 'E_INTERNAL',
            message: error instanceof Error ? error.message : String(error),
        };
    }
}

function evalPhpBatch(payloads: readonly FuzzPayload[]): ParityEvalResponse[] {
    const input = `${payloads.map((p) => JSON.stringify(p)).join('\n')}\n`;
    const proc = spawnSync('php', [ENGINE_EVAL_SCRIPT], {
        cwd: REPO_ROOT,
        input,
        encoding: 'utf8',
        maxBuffer: 64 * 1024 * 1024,
    });

    if (proc.error) {
        throw new Error(`Failed to spawn php scripts/engine-eval.php: ${proc.error.message}`);
    }
    if (proc.status !== 0) {
        throw new Error(
            `scripts/engine-eval.php exited with status ${String(proc.status)}:\n${proc.stderr}`,
        );
    }

    const lines = proc.stdout
        .split(/\r?\n/)
        .map((line) => line.trim())
        .filter((line) => line !== '');
    if (lines.length !== payloads.length) {
        throw new Error(
            `Expected ${payloads.length} JSONL responses from engine-eval.php, got ${lines.length}.`,
        );
    }

    return lines.map((line) => JSON.parse(line) as ParityEvalResponse);
}

function isFormulaErrorCode(value: string): value is FormulaErrorCodeV2 {
    return (FORMULA_ERROR_CODES as readonly string[]).includes(value);
}

function strictEqualValue(actual: unknown, expected: unknown): boolean {
    if (actual === null || expected === null) {
        return actual === null && expected === null;
    }
    if (typeof actual === 'number' && typeof expected === 'number') {
        if (Object.is(actual, -0) !== Object.is(expected, -0)) {
            return false;
        }
        return actual === expected;
    }
    if (typeof actual !== typeof expected) {
        return false;
    }
    if (Array.isArray(actual) || Array.isArray(expected)) {
        return (
            Array.isArray(actual) &&
            Array.isArray(expected) &&
            actual.length === expected.length &&
            actual.every((item, idx) => strictEqualValue(item, expected[idx]))
        );
    }
    if (typeof actual === 'object' && typeof expected === 'object') {
        const aRec = actual as Record<string, unknown>;
        const bRec = expected as Record<string, unknown>;
        const aKeys = Object.keys(aRec).sort();
        const bKeys = Object.keys(bRec).sort();
        return (
            aKeys.length === bKeys.length &&
            aKeys.every((key, idx) => key === bKeys[idx] && strictEqualValue(aRec[key], bRec[key]))
        );
    }
    return actual === expected;
}

function responsesMatch(ts: ParityEvalResponse, php: ParityEvalResponse): boolean {
    if (ts.ok !== php.ok) {
        return false;
    }
    if (!ts.ok && !php.ok) {
        return ts.error === php.error;
    }
    if (ts.ok && php.ok) {
        return strictEqualValue(ts.value, php.value);
    }
    return false;
}

function isDivergent(payload: FuzzPayload): boolean {
    const ts = evalTs(payload);
    const [php] = evalPhpBatch([payload]);
    if (php === undefined) {
        throw new Error('Missing PHP response during shrinking.');
    }
    return !responsesMatch(ts, php);
}

function shrinkPayload(initial: FuzzPayload): FuzzPayload {
    let best = initial;

    // 1. Drop unused state keys
    for (const key of Object.keys(best.state)) {
        const nextState: Record<string, EngineJsonValue> = {};
        for (const [k, v] of Object.entries(best.state)) {
            if (k !== key) {
                nextState[k] = v;
            }
        }
        const candidate: FuzzPayload = { ...best, state: nextState };
        if (isDivergent(candidate)) {
            best = candidate;
        }
    }

    // 2. Drop unnecessary env entries
    if (best.env.hidden !== undefined && best.env.hidden.length > 0) {
        const candidate: FuzzPayload = { ...best, env: { ...best.env, hidden: [] } };
        if (isDivergent(candidate)) {
            best = candidate;
        }
    }
    if (best.env.lookupTables !== undefined) {
        const candidate: FuzzPayload = { ...best, env: { ...best.env, lookupTables: {} } };
        if (isDivergent(candidate)) {
            best = candidate;
        }
    }
    if (best.env.serverFlags !== undefined) {
        const candidate: FuzzPayload = { ...best, env: { ...best.env, serverFlags: {} } };
        if (isDivergent(candidate)) {
            best = candidate;
        }
    }

    // 3. Shrink condition AST or formula expression structurally toward a minimal failing node
    if (best.kind === 'condition') {
        let shrunk = true;
        while (shrunk) {
            shrunk = false;
            const node = best.ast;
            const children: ConditionAstV2[] = [];
            if (node.op === 'and' || node.op === 'or') {
                children.push(...node.rules);
            } else if (node.op === 'not') {
                children.push(node.rule);
            } else if (node.op === 'any' || node.op === 'all' || node.op === 'none') {
                children.push(node.where);
            } else if (node.op === 'count' && node.where !== undefined) {
                children.push(node.where);
            }
            for (const child of children) {
                const candidate: FuzzPayload = { ...best, ast: child };
                if (isDivergent(candidate)) {
                    best = candidate;
                    shrunk = true;
                    break;
                }
            }
        }
    } else if (best.kind === 'formula') {
        let shrunk = true;
        while (shrunk) {
            shrunk = false;
            const expr = best.expression.trim();
            const candidates: string[] = [];
            if (expr.startsWith('(') && expr.endsWith(')')) {
                candidates.push(expr.slice(1, -1));
            }
            const openIdx = expr.indexOf('(');
            const closeIdx = expr.lastIndexOf(')');
            if (openIdx > 0 && closeIdx > openIdx + 1) {
                const inner = expr.slice(openIdx + 1, closeIdx);
                let depth = 0;
                let start = 0;
                for (let i = 0; i < inner.length; i += 1) {
                    const ch = inner.charAt(i);
                    if (ch === '(') depth += 1;
                    else if (ch === ')') depth -= 1;
                    else if (ch === ',' && depth === 0) {
                        candidates.push(inner.slice(start, i).trim());
                        start = i + 1;
                    }
                }
                candidates.push(inner.slice(start).trim());
            }
            for (const sub of candidates) {
                if (sub === '' || sub === best.expression || sub.length >= best.expression.length) {
                    continue;
                }
                const candidate: FuzzPayload = { ...best, expression: sub };
                if (isDivergent(candidate)) {
                    best = candidate;
                    shrunk = true;
                    break;
                }
            }
        }
    }

    return best;
}

describe('Engine v2 cross-engine deterministic fuzzer', () => {
    it('matches PHP Engine v2 across seeded generated cases', () => {
        const rawSeed = process.env.FB_FUZZ_SEED;
        const seed = rawSeed !== undefined && /^\d+$/.test(rawSeed) ? Number(rawSeed) : DEFAULT_SEED;
        const rawRuns = process.env.FB_FUZZ_RUNS;
        const runs = rawRuns !== undefined && /^\d+$/.test(rawRuns) ? Number(rawRuns) : DEFAULT_RUNS;

        const rng = new SeededRng(seed);
        const payloads: FuzzPayload[] = [];
        for (let i = 0; i < runs; i += 1) {
            payloads.push(genPayload(rng));
        }

        const phpResponses = evalPhpBatch(payloads);

        for (let i = 0; i < payloads.length; i += 1) {
            const payload = payloads[i];
            const phpOutcome = phpResponses[i];
            if (payload === undefined || phpOutcome === undefined) {
                continue;
            }
            const tsOutcome = evalTs(payload);

            if (!responsesMatch(tsOutcome, phpOutcome)) {
                const minimal = shrinkPayload(payload);
                const minTs = evalTs(minimal);
                const [minPhp] = evalPhpBatch([minimal]);

                const regressionFile = resolve(REGRESSIONS_DIR, `fuzz-${seed}.json`);
                mkdirSync(REGRESSIONS_DIR, { recursive: true });

                const fixture: ParityFixtureFile = {
                    format: 'fb-parity/1',
                    suite: `regressions/fuzz-${seed}`,
                    engineVersion: 2,
                    cases: [
                        minimal.kind === 'condition'
                            ? {
                                  id: `fuzz-${seed}-${i}`,
                                  kind: 'condition',
                                  ast: minimal.ast,
                                  state: minimal.state,
                                  env: minimal.env,
                                  expect: minPhp?.ok === true ? Boolean(minPhp.value) : false,
                              }
                            : minimal.kind === 'formula'
                              ? minPhp?.ok === false && isFormulaErrorCode(minPhp.error)
                                  ? {
                                        id: `fuzz-${seed}-${i}`,
                                        kind: 'formula',
                                        expression: minimal.expression,
                                        state: minimal.state,
                                        env: minimal.env,
                                        expectError: minPhp.error,
                                    }
                                  : {
                                        id: `fuzz-${seed}-${i}`,
                                        kind: 'formula',
                                        expression: minimal.expression,
                                        state: minimal.state,
                                        env: minimal.env,
                                        expect: minPhp?.ok === true ? minPhp.value : null,
                                    }
                              : minimal.kind === 'normalize'
                                ? {
                                      id: `fuzz-${seed}-${i}`,
                                      kind: 'normalize',
                                      input: minimal.input,
                                      state: minimal.state,
                                      expect: minPhp?.ok === true ? minPhp.value : null,
                                  }
                                : {
                                      id: `fuzz-${seed}-${i}`,
                                      kind: 'canonical_number',
                                      input: minimal.input,
                                      state: minimal.state,
                                      expect: minPhp?.ok === true ? String(minPhp.value) : '',
                                  },
                    ],
                };
                writeFileSync(regressionFile, `${JSON.stringify(fixture, null, 2)}\n`, 'utf8');

                throw new Error(
                    [
                        `Cross-engine divergence at seed=${seed}, run=${i}/${runs}!`,
                        `Saved minimized regression to ${regressionFile}`,
                        `Minimal payload: ${JSON.stringify(minimal)}`,
                        `TS outcome:  ${JSON.stringify(minTs)}`,
                        `PHP outcome: ${JSON.stringify(minPhp)}`,
                    ].join('\n'),
                );
            }
        }

        expect(payloads).toHaveLength(runs);
    }, 60_000);
});

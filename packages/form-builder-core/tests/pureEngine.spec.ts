// @vitest-environment node
import { describe, expect, it, vi } from 'vitest';
import {
    FormulaError,
    MAX_EXPRESSION_LENGTH,
    evaluateConditionV2,
    evaluateFormula,
    evaluateFormulaV2,
    parseFormula,
    type ConditionAstV2,
    type EvaluationContext,
} from '../src';

const FIXED_NOW_MS = Date.parse('2026-06-15T12:00:00.000Z');

function makeContext(overrides: Partial<EvaluationContext> = {}): EvaluationContext {
    return {
        state: {},
        computed: {},
        variables: {
            context: { tenant: 'acme' },
            user: { authenticated: true, role: 'editor' },
        },
        lookupTables: {},
        serverFlags: {},
        isHidden: () => false,
        engine: {
            timezone: 'UTC',
            locale: 'en-US',
            now: () => FIXED_NOW_MS,
        },
        ...overrides,
    };
}

describe('pureEngine (pure Node)', () => {
    describe('evaluateFormulaV2', () => {
        it('evaluates arithmetic, division by zero, negative zero normalization, and lazy logic', () => {
            const ctx = makeContext({ state: { a: 10, b: 0, flag: false } });

            expect(evaluateFormulaV2('a * 2 + 5', ctx)).toBe(25);
            expect(evaluateFormulaV2('a / b', ctx)).toBeNull();
            expect(evaluateFormulaV2('a % b', ctx)).toBeNull();
            expect(Object.is(evaluateFormulaV2('-0', ctx), 0)).toBe(true);
            expect(evaluateFormulaV2('iif(flag, a / b, 42)', ctx)).toBe(42);
            expect(evaluateFormulaV2('coalesce("", null, "fallback", "later")', ctx)).toBe('');
            expect(evaluateFormulaV2('coalesce(null, null, "fallback", "later")', ctx)).toBe(
                'fallback',
            );
            expect(evaluateFormulaV2('flag && (a / b > 0)', ctx)).toBe(false);
            expect(evaluateFormulaV2('!flag || (a / b > 0)', ctx)).toBe(true);
        });

        it('evaluates math, string, date, wildcard, and lookup functions', () => {
            const ctx = makeContext({
                state: {
                    name: '  Ada Lovelace  ',
                    items: [
                        { amount: 12.5, note: 'ok' },
                        { amount: 7.5, note: '' },
                        { amount: 10, note: 'done' },
                    ],
                    tier: 'pro',
                    score: 82,
                    start: '2026-06-01',
                },
                lookupTables: {
                    rates: {
                        type: 'map',
                        entries: { free: 0, pro: 49 },
                        default: 99,
                    },
                    bands: {
                        type: 'ranges',
                        entries: [
                            [0, 'C'],
                            [70, 'B'],
                            [90, 'A'],
                        ],
                        default: 'F',
                    },
                },
            });

            expect(evaluateFormulaV2('round(2.5, 0)', ctx)).toBe(3);
            expect(evaluateFormulaV2('round(-2.5, 0)', ctx)).toBe(-3);
            expect(evaluateFormulaV2('floor(3.9) + ceil(3.1) + abs(-4)', ctx)).toBe(11);
            expect(evaluateFormulaV2('sum(items.*.amount)', ctx)).toBe(30);
            expect(evaluateFormulaV2('avg(items.*.amount)', ctx)).toBe(10);
            expect(evaluateFormulaV2('min(items.*.amount)', ctx)).toBe(7.5);
            expect(evaluateFormulaV2('max(items.*.amount)', ctx)).toBe(12.5);
            expect(evaluateFormulaV2('count(items.*.amount)', ctx)).toBe(3);
            expect(evaluateFormulaV2('COUNT_FILLED(items.*.note)', ctx)).toBe(2);
            expect(evaluateFormulaV2('concat(upper(trim(name)), "!")', ctx)).toBe('ADA LOVELACE!');
            expect(evaluateFormulaV2('lower(substr(trim(name), 0, 3))', ctx)).toBe('ada');
            expect(evaluateFormulaV2('len("a😀b")', ctx)).toBe(3);
            expect(evaluateFormulaV2('today()', ctx)).toBe('2026-06-15');
            expect(evaluateFormulaV2('addDays(start, 14)', ctx)).toBe('2026-06-15');
            expect(evaluateFormulaV2('diffDays(start, today())', ctx)).toBe(14);
            expect(evaluateFormulaV2('lookup("rates", tier)', ctx)).toBe(49);
            expect(evaluateFormulaV2('lookup("rates", "unknown")', ctx)).toBe(99);
            expect(evaluateFormulaV2('lookup_range("bands", score)', ctx)).toBe('B');
        });

        it('respects hidden fields, custom functions, and never throws on errors', () => {
            const onError = vi.fn();
            const ctx = makeContext({
                state: { visible_num: 10, secret_num: 50 },
                isHidden: (path) => path === 'secret_num',
            });

            expect(evaluateFormulaV2('visible_num + secret_num', ctx)).toBeNull();
            expect(
                evaluateFormulaV2('triple(visible_num)', ctx, {
                    customFunctions: {
                        triple: (val) => (typeof val === 'number' ? val * 3 : null),
                    },
                }),
            ).toBe(30);

            expect(evaluateFormulaV2('items.*.amount', ctx, { onError })).toBeNull();
            expect(onError).toHaveBeenCalledTimes(1);

            expect(evaluateFormulaV2('1 + (', ctx, { onError })).toBeNull();
            expect(onError).toHaveBeenCalledTimes(2);
        });
    });

    describe('evaluateConditionV2', () => {
        it('evaluates combinators, const, server flags, valueField, ci, and regex', () => {
            const ctx = makeContext({
                state: {
                    email: 'Alice@Example.COM',
                    confirm_email: 'alice@example.com',
                    code: 'INV-42',
                    tags: ['urgent', 'vip'],
                    bio: '😀hi',
                },
                serverFlags: { eligible: true, blocked: false },
            });

            const ast: ConditionAstV2 = {
                op: 'and',
                rules: [
                    { op: 'const', value: true },
                    { op: 'server', key: 'eligible' },
                    { op: 'not', rule: { op: 'server', key: 'blocked' } },
                    { op: 'equals', field: 'email', valueField: 'confirm_email', ci: true },
                    { op: 'contains', field: 'tags', value: 'VIP', ci: true },
                    { op: 'regex', field: 'code', value: '^inv-\\d+$', flags: 'i' },
                    { op: 'length_eq', field: 'bio', value: 3 },
                ],
            };

            expect(evaluateConditionV2(ast, ctx)).toBe(true);
            expect(
                evaluateConditionV2({ op: 'regex', field: 'code', value: '[invalid' }, ctx),
            ).toBe(false);
        });

        it('evaluates repeater quantifiers with relative $. and ../ scopes', () => {
            const ctx = makeContext({
                state: {
                    threshold: 100,
                    items: [
                        { active: true, total: 50 },
                        { active: true, total: 150 },
                        { active: false, total: 200 },
                    ],
                },
            });

            expect(
                evaluateConditionV2(
                    {
                        op: 'any',
                        field: 'items',
                        where: {
                            op: 'and',
                            rules: [
                                { op: 'is_true', field: '$.active' },
                                { op: 'gt', field: '$.total', valueField: '../threshold' },
                            ],
                        },
                    },
                    ctx,
                ),
            ).toBe(true);

            expect(
                evaluateConditionV2(
                    {
                        op: 'all',
                        field: 'items',
                        where: { op: 'is_true', field: '$.active' },
                    },
                    ctx,
                ),
            ).toBe(false);

            expect(
                evaluateConditionV2(
                    {
                        op: 'none',
                        field: 'items',
                        where: { op: 'lt', field: '$.total', value: 0 },
                    },
                    ctx,
                ),
            ).toBe(true);

            expect(
                evaluateConditionV2(
                    {
                        op: 'count',
                        field: 'items',
                        cmp: 'between',
                        value: [1, 2],
                        where: { op: 'is_true', field: '$.active' },
                    },
                    ctx,
                ),
            ).toBe(true);
        });

        it('evaluates date comparisons and relative windows using engine.now()', () => {
            const ctx = makeContext({
                state: {
                    past: '2026-06-10',
                    future: '2026-06-20',
                },
            });

            expect(
                evaluateConditionV2(
                    { op: 'before', field: 'past', value: { relative: 'today', offsetDays: 0 } },
                    ctx,
                ),
            ).toBe(true);
            expect(
                evaluateConditionV2({ op: 'within_last_days', field: 'past', value: 7 }, ctx),
            ).toBe(true);
            expect(
                evaluateConditionV2({ op: 'within_next_days', field: 'future', value: 5 }, ctx),
            ).toBe(true);
            expect(
                evaluateConditionV2(
                    { op: 'within_next_days', field: 'future', value: 4 },
                    ctx,
                ),
            ).toBe(false);
        });

        it('notifies onUnknownOperator and returns false without throwing', () => {
            const onUnknownOperator = vi.fn();
            const unknownAst = {
                op: 'mystery_op',
                field: 'a',
            } as unknown as ConditionAstV2;

            expect(evaluateConditionV2(unknownAst, makeContext(), { onUnknownOperator })).toBe(
                false,
            );
            expect(onUnknownOperator).toHaveBeenCalledWith('mystery_op');
        });
    });

    describe('utf8ByteLength enforcement via MAX_EXPRESSION_LENGTH', () => {
        it('counts 1-, 2-, 3-, 4-byte UTF-8 sequences and lone high surrogates at the 2048-byte limit', () => {
            expect(MAX_EXPRESSION_LENGTH).toBe(2048);

            const expectTooLong = (expr: string): void => {
                try {
                    parseFormula(expr);
                    expect.unreachable('Expected FormulaError(formula_too_long)');
                } catch (err) {
                    expect(err).toBeInstanceOf(FormulaError);
                    expect((err as FormulaError).code).toBe('formula_too_long');
                }
            };

            // ASCII (1 byte each): 2 quotes + 2046 = 2048 bytes OK; 2047 = 2049 bytes fails
            expect(evaluateFormula(`"${'a'.repeat(2046)}"`, {})).toBe('a'.repeat(2046));
            expectTooLong(`"${'a'.repeat(2047)}"`);

            // 2-byte UTF-8 (é): 2 + 1023*2 = 2048 bytes OK (length 1025); 1024 = 2050 bytes fails
            expect(() => parseFormula(`"${'é'.repeat(1023)}"`)).not.toThrow();
            expectTooLong(`"${'é'.repeat(1024)}"`);

            // 3-byte UTF-8 (中): 2 + 682*3 = 2048 bytes OK (length 684); 683 = 2051 bytes fails
            expect(() => parseFormula(`"${'中'.repeat(682)}"`)).not.toThrow();
            expectTooLong(`"${'中'.repeat(683)}"`);

            // 4-byte UTF-8 (😀 surrogate pair): 2 + 511*4 + 2 = 2048 bytes OK; 512 = 2050 bytes fails
            expect(() => parseFormula(`"${'😀'.repeat(511)}aa"`)).not.toThrow();
            expectTooLong(`"${'😀'.repeat(512)}"`);

            // Lone high surrogate (encodes as U+FFFD, 3 UTF-8 bytes): 2 + 682*3 = 2048 OK; 683 fails
            expect(() => parseFormula(`"${'\uD800'.repeat(682)}"`)).not.toThrow();
            expectTooLong(`"${'\uD800'.repeat(683)}"`);
        });
    });
});

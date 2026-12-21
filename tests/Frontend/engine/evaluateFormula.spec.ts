import { describe, expect, it } from 'vitest';
import fixtureData from '../../fixtures/formula-cases.json';
import { evaluateCondition } from '@/engine/evaluateCondition';
import {
    FormulaError,
    MAX_CONCAT_LENGTH,
    MAX_WILDCARD_ITEMS,
    collectFormulaDependencies,
    evaluateFormula,
    parseFormula,
    type FormulaAst,
    type FormulaErrorCode,
} from '@/engine/evaluateFormula';
import { getWildcardByPath } from '@/engine/path';
import type { RepeaterRowScope } from '@/types';

interface ParseFixtureCase {
    name: string;
    expression: string;
    expectedAst: FormulaAst;
}

interface InvalidFixtureCase {
    name: string;
    expression: string;
    expectedErrorCode: FormulaErrorCode;
}

interface EvalFixtureCase {
    name: string;
    expression: string;
    state: Record<string, unknown> | unknown[];
    frames: Record<string, unknown>[];
    variables: Record<string, unknown> | unknown[];
    today: string;
    expected: unknown;
}

interface FormulaFixture {
    version: number;
    today: string;
    parseCases: ParseFixtureCase[];
    invalidCases: InvalidFixtureCase[];
    evalCases: EvalFixtureCase[];
}

const fixture = fixtureData as unknown as FormulaFixture;

function normalizeRecord(value: Record<string, unknown> | unknown[]): Record<string, unknown> {
    return Array.isArray(value) ? {} : value;
}

function buildRowScope(frames: Record<string, unknown>[]): RepeaterRowScope | null {
    return frames.reduce<RepeaterRowScope | null>(
        (parent, row, index) => ({
            path: parent ? `${parent.path}.nested.${index}` : `items.${index}`,
            index,
            row,
            parent,
        }),
        null,
    );
}

function assertPositiveZeroWhenZero(value: unknown, expected: unknown): void {
    if (expected === 0) {
        expect(Object.is(value, -0)).toBe(false);
        expect(Object.is(value, 0)).toBe(true);
    }
}

describe('evaluateFormula (shared PHP/TS 148-case parity fixture)', () => {
    it('loads all 148 canonical parity cases (17 parse, 31 invalid, 100 eval)', () => {
        expect(fixture.parseCases).toHaveLength(17);
        expect(fixture.invalidCases).toHaveLength(31);
        expect(fixture.evalCases).toHaveLength(100);
        expect(
            fixture.parseCases.length + fixture.invalidCases.length + fixture.evalCases.length,
        ).toBe(148);
    });

    describe('parseCases (17)', () => {
        it.each(fixture.parseCases)('$name', (testCase) => {
            expect(parseFormula(testCase.expression)).toEqual(testCase.expectedAst);
        });
    });

    describe('invalidCases (31)', () => {
        it.each(fixture.invalidCases)('$name', (testCase) => {
            let caught: unknown;
            try {
                parseFormula(testCase.expression);
            } catch (error) {
                caught = error;
            }

            expect(caught).toBeInstanceOf(FormulaError);
            expect((caught as FormulaError).code).toBe(testCase.expectedErrorCode);
        });
    });

    describe('evalCases (100) — expression string and pre-parsed AST', () => {
        it.each(fixture.evalCases)('$name', (testCase) => {
            const state = normalizeRecord(testCase.state);
            const variables = normalizeRecord(testCase.variables);
            const rowScope = buildRowScope(testCase.frames);
            const options = { rowScope, variables, today: testCase.today };

            const fromExpression = evaluateFormula(testCase.expression, state, options);
            expect(fromExpression).toEqual(testCase.expected);
            assertPositiveZeroWhenZero(fromExpression, testCase.expected);

            const ast = parseFormula(testCase.expression);
            const fromAst = evaluateFormula(ast, state, options);
            expect(fromAst).toEqual(testCase.expected);
            assertPositiveZeroWhenZero(fromAst, testCase.expected);
        });
    });
});

describe('evaluateFormula bounds, normalization, and edge cases', () => {
    it('caps concat() output at MAX_CONCAT_LENGTH (16384) UTF-8 code points without splitting emoji', () => {
        const prefix = 'a'.repeat(MAX_CONCAT_LENGTH - 1);
        const result = evaluateFormula('concat(prefix, emoji, tail)', {
            prefix,
            emoji: '🚀',
            tail: 'XYZ',
        });

        expect(typeof result).toBe('string');
        const codePoints = Array.from(result as string);
        expect(codePoints).toHaveLength(MAX_CONCAT_LENGTH);
        expect(codePoints[MAX_CONCAT_LENGTH - 1]).toBe('🚀');
        expect(result).toBe(`${prefix}🚀`);
    });

    it('truncates multi-chunk emoji concatenation cleanly at MAX_CONCAT_LENGTH', () => {
        const emojis = '🚀'.repeat(MAX_CONCAT_LENGTH + 10);
        const result = evaluateFormula('concat(emojis)', { emojis }) as string;

        expect(Array.from(result)).toHaveLength(MAX_CONCAT_LENGTH);
        expect(result.endsWith('🚀')).toBe(true);
    });

    it('allows MAX_WILDCARD_ITEMS (10000) and returns null when exceeding it', () => {
        const atLimit = Array.from({ length: MAX_WILDCARD_ITEMS }, () => ({ v: 1 }));
        expect(evaluateFormula('count(items.*.v)', { items: atLimit })).toBe(MAX_WILDCARD_ITEMS);
        expect(evaluateFormula('sum(items.*.v)', { items: atLimit })).toBe(MAX_WILDCARD_ITEMS);

        const overLimit = Array.from({ length: MAX_WILDCARD_ITEMS + 1 }, () => ({ v: 1 }));
        expect(evaluateFormula('items.*.v', { items: overLimit })).toBeNull();
        expect(evaluateFormula('sum(items.*.v)', { items: overLimit })).toBe(0);
        expect(evaluateFormula('avg(items.*.v)', { items: overLimit })).toBeNull();
        expect(evaluateFormula('count(items.*.v)', { items: overLimit })).toBe(0);
    });

    it('normalizes -0 to +0 across parser, arithmetic, and math functions', () => {
        const cases: Array<[string, Record<string, unknown>]> = [
            ['0 * -5', {}],
            ['-0', {}],
            ['0 / -5', {}],
            ['-0 % 3', {}],
            ['round(-0.001, 2)', {}],
            ['ceil(-0.5)', {}],
            ['floor(0)', {}],
            ['abs(-0)', {}],
            ['clamp(x, -1, 1)', { x: -0 }],
            ['min(x)', { x: -0 }],
            ['max(x)', { x: -0 }],
            ['sum(x)', { x: -0 }],
            ['avg(x)', { x: -0 }],
            ["diffDays('2026-01-01', '2026-01-01')", {}],
        ];

        for (const [expression, state] of cases) {
            const res = evaluateFormula(expression, state);
            expect(res, expression).toBe(0);
            expect(Object.is(res, -0), `expected +0 for ${expression}`).toBe(false);
        }
    });

    it('handles scientific-notation edge cases in round()', () => {
        expect(evaluateFormula('round(x, 2)', { x: 1e-7 })).toBe(0);
        expect(evaluateFormula('round(x, 8)', { x: 1e-7 })).toBe(1e-7);
        expect(evaluateFormula('round(x, 2)', { x: -1.005 })).toBe(-1.01);
        expect(evaluateFormula('round(x, 2)', { x: 1e21 })).toBe(1e21);
        expect(evaluateFormula('round(x, 2)', { x: 1e19 })).toBe(1e19);
        expect(evaluateFormula('round(12.34, missing)', { missing: null })).toBeNull();
    });

    it('validates tampered pre-parsed AST nodes during evaluation', () => {
        let deepAst: FormulaAst = { type: 'literal', value: 1 };
        for (let i = 0; i < 33; i += 1) {
            deepAst = { type: 'unary', op: '+', arg: deepAst };
        }
        expect(() => evaluateFormula(deepAst, {})).toThrowError(FormulaError);
        try {
            evaluateFormula(deepAst, {});
        } catch (error) {
            expect((error as FormulaError).code).toBe('formula_depth_exceeded');
        }

        const forbiddenRef: FormulaAst = { type: 'ref', path: 'user.__proto__.polluted' };
        expect(() => evaluateFormula(forbiddenRef, {})).toThrowError(FormulaError);
        try {
            evaluateFormula(forbiddenRef, {});
        } catch (error) {
            expect((error as FormulaError).code).toBe('invalid_path');
        }

        const unknownCall: FormulaAst = { type: 'call', fn: 'constructor', args: [] };
        try {
            evaluateFormula(unknownCall, {});
            expect.unreachable('should have thrown unknown_function');
        } catch (error) {
            expect(error).toBeInstanceOf(FormulaError);
            expect((error as FormulaError).code).toBe('unknown_function');
        }

        const badLiteral: FormulaAst = { type: 'literal', value: Number.NaN };
        try {
            evaluateFormula(badLiteral, {});
            expect.unreachable('should have thrown invalid_ast');
        } catch (error) {
            expect(error).toBeInstanceOf(FormulaError);
            expect((error as FormulaError).code).toBe('invalid_ast');
        }
    });

    it('extracts deduplicated field and variable dependencies', () => {
        const ast = parseFormula(
            'iif($risk_score >= 80, items.*.total + $.qty + items.*.total, $risk_score + ../discount)',
        );
        expect(collectFormulaDependencies(ast)).toEqual({
            fields: ['items.*.total', '$.qty', '../discount'],
            variables: ['risk_score'],
        });
    });

    it('guards against prototype property leakage via computed variable names', () => {
        expect(evaluateFormula('$constructor == null && $toString == null', {})).toBe(true);
    });

    it('defaults today() to UTC YYYY-MM-DD when no override is supplied', () => {
        const result = evaluateFormula('today()', {});
        expect(typeof result).toBe('string');
        expect(result).toMatch(/^\d{4}-\d{2}-\d{2}$/);
    });
});

describe('getWildcardByPath', () => {
    it('expands root, current row ($.), parent (../), and grandparent (../../) paths', () => {
        const root = {
            discount: 0.1,
            tiers: [{ rate: 1 }, { rate: 2 }],
            items: [{ sub_items: [{ amount: 10 }, { other: true }, { amount: undefined }] }],
        };
        const outerRow = { fees: [{ cost: 5 }, { cost: 7 }] };
        const innerRow = { sub_items: [{ amount: 10 }, { other: true }, { amount: undefined }] };
        const outerScope: RepeaterRowScope = {
            path: 'groups.0',
            index: 0,
            row: outerRow,
            parent: null,
        };
        const innerScope: RepeaterRowScope = {
            path: 'groups.0.items.0',
            index: 0,
            row: innerRow,
            parent: outerScope,
        };

        expect(getWildcardByPath(root, 'tiers.*.rate')).toEqual([1, 2]);
        expect(getWildcardByPath(root, '$.sub_items.*.amount', innerScope)).toEqual([
            10,
            null,
            null,
        ]);
        expect(getWildcardByPath(root, '../fees.*.cost', innerScope)).toEqual([5, 7]);
        expect(getWildcardByPath(root, '../../tiers.*.rate', innerScope)).toEqual([1, 2]);
        expect(getWildcardByPath(root, '../../../tiers.*.rate', innerScope)).toEqual([]);
        expect(getWildcardByPath(root, '../tiers.*.rate', null)).toEqual([]);
    });

    it('returns [] for empty paths, bare prefixes, or non-array intermediates', () => {
        expect(getWildcardByPath({ items: 'not-array' }, 'items.*.x')).toEqual([]);
        expect(getWildcardByPath({}, '')).toEqual([]);
        expect(getWildcardByPath({}, '$.')).toEqual([]);
        expect(getWildcardByPath({}, 'items.*.x')).toEqual([]);
        expect(getWildcardByPath({ items: [{ a: 1 }] }, 'items.0.a')).toEqual([1]);
    });

    it('enforces maxItems boundary and rejects negative maxItems', () => {
        const root = { items: [{ v: 1 }, { v: 2 }, { v: 3 }] };
        expect(getWildcardByPath(root, 'items.*.v', null, 3)).toEqual([1, 2, 3]);
        expect(getWildcardByPath(root, 'items.*.v', null, 2)).toBeNull();
        expect(getWildcardByPath(root, 'items.*.v', null, -1)).toBeNull();
        expect(getWildcardByPath({ items: [] }, 'items.*.v', null, 0)).toEqual([]);
        expect(getWildcardByPath(root, 'items.*.v', null, 0)).toBeNull();
    });

    it('does not traverse forbidden prototype-pollution segments', () => {
        expect(getWildcardByPath({ items: [{}] }, 'items.*.__proto__')).toEqual([null]);
        expect(getWildcardByPath({ items: [{}] }, 'items.*.constructor')).toEqual([null]);
        expect(getWildcardByPath({ items: [{}] }, 'items.*.prototype')).toEqual([null]);
    });
});

describe('evaluateCondition ($var support)', () => {
    it('resolves $var references from the optional variables map', () => {
        expect(
            evaluateCondition(
                { op: 'gte', field: '$risk_score', value: 80 },
                { risk_score: 0 },
                null,
                true,
                { risk_score: 85 },
            ),
        ).toBe(true);

        expect(
            evaluateCondition(
                { op: 'gte', field: '$risk_score', value: 80 },
                { risk_score: 99 },
                null,
                true,
                { risk_score: 50 },
            ),
        ).toBe(false);
    });

    it('threads variables through nested and/or/not combinators', () => {
        expect(
            evaluateCondition(
                {
                    and: [
                        { op: 'equals', field: 'country', value: 'US' },
                        {
                            or: [
                                { op: 'gt', field: '$total', value: 100 },
                                { not: { op: 'empty', field: '$coupon' } },
                            ],
                        },
                    ],
                },
                { country: 'US' },
                null,
                true,
                { total: 50, coupon: 'SAVE10' },
            ),
        ).toBe(true);
    });

    it('defaults missing variables to null and stays backwards compatible without 5th arg', () => {
        expect(
            evaluateCondition({ op: 'empty', field: '$missing' }, { missing: 'ignored' }),
        ).toBe(true);
        expect(
            evaluateCondition({ op: 'equals', field: '$missing', value: null }, {}),
        ).toBe(true);
    });

    it('does not treat $.path, bare $, $1bad, or $a.b as variables and guards prototype keys', () => {
        const scope: RepeaterRowScope = {
            path: 'items.0',
            index: 0,
            row: { qty: 3 },
            parent: null,
        };
        expect(
            evaluateCondition(
                { op: 'equals', field: '$.qty', value: 3 },
                {},
                scope,
                true,
                { qty: 99 },
            ),
        ).toBe(true);

        expect(
            evaluateCondition({ op: 'filled', field: '$constructor' }, {}, null, true, {}),
        ).toBe(false);
        expect(
            evaluateCondition({ op: 'filled', field: '$toString' }, {}, null, true, {}),
        ).toBe(false);
        expect(
            evaluateCondition({ op: 'filled', field: '$__proto__' }, {}, null, true, {}),
        ).toBe(false);
        expect(
            evaluateCondition({ op: 'filled', field: '$1invalid' }, {}, null, true, {
                '1invalid': 'yes',
            }),
        ).toBe(false);
        expect(
            evaluateCondition({ op: 'filled', field: '$a.b' }, {}, null, true, { 'a.b': 'yes' }),
        ).toBe(false);
        expect(
            evaluateCondition({ op: 'filled', field: '$' }, { x: 1 }, scope, true, { '': 'no' }),
        ).toBe(true);
    });
});

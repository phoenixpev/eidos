import { describe, expect, it } from 'vitest';
import fixtureData from '../../fixtures/condition-ast-cases.json';
import {
    collectConditionDependencies,
    evaluateCondition,
    isEmptyValue,
    valuesEqual,
} from '@/engine/evaluateCondition';
import type { ConditionAst, RepeaterRowScope } from '@/types';

interface ConditionFixtureCase {
    name: string;
    ast: ConditionAst | null;
    state: Record<string, unknown>;
    frames: Record<string, unknown>[];
    expected: boolean;
}

const cases = fixtureData.cases as ConditionFixtureCase[];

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

describe('evaluateCondition (shared PHP/TS AST parity fixture)', () => {
    it('loads a comprehensive set of parity cases covering all 17 leaf operators', () => {
        const expectedOps = [
            'equals',
            'not_equals',
            'in',
            'not_in',
            'gt',
            'gte',
            'lt',
            'lte',
            'filled',
            'empty',
            'is_true',
            'is_false',
            'contains',
            'not_contains',
            'starts_with',
            'ends_with',
            'regex',
        ];
        const foundOps = new Set<string>();
        const collectOps = (node: ConditionAst | null): void => {
            if (!node) return;
            if ('and' in node) {
                node.and.forEach(collectOps);
            } else if ('or' in node) {
                node.or.forEach(collectOps);
            } else if ('not' in node) {
                collectOps(node.not);
            } else {
                foundOps.add(node.op);
            }
        };
        cases.forEach((c) => collectOps(c.ast));

        for (const op of expectedOps) {
            expect(foundOps.has(op), `fixture missing operator "${op}"`).toBe(true);
        }
    });

    it.each(cases)('$name', (testCase) => {
        const rowScope = buildRowScope(testCase.frames);
        expect(evaluateCondition(testCase.ast, testCase.state, rowScope)).toBe(testCase.expected);
    });
});

describe('evaluateCondition JS-specific edge cases', () => {
    it('normalizes undefined to null in valuesEqual and treats finite floats equal to ints', () => {
        expect(valuesEqual(undefined, null)).toBe(true);
        expect(valuesEqual(10, 10.0)).toBe(true);
        expect(valuesEqual(Number.NaN, Number.NaN)).toBe(false);
        expect(valuesEqual(Number.POSITIVE_INFINITY, Number.POSITIVE_INFINITY)).toBe(false);
    });

    it('rejects NaN and Infinity in ordered comparisons', () => {
        expect(evaluateCondition({ op: 'gt', field: 'n', value: 0 }, { n: Number.NaN })).toBe(false);
        expect(
            evaluateCondition({ op: 'lt', field: 'n', value: 10 }, { n: Number.NEGATIVE_INFINITY }),
        ).toBe(false);
        expect(evaluateCondition({ op: 'gte', field: 'n', value: 'NaN' }, { n: 5 })).toBe(false);
    });

    it('respects defaultWhenNull parameter', () => {
        expect(evaluateCondition(null, {}, null, true)).toBe(true);
        expect(evaluateCondition(null, {}, null, false)).toBe(false);
        expect(evaluateCondition(undefined, {}, null, false)).toBe(false);
    });

    it('treats undefined, null, blank strings, and empty arrays as empty', () => {
        expect(isEmptyValue(undefined)).toBe(true);
        expect(isEmptyValue(null)).toBe(true);
        expect(isEmptyValue('')).toBe(true);
        expect(isEmptyValue(' \t\n ')).toBe(true);
        expect(isEmptyValue([])).toBe(true);
        expect(isEmptyValue(0)).toBe(false);
        expect(isEmptyValue('0')).toBe(false);
        expect(isEmptyValue(false)).toBe(false);
    });

    it('collects deduplicated dependencies across nested combinators', () => {
        const ast: ConditionAst = {
            and: [
                { op: 'equals', field: 'country', value: 'US' },
                {
                    or: [
                        { op: 'filled', field: 'state' },
                        { not: { op: 'equals', field: 'country', value: 'CA' } },
                    ],
                },
            ],
        };
        expect(collectConditionDependencies(ast)).toEqual(['country', 'state']);
        expect(collectConditionDependencies(null)).toEqual([]);
    });

    it('guards against prototype-pollution path segments', () => {
        expect(
            evaluateCondition(
                { op: 'equals', field: '__proto__.polluted', value: 'yes' },
                {},
            ),
        ).toBe(false);
        expect(
            evaluateCondition(
                { op: 'filled', field: 'constructor.prototype' },
                {},
            ),
        ).toBe(false);
    });

    it('rejects regex subjects exceeding 16384 characters while matching at the boundary', () => {
        expect(
            evaluateCondition({ op: 'regex', field: 'text', value: '^a+$' }, { text: 'a'.repeat(16384) }),
        ).toBe(true);
        expect(
            evaluateCondition({ op: 'regex', field: 'text', value: '^a+$' }, { text: 'a'.repeat(16385) }),
        ).toBe(false);
    });
});

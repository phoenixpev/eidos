import { describe, expect, it, vi } from 'vitest';
import {
    collectConditionV2Dependencies,
    conditionHasRelativeDate,
    evaluateConditionV2,
} from '@/engine/conditions';
import {
    addDaysToValue,
    diffDaysBetween,
    diffYearsBetween,
    formatDateValue,
    toDate,
} from '@/engine/dates';
import {
    CONDITION_AST_OPERATORS,
    CONDITION_LEAF_OPERATORS,
    FORMULA_ERROR_CODES,
    FORMULA_FUNCTIONS,
    getEngineRegistry,
} from '@/engine/engineRegistry';
import {
    FormulaCompileError,
    collectFormulaDependencies,
    evaluateFormulaV2,
    parseFormula,
    type ParseFormulaOptions,
} from '@/engine/formula';
import { getLocaleData, getSupportedLocales, resolveLocaleKey } from '@/engine/localeData';
import {
    canonicalNumberToString,
    formatDisplayValue,
    formatNumber,
    roundHalfAway,
} from '@/engine/numbers';
import { compilePortableRegex, PortableRegexError, testPortableRegex } from '@/engine/regex';
import {
    codePointLength,
    eq,
    isBlank,
    isTruthy,
    normalizeValue,
    toBool,
    toNumber,
    trimT,
} from '@/engine/values';
import { ENGINE_VERSION } from '@/engine/version';
import type { ConditionAstV2, EvaluationContext } from '@/types/engine';

function makeContext(overrides: Partial<EvaluationContext> = {}): EvaluationContext {
    return {
        state: {},
        computed: {},
        variables: {
            context: {},
            user: { authenticated: false },
        },
        lookupTables: {},
        serverFlags: {},
        isHidden: () => false,
        engine: {
            timezone: 'UTC',
            locale: 'en',
            now: () => Date.parse('2026-03-29T00:30:00.000Z'),
        },
        ...overrides,
    };
}

describe('Engine v2 version & locale-data.json', () => {
    it('exports ENGINE_VERSION = 2', () => {
        expect(ENGINE_VERSION).toBe(2);
    });

    it('ships >= 10 complete locales including fr-FR narrow NBSP and hi-IN [3,2] grouping', () => {
        const locales = getSupportedLocales();
        expect(locales.length).toBeGreaterThanOrEqual(10);
        for (const required of [
            'en',
            'en-GB',
            'en-US',
            'de-DE',
            'fr-FR',
            'es-ES',
            'it-IT',
            'pt-BR',
            'nl-NL',
            'hi-IN',
            'ja-JP',
        ]) {
            expect(locales).toContain(required);
            const entry = getLocaleData(required);
            expect(entry.months).toHaveLength(12);
            expect(entry.monthsShort).toHaveLength(12);
            expect(entry.weekdays).toHaveLength(7);
            expect(entry.weekdaysShort).toHaveLength(7);
            expect(entry.grouping.length).toBeGreaterThanOrEqual(1);
        }

        expect(getLocaleData('fr-FR').group).toBe('\u202f');
        expect(getLocaleData('hi-IN').grouping).toEqual([3, 2]);
        expect(resolveLocaleKey('fr_ca')).toBe('fr-FR');
        expect(resolveLocaleKey('en-AU')).toBe('en');
        expect(resolveLocaleKey('unknown-XX')).toBe('en');
    });
});

describe('Engine v2 value normalization, coercion, and equality (§0.3–§0.6)', () => {
    it('trims the exact normative T-set including U+0085, U+200B, U+200E, U+202F, and U+FEFF', () => {
        const padded = '\u0009\u000D\u0020\u0085\u00A0\u1680\u2000\u200A\u200B\u200E\u2028\u2029\u202F\u205F\u3000\uFEFFabc\u200B\uFEFF';
        expect(trimT(padded)).toBe('abc');
        expect(normalizeValue('\u200B\u00A0\u202F')).toBeNull();
        expect(normalizeValue(['  x  ', '   ', -0, {}])).toEqual(['x', null, 0, []]);
        expect(Object.is(normalizeValue(-0), 0)).toBe(true);
    });

    it('implements isBlank and isTruthy per §0.5', () => {
        expect(isBlank(null)).toBe(true);
        expect(isBlank([])).toBe(true);
        expect(isBlank({})).toBe(true);
        expect(isBlank(0)).toBe(false);
        expect(isBlank(false)).toBe(false);
        expect(isBlank('0')).toBe(false);

        expect(isTruthy(null)).toBe(false);
        expect(isTruthy(false)).toBe(false);
        expect(isTruthy(0)).toBe(false);
        expect(isTruthy([])).toBe(false);
        expect(isTruthy({})).toBe(false);
        expect(isTruthy('0')).toBe(true);
        expect(isTruthy(1)).toBe(true);
        expect(isTruthy([null])).toBe(true);
    });

    it('implements strict toNumber without trimming and rejecting +5, .5, 5., 1,5, hex', () => {
        expect(toNumber(42)).toBe(42);
        expect(Object.is(toNumber(-0), 0)).toBe(true);
        expect(toNumber('12.5')).toBe(12.5);
        expect(toNumber('-1e5')).toBe(-100000);
        expect(toNumber('1E-2')).toBe(0.01);
        expect(toNumber('+5')).toBeNull();
        expect(toNumber('.5')).toBeNull();
        expect(toNumber('5.')).toBeNull();
        expect(toNumber('1,5')).toBeNull();
        expect(toNumber('0x10')).toBeNull();
        expect(toNumber(' 2 ')).toBeNull();
        expect(toNumber(true)).toBeNull();
    });

    it('implements case-sensitive toBool matching accepted/declined sets', () => {
        for (const t of [true, 1, '1', 'true', 'on', 'yes']) {
            expect(toBool(t)).toBe(true);
        }
        for (const f of [false, 0, '0', 'false', 'off', 'no']) {
            expect(toBool(f)).toBe(false);
        }
        for (const n of [null, '', 'TRUE', 'Yes', 'maybe', 2, []]) {
            expect(toBool(n)).toBeNull();
        }
    });

    it('implements canonical eq() with set equality, map equality, coercions, and ci', () => {
        expect(eq(null, null)).toBe(true);
        expect(eq(null, '')).toBe(false);
        expect(eq([], {})).toBe(true);
        expect(eq([1, 2, 2], [2, 1])).toBe(true);
        expect(eq([1, 2], [1, 3])).toBe(false);
        expect(eq({ a: 1, b: 'yes' }, { b: true, a: '1.0' })).toBe(true);
        expect(eq([1], 1)).toBe(false);
        expect(eq(true, 'on')).toBe(true);
        expect(eq(false, 0)).toBe(true);
        expect(eq(false, 'maybe')).toBe(false);
        expect(eq(1, '1.0')).toBe(true);
        expect(eq('Straße', 'straße', true)).toBe(true);
        expect(eq('Straße', 'straße', false)).toBe(false);
        expect(codePointLength('👍🏽')).toBe(2);
    });
});

describe('Engine v2 numbers (§0.7, §5.3)', () => {
    it('formats canonical shortest round-trip strings matching ECMAScript', () => {
        expect(canonicalNumberToString(-0)).toBe('0');
        expect(canonicalNumberToString(3.0)).toBe('3');
        expect(canonicalNumberToString(1e21)).toBe('1e+21');
        expect(canonicalNumberToString(1e-7)).toBe('1e-7');
        expect(canonicalNumberToString(1e-6)).toBe('0.000001');
        expect(canonicalNumberToString(0.1 + 0.2)).toBe('0.30000000000000004');
    });

    it('rounds decimal strings half-away-from-zero without binary float drift', () => {
        expect(roundHalfAway(1.005, 2)).toBe(1.01);
        expect(roundHalfAway(-2.5, 0)).toBe(-3);
        expect(Object.is(roundHalfAway(-0.4, 0), 0)).toBe(true);
        expect(roundHalfAway(1250, -2)).toBe(1300);
        expect(roundHalfAway(9.999, 2)).toBe(10);
        expect(roundHalfAway(0.005, 2)).toBe(0.01);
        expect(roundHalfAway(1.5e-7, 7)).toBe(2e-7);
    });

    it('formats numbers using locale-data.json without Intl.NumberFormat', () => {
        expect(formatNumber(1234567.891, 2, 'de-DE')).toBe('1.234.567,89');
        expect(formatNumber(1234567.891, 2, 'fr-FR')).toBe('1\u202f234\u202f567,89');
        expect(formatNumber(12345678.9, 1, 'hi-IN')).toBe('1,23,45,678.9');
        expect(formatNumber(-0.001, 2, 'en')).toBe('0.00');
        expect(formatNumber(-1234.5, 1, 'en')).toBe('-1,234.5');
        expect(
            formatDisplayValue(
                0.1234,
                { kind: 'percent', decimals: 1, locale: 'en' },
                'en',
                'UTC',
                '—',
            ),
        ).toBe('12.3%');
        expect(
            formatDisplayValue(
                120.5,
                { kind: 'number', decimals: 2, prefix: '£', locale: 'en-GB' },
                'en-GB',
                'Europe/London',
                '—',
            ),
        ).toBe('£120.50');
    });
});

describe('Engine v2 dates & DST handling (§0.5, §2, §5.3)', () => {
    it('shifts DST-gap local times forward by the gap (Europe/London & Australia/Lord_Howe)', () => {
        // 2026-03-29 01:30 London does not exist -> 02:30+01:00 = 01:30:00Z
        const londonGap = toDate('2026-03-29T01:30', 'Europe/London');
        expect(londonGap).toEqual({
            kind: 'datetime',
            epochMs: Date.parse('2026-03-29T01:30:00.000Z'),
        });

        // 2026-10-04 02:15 Lord Howe (+10:30 -> +11:00, 30m gap) -> 02:45+11:00 = 2026-10-03T15:45:00Z
        const lordHoweGap = toDate('2026-10-04T02:15', 'Australia/Lord_Howe');
        expect(lordHoweGap).toEqual({
            kind: 'datetime',
            epochMs: Date.parse('2026-10-03T15:45:00.000Z'),
        });
    });

    it('chooses the earlier offset for ambiguous fall-back local times', () => {
        // 2026-10-25 01:30 London occurs twice: 01:30+01:00 (00:30Z) and 01:30+00:00 (01:30Z)
        const londonAmbiguous = toDate('2026-10-25T01:30', 'Europe/London');
        expect(londonAmbiguous).toEqual({
            kind: 'datetime',
            epochMs: Date.parse('2026-10-25T00:30:00.000Z'),
        });

        // 2026-11-01 01:30 New York: 01:30-04:00 (05:30Z) earlier than 01:30-05:00 (06:30Z)
        const nyAmbiguous = toDate('2026-11-01T01:30', 'America/New_York');
        expect(nyAmbiguous).toEqual({
            kind: 'datetime',
            epochMs: Date.parse('2026-11-01T05:30:00.000Z'),
        });
    });

    it('rejects invalid calendar dates and performs calendar/UTC arithmetic', () => {
        expect(toDate('2026-02-30', 'UTC')).toBeNull();
        expect(addDaysToValue('2026-03-28', 1, 'Europe/London')).toBe('2026-03-29');
        expect(addDaysToValue('2026-03-28T12:00:00Z', 1, 'Europe/London')).toBe(
            '2026-03-29T12:00:00.000Z',
        );
        expect(diffDaysBetween('2026-01-01', '2026-01-31', 'UTC')).toBe(30);
        expect(diffDaysBetween('2026-01-31', '2026-01-01', 'UTC')).toBe(-30);
        expect(diffYearsBetween('2000-02-29', '2001-02-28', 'UTC')).toBe(0);
        expect(diffYearsBetween('2001-02-28', '2000-02-29', 'UTC')).toBe(0);
        expect(diffYearsBetween('2000-02-29', '2001-03-01', 'UTC')).toBe(1);
        expect(formatDateValue('2026-12-20', 'd MMM yyyy', 'UTC', 'en')).toBe('20 Dec 2026');
        expect(formatDateValue('2026-01-15', "d MMMM yyyy 'at' HH:mm", 'UTC', 'fr-FR')).toBe(
            '15 janvier 2026 at 00:00',
        );
    });
});

describe('PortableRegex (§9.4)', () => {
    it('rewrites \\d, \\w, \\s to ASCII classes and accepts Unicode categories', () => {
        expect(compilePortableRegex('^\\d{4}-\\w+-\\s$')).toBe(
            '^[0-9]{4}-[A-Za-z0-9_]+-[\\t\\n\\v\\f\\r ]$',
        );
        expect(testPortableRegex('^\\p{L}+$', 'café')).toBe(true);
        expect(testPortableRegex('^\\d+$', '٢٣')).toBe(false); // Arabic-Indic digits rejected by ASCII [0-9]
        expect(testPortableRegex('^abc$', 'ABC', 'i')).toBe(true);
    });

    it('rejects backreferences, lookaround, atomic groups, inline flags, \\b, ReDoS nested quantifiers, and >512 chars', () => {
        const badPatterns = [
            '(a)\\1',
            '(?=foo)bar',
            '(?!foo)bar',
            '(?<=a)b',
            '(?<!a)b',
            '(?>a+)b',
            '(?i)abc',
            '\\bword\\b',
            '(a+)+',
            '((a)*)+',
            '(a{1,5}){2,}',
            'a++',
            'a'.repeat(513),
        ];
        for (const pattern of badPatterns) {
            expect(() => compilePortableRegex(pattern), pattern).toThrow(PortableRegexError);
            expect(testPortableRegex(pattern, 'aaaa')).toBe(false);
        }

        // Oversized subject > 10,000 code points returns false
        expect(testPortableRegex('^a+$', 'a'.repeat(10001))).toBe(false);
    });
});

describe('Engine v2 conditions, quantifiers, effective-value masking (§0.9, §1–§4)', () => {
    it('evaluates quantifiers including vacuous all/none, count, ../, and $index', () => {
        const ctx = makeContext({
            state: {
                currency: 'GBP',
                items: [
                    { currency: 'GBP', amount: 100, note: 'x' },
                    { currency: ' GBP ', amount: 500, note: 'y' },
                    { currency: 'EUR', amount: 1500, note: null },
                ],
            },
        });

        expect(
            evaluateConditionV2(
                { op: 'all', field: 'items', where: { op: 'gt', field: '$.amount', value: 1000 } },
                makeContext({ state: { items: [] } }),
            ),
        ).toBe(true);

        expect(
            evaluateConditionV2(
                { op: 'none', field: 'items', where: { op: 'gt', field: '$.amount', value: 1000 } },
                makeContext({ state: { items: [] } }),
            ),
        ).toBe(true);

        expect(
            evaluateConditionV2(
                { op: 'any', field: 'items', where: { op: 'gt', field: '$.amount', value: 1000 } },
                ctx,
            ),
        ).toBe(true);

        expect(
            evaluateConditionV2(
                {
                    op: 'count',
                    field: 'items',
                    cmp: 'between',
                    value: [2, null],
                    where: { op: 'equals', field: '$.currency', valueField: '../currency' },
                },
                ctx,
            ),
        ).toBe(true);

        // Hidden row field effective value is null
        const hiddenCtx = makeContext({
            state: { items: [{ note: 'x' }, { note: 'y' }] },
            isHidden: (path) => path === 'items.0.note' || path === 'items.1.note',
        });
        expect(
            evaluateConditionV2(
                { op: 'any', field: 'items', where: { op: 'filled', field: '$.note' } },
                hiddenCtx,
            ),
        ).toBe(false);

        // Hidden repeater itself yields R = []
        const hiddenRepeaterCtx = makeContext({
            state: { items: [{ note: 'x' }] },
            isHidden: (path) => path === 'items',
        });
        expect(
            evaluateConditionV2(
                { op: 'all', field: 'items', where: { op: 'equals', field: '$.note', value: 'z' } },
                hiddenRepeaterCtx,
            ),
        ).toBe(true);
    });

    it('supports date, length, const, server, and ci operators plus relative-date detection', () => {
        const ctx = makeContext({
            state: {
                due: '2026-03-28',
                at: '2026-03-29T01:30',
                emoji: '👍🏽',
                name: 'Straße',
            },
            serverFlags: { eligible: true, 'row_ok@items.0': true },
            engine: {
                timezone: 'Europe/London',
                locale: 'en-GB',
                now: () => Date.parse('2026-03-29T00:30:00.000Z'),
            },
        });

        expect(
            evaluateConditionV2(
                { op: 'before', field: 'due', value: { relative: 'today' } },
                ctx,
            ),
        ).toBe(true);
        expect(
            evaluateConditionV2(
                { op: 'on_or_after', field: 'at', value: '2026-03-29T01:30:00Z' },
                ctx,
            ),
        ).toBe(true);
        expect(evaluateConditionV2({ op: 'after', field: 'at', value: '2026-03-29T01:30:00Z' }, ctx)).toBe(
            false,
        );
        expect(evaluateConditionV2({ op: 'length_eq', field: 'emoji', value: 2 }, ctx)).toBe(true);
        expect(evaluateConditionV2({ op: 'equals', field: 'name', value: 'straße', ci: true }, ctx)).toBe(
            true,
        );
        expect(evaluateConditionV2({ op: 'const', value: true }, ctx)).toBe(true);
        expect(evaluateConditionV2({ op: 'server', key: 'eligible' }, ctx)).toBe(true);
        expect(
            evaluateConditionV2({ op: 'server', key: 'row_ok' }, {
                ...ctx,
                scope: { rowPath: 'items.0', index: 0 },
            }),
        ).toBe(true);
        expect(evaluateConditionV2({ op: 'is_false', field: 'missing' }, ctx)).toBe(false);

        const unknownSpy = vi.fn();
        expect(
            evaluateConditionV2(
                { op: 'future_op' } as unknown as ConditionAstV2,
                ctx,
                { onUnknownOperator: unknownSpy },
            ),
        ).toBe(false);
        expect(unknownSpy).toHaveBeenCalledWith('future_op');

        expect(
            conditionHasRelativeDate({ op: 'within_last_days', field: 'd', value: 7 }),
        ).toBe(true);
        expect(
            collectConditionV2Dependencies({
                op: 'any',
                field: 'items',
                where: { op: 'equals', field: '$.currency', valueField: '../currency' },
            }),
        ).toEqual(['items', 'items.*.currency', 'currency']);
    });
});

describe('Engine v2 formula parser & evaluator (§5)', () => {
    it('evaluates arithmetic, lazy ops, functions, lookups, field(), and $context/$user', () => {
        const ctx = makeContext({
            state: {
                qty: ' 2 ',
                price: '1.5',
                'line-total': 10,
                country: 'DE',
                subtotal: 75,
                items: [{ sku: 'A', total: 10 }, { sku: '   ', total: 20 }, { sku: 'C', total: null }],
            },
            variables: {
                context: { vat_rate: 0.2 },
                user: { authenticated: true, locale: 'de-DE' },
            },
            lookupTables: {
                vat: { type: 'map', entries: { GB: 0.2, DE: 0.19 }, default: 0 },
                shipping: {
                    type: 'ranges',
                    entries: [
                        [0, 4.99],
                        [50, 2.99],
                        [100, 0],
                    ],
                    default: null,
                },
            },
        });

        expect(evaluateFormulaV2('0.1 + 0.2', ctx)).toBe(0.30000000000000004);
        expect(evaluateFormulaV2('qty * price', ctx)).toBe(3);
        expect(evaluateFormulaV2('missing * 3', ctx)).toBeNull();
        expect(evaluateFormulaV2('5 / 0', ctx)).toBeNull();
        expect(evaluateFormulaV2('-5 % 3', ctx)).toBe(-2);
        expect(evaluateFormulaV2('round(1.005, 2)', ctx)).toBe(1.01);
        expect(evaluateFormulaV2('round(-2.5)', ctx)).toBe(-3);
        expect(evaluateFormulaV2('sum(items.*.total)', ctx)).toBe(30);
        expect(evaluateFormulaV2('avg(items.*.total)', ctx)).toBe(15);
        expect(evaluateFormulaV2('count(items)', ctx)).toBe(3);
        expect(evaluateFormulaV2('countFilled(items.*.sku)', ctx)).toBe(2);
        expect(evaluateFormulaV2('count_filled(items)', ctx)).toBe(3);
        expect(evaluateFormulaV2('field("line-total") * $context.vat_rate', ctx)).toBe(2);
        expect(evaluateFormulaV2('lookup("vat", country)', ctx)).toBe(0.19);
        expect(evaluateFormulaV2('lookup_range("shipping", subtotal)', ctx)).toBe(2.99);
        expect(evaluateFormulaV2('lookupRange("shipping", 10)', ctx)).toBe(4.99);
        expect(evaluateFormulaV2('formatNumber(1234567.891, 2, $user.locale)', ctx)).toBe('1.234.567,89');
        expect(evaluateFormulaV2('concat("A", 1.50, null)', ctx)).toBe('A1.5');
        expect(evaluateFormulaV2('substr("Hello", -3, 2)', ctx)).toBe('ll');
        expect(evaluateFormulaV2('upper("straße")', ctx)).toBe('STRASSE');
        expect(evaluateFormulaV2('len("👍🏽")', ctx)).toBe(2);
        expect(evaluateFormulaV2('coalesce(items.1.sku, 0)', ctx)).toBe(0);
        expect(evaluateFormulaV2('trim("  hi  ")', ctx)).toBe('hi');
        expect(evaluateFormulaV2('trim("   ")', ctx)).toBe('');
        expect(evaluateFormulaV2('iif(qty > 1, "yes", 1 / 0)', ctx)).toBe('yes');
        expect(evaluateFormulaV2('1e5', ctx)).toBe(100000);
        expect(collectFormulaDependencies('field("line-total") + sum(items.*.total)')).toEqual([
            'line-total',
            'items.*.total',
        ]);
    });

    it('throws exact compile error codes for invalid formulas', () => {
        const expectCode = (
            expr: string,
            code: string,
            options: ParseFormulaOptions = {},
        ): void => {
            let caught: unknown;
            try {
                parseFormula(expr, options);
            } catch (error) {
                caught = error;
            }
            expect(caught).toBeInstanceOf(FormulaCompileError);
            expect((caught as FormulaCompileError).code).toBe(code);
        };

        expectCode('1 < 2 < 3', 'E_PARSE');
        expectCode('1 == 2 == 3', 'E_PARSE');
        expectCode('+.5', 'E_PARSE');
        expectCode('+5', 'E_PARSE');
        expectCode('5.', 'E_PARSE');
        expectCode('unknown_fn(1)', 'E_UNKNOWN_FUNCTION');
        expectCode('round(1, 2, 3)', 'E_ARITY');
        expectCode('items.*.total + 1', 'E_WILDCARD_CONTEXT');
        expectCode('$submission.id', 'E_SERVER_ONLY');
        expectCode('$index', 'E_SCOPE', { inRowScope: false });
        expectCode('format_date(d, "yyyy-Q")', 'E_FORMAT');
        expectCode('lookup("missing", "a")', 'E_UNKNOWN_TABLE', { lookupTables: {} });
        expectCode('lookup_range("bad", 5)', 'E_TABLE_ORDER', {
            lookupTables: {
                bad: {
                    type: 'ranges',
                    entries: [
                        [10, 'a'],
                        [5, 'b'],
                    ],
                    default: null,
                },
            },
        });
        expectCode('('.repeat(70) + '1' + ')'.repeat(70), 'E_DEPTH');
    });
});

describe('engineRegistry', () => {
    it('exports sorted versioned registry metadata covering all operators, functions, and error codes', () => {
        const registry = getEngineRegistry();
        expect(registry.version).toBe(2);
        expect(registry.operators).toEqual([...CONDITION_AST_OPERATORS]);
        expect(registry.leafOperators).toEqual([...CONDITION_LEAF_OPERATORS]);
        expect(registry.functions).toEqual([...FORMULA_FUNCTIONS]);
        expect(registry.errorCodes).toEqual([...FORMULA_ERROR_CODES]);
        expect(registry.leafOperators).toHaveLength(29);
        expect(registry.operators).toHaveLength(38);
        expect(registry.functions).toHaveLength(28);
        expect(registry.errorCodes).toHaveLength(11);
    });
});

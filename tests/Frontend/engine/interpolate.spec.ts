import { describe, expect, it } from 'vitest';
import fixtureData from '../../fixtures/answer-piping-cases.json';
import { interpolate } from '@/engine/interpolate';
import type { RepeaterRowScope } from '@/types';

interface AnswerPipingFixtureCase {
    name: string;
    template: string;
    state: Record<string, unknown> | unknown[];
    frames: Record<string, unknown>[];
    variables: Record<string, unknown> | unknown[];
    redactedPaths: string[];
    expected: string;
}

const cases = fixtureData.cases as AnswerPipingFixtureCase[];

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

function normalizeRecord(value: Record<string, unknown> | unknown[]): Record<string, unknown> {
    return Array.isArray(value) ? {} : value;
}

describe('interpolate (shared PHP/TS Answer Piping parity fixture)', () => {
    it('loads all 42 parity cases from answer-piping-cases.json', () => {
        expect(cases).toHaveLength(42);
    });

    it.each(cases)('$name', (testCase) => {
        const rowScope = buildRowScope(testCase.frames);
        const redactedPaths =
            testCase.redactedPaths.length > 0 ? new Set(testCase.redactedPaths) : undefined;

        const actual = interpolate(testCase.template, normalizeRecord(testCase.state), {
            rowScope,
            variables: normalizeRecord(testCase.variables),
            redactedPaths,
        });

        expect(actual).toBe(testCase.expected);
    });
});

describe('interpolate boundary, security, and edge cases', () => {
    it('handles null, undefined, and empty templates cleanly', () => {
        expect(interpolate(null, { name: 'Alice' })).toBe('');
        expect(interpolate(undefined, { name: 'Alice' })).toBe('');
        expect(interpolate('', { name: 'Alice' })).toBe('');
    });

    it('returns HTML/script payloads and ampersands verbatim without escaping or double-encoding', () => {
        const xss = '<script>alert("xss")</script> & <img src=x onerror=alert(1)>';
        expect(interpolate('Echo: {{ input }}', { input: xss })).toBe(`Echo: ${xss}`);
        expect(interpolate('A & B: {{ name }}', { name: 'AT&T' })).toBe('A & B: AT&T');
    });

    it('never re-interpolates substituted template syntax and handles adjacent escapes', () => {
        expect(
            interpolate('{{ first }} | \\{{ first }} | {{ second }}\\{{ third }}', {
                first: '{{ secret }}',
                second: 'ok',
                third: 'ignored',
                secret: 'LEAK',
            }),
        ).toBe('{{ secret }} | {{ first }} | ok{{ third }}');

        // Matches AnswerPiper.php: single backslash immediately before `{{` is dropped once.
        expect(interpolate('\\\\{{ name }}', { name: 'Alice' })).toBe('\\{{ name }}');
    });

    it('masks redacted paths across concrete, collapsed, wildcard, and relative repeater scopes without false positives', () => {
        const root = {
            secret: 'root-secret',
            items: [{ secret: 'row-secret', label: 'Row 0' }],
        };
        const outerScope: RepeaterRowScope = {
            path: 'items.0',
            index: 0,
            row: { secret: 'row-secret', label: 'Row 0' },
            parent: null,
        };
        const nestedScope: RepeaterRowScope = {
            path: 'items.0.sub.1',
            index: 1,
            row: { note: 'inner' },
            parent: outerScope,
        };

        // Concrete, collapsed, and wildcard redaction for repeater row paths
        for (const pattern of ['items.0.secret', 'items.secret', 'items.*.secret']) {
            const redacted = new Set([pattern]);
            expect(
                interpolate('{{ items.0.secret | fallback:"MASKED" }}', root, {
                    redactedPaths: redacted,
                }),
            ).toBe('MASKED');
            expect(
                interpolate('{{ $.secret | fallback:"MASKED" }}', root, {
                    rowScope: outerScope,
                    redactedPaths: redacted,
                }),
            ).toBe('MASKED');
            expect(
                interpolate('{{ ../secret | fallback:"MASKED" }}', root, {
                    rowScope: nestedScope,
                    redactedPaths: redacted,
                }),
            ).toBe('MASKED');
        }

        // Root `secret` redaction masks `../secret` at depth 1 and `../../secret` at depth 2,
        // and `$.secret` at depth 0, without falsely redacting repeater row `items.0.secret`.
        const rootRedacted = new Set(['secret']);
        expect(
            interpolate('{{ $.secret | fallback:"MASKED" }}', root, {
                redactedPaths: rootRedacted,
            }),
        ).toBe('MASKED');
        expect(
            interpolate('{{ ../secret | fallback:"MASKED" }}', root, {
                rowScope: outerScope,
                redactedPaths: rootRedacted,
            }),
        ).toBe('MASKED');
        expect(
            interpolate('{{ ../../secret | fallback:"MASKED" }}', root, {
                rowScope: nestedScope,
                redactedPaths: rootRedacted,
            }),
        ).toBe('MASKED');
        expect(
            interpolate('{{ $.secret }}', root, {
                rowScope: outerScope,
                redactedPaths: rootRedacted,
            }),
        ).toBe('row-secret');

        // Variable namespace isolation
        expect(
            interpolate('{{ secret }}|{{ $secret | fallback:"VAR_MASKED" }}', root, {
                variables: { secret: 'var-val' },
                redactedPaths: new Set(['$secret']),
            }),
        ).toBe('root-secret|VAR_MASKED');
        expect(
            interpolate('{{ secret | fallback:"ROOT_MASKED" }}|{{ $secret }}', root, {
                variables: { secret: 'var-val' },
                redactedPaths: new Set(['secret']),
            }),
        ).toBe('ROOT_MASKED|var-val');
    });

    it('blocks prototype-pollution segments and prototype lookups on variables', () => {
        expect(
            interpolate(
                '{{ prototype.x | fallback:"a" }}|{{ $.constructor.name | fallback:"b" }}|{{ $toString | fallback:"c" }}|{{ $constructor | fallback:"d" }}|{{ $length | fallback:"e" }}',
                { prototype: { x: 'bad' } },
                {
                    rowScope: { path: 'items.0', index: 0, row: {}, parent: null },
                    variables: {},
                },
            ),
        ).toBe('a|b|c|d|e');
    });

    it('enforces 8192 Unicode code-point limit (matching PHP mb_strlen)', () => {
        const prefixExact = 'a'.repeat(8192 - '{{a}}'.length);
        expect(interpolate(`${prefixExact}{{a}}`, { a: 'Z' })).toBe(`${prefixExact}Z`);

        const prefixOver = 'a'.repeat(8193 - '{{a}}'.length);
        expect(interpolate(`${prefixOver}{{a}}`, { a: 'Z' })).toBe(`${prefixOver}{{a}}`);

        // 8187 emojis = 16374 UTF-16 code units, but 8187 + 5 = 8192 Unicode code points.
        const emojiExact = '😀'.repeat(8192 - '{{a}}'.length);
        expect(interpolate(`${emojiExact}{{a}}`, { a: 'Z' })).toBe(`${emojiExact}Z`);

        const emojiOver = '😀'.repeat(8193 - '{{a}}'.length);
        expect(interpolate(`${emojiOver}{{a}}`, { a: 'Z' })).toBe(`${emojiOver}{{a}}`);
    });

    it('does not count escapes or invalid placeholders against the 64-replacement budget', () => {
        const valid64 = Array.from({ length: 64 }, () => '{{ x }}').join(' ');
        const template = `\\{{ x }} {{ }} {{ bad..path }} {{ $1bad }} {{ $. }} {{ ../ }} ${valid64} {{ x }}`;
        const expected = `{{ x }} {{ }} {{ bad..path }} {{ $1bad }} {{ $. }} {{ ../ }} ${Array.from({ length: 64 }, () => 'v').join(' ')} {{ x }}`;
        expect(interpolate(template, { x: 'v' })).toBe(expected);
    });

    it('handles numeric, currency, and rounding edge cases including -0 and scientific notation', () => {
        expect(
            interpolate(
                '{{ negZero | number:2 }}|{{ roundUp | number:2 }}|{{ tinySci | number:2 }}|{{ nanVal | number:2 }}|{{ infVal | number:2 }}|{{ negC | currency:eur }}|{{ badCode | currency:12 }}|{{ shortCode | currency:US }}|{{ sciStr | currency:USD }}',
                {
                    negZero: -0,
                    roundUp: 35.855,
                    tinySci: 1e-7,
                    nanVal: Number.NaN,
                    infVal: Number.POSITIVE_INFINITY,
                    negC: -0.005,
                    badCode: 10,
                    shortCode: 10,
                    sciStr: '1e5',
                },
            ),
        ).toBe('0.00|35.86|0.00|||-€0.01|$10.00|$10.00|1e5');
    });

    it('validates strict Gregorian dates including century leap years and early years', () => {
        expect(
            interpolate(
                '{{ c1900 | date:DD/MM/YYYY }}|{{ c2000 | date:DD/MM/YYYY }}|{{ early | date:YYYY-MMM-DD }}|{{ num | date:DD/MM/YYYY }}',
                {
                    c1900: '1900-02-29',
                    c2000: '2000-02-29',
                    early: '0099-03-05',
                    num: 20261221,
                },
            ),
        ).toBe('1900-02-29|29/02/2000|0099-Mar-05|20261221');
    });

    it('handles astral Unicode in title filter, empty DateRangeValue, and scalar label objects', () => {
        expect(
            interpolate(
                '{{ astral | title }}|[{{ emptyRange }}]|{{ zeroLabel }}|{{ boolLabel }}|{{ list | join:"|" }}|{{ plain | join:"|" }}',
                {
                    astral: '😀foo bAR',
                    emptyRange: { start: '', end: '' },
                    zeroLabel: { label: 0 },
                    boolLabel: { label: false },
                    list: [['a', 0], false, '', { name: 'doc.pdf', token: 't' }, { x: 1 }],
                    plain: { start: '2026-01-01', end: '2026-01-02' },
                },
            ),
        ).toBe('😀foo Bar|[]|0|false|a|0|false|doc.pdf|2026-01-01 – 2026-01-02');
    });

    it('ignores empty pipeline segments, preserves colons in quoted args, and returns empty above root', () => {
        expect(
            interpolate('{{ name | | upper }}|{{ missing | fallback:"a:b" }}|{{ ../../x | fallback:"above" }}', {
                name: 'acme',
            }, {
                rowScope: { path: 'items.0', index: 0, row: {}, parent: null },
            }),
        ).toBe('ACME|a:b|above');
    });

    it('treats unclosed quote inside placeholder as unclosed literal', () => {
        expect(interpolate('{{ missing | fallback:"oops }} {{ name }}', { name: 'Alice' })).toBe(
            '{{ missing | fallback:"oops }} {{ name }}',
        );
    });
});

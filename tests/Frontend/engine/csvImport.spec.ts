import { describe, expect, it } from 'vitest';
import {
    CSV_MAX_COLUMNS,
    CSV_MAX_INPUT_BYTES,
    CSV_MAX_ROWS,
    DEFAULT_CSV_FORMULA_POLICY,
    mapCsvToRepeaterRows,
    parseCsvText,
    sanitizeCsvCell,
} from '@/engine/csvImport';
import type { FieldSchema } from '@/types';

function makeField(overrides: Partial<FieldSchema> & { name: string }): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        path: `$.${overrides.name}`,
        label: overrides.name,
        placeholder: null,
        hint: null,
        tooltip: null,
        prefix: null,
        suffix: null,
        icon: null,
        copyable: false,
        columnSpan: null,
        columnStart: null,
        labelPosition: null,
        wrapperClass: null,
        inputClass: null,
        default: null,
        required: false,
        disabled: false,
        readonly: false,
        clearWhenHidden: null,
        validateOn: null,
        validationDebounceMs: null,
        errorDisplay: null,
        inputMask: null,
        unmaskOnSubmit: false,
        deprecated: null,
        conditions: {
            visible: null,
            disabled: null,
            readonly: null,
            required: null,
            fetch: null,
        },
        overrides: [],
        props: {},
        options: [],
        remote: null,
        ...overrides,
    };
}

describe('csvImport', () => {
    it('defaults formula policy to strip', () => {
        expect(DEFAULT_CSV_FORMULA_POLICY).toBe('strip');
    });

    it('parses RFC-4180 quoted commas, escaped quotes, embedded newlines, and strips UTF-8 BOM', () => {
        const input = '\uFEFFname,notes,qty\r\n"Acme, ""Inc.""","Line 1\nLine 2",3\r\nBeta,Simple,5\r\n';
        const result = parseCsvText(input);

        expect(result.ok).toBe(true);
        expect(result.delimiter).toBe(',');
        expect(result.rows).toEqual([
            ['name', 'notes', 'qty'],
            ['Acme, "Inc."', 'Line 1\nLine 2', '3'],
            ['Beta', 'Simple', '5'],
        ]);
        expect(result.warnings).toEqual([]);
    });

    it('auto-detects tab and semicolon delimiters ignoring delimiters inside quotes', () => {
        const tsv = parseCsvText('sku\tqty\tprice\nA-1\t2\t19.99');
        expect(tsv.ok).toBe(true);
        expect(tsv.delimiter).toBe('\t');
        expect(tsv.rows).toEqual([
            ['sku', 'qty', 'price'],
            ['A-1', '2', '19.99'],
        ]);

        const semi = parseCsvText('"Smith, John";42;10.00');
        expect(semi.ok).toBe(true);
        expect(semi.delimiter).toBe(';');
        expect(semi.rows).toEqual([['Smith, John', '42', '10.00']]);
    });

    it('neutralizes formula injection per policy while preserving signed numbers', () => {
        expect(sanitizeCsvCell('-42.50', 'strip')).toEqual({
            value: '-42.50',
            sanitized: false,
            blocked: false,
        });
        expect(sanitizeCsvCell('+10', 'strip')).toEqual({
            value: '+10',
            sanitized: false,
            blocked: false,
        });
        expect(sanitizeCsvCell('-$4.50', 'strip')).toEqual({
            value: '-$4.50',
            sanitized: false,
            blocked: false,
        });
        expect(sanitizeCsvCell('-1,234.56', 'strip')).toEqual({
            value: '-1,234.56',
            sanitized: false,
            blocked: false,
        });
        expect(sanitizeCsvCell(' -1,234.56 ', 'strip')).toEqual({
            value: ' -1,234.56 ',
            sanitized: false,
            blocked: false,
        });
        expect(sanitizeCsvCell('-$ 1,200.50', 'strip')).toEqual({
            value: '-$ 1,200.50',
            sanitized: false,
            blocked: false,
        });
        expect(sanitizeCsvCell('-1e5', 'strip')).toEqual({
            value: '-1e5',
            sanitized: false,
            blocked: false,
        });
        expect(sanitizeCsvCell(" +cmd|'/C calc'!A0", 'strip')).toEqual({
            value: "cmd|'/C calc'!A0",
            sanitized: true,
            blocked: false,
        });
        expect(sanitizeCsvCell("= =CMD('calc')", 'strip')).toEqual({
            value: "CMD('calc')",
            sanitized: true,
            blocked: false,
        });
        expect(sanitizeCsvCell('-$1+1', 'strip')).toEqual({
            value: '$1+1',
            sanitized: true,
            blocked: false,
        });
        expect(sanitizeCsvCell('=$4.50', 'strip')).toEqual({
            value: '$4.50',
            sanitized: true,
            blocked: false,
        });
        expect(sanitizeCsvCell("=CMD|' /C calc'!A0", 'strip')).toEqual({
            value: "CMD|' /C calc'!A0",
            sanitized: true,
            blocked: false,
        });
        expect(sanitizeCsvCell('  =SUM(A1:A2)', 'strip')).toEqual({
            value: 'SUM(A1:A2)',
            sanitized: true,
            blocked: false,
        });
        expect(sanitizeCsvCell('@SUM(1,2)', 'prefix')).toEqual({
            value: "'@SUM(1,2)",
            sanitized: true,
            blocked: false,
        });
        expect(sanitizeCsvCell('+SUM(1,2)', 'reject')).toEqual({
            value: null,
            sanitized: false,
            blocked: true,
        });
        expect(sanitizeCsvCell('=1+1', 'allow')).toEqual({
            value: '=1+1',
            sanitized: false,
            blocked: false,
        });

        const parsed = parseCsvText("=CMD|' /C calc'!A0\t-42.50\t+10");
        expect(parsed.ok).toBe(true);
        expect(parsed.rows).toEqual([["CMD|' /C calc'!A0", '-42.50', '+10']]);
        expect(parsed.warnings).toHaveLength(1);
        expect(parsed.warnings[0]?.code).toBe('formula_sanitized');

        const rejected = parseCsvText('=1+1,ok', { formulaPolicy: 'reject' });
        expect(rejected.ok).toBe(false);
        expect(rejected.error).toBe('formula_injection_blocked');
    });

    it('enforces hard byte, row, column, cell length, and total cell caps', () => {
        const oversized = 'a'.repeat(CSV_MAX_INPUT_BYTES + 1);
        expect(parseCsvText(oversized)).toMatchObject({
            ok: false,
            error: 'input_too_large',
        });

        const tooManyRows = Array.from({ length: CSV_MAX_ROWS + 1 }, (_, i) => `r${i}`).join('\n');
        expect(parseCsvText(tooManyRows)).toMatchObject({
            ok: false,
            error: 'too_many_rows',
        });

        const tooManyCols = Array.from({ length: CSV_MAX_COLUMNS + 1 }, (_, i) => `c${i}`).join(',');
        expect(parseCsvText(tooManyCols)).toMatchObject({
            ok: false,
            error: 'too_many_columns',
        });

        expect(parseCsvText('a'.repeat(10_001))).toMatchObject({
            ok: false,
            error: 'cell_too_large',
        });

        expect(
            parseCsvText('a,b,c\n1,2,3', { maxTotalCells: 4 }),
        ).toMatchObject({
            ok: false,
            error: 'too_many_cells',
        });
    });

    it('auto-maps headers, rejects prototype-pollution headers, skips restricted fields, and coerces values', () => {
        const fields: FieldSchema[] = [
            makeField({ name: 'item_name', label: 'Item Name', component: 'text' }),
            makeField({ name: 'qty', label: 'Quantity', component: 'number' }),
            makeField({ name: 'unit_price', label: 'Unit Price', component: 'currency' }),
            makeField({ name: 'active', label: 'Active', component: 'checkbox' }),
            makeField({
                name: 'tags',
                label: 'Tags',
                component: 'multi-select',
                options: [
                    { value: 'urgent', label: 'Urgent' },
                    { value: 'vip', label: 'VIP' },
                ],
            }),
            makeField({ name: 'secret', label: 'Secret', component: 'password' }),
            makeField({ name: 'locked', label: 'Locked', component: 'text', readonly: true }),
            makeField({ name: 'off', label: 'Off', component: 'text', disabled: true }),
        ];

        const csv = [
            '__proto__,constructor,prototype,Item Name,qty,Unit Price,active,tags,secret,locked,off',
            'bad,bad,bad,Widget A,"1,250",$19.95,yes,"Urgent | vip",pw,ro,dis',
            'bad,bad,bad,Widget B,-5,-$4.50,no,"vip,urgent",pw2,ro2,dis2',
        ].join('\n');

        const result = mapCsvToRepeaterRows(csv, fields);
        expect(result.ok).toBe(true);
        expect(result.mappedColumns).toEqual(['item_name', 'qty', 'unit_price', 'active', 'tags']);
        expect(result.rows).toEqual([
            {
                item_name: 'Widget A',
                qty: 1250,
                unit_price: 19.95,
                active: true,
                tags: ['urgent', 'vip'],
            },
            {
                item_name: 'Widget B',
                qty: -5,
                unit_price: -4.5,
                active: false,
                tags: ['vip', 'urgent'],
            },
        ]);

        const rejectedHeaders = result.warnings.filter((w) => w.code === 'header_rejected');
        expect(rejectedHeaders.map((w) => w.column)).toEqual([
            '__proto__',
            'constructor',
            'prototype',
        ]);
        expect(Object.prototype.hasOwnProperty.call({}, 'polluted')).toBe(false);
    });

    it('falls back to positional mapping and respects maxItems truncation', () => {
        const fields: FieldSchema[] = [
            makeField({ name: 'sku', component: 'text' }),
            makeField({ name: 'qty', component: 'number' }),
        ];

        const result = mapCsvToRepeaterRows('A1,10\nA2,20\nA3,30', fields, { maxItems: 2 });
        expect(result.ok).toBe(true);
        expect(result.rows).toEqual([
            { sku: 'A1', qty: 10 },
            { sku: 'A2', qty: 20 },
        ]);
        expect(result.truncatedCount).toBe(1);
        expect(result.warnings.some((w) => w.code === 'row_truncated')).toBe(true);
    });

    it('reports malformed quotes and coercion warnings cleanly', () => {
        expect(parseCsvText('"unclosed quote')).toMatchObject({
            ok: false,
            error: 'unterminated_quote',
        });

        const fields = [
            makeField({ name: 'qty', component: 'number' }),
            makeField({ name: 'enabled', component: 'toggle' }),
        ];
        const result = mapCsvToRepeaterRows('qty,enabled\nnot-a-num,maybe', fields);
        expect(result.ok).toBe(true);
        expect(result.rows).toEqual([{ qty: null, enabled: false }]);
        expect(result.warnings.filter((w) => w.code === 'coercion_failed')).toHaveLength(2);
    });
});

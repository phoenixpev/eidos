import { MULTI_VALUE_COMPONENTS } from '../registry/constants';
import type { FieldSchema } from '../types';
import { isSafeKey, setByPathMutable } from './path';

export const CSV_MAX_INPUT_BYTES = 1_048_576;
export const CSV_MAX_ROWS = 500;
export const CSV_MAX_COLUMNS = 100;
export const CSV_MAX_CELL_LENGTH = 10_000;
export const CSV_MAX_TOTAL_CELLS = 50_000;

export type CsvFormulaPolicy = 'strip' | 'prefix' | 'reject' | 'allow';
export type CsvDelimiter = ',' | '\t' | ';';

export const DEFAULT_CSV_FORMULA_POLICY: CsvFormulaPolicy = 'strip';

export type CsvWarningCode =
    | 'formula_sanitized'
    | 'header_rejected'
    | 'row_truncated'
    | 'column_ignored'
    | 'coercion_failed';

export interface CsvImportWarning {
    row: number;
    column: string;
    code: CsvWarningCode;
    message: string;
}

export interface CsvParseOptions {
    delimiter?: CsvDelimiter;
    maxBytes?: number;
    maxRows?: number;
    maxColumns?: number;
    maxCellLength?: number;
    maxTotalCells?: number;
    formulaPolicy?: CsvFormulaPolicy;
}

export interface CsvParseResult {
    ok: boolean;
    delimiter: CsvDelimiter;
    rows: string[][];
    warnings: CsvImportWarning[];
    error: string | null;
}

export interface CsvMapOptions extends CsvParseOptions {
    hasHeader?: boolean;
    maxItems?: number | null;
}

export interface CsvImportResult {
    ok: boolean;
    delimiter: CsvDelimiter;
    rows: Record<string, unknown>[];
    warnings: CsvImportWarning[];
    error: string | null;
    truncatedCount: number;
    mappedColumns: string[];
}

export interface CsvSanitizeResult {
    value: string | null;
    sanitized: boolean;
    blocked: boolean;
}

const SAFE_SIGNED_NUMBER_RE = /^[+-](?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?(?:[eE][+-]?\d+)?$/;
const SAFE_SIGNED_CURRENCY_RE = /^[+-]\s*[$€£¥₹]\s*(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?$/;
const FORMULA_TRIGGER_RE = /^(?:[=+\-@\t\r]|\s+[=+\-@])/;
const LEADING_WS_AND_FORMULA_CHARS_RE = /^[\s=+\-@\t\r]+/;
const STRICT_NUMBER_RE = /^[+-]?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?$/;
const CURRENCY_NUMBER_RE =
    /^(?:[+-]?[$€£¥₹]?\s*(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?|[$€£¥₹]\s*[+-]?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?)$/;

const SKIP_FIELD_COMPONENTS = new Set<string>([
    'password',
    'display',
    'alert',
    'heading',
    'paragraph',
    'divider',
    'summary',
]);

const BOOLEAN_TRUE_VALUES = new Set<string>(['true', '1', 'yes', 'y', 'on', 'checked']);
const BOOLEAN_FALSE_VALUES = new Set<string>(['false', '0', 'no', 'n', 'off', 'unchecked']);

const VALID_DELIMITERS = new Set<string>([',', '\t', ';']);

function clampLimit(requested: number | undefined, hardMax: number): number {
    if (requested === undefined || !Number.isFinite(requested)) {
        return hardMax;
    }
    return Math.min(hardMax, Math.max(1, Math.floor(requested)));
}

function getUtf8ByteLength(input: string): number {
    if (typeof TextEncoder !== 'undefined') {
        return new TextEncoder().encode(input).byteLength;
    }
    let bytes = 0;
    for (let i = 0; i < input.length; i += 1) {
        const code = input.charCodeAt(i);
        if (code < 0x80) {
            bytes += 1;
        } else if (code < 0x800) {
            bytes += 2;
        } else if (code >= 0xd800 && code <= 0xdbff) {
            bytes += 4;
            i += 1;
        } else {
            bytes += 3;
        }
    }
    return bytes;
}

function stripUtf8Bom(input: string): string {
    return input.charCodeAt(0) === 0xfeff ? input.slice(1) : input;
}

function detectDelimiter(input: string): CsvDelimiter {
    let inQuotes = false;
    let commaCount = 0;
    let tabCount = 0;
    let semicolonCount = 0;
    let sawContent = false;

    for (let i = 0; i < input.length; i += 1) {
        const ch = input[i];
        if (inQuotes) {
            if (ch === '"') {
                if (input[i + 1] === '"') {
                    i += 1;
                } else {
                    inQuotes = false;
                }
            }
            continue;
        }

        if (ch === '"') {
            inQuotes = true;
            sawContent = true;
            continue;
        }
        if (ch === '\r' || ch === '\n') {
            if (sawContent) {
                break;
            }
            continue;
        }
        if (ch !== ' ') {
            sawContent = true;
        }
        if (ch === ',') {
            commaCount += 1;
        } else if (ch === '\t') {
            tabCount += 1;
        } else if (ch === ';') {
            semicolonCount += 1;
        }
    }

    if (tabCount > 0 && tabCount >= commaCount && tabCount >= semicolonCount) {
        return '\t';
    }
    if (semicolonCount > commaCount) {
        return ';';
    }
    return ',';
}

export function sanitizeCsvCell(
    value: string,
    policy: CsvFormulaPolicy = DEFAULT_CSV_FORMULA_POLICY,
): CsvSanitizeResult {
    if (policy === 'allow' || value.length === 0) {
        return { value, sanitized: false, blocked: false };
    }

    const trimmed = value.trim();
    if (SAFE_SIGNED_NUMBER_RE.test(trimmed) || SAFE_SIGNED_CURRENCY_RE.test(trimmed)) {
        return { value, sanitized: false, blocked: false };
    }

    if (!FORMULA_TRIGGER_RE.test(value)) {
        return { value, sanitized: false, blocked: false };
    }

    if (policy === 'reject') {
        return { value: null, sanitized: false, blocked: true };
    }

    if (policy === 'prefix') {
        return { value: `'${value}`, sanitized: true, blocked: false };
    }

    let stripped = value;
    while (FORMULA_TRIGGER_RE.test(stripped)) {
        stripped = stripped.replace(LEADING_WS_AND_FORMULA_CHARS_RE, '');
    }

    return { value: stripped, sanitized: true, blocked: false };
}

export function parseCsvText(input: string, options: CsvParseOptions = {}): CsvParseResult {
    const maxBytes = clampLimit(options.maxBytes, CSV_MAX_INPUT_BYTES);
    const maxRows = clampLimit(options.maxRows, CSV_MAX_ROWS);
    const maxColumns = clampLimit(options.maxColumns, CSV_MAX_COLUMNS);
    const maxCellLength = clampLimit(options.maxCellLength, CSV_MAX_CELL_LENGTH);
    const maxTotalCells = clampLimit(options.maxTotalCells, CSV_MAX_TOTAL_CELLS);
    const formulaPolicy = options.formulaPolicy ?? DEFAULT_CSV_FORMULA_POLICY;

    const fallbackDelimiter: CsvDelimiter =
        options.delimiter && VALID_DELIMITERS.has(options.delimiter) ? options.delimiter : ',';

    if (getUtf8ByteLength(input) > maxBytes) {
        return {
            ok: false,
            delimiter: fallbackDelimiter,
            rows: [],
            warnings: [],
            error: 'input_too_large',
        };
    }

    const source = stripUtf8Bom(input);
    const delimiter: CsvDelimiter =
        options.delimiter && VALID_DELIMITERS.has(options.delimiter)
            ? options.delimiter
            : detectDelimiter(source);

    if (source.length === 0) {
        return { ok: true, delimiter, rows: [], warnings: [], error: null };
    }

    const rows: string[][] = [];
    const warnings: CsvImportWarning[] = [];
    let currentRow: string[] = [];
    let currentCell = '';
    let inQuotes = false;
    let atFieldStart = true;
    let fieldWasQuoted = false;
    let rowHasQuotedField = false;
    let totalCells = 0;

    const fail = (error: string): CsvParseResult => ({
        ok: false,
        delimiter,
        rows: [],
        warnings,
        error,
    });

    const finalizeCell = (): string | null => {
        const rowNumber = rows.length + 1;
        const colNumber = currentRow.length + 1;

        if (currentRow.length + 1 > maxColumns) {
            return 'too_many_columns';
        }
        totalCells += 1;
        if (totalCells > maxTotalCells) {
            return 'too_many_cells';
        }

        const sanitized = sanitizeCsvCell(currentCell, formulaPolicy);
        if (sanitized.blocked) {
            warnings.push({
                row: rowNumber,
                column: String(colNumber),
                code: 'formula_sanitized',
                message: `Blocked potential formula expression in row ${rowNumber}, column ${colNumber}.`,
            });
            return 'formula_injection_blocked';
        }

        if (sanitized.sanitized) {
            warnings.push({
                row: rowNumber,
                column: String(colNumber),
                code: 'formula_sanitized',
                message: `Sanitized potential formula prefix in row ${rowNumber}, column ${colNumber}.`,
            });
        }

        currentRow.push(sanitized.value ?? '');
        currentCell = '';
        atFieldStart = true;
        fieldWasQuoted = false;
        return null;
    };

    const finalizeRow = (): string | null => {
        const cellError = finalizeCell();
        if (cellError) {
            return cellError;
        }

        const isBlankLine =
            !rowHasQuotedField && currentRow.length === 1 && currentRow[0] === '';

        if (!isBlankLine) {
            if (rows.length + 1 > maxRows) {
                return 'too_many_rows';
            }
            rows.push(currentRow);
        }

        currentRow = [];
        rowHasQuotedField = false;
        return null;
    };

    for (let i = 0; i < source.length; i += 1) {
        const ch = source[i] ?? '';

        if (inQuotes) {
            if (ch === '"') {
                if (source[i + 1] === '"') {
                    if (currentCell.length + 1 > maxCellLength) {
                        return fail('cell_too_large');
                    }
                    currentCell += '"';
                    i += 1;
                } else {
                    inQuotes = false;
                }
            } else {
                if (currentCell.length + 1 > maxCellLength) {
                    return fail('cell_too_large');
                }
                currentCell += ch;
            }
            continue;
        }

        if (fieldWasQuoted) {
            if (ch === delimiter) {
                const err = finalizeCell();
                if (err) {
                    return fail(err);
                }
                continue;
            }
            if (ch === '\r') {
                if (source[i + 1] === '\n') {
                    i += 1;
                }
                const err = finalizeRow();
                if (err) {
                    return fail(err);
                }
                continue;
            }
            if (ch === '\n') {
                const err = finalizeRow();
                if (err) {
                    return fail(err);
                }
                continue;
            }
            return fail('invalid_quote_sequence');
        }

        if (atFieldStart && ch === '"') {
            inQuotes = true;
            atFieldStart = false;
            fieldWasQuoted = true;
            rowHasQuotedField = true;
            continue;
        }

        if (ch === delimiter) {
            const err = finalizeCell();
            if (err) {
                return fail(err);
            }
            continue;
        }

        if (ch === '\r') {
            if (source[i + 1] === '\n') {
                i += 1;
            }
            const err = finalizeRow();
            if (err) {
                return fail(err);
            }
            continue;
        }

        if (ch === '\n') {
            const err = finalizeRow();
            if (err) {
                return fail(err);
            }
            continue;
        }

        if (currentCell.length + 1 > maxCellLength) {
            return fail('cell_too_large');
        }
        currentCell += ch;
        atFieldStart = false;
    }

    if (inQuotes) {
        return fail('unterminated_quote');
    }

    if (currentRow.length > 0 || currentCell.length > 0 || rowHasQuotedField) {
        const err = finalizeRow();
        if (err) {
            return fail(err);
        }
    }

    return { ok: true, delimiter, rows, warnings, error: null };
}

function normalizeHeaderToken(value: string): string {
    return value.trim().toLowerCase().replace(/[\s_-]+/g, '');
}

function isForbiddenHeader(value: string): boolean {
    const trimmed = value.trim();
    if (trimmed.length === 0) {
        return false;
    }
    return !isSafeKey(trimmed) || !isSafeKey(trimmed.toLowerCase());
}

function getFieldRowKey(field: FieldSchema): string {
    if (isSafeKey(field.name)) {
        return field.name;
    }
    const stripped = field.path.startsWith('$.') ? field.path.slice(2) : field.path;
    return stripped;
}

function isUsableTargetField(field: FieldSchema): boolean {
    if (field.nodeType !== 'field') {
        return false;
    }
    if (SKIP_FIELD_COMPONENTS.has(field.component)) {
        return false;
    }
    if (field.disabled || field.readonly) {
        return false;
    }
    const key = getFieldRowKey(field);
    return key.length > 0 && key.split('.').every((segment) => isSafeKey(segment));
}

function buildFieldMatcher(fields: FieldSchema[]): {
    exactMap: Map<string, FieldSchema>;
    normalizedMap: Map<string, FieldSchema>;
} {
    const exactMap = new Map<string, FieldSchema>();
    const normalizedMap = new Map<string, FieldSchema>();

    const register = (candidate: string, field: FieldSchema): void => {
        const trimmed = candidate.trim().toLowerCase();
        if (!trimmed) {
            return;
        }
        if (!exactMap.has(trimmed)) {
            exactMap.set(trimmed, field);
        }
        const normalized = normalizeHeaderToken(candidate);
        if (normalized && !normalizedMap.has(normalized)) {
            normalizedMap.set(normalized, field);
        }
    };

    for (const field of fields) {
        register(field.name, field);
        register(field.path, field);
        if (field.path.startsWith('$.')) {
            register(field.path.slice(2), field);
        }
        register(field.label, field);
    }

    return { exactMap, normalizedMap };
}

function matchHeaderToField(
    header: string,
    exactMap: Map<string, FieldSchema>,
    normalizedMap: Map<string, FieldSchema>,
): FieldSchema | null {
    const trimmed = header.trim().toLowerCase();
    if (!trimmed) {
        return null;
    }
    return exactMap.get(trimmed) ?? normalizedMap.get(normalizeHeaderToken(header)) ?? null;
}

function coerceCsvValue(
    raw: string,
    field: FieldSchema,
): { value: unknown; warning?: string } {
    const component = field.component;

    if (component === 'number') {
        const trimmed = raw.trim();
        if (trimmed === '') {
            return { value: null };
        }
        if (!STRICT_NUMBER_RE.test(trimmed)) {
            return { value: null, warning: `Could not parse "${trimmed}" as a number.` };
        }
        const numeric = Number(trimmed.replace(/,/g, ''));
        if (!Number.isFinite(numeric)) {
            return { value: null, warning: `Could not parse "${trimmed}" as a finite number.` };
        }
        return { value: numeric };
    }

    if (component === 'currency') {
        const trimmed = raw.trim();
        if (trimmed === '') {
            return { value: null };
        }
        if (!CURRENCY_NUMBER_RE.test(trimmed)) {
            return { value: null, warning: `Could not parse "${trimmed}" as a currency amount.` };
        }
        const cleaned = trimmed.replace(/[$€£¥₹,\s]/g, '');
        const numeric = Number(cleaned);
        if (!Number.isFinite(numeric)) {
            return { value: null, warning: `Could not parse "${trimmed}" as a currency amount.` };
        }
        return { value: numeric };
    }

    if (component === 'checkbox' || component === 'toggle') {
        const lower = raw.trim().toLowerCase();
        if (lower === '') {
            return { value: false };
        }
        if (BOOLEAN_TRUE_VALUES.has(lower)) {
            return { value: true };
        }
        if (BOOLEAN_FALSE_VALUES.has(lower)) {
            return { value: false };
        }
        return { value: false, warning: `Could not parse "${raw.trim()}" as a boolean.` };
    }

    if (MULTI_VALUE_COMPONENTS.has(component)) {
        const trimmed = raw.trim();
        if (trimmed === '') {
            return { value: [] };
        }
        const separator = trimmed.includes('|') ? '|' : ',';
        const parts = trimmed
            .split(separator)
            .map((part) => part.trim())
            .filter((part) => part.length > 0);

        if (field.options.length > 0 && component !== 'tag-input') {
            return {
                value: parts.map((part) => {
                    const lower = part.toLowerCase();
                    const matched = field.options.find(
                        (opt) =>
                            String(opt.value) === part || opt.label.trim().toLowerCase() === lower,
                    );
                    return matched ? matched.value : part;
                }),
            };
        }

        return { value: parts };
    }

    if (
        (component === 'select' ||
            component === 'radio-group' ||
            component === 'segmented-control' ||
            component === 'combobox') &&
        field.options.length > 0
    ) {
        const trimmed = raw.trim();
        if (trimmed === '') {
            return { value: null };
        }
        const lower = trimmed.toLowerCase();
        const matched = field.options.find(
            (opt) => String(opt.value) === trimmed || opt.label.trim().toLowerCase() === lower,
        );
        return { value: matched ? matched.value : trimmed };
    }

    return { value: raw };
}

export function mapCsvToRepeaterRows(
    input: string,
    childFields: FieldSchema[],
    options: CsvMapOptions = {},
): CsvImportResult {
    const parsed = parseCsvText(input, options);
    if (!parsed.ok) {
        return {
            ok: false,
            delimiter: parsed.delimiter,
            rows: [],
            warnings: parsed.warnings,
            error: parsed.error,
            truncatedCount: 0,
            mappedColumns: [],
        };
    }

    if (parsed.rows.length === 0) {
        return {
            ok: true,
            delimiter: parsed.delimiter,
            rows: [],
            warnings: parsed.warnings,
            error: null,
            truncatedCount: 0,
            mappedColumns: [],
        };
    }

    const usableFields = childFields.filter(isUsableTargetField);
    const { exactMap, normalizedMap } = buildFieldMatcher(usableFields);
    const warnings: CsvImportWarning[] = [...parsed.warnings];

    const firstRow = parsed.rows[0] ?? [];
    const autoDetectedHeader =
        firstRow.length > 0 &&
        (firstRow.some(
            (cell) => !isForbiddenHeader(cell) && matchHeaderToField(cell, exactMap, normalizedMap) !== null,
        ) ||
            firstRow.every((cell) => isForbiddenHeader(cell) && cell.trim().length > 0));

    const useHeaderRow = options.hasHeader ?? autoDetectedHeader;

    const columnTargets: Array<{ colIndex: number; field: FieldSchema | null; headerLabel: string }> = [];
    const mappedColumns: string[] = [];

    if (useHeaderRow) {
        for (let colIndex = 0; colIndex < firstRow.length; colIndex += 1) {
            const rawHeader = firstRow[colIndex] ?? '';
            if (isForbiddenHeader(rawHeader)) {
                warnings.push({
                    row: 1,
                    column: rawHeader.trim(),
                    code: 'header_rejected',
                    message: `Rejected unsafe header "${rawHeader.trim()}".`,
                });
                columnTargets.push({ colIndex, field: null, headerLabel: rawHeader.trim() });
                continue;
            }

            const matched = matchHeaderToField(rawHeader, exactMap, normalizedMap);
            if (!matched) {
                warnings.push({
                    row: 1,
                    column: rawHeader.trim() || String(colIndex + 1),
                    code: 'column_ignored',
                    message: `Ignored unmapped column "${rawHeader.trim() || colIndex + 1}".`,
                });
                columnTargets.push({
                    colIndex,
                    field: null,
                    headerLabel: rawHeader.trim() || String(colIndex + 1),
                });
                continue;
            }

            const rowKey = getFieldRowKey(matched);
            mappedColumns.push(rowKey);
            columnTargets.push({
                colIndex,
                field: matched,
                headerLabel: rawHeader.trim() || rowKey,
            });
        }
    } else {
        const colCount = firstRow.length;
        for (let colIndex = 0; colIndex < colCount; colIndex += 1) {
            const field = usableFields[colIndex] ?? null;
            if (!field) {
                warnings.push({
                    row: 1,
                    column: String(colIndex + 1),
                    code: 'column_ignored',
                    message: `Ignored extra positional column ${colIndex + 1}.`,
                });
                columnTargets.push({ colIndex, field: null, headerLabel: String(colIndex + 1) });
                continue;
            }
            const rowKey = getFieldRowKey(field);
            mappedColumns.push(rowKey);
            columnTargets.push({ colIndex, field, headerLabel: rowKey });
        }
    }

    const rawDataRows = useHeaderRow ? parsed.rows.slice(1) : parsed.rows;
    const maxItems =
        options.maxItems !== undefined && options.maxItems !== null && Number.isFinite(options.maxItems)
            ? Math.max(0, Math.floor(options.maxItems))
            : null;
    const maxDataRows =
        maxItems !== null ? Math.min(maxItems, CSV_MAX_ROWS) : CSV_MAX_ROWS;

    let truncatedCount = 0;
    let effectiveDataRows = rawDataRows;
    if (rawDataRows.length > maxDataRows) {
        truncatedCount = rawDataRows.length - maxDataRows;
        effectiveDataRows = rawDataRows.slice(0, maxDataRows);
        warnings.push({
            row: useHeaderRow ? maxDataRows + 2 : maxDataRows + 1,
            column: '',
            code: 'row_truncated',
            message: `Truncated ${truncatedCount} row(s) to respect the maximum row limit (${maxDataRows}).`,
        });
    }

    // Relabel column index in formula_sanitized warnings when a header or field name is known
    for (let i = 0; i < warnings.length; i += 1) {
        const warning = warnings[i];
        if (!warning || warning.code !== 'formula_sanitized') {
            continue;
        }
        const colIdx = Number(warning.column) - 1;
        const target = columnTargets[colIdx];
        if (target?.headerLabel) {
            warnings[i] = { ...warning, column: target.headerLabel };
        }
    }

    const mappedRows: Record<string, unknown>[] = [];
    for (let dataIdx = 0; dataIdx < effectiveDataRows.length; dataIdx += 1) {
        const rawRow = effectiveDataRows[dataIdx] ?? [];
        const rowNumber = useHeaderRow ? dataIdx + 2 : dataIdx + 1;
        const rowObject: Record<string, unknown> = {};

        for (const target of columnTargets) {
            if (!target.field) {
                continue;
            }
            const rawCell = rawRow[target.colIndex] ?? '';
            const coerced = coerceCsvValue(rawCell, target.field);
            if (coerced.warning) {
                warnings.push({
                    row: rowNumber,
                    column: target.headerLabel,
                    code: 'coercion_failed',
                    message: coerced.warning,
                });
            }
            const rowKey = getFieldRowKey(target.field);
            if (rowKey.includes('.')) {
                setByPathMutable(rowObject, rowKey, coerced.value);
            } else if (isSafeKey(rowKey)) {
                rowObject[rowKey] = coerced.value;
            }
        }

        mappedRows.push(rowObject);
    }

    return {
        ok: true,
        delimiter: parsed.delimiter,
        rows: mappedRows,
        warnings,
        error: null,
        truncatedCount,
        mappedColumns,
    };
}

import type { RepeaterRowScope, SchemaVariables } from '../types';
import { isEmptyValue } from './evaluateCondition';
import { getByPath, isSafeKey, resolveFieldPath } from './path';

const MAX_TEMPLATE_LENGTH = 8192;
const MAX_PLACEHOLDERS = 64;
const MAX_DECIMALS = 6;

const VAR_REF_RE = /^\$[A-Za-z_][A-Za-z0-9_]*$/;
const VAR_CAPTURE_RE = /^\$([A-Za-z_][A-Za-z0-9_]*)$/;
const SCHEMA_VAR_REF_RE = /^\$(context|user)\.([A-Za-z_][A-Za-z0-9_]*)$/;
const TARGET_PATH_RE = /^(?:\$\.|(?:\.\.\/)+)?[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*$/;
const STRICT_NUMBER_RE = /^[+-]?(?:\d+\.?\d*|\.\d+)$/;
const INTEGER_RE = /^-?\d+$/;
const ISO_CURRENCY_RE = /^[A-Z]{3}$/;
const ISO_DATE_PREFIX_RE = /^(\d{4})-(\d{2})-(\d{2})(?:$|[T\s])/;
const ESCAPED_QUOTE_RE = /\\([\\"'])/g;
const COLLAPSED_INDEX_RE = /\.\d+(?=\.)/g;
const WILDCARD_INDEX_RE = /(?<=\.)\d+(?=\.|$)/g;
const THOUSANDS_RE = /\B(?=(\d{3})+(?!\d))/g;
const DATE_TOKEN_RE = /YYYY|MMM|MM|DD/g;
const NON_SPACE_WORD_RE = /\S+/gu;

interface CurrencySpec {
    prefix: string;
    decimals: number;
}

const DEFAULT_CURRENCY: CurrencySpec = { prefix: '$', decimals: 2 };

const CURRENCY_MAP = new Map<string, CurrencySpec>([
    ['USD', DEFAULT_CURRENCY],
    ['GBP', { prefix: '£', decimals: 2 }],
    ['EUR', { prefix: '€', decimals: 2 }],
    ['JPY', { prefix: '¥', decimals: 0 }],
    ['KRW', { prefix: '₩', decimals: 0 }],
    ['CAD', { prefix: 'CA$', decimals: 2 }],
    ['AUD', { prefix: 'A$', decimals: 2 }],
    ['CHF', { prefix: 'CHF ', decimals: 2 }],
    ['INR', { prefix: '₹', decimals: 2 }],
]);

const SHORT_MONTHS = [
    'Jan',
    'Feb',
    'Mar',
    'Apr',
    'May',
    'Jun',
    'Jul',
    'Aug',
    'Sep',
    'Oct',
    'Nov',
    'Dec',
] as const;

export interface InterpolateOptions {
    rowScope?: RepeaterRowScope | null;
    variables?: Record<string, unknown>;
    schemaVariables?: SchemaVariables | null;
    redactedPaths?: ReadonlySet<string>;
}

/**
 * Single-pass plain-text answer-piping interpolator (`{{ path | filter }}`).
 *
 * Parity-locked with PHP `Eidos\Forms\Support\AnswerPiper`.
 * Never executes arbitrary code, never re-parses substituted values, and never
 * emits HTML escaping (callers must bind output via Vue text nodes `{{ }}` or
 * text attributes, never `v-html`).
 */
export function interpolate(
    template: string | null | undefined,
    state: Record<string, unknown>,
    options?: InterpolateOptions,
): string {
    if (template === null || template === undefined) {
        return '';
    }

    if (template === '' || !template.includes('{{')) {
        return template;
    }

    // Fast path avoids code-point array allocation when UTF-16 length is already within limit.
    if (template.length > MAX_TEMPLATE_LENGTH && Array.from(template).length > MAX_TEMPLATE_LENGTH) {
        return template;
    }

    const rowScope = options?.rowScope ?? null;
    const variables = options?.variables ?? {};
    const schemaVariables = options?.schemaVariables ?? null;
    const redactedPaths = options?.redactedPaths;

    let output = '';
    let offset = 0;
    let replacements = 0;

    while (offset < template.length) {
        const openPos = template.indexOf('{{', offset);
        if (openPos === -1) {
            break;
        }

        // Escape sequence `\{{` emits literal `{{` without consuming placeholder budget.
        if (openPos > offset && template[openPos - 1] === '\\') {
            output += `${template.slice(offset, openPos - 1)}{{`;
            offset = openPos + 2;
            continue;
        }

        if (replacements >= MAX_PLACEHOLDERS) {
            output += template.slice(offset);
            offset = template.length;
            break;
        }

        const closePos = findClosingBraces(template, openPos + 2);
        if (closePos === null) {
            output += template.slice(offset);
            offset = template.length;
            break;
        }

        output += template.slice(offset, openPos);
        const rawToken = template.slice(openPos, closePos + 2);
        const inner = template.slice(openPos + 2, closePos).trim();

        const evaluated = evaluateExpression(
            inner,
            state,
            rowScope,
            variables,
            schemaVariables,
            redactedPaths,
        );
        if (evaluated === null) {
            output += rawToken;
        } else {
            output += evaluated;
            replacements += 1;
        }

        offset = closePos + 2;
    }

    if (offset < template.length) {
        output += template.slice(offset);
    }

    return output;
}

/**
 * Returns `null` when the expression inside `{{ ... }}` is invalid and should remain literal.
 */
function evaluateExpression(
    inner: string,
    state: Record<string, unknown>,
    rowScope: RepeaterRowScope | null,
    variables: Record<string, unknown>,
    schemaVariables: SchemaVariables | null,
    redactedPaths: ReadonlySet<string> | undefined,
): string | null {
    if (inner === '') {
        return null;
    }

    const segments = splitPipeline(inner);
    const firstSegment = segments[0];
    if (firstSegment === undefined) {
        return null;
    }

    const target = firstSegment.trim();
    if (!isValidTarget(target)) {
        return null;
    }

    let value = resolveTarget(
        target,
        state,
        rowScope,
        variables,
        schemaVariables,
        redactedPaths,
    );

    for (let i = 1; i < segments.length; i += 1) {
        const segment = segments[i];
        if (segment === undefined) {
            continue;
        }
        const rawFilter = segment.trim();
        if (rawFilter === '') {
            continue;
        }
        const filter = parseFilter(rawFilter);
        value = applyFilter(value, filter.name, filter.arg);
    }

    return coerceToText(value);
}

/**
 * Locate closing `}}` while skipping delimiters inside quoted filter arguments.
 */
function findClosingBraces(template: string, start: number): number | null {
    let inQuote: '"' | "'" | null = null;

    for (let i = start; i < template.length; i += 1) {
        const char = template[i];

        if (inQuote !== null) {
            if (char === '\\' && i + 1 < template.length) {
                i += 1;
                continue;
            }
            if (char === inQuote) {
                inQuote = null;
            }
            continue;
        }

        if (char === '"' || char === "'") {
            inQuote = char;
            continue;
        }

        if (char === '}' && i + 1 < template.length && template[i + 1] === '}') {
            return i;
        }
    }

    return null;
}

/**
 * Split a placeholder body on top-level `|` characters outside quotes.
 */
function splitPipeline(inner: string): string[] {
    const parts: string[] = [];
    let current = '';
    let inQuote: '"' | "'" | null = null;

    for (let i = 0; i < inner.length; i += 1) {
        const char = inner[i];
        if (char === undefined) {
            continue;
        }

        if (inQuote !== null) {
            current += char;
            if (char === '\\' && i + 1 < inner.length) {
                i += 1;
                const nextChar = inner[i];
                if (nextChar !== undefined) {
                    current += nextChar;
                }
                continue;
            }
            if (char === inQuote) {
                inQuote = null;
            }
            continue;
        }

        if (char === '"' || char === "'") {
            inQuote = char;
            current += char;
            continue;
        }

        if (char === '|') {
            parts.push(current);
            current = '';
            continue;
        }

        current += char;
    }

    parts.push(current);
    return parts;
}

function parseFilter(rawFilter: string): { name: string; arg: string | null } {
    const colonPos = rawFilter.indexOf(':');
    if (colonPos === -1) {
        return {
            name: rawFilter.trim().toLowerCase(),
            arg: null,
        };
    }

    const name = rawFilter.slice(0, colonPos).trim().toLowerCase();
    const rawArg = rawFilter.slice(colonPos + 1).trim();

    return {
        name,
        arg: parseFilterArg(rawArg),
    };
}

function parseFilterArg(rawArg: string): string {
    const first = rawArg[0];
    if (rawArg.length >= 2 && (first === '"' || first === "'")) {
        const last = rawArg[rawArg.length - 1];
        if (last === first && hasMatchingClosingQuote(rawArg, first)) {
            const body = rawArg.slice(1, -1);
            return body.replace(ESCAPED_QUOTE_RE, '$1');
        }
    }

    return rawArg;
}

function hasMatchingClosingQuote(rawArg: string, quote: '"' | "'"): boolean {
    for (let i = 1; i < rawArg.length - 1; i += 1) {
        const char = rawArg[i];
        if (char === '\\') {
            i += 1;
            continue;
        }
        if (char === quote) {
            return false;
        }
    }

    return true;
}

function isValidTarget(target: string): boolean {
    if (target === '') {
        return false;
    }

    if (VAR_REF_RE.test(target) || SCHEMA_VAR_REF_RE.test(target)) {
        return true;
    }

    return TARGET_PATH_RE.test(target);
}

function getFrameDepth(rowScope: RepeaterRowScope | null): number {
    let depth = 0;
    let cursor = rowScope;
    while (cursor !== null) {
        depth += 1;
        cursor = cursor.parent;
    }
    return depth;
}

function countParentSteps(target: string): { upCount: number; remainder: string } {
    let remainder = target;
    let upCount = 0;
    while (remainder.startsWith('../')) {
        upCount += 1;
        remainder = remainder.slice(3);
    }
    return { upCount, remainder };
}

function matchesRedactedPath(path: string, redactedPaths: ReadonlySet<string>): boolean {
    if (redactedPaths.has(path)) {
        return true;
    }

    const collapsed = path.replace(COLLAPSED_INDEX_RE, '');
    if (redactedPaths.has(collapsed)) {
        return true;
    }

    const wildcard = path.replace(WILDCARD_INDEX_RE, '*');
    return redactedPaths.has(wildcard);
}

function resolveRootPath(target: string, frameDepth: number): string | null {
    if (target.startsWith('$.')) {
        return frameDepth === 0 ? target.slice(2) : null;
    }

    if (target.startsWith('../')) {
        const { upCount, remainder } = countParentSteps(target);
        return upCount === frameDepth && remainder !== '' ? remainder : null;
    }

    return target;
}

function isRedacted(
    target: string,
    rowScope: RepeaterRowScope | null,
    redactedPaths: ReadonlySet<string> | undefined,
): boolean {
    if (!redactedPaths || redactedPaths.size === 0) {
        return false;
    }

    if (redactedPaths.has(target)) {
        return true;
    }

    // Computed and schema variables use distinct `$` namespaces and only match exact entries.
    if (VAR_REF_RE.test(target) || SCHEMA_VAR_REF_RE.test(target)) {
        return false;
    }

    const frameDepth = getFrameDepth(rowScope);
    const rootPath = resolveRootPath(target, frameDepth);
    if (rootPath !== null && matchesRedactedPath(rootPath, redactedPaths)) {
        return true;
    }

    // Also resolve repeater-relative paths against the concrete row path so `items.secret` /
    // `items.*.secret` / `items.0.secret` redact `{{ $.secret }}` and nested `{{ ../secret }}`.
    if (rowScope !== null) {
        if (target.startsWith('$.')) {
            return matchesRedactedPath(resolveFieldPath(target, rowScope), redactedPaths);
        }
        if (target.startsWith('../')) {
            const { upCount, remainder } = countParentSteps(target);
            if (upCount < frameDepth && remainder !== '') {
                return matchesRedactedPath(resolveFieldPath(target, rowScope), redactedPaths);
            }
        }
    }

    return false;
}

function hasForbiddenSegment(target: string): boolean {
    let path = target;
    if (path.startsWith('$.')) {
        path = path.slice(2);
    } else if (path.startsWith('../')) {
        path = countParentSteps(path).remainder;
    }

    return path.split('.').some((segment) => !isSafeKey(segment));
}

function resolveTarget(
    target: string,
    state: Record<string, unknown>,
    rowScope: RepeaterRowScope | null,
    variables: Record<string, unknown>,
    schemaVariables: SchemaVariables | null,
    redactedPaths: ReadonlySet<string> | undefined,
): unknown {
    if (isRedacted(target, rowScope, redactedPaths)) {
        return null;
    }

    const schemaVarMatch = SCHEMA_VAR_REF_RE.exec(target);
    if (schemaVarMatch) {
        const namespace = schemaVarMatch[1] as 'context' | 'user' | undefined;
        const key = schemaVarMatch[2];
        if (!namespace || !key || !isSafeKey(key)) {
            return null;
        }
        const bucket = schemaVariables?.[namespace];
        if (bucket && !Array.isArray(bucket) && hasOwn(bucket, key)) {
            return bucket[key] ?? null;
        }
        if (!Array.isArray(variables)) {
            if (hasOwn(variables, namespace)) {
                const nested = variables[namespace];
                if (isObjectRecord(nested) && hasOwn(nested, key)) {
                    return nested[key] ?? null;
                }
            }
            const dottedKey = `${namespace}.${key}`;
            if (hasOwn(variables, dottedKey)) {
                return variables[dottedKey] ?? null;
            }
            if (hasOwn(variables, target)) {
                return variables[target] ?? null;
            }
        }
        return null;
    }

    const varMatch = VAR_CAPTURE_RE.exec(target);
    if (varMatch) {
        const varName = varMatch[1];
        if (
            varName === undefined ||
            !isSafeKey(varName) ||
            Array.isArray(variables) ||
            !hasOwn(variables, varName)
        ) {
            return null;
        }
        return variables[varName] ?? null;
    }

    if (hasForbiddenSegment(target)) {
        return null;
    }

    return getByPath(state, target, rowScope);
}

function applyFilter(value: unknown, name: string, arg: string | null): unknown {
    switch (name) {
        case 'fallback':
        case 'default':
            return isEmptyValue(value) ? (arg ?? '') : value;
        case 'upper':
            return isEmptyValue(value) ? value : coerceToText(value).toUpperCase();
        case 'lower':
            return isEmptyValue(value) ? value : coerceToText(value).toLowerCase();
        case 'title':
            return isEmptyValue(value) ? value : toTitleCase(coerceToText(value));
        case 'trim':
            if (typeof value === 'string') {
                return value.trim();
            }
            return isEmptyValue(value) ? value : coerceToText(value).trim();
        case 'number':
            return formatNumber(value, arg);
        case 'currency':
            return formatCurrency(value, arg);
        case 'date':
            return formatDate(value, arg);
        case 'join':
            return Array.isArray(value)
                ? flattenArrayItems(value).join(arg ?? ', ')
                : value;
        case 'count':
            return formatCount(value);
        default:
            return value;
    }
}

function toTitleCase(text: string): string {
    return text.replace(NON_SPACE_WORD_RE, (word) => {
        // Iterate Unicode code points so astral-plane characters are never split into surrogates.
        const chars = Array.from(word);
        const first = chars[0];
        if (first === undefined) {
            return word;
        }
        return first.toUpperCase() + chars.slice(1).join('').toLowerCase();
    });
}

function formatNumber(value: unknown, arg: string | null): unknown {
    const num = toNumber(value);
    if (num === null) {
        return value;
    }

    let decimals = 0;
    if (arg !== null && arg !== '' && INTEGER_RE.test(arg)) {
        decimals = Math.max(0, Math.min(MAX_DECIMALS, Number.parseInt(arg, 10)));
    }

    const rounded = roundHalfAwayFromZero(num, decimals);
    return formatFixedWithCommas(rounded, decimals);
}

function formatCurrency(value: unknown, arg: string | null): unknown {
    const num = toNumber(value);
    if (num === null) {
        return value;
    }

    const code = arg === null || arg === '' ? 'USD' : arg.toUpperCase();
    const mapped = CURRENCY_MAP.get(code);
    const spec: CurrencySpec =
        mapped ??
        (ISO_CURRENCY_RE.test(code) ? { prefix: `${code} `, decimals: 2 } : DEFAULT_CURRENCY);

    const rounded = roundHalfAwayFromZero(num, spec.decimals);
    const isNegative = rounded < 0;
    const formattedAbs = formatFixedWithCommas(Math.abs(rounded), spec.decimals);

    return `${isNegative ? '-' : ''}${spec.prefix}${formattedAbs}`;
}

function formatFixedWithCommas(value: number, decimals: number): string {
    const normalized = value === 0 ? 0 : value;
    const isNegative = normalized < 0;
    const fixed = Math.abs(normalized).toFixed(decimals);
    const dotIndex = fixed.indexOf('.');
    const intPart = dotIndex === -1 ? fixed : fixed.slice(0, dotIndex);
    const fracPart = dotIndex === -1 ? '' : fixed.slice(dotIndex);
    const withCommas = intPart.replace(THOUSANDS_RE, ',');

    return `${isNegative ? '-' : ''}${withCommas}${fracPart}`;
}

function formatDate(value: unknown, arg: string | null): unknown {
    if (typeof value !== 'string') {
        return value;
    }

    const match = ISO_DATE_PREFIX_RE.exec(value);
    if (!match) {
        return value;
    }

    const yearStr = match[1];
    const monthStr = match[2];
    const dayStr = match[3];
    if (yearStr === undefined || monthStr === undefined || dayStr === undefined) {
        return value;
    }

    const year = Number.parseInt(yearStr, 10);
    const month = Number.parseInt(monthStr, 10);
    const day = Number.parseInt(dayStr, 10);

    if (!isValidGregorianDate(year, month, day)) {
        return value;
    }

    const format = arg === null || arg === '' ? 'YYYY-MM-DD' : arg;
    const monthName = SHORT_MONTHS[month - 1] ?? '';

    return format.replace(DATE_TOKEN_RE, (token) => {
        switch (token) {
            case 'YYYY':
                return yearStr;
            case 'MMM':
                return monthName;
            case 'MM':
                return monthStr;
            case 'DD':
                return dayStr;
            default:
                return token;
        }
    });
}

function isValidGregorianDate(year: number, month: number, day: number): boolean {
    if (year < 1 || year > 32767 || month < 1 || month > 12 || day < 1 || day > 31) {
        return false;
    }

    const date = new Date(Date.UTC(year, month - 1, day));
    // Guard against JS Date.UTC mapping years 0..99 into 1900..1999.
    date.setUTCFullYear(year, month - 1, day);

    return (
        date.getUTCFullYear() === year &&
        date.getUTCMonth() === month - 1 &&
        date.getUTCDate() === day
    );
}

function formatCount(value: unknown): string {
    if (Array.isArray(value)) {
        return String(value.length);
    }

    return isEmptyValue(value) ? '0' : '1';
}

function toNumber(value: unknown): number | null {
    if (typeof value === 'number') {
        return Number.isFinite(value) ? (value === 0 ? 0 : value) : null;
    }

    if (typeof value === 'string') {
        const trimmed = value.trim();
        if (trimmed === '' || !STRICT_NUMBER_RE.test(trimmed)) {
            return null;
        }

        const parsed = Number(trimmed);
        return Number.isFinite(parsed) ? (parsed === 0 ? 0 : parsed) : null;
    }

    return null;
}

function roundHalfAwayFromZero(value: number, decimals: number): number {
    if (value === 0 || !Number.isFinite(value)) {
        return 0;
    }

    const sign = value < 0 ? -1 : 1;
    const abs = Math.abs(value);

    if (decimals === 0) {
        const rounded = sign * Math.round(abs);
        return rounded === 0 ? 0 : rounded;
    }

    const absStr = String(abs);
    const factor = 10 ** decimals;
    let scaled: number;

    if (absStr.includes('e') || absStr.includes('E')) {
        scaled = Math.round(abs * factor);
    } else {
        const shifted = Number(`${absStr}e+${decimals}`);
        scaled = Number.isFinite(shifted) ? Math.round(shifted) : Math.round(abs * factor);
    }

    const scaledStr = String(scaled);
    const unshifted =
        scaledStr.includes('e') || scaledStr.includes('E')
            ? scaled / factor
            : Number(`${scaledStr}e-${decimals}`);

    if (!Number.isFinite(unshifted) || unshifted === 0) {
        return 0;
    }

    const result = sign * unshifted;
    return result === 0 ? 0 : result;
}

function hasOwn(record: Record<string, unknown>, key: string): boolean {
    return Object.prototype.hasOwnProperty.call(record, key);
}

function isScalar(value: unknown): value is string | number | boolean {
    return typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean';
}

function isObjectRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function coerceToText(value: unknown): string {
    if (value === null || value === undefined) {
        return '';
    }

    if (typeof value === 'boolean') {
        return value ? 'true' : 'false';
    }

    if (typeof value === 'number') {
        if (!Number.isFinite(value)) {
            return '';
        }
        return value === 0 ? '0' : String(value);
    }

    if (typeof value === 'string') {
        return value;
    }

    if (Array.isArray(value)) {
        return flattenArrayItems(value).join(', ');
    }

    if (isObjectRecord(value)) {
        if (
            hasOwn(value, 'start') &&
            hasOwn(value, 'end') &&
            typeof value.start === 'string' &&
            typeof value.end === 'string'
        ) {
            if (value.start === '' && value.end === '') {
                return '';
            }
            return `${value.start} – ${value.end}`;
        }

        if (
            hasOwn(value, 'name') &&
            hasOwn(value, 'token') &&
            typeof value.name === 'string' &&
            typeof value.token === 'string'
        ) {
            return value.name;
        }

        if (hasOwn(value, 'label') && isScalar(value.label)) {
            return coerceToText(value.label);
        }
    }

    return '';
}

function flattenArrayItems(items: unknown[]): string[] {
    const result: string[] = [];

    for (const item of items) {
        if (Array.isArray(item)) {
            result.push(...flattenArrayItems(item));
            continue;
        }

        if (isObjectRecord(item)) {
            let coerced: string;
            if (hasOwn(item, 'label') && isScalar(item.label)) {
                coerced = coerceToText(item.label);
            } else if (hasOwn(item, 'name') && isScalar(item.name)) {
                coerced = coerceToText(item.name);
            } else {
                coerced = coerceToText(item);
            }

            if (coerced !== '') {
                result.push(coerced);
            }
            continue;
        }

        if (item === null || item === undefined) {
            continue;
        }

        const coerced = coerceToText(item);
        if (coerced !== '') {
            result.push(coerced);
        }
    }

    return result;
}

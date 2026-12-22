import type { DisplayFormat, EngineValue } from '../types/engine';
import { formatDateValue } from './dates';
import { getLocaleData } from './localeData';
import { normalizeZero, toNumber } from './values';

interface ScientificDigits {
    negative: boolean;
    /** Significant digits with no decimal point and no leading zeros. Empty represents 0. */
    digits: string;
    /** Exponent such that value = sign * Number(digits) * 10^exp. */
    exp: number;
}

/**
 * E10 §0.7 canonical number -> string.
 * Identical to ECMAScript Number.prototype.toString(), with -0 normalized to "0".
 */
export function canonicalNumberToString(value: number): string {
    if (!Number.isFinite(value)) {
        return '';
    }
    if (value === 0) {
        return '0';
    }
    return String(value);
}

/**
 * Converts any EngineValue to its canonical string form used by concat, len,
 * lookup keys, and ci comparisons of scalars.
 */
export function valueToCanonicalString(value: EngineValue | unknown): string {
    if (value === null || value === undefined) {
        return '';
    }
    if (typeof value === 'string') {
        return value;
    }
    if (typeof value === 'number') {
        return canonicalNumberToString(value);
    }
    if (typeof value === 'boolean') {
        return value ? 'true' : 'false';
    }
    if (Array.isArray(value)) {
        return value.map((item) => valueToCanonicalString(item)).join(', ');
    }
    return '';
}

function parseCanonicalToDigits(value: number): ScientificDigits {
    const raw = canonicalNumberToString(value);
    if (raw === '' || raw === '0') {
        return { negative: false, digits: '', exp: 0 };
    }

    const negative = raw.startsWith('-');
    const unsigned = negative ? raw.slice(1) : raw;

    const eIndex = unsigned.search(/[eE]/);
    const mantissa = eIndex >= 0 ? unsigned.slice(0, eIndex) : unsigned;
    const sciExp = eIndex >= 0 ? Number(unsigned.slice(eIndex + 1)) : 0;

    const dotIndex = mantissa.indexOf('.');
    const rawDigits =
        dotIndex >= 0 ? mantissa.slice(0, dotIndex) + mantissa.slice(dotIndex + 1) : mantissa;
    const fracLen = dotIndex >= 0 ? mantissa.length - dotIndex - 1 : 0;

    // Strip leading zeros and adjust nothing (mantissa decimal shift handles exp).
    let firstNonZero = 0;
    while (firstNonZero < rawDigits.length && rawDigits.charAt(firstNonZero) === '0') {
        firstNonZero += 1;
    }
    const trimmed = rawDigits.slice(firstNonZero);
    if (trimmed === '') {
        return { negative: false, digits: '', exp: 0 };
    }

    return {
        negative,
        digits: trimmed,
        exp: sciExp - fracLen,
    };
}

function incrementDecimalDigits(digits: string): string {
    const chars = digits.split('');
    for (let i = chars.length - 1; i >= 0; i -= 1) {
        const current = Number(chars[i]);
        if (current < 9) {
            chars[i] = String(current + 1);
            return chars.join('');
        }
        chars[i] = '0';
    }
    return `1${chars.join('')}`;
}

function roundToDecimalParts(
    value: number,
    precision: number,
): { negative: boolean; intPart: string; fracPart: string; isZero: boolean } | null {
    if (!Number.isFinite(value) || !Number.isFinite(precision)) {
        return null;
    }

    const p = Math.max(-15, Math.min(15, Math.trunc(precision)));
    const parsed = parseCanonicalToDigits(value);
    if (parsed.digits === '') {
        return {
            negative: false,
            intPart: '0',
            fracPart: p > 0 ? '0'.repeat(p) : '',
            isZero: true,
        };
    }

    const targetExp = -p;
    const drop = targetExp - parsed.exp;

    let roundedDigits: string;
    let roundedExp: number;

    if (drop <= 0) {
        roundedDigits = parsed.digits;
        roundedExp = parsed.exp;
    } else if (drop > parsed.digits.length) {
        return {
            negative: false,
            intPart: '0',
            fracPart: p > 0 ? '0'.repeat(p) : '',
            isZero: true,
        };
    } else {
        const keepLen = parsed.digits.length - drop;
        const kept = keepLen === 0 ? '0' : parsed.digits.slice(0, keepLen);
        const roundDigit = Number(parsed.digits.charAt(keepLen));
        roundedDigits = roundDigit >= 5 ? incrementDecimalDigits(kept) : kept;
        roundedExp = targetExp;
    }

    // Strip leading zeros on roundedDigits
    let firstNonZero = 0;
    while (firstNonZero < roundedDigits.length && roundedDigits.charAt(firstNonZero) === '0') {
        firstNonZero += 1;
    }
    const cleanDigits = roundedDigits.slice(firstNonZero);
    if (cleanDigits === '') {
        return {
            negative: false,
            intPart: '0',
            fracPart: p > 0 ? '0'.repeat(p) : '',
            isZero: true,
        };
    }

    let intPart: string;
    let fracPart: string;

    if (roundedExp >= 0) {
        intPart = cleanDigits + '0'.repeat(roundedExp);
        fracPart = p > 0 ? '0'.repeat(p) : '';
    } else {
        const fracCount = -roundedExp;
        if (cleanDigits.length <= fracCount) {
            intPart = '0';
            fracPart = '0'.repeat(fracCount - cleanDigits.length) + cleanDigits;
        } else {
            const splitAt = cleanDigits.length - fracCount;
            intPart = cleanDigits.slice(0, splitAt);
            fracPart = cleanDigits.slice(splitAt);
        }
        if (p > 0) {
            fracPart = fracPart.padEnd(p, '0').slice(0, p);
        } else {
            fracPart = '';
        }
    }

    return {
        negative: parsed.negative,
        intPart,
        fracPart,
        isZero: false,
    };
}

/**
 * E10 §5.3 decimal-string half-away-from-zero rounding.
 * `round(1.005, 2)` -> `1.01`, `round(-2.5)` -> `-3`.
 */
export function roundHalfAway(value: number, precision = 0): number | null {
    const parts = roundToDecimalParts(value, precision);
    if (parts === null) {
        return null;
    }
    if (parts.isZero) {
        return 0;
    }

    const decimalStr =
        (parts.negative ? '-' : '') +
        parts.intPart +
        (parts.fracPart !== '' ? `.${parts.fracPart}` : '');
    const parsed = Number(decimalStr);
    if (!Number.isFinite(parsed)) {
        return null;
    }
    return normalizeZero(parsed);
}

function groupIntegerDigits(intPart: string, groupSep: string, grouping: readonly number[]): string {
    if (groupSep === '' || grouping.length === 0 || intPart.length === 0) {
        return intPart;
    }

    const groups: string[] = [];
    let remaining = intPart;
    let groupIdx = 0;

    while (remaining.length > 0) {
        const size = grouping[Math.min(groupIdx, grouping.length - 1)] ?? 3;
        if (size <= 0 || remaining.length <= size) {
            groups.push(remaining);
            break;
        }
        groups.push(remaining.slice(remaining.length - size));
        remaining = remaining.slice(0, remaining.length - size);
        groupIdx += 1;
    }

    return groups.reverse().join(groupSep);
}

/**
 * E10 §5.3 format_number using shared locale-data.json ONLY (never Intl.NumberFormat).
 * Minus sign is always ASCII `-`. Rounded zero has no minus sign.
 */
export function formatNumber(
    value: number,
    decimals = 0,
    locale?: string | null,
): string | null {
    if (!Number.isFinite(value) || !Number.isFinite(decimals)) {
        return null;
    }

    const p = Math.max(-15, Math.min(15, Math.trunc(decimals)));
    const parts = roundToDecimalParts(value, p);
    if (parts === null) {
        return null;
    }

    const entry = getLocaleData(locale);
    const groupedInt = groupIntegerDigits(parts.intPart, entry.group, entry.grouping);
    const body =
        parts.fracPart !== '' ? `${groupedInt}${entry.decimal}${parts.fracPart}` : groupedInt;

    if (!parts.isZero && parts.negative) {
        return `-${body}`;
    }
    return body;
}

/**
 * Formats an evaluated EngineValue according to DisplayFormat (for Calculated fields).
 */
export function formatDisplayValue(
    value: EngineValue,
    format: DisplayFormat,
    locale: string,
    timezone: string,
    emptyDisplay = '',
): string {
    if (value === null) {
        return emptyDisplay;
    }

    switch (format.kind) {
        case 'number': {
            const num = toNumber(value);
            if (num === null) {
                return emptyDisplay;
            }
            const formatted = formatNumber(num, format.decimals, format.locale ?? locale);
            if (formatted === null) {
                return emptyDisplay;
            }
            return `${format.prefix ?? ''}${formatted}${format.suffix ?? ''}`;
        }
        case 'percent': {
            const num = toNumber(value);
            if (num === null) {
                return emptyDisplay;
            }
            const formatted = formatNumber(num * 100, format.decimals, format.locale ?? locale);
            return formatted === null ? emptyDisplay : `${formatted}%`;
        }
        case 'date': {
            const formatted = formatDateValue(value, format.pattern, timezone, format.locale ?? locale);
            return formatted === null ? emptyDisplay : formatted;
        }
        case 'text':
            return valueToCanonicalString(value);
    }
}

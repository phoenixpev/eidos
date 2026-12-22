import unitsRegistryJson from '../../units/units.json';
import type {
    UnitDefinition,
    UnitDimension,
    UnitRegistryFile,
} from '../types/fields-additional';
import { roundHalfAway } from './numbers';

export const ABSOLUTE_ZERO_EPSILON = 1e-9;

const DOT_DECIMAL_RE = /^-?\d+(?:\.\d+)?$/;
const REGISTRY = unitsRegistryJson as UnitRegistryFile;

const UNIT_BY_KEY = new Map<string, UnitDefinition>();
const UNITS_BY_DIMENSION = new Map<string, UnitDefinition[]>();

for (const unit of REGISTRY.units) {
    UNIT_BY_KEY.set(unit.key, unit);
    const list = UNITS_BY_DIMENSION.get(unit.dimension);
    if (list) {
        list.push(unit);
    } else {
        UNITS_BY_DIMENSION.set(unit.dimension, [unit]);
    }
}

export interface UnitConversionOptions {
    precision?: number;
    checkAbsoluteZero?: boolean;
}

export interface UnitConversionResult {
    ok: true;
    value: number;
    baseValue: number;
}

export interface UnitConversionError {
    ok: false;
    reason: 'invalid_value' | 'unknown_unit' | 'dimension_mismatch' | 'below_absolute_zero';
}

export type UnitConversionOutcome = UnitConversionResult | UnitConversionError;

function normalizeSignedZero(value: number): number {
    return value === 0 ? 0 : value;
}

export function getUnitRegistryVersion(): number {
    return REGISTRY.version;
}

export function getRegistryDimensions(): readonly string[] {
    return Object.keys(REGISTRY.dimensions);
}

export function getBaseUnitKey(dimension: UnitDimension | string): string | null {
    return REGISTRY.dimensions[dimension]?.base ?? null;
}

export function getUnitDefinition(
    key: string,
    overrides?: readonly UnitDefinition[],
): UnitDefinition | null {
    if (overrides) {
        const matched = overrides.find((item) => item.key === key);
        if (matched) {
            return matched;
        }
    }
    return UNIT_BY_KEY.get(key) ?? null;
}

export function getUnitsForDimension(dimension: UnitDimension | string): readonly UnitDefinition[] {
    return UNITS_BY_DIMENSION.get(dimension) ?? [];
}

export function toBaseUnitValue(value: number, from: UnitDefinition): number {
    return normalizeSignedZero(value * from.factor + from.offset);
}

export function fromBaseUnitValue(baseValue: number, to: UnitDefinition): number {
    return normalizeSignedZero((baseValue - to.offset) / to.factor);
}

export function isBelowAbsoluteZero(value: number, unit: UnitDefinition): boolean {
    if (unit.dimension !== 'temperature') {
        return false;
    }
    if (!Number.isFinite(value)) {
        return false;
    }
    const baseK = toBaseUnitValue(value, unit);
    return baseK < -ABSOLUTE_ZERO_EPSILON;
}

/**
 * Converts a numeric value directly from `from` unit to `to` unit via the
 * dimension's base unit (`base = value * factor + offset`).
 * Always pass the original anchor value/unit to avoid cumulative drift.
 */
export function convertUnitValue(
    value: number,
    from: UnitDefinition,
    to: UnitDefinition,
    options: UnitConversionOptions = {},
): UnitConversionOutcome {
    if (!Number.isFinite(value)) {
        return { ok: false, reason: 'invalid_value' };
    }
    if (from.dimension !== to.dimension) {
        return { ok: false, reason: 'dimension_mismatch' };
    }

    const checkAbsZero = options.checkAbsoluteZero ?? true;
    const baseValue = toBaseUnitValue(value, from);

    if (checkAbsZero && from.dimension === 'temperature' && baseValue < -ABSOLUTE_ZERO_EPSILON) {
        return { ok: false, reason: 'below_absolute_zero' };
    }

    const raw = from.key === to.key ? value : fromBaseUnitValue(baseValue, to);
    if (!Number.isFinite(raw)) {
        return { ok: false, reason: 'invalid_value' };
    }

    let finalValue = normalizeSignedZero(raw);
    if (options.precision !== undefined && Number.isInteger(options.precision)) {
        const rounded = roundHalfAway(finalValue, options.precision);
        if (rounded === null || !Number.isFinite(rounded)) {
            return { ok: false, reason: 'invalid_value' };
        }
        finalValue = normalizeSignedZero(rounded);
    }

    return {
        ok: true,
        value: finalValue,
        baseValue,
    };
}

/**
 * Converts by unit key using the shared registry (plus optional schema overrides).
 */
export function convertUnitByKey(
    value: number,
    fromKey: string,
    toKey: string,
    options: UnitConversionOptions & { overrides?: readonly UnitDefinition[] } = {},
): UnitConversionOutcome {
    const from = getUnitDefinition(fromKey, options.overrides);
    const to = getUnitDefinition(toKey, options.overrides);
    if (!from || !to) {
        return { ok: false, reason: 'unknown_unit' };
    }
    return convertUnitValue(value, from, to, options);
}

/**
 * Converts a wire value to the canonical storage unit rounded half-away-from-zero
 * to `storagePrecision` decimals (matching PHP `UnitConverter`).
 */
export function toCanonicalUnitValue(
    value: number | string | null | undefined,
    from: UnitDefinition,
    storageUnit: UnitDefinition,
    storagePrecision: number,
): UnitConversionOutcome | { ok: true; value: null } {
    if (value === null || value === undefined || value === '') {
        return { ok: true, value: null };
    }
    const numeric = typeof value === 'number' ? value : parseDotDecimal(value);
    if (numeric === null || !Number.isFinite(numeric)) {
        return { ok: false, reason: 'invalid_value' };
    }
    return convertUnitValue(numeric, from, storageUnit, {
        precision: storagePrecision,
        checkAbsoluteZero: true,
    });
}

export function parseDotDecimal(raw: string): number | null {
    const trimmed = raw.trim();
    if (!DOT_DECIMAL_RE.test(trimmed)) {
        return null;
    }
    const parsed = Number(trimmed);
    return Number.isFinite(parsed) ? normalizeSignedZero(parsed) : null;
}

/**
 * Formats a finite JS number as a plain dot-decimal string without scientific
 * notation (so wire values always satisfy the server `^-?\d+(\.\d+)?$` rule).
 */
export function toPlainDotDecimal(value: number): string {
    if (!Number.isFinite(value)) {
        return '';
    }
    const normalized = normalizeSignedZero(value);
    const raw = String(normalized);
    if (!raw.includes('e') && !raw.includes('E')) {
        return raw;
    }

    const negative = raw.startsWith('-');
    const unsigned = negative ? raw.slice(1) : raw;
    const [mantissa = '0', expStr = '0'] = unsigned.split(/[eE]/);
    const exp = Number(expStr);
    const dotIndex = mantissa.indexOf('.');
    const digits =
        dotIndex >= 0 ? mantissa.slice(0, dotIndex) + mantissa.slice(dotIndex + 1) : mantissa;
    const fracLen = dotIndex >= 0 ? mantissa.length - dotIndex - 1 : 0;
    const decimalPos = digits.length - fracLen + exp;

    let result: string;
    if (decimalPos <= 0) {
        result = `0.${'0'.repeat(-decimalPos)}${digits}`.replace(/\.?0+$/, '');
    } else if (decimalPos >= digits.length) {
        result = `${digits}${'0'.repeat(decimalPos - digits.length)}`;
    } else {
        result = `${digits.slice(0, decimalPos)}.${digits.slice(decimalPos)}`.replace(/\.?0+$/, '');
    }

    if (result === '' || result === '0') {
        return '0';
    }
    return negative ? `-${result}` : result;
}

function escapeRegExp(literal: string): string {
    return literal.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

function detectLocaleSeparators(locale?: string): { group: string; decimal: string } {
    try {
        const parts = new Intl.NumberFormat(locale).formatToParts(12345.6);
        const group = parts.find((part) => part.type === 'group')?.value ?? ',';
        const decimal = parts.find((part) => part.type === 'decimal')?.value ?? '.';
        return { group, decimal };
    } catch {
        return { group: ',', decimal: '.' };
    }
}

/**
 * Parses locale-formatted numeric input (e.g. "1.234,56" in `de-DE` or "1,234.56" in `en-GB`)
 * into a strict canonical dot-decimal string suitable for wire submission.
 */
export function parseLocaleDecimal(raw: string, locale?: string): string | null {
    if (typeof raw !== 'string') {
        return null;
    }

    let cleaned = raw.trim().replace(/\u2212/g, '-');
    if (cleaned.length === 0) {
        return null;
    }

    const { group, decimal } = detectLocaleSeparators(locale);

    // Reject anything with letters or stray punctuation other than sign, digits, spaces, group, decimal.
    const negative = cleaned.startsWith('-');
    if (negative || cleaned.startsWith('+')) {
        cleaned = cleaned.slice(1).trim();
    }

    if (cleaned.length === 0) {
        return null;
    }

    // Remove regular and narrow/non-breaking spaces used as grouping separators in many locales.
    cleaned = cleaned.replace(/[\s\u00a0\u202f]/g, '');

    const groupRegex = group ? new RegExp(escapeRegExp(group), 'g') : null;
    const strictGroupPattern =
        group && group !== decimal && !/^[\s\u00a0\u202f]$/.test(group)
            ? new RegExp(`^\\d{1,3}(?:${escapeRegExp(group)}\\d{3})+$`)
            : null;
    const isSpaceGroup = Boolean(group && /^[\s\u00a0\u202f]$/.test(group));

    if (decimal !== '.') {
        if (cleaned.includes(decimal)) {
            if (groupRegex && !isSpaceGroup && group !== decimal) {
                cleaned = cleaned.replace(groupRegex, '');
            }
            cleaned = cleaned.replace(new RegExp(escapeRegExp(decimal), 'g'), '.');
        } else if (strictGroupPattern && strictGroupPattern.test(cleaned)) {
            if (groupRegex) {
                cleaned = cleaned.replace(groupRegex, '');
            }
        }
    } else if (groupRegex && !isSpaceGroup && group !== decimal) {
        cleaned = cleaned.replace(groupRegex, '');
    }

    if (cleaned.startsWith('.')) {
        cleaned = `0${cleaned}`;
    }

    if (cleaned.endsWith('.')) {
        cleaned = cleaned.slice(0, -1);
    }

    const candidate = `${negative ? '-' : ''}${cleaned}`;
    if (!DOT_DECIMAL_RE.test(candidate)) {
        return null;
    }

    const parsed = Number(candidate);
    if (!Number.isFinite(parsed)) {
        return null;
    }

    return parsed === 0 && negative ? '0' : candidate;
}

/**
 * Formats a unit number rounded half-away-from-zero to `precision` decimal places.
 * Optionally trims trailing fractional zeros (e.g. `1.00` -> `1`, `30.48` -> `30.48`).
 */
export function formatUnitNumber(
    value: number,
    precision?: number,
    options: { trimTrailingZeros?: boolean } = {},
): string {
    if (!Number.isFinite(value)) {
        return '';
    }
    const normalized = normalizeSignedZero(value);
    const trimTrailing = options.trimTrailingZeros ?? true;

    if (precision !== undefined && Number.isInteger(precision) && precision >= 0) {
        const rounded = roundHalfAway(normalized, precision);
        if (rounded === null) {
            return '';
        }
        const fixed = normalizeSignedZero(rounded).toFixed(precision);
        if (!trimTrailing || precision === 0) {
            return fixed;
        }
        return fixed.replace(/\.?0+$/, '');
    }

    return String(normalized);
}

export function formatCanonicalUnitTitle(
    canonicalValue: number | null,
    storageUnit: UnitDefinition,
    storagePrecision: number,
): string | undefined {
    if (canonicalValue === null || !Number.isFinite(canonicalValue)) {
        return undefined;
    }
    return `${formatUnitNumber(canonicalValue, storagePrecision)} ${storageUnit.symbol}`;
}

import {
    computed,
    readonly,
    shallowRef,
    toValue,
    watch,
    type MaybeRefOrGetter,
} from 'vue';
import {
    convertUnitValue,
    formatCanonicalUnitTitle,
    formatUnitNumber,
    isBelowAbsoluteZero,
    parseDotDecimal,
    parseLocaleDecimal,
    toPlainDotDecimal,
} from '../engine/units';
import type { UnitDefinition, UnitNumberWire } from '../types/fields-additional';

export interface UseUnitNumberOptions {
    units: MaybeRefOrGetter<readonly UnitDefinition[]>;
    storageUnit: MaybeRefOrGetter<UnitDefinition>;
    displayUnit: MaybeRefOrGetter<string>;
    displayUnitFromValue?: MaybeRefOrGetter<string | null>;
    precision?: MaybeRefOrGetter<Record<string, number> | number>;
    storagePrecision?: MaybeRefOrGetter<number>;
    min?: MaybeRefOrGetter<number | null>;
    max?: MaybeRefOrGetter<number | null>;
    locale?: MaybeRefOrGetter<string | undefined>;
    modelValue: MaybeRefOrGetter<UnitNumberWire | number | string | null | undefined>;
    onUpdateModelValue?: (next: UnitNumberWire) => void;
}

function isWireObject(raw: unknown): raw is UnitNumberWire {
    return (
        typeof raw === 'object' &&
        raw !== null &&
        !Array.isArray(raw) &&
        'unit' in raw &&
        typeof (raw as { unit?: unknown }).unit === 'string'
    );
}

function parseRawNumeric(
    raw: number | string | null | undefined,
    locale?: string,
): number | null {
    if (raw === null || raw === undefined || raw === '') {
        return null;
    }
    if (typeof raw === 'number') {
        return Number.isFinite(raw) ? (raw === 0 ? 0 : raw) : null;
    }
    const dot = parseDotDecimal(raw);
    if (dot !== null) {
        return dot;
    }
    const localeParsed = parseLocaleDecimal(raw, locale);
    return localeParsed !== null ? parseDotDecimal(localeParsed) : null;
}

export function useUnitNumber(options: UseUnitNumberOptions) {
    const unitList = computed(() => toValue(options.units));
    const storageUnitDef = computed(() => toValue(options.storageUnit));
    const storagePrecision = computed(() => toValue(options.storagePrecision) ?? 2);
    const resolvedLocale = computed(() => toValue(options.locale));

    function findUnit(key: string): UnitDefinition | null {
        const list = unitList.value;
        const found = list.find((item) => item.key === key);
        if (found) {
            return found;
        }
        return storageUnitDef.value.key === key ? storageUnitDef.value : null;
    }

    function resolvePrecisionFor(unitKey: string): number {
        const raw = toValue(options.precision);
        if (typeof raw === 'number' && Number.isInteger(raw) && raw >= 0) {
            return raw;
        }
        if (raw && typeof raw === 'object') {
            const perUnit = raw[unitKey];
            if (typeof perUnit === 'number' && Number.isInteger(perUnit) && perUnit >= 0) {
                return perUnit;
            }
            const fallback = raw['*'];
            if (typeof fallback === 'number' && Number.isInteger(fallback) && fallback >= 0) {
                return fallback;
            }
        }
        return 2;
    }

    function resolveInitialUnit(): string {
        const override = options.displayUnitFromValue
            ? toValue(options.displayUnitFromValue)
            : null;
        if (override && findUnit(override)) {
            return override;
        }
        const rawModel = toValue(options.modelValue);
        if (isWireObject(rawModel) && findUnit(rawModel.unit)) {
            return rawModel.unit;
        }
        const configured = toValue(options.displayUnit);
        if (findUnit(configured)) {
            return configured;
        }
        return unitList.value[0]?.key ?? storageUnitDef.value.key;
    }

    // Internal high-precision anchor guarantees zero cumulative drift when
    // toggling units repeatedly (e.g. in -> cm -> m -> in).
    const activeUnit = shallowRef<string>(resolveInitialUnit());
    const anchorValue = shallowRef<number | null>(null);
    const anchorUnit = shallowRef<string>(activeUnit.value);
    const displayText = shallowRef<string>('');
    const announcement = shallowRef<string>('');
    let lastEmittedWireSignature: string | null = null;
    let unitManuallyChosen = false;

    function wireSignature(wire: UnitNumberWire): string {
        return JSON.stringify([wire.value === null ? null : String(wire.value), wire.unit]);
    }

    function formatValueForLocale(value: number, unitKey: string): string {
        const decimals = resolvePrecisionFor(unitKey);
        return formatUnitNumber(value, decimals, { trimTrailingZeros: true });
    }

    function syncFromModel(rawModel: UnitNumberWire | number | string | null | undefined): void {
        if (isWireObject(rawModel)) {
            const sig = wireSignature(rawModel);
            // Ignore controlled round-trip of the wire value we just emitted so
            // unit-switch anchors remain exact at full precision.
            if (sig === lastEmittedWireSignature) {
                return;
            }
            const nextUnit = findUnit(rawModel.unit) ? rawModel.unit : resolveInitialUnit();
            const parsed = parseRawNumeric(rawModel.value, resolvedLocale.value);
            activeUnit.value = nextUnit;
            anchorUnit.value = nextUnit;
            anchorValue.value = parsed;
            displayText.value = parsed === null ? '' : formatValueForLocale(parsed, nextUnit);
            return;
        }

        const targetUnit = unitManuallyChosen ? activeUnit.value : resolveInitialUnit();
        const storage = storageUnitDef.value;
        const parsedCanonical = parseRawNumeric(rawModel, resolvedLocale.value);
        activeUnit.value = targetUnit;

        if (parsedCanonical === null) {
            anchorValue.value = null;
            anchorUnit.value = targetUnit;
            displayText.value = '';
            return;
        }

        // Scalar hydrated values are canonical storage-unit values.
        anchorValue.value = parsedCanonical;
        anchorUnit.value = storage.key;
        const targetUnitDef = findUnit(targetUnit) ?? storage;
        const converted = convertUnitValue(parsedCanonical, storage, targetUnitDef, {
            checkAbsoluteZero: false,
        });
        displayText.value = converted.ok
            ? formatValueForLocale(converted.value, targetUnitDef.key)
            : '';
    }

    syncFromModel(toValue(options.modelValue));

    function emitWire(wire: UnitNumberWire): void {
        lastEmittedWireSignature = wireSignature(wire);
        options.onUpdateModelValue?.(wire);
    }

    const currentUnitDef = computed<UnitDefinition>(
        () => findUnit(activeUnit.value) ?? storageUnitDef.value,
    );

    const anchorUnitDef = computed<UnitDefinition>(
        () => findUnit(anchorUnit.value) ?? currentUnitDef.value,
    );

    const displayNumericValue = computed<number | null>(() => {
        if (anchorValue.value === null) {
            return null;
        }
        if (anchorUnitDef.value.key === currentUnitDef.value.key) {
            return anchorValue.value;
        }
        const converted = convertUnitValue(
            anchorValue.value,
            anchorUnitDef.value,
            currentUnitDef.value,
            { checkAbsoluteZero: false },
        );
        return converted.ok ? converted.value : null;
    });

    const canonicalPreview = computed<number | null>(() => {
        if (anchorValue.value === null) {
            return null;
        }
        const outcome = convertUnitValue(
            anchorValue.value,
            anchorUnitDef.value,
            storageUnitDef.value,
            {
                precision: storagePrecision.value,
                checkAbsoluteZero: true,
            },
        );
        return outcome.ok ? outcome.value : null;
    });

    const belowAbsoluteZero = computed<boolean>(() => {
        if (anchorValue.value === null) {
            return false;
        }
        return isBelowAbsoluteZero(anchorValue.value, anchorUnitDef.value);
    });

    const boundHint = computed<string | null>(() => {
        if (belowAbsoluteZero.value) {
            return 'Temperature cannot be below absolute zero.';
        }
        const canonical = canonicalPreview.value;
        if (canonical === null) {
            return null;
        }
        const min = options.min !== undefined ? toValue(options.min) : null;
        const max = options.max !== undefined ? toValue(options.max) : null;
        const unit = currentUnitDef.value;
        const storage = storageUnitDef.value;
        const decimals = resolvePrecisionFor(unit.key);

        if (min !== null && min !== undefined && canonical < min) {
            const convertedMin = convertUnitValue(min, storage, unit, {
                checkAbsoluteZero: false,
            });
            if (convertedMin.ok) {
                return `Must be at least ${formatUnitNumber(convertedMin.value, decimals)} ${unit.symbol}.`;
            }
        }
        if (max !== null && max !== undefined && canonical > max) {
            const convertedMax = convertUnitValue(max, storage, unit, {
                checkAbsoluteZero: false,
            });
            if (convertedMax.ok) {
                return `Must be at most ${formatUnitNumber(convertedMax.value, decimals)} ${unit.symbol}.`;
            }
        }
        return null;
    });

    const canonicalTitle = computed<string | undefined>(() =>
        formatCanonicalUnitTitle(
            canonicalPreview.value,
            storageUnitDef.value,
            storagePrecision.value,
        ),
    );

    function setRawInput(raw: string): void {
        displayText.value = raw;
        const trimmed = raw.trim();
        if (trimmed === '') {
            anchorValue.value = null;
            anchorUnit.value = activeUnit.value;
            announcement.value = '';
            emitWire({ value: null, unit: activeUnit.value });
            return;
        }

        const dotDecimal = parseLocaleDecimal(trimmed, resolvedLocale.value);
        if (dotDecimal === null) {
            return;
        }
        const parsed = parseDotDecimal(dotDecimal);
        if (parsed === null) {
            return;
        }

        anchorValue.value = parsed;
        anchorUnit.value = activeUnit.value;
        announcement.value = '';
        emitWire({ value: dotDecimal, unit: activeUnit.value });
    }

    function setUnit(nextUnitKey: string): void {
        const nextUnit = findUnit(nextUnitKey);
        if (!nextUnit || nextUnit.key === activeUnit.value) {
            return;
        }

        unitManuallyChosen = true;
        activeUnit.value = nextUnit.key;

        if (anchorValue.value === null) {
            anchorUnit.value = nextUnit.key;
            announcement.value = '';
            emitWire({ value: null, unit: nextUnit.key });
            return;
        }

        // Always convert directly from the unrounded anchor value/unit to prevent drift.
        const converted = convertUnitValue(
            anchorValue.value,
            anchorUnitDef.value,
            nextUnit,
            { checkAbsoluteZero: false },
        );

        if (!converted.ok) {
            return;
        }

        const formatted = formatValueForLocale(converted.value, nextUnit.key);
        displayText.value = formatted;
        announcement.value = `Converted to ${formatted} ${nextUnit.label}`;

        // Emit the full-precision plain dot-decimal value converted from the anchor so
        // server normalization matches without scientific notation or local anchor drift.
        const wireDot =
            anchorUnit.value === nextUnit.key
                ? toPlainDotDecimal(anchorValue.value)
                : toPlainDotDecimal(converted.value);
        emitWire({ value: wireDot, unit: nextUnit.key });
    }

    watch(
        () => toValue(options.modelValue),
        (next) => {
            syncFromModel(next);
        },
    );

    watch(
        () => (options.displayUnitFromValue ? toValue(options.displayUnitFromValue) : null),
        (nextUnit) => {
            if (!unitManuallyChosen && nextUnit && findUnit(nextUnit) && nextUnit !== activeUnit.value) {
                setUnit(nextUnit);
                // Reset manual flag so subsequent external system changes can still follow.
                unitManuallyChosen = false;
            }
        },
    );

    return {
        value: displayNumericValue,
        displayText: readonly(displayText),
        unit: readonly(activeUnit),
        unitDef: currentUnitDef,
        anchorValue: readonly(anchorValue),
        anchorUnit: readonly(anchorUnit),
        canonicalPreview,
        canonicalTitle,
        belowAbsoluteZero,
        boundHint,
        announcement: readonly(announcement),
        setRawInput,
        setUnit,
    };
}

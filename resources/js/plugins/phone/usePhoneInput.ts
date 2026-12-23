import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    watch,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { getByPath, isPlainObject } from '../../engine/path';
import type { PhoneDisplayFormat, PhoneWireValue } from '../../types/fields-additional';
import {
    buildLocalizedCountries,
    detectCountryFromPlusInput,
    extractPhoneExtension,
    formatPhoneBuiltIn,
    getCountryDisplayName,
    getCountryMetadata,
    isIsoAlpha2,
    loadLibPhoneNumber,
    normalizeIsoCode,
    parsePhoneBuiltIn,
    type LibPhoneNumberModule,
    type LocalizedCountryOption,
} from './phoneMetadata';

export interface UsePhoneInputOptions {
    fieldPath?: string;
    defaultCountry?: MaybeRefOrGetter<string | null | undefined>;
    defaultCountryFrom?: MaybeRefOrGetter<string | null | undefined>;
    countries?: MaybeRefOrGetter<readonly string[] | null | undefined>;
    excludeCountries?: MaybeRefOrGetter<readonly string[] | null | undefined>;
    preferredCountries?: MaybeRefOrGetter<readonly string[] | undefined>;
    displayFormat?: MaybeRefOrGetter<PhoneDisplayFormat | undefined>;
    locale?: MaybeRefOrGetter<string | undefined>;
    clientMetadata?: MaybeRefOrGetter<'min' | 'max' | undefined>;
    extensionPath?: MaybeRefOrGetter<string | null | undefined>;
    modelValue?: MaybeRefOrGetter<PhoneWireValue | string | null | undefined>;
    onUpdateModelValue?: (value: PhoneWireValue | null) => void;
    onExtensionExtracted?: (extension: string) => void;
}

export interface UsePhoneInputReturn {
    country: Readonly<Ref<string>>;
    input: Readonly<Ref<string>>;
    e164Preview: ComputedRef<string | null>;
    isPossible: ComputedRef<boolean>;
    softWarning: Readonly<Ref<string | null>>;
    announcement: Readonly<Ref<string>>;
    availableCountries: ComputedRef<LocalizedCountryOption[]>;
    preferredCountryOptions: ComputedRef<LocalizedCountryOption[]>;
    otherCountryOptions: ComputedRef<LocalizedCountryOption[]>;
    selectedCountryMeta: ComputedRef<LocalizedCountryOption | null>;
    displayExample: ComputedRef<string>;
    setCountry: (iso: string, options?: { announce?: boolean; userInitiated?: boolean }) => void;
    setInput: (raw: string) => void;
    onPaste: (event: ClipboardEvent | string) => void;
    onBlur: () => void;
    applyNormalizedWire: (wire: PhoneWireValue | string | null) => void;
    formatForDisplay: (value: PhoneWireValue | string | null) => string;
}

function parseIncomingWire(
    raw: PhoneWireValue | string | null | undefined,
): { input: string; country: string | null } {
    if (typeof raw === 'string') {
        return { input: raw, country: null };
    }
    if (isPlainObject(raw)) {
        const rawInput = typeof raw.input === 'string' ? raw.input : '';
        const rawCountry = typeof raw.country === 'string' ? raw.country : null;
        return { input: rawInput, country: rawCountry };
    }
    return { input: '', country: null };
}

export function usePhoneInput(
    fieldPathOrOptions: string | UsePhoneInputOptions,
    extraOptions?: Omit<UsePhoneInputOptions, 'fieldPath'>,
): UsePhoneInputReturn {
    const options: UsePhoneInputOptions =
        typeof fieldPathOrOptions === 'string'
            ? { fieldPath: fieldPathOrOptions, ...(extraOptions ?? {}) }
            : fieldPathOrOptions;

    const runtime = useOptionalFormRuntime();
    const libPhone = shallowRef<LibPhoneNumberModule | null>(null);
    let disposed = false;

    const resolvedLocale = computed<string | undefined>(() => {
        const explicit = toValue(options.locale);
        return typeof explicit === 'string' && explicit.length > 0 ? explicit : undefined;
    });

    const resolvedDisplayFormat = computed<PhoneDisplayFormat>(
        () => toValue(options.displayFormat) ?? 'international',
    );

    const availableCountries = computed<LocalizedCountryOption[]>(() =>
        buildLocalizedCountries({
            locale: resolvedLocale.value,
            countries: toValue(options.countries),
            excludeCountries: toValue(options.excludeCountries),
            preferredCountries: toValue(options.preferredCountries),
        }),
    );

    const preferredIsoSet = computed<Set<string>>(() => {
        const list = toValue(options.preferredCountries) ?? [];
        return new Set(list.map((c) => c.trim().toUpperCase()).filter((c) => c.length === 2));
    });

    const preferredCountryOptions = computed<LocalizedCountryOption[]>(() =>
        availableCountries.value.filter((item) => preferredIsoSet.value.has(item.iso)),
    );

    const otherCountryOptions = computed<LocalizedCountryOption[]>(() =>
        availableCountries.value.filter((item) => !preferredIsoSet.value.has(item.iso)),
    );

    function pickInitialCountry(): string {
        const fromDefault = normalizeIsoCode(toValue(options.defaultCountry));
        if (fromDefault && availableCountries.value.some((c) => c.iso === fromDefault)) {
            return fromDefault;
        }
        return availableCountries.value[0]?.iso ?? fromDefault ?? 'GB';
    }

    const country = shallowRef<string>(pickInitialCountry());
    const input = shallowRef<string>('');
    const softWarning = shallowRef<string | null>(null);
    const announcement = shallowRef<string>('');
    const userPickedCountry = shallowRef<boolean>(false);

    const selectedCountryMeta = computed<LocalizedCountryOption | null>(
        () =>
            availableCountries.value.find((entry) => entry.iso === country.value) ??
            (() => {
                const meta = getCountryMetadata(country.value);
                if (!meta) {
                    return null;
                }
                const name = getCountryDisplayName(meta.iso, resolvedLocale.value);
                return {
                    ...meta,
                    name,
                    flagEmoji: '',
                    searchText: `${name} ${meta.iso} +${meta.dialCode}`.toLowerCase(),
                };
            })(),
    );

    const displayExample = computed<string>(() => {
        const meta = selectedCountryMeta.value;
        return meta ? meta.exampleNational : '';
    });

    const clientMetadata = computed<'min' | 'max'>(() => toValue(options.clientMetadata) ?? 'min');

    void loadLibPhoneNumber(clientMetadata.value).then((mod) => {
        if (!disposed && mod) {
            libPhone.value = mod;
        }
    });

    function emitWire(nextInput: string, nextCountry: string): void {
        const trimmed = nextInput.trim();
        const nextWire: PhoneWireValue | null =
            trimmed === '' ? null : { input: nextInput, country: nextCountry };
        if (options.onUpdateModelValue) {
            options.onUpdateModelValue(nextWire);
            return;
        }
        if (runtime && options.fieldPath) {
            runtime.setValue(options.fieldPath, nextWire);
        }
    }

    function readCurrentModelValue(): PhoneWireValue | string | null | undefined {
        if (options.modelValue !== undefined) {
            return toValue(options.modelValue);
        }
        if (runtime && options.fieldPath) {
            const raw = runtime.getValue(options.fieldPath);
            if (raw === null || typeof raw === 'string' || isPlainObject(raw)) {
                return raw as PhoneWireValue | string | null;
            }
        }
        return null;
    }

    function formatWithOptionalLib(raw: string, iso: string): string {
        const mod = libPhone.value;
        if (mod?.AsYouType) {
            try {
                const formatter = new mod.AsYouType(iso);
                return formatter.input(raw);
            } catch {
                // Fall back to built-in formatter
            }
        }
        return formatPhoneBuiltIn(raw, iso, resolvedDisplayFormat.value);
    }

    function parseCurrent(raw: string, iso: string): { e164: string | null; isPossible: boolean; detectedCountry: string | null } {
        const mod = libPhone.value;
        if (mod?.parsePhoneNumberFromString) {
            try {
                const parsed = mod.parsePhoneNumberFromString(raw, iso);
                if (parsed) {
                    return {
                        e164: parsed.number,
                        isPossible: parsed.isPossible(),
                        detectedCountry: parsed.country ?? null,
                    };
                }
            } catch {
                // Fall back to built-in parser
            }
        }
        const builtIn = parsePhoneBuiltIn(raw, iso);
        return {
            e164: builtIn.e164,
            isPossible: builtIn.isPossible,
            detectedCountry: builtIn.country,
        };
    }

    const e164Preview = computed<string | null>(() => {
        if (input.value.trim() === '') {
            return null;
        }
        return parseCurrent(input.value, country.value).e164;
    });

    const isPossible = computed<boolean>(() => {
        if (input.value.trim() === '') {
            return false;
        }
        return parseCurrent(input.value, country.value).isPossible;
    });

    function announceCountryChange(iso: string): void {
        const meta = getCountryMetadata(iso);
        if (!meta) {
            return;
        }
        const name = getCountryDisplayName(meta.iso, resolvedLocale.value);
        announcement.value = `Country changed to ${name}, +${meta.dialCode}`;
    }

    function setCountry(
        iso: string,
        opts: { announce?: boolean; userInitiated?: boolean } = {},
    ): void {
        const normalized = normalizeIsoCode(iso);
        if (!normalized) {
            return;
        }
        const changed = country.value !== normalized;
        country.value = normalized;
        if (opts.userInitiated !== false) {
            userPickedCountry.value = true;
        }
        if (changed && opts.announce) {
            announceCountryChange(normalized);
        }
        if (input.value.trim() !== '') {
            emitWire(input.value, normalized);
        }
    }

    function maybeSwitchCountryFromPlus(raw: string): string {
        const trimmed = raw.trimStart();
        if (!trimmed.startsWith('+') && !trimmed.startsWith('00')) {
            return country.value;
        }
        const preferred = toValue(options.preferredCountries) ?? [];
        const mod = libPhone.value;
        let detectedIso: string | null = null;
        if (mod?.AsYouType) {
            try {
                const ayt = new mod.AsYouType(country.value);
                ayt.input(trimmed);
                const c = ayt.getCountry();
                if (typeof c === 'string' && c.length === 2) {
                    detectedIso = c.toUpperCase();
                }
            } catch {
                // Fall back to built-in detector
            }
        }
        if (!detectedIso) {
            const matched = detectCountryFromPlusInput(trimmed, country.value, preferred);
            detectedIso = matched?.iso ?? null;
        }
        if (detectedIso && detectedIso !== country.value) {
            const allowed = availableCountries.value.some((c) => c.iso === detectedIso);
            if (allowed) {
                country.value = detectedIso;
                announceCountryChange(detectedIso);
            }
        }
        return country.value;
    }

    function setInput(raw: string): void {
        let working = raw;
        const extPath = toValue(options.extensionPath);
        if (extPath) {
            const extracted = extractPhoneExtension(raw);
            if (extracted.extension !== null) {
                working = extracted.number;
                if (options.onExtensionExtracted) {
                    options.onExtensionExtracted(extracted.extension);
                } else if (runtime) {
                    runtime.setValue(extPath, extracted.extension);
                }
            }
        }
        const nextCountry = maybeSwitchCountryFromPlus(working);
        input.value = working;
        if (softWarning.value !== null && (working.trim() === '' || parseCurrent(working, nextCountry).isPossible)) {
            softWarning.value = null;
        }
        emitWire(working, nextCountry);
    }

    function onPaste(event: ClipboardEvent | string): void {
        const pastedText =
            typeof event === 'string'
                ? event
                : (event.clipboardData?.getData('text/plain') ??
                  event.clipboardData?.getData('text') ??
                  '');
        if (pastedText === '') {
            return;
        }
        let working = pastedText.trim();
        const extPath = toValue(options.extensionPath);
        if (extPath) {
            const extracted = extractPhoneExtension(working);
            if (extracted.extension !== null) {
                working = extracted.number;
                if (options.onExtensionExtracted) {
                    options.onExtensionExtracted(extracted.extension);
                } else if (runtime) {
                    runtime.setValue(extPath, extracted.extension);
                }
            }
        }
        if (typeof event !== 'string') {
            event.preventDefault();
        }
        const nextCountry = maybeSwitchCountryFromPlus(working);
        const formatted = formatWithOptionalLib(working, nextCountry);
        input.value = formatted;
        softWarning.value = null;
        emitWire(formatted, nextCountry);
    }

    function onBlur(): void {
        if (input.value.trim() === '') {
            softWarning.value = null;
            return;
        }
        softWarning.value = isPossible.value ? null : 'This number looks incomplete.';
    }

    function applyNormalizedWire(wire: PhoneWireValue | string | null): void {
        const parsed = parseIncomingWire(wire);
        if (parsed.input.trim() === '') {
            input.value = '';
            softWarning.value = null;
            return;
        }
        const normalizedCountry = normalizeIsoCode(parsed.country) ?? country.value;
        const formatted = formatPhoneBuiltIn(
            parsed.input,
            normalizedCountry,
            resolvedDisplayFormat.value,
        );
        country.value = normalizedCountry;
        input.value = formatted;
        softWarning.value = null;
    }

    function formatForDisplay(value: PhoneWireValue | string | null): string {
        const parsed = parseIncomingWire(value);
        if (parsed.input.trim() === '') {
            return '';
        }
        const iso = normalizeIsoCode(parsed.country) ?? country.value;
        return formatPhoneBuiltIn(parsed.input, iso, resolvedDisplayFormat.value);
    }

    watch(
        readCurrentModelValue,
        (next) => {
            const parsed = parseIncomingWire(next);
            const normalizedCountry = normalizeIsoCode(parsed.country);
            if (
                normalizedCountry &&
                availableCountries.value.some((entry) => entry.iso === normalizedCountry)
            ) {
                country.value = normalizedCountry;
            }
            if (parsed.input !== input.value) {
                if (parsed.input.startsWith('+') && parsed.input.trim() !== '') {
                    const matched = detectCountryFromPlusInput(
                        parsed.input,
                        country.value,
                        toValue(options.preferredCountries) ?? [],
                    );
                    if (
                        matched &&
                        availableCountries.value.some((entry) => entry.iso === matched.iso)
                    ) {
                        country.value = matched.iso;
                    }
                    input.value = formatPhoneBuiltIn(
                        parsed.input,
                        country.value,
                        resolvedDisplayFormat.value,
                    );
                } else {
                    input.value = parsed.input;
                }
            }
        },
        { immediate: true },
    );

    watch(
        () => {
            const sourcePath = toValue(options.defaultCountryFrom);
            if (!sourcePath || !runtime) {
                return null;
            }
            return getByPath(runtime.values, sourcePath);
        },
        (sourceVal) => {
            if (userPickedCountry.value || !isIsoAlpha2(sourceVal)) {
                return;
            }
            const normalized = normalizeIsoCode(sourceVal);
            if (normalized && availableCountries.value.some((entry) => entry.iso === normalized)) {
                country.value = normalized;
            }
        },
        { immediate: true },
    );

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
        });
    }

    return {
        country: readonly(country),
        input: readonly(input),
        e164Preview,
        isPossible,
        softWarning: readonly(softWarning),
        announcement: readonly(announcement),
        availableCountries,
        preferredCountryOptions,
        otherCountryOptions,
        selectedCountryMeta,
        displayExample,
        setCountry,
        setInput,
        onPaste,
        onBlur,
        applyNormalizedWire,
        formatForDisplay,
    };
}

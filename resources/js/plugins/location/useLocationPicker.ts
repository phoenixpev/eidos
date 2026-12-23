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
import { FormHttpError, formFetch, isAbortError } from '../../engine/http';
import { isPlainObject } from '../../engine/path';
import type {
    GeocodeResponse,
    GeocodeResult,
    LocationValue,
    ReverseGeocodeResponse,
} from '../../types/fields-additional';

export type LocationPickerStatus = 'idle' | 'locating' | 'searching' | 'error' | 'ready';

export interface UseLocationPickerOptions {
    fieldPath?: string;
    precision?: MaybeRefOrGetter<number | undefined>;
    bounds?: MaybeRefOrGetter<[[number, number], [number, number]] | null | undefined>;
    reverseGeocode?: MaybeRefOrGetter<boolean | undefined>;
    geocodeEndpoint?: MaybeRefOrGetter<string | null | undefined>;
    reverseEndpoint?: MaybeRefOrGetter<string | null | undefined>;
    contextToken?: MaybeRefOrGetter<string | null | undefined>;
    defaultCenter?: MaybeRefOrGetter<[number, number] | undefined>;
    modelValue?: MaybeRefOrGetter<LocationValue | null | undefined>;
    fetchImpl?: typeof fetch;
    onUpdateModelValue?: (value: LocationValue | null) => void;
    onCenterRequested?: (coords: [number, number]) => void;
}

export interface UseLocationPickerReturn {
    value: Readonly<Ref<LocationValue | null>>;
    latInput: Readonly<Ref<string>>;
    lngInput: Readonly<Ref<string>>;
    status: Readonly<Ref<LocationPickerStatus>>;
    error: Readonly<Ref<string | null>>;
    approximateWarning: Readonly<Ref<string | null>>;
    outOfBoundsHint: Readonly<Ref<string | null>>;
    results: Readonly<Ref<readonly GeocodeResult[]>>;
    searching: Readonly<Ref<boolean>>;
    searchError: Readonly<Ref<string | null>>;
    announcement: Readonly<Ref<string>>;
    isSecureContext: ComputedRef<boolean>;
    setCoordinates: (
        lat: number,
        lng: number,
        extras?: { accuracy?: number; label?: string; triggerReverse?: boolean },
    ) => boolean;
    setCoordinatesFromDrag: (lat: number, lng: number) => void;
    applyCoordinateInputs: (latText: string, lngText: string) => boolean;
    setFromMapCenter: (center: [number, number]) => boolean;
    locateMe: () => Promise<boolean>;
    search: (query: string) => Promise<void>;
    selectResult: (result: GeocodeResult) => void;
    reverseLabel: (lat: number, lng: number) => Promise<string | null>;
    clear: () => void;
    cancel: () => void;
}

function roundToPrecision(num: number, precision: number): number {
    const p = Math.min(10, Math.max(0, Math.floor(precision)));
    const factor = 10 ** p;
    return Math.round(num * factor) / factor;
}

function isWithinBounds(
    lat: number,
    lng: number,
    bounds: [[number, number], [number, number]] | null | undefined,
): boolean {
    if (!bounds) {
        return true;
    }
    const [sw, ne] = bounds;
    const minLat = Math.min(sw[0], ne[0]);
    const maxLat = Math.max(sw[0], ne[0]);
    const minLng = Math.min(sw[1], ne[1]);
    const maxLng = Math.max(sw[1], ne[1]);
    return lat >= minLat && lat <= maxLat && lng >= minLng && lng <= maxLng;
}

function normalizeLocationValue(raw: unknown, precision: number): LocationValue | null {
    if (!isPlainObject(raw)) {
        return null;
    }
    const lat = Number(raw.lat);
    const lng = Number(raw.lng);
    if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
        return null;
    }
    const result: LocationValue = {
        lat: roundToPrecision(lat, precision),
        lng: roundToPrecision(lng, precision),
    };
    if (typeof raw.accuracy === 'number' && Number.isFinite(raw.accuracy)) {
        result.accuracy = raw.accuracy;
    }
    if (typeof raw.label === 'string' && raw.label.trim().length > 0) {
        result.label = raw.label.trim().slice(0, 300);
    }
    return result;
}

function formatLocationAnnouncement(loc: LocationValue, precision: number): string {
    const lat = loc.lat.toFixed(Math.min(precision, 4));
    const lng = loc.lng.toFixed(Math.min(precision, 4));
    return loc.label
        ? `Location set: ${lat}, ${lng}, ${loc.label}`
        : `Location set: ${lat}, ${lng}`;
}

export function useLocationPicker(
    fieldPathOrOptions: string | UseLocationPickerOptions,
    extraOptions?: Omit<UseLocationPickerOptions, 'fieldPath'>,
): UseLocationPickerReturn {
    const options: UseLocationPickerOptions =
        typeof fieldPathOrOptions === 'string'
            ? { fieldPath: fieldPathOrOptions, ...(extraOptions ?? {}) }
            : fieldPathOrOptions;

    const runtime = useOptionalFormRuntime();

    const value = shallowRef<LocationValue | null>(null);
    const latInput = shallowRef('');
    const lngInput = shallowRef('');
    const status = shallowRef<LocationPickerStatus>('idle');
    const error = shallowRef<string | null>(null);
    const approximateWarning = shallowRef<string | null>(null);
    const outOfBoundsHint = shallowRef<string | null>(null);
    const results = shallowRef<GeocodeResult[]>([]);
    const searching = shallowRef(false);
    const searchError = shallowRef<string | null>(null);
    const announcement = shallowRef('');

    let dragTimer: ReturnType<typeof setTimeout> | null = null;
    let searchAbort: AbortController | null = null;
    let reverseAbort: AbortController | null = null;
    let reverseSeq = 0;
    let searchSeq = 0;
    let disposed = false;

    const resolvedPrecision = computed<number>(() => {
        const raw = toValue(options.precision);
        return typeof raw === 'number' && Number.isFinite(raw) ? raw : 6;
    });

    const isSecureContext = computed<boolean>(() => {
        if (typeof window === 'undefined') {
            return false;
        }
        return window.isSecureContext === true;
    });

    function resolveContextToken(): string {
        const explicit = toValue(options.contextToken);
        if (typeof explicit === 'string' && explicit.length > 0) {
            return explicit;
        }
        return runtime?.contextToken.value ?? '';
    }

    function readExternalValue(): LocationValue | null {
        if (options.modelValue !== undefined) {
            return normalizeLocationValue(toValue(options.modelValue), resolvedPrecision.value);
        }
        if (runtime && options.fieldPath) {
            return normalizeLocationValue(
                runtime.getValue(options.fieldPath),
                resolvedPrecision.value,
            );
        }
        return null;
    }

    function emitValue(next: LocationValue | null): void {
        value.value = next;
        latInput.value = next ? String(next.lat) : '';
        lngInput.value = next ? String(next.lng) : '';
        if (options.onUpdateModelValue) {
            options.onUpdateModelValue(next);
            return;
        }
        if (runtime && options.fieldPath) {
            runtime.setValue(options.fieldPath, next);
        }
    }

    function cancel(): void {
        if (dragTimer !== null) {
            clearTimeout(dragTimer);
            dragTimer = null;
        }
        if (searchAbort) {
            searchAbort.abort();
            searchAbort = null;
        }
        if (reverseAbort) {
            reverseAbort.abort();
            reverseAbort = null;
        }
        searching.value = false;
    }

    async function reverseLabel(lat: number, lng: number): Promise<string | null> {
        const endpoint = toValue(options.reverseEndpoint);
        if (toValue(options.reverseGeocode) !== true || !endpoint) {
            return null;
        }

        if (reverseAbort) {
            reverseAbort.abort();
        }
        const controller = new AbortController();
        reverseAbort = controller;
        const seq = ++reverseSeq;

        try {
            const contextToken = resolveContextToken();
            const response = await formFetch<ReverseGeocodeResponse>(endpoint, {
                method: 'POST',
                contextToken,
                body: { contextToken, lat, lng },
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
            });
            if (disposed || seq !== reverseSeq) {
                return null;
            }
            const label = response?.result?.label;
            if (typeof label === 'string' && label.trim().length > 0) {
                const truncated = label.trim().slice(0, 300);
                if (
                    value.value &&
                    Math.abs(value.value.lat - lat) < 1e-6 &&
                    Math.abs(value.value.lng - lng) < 1e-6
                ) {
                    const updated: LocationValue = { ...value.value, label: truncated };
                    emitValue(updated);
                    announcement.value = formatLocationAnnouncement(
                        updated,
                        resolvedPrecision.value,
                    );
                }
                return truncated;
            }
            return null;
        } catch (err: unknown) {
            if (!isAbortError(err)) {
                return null;
            }
            return null;
        } finally {
            if (!disposed && seq === reverseSeq) {
                reverseAbort = null;
            }
        }
    }

    function setCoordinates(
        lat: number,
        lng: number,
        extras: { accuracy?: number; label?: string; triggerReverse?: boolean } = {},
    ): boolean {
        if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
            error.value = 'Enter valid latitude and longitude coordinates.';
            return false;
        }
        if (lat < -90 || lat > 90 || lng < -180 || lng > 180) {
            error.value = 'Latitude must be between -90 and 90 and longitude between -180 and 180.';
            outOfBoundsHint.value = error.value;
            return false;
        }
        const roundedLat = roundToPrecision(lat, resolvedPrecision.value);
        const roundedLng = roundToPrecision(lng, resolvedPrecision.value);

        const bounds = toValue(options.bounds);
        const inBounds = isWithinBounds(roundedLat, roundedLng, bounds);
        outOfBoundsHint.value = inBounds
            ? null
            : 'These coordinates are outside the allowed area.';
        error.value = null;

        const next: LocationValue = {
            lat: roundedLat,
            lng: roundedLng,
            ...(typeof extras.accuracy === 'number' && Number.isFinite(extras.accuracy)
                ? { accuracy: extras.accuracy }
                : {}),
            ...(typeof extras.label === 'string' && extras.label.trim().length > 0
                ? { label: extras.label.trim().slice(0, 300) }
                : {}),
        };

        if (typeof extras.accuracy === 'number' && extras.accuracy > 1000) {
            const km = (extras.accuracy / 1000).toFixed(1);
            approximateWarning.value = `Location is approximate (±${km} km). Adjust the pin if needed.`;
        } else {
            approximateWarning.value = null;
        }

        status.value = 'ready';
        emitValue(next);
        options.onCenterRequested?.([next.lat, next.lng]);
        announcement.value = formatLocationAnnouncement(next, resolvedPrecision.value);

        if (extras.triggerReverse !== false && !next.label && toValue(options.reverseGeocode)) {
            void reverseLabel(next.lat, next.lng);
        }
        return inBounds;
    }

    function setCoordinatesFromDrag(lat: number, lng: number): void {
        if (dragTimer !== null) {
            clearTimeout(dragTimer);
        }
        dragTimer = setTimeout(() => {
            dragTimer = null;
            if (!disposed) {
                setCoordinates(lat, lng, { triggerReverse: true });
            }
        }, 150);
    }

    function applyCoordinateInputs(latText: string, lngText: string): boolean {
        latInput.value = latText;
        lngInput.value = lngText;
        const parsedLat = Number(latText.trim());
        const parsedLng = Number(lngText.trim());
        if (latText.trim() === '' || lngText.trim() === '') {
            error.value = 'Enter both latitude and longitude.';
            return false;
        }
        return setCoordinates(parsedLat, parsedLng, { triggerReverse: true });
    }

    function setFromMapCenter(center: [number, number]): boolean {
        return setCoordinates(center[0], center[1], { triggerReverse: true });
    }

    function locateMe(): Promise<boolean> {
        if (
            typeof window === 'undefined' ||
            window.isSecureContext !== true ||
            typeof navigator === 'undefined' ||
            !navigator.geolocation
        ) {
            error.value = 'Location services are unavailable in this browser context.';
            status.value = 'error';
            return Promise.resolve(false);
        }

        status.value = 'locating';
        error.value = null;

        return new Promise<boolean>((resolve) => {
            navigator.geolocation.getCurrentPosition(
                (position) => {
                    if (disposed) {
                        resolve(false);
                        return;
                    }
                    setCoordinates(position.coords.latitude, position.coords.longitude, {
                        accuracy: position.coords.accuracy,
                        triggerReverse: true,
                    });
                    resolve(true);
                },
                (geoErr) => {
                    if (disposed) {
                        resolve(false);
                        return;
                    }
                    status.value = 'error';
                    if (geoErr.code === 1) {
                        error.value = 'Location permission was denied.';
                    } else if (geoErr.code === 2) {
                        error.value = 'Your current location is unavailable.';
                    } else if (geoErr.code === 3) {
                        error.value = 'Location request timed out. Try again or enter coordinates.';
                    } else {
                        error.value = 'Could not determine your location.';
                    }
                    announcement.value = error.value;
                    resolve(false);
                },
                { enableHighAccuracy: false, timeout: 10_000, maximumAge: 30_000 },
            );
        });
    }

    async function search(query: string): Promise<void> {
        const endpoint = toValue(options.geocodeEndpoint);
        const trimmed = query.trim();
        if (!endpoint) {
            searchError.value = 'Location search is not configured.';
            return;
        }
        if (trimmed.length < 3) {
            searchError.value = 'Enter at least 3 characters to search.';
            results.value = [];
            return;
        }

        if (searchAbort) {
            searchAbort.abort();
        }
        const controller = new AbortController();
        searchAbort = controller;
        const seq = ++searchSeq;

        searching.value = true;
        searchError.value = null;
        status.value = 'searching';

        try {
            const contextToken = resolveContextToken();
            const response = await formFetch<GeocodeResponse>(endpoint, {
                method: 'POST',
                contextToken,
                body: { contextToken, query: trimmed.slice(0, 200) },
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
            });
            if (disposed || seq !== searchSeq) {
                return;
            }
            const list = Array.isArray(response?.data) ? response.data.slice(0, 5) : [];
            results.value = list;
            status.value = 'ready';
            announcement.value =
                list.length === 0
                    ? 'No matching locations found.'
                    : list.length === 1
                      ? '1 matching location found.'
                      : `${list.length} matching locations found.`;
        } catch (err: unknown) {
            if (disposed || seq !== searchSeq || isAbortError(err)) {
                return;
            }
            results.value = [];
            status.value = 'error';
            searchError.value =
                err instanceof FormHttpError && err.code === 'geocoder_unavailable'
                    ? 'Location search is temporarily unavailable. Enter coordinates manually.'
                    : 'Could not search for that location. Enter coordinates manually.';
            announcement.value = searchError.value;
        } finally {
            if (!disposed && seq === searchSeq) {
                searching.value = false;
                searchAbort = null;
            }
        }
    }

    function selectResult(result: GeocodeResult): void {
        results.value = [];
        searchError.value = null;
        setCoordinates(result.lat, result.lng, {
            label: result.label,
            triggerReverse: false,
        });
    }

    function clear(): void {
        error.value = null;
        approximateWarning.value = null;
        outOfBoundsHint.value = null;
        emitValue(null);
        announcement.value = 'Location cleared.';
    }

    watch(
        readExternalValue,
        (next) => {
            if (
                next === null &&
                value.value === null
            ) {
                return;
            }
            if (
                next &&
                value.value &&
                next.lat === value.value.lat &&
                next.lng === value.value.lng &&
                next.label === value.value.label &&
                next.accuracy === value.value.accuracy
            ) {
                return;
            }
            value.value = next;
            latInput.value = next ? String(next.lat) : '';
            lngInput.value = next ? String(next.lng) : '';
        },
        { immediate: true },
    );

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            cancel();
        });
    }

    return {
        value: readonly(value),
        latInput: readonly(latInput),
        lngInput: readonly(lngInput),
        status: readonly(status),
        error: readonly(error),
        approximateWarning: readonly(approximateWarning),
        outOfBoundsHint: readonly(outOfBoundsHint),
        results: readonly(results),
        searching: readonly(searching),
        searchError: readonly(searchError),
        announcement: readonly(announcement),
        isSecureContext,
        setCoordinates,
        setCoordinatesFromDrag,
        applyCoordinateInputs,
        setFromMapCenter,
        locateMe,
        search,
        selectResult,
        reverseLabel,
        clear,
        cancel,
    };
}

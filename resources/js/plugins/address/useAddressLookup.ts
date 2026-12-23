import {
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { FormHttpError, formFetch, isAbortError } from '../../engine/http';
import { getByPath } from '../../engine/path';
import type {
    AddressRetrieveResponse,
    AddressSuggestResponse,
    AddressSuggestion,
} from '../../types/fields-additional';

export interface UseAddressLookupOptions {
    fieldPath?: string;
    suggestEndpoint?: MaybeRefOrGetter<string | null | undefined>;
    retrieveEndpoint?: MaybeRefOrGetter<string | null | undefined>;
    contextToken?: MaybeRefOrGetter<string | null | undefined>;
    biasCountryPath?: MaybeRefOrGetter<string | null | undefined>;
    mapsTo?: MaybeRefOrGetter<Record<string, string> | undefined>;
    overwriteDirty?: MaybeRefOrGetter<boolean | undefined>;
    minChars?: MaybeRefOrGetter<number | undefined>;
    debounceMs?: MaybeRefOrGetter<number | undefined>;
    getBotClearance?: () => Promise<string | null | undefined>;
    fetchImpl?: typeof fetch;
    onApplyValues?: (values: Record<string, unknown>, keptDirty: string[]) => void;
    onRetrieved?: (response: AddressRetrieveResponse, appliedPaths: string[]) => void;
}

export interface UseAddressLookupReturn {
    query: Readonly<Ref<string>>;
    suggestions: Readonly<Ref<readonly AddressSuggestion[]>>;
    expandedContainer: Readonly<Ref<string | null>>;
    loading: Readonly<Ref<boolean>>;
    error: Readonly<Ref<string | null>>;
    unavailable: Readonly<Ref<boolean>>;
    announcement: Readonly<Ref<string>>;
    keptDirtyFields: Readonly<Ref<readonly string[]>>;
    sessionToken: Readonly<Ref<string>>;
    setQuery: (nextQuery: string) => void;
    search: (overrideQuery?: string, containerId?: string) => Promise<void>;
    expand: (containerId: string) => Promise<void>;
    select: (id: string) => Promise<AddressRetrieveResponse | null>;
    onFocus: () => void;
    onBlurWithoutSelect: () => void;
    resetSession: () => void;
    cancel: () => void;
}

export function generateAddressSessionToken(): string {
    if (typeof crypto !== 'undefined') {
        if (typeof crypto.randomUUID === 'function') {
            return crypto.randomUUID();
        }
        if (typeof crypto.getRandomValues === 'function') {
            const bytes = new Uint8Array(16);
            crypto.getRandomValues(bytes);
            const byte6 = bytes[6] ?? 0;
            const byte8 = bytes[8] ?? 0;
            bytes[6] = (byte6 & 0x0f) | 0x40;
            bytes[8] = (byte8 & 0x3f) | 0x80;
            const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0'));
            return `${hex.slice(0, 4).join('')}-${hex.slice(4, 6).join('')}-${hex.slice(6, 8).join('')}-${hex.slice(8, 10).join('')}-${hex.slice(10, 16).join('')}`;
        }
    }
    throw new Error('Secure random generator unavailable for address sessionToken.');
}

export function useAddressLookup(
    fieldPathOrOptions: string | UseAddressLookupOptions,
    extraOptions?: Omit<UseAddressLookupOptions, 'fieldPath'>,
): UseAddressLookupReturn {
    const options: UseAddressLookupOptions =
        typeof fieldPathOrOptions === 'string'
            ? { fieldPath: fieldPathOrOptions, ...(extraOptions ?? {}) }
            : fieldPathOrOptions;

    const runtime = useOptionalFormRuntime();

    const query = shallowRef('');
    const suggestions = shallowRef<AddressSuggestion[]>([]);
    const expandedContainer = shallowRef<string | null>(null);
    const loading = shallowRef(false);
    const error = shallowRef<string | null>(null);
    const unavailable = shallowRef(false);
    const announcement = shallowRef('');
    const keptDirtyFields = shallowRef<string[]>([]);
    const sessionToken = shallowRef<string>(generateAddressSessionToken());

    let sessionEnded = false;
    let debounceTimer: ReturnType<typeof setTimeout> | null = null;
    let activeAbort: AbortController | null = null;
    let requestSeq = 0;
    let disposed = false;

    function clearDebounce(): void {
        if (debounceTimer !== null) {
            clearTimeout(debounceTimer);
            debounceTimer = null;
        }
    }

    function cancel(): void {
        clearDebounce();
        if (activeAbort) {
            activeAbort.abort();
            activeAbort = null;
        }
        loading.value = false;
    }

    function resetSession(): void {
        sessionToken.value = generateAddressSessionToken();
        sessionEnded = false;
    }

    function onFocus(): void {
        if (sessionEnded) {
            resetSession();
        }
    }

    function onBlurWithoutSelect(): void {
        sessionEnded = true;
    }

    function resolveContextToken(): string {
        const explicit = toValue(options.contextToken);
        if (typeof explicit === 'string' && explicit.length > 0) {
            return explicit;
        }
        return runtime?.contextToken.value ?? '';
    }

    function resolveBiasCountry(): string | null {
        const path = toValue(options.biasCountryPath);
        if (!path || !runtime) {
            return null;
        }
        const value = getByPath(runtime.values, path);
        return typeof value === 'string' && /^[A-Za-z]{2}$/.test(value.trim())
            ? value.trim().toUpperCase()
            : null;
    }

    async function resolveBotClearance(): Promise<string | undefined> {
        if (options.getBotClearance) {
            const token = await options.getBotClearance();
            return typeof token === 'string' && token.length > 0 ? token : undefined;
        }
        const bot = runtime?.botDetection;
        if (bot && bot.enabled.value && bot.endpointMode('address') === 'clearance') {
            const token = await bot.getClearance();
            return typeof token === 'string' && token.length > 0 ? token : undefined;
        }
        return undefined;
    }

    async function search(overrideQuery?: string, containerId?: string): Promise<void> {
        const endpoint = toValue(options.suggestEndpoint);
        const minChars = toValue(options.minChars) ?? 3;
        const text = (overrideQuery ?? query.value).trim();

        if (!endpoint) {
            suggestions.value = [];
            return;
        }
        if (!containerId && text.length < minChars) {
            suggestions.value = [];
            expandedContainer.value = null;
            error.value = null;
            return;
        }

        if (activeAbort) {
            activeAbort.abort();
        }
        const controller = new AbortController();
        activeAbort = controller;
        const seq = ++requestSeq;

        loading.value = true;
        error.value = null;
        unavailable.value = false;

        try {
            const botClearance = await resolveBotClearance();
            if (disposed || seq !== requestSeq) {
                return;
            }
            const biasCountry = resolveBiasCountry();
            const contextToken = resolveContextToken();
            const body: Record<string, unknown> = {
                contextToken,
                query: text.slice(0, 200),
                sessionToken: sessionToken.value,
                ...(containerId ? { container: containerId } : {}),
                ...(biasCountry ? { biasCountry } : {}),
            };
            const response = await formFetch<AddressSuggestResponse>(endpoint, {
                method: 'POST',
                contextToken,
                botClearance,
                body,
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
            });
            if (disposed || seq !== requestSeq) {
                return;
            }
            const list = Array.isArray(response?.data) ? response.data : [];
            suggestions.value = list;
            expandedContainer.value = containerId ?? null;
            announcement.value =
                list.length === 1 ? '1 address suggestion.' : `${list.length} address suggestions.`;
        } catch (err: unknown) {
            if (disposed || seq !== requestSeq || isAbortError(err)) {
                return;
            }
            suggestions.value = [];
            if (
                err instanceof FormHttpError &&
                (err.status === 503 || err.code === 'address_provider_unavailable')
            ) {
                unavailable.value = true;
                error.value = 'Address search is unavailable. Enter your address manually.';
                announcement.value = error.value;
            } else {
                error.value = 'Unable to load address suggestions. Enter your address manually.';
                announcement.value = error.value;
            }
        } finally {
            if (!disposed && seq === requestSeq) {
                loading.value = false;
                activeAbort = null;
            }
        }
    }

    function setQuery(nextQuery: string): void {
        if (sessionEnded) {
            resetSession();
        }
        query.value = nextQuery;
        expandedContainer.value = null;
        clearDebounce();

        const minChars = toValue(options.minChars) ?? 3;
        if (nextQuery.trim().length < minChars) {
            if (activeAbort) {
                activeAbort.abort();
                activeAbort = null;
            }
            loading.value = false;
            suggestions.value = [];
            error.value = null;
            return;
        }

        const delay = toValue(options.debounceMs) ?? 250;
        debounceTimer = setTimeout(() => {
            debounceTimer = null;
            void search(nextQuery);
        }, delay);
    }

    async function expand(containerId: string): Promise<void> {
        await search(query.value, containerId);
    }

    function extractTargetShortName(path: string): string {
        const mapsTo = toValue(options.mapsTo);
        if (mapsTo) {
            for (const [part, targetPath] of Object.entries(mapsTo)) {
                if (targetPath === path) {
                    return part.replace(/_/g, ' ');
                }
            }
        }
        const dotIdx = path.lastIndexOf('.');
        const seg = dotIdx >= 0 ? path.slice(dotIdx + 1) : path;
        return seg.replace(/_/g, ' ');
    }

    async function select(id: string): Promise<AddressRetrieveResponse | null> {
        const endpoint = toValue(options.retrieveEndpoint);
        if (!endpoint || !id) {
            return null;
        }

        clearDebounce();
        if (activeAbort) {
            activeAbort.abort();
        }
        const controller = new AbortController();
        activeAbort = controller;
        const seq = ++requestSeq;

        loading.value = true;
        error.value = null;
        unavailable.value = false;
        keptDirtyFields.value = [];

        try {
            const botClearance = await resolveBotClearance();
            if (disposed || seq !== requestSeq) {
                return null;
            }
            const contextToken = resolveContextToken();
            const response = await formFetch<AddressRetrieveResponse>(endpoint, {
                method: 'POST',
                contextToken,
                botClearance,
                body: {
                    contextToken,
                    id,
                    sessionToken: sessionToken.value,
                },
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
            });
            if (disposed || seq !== requestSeq) {
                return null;
            }

            const overwriteDirty = toValue(options.overwriteDirty) === true;
            const rawValues = response?.values ?? {};
            const toApply: Record<string, unknown> = {};
            const keptLabels: string[] = [];
            const appliedPaths: string[] = [];

            for (const [targetPath, targetVal] of Object.entries(rawValues)) {
                const isUserDirty =
                    runtime && typeof runtime.isTouchedByUser === 'function'
                        ? runtime.isTouchedByUser(targetPath)
                        : false;
                if (!overwriteDirty && isUserDirty) {
                    keptLabels.push(extractTargetShortName(targetPath));
                    continue;
                }
                toApply[targetPath] = targetVal;
                appliedPaths.push(targetPath);
                if (runtime && !options.onApplyValues) {
                    runtime.setValue(targetPath, targetVal, undefined, { source: 'lookup' });
                }
            }

            keptDirtyFields.value = keptLabels;
            options.onApplyValues?.(toApply, keptLabels);

            suggestions.value = [];
            expandedContainer.value = null;
            sessionEnded = true;
            resetSession();
            announcement.value = 'Address filled. Check the details below.';
            options.onRetrieved?.(response, appliedPaths);
            return response;
        } catch (err: unknown) {
            if (disposed || seq !== requestSeq || isAbortError(err)) {
                return null;
            }
            if (
                err instanceof FormHttpError &&
                (err.status === 503 || err.code === 'address_provider_unavailable')
            ) {
                unavailable.value = true;
                error.value = 'Address search is unavailable. Enter your address manually.';
            } else if (
                err instanceof FormHttpError &&
                (err.status === 404 || err.code === 'address_not_found')
            ) {
                error.value = 'Address not found. Enter your address manually.';
            } else {
                error.value = 'Could not retrieve address details. Enter your address manually.';
            }
            announcement.value = error.value;
            return null;
        } finally {
            if (!disposed && seq === requestSeq) {
                loading.value = false;
                activeAbort = null;
            }
        }
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            cancel();
        });
    }

    return {
        query: readonly(query),
        suggestions: readonly(suggestions),
        expandedContainer: readonly(expandedContainer),
        loading: readonly(loading),
        error: readonly(error),
        unavailable: readonly(unavailable),
        announcement: readonly(announcement),
        keptDirtyFields: readonly(keptDirtyFields),
        sessionToken: readonly(sessionToken),
        setQuery,
        search,
        expand,
        select,
        onFocus,
        onBlurWithoutSelect,
        resetSession,
        cancel,
    };
}

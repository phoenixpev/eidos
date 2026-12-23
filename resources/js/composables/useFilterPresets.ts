import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { formFetch, isAbortError } from '../engine/http';
import { cloneValue, isSafeKey } from '../engine/path';
import { buildQueryParamUrl, sanitizeSameOriginUrl } from '../engine/urlSafety';
import type {
    FilterPresetsConfig,
    FilterPresetsListResponse,
    FilterPresetSummary,
    FilterPresetVisibility,
    UxEmitEvent,
} from '../types/ux';

export interface UseFilterPresetsOptions {
    config: MaybeRefOrGetter<FilterPresetsConfig | null | undefined>;
    getContextToken: () => string;
    getLocale?: () => string | null | undefined;
    getCurrentValues: () => Record<string, unknown>;
    knownFieldPaths?: MaybeRefOrGetter<readonly string[] | undefined>;
    applyValues?: (values: Record<string, unknown>, presetRef: string) => void;
    fetchImpl?: typeof fetch;
    emitEvent?: UxEmitEvent;
}

export interface UseFilterPresetsReturn {
    enabled: ComputedRef<boolean>;
    allowShared: ComputedRef<boolean>;
    presets: Readonly<Ref<readonly FilterPresetSummary[]>>;
    systemPresets: ComputedRef<FilterPresetSummary[]>;
    ownPresets: ComputedRef<FilterPresetSummary[]>;
    sharedPresets: ComputedRef<FilterPresetSummary[]>;
    defaultRef: Readonly<Ref<string | null>>;
    activeRef: Readonly<Ref<string | null>>;
    activePreset: ComputedRef<FilterPresetSummary | null>;
    isModified: Readonly<Ref<boolean>>;
    loading: Readonly<Ref<boolean>>;
    saving: Readonly<Ref<boolean>>;
    error: Readonly<Ref<string | null>>;
    staleWarning: Readonly<Ref<string | null>>;
    announcement: Readonly<Ref<string>>;
    load: (options?: { applyDefaultIfNoFilters?: boolean }) => Promise<void>;
    apply: (presetRef: string) => boolean;
    saveCurrent: (
        name: string,
        visibility?: FilterPresetVisibility,
    ) => Promise<FilterPresetSummary | null>;
    rename: (presetRef: string, name: string) => Promise<boolean>;
    updateVisibility: (
        presetRef: string,
        visibility: FilterPresetVisibility,
    ) => Promise<boolean>;
    duplicate: (presetRef: string, name: string) => Promise<FilterPresetSummary | null>;
    remove: (presetRef: string) => Promise<boolean>;
    setDefault: (presetRef: string | null) => Promise<boolean>;
    markModified: () => void;
}

function hasExplicitFilterQueryParams(): boolean {
    if (typeof window === 'undefined') {
        return false;
    }
    const params = new URLSearchParams(window.location.search);
    for (const key of params.keys()) {
        if (key !== 'preset' && key !== 'page') {
            return true;
        }
    }
    return false;
}

function syncPresetUrlParam(presetRef: string | null): void {
    if (typeof window === 'undefined' || !window.history) {
        return;
    }
    const nextUrl = buildQueryParamUrl(window.location.href, 'preset', presetRef);
    if (nextUrl === null) {
        return;
    }
    window.history.replaceState(window.history.state, '', nextUrl);
}

export function useFilterPresets(options: UseFilterPresetsOptions): UseFilterPresetsReturn {
    const config = computed<FilterPresetsConfig | null>(() => toValue(options.config) ?? null);
    const enabled = computed<boolean>(() => config.value?.enabled === true);
    const allowShared = computed<boolean>(() => config.value?.allowShared === true);

    const presets = shallowRef<FilterPresetSummary[]>([]);
    const defaultRef = shallowRef<string | null>(null);
    const activeRef = shallowRef<string | null>(null);
    const isModified = shallowRef<boolean>(false);
    const loading = shallowRef<boolean>(false);
    const saving = shallowRef<boolean>(false);
    const error = shallowRef<string | null>(null);
    const staleWarning = shallowRef<string | null>(null);
    const announcement = shallowRef<string>('');

    let activeController: AbortController | null = null;

    const systemPresets = computed<FilterPresetSummary[]>(() =>
        presets.value.filter((item) => item.source === 'system'),
    );
    const ownPresets = computed<FilterPresetSummary[]>(() =>
        presets.value.filter((item) => item.source === 'own'),
    );
    const sharedPresets = computed<FilterPresetSummary[]>(() =>
        presets.value.filter((item) => item.source === 'shared'),
    );
    const activePreset = computed<FilterPresetSummary | null>(() =>
        activeRef.value
            ? (presets.value.find((item) => item.ref === activeRef.value) ?? null)
            : null,
    );

    function baseEndpoint(): string | null {
        return sanitizeSameOriginUrl(config.value?.endpoint);
    }

    function itemEndpoint(presetRef: string): string | null {
        const base = baseEndpoint();
        if (!base) {
            return null;
        }
        return sanitizeSameOriginUrl(`${base.replace(/\/+$/, '')}/${encodeURIComponent(presetRef)}`);
    }

    function abortInFlight(): void {
        if (activeController) {
            activeController.abort();
            activeController = null;
        }
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            abortInFlight();
        });
    }

    function sanitizePresetValues(rawValues: Record<string, unknown>): {
        values: Record<string, unknown>;
        droppedUnknown: boolean;
    } {
        const known = toValue(options.knownFieldPaths);
        const knownSet = known && known.length > 0 ? new Set(known) : null;
        const clean: Record<string, unknown> = {};
        let droppedUnknown = false;

        for (const [key, value] of Object.entries(rawValues)) {
            if (!isSafeKey(key)) {
                continue;
            }
            if (knownSet && !knownSet.has(key)) {
                droppedUnknown = true;
                continue;
            }
            clean[key] = cloneValue(value);
        }

        return { values: clean, droppedUnknown };
    }

    function apply(presetRef: string): boolean {
        const preset = presets.value.find((item) => item.ref === presetRef);
        if (!preset) {
            return false;
        }
        const { values, droppedUnknown } = sanitizePresetValues(preset.values);
        staleWarning.value =
            preset.stale || droppedUnknown ? 'Some filters no longer apply.' : null;
        activeRef.value = preset.ref;
        isModified.value = false;
        syncPresetUrlParam(preset.ref);
        options.applyValues?.(values, preset.ref);
        announcement.value = `Applied filter preset ${preset.name}.`;
        options.emitEvent?.('filter-preset-applied', { ref: preset.ref });
        return true;
    }

    async function load(loadOpts?: { applyDefaultIfNoFilters?: boolean }): Promise<void> {
        const endpoint = baseEndpoint();
        if (!enabled.value || !endpoint) {
            return;
        }

        abortInFlight();
        const controller = new AbortController();
        activeController = controller;
        loading.value = true;
        error.value = null;

        try {
            const response = await formFetch<FilterPresetsListResponse>(endpoint, {
                method: 'GET',
                contextToken: options.getContextToken(),
                locale: options.getLocale?.() ?? undefined,
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
            });
            if (controller.signal.aborted) {
                return;
            }
            presets.value = Array.isArray(response.data) ? response.data : [];
            defaultRef.value = response.defaultRef ?? null;

            if (
                loadOpts?.applyDefaultIfNoFilters !== false &&
                defaultRef.value &&
                !hasExplicitFilterQueryParams()
            ) {
                apply(defaultRef.value);
            }
        } catch (err) {
            if (!isAbortError(err)) {
                error.value = err instanceof Error ? err.message : 'Unable to load filter presets.';
            }
        } finally {
            if (activeController === controller) {
                activeController = null;
                loading.value = false;
            }
        }
    }

    async function saveCurrent(
        name: string,
        visibility: FilterPresetVisibility = 'private',
    ): Promise<FilterPresetSummary | null> {
        const endpoint = baseEndpoint();
        const trimmedName = name.trim();
        if (!endpoint || trimmedName.length === 0) {
            error.value = 'Preset name is required.';
            return null;
        }
        const safeVisibility: FilterPresetVisibility =
            visibility === 'shared' && allowShared.value ? 'shared' : 'private';

        saving.value = true;
        error.value = null;
        try {
            const response = await formFetch<{ preset: FilterPresetSummary }>(endpoint, {
                method: 'POST',
                contextToken: options.getContextToken(),
                locale: options.getLocale?.() ?? undefined,
                body: {
                    contextToken: options.getContextToken(),
                    name: trimmedName,
                    visibility: safeVisibility,
                    values: options.getCurrentValues(),
                },
                fetchImpl: options.fetchImpl,
            });
            const created = response.preset;
            presets.value = [...presets.value, created];
            activeRef.value = created.ref;
            isModified.value = false;
            syncPresetUrlParam(created.ref);
            announcement.value = `Saved filter preset ${created.name}.`;
            return created;
        } catch (err) {
            error.value = err instanceof Error ? err.message : 'Unable to save filter preset.';
            return null;
        } finally {
            saving.value = false;
        }
    }

    async function patchPreset(
        presetRef: string,
        patch: { name?: string; visibility?: FilterPresetVisibility; values?: Record<string, unknown> },
    ): Promise<boolean> {
        const endpoint = itemEndpoint(presetRef);
        if (!endpoint) {
            return false;
        }
        saving.value = true;
        error.value = null;
        try {
            const response = await formFetch<{ preset: FilterPresetSummary }>(endpoint, {
                method: 'PATCH',
                contextToken: options.getContextToken(),
                locale: options.getLocale?.() ?? undefined,
                body: {
                    contextToken: options.getContextToken(),
                    ...patch,
                },
                fetchImpl: options.fetchImpl,
            });
            const updated = response.preset;
            presets.value = presets.value.map((item) =>
                item.ref === presetRef ? updated : item,
            );
            return true;
        } catch (err) {
            error.value = err instanceof Error ? err.message : 'Unable to update filter preset.';
            return false;
        } finally {
            saving.value = false;
        }
    }

    function rename(presetRef: string, name: string): Promise<boolean> {
        const trimmed = name.trim();
        if (trimmed.length === 0) {
            error.value = 'Preset name is required.';
            return Promise.resolve(false);
        }
        return patchPreset(presetRef, { name: trimmed });
    }

    function updateVisibility(
        presetRef: string,
        visibility: FilterPresetVisibility,
    ): Promise<boolean> {
        if (visibility === 'shared' && !allowShared.value) {
            error.value = 'Shared presets are not enabled.';
            return Promise.resolve(false);
        }
        return patchPreset(presetRef, { visibility });
    }

    async function duplicate(
        presetRef: string,
        name: string,
    ): Promise<FilterPresetSummary | null> {
        const source = presets.value.find((item) => item.ref === presetRef);
        const endpoint = baseEndpoint();
        const trimmedName = name.trim();
        if (!source || !endpoint || trimmedName.length === 0) {
            return null;
        }
        saving.value = true;
        error.value = null;
        try {
            const response = await formFetch<{ preset: FilterPresetSummary }>(endpoint, {
                method: 'POST',
                contextToken: options.getContextToken(),
                locale: options.getLocale?.() ?? undefined,
                body: {
                    contextToken: options.getContextToken(),
                    name: trimmedName,
                    visibility: 'private',
                    values: cloneValue(source.values),
                },
                fetchImpl: options.fetchImpl,
            });
            const created = response.preset;
            presets.value = [...presets.value, created];
            return created;
        } catch (err) {
            error.value = err instanceof Error ? err.message : 'Unable to duplicate filter preset.';
            return null;
        } finally {
            saving.value = false;
        }
    }

    async function remove(presetRef: string): Promise<boolean> {
        const endpoint = itemEndpoint(presetRef);
        if (!endpoint) {
            return false;
        }
        saving.value = true;
        error.value = null;
        try {
            await formFetch<void>(endpoint, {
                method: 'DELETE',
                contextToken: options.getContextToken(),
                locale: options.getLocale?.() ?? undefined,
                fetchImpl: options.fetchImpl,
            });
            presets.value = presets.value.filter((item) => item.ref !== presetRef);
            if (activeRef.value === presetRef) {
                activeRef.value = null;
                isModified.value = false;
                syncPresetUrlParam(null);
            }
            if (defaultRef.value === presetRef) {
                defaultRef.value = null;
            }
            announcement.value = 'Deleted filter preset.';
            return true;
        } catch (err) {
            error.value = err instanceof Error ? err.message : 'Unable to delete filter preset.';
            return false;
        } finally {
            saving.value = false;
        }
    }

    async function setDefault(presetRef: string | null): Promise<boolean> {
        const base = baseEndpoint();
        if (!base) {
            return false;
        }
        const endpoint = sanitizeSameOriginUrl(`${base.replace(/\/+$/, '')}/default`);
        if (!endpoint) {
            return false;
        }
        saving.value = true;
        error.value = null;
        try {
            await formFetch<void>(endpoint, {
                method: 'PUT',
                contextToken: options.getContextToken(),
                locale: options.getLocale?.() ?? undefined,
                body: {
                    contextToken: options.getContextToken(),
                    presetRef,
                },
                fetchImpl: options.fetchImpl,
            });
            defaultRef.value = presetRef;
            announcement.value = presetRef
                ? 'Default filter preset updated.'
                : 'Default filter preset cleared.';
            return true;
        } catch (err) {
            error.value = err instanceof Error ? err.message : 'Unable to update default preset.';
            return false;
        } finally {
            saving.value = false;
        }
    }

    function markModified(): void {
        if (activeRef.value !== null) {
            isModified.value = true;
            syncPresetUrlParam(null);
        }
    }

    return {
        enabled,
        allowShared,
        presets: readonly(presets),
        systemPresets,
        ownPresets,
        sharedPresets,
        defaultRef: readonly(defaultRef),
        activeRef: readonly(activeRef),
        activePreset,
        isModified: readonly(isModified),
        loading: readonly(loading),
        saving: readonly(saving),
        error: readonly(error),
        staleWarning: readonly(staleWarning),
        announcement: readonly(announcement),
        load,
        apply,
        saveCurrent,
        rename,
        updateVisibility,
        duplicate,
        remove,
        setDefault,
        markModified,
    };
}

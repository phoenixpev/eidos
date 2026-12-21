import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    watch,
    type MaybeRefOrGetter,
} from 'vue';
import { formFetch, isAbortError } from '../engine/http';
import { getByPath, isPlainObject, isSafeKey, resolveFieldPath } from '../engine/path';
import type {
    FieldLookupConfig,
    FormBuilderRuntime,
    LookupResponsePayload,
    RepeaterRowScope,
} from '../types';
import { useFormRuntime } from './context';

export interface UseLookupOptions {
    path: MaybeRefOrGetter<string>;
    lookup: MaybeRefOrGetter<FieldLookupConfig | null | undefined>;
    rowScope?: MaybeRefOrGetter<RepeaterRowScope | null>;
    visible?: MaybeRefOrGetter<boolean>;
    disabled?: MaybeRefOrGetter<boolean>;
    readonly?: MaybeRefOrGetter<boolean>;
    runtime?: FormBuilderRuntime;
}

function getLookupValueLength(value: unknown): number {
    if (value === null || value === undefined) {
        return 0;
    }
    if (typeof value === 'string') {
        return value.trim().length;
    }
    return String(value).length;
}

function isBlankLookupValue(value: unknown): boolean {
    if (value === null || value === undefined) {
        return true;
    }
    if (typeof value === 'string') {
        return value.trim() === '';
    }
    return false;
}

function isSafeLookupPath(path: string): boolean {
    if (!path) {
        return false;
    }
    let remainder = path;
    if (remainder.startsWith('$.')) {
        remainder = remainder.slice(2);
    } else {
        while (remainder.startsWith('../')) {
            remainder = remainder.slice(3);
        }
    }
    return remainder.length > 0 && remainder.split('.').every(isSafeKey);
}

export function useLookup(options: UseLookupOptions) {
    const runtime = options.runtime ?? useFormRuntime();

    const loading = shallowRef(false);
    const error = shallowRef<string | null>(null);
    const statusMessage = shallowRef<string | null>(null);
    const notFound = shallowRef(false);

    let activeAbort: AbortController | null = null;
    let debounceTimer: ReturnType<typeof setTimeout> | null = null;
    let requestSeq = 0;
    let disposed = false;

    const isVisible = computed(() => toValue(options.visible) ?? true);
    const isDisabled = computed(() => toValue(options.disabled) ?? false);
    const isReadonly = computed(() => toValue(options.readonly) ?? false);

    function abortInFlight(): void {
        if (activeAbort) {
            activeAbort.abort();
            activeAbort = null;
        }
    }

    function clearDebounceTimer(): void {
        if (debounceTimer !== null) {
            clearTimeout(debounceTimer);
            debounceTimer = null;
        }
    }

    function cancelPending(): void {
        clearDebounceTimer();
        requestSeq += 1;
        abortInFlight();
        loading.value = false;
    }

    function buildDependencies(
        config: FieldLookupConfig,
        rowScope: RepeaterRowScope | null,
    ): Record<string, unknown> {
        const dependencies: Record<string, unknown> = {};
        for (const dep of config.dependsOn) {
            if (!isSafeLookupPath(dep)) {
                continue;
            }
            dependencies[dep] = getByPath(runtime.values, dep, rowScope);
        }
        return dependencies;
    }

    async function executeLookup(rawValue: unknown, forceOverwrite: boolean): Promise<void> {
        const config = toValue(options.lookup);
        if (!config || !isVisible.value || isDisabled.value || isReadonly.value) {
            return;
        }

        abortInFlight();
        const controller = new AbortController();
        activeAbort = controller;
        const seq = ++requestSeq;

        loading.value = true;
        error.value = null;
        notFound.value = false;
        statusMessage.value = null;

        const fieldPath = toValue(options.path);
        const rowScope = options.rowScope ? toValue(options.rowScope) : null;
        const contextToken = runtime.contextToken.value;

        try {
            const response = await formFetch<LookupResponsePayload>(config.endpoint, {
                method: 'POST',
                contextToken,
                signal: controller.signal,
                body: {
                    contextToken,
                    value: rawValue ?? null,
                    dependencies: buildDependencies(config, rowScope),
                },
            });

            if (disposed || seq !== requestSeq) {
                return;
            }

            const found = response?.found === true;
            const message = typeof response?.message === 'string' ? response.message : null;

            if (!found) {
                notFound.value = true;
                error.value = null;
                statusMessage.value = message;
                runtime.emitEvent('lookup-completed', {
                    path: fieldPath,
                    found: false,
                    appliedFields: [],
                    message,
                });
                return;
            }

            notFound.value = false;
            error.value = null;
            statusMessage.value = message;

            const allowedTargets = new Set(config.mapsTo);
            const responseValues = isPlainObject(response?.values) ? response.values : {};
            const appliedFields: string[] = [];

            for (const [targetKey, targetValue] of Object.entries(responseValues)) {
                if (!isSafeLookupPath(targetKey) || !allowedTargets.has(targetKey)) {
                    continue;
                }
                const concretePath = resolveFieldPath(targetKey, rowScope);
                const canOverwrite =
                    forceOverwrite ||
                    config.overwriteDirty ||
                    !runtime.isTouchedByUser(concretePath);
                if (!canOverwrite) {
                    continue;
                }
                runtime.setValue(concretePath, targetValue, undefined, { source: 'lookup' });
                appliedFields.push(concretePath);
            }

            runtime.emitEvent('lookup-completed', {
                path: fieldPath,
                found: true,
                appliedFields,
                message,
            });
        } catch (err) {
            if (disposed || seq !== requestSeq || isAbortError(err)) {
                return;
            }
            notFound.value = false;
            statusMessage.value = null;
            error.value = err instanceof Error ? err.message : 'Unable to complete lookup.';
        } finally {
            if (!disposed && seq === requestSeq) {
                loading.value = false;
                if (activeAbort === controller) {
                    activeAbort = null;
                }
            }
        }
    }

    async function triggerLookup(triggerOptions?: { forceOverwrite?: boolean }): Promise<void> {
        clearDebounceTimer();
        await executeLookup(
            runtime.getValue(toValue(options.path)),
            triggerOptions?.forceOverwrite ?? false,
        );
    }

    function onBlurLookup(): void {
        const config = toValue(options.lookup);
        if (
            !config ||
            config.trigger !== 'on_blur' ||
            !isVisible.value ||
            isDisabled.value ||
            isReadonly.value
        ) {
            return;
        }
        const currentValue = runtime.getValue(toValue(options.path));
        if (isBlankLookupValue(currentValue)) {
            return;
        }
        if (config.minChars > 0 && getLookupValueLength(currentValue) < config.minChars) {
            return;
        }
        clearDebounceTimer();
        void executeLookup(currentValue, false);
    }

    function onValueChangeLookup(val: unknown): void {
        const config = toValue(options.lookup);
        if (
            !config ||
            config.trigger !== 'debounced_change' ||
            !isVisible.value ||
            isDisabled.value ||
            isReadonly.value
        ) {
            return;
        }
        clearDebounceTimer();

        const length = getLookupValueLength(val);
        if (length === 0 || (config.minChars > 0 && length < config.minChars)) {
            requestSeq += 1;
            abortInFlight();
            loading.value = false;
            return;
        }

        const delay = Math.max(0, config.debounceMs);
        debounceTimer = setTimeout(() => {
            debounceTimer = null;
            if (!disposed) {
                void executeLookup(val, false);
            }
        }, delay);
    }

    watch(
        [isVisible, () => Boolean(toValue(options.lookup))],
        ([visibleNow, hasLookup]) => {
            if (!visibleNow || !hasLookup) {
                cancelPending();
            }
        },
    );

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            cancelPending();
        });
    }

    return {
        loading: readonly(loading),
        error: readonly(error),
        statusMessage: readonly(statusMessage),
        notFound: readonly(notFound),
        triggerLookup,
        onBlurLookup,
        onValueChangeLookup,
    };
}

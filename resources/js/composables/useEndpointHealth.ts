import {
    getCurrentScope,
    onScopeDispose,
    shallowRef,
    toValue,
    watch,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { FormHttpError, formFetch, isAbortError } from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type { EndpointSummary, MappingPreview } from '../types/integrations';

export interface EndpointDetailRecord extends EndpointSummary {
    formKey?: string | null;
    connectionId?: string | null;
    failingSince?: string | null;
    circuitOpenedAt?: string | null;
    disabledAt?: string | null;
    suppressedDroppedCount?: number;
    previousSecretExpiresAt?: string | null;
}

export interface UseEndpointHealthOptions {
    endpointBase?: string;
    immediate?: boolean;
    fetchImpl?: typeof fetch;
}

export interface UseEndpointHealthReturn {
    endpoint: Readonly<Ref<EndpointDetailRecord | null>>;
    loading: Readonly<Ref<boolean>>;
    acting: Readonly<Ref<boolean>>;
    error: Readonly<Ref<string | null>>;
    rotatedSecret: Readonly<Ref<string | null>>;
    preview: Readonly<Ref<MappingPreview | null>>;
    refresh: () => Promise<void>;
    testPing: () => Promise<boolean>;
    enable: () => Promise<boolean>;
    disable: (reason?: string) => Promise<boolean>;
    rotateSecret: () => Promise<string | null>;
    clearRotatedSecret: () => void;
    previewMapping: (sample?: 'fake' | 'submission', submissionId?: string) => Promise<MappingPreview | null>;
}

const DEFAULT_BASE = '/form-builder/admin/integrations/endpoints';

export function useEndpointHealth(
    endpointIdSource: MaybeRefOrGetter<string | null | undefined>,
    options: UseEndpointHealthOptions = {},
): UseEndpointHealthReturn {
    const base = (options.endpointBase ?? DEFAULT_BASE).replace(/\/+$/, '');
    const endpoint = shallowRef<EndpointDetailRecord | null>(null);
    const loading = shallowRef(false);
    const acting = shallowRef(false);
    const error = shallowRef<string | null>(null);
    const rotatedSecret = shallowRef<string | null>(null);
    const preview = shallowRef<MappingPreview | null>(null);

    let activeAbort: AbortController | null = null;
    let disposed = false;

    function itemUrl(suffix: string = ''): string | null {
        const id = toValue(endpointIdSource);
        if (!id || id.trim().length === 0) {
            return null;
        }
        return sanitizeSameOriginUrl(`${base}/${encodeURIComponent(id.trim())}${suffix}`);
    }

    async function refresh(): Promise<void> {
        const url = itemUrl();
        if (!url) {
            endpoint.value = null;
            return;
        }

        if (activeAbort) {
            activeAbort.abort();
        }
        const controller = new AbortController();
        activeAbort = controller;

        loading.value = true;
        error.value = null;

        try {
            const response = await formFetch<{ data?: EndpointDetailRecord } | EndpointDetailRecord>(
                url,
                {
                    method: 'GET',
                    signal: controller.signal,
                    fetchImpl: options.fetchImpl,
                },
            );
            if (disposed || controller.signal.aborted) {
                return;
            }
            endpoint.value =
                response && 'data' in response && response.data
                    ? response.data
                    : (response as EndpointDetailRecord);
        } catch (cause) {
            if (disposed || isAbortError(cause)) {
                return;
            }
            error.value =
                cause instanceof FormHttpError
                    ? cause.message
                    : 'Unable to load endpoint health.';
        } finally {
            if (activeAbort === controller) {
                activeAbort = null;
                if (!disposed) {
                    loading.value = false;
                }
            }
        }
    }

    async function mutate(suffix: string, body?: unknown): Promise<boolean> {
        const url = itemUrl(suffix);
        if (!url) {
            return false;
        }
        acting.value = true;
        error.value = null;
        try {
            await formFetch(url, {
                method: 'POST',
                body,
                fetchImpl: options.fetchImpl,
            });
            await refresh();
            return true;
        } catch (cause) {
            error.value =
                cause instanceof FormHttpError
                    ? cause.message
                    : 'Endpoint action failed.';
            return false;
        } finally {
            if (!disposed) {
                acting.value = false;
            }
        }
    }

    async function rotateSecret(): Promise<string | null> {
        const url = itemUrl('/rotate-secret');
        if (!url) {
            return null;
        }
        acting.value = true;
        error.value = null;
        try {
            const response = await formFetch<{ secret?: string; data?: { secret?: string } }>(
                url,
                {
                    method: 'POST',
                    fetchImpl: options.fetchImpl,
                },
            );
            const secret =
                typeof response?.secret === 'string'
                    ? response.secret
                    : typeof response?.data?.secret === 'string'
                      ? response.data.secret
                      : null;
            rotatedSecret.value = secret;
            await refresh();
            return secret;
        } catch (cause) {
            error.value =
                cause instanceof FormHttpError
                    ? cause.message
                    : 'Unable to rotate signing secret.';
            return null;
        } finally {
            if (!disposed) {
                acting.value = false;
            }
        }
    }

    async function previewMapping(
        sample: 'fake' | 'submission' = 'fake',
        submissionId?: string,
    ): Promise<MappingPreview | null> {
        const url = itemUrl('/preview');
        if (!url) {
            return null;
        }
        acting.value = true;
        error.value = null;
        try {
            const result = await formFetch<MappingPreview>(url, {
                method: 'POST',
                body: {
                    sample,
                    ...(submissionId ? { submission_id: submissionId } : {}),
                },
                fetchImpl: options.fetchImpl,
            });
            preview.value = result;
            return result;
        } catch (cause) {
            error.value =
                cause instanceof FormHttpError
                    ? cause.message
                    : 'Unable to preview field mapping.';
            return null;
        } finally {
            if (!disposed) {
                acting.value = false;
            }
        }
    }

    function clearRotatedSecret(): void {
        rotatedSecret.value = null;
    }

    watch(
        () => toValue(endpointIdSource),
        () => {
            rotatedSecret.value = null;
            preview.value = null;
            if (options.immediate !== false) {
                void refresh();
            }
        },
        { immediate: options.immediate !== false },
    );

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            if (activeAbort) {
                activeAbort.abort();
                activeAbort = null;
            }
        });
    }

    return {
        endpoint,
        loading,
        acting,
        error,
        rotatedSecret,
        preview,
        refresh,
        testPing: () => mutate('/test'),
        enable: () => mutate('/enable'),
        disable: (reason?: string) => mutate('/disable', reason ? { reason } : undefined),
        rotateSecret,
        clearRotatedSecret,
        previewMapping,
    };
}

import {
    computed,
    getCurrentScope,
    onScopeDispose,
    shallowRef,
    toValue,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { getFormHeaders, isAbortError, parseErrorPayload } from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type { ExportRequestOptions, ExportStatus } from '../types/submissions';

export interface UseSubmissionExportOptions {
    endpointBase?: string;
    pollInitialMs?: number;
    pollMaxMs?: number;
    fetchImpl?: typeof fetch;
}

export interface UseSubmissionExportReturn {
    exportStatus: Readonly<Ref<ExportStatus | null>>;
    submitting: Readonly<Ref<boolean>>;
    polling: ComputedRef<boolean>;
    error: Readonly<Ref<string | null>>;
    announcement: Readonly<Ref<string>>;
    startExport: (options: ExportRequestOptions) => Promise<ExportStatus | null>;
    stopPolling: () => void;
    clear: () => void;
}

const DEFAULT_POLL_INITIAL_MS = 3000;
const DEFAULT_POLL_MAX_MS = 15_000;

function extractFilenameFromHeader(disposition: string | null, fallback: string): string {
    if (!disposition) {
        return fallback;
    }
    const match = /filename="?([^";]+)"?/i.exec(disposition);
    const raw = match?.[1]?.trim();
    if (!raw) {
        return fallback;
    }
    return raw.replace(/[/\\:*?"<>|\x00-\x1F]/g, '_');
}

function triggerBlobDownload(blob: Blob, filename: string): void {
    if (typeof document === 'undefined' || typeof URL === 'undefined' || typeof URL.createObjectURL !== 'function') {
        return;
    }
    const objectUrl = URL.createObjectURL(blob);
    const anchor = document.createElement('a');
    anchor.href = objectUrl;
    anchor.download = filename;
    anchor.rel = 'noopener';
    anchor.style.display = 'none';
    document.body.appendChild(anchor);
    anchor.click();
    document.body.removeChild(anchor);
    setTimeout(() => {
        URL.revokeObjectURL(objectUrl);
    }, 1000);
}

function isExportStatus(value: unknown): value is ExportStatus {
    if (!value || typeof value !== 'object') {
        return false;
    }
    const record = value as Record<string, unknown>;
    return (
        typeof record.id === 'string' &&
        (record.status === 'queued' ||
            record.status === 'running' ||
            record.status === 'completed' ||
            record.status === 'failed' ||
            record.status === 'expired') &&
        (record.format === 'csv' || record.format === 'xlsx')
    );
}

export function useSubmissionExport(
    formKeySource: MaybeRefOrGetter<string>,
    options: UseSubmissionExportOptions = {},
): UseSubmissionExportReturn {
    const exportStatus = shallowRef<ExportStatus | null>(null);
    const submitting = shallowRef(false);
    const error = shallowRef<string | null>(null);
    const announcement = shallowRef('');
    const pollInitialMs = options.pollInitialMs ?? DEFAULT_POLL_INITIAL_MS;
    const pollMaxMs = options.pollMaxMs ?? DEFAULT_POLL_MAX_MS;
    const doFetch: typeof fetch = options.fetchImpl ?? fetch;

    let pollTimer: ReturnType<typeof setTimeout> | null = null;
    let activeAbort: AbortController | null = null;
    let currentDelayMs = pollInitialMs;
    let disposed = false;

    const polling = computed<boolean>(
        () =>
            exportStatus.value !== null &&
            (exportStatus.value.status === 'queued' || exportStatus.value.status === 'running'),
    );

    function baseUrl(): string {
        if (options.endpointBase) {
            return options.endpointBase.replace(/\/+$/, '');
        }
        return `/form-builder/admin/inbox/${encodeURIComponent(toValue(formKeySource))}/exports`;
    }

    function clearTimer(): void {
        if (pollTimer !== null) {
            clearTimeout(pollTimer);
            pollTimer = null;
        }
    }

    function stopPolling(): void {
        clearTimer();
        if (activeAbort) {
            activeAbort.abort();
            activeAbort = null;
        }
    }

    function schedulePoll(exportId: string): void {
        clearTimer();
        if (disposed || (typeof document !== 'undefined' && document.hidden)) {
            return;
        }
        const delay = currentDelayMs;
        currentDelayMs = Math.min(pollMaxMs, Math.round(currentDelayMs * 1.5));
        pollTimer = setTimeout(() => {
            pollTimer = null;
            void pollOnce(exportId);
        }, delay);
    }

    function handleVisibilityChange(): void {
        if (disposed || typeof document === 'undefined') {
            return;
        }
        if (document.hidden) {
            clearTimer();
            return;
        }
        if (polling.value && exportStatus.value) {
            schedulePoll(exportStatus.value.id);
        }
    }

    if (typeof document !== 'undefined') {
        document.addEventListener('visibilitychange', handleVisibilityChange);
    }

    async function pollOnce(exportId: string): Promise<void> {
        if (disposed) {
            return;
        }
        const target = sanitizeSameOriginUrl(`${baseUrl()}/${encodeURIComponent(exportId)}`);
        if (!target) {
            error.value = 'Invalid export status URL.';
            return;
        }

        if (activeAbort) {
            activeAbort.abort();
        }
        const controller = new AbortController();
        activeAbort = controller;

        try {
            const response = await doFetch(target, {
                method: 'GET',
                credentials: 'same-origin',
                headers: getFormHeaders(),
                signal: controller.signal,
            });
            const payload = (await response.json().catch(() => null)) as Record<string, unknown> | null;
            if (disposed || controller.signal.aborted) {
                return;
            }
            if (!response.ok) {
                const parsed = parseErrorPayload(payload, response.status);
                error.value = parsed.message;
                announcement.value = parsed.message;
                return;
            }
            const nextStatus = payload?.export;
            if (isExportStatus(nextStatus)) {
                exportStatus.value = nextStatus;
                if (nextStatus.status === 'completed') {
                    announcement.value = `Export ready (${nextStatus.rowCount ?? 0} rows).`;
                    stopPolling();
                    return;
                }
                if (nextStatus.status === 'failed') {
                    const msg = nextStatus.error ?? 'Export failed.';
                    error.value = msg;
                    announcement.value = msg;
                    stopPolling();
                    return;
                }
                if (nextStatus.status === 'expired') {
                    announcement.value = 'Export has expired.';
                    stopPolling();
                    return;
                }
                schedulePoll(nextStatus.id);
            }
        } catch (cause) {
            if (!disposed && !isAbortError(cause)) {
                error.value = cause instanceof Error ? cause.message : 'Unable to check export status.';
                if (polling.value) {
                    schedulePoll(exportId);
                }
            }
        } finally {
            if (activeAbort === controller) {
                activeAbort = null;
            }
        }
    }

    async function startExport(requestOptions: ExportRequestOptions): Promise<ExportStatus | null> {
        stopPolling();
        error.value = null;
        submitting.value = true;
        currentDelayMs = pollInitialMs;

        const target = sanitizeSameOriginUrl(baseUrl());
        if (!target) {
            submitting.value = false;
            error.value = 'Invalid export endpoint URL.';
            return null;
        }

        if (activeAbort) {
            activeAbort.abort();
        }
        const controller = new AbortController();
        activeAbort = controller;

        try {
            const response = await doFetch(target, {
                method: 'POST',
                credentials: 'same-origin',
                headers: getFormHeaders(null, { 'Content-Type': 'application/json' }),
                body: JSON.stringify(requestOptions),
                signal: controller.signal,
            });

            if (disposed || controller.signal.aborted) {
                return null;
            }

            if (response.status === 200) {
                const contentType = response.headers.get('content-type') ?? '';
                if (!contentType.includes('application/json')) {
                    const blob = await response.blob();
                    if (disposed || controller.signal.aborted) {
                        return null;
                    }
                    const fallback = `${toValue(formKeySource)}-export.${requestOptions.format}`;
                    const filename = extractFilenameFromHeader(
                        response.headers.get('content-disposition'),
                        fallback,
                    );
                    triggerBlobDownload(blob, filename);
                    const completed: ExportStatus = {
                        id: 'inline',
                        status: 'completed',
                        format: requestOptions.format,
                        rowCount: null,
                        downloadUrl: null,
                        error: null,
                    };
                    exportStatus.value = completed;
                    announcement.value = `Export downloaded (${filename}).`;
                    return completed;
                }
            }

            const payload = (await response.json().catch(() => null)) as Record<string, unknown> | null;

            if (response.status === 409) {
                const details = payload?.details as Record<string, unknown> | undefined;
                const existing = details?.export;
                const parsed = parseErrorPayload(payload, response.status);
                error.value = parsed.message;
                if (isExportStatus(existing)) {
                    exportStatus.value = existing;
                    announcement.value = 'An export is already in progress.';
                    if (existing.status === 'queued' || existing.status === 'running') {
                        schedulePoll(existing.id);
                    }
                    return existing;
                }
                return null;
            }

            if (!response.ok) {
                const parsed = parseErrorPayload(payload, response.status);
                error.value = parsed.message;
                announcement.value = parsed.message;
                return null;
            }

            const statusObj = payload?.export;
            if (isExportStatus(statusObj)) {
                exportStatus.value = statusObj;
                if (statusObj.status === 'queued' || statusObj.status === 'running') {
                    announcement.value = 'Export queued. Preparing file…';
                    schedulePoll(statusObj.id);
                } else if (statusObj.status === 'completed') {
                    announcement.value = 'Export ready for download.';
                }
                return statusObj;
            }
            return null;
        } catch (cause) {
            if (!disposed && !isAbortError(cause)) {
                error.value = cause instanceof Error ? cause.message : 'Unable to start export.';
            }
            return null;
        } finally {
            if (activeAbort === controller) {
                activeAbort = null;
                if (!disposed) {
                    submitting.value = false;
                }
            }
        }
    }

    function clear(): void {
        stopPolling();
        exportStatus.value = null;
        error.value = null;
        announcement.value = '';
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            stopPolling();
            if (typeof document !== 'undefined') {
                document.removeEventListener('visibilitychange', handleVisibilityChange);
            }
        });
    }

    return {
        exportStatus,
        submitting,
        polling,
        error,
        announcement,
        startExport,
        stopPolling,
        clear,
    };
}

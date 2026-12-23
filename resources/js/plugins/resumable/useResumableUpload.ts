import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import type { UploadItemState } from '../../composables/useUploadStatus';
import { FormHttpError, isAbortError } from '../../engine/http';
import {
    createS3MultipartClient,
    type S3CompleteResponse,
    type S3MultipartClient,
} from './s3MultipartClient';
import {
    createTusClient,
    type TusChecksumAlgorithm,
    type TusClient,
    type TusResultResponse,
} from './tusClient';
import {
    computeFileFingerprint,
    createUploadIndexedDbStore,
    type ResumableProtocol,
    type TempUploadResponse,
    type UploadIndexedDbRecord,
    type UploadIndexedDbStore,
} from './uploadIndexedDb';

export interface ResumableConfig {
    transport: ResumableProtocol;
    thresholdBytes: number;
    chunkSize: number;
    parallelParts: number;
    endpoints: {
        tus?: string;
        multipart?: string;
    };
    checksum: TusChecksumAlgorithm;
    persistBlobs: boolean;
}

export interface ResumableProgress {
    bytesSent: number;
    bytesTotal: number;
    percent: number;
}

export interface PendingResumeBanner {
    filename: string;
    percent: number;
    record: UploadIndexedDbRecord;
}

export interface UseResumableUploadOptions {
    formKey: MaybeRefOrGetter<string>;
    config: MaybeRefOrGetter<ResumableConfig>;
    contextToken: MaybeRefOrGetter<string | null | undefined>;
    locale?: string | null;
    getBotClearance?: () => Promise<string | null | undefined>;
    store?: UploadIndexedDbStore;
    tusClient?: TusClient;
    s3Client?: S3MultipartClient;
    fetchImpl?: typeof fetch;
    putFetchImpl?: typeof fetch;
    retryDelaysMs?: readonly number[];
    pollIntervalMs?: number;
    maxPollAttempts?: number;
    onProgress?: (progress: ResumableProgress) => void;
    onAnnouncement?: (message: string) => void;
    onComplete?: (response: TempUploadResponse) => void;
    onError?: (error: string) => void;
}

export interface UseResumableUploadReturn {
    state: Readonly<Ref<UploadItemState>>;
    progress: Readonly<Ref<ResumableProgress>>;
    result: Readonly<Ref<TempUploadResponse | null>>;
    error: Readonly<Ref<string | null>>;
    announcement: Readonly<Ref<string>>;
    networkPaused: Readonly<Ref<boolean>>;
    pendingResume: Readonly<Ref<PendingResumeBanner | null>>;
    start: (overrideFile?: File) => Promise<TempUploadResponse | null>;
    pause: () => void;
    resume: () => Promise<TempUploadResponse | null>;
    cancel: () => Promise<void>;
    checkPendingResume: () => Promise<PendingResumeBanner | null>;
    dispose: () => void;
}

const DEFAULT_RETRY_DELAYS_MS: readonly number[] = [0, 1000, 3000, 5000, 10000];
const DEFAULT_POLL_INTERVAL_MS = 500;
const DEFAULT_MAX_POLL_ATTEMPTS = 60;
const PROGRESS_MILESTONES: readonly number[] = [25, 50, 75];

function sleep(ms: number, signal?: AbortSignal): Promise<void> {
    if (ms <= 0) {
        return Promise.resolve();
    }
    return new Promise((resolve, reject) => {
        if (signal?.aborted) {
            reject(new DOMException('Upload paused or cancelled.', 'AbortError'));
            return;
        }
        const timer = setTimeout(() => {
            if (signal) {
                signal.removeEventListener('abort', onAbort);
            }
            resolve();
        }, ms);
        const onAbort = (): void => {
            clearTimeout(timer);
            reject(new DOMException('Upload paused or cancelled.', 'AbortError'));
        };
        if (signal) {
            signal.addEventListener('abort', onAbort, { once: true });
        }
    });
}

function mapTempStatusToItemState(response: TempUploadResponse): UploadItemState {
    switch (response.status) {
        case 'clean':
            return 'ready';
        case 'quarantined':
            return response.scan?.status === 'unscannable' ? 'rejected' : 'infected';
        case 'scan_failed':
            return 'scan_failed';
        case 'rejected':
            return 'rejected';
        case 'processing':
            return 'processing';
        case 'scanning':
            return 'scanning';
        case 'uploaded':
            return response.scan?.status === 'clean' || response.scan?.status === 'skipped'
                ? 'ready'
                : 'scanning';
        default:
            return 'scanning';
    }
}

function computePercent(sent: number, total: number): number {
    if (total <= 0) {
        return 100;
    }
    return Math.min(100, Math.max(0, Math.floor((sent / total) * 100)));
}

/**
 * Resumable chunked upload composable supporting pure-TS tus 1.0 and S3 multipart uploads,
 * IndexedDB fingerprint resume (`fb-uploads`), pause/resume/cancel, offline auto-resume,
 * and 25%-step polite progress announcements.
 */
export function useResumableUpload(
    fieldPath: string,
    fileSource: MaybeRefOrGetter<File | null>,
    options: UseResumableUploadOptions,
): UseResumableUploadReturn {
    const ownsStore = options.store === undefined;
    const store = options.store ?? createUploadIndexedDbStore();
    const retryDelays = options.retryDelaysMs ?? DEFAULT_RETRY_DELAYS_MS;
    const pollIntervalMs = options.pollIntervalMs ?? DEFAULT_POLL_INTERVAL_MS;
    const maxPollAttempts = options.maxPollAttempts ?? DEFAULT_MAX_POLL_ATTEMPTS;

    const state = shallowRef<UploadItemState>('queued');
    const progress = shallowRef<ResumableProgress>({
        bytesSent: 0,
        bytesTotal: 0,
        percent: 0,
    });
    const result = shallowRef<TempUploadResponse | null>(null);
    const error = shallowRef<string | null>(null);
    const announcement = shallowRef<string>('');
    const networkPaused = shallowRef<boolean>(false);
    const pendingResume = shallowRef<PendingResumeBanner | null>(null);

    let activeFile: File | null = null;
    let activeFingerprint: string | null = null;
    let activeRecordKey: string | null = null;
    let activeSessionId: string | null = null;
    let activeSessionCreatedAt: string | null = null;
    let activeUploadUrl: string | null = null;
    let activeProtocol: ResumableProtocol | null = null;
    let activeController: AbortController | null = null;
    let inFlightTask: Promise<TempUploadResponse | null> | null = null;
    let lastAnnouncedMilestone = 0;
    let pauseRequested = false;
    let disposed = false;
    let networkListenersAttached = false;

    function announce(message: string): void {
        if (disposed || message.length === 0) {
            return;
        }
        announcement.value = message;
        options.onAnnouncement?.(message);
    }

    function updateProgress(bytesSent: number, bytesTotal: number): void {
        const clampedSent = Math.max(0, Math.min(bytesSent, bytesTotal));
        const percent = computePercent(clampedSent, bytesTotal);
        const next: ResumableProgress = {
            bytesSent: clampedSent,
            bytesTotal,
            percent,
        };
        progress.value = next;
        options.onProgress?.(next);

        for (const milestone of PROGRESS_MILESTONES) {
            if (percent >= milestone && lastAnnouncedMilestone < milestone) {
                lastAnnouncedMilestone = milestone;
                const label = activeFile?.name ? `${activeFile.name}: ` : '';
                announce(`${label}${milestone}% uploaded.`);
            }
        }
    }

    function getTusClient(cfg: ResumableConfig): TusClient {
        if (options.tusClient) {
            return options.tusClient;
        }
        const endpoint = cfg.endpoints.tus;
        if (!endpoint) {
            throw new FormHttpError('tus upload endpoint is not configured.', 0, 'missing_endpoint');
        }
        return createTusClient({
            endpoint,
            contextToken: () => toValue(options.contextToken) ?? null,
            locale: options.locale ?? null,
            checksum: cfg.checksum,
            fetchImpl: options.fetchImpl,
        });
    }

    function getS3Client(cfg: ResumableConfig): S3MultipartClient {
        if (options.s3Client) {
            return options.s3Client;
        }
        const endpoint = cfg.endpoints.multipart;
        if (!endpoint) {
            throw new FormHttpError(
                'S3 multipart upload endpoint is not configured.',
                0,
                'missing_endpoint',
            );
        }
        return createS3MultipartClient({
            endpoint,
            contextToken: () => toValue(options.contextToken) ?? null,
            locale: options.locale ?? null,
            checksumAlgorithm: cfg.checksum === 'sha256' ? 'SHA256' : null,
            fetchImpl: options.fetchImpl,
            putFetchImpl: options.putFetchImpl,
            retryDelaysMs: retryDelays,
        });
    }

    function handleOffline(): void {
        if (disposed || state.value !== 'uploading') {
            return;
        }
        networkPaused.value = true;
        pauseInternal('Paused — waiting for connection');
    }

    function handleOnline(): void {
        if (disposed || !networkPaused.value) {
            return;
        }
        networkPaused.value = false;
        if (state.value === 'paused' && activeFile !== null) {
            announce('Connection restored. Resuming upload.');
            void resume();
        }
    }

    function attachNetworkListeners(): void {
        if (networkListenersAttached || typeof window === 'undefined') {
            return;
        }
        window.addEventListener('offline', handleOffline);
        window.addEventListener('online', handleOnline);
        networkListenersAttached = true;
    }

    function detachNetworkListeners(): void {
        if (!networkListenersAttached || typeof window === 'undefined') {
            return;
        }
        window.removeEventListener('offline', handleOffline);
        window.removeEventListener('online', handleOnline);
        networkListenersAttached = false;
    }

    async function persistSession(
        cfg: ResumableConfig,
        file: File,
        fingerprint: string,
        protocol: ResumableProtocol,
        id: string,
        uploadUrl?: string,
        includeBlob = true,
    ): Promise<void> {
        const formKey = toValue(options.formKey);
        const key = store.buildKey(formKey, fieldPath, fingerprint);
        activeRecordKey = key;
        const createdAt = activeSessionCreatedAt ?? (activeSessionCreatedAt = new Date().toISOString());
        const record: UploadIndexedDbRecord = {
            key,
            protocol,
            id,
            ...(uploadUrl ? { uploadUrl } : {}),
            fieldPath,
            formKey,
            fingerprint,
            createdAt,
            filename: file.name,
            size: file.size,
            lastPercent: progress.value.percent,
            ...(includeBlob && cfg.persistBlobs ? { blob: file } : {}),
        };
        await store.put(record);
    }

    async function removePersistedSession(): Promise<void> {
        if (activeRecordKey !== null) {
            const keyToRemove = activeRecordKey;
            activeRecordKey = null;
            await store.remove(keyToRemove);
        }
        pendingResume.value = null;
    }

    async function resolveBotClearance(): Promise<string | null> {
        if (!options.getBotClearance) {
            return null;
        }
        try {
            const clearance = await options.getBotClearance();
            return typeof clearance === 'string' && clearance.length > 0 ? clearance : null;
        } catch {
            return null;
        }
    }

    async function pollCompletion(
        fetchResult: () => Promise<TusResultResponse | S3CompleteResponse>,
        signal: AbortSignal,
    ): Promise<TempUploadResponse> {
        state.value = 'processing';
        for (let attempt = 0; attempt < maxPollAttempts; attempt += 1) {
            if (signal.aborted) {
                throw new DOMException('Upload aborted.', 'AbortError');
            }
            const res = await fetchResult();
            if (res.state === 'completed') {
                return res.response;
            }
            await sleep(pollIntervalMs, signal);
        }
        throw new FormHttpError(
            'Upload processing timed out. Please try again.',
            408,
            'processing_timeout',
        );
    }

    async function runTusUpload(
        file: File,
        fingerprint: string,
        cfg: ResumableConfig,
        signal: AbortSignal,
    ): Promise<TempUploadResponse> {
        const client = getTusClient(cfg);
        const formKey = toValue(options.formKey);
        const storeKey = store.buildKey(formKey, fieldPath, fingerprint);
        let offset = 0;
        let uploadUrl = activeUploadUrl;
        let sessionId = activeSessionId;

        if (!uploadUrl) {
            const saved = await store.get(storeKey);
            if (saved && saved.protocol === 'tus' && saved.uploadUrl) {
                uploadUrl = saved.uploadUrl;
                sessionId = saved.id;
                activeRecordKey = saved.key;
                activeSessionCreatedAt = saved.createdAt;
            }
        }

        if (uploadUrl) {
            try {
                const status = await client.head(uploadUrl, { signal });
                offset = Math.min(status.offset, file.size);
            } catch (err) {
                if (isAbortError(err)) {
                    throw err;
                }
                if (err instanceof FormHttpError && (err.status === 404 || err.status === 410)) {
                    await removePersistedSession();
                    uploadUrl = null;
                    sessionId = null;
                    offset = 0;
                    announce('Previous upload session expired. Restarting upload.');
                } else {
                    throw err;
                }
            }
        }

        if (!uploadUrl) {
            const botClearance = await resolveBotClearance();
            const created = await client.create(file, {
                fieldPath,
                botClearance,
                signal,
            });
            uploadUrl = created.uploadUrl;
            sessionId = created.sessionId;
            offset = created.offset;
            activeUploadUrl = uploadUrl;
            activeSessionId = sessionId;
            activeSessionCreatedAt = new Date().toISOString();
            activeProtocol = 'tus';
            await persistSession(cfg, file, fingerprint, 'tus', sessionId, uploadUrl, true);
        } else {
            activeUploadUrl = uploadUrl;
            activeSessionId = sessionId;
            activeProtocol = 'tus';
        }

        updateProgress(offset, file.size);

        const chunkSize = Math.max(1, cfg.chunkSize);
        let retryCount = 0;

        while (offset < file.size) {
            if (signal.aborted) {
                throw new DOMException('Upload paused.', 'AbortError');
            }
            const end = Math.min(offset + chunkSize, file.size);
            const chunk = file.slice(offset, end);

            try {
                const patched = await client.patch(uploadUrl, chunk, offset, {
                    checksum: cfg.checksum,
                    signal,
                    onProgress: (loaded) => {
                        updateProgress(Math.min(offset + loaded, file.size), file.size);
                    },
                });

                const nextOffset = Math.min(patched.offset, file.size);
                if (nextOffset <= offset) {
                    if (retryCount >= retryDelays.length) {
                        throw new FormHttpError(
                            'Upload did not advance past the current offset.',
                            0,
                            'offset_stalled',
                        );
                    }
                    const delay = retryDelays[retryCount] ?? 1000;
                    retryCount += 1;
                    await sleep(delay, signal);
                    continue;
                }
                offset = nextOffset;
                retryCount = 0;
                updateProgress(offset, file.size);
                await persistSession(cfg, file, fingerprint, 'tus', sessionId ?? '', uploadUrl, false);
            } catch (err) {
                if (isAbortError(err)) {
                    throw err;
                }
                if (err instanceof FormHttpError && err.status === 409) {
                    const headInfo = await client.head(uploadUrl, { signal });
                    const serverOffset = Math.min(headInfo.offset, file.size);
                    if (serverOffset > offset) {
                        offset = serverOffset;
                        retryCount = 0;
                        updateProgress(offset, file.size);
                        continue;
                    }
                    offset = serverOffset;
                    updateProgress(offset, file.size);
                    if (retryCount >= retryDelays.length) {
                        throw new FormHttpError(
                            'Upload did not advance past the current offset.',
                            409,
                            'offset_stalled',
                        );
                    }
                    const delay = retryDelays[retryCount] ?? 1000;
                    retryCount += 1;
                    await sleep(delay, signal);
                    continue;
                }
                if (err instanceof FormHttpError && (err.status === 404 || err.status === 410)) {
                    await removePersistedSession();
                    throw new FormHttpError(
                        'Upload session expired. Please start the upload again.',
                        err.status,
                        'session_expired',
                    );
                }
                if (retryCount >= retryDelays.length) {
                    throw err;
                }
                const delay = retryDelays[retryCount] ?? 1000;
                retryCount += 1;
                await sleep(delay, signal);
            }
        }

        const targetUploadUrl = uploadUrl;
        const completed = await pollCompletion(
            () => client.result(targetUploadUrl, { signal }),
            signal,
        );
        return completed;
    }

    async function runS3Upload(
        file: File,
        fingerprint: string,
        cfg: ResumableConfig,
        signal: AbortSignal,
    ): Promise<TempUploadResponse> {
        const client = getS3Client(cfg);
        const formKey = toValue(options.formKey);
        const storeKey = store.buildKey(formKey, fieldPath, fingerprint);

        let sessionId = activeSessionId;
        let partSize = cfg.chunkSize;
        let partCount = Math.ceil(file.size / Math.max(1, partSize));
        let alreadyUploaded: Array<{ partNumber: number; size: number; etag: string }> = [];

        if (!sessionId) {
            const saved = await store.get(storeKey);
            if (saved && saved.protocol === 's3_multipart' && saved.id) {
                sessionId = saved.id;
                activeRecordKey = saved.key;
                activeSessionCreatedAt = saved.createdAt;
            }
        }

        if (sessionId) {
            try {
                const status = await client.listParts(sessionId, signal);
                partSize = status.partSize > 0 ? status.partSize : partSize;
                partCount = status.partCount > 0 ? status.partCount : partCount;
                alreadyUploaded = status.uploaded;
            } catch (err) {
                if (isAbortError(err)) {
                    throw err;
                }
                if (err instanceof FormHttpError && (err.status === 404 || err.status === 410)) {
                    await removePersistedSession();
                    sessionId = null;
                    alreadyUploaded = [];
                    announce('Previous upload session expired. Restarting upload.');
                } else {
                    throw err;
                }
            }
        }

        if (!sessionId) {
            const botClearance = await resolveBotClearance();
            const began = await client.begin({
                field: fieldPath,
                filename: file.name,
                mime: file.type || 'application/octet-stream',
                size: file.size,
                botClearance,
                signal,
            });
            sessionId = began.sessionId;
            partSize = began.partSize;
            partCount = began.partCount;
            activeSessionId = sessionId;
            activeSessionCreatedAt = new Date().toISOString();
            activeProtocol = 's3_multipart';
            await persistSession(cfg, file, fingerprint, 's3_multipart', sessionId, undefined, true);
        } else {
            activeSessionId = sessionId;
            activeProtocol = 's3_multipart';
        }

        const parts = await client.uploadMissingParts({
            file,
            sessionId,
            partSize,
            partCount,
            alreadyUploaded,
            parallelParts: cfg.parallelParts,
            signal,
            onProgress: (sent, total) => {
                updateProgress(sent, total);
            },
        });

        const completeRes = await client.complete(sessionId, parts, signal);
        if (completeRes.state === 'completed') {
            return completeRes.response;
        }

        const targetSessionId = sessionId;
        return await pollCompletion(
            () => client.result(targetSessionId, signal),
            signal,
        );
    }

    async function executeUpload(overrideFile?: File): Promise<TempUploadResponse | null> {
        if (disposed) {
            return null;
        }
        if (inFlightTask !== null) {
            return await inFlightTask;
        }

        const resolvedFile = overrideFile ?? activeFile ?? toValue(fileSource);
        if (!resolvedFile) {
            const message = 'No file selected for upload.';
            error.value = message;
            state.value = 'error';
            announce(message);
            options.onError?.(message);
            return null;
        }

        const cfg = toValue(options.config);
        pauseRequested = false;
        error.value = null;
        state.value = 'uploading';
        activeFile = resolvedFile;
        attachNetworkListeners();

        const controller = new AbortController();
        activeController = controller;

        let task: Promise<TempUploadResponse | null> | null = null;
        task = (async (): Promise<TempUploadResponse | null> => {
            try {
                const fingerprint =
                    activeFingerprint ?? (await computeFileFingerprint(resolvedFile));
                if (activeFile === resolvedFile) {
                    activeFingerprint = fingerprint;
                }

                if (progress.value.bytesTotal !== resolvedFile.size) {
                    progress.value = {
                        bytesSent: progress.value.bytesSent,
                        bytesTotal: resolvedFile.size,
                        percent: computePercent(progress.value.bytesSent, resolvedFile.size),
                    };
                }

                const completed =
                    cfg.transport === 's3_multipart'
                        ? await runS3Upload(resolvedFile, fingerprint, cfg, controller.signal)
                        : await runTusUpload(resolvedFile, fingerprint, cfg, controller.signal);

                if (disposed || controller.signal.aborted) {
                    return null;
                }

                result.value = completed;
                state.value = mapTempStatusToItemState(completed);
                updateProgress(resolvedFile.size, resolvedFile.size);
                await removePersistedSession();
                announce(`${resolvedFile.name} upload complete.`);
                options.onComplete?.(completed);
                return completed;
            } catch (err) {
                if (pauseRequested || isAbortError(err)) {
                    if (!disposed && state.value !== 'paused') {
                        state.value = 'paused';
                    }
                    return null;
                }

                const message =
                    err instanceof Error && err.message.trim().length > 0
                        ? err.message
                        : 'Upload failed. Please try again.';
                error.value = message;
                state.value = 'error';
                announce(`${resolvedFile.name} upload failed: ${message}`);
                options.onError?.(message);
                return null;
            } finally {
                if (activeController === controller) {
                    activeController = null;
                }
                if (task !== null && inFlightTask === task) {
                    inFlightTask = null;
                }
            }
        })();

        inFlightTask = task;
        return await task;
    }

    function pauseInternal(message: string): void {
        pauseRequested = true;
        if (activeController !== null) {
            activeController.abort();
            activeController = null;
        }
        inFlightTask = null;
        if (!disposed) {
            state.value = 'paused';
            announce(message);
        }
    }

    function pause(): void {
        if (state.value !== 'uploading' && inFlightTask === null) {
            return;
        }
        networkPaused.value = false;
        pauseInternal('Upload paused.');
    }

    async function resume(): Promise<TempUploadResponse | null> {
        if (disposed) {
            return null;
        }
        networkPaused.value = false;
        return await executeUpload();
    }

    async function start(overrideFile?: File): Promise<TempUploadResponse | null> {
        if (overrideFile !== undefined && overrideFile !== activeFile) {
            activeFingerprint = null;
            activeSessionId = null;
            activeSessionCreatedAt = null;
            activeUploadUrl = null;
            activeProtocol = null;
            activeRecordKey = null;
            lastAnnouncedMilestone = 0;
            result.value = null;
            progress.value = {
                bytesSent: 0,
                bytesTotal: overrideFile.size,
                percent: 0,
            };
        }
        return await executeUpload(overrideFile);
    }

    async function cancel(): Promise<void> {
        pauseRequested = true;
        networkPaused.value = false;
        if (activeController !== null) {
            activeController.abort();
            activeController = null;
        }
        inFlightTask = null;

        const cfg = toValue(options.config);
        const sessionToAbort = activeSessionId;
        const urlToTerminate = activeUploadUrl;
        const protocolToAbort = activeProtocol ?? cfg.transport;

        activeSessionId = null;
        activeSessionCreatedAt = null;
        activeUploadUrl = null;
        activeProtocol = null;
        activeFingerprint = null;
        activeFile = null;
        lastAnnouncedMilestone = 0;
        error.value = null;
        result.value = null;
        progress.value = { bytesSent: 0, bytesTotal: 0, percent: 0 };
        state.value = 'queued';

        await removePersistedSession();

        try {
            if (protocolToAbort === 's3_multipart' && sessionToAbort) {
                await getS3Client(cfg).abort(sessionToAbort);
            } else if (protocolToAbort === 'tus' && urlToTerminate) {
                await getTusClient(cfg).terminate(urlToTerminate);
            }
        } catch {
            // Best-effort server abort; local state is already cleared.
        }

        announce('Upload cancelled.');
    }

    async function checkPendingResume(): Promise<PendingResumeBanner | null> {
        const formKey = toValue(options.formKey);
        const records = await store.findByField(formKey, fieldPath);
        const latest = records[0];
        if (!latest) {
            pendingResume.value = null;
            return null;
        }
        const banner: PendingResumeBanner = {
            filename: latest.filename ?? 'file',
            percent: latest.lastPercent ?? 0,
            record: latest,
        };
        pendingResume.value = banner;
        return banner;
    }

    function dispose(): void {
        if (disposed) {
            return;
        }
        disposed = true;
        pauseRequested = true;
        if (activeController !== null) {
            activeController.abort();
            activeController = null;
        }
        inFlightTask = null;
        detachNetworkListeners();
        if (ownsStore) {
            store.dispose();
        }
    }

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        state: readonly(state),
        progress: computed(() => progress.value),
        result: computed(() => result.value),
        error: readonly(error),
        announcement: readonly(announcement),
        networkPaused: readonly(networkPaused),
        pendingResume: computed(() => pendingResume.value),
        start,
        pause,
        resume,
        cancel,
        checkPendingResume,
        dispose,
    };
}

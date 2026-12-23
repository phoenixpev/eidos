import {
    computed,
    getCurrentScope,
    onMounted,
    onScopeDispose,
    shallowRef,
    type ComputedRef,
    type Ref,
} from 'vue';
import { setByPathMutable } from '../engine/path';
import {
    buildOfflineFilePlaceholder,
    buildOutboxExportBundle,
    clearOwnerOutbox,
    decryptItemFromStorage,
    deleteOutboxFilesForItem,
    deleteOutboxItem,
    encryptItemForStorage,
    generateClientItemId,
    generateLocalReference,
    generateUlid,
    getOutboxFile,
    getOutboxItem,
    listOutboxItems,
    openOutboxDb,
    OUTBOX_DB_NAME,
    OUTBOX_DB_VERSION,
    OUTBOX_SYNC_TAG,
    prepareFileRecordForStorage,
    purgeSubmittedOlderThan,
    putOutboxFile,
    putOutboxItem,
    replayOutbox,
    resolveStoredFileBytes,
    sha256Hex,
} from '../offline';
import type {
    ConflictResolutionChoice,
    OfflineEnqueueInput,
    OfflineFileRecord,
    OfflineQueueItem,
    OfflineReplayEvent,
    OfflineReplayResult,
} from '../types/offline';

export interface UseOfflineQueueOptions {
    ownerKey?: string | null;
    dbName?: string;
    dbVersion?: number;
    syncTag?: string;
    sessionEndpoint?: string;
    backoffSeconds?: readonly number[];
    fetchImpl?: typeof fetch;
    indexedDb?: IDBFactory | null;
    autoReplay?: boolean;
    onEvent?: (event: OfflineReplayEvent) => void;
    onOpenForEditing?: (item: OfflineQueueItem, values: Record<string, unknown>) => void;
}

export interface UseOfflineQueueReturn {
    items: Readonly<Ref<OfflineQueueItem[]>>;
    pendingCount: ComputedRef<number>;
    replaying: Readonly<Ref<boolean>>;
    authRequired: ComputedRef<boolean>;
    error: Readonly<Ref<string | null>>;
    refresh: () => Promise<void>;
    enqueue: (input: OfflineEnqueueInput) => Promise<OfflineQueueItem>;
    replayNow: () => Promise<OfflineReplayResult>;
    discard: (clientItemId: string) => Promise<void>;
    exportItem: (clientItemId: string) => Promise<void>;
    openForEditing: (clientItemId: string) => Promise<Record<string, unknown> | null>;
    resolveConflict: (
        clientItemId: string,
        choices: Record<string, ConflictResolutionChoice>,
    ) => Promise<boolean>;
    clearOwner: (ownerKey?: string) => Promise<number>;
}

const PENDING_STATUSES = new Set<OfflineQueueItem['status']>([
    'queued',
    'uploading',
    'submitting',
    'retry_wait',
    'auth_required',
    'needs_attention',
    'conflict',
]);

function setNestedValue(target: Record<string, unknown>, path: string, value: unknown): void {
    setByPathMutable(target, path, value);
}

function triggerDownload(blob: Blob, filename: string): void {
    if (typeof document === 'undefined' || typeof URL === 'undefined' || typeof URL.createObjectURL !== 'function') {
        return;
    }
    const url = URL.createObjectURL(blob);
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = filename;
    anchor.rel = 'noopener';
    anchor.style.display = 'none';
    document.body.appendChild(anchor);
    anchor.click();
    document.body.removeChild(anchor);
    setTimeout(() => {
        URL.revokeObjectURL(url);
    }, 1000);
}

async function registerBackgroundSync(tag: string): Promise<void> {
    if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) {
        return;
    }
    try {
        const reg = await navigator.serviceWorker.ready;
        const syncManager = (reg as ServiceWorkerRegistration & {
            sync?: { register: (syncTag: string) => Promise<void> };
        }).sync;
        if (syncManager && typeof syncManager.register === 'function') {
            await syncManager.register(tag);
        }
    } catch {
        // Background Sync is Chromium-only and optional.
    }
}

export function useOfflineQueue(options: UseOfflineQueueOptions = {}): UseOfflineQueueReturn {
    const dbName = options.dbName ?? OUTBOX_DB_NAME;
    const dbVersion = options.dbVersion ?? OUTBOX_DB_VERSION;
    const syncTag = options.syncTag ?? OUTBOX_SYNC_TAG;

    const items = shallowRef<OfflineQueueItem[]>([]);
    const replaying = shallowRef(false);
    const error = shallowRef<string | null>(null);

    let backoffTimer: ReturnType<typeof setTimeout> | null = null;
    let activeAbort: AbortController | null = null;
    let disposed = false;

    const pendingCount = computed<number>(
        () => items.value.filter((item) => PENDING_STATUSES.has(item.status)).length,
    );

    const authRequired = computed<boolean>(() =>
        items.value.some((item) => item.status === 'auth_required'),
    );

    function openDb() {
        return openOutboxDb({ dbName, dbVersion, indexedDb: options.indexedDb });
    }

    function clearBackoffTimer(): void {
        if (backoffTimer !== null) {
            clearTimeout(backoffTimer);
            backoffTimer = null;
        }
    }

    function scheduleNextBackoff(): void {
        clearBackoffTimer();
        if (disposed || options.autoReplay === false) {
            return;
        }
        let earliestMs: number | null = null;
        for (const item of items.value) {
            if (item.status !== 'retry_wait' || !item.nextAttemptAt) {
                continue;
            }
            const ts = Date.parse(item.nextAttemptAt);
            if (!Number.isNaN(ts) && (earliestMs === null || ts < earliestMs)) {
                earliestMs = ts;
            }
        }
        if (earliestMs === null) {
            return;
        }
        const delay = Math.max(500, earliestMs - Date.now());
        backoffTimer = setTimeout(() => {
            backoffTimer = null;
            void replayNow();
        }, delay);
    }

    async function refresh(): Promise<void> {
        let db: IDBDatabase | null = null;
        try {
            db = await openDb();
            await purgeSubmittedOlderThan(db);
            const list = await listOutboxItems(db, options.ownerKey);
            if (!disposed) {
                items.value = list;
                scheduleNextBackoff();
            }
        } catch (cause) {
            if (!disposed) {
                error.value =
                    cause instanceof Error ? cause.message : 'Unable to read offline outbox.';
            }
        } finally {
            db?.close();
        }
    }

    async function enqueue(input: OfflineEnqueueInput): Promise<OfflineQueueItem> {
        error.value = null;
        const db = await openDb();
        try {
            const existing = await listOutboxItems(db, input.ownerKey);
            const activeCount = existing.filter((row) => PENDING_STATUSES.has(row.status)).length;
            if (typeof input.maxQueued === 'number' && input.maxQueued > 0 && activeCount >= input.maxQueued) {
                throw new Error(`Offline queue limit reached (${input.maxQueued}).`);
            }

            const clientItemId = generateClientItemId();
            const nowIso = new Date().toISOString();
            const encryptAtRest = input.encryptAtRest !== false;
            const valuesCopy: Record<string, unknown> = { ...input.values };
            const fileIds: string[] = [];
            let totalBytes = 0;

            try {
                for (const entry of input.files ?? []) {
                    const bytes = await entry.file.arrayBuffer();
                    totalBytes += bytes.byteLength;
                    if (
                        typeof input.maxUploadBytes === 'number' &&
                        input.maxUploadBytes > 0 &&
                        totalBytes > input.maxUploadBytes
                    ) {
                        throw new Error('Queued attachments exceed the maximum allowed offline upload size.');
                    }

                    const localFileId = entry.localFileId ?? generateUlid();
                    const sha256 = await sha256Hex(bytes);
                    const fileRecord = await prepareFileRecordForStorage(
                        db,
                        input.ownerKey,
                        {
                            localFileId,
                            clientItemId,
                            formKey: input.formKey,
                            field: entry.field,
                            name: entry.file.name || 'upload.bin',
                            type: entry.file.type || 'application/octet-stream',
                            size: bytes.byteLength,
                            sha256,
                            uploadEndpoint: entry.uploadEndpoint,
                            bytes,
                            uploadedToken: null,
                        },
                        encryptAtRest,
                    );
                    await putOutboxFile(db, fileRecord);
                    fileIds.push(localFileId);
                    setNestedValue(valuesCopy, entry.field, buildOfflineFilePlaceholder(localFileId));
                }

                const rawItem: OfflineQueueItem = {
                    clientItemId,
                    formKey: input.formKey,
                    formLabel: input.formLabel,
                    ownerKey: input.ownerKey,
                    idempotencyKey: input.idempotencyKey ?? clientItemId,
                    contextToken: input.contextToken,
                    offlineUntil: input.offlineUntil,
                    formVersion: input.formVersion,
                    schemaHash: input.schemaHash,
                    values: valuesCopy,
                    fileIds,
                    status: 'queued',
                    attempts: 0,
                    nextAttemptAt: null,
                    lastError: null,
                    localReference: generateLocalReference(),
                    serverReference: null,
                    capturedAt: nowIso,
                    updatedAt: nowIso,
                    endpoint: input.endpoint,
                    sessionEndpoint: input.sessionEndpoint ?? options.sessionEndpoint,
                };

                const persisted = await encryptItemForStorage(db, rawItem, encryptAtRest);
                await putOutboxItem(db, persisted);
                await refresh();
                await registerBackgroundSync(syncTag);

                return {
                    ...persisted,
                    values: {},
                    contextToken: '',
                };
            } catch (cause) {
                if (fileIds.length > 0) {
                    await deleteOutboxFilesForItem(db, { clientItemId, fileIds }).catch(() => {
                        // Best-effort cleanup of orphaned attachment blobs.
                    });
                }
                throw cause;
            }
        } finally {
            db.close();
        }
    }

    async function replayNow(): Promise<OfflineReplayResult> {
        if (replaying.value) {
            return { replayed: 0, failed: 0, authRequired: false, skippedLocked: true };
        }

        if (activeAbort) {
            activeAbort.abort();
        }
        const controller = new AbortController();
        activeAbort = controller;

        replaying.value = true;
        error.value = null;

        try {
            const result = await replayOutbox({
                dbName,
                dbVersion,
                lockName: syncTag,
                sessionEndpoint: options.sessionEndpoint,
                ownerKey: options.ownerKey,
                backoffSeconds: options.backoffSeconds,
                fetchImpl: options.fetchImpl,
                indexedDb: options.indexedDb,
                signal: controller.signal,
                force: true,
                onEvent: (event) => {
                    options.onEvent?.(event);
                },
            });
            await refresh();
            return result;
        } finally {
            if (activeAbort === controller) {
                activeAbort = null;
            }
            if (!disposed) {
                replaying.value = false;
            }
        }
    }

    async function discard(clientItemId: string): Promise<void> {
        const db = await openDb();
        try {
            const item = await getOutboxItem(db, clientItemId);
            if (item) {
                await deleteOutboxFilesForItem(db, item);
            }
            await deleteOutboxItem(db, clientItemId);
            await refresh();
        } finally {
            db.close();
        }
    }

    async function exportItem(clientItemId: string): Promise<void> {
        const db = await openDb();
        try {
            const item = await getOutboxItem(db, clientItemId);
            if (!item) {
                return;
            }
            const decrypted = await decryptItemFromStorage(db, item);
            const values = decrypted?.values ?? {};
            const files: Array<{ record: OfflineFileRecord; bytes: ArrayBuffer }> = [];
            for (const fileId of item.fileIds) {
                const record = await getOutboxFile(db, fileId);
                if (!record) {
                    continue;
                }
                const bytes = await resolveStoredFileBytes(db, item.ownerKey, record);
                if (bytes) {
                    files.push({ record, bytes });
                }
            }
            const bundle = buildOutboxExportBundle(item, values, files);
            triggerDownload(bundle.blob, bundle.filename);
        } finally {
            db.close();
        }
    }

    async function openForEditing(clientItemId: string): Promise<Record<string, unknown> | null> {
        const db = await openDb();
        try {
            const item = await getOutboxItem(db, clientItemId);
            if (!item) {
                return null;
            }
            const decrypted = await decryptItemFromStorage(db, item);
            const values = decrypted?.values ?? {};
            options.onOpenForEditing?.(item, values);
            return values;
        } finally {
            db.close();
        }
    }

    async function resolveConflict(
        clientItemId: string,
        choices: Record<string, ConflictResolutionChoice>,
    ): Promise<boolean> {
        const db = await openDb();
        try {
            const item = await getOutboxItem(db, clientItemId);
            if (!item) {
                return false;
            }
            const decrypted = await decryptItemFromStorage(db, item);
            if (!decrypted) {
                error.value = 'Unable to decrypt queued submission for conflict resolution.';
                return false;
            }

            const nextValues: Record<string, unknown> = { ...decrypted.values };
            for (const conflict of item.lastError?.conflicts ?? []) {
                const choice = choices[conflict.path] ?? 'mine';
                if (choice === 'theirs') {
                    setNestedValue(nextValues, conflict.path, conflict.theirs);
                } else if (choice === 'base') {
                    setNestedValue(nextValues, conflict.path, conflict.base);
                } else {
                    setNestedValue(nextValues, conflict.path, conflict.mine);
                }
            }

            const updated = await encryptItemForStorage(
                db,
                {
                    ...item,
                    values: nextValues,
                    contextToken: decrypted.contextToken,
                    status: 'queued',
                    lastError: null,
                    nextAttemptAt: null,
                    updatedAt: new Date().toISOString(),
                },
                item.encrypted === true,
            );
            await putOutboxItem(db, updated);
            await refresh();
            return true;
        } finally {
            db.close();
        }
    }

    async function clearOwner(ownerKey?: string): Promise<number> {
        const targetOwner = ownerKey ?? options.ownerKey ?? '';
        const db = await openDb();
        try {
            const count = await clearOwnerOutbox(db, targetOwner);
            await refresh();
            return count;
        } finally {
            db.close();
        }
    }

    function handleOnline(): void {
        if (options.autoReplay !== false && pendingCount.value > 0) {
            void replayNow();
        }
    }

    function handleVisibilityChange(): void {
        if (
            typeof document !== 'undefined' &&
            !document.hidden &&
            options.autoReplay !== false &&
            pendingCount.value > 0
        ) {
            void replayNow();
        }
    }

    function handleServiceWorkerMessage(event: MessageEvent<unknown>): void {
        if (typeof window !== 'undefined' && event.origin && event.origin !== window.location.origin) {
            return;
        }
        const data = event.data as Partial<OfflineReplayEvent> | null;
        if (!data || typeof data.type !== 'string') {
            return;
        }
        if (data.type.startsWith('form-builder:')) {
            options.onEvent?.(data as OfflineReplayEvent);
            void refresh();
        }
    }

    onMounted(() => {
        void refresh().then(() => {
            if (!disposed && options.autoReplay !== false && pendingCount.value > 0) {
                void replayNow();
            }
        });
        if (typeof window !== 'undefined') {
            window.addEventListener('online', handleOnline);
        }
        if (typeof document !== 'undefined') {
            document.addEventListener('visibilitychange', handleVisibilityChange);
        }
        if (typeof navigator !== 'undefined' && 'serviceWorker' in navigator) {
            navigator.serviceWorker.addEventListener('message', handleServiceWorkerMessage);
        }
    });

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            clearBackoffTimer();
            if (activeAbort) {
                activeAbort.abort();
                activeAbort = null;
            }
            if (typeof window !== 'undefined') {
                window.removeEventListener('online', handleOnline);
            }
            if (typeof document !== 'undefined') {
                document.removeEventListener('visibilitychange', handleVisibilityChange);
            }
            if (typeof navigator !== 'undefined' && 'serviceWorker' in navigator) {
                navigator.serviceWorker.removeEventListener('message', handleServiceWorkerMessage);
            }
        });
    }

    return {
        items,
        pendingCount,
        replaying,
        authRequired,
        error,
        refresh,
        enqueue,
        replayNow,
        discard,
        exportItem,
        openForEditing,
        resolveConflict,
        clearOwner,
    };
}

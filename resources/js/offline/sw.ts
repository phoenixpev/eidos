import type { OfflineReplayEvent } from '../types/offline';
import { replayOutbox } from './replay';
import {
    DEFAULT_SESSION_ENDPOINT,
    isPlainSafeOriginUrl,
    OUTBOX_DB_NAME,
    OUTBOX_DB_VERSION,
    OUTBOX_SYNC_TAG,
} from './schema';

export interface SyncLikeEvent {
    tag?: string;
    waitUntil?: (promise: Promise<unknown>) => void;
}

export interface ExtendableMessageLikeEvent {
    data?: unknown;
    origin?: string;
    waitUntil?: (promise: Promise<unknown>) => void;
}

export interface WindowClientLike {
    url?: string;
    postMessage: (message: unknown) => void;
}

export interface CookieStoreLike {
    get: (name: string) => Promise<{ value?: string } | null | undefined>;
}

export interface ServiceWorkerOutboxScope {
    location?: { origin?: string };
    indexedDB?: IDBFactory;
    cookieStore?: CookieStoreLike;
    clients?: {
        matchAll: (options?: {
            type?: string;
            includeUncontrolled?: boolean;
        }) => Promise<readonly WindowClientLike[]>;
    };
    Notification?: { permission?: string };
    registration?: {
        showNotification?: (title: string, options?: { body?: string; tag?: string }) => Promise<void>;
    };
    addEventListener: (
        type: string,
        listener: (event: SyncLikeEvent & ExtendableMessageLikeEvent) => void,
    ) => void;
}

export interface RegisterFormBuilderOutboxOptions {
    dbName?: string;
    dbVersion?: number;
    syncTag?: string;
    sessionEndpoint?: string;
    allowedOrigin?: string;
    lockName?: string;
    notify?: boolean;
}

async function notifySameOriginClients(
    swScope: ServiceWorkerOutboxScope,
    allowedOrigin: string,
    message: OfflineReplayEvent,
): Promise<void> {
    if (!swScope.clients || typeof swScope.clients.matchAll !== 'function') {
        return;
    }
    try {
        const clients = await swScope.clients.matchAll({
            type: 'window',
            includeUncontrolled: false,
        });
        for (const client of clients) {
            if (
                typeof client.url === 'string' &&
                isPlainSafeOriginUrl(client.url, allowedOrigin) !== null
            ) {
                client.postMessage(message);
            }
        }
    } catch {
        // Best-effort broadcast only.
    }
}

async function readCookieStoreXsrf(swScope: ServiceWorkerOutboxScope): Promise<string | null> {
    if (!swScope.cookieStore || typeof swScope.cookieStore.get !== 'function') {
        return null;
    }
    try {
        const cookie = await swScope.cookieStore.get('XSRF-TOKEN');
        return cookie && typeof cookie.value === 'string' && cookie.value.length > 0
            ? decodeURIComponent(cookie.value)
            : null;
    } catch {
        return null;
    }
}

/**
 * Registers Background Sync and client-message triggers for offline outbox replay
 * inside a host Service Worker (`@eidos/laravel-forms/offline/sw`).
 */
export function registerFormBuilderOutbox(
    swScope: ServiceWorkerOutboxScope,
    options: RegisterFormBuilderOutboxOptions = {},
): { replayNow: () => Promise<void> } {
    const dbName = options.dbName ?? OUTBOX_DB_NAME;
    const dbVersion = options.dbVersion ?? OUTBOX_DB_VERSION;
    const syncTag = options.syncTag ?? OUTBOX_SYNC_TAG;
    const lockName = options.lockName ?? syncTag;
    const allowedOrigin = options.allowedOrigin ?? swScope.location?.origin ?? '';
    const sessionEndpoint = options.sessionEndpoint ?? DEFAULT_SESSION_ENDPOINT;
    const notifyEnabled = options.notify === true;

    async function replayNow(): Promise<void> {
        await replayOutbox({
            dbName,
            dbVersion,
            lockName,
            sessionEndpoint,
            allowedOrigin,
            indexedDb: swScope.indexedDB,
            readXsrfToken: () => readCookieStoreXsrf(swScope),
            onEvent: (event) => {
                void notifySameOriginClients(swScope, allowedOrigin, event);
                if (
                    notifyEnabled &&
                    event.type === 'form-builder:offline-replayed' &&
                    swScope.Notification?.permission === 'granted' &&
                    swScope.registration?.showNotification
                ) {
                    void swScope.registration.showNotification('Submission sent', {
                        body: event.serverReference
                            ? `Reference: ${event.serverReference}`
                            : 'Your queued form submission was sent.',
                        tag: `form-builder-outbox-${event.clientItemId ?? 'item'}`,
                    });
                }
            },
        });
    }

    swScope.addEventListener('sync', (event) => {
        if (event.tag === syncTag && typeof event.waitUntil === 'function') {
            event.waitUntil(replayNow());
        }
    });

    swScope.addEventListener('message', (event) => {
        if (!event.data || typeof event.data !== 'object') {
            return;
        }
        if (allowedOrigin.length === 0 || event.origin !== allowedOrigin) {
            return;
        }
        const payload = event.data as { type?: unknown };
        if (
            payload.type === 'form-builder:outbox-replay' &&
            typeof event.waitUntil === 'function'
        ) {
            event.waitUntil(replayNow());
        }
    });

    return { replayNow };
}

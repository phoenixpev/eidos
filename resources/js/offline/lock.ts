import { OUTBOX_SYNC_TAG } from './schema';

interface WebLockHandleLike {
    readonly name?: string;
}

interface WebLocksLike {
    request<T>(
        name: string,
        options: { ifAvailable?: boolean },
        callback: (lock: WebLockHandleLike | null) => Promise<T>,
    ): Promise<T>;
}

interface BroadcastElectionMessage {
    type: 'claim' | 'release';
    tabId: string;
    ts: number;
}

const ELECTION_WAIT_MS = 120;
const FALLBACK_LEASE_TTL_MS = 60_000;

let fallbackLocalBusy = false;

function createTabId(): string {
    const cryptoApi = typeof globalThis !== 'undefined' ? globalThis.crypto : undefined;
    if (cryptoApi && typeof cryptoApi.randomUUID === 'function') {
        return cryptoApi.randomUUID();
    }
    return `tab-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
}

function getWebLocks(): WebLocksLike | null {
    if (typeof globalThis === 'undefined') {
        return null;
    }
    const nav = globalThis.navigator as (Navigator & { locks?: WebLocksLike }) | undefined;
    if (nav?.locks && typeof nav.locks.request === 'function') {
        return nav.locks;
    }
    return null;
}

/**
 * Coordinates exclusive cross-tab/Service Worker outbox replay using Web Locks API,
 * falling back to BroadcastChannel leader election when Web Locks is unavailable.
 */
export async function withOutboxReplayLock(
    lockName: string,
    task: () => Promise<void>,
): Promise<boolean> {
    const effectiveName = lockName.trim().length > 0 ? lockName.trim() : OUTBOX_SYNC_TAG;
    const locks = getWebLocks();

    if (locks) {
        let acquired = false;
        await locks.request(effectiveName, { ifAvailable: true }, async (lock) => {
            if (!lock) {
                return;
            }
            acquired = true;
            await task();
        });
        return acquired;
    }

    if (fallbackLocalBusy) {
        return false;
    }

    if (typeof BroadcastChannel === 'undefined') {
        fallbackLocalBusy = true;
        try {
            await task();
            return true;
        } finally {
            fallbackLocalBusy = false;
        }
    }

    const tabId = createTabId();
    const myTs = Date.now();
    const channel = new BroadcastChannel(`fb-outbox-lock:${effectiveName}`);
    let lostElection = false;

    const handleMessage = (event: MessageEvent<unknown>): void => {
        const data = event.data as Partial<BroadcastElectionMessage> | null;
        if (!data || typeof data !== 'object' || data.tabId === tabId) {
            return;
        }
        if (data.type === 'claim' && typeof data.ts === 'number') {
            if (Date.now() - data.ts > FALLBACK_LEASE_TTL_MS) {
                return;
            }
            const peerWins =
                data.ts < myTs || (data.ts === myTs && String(data.tabId) < tabId);
            if (peerWins) {
                lostElection = true;
            }
        }
    };

    channel.addEventListener('message', handleMessage);

    try {
        channel.postMessage({ type: 'claim', tabId, ts: myTs } satisfies BroadcastElectionMessage);
        await new Promise<void>((resolve) => {
            setTimeout(resolve, ELECTION_WAIT_MS);
        });

        if (lostElection || fallbackLocalBusy) {
            return false;
        }

        fallbackLocalBusy = true;
        try {
            await task();
            return true;
        } finally {
            fallbackLocalBusy = false;
            try {
                channel.postMessage({
                    type: 'release',
                    tabId,
                    ts: Date.now(),
                } satisfies BroadcastElectionMessage);
            } catch {
                // Channel may already be closed.
            }
        }
    } finally {
        channel.removeEventListener('message', handleMessage);
        channel.close();
    }
}

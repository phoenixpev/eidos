import { getCurrentScope, onMounted, onScopeDispose, shallowRef, type Ref } from 'vue';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import { DEFAULT_SESSION_ENDPOINT } from '../offline/schema';

interface NetworkInformationLike {
    effectiveType?: string;
    addEventListener?: (type: string, listener: () => void) => void;
    removeEventListener?: (type: string, listener: () => void) => void;
}

export interface UseNetworkStatusOptions {
    sessionEndpoint?: string;
    probeTimeoutMs?: number;
    probeOnMount?: boolean;
    fetchImpl?: typeof fetch;
}

export interface UseNetworkStatusReturn {
    online: Readonly<Ref<boolean>>;
    effectiveType: Readonly<Ref<string | null>>;
    lastChangedAt: Readonly<Ref<string | null>>;
    checkNow: () => Promise<boolean>;
}

const DEFAULT_PROBE_TIMEOUT_MS = 8_000;

function readNavigatorOnline(): boolean {
    if (typeof navigator === 'undefined' || typeof navigator.onLine !== 'boolean') {
        return true;
    }
    return navigator.onLine;
}

function readNetworkConnection(): NetworkInformationLike | null {
    if (typeof navigator === 'undefined') {
        return null;
    }
    const nav = navigator as Navigator & { connection?: NetworkInformationLike };
    return nav.connection ?? null;
}

/**
 * Tracks connectivity without blindly trusting `navigator.onLine === true`:
 * treats `navigator.onLine === false` OR a failed/timed-out session probe as offline.
 */
export function useNetworkStatus(
    options: UseNetworkStatusOptions = {},
): UseNetworkStatusReturn {
    const sessionEndpoint = options.sessionEndpoint ?? DEFAULT_SESSION_ENDPOINT;
    const probeTimeoutMs = options.probeTimeoutMs ?? DEFAULT_PROBE_TIMEOUT_MS;
    const doFetch: typeof fetch = options.fetchImpl ?? fetch;

    const online = shallowRef<boolean>(readNavigatorOnline());
    const effectiveType = shallowRef<string | null>(readNetworkConnection()?.effectiveType ?? null);
    const lastChangedAt = shallowRef<string | null>(null);

    let activeProbeAbort: AbortController | null = null;
    let probeTimeout: ReturnType<typeof setTimeout> | null = null;
    let disposed = false;

    function setOnline(next: boolean): void {
        if (online.value !== next) {
            online.value = next;
            lastChangedAt.value = new Date().toISOString();
        }
    }

    function clearProbeTimeout(): void {
        if (probeTimeout !== null) {
            clearTimeout(probeTimeout);
            probeTimeout = null;
        }
    }

    async function checkNow(): Promise<boolean> {
        if (!readNavigatorOnline()) {
            setOnline(false);
            return false;
        }

        const safeUrl = sanitizeSameOriginUrl(sessionEndpoint);
        if (!safeUrl) {
            return online.value;
        }

        if (activeProbeAbort) {
            activeProbeAbort.abort();
        }
        clearProbeTimeout();

        const controller = new AbortController();
        activeProbeAbort = controller;

        let timedOut = false;
        probeTimeout = setTimeout(() => {
            timedOut = true;
            controller.abort();
        }, probeTimeoutMs);

        try {
            await doFetch(safeUrl, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            if (!disposed) {
                // Any HTTP response (even 401/419) proves network reachability to the origin.
                setOnline(true);
            }
            return true;
        } catch (cause) {
            if (disposed) {
                return online.value;
            }
            if (timedOut || cause instanceof TypeError) {
                setOnline(false);
                return false;
            }
            return online.value;
        } finally {
            clearProbeTimeout();
            if (activeProbeAbort === controller) {
                activeProbeAbort = null;
            }
        }
    }

    function handleOnline(): void {
        void checkNow();
    }

    function handleOffline(): void {
        if (activeProbeAbort) {
            activeProbeAbort.abort();
            activeProbeAbort = null;
        }
        clearProbeTimeout();
        setOnline(false);
    }

    function handleConnectionChange(): void {
        effectiveType.value = readNetworkConnection()?.effectiveType ?? null;
    }

    onMounted(() => {
        if (typeof window !== 'undefined') {
            window.addEventListener('online', handleOnline);
            window.addEventListener('offline', handleOffline);
        }
        const conn = readNetworkConnection();
        conn?.addEventListener?.('change', handleConnectionChange);

        if (options.probeOnMount !== false) {
            void checkNow();
        }
    });

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            clearProbeTimeout();
            if (activeProbeAbort) {
                activeProbeAbort.abort();
                activeProbeAbort = null;
            }
            if (typeof window !== 'undefined') {
                window.removeEventListener('online', handleOnline);
                window.removeEventListener('offline', handleOffline);
            }
            const conn = readNetworkConnection();
            conn?.removeEventListener?.('change', handleConnectionChange);
        });
    }

    return {
        online,
        effectiveType,
        lastChangedAt,
        checkNow,
    };
}

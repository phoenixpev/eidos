import type {
    BotClientDriver,
    BotDetectorDescriptor,
    BotDetectorPayload,
    BotDriverContext,
    HoneypotDescriptor,
} from '../../composables/useBotDetection';

const DEFAULT_POW_TIMEOUT_MS = 4_000;
const MAX_POW_DIFFICULTY = 20;
const CHUNK_ITERATIONS = 256;

export interface ComputeHoneypotProofOptions {
    timeoutMs?: number;
    signal?: AbortSignal;
}

export interface HoneypotDriverInstance extends BotClientDriver {
    setValue: (value: string) => void;
}

function isHoneypotDescriptor(descriptor: BotDetectorDescriptor): descriptor is HoneypotDescriptor {
    return (
        descriptor.driver === 'honeypot' &&
        typeof Reflect.get(descriptor, 'nonce') === 'string' &&
        typeof Reflect.get(descriptor, 'fieldName') === 'string'
    );
}

/**
 * Returns `true` when the first `difficulty` bits of `bytes` are all zero.
 */
export function hasLeadingZeroBits(bytes: Uint8Array, difficulty: number): boolean {
    if (difficulty <= 0) {
        return true;
    }
    const fullBytes = Math.floor(difficulty / 8);
    const remainingBits = difficulty % 8;

    for (let i = 0; i < fullBytes; i += 1) {
        const byte = bytes[i];
        if (byte === undefined || byte !== 0) {
            return false;
        }
    }

    if (remainingBits > 0) {
        const partial = bytes[fullBytes];
        if (partial === undefined) {
            return false;
        }
        const mask = 0xff << (8 - remainingBits);
        if ((partial & mask) !== 0) {
            return false;
        }
    }

    return true;
}

function yieldToIdle(signal?: AbortSignal): Promise<void> {
    if (signal?.aborted) {
        return Promise.resolve();
    }

    return new Promise((resolve) => {
        let done = false;
        let timeoutId: ReturnType<typeof setTimeout> | null = null;
        let idleId: number | null = null;

        const finish = (): void => {
            if (done) {
                return;
            }
            done = true;
            if (timeoutId !== null) {
                clearTimeout(timeoutId);
                timeoutId = null;
            }
            if (idleId !== null && typeof window !== 'undefined' && typeof window.cancelIdleCallback === 'function') {
                window.cancelIdleCallback(idleId);
                idleId = null;
            }
            signal?.removeEventListener('abort', finish);
            resolve();
        };

        signal?.addEventListener('abort', finish, { once: true });

        if (typeof window !== 'undefined' && typeof window.requestIdleCallback === 'function') {
            idleId = window.requestIdleCallback(finish, { timeout: 50 });
        } else {
            timeoutId = setTimeout(finish, 0);
        }
    });
}

/**
 * Computes the client-side honeypot proof.
 * - `difficulty === 0`: echoes the nonce (set by JavaScript only, never present in SSR HTML).
 * - `difficulty > 0`: finds the smallest integer `c >= 0` such that SHA-256(`nonce:c`) has
 *   `difficulty` leading zero bits, yielding cooperatively between chunks and aborting after 4 s.
 */
export async function computeHoneypotProof(
    nonce: string,
    difficulty: number,
    options: ComputeHoneypotProofOptions = {},
): Promise<string | null> {
    if (typeof window === 'undefined' || nonce.length === 0) {
        return null;
    }

    const clampedDifficulty = Math.min(
        MAX_POW_DIFFICULTY,
        Math.max(0, Math.floor(Number.isFinite(difficulty) ? difficulty : 0)),
    );

    if (clampedDifficulty === 0) {
        return nonce;
    }

    const subtle = globalThis.crypto?.subtle;
    if (!subtle || typeof TextEncoder === 'undefined') {
        return null;
    }

    const timeoutMs =
        typeof options.timeoutMs === 'number' && Number.isFinite(options.timeoutMs) && options.timeoutMs > 0
            ? options.timeoutMs
            : DEFAULT_POW_TIMEOUT_MS;
    const deadline = Date.now() + timeoutMs;
    const encoder = new TextEncoder();

    let counter = 0;
    while (!options.signal?.aborted && Date.now() < deadline) {
        const chunkEnd = counter + CHUNK_ITERATIONS;
        while (counter < chunkEnd) {
            if (options.signal?.aborted || Date.now() >= deadline) {
                return null;
            }
            const input = encoder.encode(`${nonce}:${counter}`);
            const digest = await subtle.digest('SHA-256', input);
            if (hasLeadingZeroBits(new Uint8Array(digest), clampedDifficulty)) {
                return String(counter);
            }
            counter += 1;
        }
        await yieldToIdle(options.signal);
    }

    return null;
}

export function createHoneypotDriver(): HoneypotDriverInstance {
    let nonce = '';
    let jsProofEnabled = true;
    let difficulty = 0;
    let value = '';
    let proofPromise: Promise<string | null> | null = null;
    let cachedProof: string | null = null;
    let abortController: AbortController | null = null;

    function startProofComputation(): Promise<string | null> {
        if (!jsProofEnabled || typeof window === 'undefined' || nonce.length === 0) {
            return Promise.resolve(null);
        }
        if (cachedProof !== null) {
            return Promise.resolve(cachedProof);
        }
        if (proofPromise !== null) {
            return proofPromise;
        }

        const controller = new AbortController();
        abortController = controller;
        const currentNonce = nonce;
        const task = computeHoneypotProof(currentNonce, difficulty, {
            timeoutMs: DEFAULT_POW_TIMEOUT_MS,
            signal: controller.signal,
        }).then((result) => {
            if (abortController === controller && nonce === currentNonce) {
                cachedProof = result;
            }
            return result;
        });
        proofPromise = task;
        return task;
    }

    return {
        setValue(nextValue: string): void {
            value = nextValue;
        },

        async load(descriptor: BotDetectorDescriptor, ctx: BotDriverContext): Promise<void> {
            if (!isHoneypotDescriptor(descriptor)) {
                ctx.onStatus('error');
                return;
            }

            const nonceChanged = descriptor.nonce !== nonce;
            nonce = descriptor.nonce;
            jsProofEnabled = descriptor.jsProof?.enabled !== false;
            difficulty = descriptor.jsProof?.difficulty ?? 0;

            if (nonceChanged) {
                abortController?.abort();
                abortController = null;
                proofPromise = null;
                cachedProof = null;
            }

            ctx.onStatus('ready');
            void startProofComputation();
        },

        async payload(): Promise<BotDetectorPayload> {
            const proof = jsProofEnabled ? await startProofComputation() : null;
            return {
                driver: 'honeypot',
                value,
                nonce,
                proof,
            };
        },

        reset(): void {
            value = '';
        },

        destroy(): void {
            abortController?.abort();
            abortController = null;
            proofPromise = null;
            cachedProof = null;
        },
    };
}

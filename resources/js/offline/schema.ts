export const OUTBOX_DB_NAME = 'eidos_form_builder_autosave' as const;
export const OUTBOX_DB_VERSION = 2 as const;
export const OUTBOX_SYNC_TAG = 'form-builder-outbox' as const;

export const AUTOSAVE_STORE_NAME = 'autosaves' as const;
export const OUTBOX_STORE_NAME = 'outbox' as const;
export const OUTBOX_FILES_STORE_NAME = 'outbox_files' as const;
export const KEYS_STORE_NAME = 'keys' as const;

export const OFFLINE_FILE_PREFIX = 'offline-file:' as const;
export const OFFLINE_REPLAY_HEADER = 'X-Form-Builder-Offline-Replay' as const;
export const SUBMITTED_RETENTION_MS = 7 * 24 * 60 * 60 * 1000;
export const DEFAULT_SESSION_ENDPOINT = '/_form-builder/session' as const;
export const DEFAULT_REPLAY_BACKOFF_SECONDS: readonly number[] = [5, 15, 60, 300, 900];

const CROCKFORD_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
const CLIENT_ITEM_ID_RE = /^client:[0-7][0-9A-HJKMNP-TV-Z]{25}$/;

let lastUlidTimestamp = 0;
const lastUlidRandom = new Uint8Array(10);

function fillRandomBytes(target: Uint8Array): void {
    const cryptoApi = typeof globalThis !== 'undefined' ? globalThis.crypto : undefined;
    if (cryptoApi && typeof cryptoApi.getRandomValues === 'function') {
        cryptoApi.getRandomValues(target);
        return;
    }
    for (let i = 0; i < target.length; i += 1) {
        target[i] = Math.floor(Math.random() * 256);
    }
}

function encodeCrockfordTime(timestampMs: number): string {
    let value = Math.max(0, Math.floor(timestampMs));
    let out = '';
    for (let i = 0; i < 10; i += 1) {
        const mod = value % 32;
        out = CROCKFORD_ALPHABET[mod] + out;
        value = Math.floor(value / 32);
    }
    return out;
}

function encodeCrockfordRandom(bytes: Uint8Array): string {
    // Encode 80 random bits into 16 Crockford base32 characters.
    let bitBuffer = 0;
    let bitCount = 0;
    let out = '';
    for (let i = 0; i < bytes.length; i += 1) {
        bitBuffer = (bitBuffer << 8) | (bytes[i] ?? 0);
        bitCount += 8;
        while (bitCount >= 5) {
            bitCount -= 5;
            const index = (bitBuffer >>> bitCount) & 31;
            out += CROCKFORD_ALPHABET[index] ?? '0';
        }
    }
    if (bitCount > 0) {
        const index = (bitBuffer << (5 - bitCount)) & 31;
        out += CROCKFORD_ALPHABET[index] ?? '0';
    }
    return out.slice(0, 16);
}

/**
 * Generates a monotonic ULID string (26 Crockford base32 chars).
 */
export function generateUlid(nowMs: number = Date.now()): string {
    if (nowMs <= lastUlidTimestamp) {
        // Increment previous 80-bit random value monotonically.
        for (let i = lastUlidRandom.length - 1; i >= 0; i -= 1) {
            const current = lastUlidRandom[i] ?? 0;
            if (current < 255) {
                lastUlidRandom[i] = current + 1;
                break;
            }
            lastUlidRandom[i] = 0;
        }
    } else {
        lastUlidTimestamp = nowMs;
        fillRandomBytes(lastUlidRandom);
    }

    return `${encodeCrockfordTime(lastUlidTimestamp)}${encodeCrockfordRandom(lastUlidRandom)}`;
}

/**
 * Generates a server-compatible offline client item identifier (`client:{ULID}`).
 */
export function generateClientItemId(nowMs: number = Date.now()): string {
    return `client:${generateUlid(nowMs)}`;
}

export function isValidClientItemId(value: string): boolean {
    return CLIENT_ITEM_ID_RE.test(value);
}

/**
 * Generates a short human-readable local receipt reference (e.g. `LOCAL-7F3K`).
 */
export function generateLocalReference(): string {
    const bytes = new Uint8Array(4);
    fillRandomBytes(bytes);
    let suffix = '';
    for (let i = 0; i < 4; i += 1) {
        const idx = (bytes[i] ?? 0) % CROCKFORD_ALPHABET.length;
        suffix += CROCKFORD_ALPHABET[idx] ?? '0';
    }
    return `LOCAL-${suffix}`;
}

export function buildOfflineFilePlaceholder(localFileId: string): string {
    return `${OFFLINE_FILE_PREFIX}${localFileId}`;
}

/**
 * Recursively replaces `offline-file:{localFileId}` placeholders with uploaded `tmp_` tokens.
 */
export function replaceOfflineFilePlaceholder(
    value: unknown,
    placeholder: string,
    token: string,
): unknown {
    if (value === placeholder) {
        return token;
    }

    if (Array.isArray(value)) {
        return value.map((entry) => replaceOfflineFilePlaceholder(entry, placeholder, token));
    }

    if (value !== null && typeof value === 'object') {
        const source = value as Record<string, unknown>;
        const next: Record<string, unknown> = {};
        for (const [key, entry] of Object.entries(source)) {
            if (key === '__proto__' || key === 'constructor' || key === 'prototype') {
                continue;
            }
            next[key] = replaceOfflineFilePlaceholder(entry, placeholder, token);
        }
        return next;
    }

    return value;
}

export function isPlainSafeOriginUrl(rawUrl: string | null | undefined, allowedOrigin?: string): string | null {
    if (typeof rawUrl !== 'string') {
        return null;
    }
    const trimmed = rawUrl.trim();
    if (trimmed.length === 0) {
        return null;
    }

    const fallbackOrigin =
        typeof allowedOrigin === 'string' && allowedOrigin.trim().length > 0
            ? allowedOrigin.trim()
            : typeof globalThis !== 'undefined' &&
                typeof (globalThis as { location?: { origin?: string } }).location?.origin === 'string'
              ? (globalThis as { location?: { origin?: string } }).location?.origin ?? ''
              : '';

    if (fallbackOrigin.length === 0 || fallbackOrigin === 'null') {
        return null;
    }

    try {
        const expected = new URL(fallbackOrigin);
        if (expected.protocol !== 'https:' && expected.protocol !== 'http:') {
            return null;
        }
        const parsed = new URL(trimmed, expected.origin);
        if (parsed.protocol !== 'https:' && parsed.protocol !== 'http:') {
            return null;
        }
        if (parsed.username !== '' || parsed.password !== '') {
            return null;
        }
        if (parsed.origin !== expected.origin) {
            return null;
        }
        return parsed.toString();
    } catch {
        return null;
    }
}

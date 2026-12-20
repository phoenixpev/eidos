import { isPlainObject } from '../engine/path';
import type { AutosaveDriver, AutosaveSaveResult, AutosaveStoredEntry } from '../types';

const STORAGE_PREFIX = 'fb:autosave:';

function getStorage(storageType: 'local' | 'session'): Storage | null {
    if (typeof window === 'undefined') {
        return null;
    }
    try {
        return storageType === 'local' ? window.localStorage : window.sessionStorage;
    } catch {
        return null;
    }
}

function buildKey(formId: string): string {
    return `${STORAGE_PREFIX}${formId}`;
}

function isValidStoredEntry(value: unknown): value is AutosaveStoredEntry {
    if (!isPlainObject(value)) {
        return false;
    }
    return (
        typeof value.savedAt === 'string' &&
        typeof value.version === 'number' &&
        isPlainObject(value.values) &&
        (value.lastActiveStep === null ||
            value.lastActiveStep === undefined ||
            typeof value.lastActiveStep === 'string')
    );
}

function isExpired(savedAt: string, ttlHours: number): boolean {
    if (ttlHours <= 0) {
        return false;
    }
    const parsedTime = Date.parse(savedAt);
    if (Number.isNaN(parsedTime)) {
        return true;
    }
    return Date.now() - parsedTime > ttlHours * 3600_000;
}

function safeRemove(storage: Storage, key: string): void {
    try {
        storage.removeItem(key);
    } catch {
        // Ignore storage removal errors in restricted environments
    }
}

function isQuotaExceededError(error: unknown): boolean {
    if (typeof error !== 'object' || error === null) {
        return false;
    }
    const name = 'name' in error && typeof error.name === 'string' ? error.name : '';
    return name === 'QuotaExceededError' || name === 'NS_ERROR_DOM_QUOTA_REACHED';
}

export function createStorageAutosaveDriver(storageType: 'local' | 'session'): AutosaveDriver {
    let quotaPaused = false;

    return {
        async save(entry, ctx): Promise<AutosaveSaveResult | null> {
            if (quotaPaused) {
                return null;
            }
            const storage = getStorage(storageType);
            if (!storage) {
                return null;
            }

            const key = buildKey(ctx.formId);
            const payload: AutosaveStoredEntry = {
                savedAt: entry.savedAt,
                version: entry.version,
                lastActiveStep: entry.lastActiveStep ?? null,
                clientTabId: entry.clientTabId ?? ctx.clientTabId,
                values: entry.values,
            };

            try {
                storage.setItem(key, JSON.stringify(payload));
            } catch (error) {
                if (isQuotaExceededError(error)) {
                    quotaPaused = true;
                    return null;
                }
                throw error;
            }
            return {
                savedAt: payload.savedAt,
                version: payload.version,
            };
        },

        async load(ctx): Promise<AutosaveStoredEntry | null> {
            const storage = getStorage(storageType);
            if (!storage) {
                return null;
            }

            const key = buildKey(ctx.formId);
            let raw: string | null = null;
            try {
                raw = storage.getItem(key);
            } catch (error) {
                throw error instanceof Error
                    ? error
                    : new Error('Unable to read autosave storage.');
            }

            if (!raw) {
                return null;
            }

            let parsed: unknown;
            try {
                parsed = JSON.parse(raw);
            } catch {
                safeRemove(storage, key);
                return null;
            }

            if (!isValidStoredEntry(parsed)) {
                safeRemove(storage, key);
                return null;
            }

            if (isExpired(parsed.savedAt, ctx.ttlHours)) {
                safeRemove(storage, key);
                return null;
            }

            return {
                savedAt: parsed.savedAt,
                version: parsed.version,
                lastActiveStep: parsed.lastActiveStep ?? null,
                clientTabId: parsed.clientTabId,
                values: parsed.values,
            };
        },

        async clear(ctx): Promise<void> {
            quotaPaused = false;
            const storage = getStorage(storageType);
            if (!storage) {
                return;
            }
            safeRemove(storage, buildKey(ctx.formId));
        },
    };
}

export const localStorageAutosaveDriver: AutosaveDriver = createStorageAutosaveDriver('local');
export const sessionStorageAutosaveDriver: AutosaveDriver = createStorageAutosaveDriver('session');

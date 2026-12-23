import { formFetch } from '../engine/http';
import type { AutosaveDriver, AutosaveSaveResult } from '../types';

interface ServerAutosaveResponse {
    savedAt?: string;
    version?: number;
}

export function createServerAutosaveDriver(): AutosaveDriver {
    return {
        async save(entry, ctx): Promise<AutosaveSaveResult | null> {
            if (!ctx.endpoint) {
                return null;
            }

            const response = await formFetch<ServerAutosaveResponse | undefined>(ctx.endpoint, {
                method: 'POST',
                contextToken: ctx.contextToken,
                botClearance: ctx.botClearance ?? null,
                signal: ctx.signal,
                body: {
                    contextToken: ctx.contextToken,
                    lastActiveStep: entry.lastActiveStep,
                    clientTabId: entry.clientTabId ?? ctx.clientTabId,
                    values: entry.values,
                    ...(entry.meta && Object.keys(entry.meta).length > 0
                        ? { meta: entry.meta }
                        : {}),
                },
            });

            if (!response || typeof response.savedAt !== 'string') {
                return null;
            }

            return {
                savedAt: response.savedAt,
                version: typeof response.version === 'number' ? response.version : entry.version,
            };
        },

        async load(): Promise<null> {
            // Server-side pending autosave is delivered via `schema.autosave.pendingRestore`.
            return null;
        },

        async clear(ctx): Promise<void> {
            if (!ctx.endpoint) {
                return;
            }

            await formFetch<void>(ctx.endpoint, {
                method: 'DELETE',
                contextToken: ctx.contextToken,
                signal: ctx.signal,
                body: {
                    contextToken: ctx.contextToken,
                },
            });
        },
    };
}

export const serverAutosaveDriver: AutosaveDriver = createServerAutosaveDriver();

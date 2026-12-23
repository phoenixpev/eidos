import {
    DEFAULT_VALIDATION_DEBOUNCE_MS,
    createValidationCoalescer as createCoreValidationCoalescer,
    type ValidationCoalescer,
} from '@eidos/form-builder-core';
import { isAbortError } from './http';

export { DEFAULT_VALIDATION_DEBOUNCE_MS, type ValidationCoalescer };

export interface ValidationCoalescerOptions {
    execute: (paths: string[], signal: AbortSignal) => Promise<unknown> | unknown;
    debounceMs?: number;
    onError?: (error: unknown, paths: string[]) => void;
}

export function createValidationCoalescer(
    options: ValidationCoalescerOptions,
): ValidationCoalescer {
    return createCoreValidationCoalescer<AbortSignal, ReturnType<typeof setTimeout>>({
        execute: options.execute,
        debounceMs: options.debounceMs,
        onError: options.onError,
        createAbortController: () => new AbortController(),
        timers: {
            setTimeout: (cb, ms) => globalThis.setTimeout(cb, ms),
            clearTimeout: (handle) => {
                globalThis.clearTimeout(handle);
            },
        },
        isAbortError,
    });
}

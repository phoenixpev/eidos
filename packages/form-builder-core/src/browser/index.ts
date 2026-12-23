/**
 * Browser/DOM-only helpers for @eidos/form-builder-core/browser.
 * Typechecked via tsconfig.browser.json (`lib: ["ES2022", "DOM", "DOM.Iterable"]`).
 */

export function isAbortError(error: unknown): boolean {
    if (typeof error !== 'object' || error === null) {
        return false;
    }
    const maybe = error as { name?: unknown; code?: unknown };
    return maybe.name === 'AbortError' || maybe.code === 'ABORT_ERR';
}

export function createBrowserAbortController(): AbortController {
    return new AbortController();
}

export function createBrowserTimers(): {
    setTimeout: (cb: () => void, ms: number) => ReturnType<typeof globalThis.setTimeout>;
    clearTimeout: (handle: ReturnType<typeof globalThis.setTimeout>) => void;
} {
    return {
        setTimeout: (cb, ms) => window.setTimeout(cb, ms) as unknown as ReturnType<typeof globalThis.setTimeout>,
        clearTimeout: (handle) => {
            window.clearTimeout(handle as unknown as number);
        },
    };
}

export function readBrowserVisibilityState(): 'visible' | 'hidden' | 'unknown' {
    if (typeof document === 'undefined') {
        return 'unknown';
    }
    return document.visibilityState === 'hidden' ? 'hidden' : 'visible';
}

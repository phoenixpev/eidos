import type { ApiErrorPayload } from '../types';

export class FormHttpError extends Error {
    public readonly status: number;
    public readonly code: string | null;
    public readonly payload: unknown;

    constructor(message: string, status: number, code: string | null = null, payload: unknown = null) {
        super(message);
        this.name = 'FormHttpError';
        this.status = status;
        this.code = code;
        this.payload = payload;
    }
}

export const DEFAULT_FETCH_TIMEOUT_MS = 15_000;

export function isAbortError(err: unknown): boolean {
    return (
        (typeof DOMException !== 'undefined' &&
            err instanceof DOMException &&
            err.name === 'AbortError') ||
        (err instanceof Error && err.name === 'AbortError')
    );
}

function createTimeoutError(timeoutMs: number): Error {
    const message = `Request timed out after ${timeoutMs} ms.`;
    if (typeof DOMException !== 'undefined') {
        return new DOMException(message, 'TimeoutError');
    }
    const err = new Error(message);
    err.name = 'TimeoutError';
    return err;
}

export interface FormFetchOptions {
    method?: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';
    body?: unknown;
    contextToken?: string | null;
    headers?: Record<string, string>;
    signal?: AbortSignal;
    timeoutMs?: number;
}

function readCookie(name: string): string | null {
    if (typeof document === 'undefined' || !document.cookie) {
        return null;
    }
    const prefix = `${name}=`;
    const parts = document.cookie.split(';');
    for (const raw of parts) {
        const cookie = raw.trim();
        if (cookie.startsWith(prefix)) {
            try {
                return decodeURIComponent(cookie.slice(prefix.length));
            } catch {
                return cookie.slice(prefix.length);
            }
        }
    }
    return null;
}

export function getCsrfHeaders(): Record<string, string> {
    const xsrf = readCookie('XSRF-TOKEN');
    if (xsrf) {
        return { 'X-XSRF-TOKEN': xsrf };
    }
    if (typeof document !== 'undefined') {
        const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
        if (meta?.content) {
            return { 'X-CSRF-TOKEN': meta.content };
        }
    }
    return {};
}

export function getFormHeaders(
    contextToken?: string | null,
    extra?: Record<string, string>,
): Record<string, string> {
    return {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...getCsrfHeaders(),
        ...(contextToken ? { 'X-Form-Context-Token': contextToken } : {}),
        ...(extra ?? {}),
    };
}

function parseErrorPayload(payload: unknown, fallbackStatus: number): { error: string | null; message: string } {
    if (typeof payload === 'object' && payload !== null) {
        const record = payload as Partial<ApiErrorPayload>;
        const message =
            typeof record.message === 'string' && record.message.trim().length > 0
                ? record.message
                : `Request failed with status ${fallbackStatus}.`;
        const error = typeof record.error === 'string' ? record.error : null;
        return { error, message };
    }
    return {
        error: null,
        message: `Request failed with status ${fallbackStatus}.`,
    };
}

export async function formFetch<T = unknown>(
    url: string,
    options: FormFetchOptions = {},
): Promise<T> {
    const method = options.method ?? 'GET';
    const isFormData = typeof FormData !== 'undefined' && options.body instanceof FormData;
    const headers = getFormHeaders(options.contextToken, options.headers);

    let body: BodyInit | undefined;
    if (options.body !== undefined && method !== 'GET') {
        if (isFormData) {
            body = options.body as FormData;
        } else if (typeof options.body === 'string') {
            headers['Content-Type'] = headers['Content-Type'] ?? 'application/json';
            body = options.body;
        } else {
            headers['Content-Type'] = headers['Content-Type'] ?? 'application/json';
            body = JSON.stringify(options.body);
        }
    }

    const timeoutMs = options.timeoutMs ?? DEFAULT_FETCH_TIMEOUT_MS;
    const shouldTimeout = Number.isFinite(timeoutMs) && timeoutMs > 0;
    const controller = new AbortController();
    let timeoutId: ReturnType<typeof setTimeout> | null = null;
    let onCallerAbort: (() => void) | null = null;

    if (options.signal) {
        if (options.signal.aborted) {
            controller.abort(options.signal.reason);
        } else {
            onCallerAbort = () => {
                controller.abort(options.signal?.reason);
            };
            options.signal.addEventListener('abort', onCallerAbort, { once: true });
        }
    }

    if (shouldTimeout && !controller.signal.aborted) {
        timeoutId = setTimeout(() => {
            controller.abort(createTimeoutError(timeoutMs));
        }, timeoutMs);
    }

    let response: Response;
    try {
        response = await fetch(url, {
            method,
            headers,
            body,
            credentials: 'same-origin',
            signal: controller.signal,
        });
    } finally {
        if (timeoutId !== null) {
            clearTimeout(timeoutId);
            timeoutId = null;
        }
        if (options.signal && onCallerAbort) {
            options.signal.removeEventListener('abort', onCallerAbort);
            onCallerAbort = null;
        }
    }

    if (response.status === 204) {
        return undefined as T;
    }

    const contentType = response.headers.get('content-type') ?? '';
    let parsed: unknown = null;

    if (contentType.includes('application/json')) {
        try {
            parsed = await response.json();
        } catch {
            parsed = null;
        }
    } else {
        try {
            const text = await response.text();
            parsed = text ? { message: text } : null;
        } catch {
            parsed = null;
        }
    }

    if (!response.ok) {
        const { error, message } = parseErrorPayload(parsed, response.status);
        throw new FormHttpError(message, response.status, error, parsed);
    }

    return parsed as T;
}

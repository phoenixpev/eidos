import type {
    ActionableErrorAction,
    ActionableErrorMethod,
    ActionableErrorPayload,
    ApiErrorPayload,
    PrecognitionFeedbackPayload,
} from '../types';
import { isPlainObject, isSafeKey } from './path';

export const CONTEXT_TOKEN_HEADER = 'X-Form-Context-Token' as const;
export const FORM_BUILDER_HEADER = 'X-Form-Builder' as const;
export const BOT_CLEARANCE_HEADER = 'X-Form-Bot-Clearance' as const;
export const SESSION_EXPIRES_HEADER = 'X-Form-Session-Expires' as const;
export const LOCALE_HEADER = 'X-Form-Locale' as const;
export const SERVER_TIME_HEADER = 'X-Form-Server-Time' as const;
export const PRECOGNITION_FEEDBACK_HEADER = 'x-form-precognition-feedback' as const;
export const MAX_PRECOGNITION_FEEDBACK_HEADER_BYTES = 4096 as const;

const SESSION_NUMERIC_TIMESTAMP_RE = /^\d+(?:\.\d+)?$/;
const SESSION_ISO_8601_DATE_RE =
    /^\d{4}-\d{2}-\d{2}(?:[T\s]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/i;
const SESSION_UNIX_SECONDS_UPPER_BOUND = 1e11;
const SESSION_MAX_DATE_MS = 8_640_000_000_000_000;

/**
 * Safely parses `X-Form-Session-Expires` (ISO-8601 or unix seconds/ms) to epoch ms.
 */
export function parseSessionExpiresHeader(rawHeader: string | null | undefined): number | null {
    if (typeof rawHeader !== 'string') {
        return null;
    }
    const trimmed = rawHeader.trim();
    if (trimmed.length === 0) {
        return null;
    }
    if (SESSION_NUMERIC_TIMESTAMP_RE.test(trimmed)) {
        const numeric = Number(trimmed);
        if (!Number.isFinite(numeric) || numeric <= 0) {
            return null;
        }
        const ms = numeric < SESSION_UNIX_SECONDS_UPPER_BOUND ? numeric * 1000 : numeric;
        if (!Number.isFinite(ms) || ms <= 0 || ms > SESSION_MAX_DATE_MS) {
            return null;
        }
        return Math.round(ms);
    }
    if (!SESSION_ISO_8601_DATE_RE.test(trimmed)) {
        return null;
    }
    const parsed = Date.parse(trimmed);
    if (!Number.isFinite(parsed) || parsed < 0 || parsed > SESSION_MAX_DATE_MS) {
        return null;
    }
    return Math.round(parsed);
}

/**
 * Reads and parses the `X-Form-Session-Expires` header from a response header bag.
 */
export function readSessionExpiresHeader(headers: unknown): number | null {
    return parseSessionExpiresHeader(readResponseHeader(headers, SESSION_EXPIRES_HEADER));
}

export type ResolvedErrorAction =
    | { kind: 'inertia'; label: string; url: string; method: ActionableErrorMethod }
    | { kind: 'external'; label: string; url: string }
    | { kind: 'event'; label: string; event: string };

const MAX_ACTION_URL_LENGTH = 2048;
const MAX_ACTION_LABEL_LENGTH = 120;
const CONTROL_CHAR_RE = /[\x00-\x1F\x7F]/;
const HTTP_SCHEME_RE = /^https?:\/\//i;
const EVENT_NAME_RE = /^[a-zA-Z0-9][a-zA-Z0-9._:-]{0,63}$/;
const BASE64_RE = /^[A-Za-z0-9+/]*={0,2}$/;
const WHITESPACE_RE = /\s/;

export class FormHttpError extends Error {
    public readonly status: number;
    public readonly code: string | null;
    public readonly payload: unknown;
    public readonly retryAfterMs?: number;

    constructor(
        message: string,
        status: number,
        code: string | null = null,
        payload: unknown = null,
        retryAfterMs?: number,
    ) {
        super(message);
        this.name = 'FormHttpError';
        this.status = status;
        this.code = code;
        this.payload = payload;
        this.retryAfterMs = retryAfterMs;
    }
}

const RETRY_AFTER_SECONDS_RE = /^\d+$/;

function parseRetryAfterMs(headerValue: string | null): number | undefined {
    if (typeof headerValue !== 'string') {
        return undefined;
    }
    const trimmed = headerValue.trim();
    if (trimmed.length === 0) {
        return undefined;
    }
    if (RETRY_AFTER_SECONDS_RE.test(trimmed)) {
        const seconds = Number(trimmed);
        return Number.isFinite(seconds) && seconds >= 0 ? seconds * 1000 : undefined;
    }
    const targetMs = Date.parse(trimmed);
    if (Number.isNaN(targetMs)) {
        return undefined;
    }
    const deltaMs = targetMs - Date.now();
    return Number.isFinite(deltaMs) ? Math.max(0, deltaMs) : undefined;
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
    botClearance?: string | null;
    locale?: string | null;
    headers?: Record<string, string>;
    signal?: AbortSignal;
    timeoutMs?: number;
    keepalive?: boolean;
    fetchImpl?: typeof fetch;
    onResponse?: (response: Response) => void;
    onSessionExpires?: (expiresAtMs: number) => void;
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
    locale?: string | null,
): Record<string, string> {
    const trimmedLocale = typeof locale === 'string' ? locale.trim() : '';
    const hasValidLocale = trimmedLocale.length > 0 && !CONTROL_CHAR_RE.test(trimmedLocale);
    return {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        [FORM_BUILDER_HEADER]: '1',
        ...getCsrfHeaders(),
        ...(contextToken ? { [CONTEXT_TOKEN_HEADER]: contextToken } : {}),
        ...(hasValidLocale ? { [LOCALE_HEADER]: trimmedLocale } : {}),
        ...(extra ?? {}),
    };
}

export function parseErrorPayload(
    payload: unknown,
    fallbackStatus: number,
): { code: string | null; error: string | null; message: string } {
    if (typeof payload === 'object' && payload !== null) {
        const record = payload as Partial<ApiErrorPayload>;
        const message =
            typeof record.message === 'string' && record.message.trim().length > 0
                ? record.message
                : `Request failed with status ${fallbackStatus}.`;
        const error = typeof record.error === 'string' ? record.error : null;
        const rawCode =
            typeof record.code === 'string' && record.code.length > 0 ? record.code : null;
        const nonEmptyError = error !== null && error.length > 0 ? error : null;
        return { code: rawCode ?? nonEmptyError, error, message };
    }
    return {
        code: null,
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
    const headers = getFormHeaders(options.contextToken, options.headers, options.locale);
    if (
        typeof options.botClearance === 'string' &&
        options.botClearance.length > 0 &&
        readResponseHeader(headers, BOT_CLEARANCE_HEADER) === null
    ) {
        headers[BOT_CLEARANCE_HEADER] = options.botClearance;
    }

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

    const doFetch: typeof fetch = options.fetchImpl ?? fetch;
    let response: Response;
    try {
        response = await doFetch(url, {
            method,
            headers,
            body,
            credentials: 'same-origin',
            ...(options.keepalive !== undefined ? { keepalive: options.keepalive } : {}),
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

    options.onResponse?.(response);

    if (options.onSessionExpires) {
        const expiresAtMs = readSessionExpiresHeader(response.headers);
        if (expiresAtMs !== null) {
            options.onSessionExpires(expiresAtMs);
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
        const { code, error, message } = parseErrorPayload(parsed, response.status);
        const retryAfterMs = parseRetryAfterMs(response.headers.get('retry-after'));
        throw new FormHttpError(message, response.status, code ?? error, parsed, retryAfterMs);
    }

    return parsed as T;
}

function createEmptyFeedback(): PrecognitionFeedbackPayload {
    return {
        warnings: {},
        requiredWarnings: [],
        positive: {},
        info: {},
        actionableErrors: {},
        warningsRequireAcknowledgement: false,
        truncated: false,
    };
}

function firstDelimiterIndex(value: string, delimiters: readonly string[]): number {
    let min = value.length;
    for (const delimiter of delimiters) {
        const idx = value.indexOf(delimiter);
        if (idx !== -1 && idx < min) {
            min = idx;
        }
    }
    return min;
}

export function isSafeActionUrl(url: string | null | undefined): boolean {
    if (typeof url !== 'string' || url.length === 0 || url.length > MAX_ACTION_URL_LENGTH) {
        return false;
    }
    if (url.trim() !== url) {
        return false;
    }
    if (CONTROL_CHAR_RE.test(url)) {
        return false;
    }
    if (typeof TextEncoder !== 'undefined' && new TextEncoder().encode(url).byteLength > MAX_ACTION_URL_LENGTH) {
        return false;
    }

    if (url.startsWith('/')) {
        if (url.startsWith('//') || url.startsWith('/\\')) {
            return false;
        }
        const pathPart = url.slice(0, firstDelimiterIndex(url, ['?', '#']));
        return !pathPart.includes('\\');
    }

    if (!HTTP_SCHEME_RE.test(url)) {
        return false;
    }

    const schemeEnd = url.indexOf('://');
    if (schemeEnd === -1) {
        return false;
    }
    const withoutScheme = url.slice(schemeEnd + 3);
    const authority = withoutScheme.slice(0, firstDelimiterIndex(withoutScheme, ['/', '?', '#']));
    if (
        authority.length === 0 ||
        authority.includes('\\') ||
        authority.includes('@') ||
        WHITESPACE_RE.test(authority)
    ) {
        return false;
    }

    try {
        const parsed = new URL(url);
        const protocol = parsed.protocol.toLowerCase();
        if (protocol !== 'http:' && protocol !== 'https:') {
            return false;
        }
        if (!parsed.hostname) {
            return false;
        }
        if (parsed.username !== '' || parsed.password !== '') {
            return false;
        }
        return true;
    } catch {
        return false;
    }
}

function sanitizeActionableErrorAction(raw: unknown): ActionableErrorAction | null {
    if (!isPlainObject(raw)) {
        return null;
    }

    const label = typeof raw.label === 'string' ? raw.label.trim() : '';
    if (label.length === 0 || [...label].length > MAX_ACTION_LABEL_LENGTH) {
        return null;
    }

    const rawMethod = typeof raw.method === 'string' ? raw.method.trim().toLowerCase() : 'get';
    if (rawMethod !== 'get' && rawMethod !== 'post') {
        return null;
    }
    const method: ActionableErrorMethod = rawMethod;
    const external = raw.external === true;
    if (external && method !== 'get') {
        return null;
    }

    const rawUrl = typeof raw.url === 'string' && raw.url.length > 0 ? raw.url : null;
    const rawEvent = typeof raw.event === 'string' && raw.event.length > 0 ? raw.event : null;

    let url: string | null = null;
    if (rawUrl !== null) {
        if (!isSafeActionUrl(rawUrl)) {
            return null;
        }
        url = rawUrl;
    }

    let event: string | null = null;
    if (rawEvent !== null) {
        if (!EVENT_NAME_RE.test(rawEvent)) {
            return null;
        }
        event = rawEvent;
    }

    if (url === null && event === null) {
        return null;
    }

    return {
        label,
        url,
        method,
        event,
        external,
    };
}

export function resolveSafeErrorAction(
    action: ActionableErrorAction | null | undefined,
): ResolvedErrorAction | null {
    const sanitized = sanitizeActionableErrorAction(action);
    if (sanitized === null) {
        return null;
    }

    const method: ActionableErrorMethod = sanitized.method ?? 'get';
    const external = sanitized.external === true;

    if (sanitized.url) {
        if (sanitized.url.startsWith('/')) {
            return external
                ? { kind: 'external', label: sanitized.label, url: sanitized.url }
                : { kind: 'inertia', label: sanitized.label, url: sanitized.url, method };
        }

        try {
            const parsed = new URL(sanitized.url);
            const isSameOrigin =
                typeof window !== 'undefined' &&
                window.location !== undefined &&
                window.location.origin !== 'null' &&
                parsed.origin === window.location.origin;

            if (!external && isSameOrigin) {
                return { kind: 'inertia', label: sanitized.label, url: sanitized.url, method };
            }
            if (method === 'get') {
                return { kind: 'external', label: sanitized.label, url: sanitized.url };
            }
            return null;
        } catch {
            return null;
        }
    }

    if (sanitized.event) {
        return { kind: 'event', label: sanitized.label, event: sanitized.event };
    }

    return null;
}

export function readResponseHeader(headers: unknown, name: string): string | null {
    if (typeof headers !== 'object' || headers === null || !name) {
        return null;
    }

    const lowerName = name.toLowerCase();
    const maybeGetter = (headers as { get?: unknown }).get;
    if (typeof maybeGetter === 'function') {
        const direct: unknown = (maybeGetter as (key: string) => unknown).call(headers, name);
        if (typeof direct === 'string') {
            return direct;
        }
        const lowered: unknown = (maybeGetter as (key: string) => unknown).call(headers, lowerName);
        if (typeof lowered === 'string') {
            return lowered;
        }
        if (typeof Headers !== 'undefined' && headers instanceof Headers) {
            return null;
        }
    }

    for (const [key, value] of Object.entries(headers as Record<string, unknown>)) {
        if (key.toLowerCase() !== lowerName) {
            continue;
        }
        if (typeof value === 'string') {
            return value;
        }
        if (Array.isArray(value)) {
            const first = value.find((item): item is string => typeof item === 'string');
            return first ?? null;
        }
    }

    return null;
}

export function normalizePrecognitionFeedback(raw: unknown): PrecognitionFeedbackPayload {
    const out = createEmptyFeedback();
    if (!isPlainObject(raw)) {
        return out;
    }

    if (isPlainObject(raw.warnings)) {
        for (const [key, value] of Object.entries(raw.warnings)) {
            if (!isSafeKey(key)) {
                continue;
            }
            if (Array.isArray(value)) {
                const list = value.filter(
                    (item): item is string => typeof item === 'string' && item.length > 0,
                );
                if (list.length > 0) {
                    out.warnings[key] = list;
                }
            } else if (typeof value === 'string' && value.length > 0) {
                out.warnings[key] = [value];
            }
        }
    }

    if (Array.isArray(raw.requiredWarnings)) {
        const seen = new Set<string>();
        for (const token of raw.requiredWarnings) {
            if (typeof token === 'string' && token.length > 0 && !seen.has(token)) {
                seen.add(token);
                out.requiredWarnings.push(token);
            }
        }
    }

    if (isPlainObject(raw.positive)) {
        for (const [key, value] of Object.entries(raw.positive)) {
            if (isSafeKey(key) && typeof value === 'string' && value.length > 0) {
                out.positive[key] = value;
            }
        }
    }

    if (isPlainObject(raw.info)) {
        for (const [key, value] of Object.entries(raw.info)) {
            if (isSafeKey(key) && typeof value === 'string' && value.length > 0) {
                out.info[key] = value;
            }
        }
    }

    if (isPlainObject(raw.actionableErrors)) {
        for (const [key, value] of Object.entries(raw.actionableErrors)) {
            if (!isSafeKey(key) || !Array.isArray(value)) {
                continue;
            }
            const items: ActionableErrorPayload[] = [];
            for (const entry of value) {
                if (!isPlainObject(entry) || typeof entry.message !== 'string' || entry.message.length === 0) {
                    continue;
                }
                const sanitizedAction = sanitizeActionableErrorAction(entry.action);
                items.push({
                    message: entry.message,
                    action: sanitizedAction,
                });
            }
            if (items.length > 0) {
                out.actionableErrors[key] = items;
            }
        }
    }

    out.warningsRequireAcknowledgement = raw.warningsRequireAcknowledgement === true;
    out.truncated = raw.truncated === true;

    return out;
}

export function decodePrecognitionFeedbackHeader(
    rawHeader: string | null | undefined,
): PrecognitionFeedbackPayload | null {
    if (typeof rawHeader !== 'string') {
        return null;
    }

    const trimmed = rawHeader.trim();
    if (
        trimmed.length === 0 ||
        trimmed.length > MAX_PRECOGNITION_FEEDBACK_HEADER_BYTES * 2 ||
        trimmed.length % 4 !== 0 ||
        !BASE64_RE.test(trimmed)
    ) {
        return null;
    }

    if (typeof atob !== 'function' || typeof TextDecoder === 'undefined') {
        return null;
    }

    let jsonText: string;
    try {
        const binary = atob(trimmed);
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i += 1) {
            bytes[i] = binary.charCodeAt(i);
        }
        jsonText = new TextDecoder('utf-8', { fatal: true }).decode(bytes);
    } catch {
        return null;
    }

    let parsed: unknown;
    try {
        parsed = JSON.parse(jsonText);
    } catch {
        return null;
    }

    if (!isPlainObject(parsed)) {
        return null;
    }

    return normalizePrecognitionFeedback(parsed);
}

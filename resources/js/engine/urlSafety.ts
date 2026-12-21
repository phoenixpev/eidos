import { isSafeKey } from './path';

const MAX_URL_LENGTH = 2048;
const CONTROL_CHAR_RE = /[\x00-\x1F\x7F]/;
const HTTP_SCHEME_RE = /^https?:\/\//i;
const SCHEME_PREFIX_RE = /^[A-Za-z][A-Za-z0-9+.-]*:/;
const SSR_SYNTHETIC_ORIGIN = 'https://eidos-ssr.invalid';

function isValidParamName(param: string): boolean {
    if (typeof param !== 'string' || param.length === 0 || param.length > 128) {
        return false;
    }
    if (param.trim() !== param || CONTROL_CHAR_RE.test(param)) {
        return false;
    }
    return isSafeKey(param);
}

/**
 * Validates and normalizes a URL to a relative same-origin `pathname + search + hash` string.
 * Rejects control characters, backslashes, protocol-relative URLs, non-HTTP(S) schemes,
 * embedded credentials, and cross-origin URLs.
 */
export function sanitizeSameOriginUrl(rawUrl: string | null | undefined): string | null {
    if (typeof rawUrl !== 'string' || rawUrl.length === 0 || rawUrl.length > MAX_URL_LENGTH) {
        return null;
    }
    if (rawUrl.trim() !== rawUrl) {
        return null;
    }
    if (CONTROL_CHAR_RE.test(rawUrl)) {
        return null;
    }
    if (rawUrl.includes('\\')) {
        return null;
    }
    if (rawUrl.startsWith('//')) {
        return null;
    }

    const hasBrowserOrigin =
        typeof window !== 'undefined' &&
        typeof window.location?.origin === 'string' &&
        window.location.origin.length > 0 &&
        window.location.origin !== 'null';

    const baseOrigin = hasBrowserOrigin ? window.location.origin : SSR_SYNTHETIC_ORIGIN;
    const baseHref = hasBrowserOrigin ? window.location.href : `${SSR_SYNTHETIC_ORIGIN}/`;

    // Explicitly block non-HTTP(S) schemes (javascript:, data:, vbscript:, blob:, etc.).
    if (SCHEME_PREFIX_RE.test(rawUrl) && !HTTP_SCHEME_RE.test(rawUrl)) {
        return null;
    }

    // In SSR without a known browser origin, reject absolute URLs since origin cannot be verified.
    if (!hasBrowserOrigin && HTTP_SCHEME_RE.test(rawUrl)) {
        return null;
    }

    try {
        const parsed = new URL(rawUrl, baseHref);
        const protocol = parsed.protocol.toLowerCase();
        if (protocol !== 'http:' && protocol !== 'https:') {
            return null;
        }
        if (parsed.origin !== baseOrigin) {
            return null;
        }
        if (parsed.username !== '' || parsed.password !== '') {
            return null;
        }
        if (!parsed.pathname.startsWith('/') || parsed.pathname.startsWith('//')) {
            return null;
        }

        const normalized = `${parsed.pathname}${parsed.search}${parsed.hash}`;
        if (normalized.length === 0 || normalized.length > MAX_URL_LENGTH) {
            return null;
        }
        return normalized;
    } catch {
        return null;
    }
}

/**
 * Sets or removes a query parameter on a validated same-origin URL, returning a normalized
 * relative `pathname + search + hash` string or `null` when the URL or param is unsafe.
 */
export function buildQueryParamUrl(
    currentHref: string,
    param: string,
    value: string | null,
): string | null {
    if (!isValidParamName(param)) {
        return null;
    }

    const safeCurrent = sanitizeSameOriginUrl(currentHref);
    if (safeCurrent === null) {
        return null;
    }

    if (value !== null && (typeof value !== 'string' || CONTROL_CHAR_RE.test(value))) {
        return null;
    }

    const hasBrowserOrigin =
        typeof window !== 'undefined' &&
        typeof window.location?.origin === 'string' &&
        window.location.origin.length > 0 &&
        window.location.origin !== 'null';
    const baseOrigin = hasBrowserOrigin ? window.location.origin : SSR_SYNTHETIC_ORIGIN;

    try {
        const parsed = new URL(safeCurrent, baseOrigin);
        if (value === null) {
            parsed.searchParams.delete(param);
        } else {
            parsed.searchParams.set(param, value);
        }
        return sanitizeSameOriginUrl(`${parsed.pathname}${parsed.search}${parsed.hash}`);
    } catch {
        return null;
    }
}

import {
    BOT_CLEARANCE_HEADER,
    CONTEXT_TOKEN_HEADER,
    FormHttpError,
    getFormHeaders,
    parseErrorPayload,
    readResponseHeader,
} from '../../engine/http';
import { sanitizeSameOriginUrl } from '../../engine/urlSafety';
import type { TempUploadResponse } from './uploadIndexedDb';

export const TUS_RESUMABLE_VERSION = '1.0.0' as const;
export const TUS_OFFSET_CONTENT_TYPE = 'application/offset+octet-stream' as const;

export type TusChecksumAlgorithm = 'sha256' | 'sha1' | 'md5' | null;

export interface TusClientOptions {
    endpoint: string;
    contextToken: string | (() => string | null | undefined);
    locale?: string | null;
    checksum?: TusChecksumAlgorithm;
    fetchImpl?: typeof fetch;
    useXhrForProgress?: boolean;
}

export interface TusCreateOptions {
    fieldPath: string;
    sha256?: string;
    botClearance?: string | null;
    signal?: AbortSignal;
}

export interface TusCreateResult {
    uploadUrl: string;
    sessionId: string;
    offset: number;
    expiresAt: string | null;
}

export interface TusHeadResult {
    offset: number;
    length: number | null;
    expiresAt: string | null;
}

export interface TusPatchOptions {
    checksum?: TusChecksumAlgorithm;
    signal?: AbortSignal;
    onProgress?: (loaded: number, total: number) => void;
}

export interface TusPatchResult {
    offset: number;
    expiresAt: string | null;
}

export type TusResultResponse =
    | { state: 'completing' }
    | { state: 'completed'; response: TempUploadResponse };

export interface TusClient {
    create: (file: File, options: TusCreateOptions) => Promise<TusCreateResult>;
    head: (uploadUrl: string, options?: { signal?: AbortSignal }) => Promise<TusHeadResult>;
    patch: (
        uploadUrl: string,
        chunk: Blob,
        offset: number,
        options?: TusPatchOptions,
    ) => Promise<TusPatchResult>;
    terminate: (uploadUrl: string, options?: { signal?: AbortSignal }) => Promise<void>;
    result: (uploadUrl: string, options?: { signal?: AbortSignal }) => Promise<TusResultResponse>;
}

const STRICT_INT_RE = /^\d+$/;

function bytesToBase64(bytes: Uint8Array): string {
    let binary = '';
    for (let i = 0; i < bytes.length; i += 1) {
        binary += String.fromCharCode(bytes[i] ?? 0);
    }
    return btoa(binary);
}

/**
 * Encodes UTF-8 strings into the tus `Upload-Metadata` format (`key base64(utf8)` comma-separated).
 */
export function encodeTusMetadata(entries: Record<string, string | undefined>): string {
    const encoder = typeof TextEncoder !== 'undefined' ? new TextEncoder() : null;
    const pairs: string[] = [];
    for (const [rawKey, rawValue] of Object.entries(entries)) {
        const key = rawKey.trim();
        if (key.length === 0 || rawValue === undefined) {
            continue;
        }
        const value = rawValue;
        const encoded =
            encoder !== null
                ? bytesToBase64(encoder.encode(value))
                : btoa(unescape(encodeURIComponent(value)));
        pairs.push(encoded.length > 0 ? `${key} ${encoded}` : key);
    }
    return pairs.join(',');
}

export function parseTusOffset(raw: string | null | undefined): number | null {
    if (typeof raw !== 'string') {
        return null;
    }
    const trimmed = raw.trim();
    if (!STRICT_INT_RE.test(trimmed)) {
        return null;
    }
    const parsed = Number(trimmed);
    return Number.isSafeInteger(parsed) && parsed >= 0 ? parsed : null;
}

/**
 * Computes a tus `Upload-Checksum` header value (`sha256 <base64>` or `sha1 <base64>`) via WebCrypto.
 * Returns `null` when `crypto.subtle` is unavailable or an unsupported algorithm is requested.
 */
export async function computeChunkChecksumHeader(
    chunk: Blob,
    algorithm: TusChecksumAlgorithm,
): Promise<string | null> {
    if (algorithm !== 'sha256' && algorithm !== 'sha1') {
        return null;
    }
    const subtle = typeof globalThis !== 'undefined' ? globalThis.crypto?.subtle : undefined;
    if (!subtle || typeof subtle.digest !== 'function') {
        return null;
    }
    const buffer = await chunk.arrayBuffer();
    const webCryptoAlgo = algorithm === 'sha256' ? 'SHA-256' : 'SHA-1';
    const digest = await subtle.digest(webCryptoAlgo, buffer);
    return `${algorithm} ${bytesToBase64(new Uint8Array(digest))}`;
}

function stripTrailingSlash(url: string): string {
    return url.endsWith('/') ? url.slice(0, -1) : url;
}

function extractSessionId(uploadUrl: string): string {
    const clean = stripTrailingSlash(uploadUrl.split('?', 1)[0] ?? uploadUrl);
    const segments = clean.split('/').filter((segment) => segment.length > 0);
    return segments[segments.length - 1] ?? '';
}

function resolveToken(source: string | (() => string | null | undefined)): string | null {
    const token = typeof source === 'function' ? source() : source;
    return typeof token === 'string' && token.length > 0 ? token : null;
}

async function parseJsonSafe(response: Response): Promise<unknown> {
    const contentType = response.headers.get('content-type') ?? '';
    if (contentType.includes('application/json')) {
        try {
            return await response.json();
        } catch {
            return null;
        }
    }
    try {
        const text = await response.text();
        return text.length > 0 ? { message: text } : null;
    } catch {
        return null;
    }
}

function buildAbortError(): Error {
    if (typeof DOMException !== 'undefined') {
        return new DOMException('Upload aborted.', 'AbortError');
    }
    const err = new Error('Upload aborted.');
    err.name = 'AbortError';
    return err;
}

function isTempUploadResponse(value: unknown): value is TempUploadResponse {
    if (typeof value !== 'object' || value === null || Array.isArray(value)) {
        return false;
    }
    const record = value as Record<string, unknown>;
    return typeof record.token === 'string' && record.token.length > 0;
}

function patchViaXhr(
    url: string,
    chunk: Blob,
    headers: Record<string, string>,
    signal: AbortSignal | undefined,
    onProgress: ((loaded: number, total: number) => void) | undefined,
): Promise<{ status: number; offsetHeader: string | null; expiresHeader: string | null; bodyText: string; contentType: string }> {
    return new Promise((resolve, reject) => {
        if (signal?.aborted) {
            reject(buildAbortError());
            return;
        }

        const xhr = new XMLHttpRequest();
        let settled = false;

        const onAbort = (): void => {
            if (!settled) {
                xhr.abort();
            }
        };

        const cleanup = (): void => {
            if (signal) {
                signal.removeEventListener('abort', onAbort);
            }
            xhr.onload = null;
            xhr.onerror = null;
            xhr.onabort = null;
            if (xhr.upload) {
                xhr.upload.onprogress = null;
            }
        };

        if (signal) {
            signal.addEventListener('abort', onAbort, { once: true });
        }

        xhr.open('PATCH', url, true);
        xhr.withCredentials = true;
        for (const [key, value] of Object.entries(headers)) {
            xhr.setRequestHeader(key, value);
        }

        if (xhr.upload && onProgress) {
            xhr.upload.onprogress = (event: ProgressEvent<EventTarget>) => {
                const total = event.lengthComputable && event.total > 0 ? event.total : chunk.size;
                onProgress(Math.min(event.loaded, total), total);
            };
        }

        xhr.onload = () => {
            if (settled) {
                return;
            }
            settled = true;
            cleanup();
            resolve({
                status: xhr.status,
                offsetHeader: xhr.getResponseHeader('Upload-Offset'),
                expiresHeader: xhr.getResponseHeader('Upload-Expires'),
                bodyText: typeof xhr.responseText === 'string' ? xhr.responseText : '',
                contentType: xhr.getResponseHeader('Content-Type') ?? '',
            });
        };

        xhr.onerror = () => {
            if (settled) {
                return;
            }
            settled = true;
            cleanup();
            reject(new FormHttpError('Network error during upload chunk.', 0, 'network_error'));
        };

        xhr.onabort = () => {
            if (settled) {
                return;
            }
            settled = true;
            cleanup();
            reject(buildAbortError());
        };

        xhr.send(chunk);
    });
}

/**
 * Creates a pure-TypeScript tus 1.0.0 client (zero external `tus-js-client` dependency).
 * Always sends `X-Form-Context-Token` and sends `X-Form-Bot-Clearance` on session CREATE only.
 */
export function createTusClient(options: TusClientOptions): TusClient {
    const defaultChecksum: TusChecksumAlgorithm =
        options.checksum === undefined ? 'sha256' : options.checksum;
    const doFetch: typeof fetch = options.fetchImpl ?? fetch;
    const canUseXhr =
        options.useXhrForProgress !== false &&
        options.fetchImpl === undefined &&
        typeof XMLHttpRequest !== 'undefined';

    function safeEndpoint(url: string): string {
        const sanitized = sanitizeSameOriginUrl(url);
        if (!sanitized) {
            throw new FormHttpError('Invalid upload endpoint URL.', 0, 'invalid_endpoint');
        }
        return sanitized;
    }

    function baseHeaders(extra?: Record<string, string>): Record<string, string> {
        const token = resolveToken(options.contextToken);
        const headers = getFormHeaders(
            token,
            {
                'Tus-Resumable': TUS_RESUMABLE_VERSION,
                ...(extra ?? {}),
            },
            options.locale ?? null,
        );
        if (token && readResponseHeader(headers, CONTEXT_TOKEN_HEADER) === null) {
            headers[CONTEXT_TOKEN_HEADER] = token;
        }
        return headers;
    }

    async function create(file: File, createOptions: TusCreateOptions): Promise<TusCreateResult> {
        const endpoint = safeEndpoint(options.endpoint);
        const metadata = encodeTusMetadata({
            filename: file.name,
            filetype: file.type,
            field: createOptions.fieldPath,
            ...(createOptions.sha256 ? { sha256: createOptions.sha256 } : {}),
        });

        const headers = baseHeaders({
            'Upload-Length': String(file.size),
            'Upload-Metadata': metadata,
        });
        if (
            typeof createOptions.botClearance === 'string' &&
            createOptions.botClearance.length > 0
        ) {
            headers[BOT_CLEARANCE_HEADER] = createOptions.botClearance;
        }

        const response = await doFetch(endpoint, {
            method: 'POST',
            headers,
            credentials: 'same-origin',
            signal: createOptions.signal,
        });

        if (!response.ok) {
            const payload = await parseJsonSafe(response);
            const { code, error, message } = parseErrorPayload(payload, response.status);
            throw new FormHttpError(message, response.status, code ?? error, payload);
        }

        const rawLocation = response.headers.get('Location');
        const uploadUrl = sanitizeSameOriginUrl(rawLocation);
        if (!uploadUrl) {
            throw new FormHttpError(
                'Server did not return a valid tus upload Location header.',
                response.status,
                'invalid_location',
            );
        }

        const parsedOffset = parseTusOffset(response.headers.get('Upload-Offset'));
        return {
            uploadUrl,
            sessionId: extractSessionId(uploadUrl),
            offset: parsedOffset ?? 0,
            expiresAt: response.headers.get('Upload-Expires'),
        };
    }

    async function head(
        uploadUrl: string,
        headOptions?: { signal?: AbortSignal },
    ): Promise<TusHeadResult> {
        const target = safeEndpoint(uploadUrl);
        const response = await doFetch(target, {
            method: 'HEAD',
            headers: baseHeaders(),
            credentials: 'same-origin',
            signal: headOptions?.signal,
        });

        if (!response.ok) {
            throw new FormHttpError(
                `Unable to inspect upload offset (HTTP ${response.status}).`,
                response.status,
                response.status === 404 || response.status === 410 ? 'session_expired' : null,
            );
        }

        const offset = parseTusOffset(response.headers.get('Upload-Offset'));
        if (offset === null) {
            throw new FormHttpError(
                'Server returned an invalid Upload-Offset header.',
                response.status,
                'invalid_offset',
            );
        }

        return {
            offset,
            length: parseTusOffset(response.headers.get('Upload-Length')),
            expiresAt: response.headers.get('Upload-Expires'),
        };
    }

    async function patch(
        uploadUrl: string,
        chunk: Blob,
        offset: number,
        patchOptions?: TusPatchOptions,
    ): Promise<TusPatchResult> {
        const target = safeEndpoint(uploadUrl);
        const checksumAlgo =
            patchOptions?.checksum === undefined ? defaultChecksum : patchOptions.checksum;
        const checksumHeader = await computeChunkChecksumHeader(chunk, checksumAlgo);

        const headers = baseHeaders({
            'Content-Type': TUS_OFFSET_CONTENT_TYPE,
            'Upload-Offset': String(offset),
            ...(checksumHeader !== null ? { 'Upload-Checksum': checksumHeader } : {}),
        });

        if (canUseXhr && patchOptions?.onProgress) {
            const res = await patchViaXhr(
                target,
                chunk,
                headers,
                patchOptions.signal,
                patchOptions.onProgress,
            );
            if (res.status < 200 || res.status >= 300) {
                let parsed: unknown = null;
                if (res.contentType.includes('application/json') && res.bodyText) {
                    try {
                        parsed = JSON.parse(res.bodyText);
                    } catch {
                        parsed = null;
                    }
                } else if (res.bodyText) {
                    parsed = { message: res.bodyText };
                }
                const { code, error, message } = parseErrorPayload(parsed, res.status);
                throw new FormHttpError(message, res.status, code ?? error, parsed);
            }
            const nextOffset = parseTusOffset(res.offsetHeader);
            if (nextOffset === null) {
                throw new FormHttpError(
                    'Server returned an invalid Upload-Offset header after PATCH.',
                    res.status,
                    'invalid_offset',
                );
            }
            return { offset: nextOffset, expiresAt: res.expiresHeader };
        }

        const response = await doFetch(target, {
            method: 'PATCH',
            headers,
            body: chunk,
            credentials: 'same-origin',
            signal: patchOptions?.signal,
        });

        if (!response.ok) {
            const payload = await parseJsonSafe(response);
            const { code, error, message } = parseErrorPayload(payload, response.status);
            throw new FormHttpError(message, response.status, code ?? error, payload);
        }

        const nextOffset = parseTusOffset(response.headers.get('Upload-Offset'));
        if (nextOffset === null) {
            throw new FormHttpError(
                'Server returned an invalid Upload-Offset header after PATCH.',
                response.status,
                'invalid_offset',
            );
        }

        patchOptions?.onProgress?.(chunk.size, chunk.size);
        return {
            offset: nextOffset,
            expiresAt: response.headers.get('Upload-Expires'),
        };
    }

    async function terminate(
        uploadUrl: string,
        terminateOptions?: { signal?: AbortSignal },
    ): Promise<void> {
        const target = safeEndpoint(uploadUrl);
        const response = await doFetch(target, {
            method: 'DELETE',
            headers: baseHeaders(),
            credentials: 'same-origin',
            signal: terminateOptions?.signal,
        });

        if (!response.ok && response.status !== 404 && response.status !== 410) {
            const payload = await parseJsonSafe(response);
            const { code, error, message } = parseErrorPayload(payload, response.status);
            throw new FormHttpError(message, response.status, code ?? error, payload);
        }
    }

    async function result(
        uploadUrl: string,
        resultOptions?: { signal?: AbortSignal },
    ): Promise<TusResultResponse> {
        const target = `${stripTrailingSlash(safeEndpoint(uploadUrl))}/result`;
        const response = await doFetch(target, {
            method: 'GET',
            headers: baseHeaders(),
            credentials: 'same-origin',
            signal: resultOptions?.signal,
        });

        if (response.status === 202) {
            return { state: 'completing' };
        }

        const payload = await parseJsonSafe(response);
        if (!response.ok) {
            const { code, error, message } = parseErrorPayload(payload, response.status);
            throw new FormHttpError(message, response.status, code ?? error, payload);
        }

        if (!isTempUploadResponse(payload)) {
            throw new FormHttpError(
                'Server returned an invalid upload completion response.',
                response.status,
                'invalid_response',
                payload,
            );
        }

        return { state: 'completed', response: payload };
    }

    return {
        create,
        head,
        patch,
        terminate,
        result,
    };
}

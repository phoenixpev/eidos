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

export interface S3BeginParams {
    field: string;
    filename: string;
    mime: string;
    size: number;
    sha256?: string;
    botClearance?: string | null;
    signal?: AbortSignal;
}

export interface S3BeginResponse {
    sessionId: string;
    partSize: number;
    partCount: number;
    expiresAt: string;
}

export interface S3PresignPartRequest {
    partNumber: number;
    checksum?: string;
}

export interface S3PresignedPart {
    partNumber: number;
    url: string;
    method: 'PUT';
    headers: Record<string, string>;
    expiresAt: string;
}

export interface S3UploadedPart {
    partNumber: number;
    size: number;
    etag: string;
}

export interface S3SessionStatusResponse {
    status: string;
    partSize: number;
    partCount: number;
    uploaded: S3UploadedPart[];
}

export type S3CompleteResponse =
    | { state: 'completing' }
    | { state: 'completed'; response: TempUploadResponse };

export interface S3MultipartClientOptions {
    endpoint: string;
    contextToken: string | (() => string | null | undefined);
    locale?: string | null;
    checksumAlgorithm?: 'SHA256' | null;
    maxPartsPerPresignRequest?: number;
    maxPartRetries?: number;
    retryDelaysMs?: readonly number[];
    fetchImpl?: typeof fetch;
    putFetchImpl?: typeof fetch;
    useXhrForProgress?: boolean;
}

export interface S3UploadPartsOptions {
    file: File;
    sessionId: string;
    partSize: number;
    partCount: number;
    alreadyUploaded?: readonly S3UploadedPart[];
    parallelParts?: number;
    signal?: AbortSignal;
    onProgress?: (bytesSent: number, bytesTotal: number) => void;
}

export interface S3MultipartClient {
    begin: (params: S3BeginParams) => Promise<S3BeginResponse>;
    presignParts: (
        sessionId: string,
        parts: readonly S3PresignPartRequest[],
        signal?: AbortSignal,
    ) => Promise<S3PresignedPart[]>;
    listParts: (sessionId: string, signal?: AbortSignal) => Promise<S3SessionStatusResponse>;
    uploadPart: (
        presigned: S3PresignedPart,
        chunk: Blob,
        options?: { signal?: AbortSignal; onProgress?: (loaded: number, total: number) => void },
    ) => Promise<string>;
    uploadMissingParts: (options: S3UploadPartsOptions) => Promise<Array<{ partNumber: number; etag: string }>>;
    complete: (
        sessionId: string,
        parts: ReadonlyArray<{ partNumber: number; etag: string }>,
        signal?: AbortSignal,
    ) => Promise<S3CompleteResponse>;
    result: (sessionId: string, signal?: AbortSignal) => Promise<S3CompleteResponse>;
    abort: (sessionId: string, signal?: AbortSignal) => Promise<void>;
}

const DEFAULT_MAX_PARTS_PER_PRESIGN = 100;
const DEFAULT_MAX_PART_RETRIES = 5;
const DEFAULT_RETRY_DELAYS_MS: readonly number[] = [0, 1000, 3000, 5000, 10000];
const FORBIDDEN_PUT_HEADERS = new Set<string>(['host', 'content-length', 'connection']);

function bytesToBase64(bytes: Uint8Array): string {
    let binary = '';
    for (let i = 0; i < bytes.length; i += 1) {
        binary += String.fromCharCode(bytes[i] ?? 0);
    }
    return btoa(binary);
}

async function computePartSha256Base64(chunk: Blob): Promise<string | undefined> {
    const subtle = typeof globalThis !== 'undefined' ? globalThis.crypto?.subtle : undefined;
    if (!subtle || typeof subtle.digest !== 'function') {
        return undefined;
    }
    const buffer = await chunk.arrayBuffer();
    const digest = await subtle.digest('SHA-256', buffer);
    return bytesToBase64(new Uint8Array(digest));
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function stripTrailingSlash(url: string): string {
    return url.endsWith('/') ? url.slice(0, -1) : url;
}

function isValidPresignedUrl(raw: string): boolean {
    try {
        const parsed = new URL(raw);
        return (
            (parsed.protocol === 'https:' || parsed.protocol === 'http:') &&
            parsed.username === '' &&
            parsed.password === '' &&
            parsed.hostname.length > 0
        );
    } catch {
        return false;
    }
}

function isTempUploadResponse(value: unknown): value is TempUploadResponse {
    return isRecord(value) && typeof value.token === 'string' && value.token.length > 0;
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

function sleep(ms: number, signal?: AbortSignal): Promise<void> {
    if (ms <= 0) {
        return signal?.aborted ? Promise.reject(buildAbortError()) : Promise.resolve();
    }
    return new Promise((resolve, reject) => {
        if (signal?.aborted) {
            reject(buildAbortError());
            return;
        }
        const timer = setTimeout(() => {
            if (signal) {
                signal.removeEventListener('abort', onAbort);
            }
            resolve();
        }, ms);
        const onAbort = (): void => {
            clearTimeout(timer);
            reject(buildAbortError());
        };
        if (signal) {
            signal.addEventListener('abort', onAbort, { once: true });
        }
    });
}

function putPartViaXhr(
    url: string,
    chunk: Blob,
    headers: Record<string, string>,
    signal: AbortSignal | undefined,
    onProgress: ((loaded: number, total: number) => void) | undefined,
): Promise<{ status: number; etag: string | null }> {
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

        xhr.open('PUT', url, true);
        for (const [key, value] of Object.entries(headers)) {
            if (!FORBIDDEN_PUT_HEADERS.has(key.toLowerCase())) {
                xhr.setRequestHeader(key, value);
            }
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
                etag: xhr.getResponseHeader('ETag') ?? xhr.getResponseHeader('etag'),
            });
        };

        xhr.onerror = () => {
            if (settled) {
                return;
            }
            settled = true;
            cleanup();
            reject(new FormHttpError('Network error while uploading part.', 0, 'network_error'));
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

function normalizeEtag(raw: string | null): string | null {
    if (typeof raw !== 'string') {
        return null;
    }
    const trimmed = raw.trim();
    return trimmed.length > 0 ? trimmed : null;
}

/**
 * Creates a pure-TypeScript S3 multipart presigned upload client.
 * Sends `X-Form-Context-Token` on control routes and `X-Form-Bot-Clearance` on `begin()` only.
 */
export function createS3MultipartClient(options: S3MultipartClientOptions): S3MultipartClient {
    const doFetch: typeof fetch = options.fetchImpl ?? fetch;
    const doPutFetch: typeof fetch = options.putFetchImpl ?? options.fetchImpl ?? fetch;
    const maxBatch = Math.max(
        1,
        options.maxPartsPerPresignRequest ?? DEFAULT_MAX_PARTS_PER_PRESIGN,
    );
    const maxRetries = Math.max(0, options.maxPartRetries ?? DEFAULT_MAX_PART_RETRIES);
    const retryDelays = options.retryDelaysMs ?? DEFAULT_RETRY_DELAYS_MS;
    const checksumAlgorithm =
        options.checksumAlgorithm === undefined ? 'SHA256' : options.checksumAlgorithm;
    const canUseXhr =
        options.useXhrForProgress !== false &&
        options.putFetchImpl === undefined &&
        options.fetchImpl === undefined &&
        typeof XMLHttpRequest !== 'undefined';

    function safeBaseEndpoint(): string {
        const sanitized = sanitizeSameOriginUrl(options.endpoint);
        if (!sanitized) {
            throw new FormHttpError('Invalid multipart upload endpoint URL.', 0, 'invalid_endpoint');
        }
        return stripTrailingSlash(sanitized);
    }

    function controlHeaders(extra?: Record<string, string>): Record<string, string> {
        const token = resolveToken(options.contextToken);
        const headers = getFormHeaders(token, extra, options.locale ?? null);
        if (token && readResponseHeader(headers, CONTEXT_TOKEN_HEADER) === null) {
            headers[CONTEXT_TOKEN_HEADER] = token;
        }
        return headers;
    }

    function validateSessionId(sessionId: string): string {
        const trimmed = sessionId.trim();
        if (trimmed.length === 0 || /[\x00-\x1F\x7F/\\]/.test(trimmed)) {
            throw new FormHttpError('Invalid upload session identifier.', 0, 'invalid_session');
        }
        return encodeURIComponent(trimmed);
    }

    async function begin(params: S3BeginParams): Promise<S3BeginResponse> {
        const endpoint = safeBaseEndpoint();
        const contextToken = resolveToken(options.contextToken) ?? '';
        const headers = controlHeaders({ 'Content-Type': 'application/json' });
        if (typeof params.botClearance === 'string' && params.botClearance.length > 0) {
            headers[BOT_CLEARANCE_HEADER] = params.botClearance;
        }

        const response = await doFetch(endpoint, {
            method: 'POST',
            headers,
            credentials: 'same-origin',
            body: JSON.stringify({
                contextToken,
                field: params.field,
                filename: params.filename,
                mime: params.mime,
                size: params.size,
                ...(params.sha256 ? { sha256: params.sha256 } : {}),
            }),
            signal: params.signal,
        });

        const payload = await parseJsonSafe(response);
        if (!response.ok) {
            const { code, error, message } = parseErrorPayload(payload, response.status);
            throw new FormHttpError(message, response.status, code ?? error, payload);
        }

        if (
            !isRecord(payload) ||
            typeof payload.sessionId !== 'string' ||
            typeof payload.partSize !== 'number' ||
            typeof payload.partCount !== 'number'
        ) {
            throw new FormHttpError(
                'Server returned an invalid multipart session response.',
                response.status,
                'invalid_response',
                payload,
            );
        }

        return {
            sessionId: payload.sessionId,
            partSize: payload.partSize,
            partCount: payload.partCount,
            expiresAt: typeof payload.expiresAt === 'string' ? payload.expiresAt : '',
        };
    }

    async function presignParts(
        sessionId: string,
        parts: readonly S3PresignPartRequest[],
        signal?: AbortSignal,
    ): Promise<S3PresignedPart[]> {
        if (parts.length === 0) {
            return [];
        }
        const endpoint = `${safeBaseEndpoint()}/${validateSessionId(sessionId)}/parts`;
        const contextToken = resolveToken(options.contextToken) ?? '';
        const signed: S3PresignedPart[] = [];

        for (let offset = 0; offset < parts.length; offset += maxBatch) {
            const batch = parts.slice(offset, offset + maxBatch);
            const response = await doFetch(endpoint, {
                method: 'POST',
                headers: controlHeaders({ 'Content-Type': 'application/json' }),
                credentials: 'same-origin',
                body: JSON.stringify({
                    contextToken,
                    parts: batch,
                }),
                signal,
            });

            const payload = await parseJsonSafe(response);
            if (!response.ok) {
                const { code, error, message } = parseErrorPayload(payload, response.status);
                throw new FormHttpError(message, response.status, code ?? error, payload);
            }

            if (!isRecord(payload) || !Array.isArray(payload.parts)) {
                throw new FormHttpError(
                    'Server returned an invalid presigned parts response.',
                    response.status,
                    'invalid_response',
                    payload,
                );
            }

            for (const item of payload.parts) {
                if (
                    !isRecord(item) ||
                    typeof item.partNumber !== 'number' ||
                    typeof item.url !== 'string' ||
                    !isValidPresignedUrl(item.url)
                ) {
                    throw new FormHttpError(
                        'Server returned an invalid presigned part URL.',
                        response.status,
                        'invalid_presigned_url',
                        item,
                    );
                }
                const headersRecord: Record<string, string> = {};
                if (isRecord(item.headers)) {
                    for (const [k, v] of Object.entries(item.headers)) {
                        if (typeof v === 'string') {
                            headersRecord[k] = v;
                        }
                    }
                }
                signed.push({
                    partNumber: item.partNumber,
                    url: item.url,
                    method: 'PUT',
                    headers: headersRecord,
                    expiresAt: typeof item.expiresAt === 'string' ? item.expiresAt : '',
                });
            }
        }

        return signed;
    }

    async function listParts(
        sessionId: string,
        signal?: AbortSignal,
    ): Promise<S3SessionStatusResponse> {
        const endpoint = `${safeBaseEndpoint()}/${validateSessionId(sessionId)}`;
        const response = await doFetch(endpoint, {
            method: 'GET',
            headers: controlHeaders(),
            credentials: 'same-origin',
            signal,
        });

        const payload = await parseJsonSafe(response);
        if (!response.ok) {
            const { code, error, message } = parseErrorPayload(payload, response.status);
            throw new FormHttpError(message, response.status, code ?? error, payload);
        }

        if (!isRecord(payload) || !Array.isArray(payload.uploaded)) {
            throw new FormHttpError(
                'Server returned an invalid multipart status response.',
                response.status,
                'invalid_response',
                payload,
            );
        }

        const uploaded: S3UploadedPart[] = [];
        for (const item of payload.uploaded) {
            if (
                isRecord(item) &&
                typeof item.partNumber === 'number' &&
                typeof item.size === 'number' &&
                typeof item.etag === 'string'
            ) {
                uploaded.push({
                    partNumber: item.partNumber,
                    size: item.size,
                    etag: item.etag,
                });
            }
        }

        return {
            status: typeof payload.status === 'string' ? payload.status : 'active',
            partSize: typeof payload.partSize === 'number' ? payload.partSize : 0,
            partCount: typeof payload.partCount === 'number' ? payload.partCount : 0,
            uploaded,
        };
    }

    async function uploadPart(
        presigned: S3PresignedPart,
        chunk: Blob,
        partOptions?: { signal?: AbortSignal; onProgress?: (loaded: number, total: number) => void },
    ): Promise<string> {
        if (!isValidPresignedUrl(presigned.url)) {
            throw new FormHttpError('Invalid presigned PUT URL.', 0, 'invalid_presigned_url');
        }

        if (canUseXhr && partOptions?.onProgress) {
            const res = await putPartViaXhr(
                presigned.url,
                chunk,
                presigned.headers,
                partOptions.signal,
                partOptions.onProgress,
            );
            if (res.status < 200 || res.status >= 300) {
                throw new FormHttpError(
                    `Part ${presigned.partNumber} upload failed (HTTP ${res.status}).`,
                    res.status,
                    res.status === 403 ? 'presigned_url_expired' : 'part_upload_failed',
                );
            }
            const etag = normalizeEtag(res.etag);
            if (!etag) {
                throw new FormHttpError(
                    `Missing ETag header for part ${presigned.partNumber}. Ensure bucket CORS exposes ETag.`,
                    res.status,
                    'missing_etag',
                );
            }
            return etag;
        }

        const safeHeaders: Record<string, string> = {};
        for (const [key, value] of Object.entries(presigned.headers)) {
            if (!FORBIDDEN_PUT_HEADERS.has(key.toLowerCase())) {
                safeHeaders[key] = value;
            }
        }

        const response = await doPutFetch(presigned.url, {
            method: 'PUT',
            headers: safeHeaders,
            body: chunk,
            signal: partOptions?.signal,
        });

        if (!response.ok) {
            throw new FormHttpError(
                `Part ${presigned.partNumber} upload failed (HTTP ${response.status}).`,
                response.status,
                response.status === 403 ? 'presigned_url_expired' : 'part_upload_failed',
            );
        }

        const etag = normalizeEtag(response.headers.get('ETag') ?? response.headers.get('etag'));
        if (!etag) {
            throw new FormHttpError(
                `Missing ETag header for part ${presigned.partNumber}. Ensure bucket CORS exposes ETag.`,
                response.status,
                'missing_etag',
            );
        }

        partOptions?.onProgress?.(chunk.size, chunk.size);
        return etag;
    }

    async function uploadMissingParts(
        uploadOpts: S3UploadPartsOptions,
    ): Promise<Array<{ partNumber: number; etag: string }>> {
        const {
            file,
            sessionId,
            partSize,
            partCount,
            alreadyUploaded = [],
            parallelParts = 4,
            signal,
            onProgress,
        } = uploadOpts;

        const completedMap = new Map<number, string>();
        const bytesByPart = new Map<number, number>();
        for (const existing of alreadyUploaded) {
            completedMap.set(existing.partNumber, existing.etag);
            bytesByPart.set(existing.partNumber, existing.size);
        }

        const reportAggregate = (): void => {
            if (!onProgress) {
                return;
            }
            let totalSent = 0;
            for (const bytes of bytesByPart.values()) {
                totalSent += bytes;
            }
            onProgress(Math.min(totalSent, file.size), file.size);
        };

        reportAggregate();

        const pendingPartNumbers: number[] = [];
        for (let partNumber = 1; partNumber <= partCount; partNumber += 1) {
            if (!completedMap.has(partNumber)) {
                pendingPartNumbers.push(partNumber);
            }
        }

        if (pendingPartNumbers.length === 0) {
            return Array.from(completedMap.entries())
                .sort(([a], [b]) => a - b)
                .map(([partNumber, etag]) => ({ partNumber, etag }));
        }

        const getChunk = (partNumber: number): Blob => {
            const start = (partNumber - 1) * partSize;
            const end = Math.min(start + partSize, file.size);
            return file.slice(start, end);
        };

        const concurrency = Math.max(1, Math.min(parallelParts, pendingPartNumbers.length));
        const presignBatchSize = Math.min(maxBatch, Math.max(concurrency * 2, 8));
        const presignedMap = new Map<number, S3PresignedPart>();
        const checksumCache = new Map<number, string | undefined>();
        let presignCursor = 0;
        let inFlightPresign: Promise<void> | null = null;

        const buildPresignEntry = async (
            partNumber: number,
            activeSignal: AbortSignal,
        ): Promise<S3PresignPartRequest> => {
            if (activeSignal.aborted) {
                throw buildAbortError();
            }
            if (checksumAlgorithm !== 'SHA256') {
                return { partNumber };
            }
            let cached = checksumCache.get(partNumber);
            if (!checksumCache.has(partNumber)) {
                cached = await computePartSha256Base64(getChunk(partNumber));
                if (activeSignal.aborted) {
                    throw buildAbortError();
                }
                checksumCache.set(partNumber, cached);
            }
            return cached !== undefined ? { partNumber, checksum: cached } : { partNumber };
        };

        const ensurePresigned = async (
            partNumber: number,
            activeSignal: AbortSignal,
        ): Promise<S3PresignedPart> => {
            while (!presignedMap.has(partNumber)) {
                if (activeSignal.aborted) {
                    throw buildAbortError();
                }
                if (inFlightPresign !== null) {
                    await inFlightPresign;
                    continue;
                }
                const batch: number[] = [];
                while (
                    presignCursor < pendingPartNumbers.length &&
                    batch.length < presignBatchSize
                ) {
                    const candidate = pendingPartNumbers[presignCursor];
                    presignCursor += 1;
                    if (
                        candidate !== undefined &&
                        !completedMap.has(candidate) &&
                        !presignedMap.has(candidate)
                    ) {
                        batch.push(candidate);
                    }
                }
                if (!batch.includes(partNumber)) {
                    batch.push(partNumber);
                }

                const task = (async (): Promise<void> => {
                    // Hash sequentially so peak memory stays bounded by active uploads.
                    const requests: S3PresignPartRequest[] = [];
                    for (const pn of batch) {
                        requests.push(await buildPresignEntry(pn, activeSignal));
                    }
                    const signedBatch = await presignParts(sessionId, requests, activeSignal);
                    for (const entry of signedBatch) {
                        presignedMap.set(entry.partNumber, entry);
                    }
                })();
                inFlightPresign = task;
                try {
                    await task;
                } finally {
                    if (inFlightPresign === task) {
                        inFlightPresign = null;
                    }
                }
                if (!presignedMap.has(partNumber)) {
                    throw new FormHttpError(
                        `Unable to presign part ${partNumber}.`,
                        0,
                        'presign_failed',
                    );
                }
            }
            const resolved = presignedMap.get(partNumber);
            if (!resolved) {
                throw new FormHttpError(
                    `Unable to presign part ${partNumber}.`,
                    0,
                    'presign_failed',
                );
            }
            return resolved;
        };

        let cursor = 0;
        let firstError: unknown = null;
        const internalController = new AbortController();

        const abortFromCaller = (): void => {
            internalController.abort(signal?.reason);
        };
        if (signal) {
            if (signal.aborted) {
                throw buildAbortError();
            }
            signal.addEventListener('abort', abortFromCaller, { once: true });
        }

        async function uploadSingleWithRetry(partNumber: number): Promise<void> {
            const chunk = getChunk(partNumber);
            let presigned = await ensurePresigned(partNumber, internalController.signal);
            let repersignedAfter403 = false;

            for (let attempt = 0; attempt <= maxRetries; attempt += 1) {
                if (internalController.signal.aborted) {
                    throw buildAbortError();
                }

                try {
                    const etag = await uploadPart(presigned, chunk, {
                        signal: internalController.signal,
                        onProgress: (loaded) => {
                            bytesByPart.set(partNumber, Math.min(loaded, chunk.size));
                            reportAggregate();
                        },
                    });
                    completedMap.set(partNumber, etag);
                    bytesByPart.set(partNumber, chunk.size);
                    checksumCache.delete(partNumber);
                    presignedMap.delete(partNumber);
                    reportAggregate();
                    return;
                } catch (err) {
                    if (internalController.signal.aborted) {
                        throw err;
                    }
                    bytesByPart.set(partNumber, 0);
                    reportAggregate();

                    // Re-presign immediately on HTTP 403 (expired presigned URL).
                    if (err instanceof FormHttpError && err.status === 403 && !repersignedAfter403) {
                        repersignedAfter403 = true;
                        const req = await buildPresignEntry(partNumber, internalController.signal);
                        const [fresh] = await presignParts(
                            sessionId,
                            [req],
                            internalController.signal,
                        );
                        if (!fresh) {
                            throw err;
                        }
                        presigned = fresh;
                        presignedMap.set(partNumber, fresh);
                        continue;
                    }

                    if (attempt >= maxRetries) {
                        throw err;
                    }

                    const delay =
                        retryDelays[Math.min(attempt, retryDelays.length - 1)] ?? 1000;
                    await sleep(delay, internalController.signal);
                }
            }
        }

        async function worker(): Promise<void> {
            while (firstError === null) {
                const idx = cursor;
                if (idx >= pendingPartNumbers.length) {
                    return;
                }
                cursor += 1;
                const partNumber = pendingPartNumbers[idx];
                if (partNumber === undefined) {
                    return;
                }
                try {
                    await uploadSingleWithRetry(partNumber);
                } catch (err) {
                    if (firstError === null) {
                        firstError = err;
                        internalController.abort(err);
                    }
                    return;
                }
            }
        }

        try {
            await Promise.all(Array.from({ length: concurrency }, () => worker()));
        } finally {
            if (signal) {
                signal.removeEventListener('abort', abortFromCaller);
            }
        }

        if (firstError !== null) {
            throw firstError;
        }

        return Array.from(completedMap.entries())
            .sort(([a], [b]) => a - b)
            .map(([partNumber, etag]) => ({ partNumber, etag }));
    }

    async function complete(
        sessionId: string,
        parts: ReadonlyArray<{ partNumber: number; etag: string }>,
        signal?: AbortSignal,
    ): Promise<S3CompleteResponse> {
        const endpoint = `${safeBaseEndpoint()}/${validateSessionId(sessionId)}/complete`;
        const contextToken = resolveToken(options.contextToken) ?? '';

        const response = await doFetch(endpoint, {
            method: 'POST',
            headers: controlHeaders({ 'Content-Type': 'application/json' }),
            credentials: 'same-origin',
            body: JSON.stringify({
                contextToken,
                parts,
            }),
            signal,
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
                'Server returned an invalid multipart completion response.',
                response.status,
                'invalid_response',
                payload,
            );
        }

        return { state: 'completed', response: payload };
    }

    async function result(sessionId: string, signal?: AbortSignal): Promise<S3CompleteResponse> {
        const endpoint = `${safeBaseEndpoint()}/${validateSessionId(sessionId)}/result`;
        const response = await doFetch(endpoint, {
            method: 'GET',
            headers: controlHeaders(),
            credentials: 'same-origin',
            signal,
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
                'Server returned an invalid multipart result response.',
                response.status,
                'invalid_response',
                payload,
            );
        }

        return { state: 'completed', response: payload };
    }

    async function abort(sessionId: string, signal?: AbortSignal): Promise<void> {
        const endpoint = `${safeBaseEndpoint()}/${validateSessionId(sessionId)}`;
        const response = await doFetch(endpoint, {
            method: 'DELETE',
            headers: controlHeaders(),
            credentials: 'same-origin',
            signal,
        });

        if (!response.ok && response.status !== 404 && response.status !== 410) {
            const payload = await parseJsonSafe(response);
            const { code, error, message } = parseErrorPayload(payload, response.status);
            throw new FormHttpError(message, response.status, code ?? error, payload);
        }
    }

    return {
        begin,
        presignParts,
        listParts,
        uploadPart,
        uploadMissingParts,
        complete,
        result,
        abort,
    };
}

import { getCurrentScope, onScopeDispose, toValue, type MaybeRefOrGetter } from 'vue';
import { formFetch, isAbortError } from '../engine/http';
import { getPathSegments, isSafeKey, setByPathMutable } from '../engine/path';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type { FormPartialCaptureConfig } from '../types';

export type { FormPartialCaptureConfig };

const PARTIAL_CAPTURE_TIMEOUT_MS = 4000;
const DEFAULT_BLUR_DEBOUNCE_MS = 250;
const MAX_KEEPALIVE_BYTES = 60_000;
const HTTP_SCHEME_RE = /^https?:\/\//i;

export interface UsePartialCaptureOptions {
    config: MaybeRefOrGetter<FormPartialCaptureConfig | null | undefined>;
    getContextToken?: () => string | null | undefined;
    debounceMs?: number;
    onError?: (error: unknown) => void;
}

export interface UsePartialCaptureReturn {
    captureNow: (values: Record<string, unknown>, lastStep?: string | null) => Promise<void>;
    onStepChange: (values: Record<string, unknown>, lastStep: string | null) => void;
    onFieldBlur: (
        values: Record<string, unknown>,
        fieldPath: string,
        lastStep?: string | null,
    ) => void;
    cancelPending: () => void;
    stop: () => void;
}

interface PartialCapturePayload {
    values: Record<string, unknown>;
    lastStep?: string;
}

function resolveSafePartialEndpoint(rawEndpoint: string | null | undefined): string | null {
    if (typeof window === 'undefined' || typeof rawEndpoint !== 'string') {
        return null;
    }
    const trimmed = rawEndpoint.trim();
    if (trimmed.length === 0 || trimmed !== rawEndpoint) {
        return null;
    }
    if (trimmed.startsWith('//')) {
        return null;
    }
    if (!trimmed.startsWith('/') && !HTTP_SCHEME_RE.test(trimmed)) {
        return null;
    }
    return sanitizeSameOriginUrl(trimmed);
}

function readOwnPath(
    root: Record<string, unknown>,
    segments: readonly string[],
): { found: boolean; value: unknown } {
    let current: unknown = root;

    for (const segment of segments) {
        if (!isSafeKey(segment) || current === null || current === undefined) {
            return { found: false, value: undefined };
        }
        if (Array.isArray(current)) {
            if (!/^\d+$/.test(segment)) {
                return { found: false, value: undefined };
            }
            const idx = Number(segment);
            if (idx >= current.length) {
                return { found: false, value: undefined };
            }
            current = current[idx];
            continue;
        }
        if (typeof current === 'object') {
            const record = current as Record<string, unknown>;
            if (!Object.prototype.hasOwnProperty.call(record, segment)) {
                return { found: false, value: undefined };
            }
            current = record[segment];
            continue;
        }
        return { found: false, value: undefined };
    }

    if (current === undefined) {
        return { found: false, value: undefined };
    }
    return { found: true, value: current };
}

function sanitizeSerializable(value: unknown, seen: WeakSet<object>): { ok: boolean; value: unknown } {
    if (
        value === null ||
        typeof value === 'string' ||
        typeof value === 'number' ||
        typeof value === 'boolean'
    ) {
        return { ok: true, value };
    }
    if (typeof value !== 'object') {
        return { ok: false, value: undefined };
    }
    if (typeof Blob !== 'undefined' && value instanceof Blob) {
        return { ok: false, value: undefined };
    }
    if (value instanceof Date) {
        return { ok: true, value: value.toISOString() };
    }
    if (seen.has(value)) {
        return { ok: false, value: undefined };
    }
    seen.add(value);
    try {
        if (Array.isArray(value)) {
            const items: unknown[] = [];
            for (const entry of value) {
                const sanitized = sanitizeSerializable(entry, seen);
                items.push(sanitized.ok ? sanitized.value : null);
            }
            return { ok: true, value: items };
        }
        const out: Record<string, unknown> = {};
        for (const [key, entry] of Object.entries(value as Record<string, unknown>)) {
            if (!isSafeKey(key)) {
                continue;
            }
            const sanitized = sanitizeSerializable(entry, seen);
            if (sanitized.ok) {
                out[key] = sanitized.value;
            }
        }
        return { ok: true, value: out };
    } finally {
        seen.delete(value);
    }
}

function normalizeAllowedPaths(fields: readonly string[]): string[][] {
    const seen = new Set<string>();
    const paths: string[][] = [];
    for (const rawField of fields) {
        if (typeof rawField !== 'string') {
            continue;
        }
        const segments = getPathSegments(rawField.trim());
        if (segments.length === 0 || !segments.every(isSafeKey)) {
            continue;
        }
        const canonical = segments.join('.');
        if (seen.has(canonical)) {
            continue;
        }
        seen.add(canonical);
        paths.push(segments);
    }
    return paths;
}

function extractAllowlistedValues(
    values: Record<string, unknown>,
    allowedPaths: readonly string[][],
): Record<string, unknown> {
    if (typeof values !== 'object' || values === null || Array.isArray(values)) {
        return {};
    }
    const payload: Record<string, unknown> = {};
    for (const segments of allowedPaths) {
        const result = readOwnPath(values, segments);
        if (!result.found) {
            continue;
        }
        const sanitized = sanitizeSerializable(result.value, new WeakSet<object>());
        if (!sanitized.ok) {
            continue;
        }
        setByPathMutable(payload, segments.join('.'), sanitized.value);
    }
    return payload;
}

function isFieldAllowlisted(fieldPath: string, allowedPaths: readonly string[][]): boolean {
    if (typeof fieldPath !== 'string') {
        return false;
    }
    const targetSegments = getPathSegments(fieldPath.trim());
    if (targetSegments.length === 0 || !targetSegments.every(isSafeKey)) {
        return false;
    }
    const targetKey = targetSegments.join('.');
    for (const allowedSegments of allowedPaths) {
        const allowedKey = allowedSegments.join('.');
        if (targetKey === allowedKey || targetKey.startsWith(`${allowedKey}.`)) {
            return true;
        }
    }
    return false;
}

function normalizeLastStep(lastStep: string | null | undefined): string | null {
    if (typeof lastStep !== 'string') {
        return null;
    }
    const trimmed = lastStep.trim();
    return trimmed.length > 0 ? trimmed : null;
}

export function usePartialCapture(options: UsePartialCaptureOptions): UsePartialCaptureReturn {
    const debounceMs =
        typeof options.debounceMs === 'number' &&
        Number.isFinite(options.debounceMs) &&
        options.debounceMs >= 0
            ? options.debounceMs
            : DEFAULT_BLUR_DEBOUNCE_MS;

    let debounceTimer: ReturnType<typeof setTimeout> | null = null;
    let activeAbort: AbortController | null = null;
    let lastSignature: string | null = null;
    let inFlightSignature: string | null = null;
    let disposed = false;

    function reportError(err: unknown): void {
        try {
            options.onError?.(err);
        } catch {
            // Consumer error callbacks must never break partial capture or form UX.
        }
    }

    function clearDebounceTimer(): void {
        if (debounceTimer !== null) {
            clearTimeout(debounceTimer);
            debounceTimer = null;
        }
    }

    function abortInFlight(): void {
        if (activeAbort !== null) {
            const controller = activeAbort;
            activeAbort = null;
            inFlightSignature = null;
            controller.abort();
        }
    }

    function resolveActiveConfig(): {
        endpoint: string;
        allowedPaths: string[][];
        config: FormPartialCaptureConfig;
    } | null {
        if (disposed || typeof window === 'undefined') {
            return null;
        }
        const config = toValue(options.config);
        if (!config?.enabled || !Array.isArray(config.fields) || config.fields.length === 0) {
            return null;
        }
        const endpoint = resolveSafePartialEndpoint(config.endpoint);
        if (!endpoint) {
            return null;
        }
        const allowedPaths = normalizeAllowedPaths(config.fields);
        if (allowedPaths.length === 0) {
            return null;
        }
        return { endpoint, allowedPaths, config };
    }

    function resolveContextToken(): string | undefined {
        try {
            const token = options.getContextToken?.();
            if (typeof token === 'string' && token.length > 0) {
                return token;
            }
        } catch {
            // Swallow context token getter errors so capture never interrupts form UX.
        }
        return undefined;
    }

    async function sendExtracted(
        filteredValues: Record<string, unknown>,
        lastStep: string | null,
    ): Promise<void> {
        const active = resolveActiveConfig();
        if (!active || Object.keys(filteredValues).length === 0) {
            return;
        }

        const payload: PartialCapturePayload = {
            values: filteredValues,
            ...(lastStep !== null ? { lastStep } : {}),
        };

        let signature: string;
        try {
            signature = JSON.stringify(payload);
        } catch {
            return;
        }

        if (signature === lastSignature || signature === inFlightSignature) {
            return;
        }

        const byteLength =
            typeof TextEncoder !== 'undefined'
                ? new TextEncoder().encode(signature).byteLength
                : signature.length;
        const keepalive = byteLength <= MAX_KEEPALIVE_BYTES;

        abortInFlight();
        const controller = new AbortController();
        activeAbort = controller;
        inFlightSignature = signature;
        const contextToken = resolveContextToken();

        try {
            await formFetch<void>(active.endpoint, {
                method: 'POST',
                contextToken,
                body: payload,
                timeoutMs: PARTIAL_CAPTURE_TIMEOUT_MS,
                keepalive,
                signal: controller.signal,
            });
            if (!disposed && !controller.signal.aborted) {
                lastSignature = signature;
            }
        } catch (err) {
            // Partial capture is strictly non-blocking; swallow network, HTTP, and abort errors.
            if (!disposed && !controller.signal.aborted && !isAbortError(err)) {
                lastSignature = null;
                reportError(err);
            }
        } finally {
            if (activeAbort === controller) {
                activeAbort = null;
                inFlightSignature = null;
            }
        }
    }

    async function captureNow(
        values: Record<string, unknown>,
        lastStep?: string | null,
    ): Promise<void> {
        clearDebounceTimer();
        const active = resolveActiveConfig();
        if (!active) {
            return;
        }
        const filtered = extractAllowlistedValues(values, active.allowedPaths);
        await sendExtracted(filtered, normalizeLastStep(lastStep));
    }

    function onStepChange(values: Record<string, unknown>, lastStep: string | null): void {
        const active = resolveActiveConfig();
        if (!active || !active.config.onStepChange) {
            return;
        }
        void captureNow(values, lastStep);
    }

    function onFieldBlur(
        values: Record<string, unknown>,
        fieldPath: string,
        lastStep?: string | null,
    ): void {
        const active = resolveActiveConfig();
        if (!active || !active.config.onBlur) {
            return;
        }
        if (!isFieldAllowlisted(fieldPath, active.allowedPaths)) {
            return;
        }
        const normalizedStep = normalizeLastStep(lastStep);

        clearDebounceTimer();
        const flush = (): void => {
            const currentActive = resolveActiveConfig();
            if (!currentActive || !currentActive.config.onBlur) {
                return;
            }
            const filtered = extractAllowlistedValues(values, currentActive.allowedPaths);
            if (Object.keys(filtered).length === 0) {
                return;
            }
            void sendExtracted(filtered, normalizedStep);
        };

        if (debounceMs <= 0) {
            flush();
            return;
        }

        debounceTimer = setTimeout(() => {
            debounceTimer = null;
            if (!disposed) {
                flush();
            }
        }, debounceMs);
    }

    function cancelPending(): void {
        clearDebounceTimer();
        abortInFlight();
    }

    function stop(): void {
        disposed = true;
        cancelPending();
    }

    if (getCurrentScope()) {
        onScopeDispose(stop);
    }

    return {
        captureNow,
        onStepChange,
        onFieldBlur,
        cancelPending,
        stop,
    };
}

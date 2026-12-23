import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { getFormHeaders } from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type {
    AnalyticsConfig,
    AnalyticsEventItem,
    AnalyticsEventType,
    UxEmitEvent,
} from '../types/ux';

const SAFE_IDENTIFIER_RE = /^[A-Za-z0-9_.\-*]+$/;
const REPEATER_INDEX_RE = /\.\d+(?=\.|$)/g;
const MAX_SERVER_BATCH_SIZE = 50;
const DEFAULT_MAX_EVENTS = 25;
const DEFAULT_FLUSH_MS = 5000;
const MAX_DWELL_MS = 1_800_000; // 30 minutes per focus clamp (E12 §6)
const MAX_DURATION_MS = 86_400_000;

export function normalizeAnalyticsPath(path: string | null | undefined): string | undefined {
    if (typeof path !== 'string' || path.length === 0) {
        return undefined;
    }
    const normalized = path.replace(REPEATER_INDEX_RE, '.*');
    if (normalized.length > 255 || !SAFE_IDENTIFIER_RE.test(normalized)) {
        return undefined;
    }
    return normalized;
}

function sanitizeIdentifier(raw: string | null | undefined, maxLen = 128): string | undefined {
    if (typeof raw !== 'string' || raw.length === 0 || raw.length > maxLen) {
        return undefined;
    }
    return SAFE_IDENTIFIER_RE.test(raw) ? raw : undefined;
}

function clampDurationMs(raw: number | undefined, maxMs: number): number | undefined {
    if (typeof raw !== 'number' || !Number.isFinite(raw) || raw < 0) {
        return undefined;
    }
    return Math.min(maxMs, Math.round(raw));
}

function createRandomSessionId(): string {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID().replace(/-/g, '').slice(0, 26);
    }
    return `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 16)}`.slice(0, 26);
}

export interface UseAnalyticsOptions {
    config: MaybeRefOrGetter<AnalyticsConfig | null | undefined>;
    formKey?: MaybeRefOrGetter<string | null | undefined>;
    getContextToken?: () => string | null | undefined;
    getLocale?: () => string | null | undefined;
    excludedFields?: MaybeRefOrGetter<readonly string[] | undefined>;
    fetchImpl?: typeof fetch;
    clock?: () => number;
    emitEvent?: UxEmitEvent;
}

export interface UseAnalyticsReturn {
    enabled: ComputedRef<boolean>;
    consent: Readonly<Ref<boolean>>;
    sessionId: string;
    grantConsent: () => void;
    revokeConsent: () => void;
    trackFormViewed: () => void;
    trackFormStarted: () => void;
    trackFieldFocus: (fieldPath: string) => void;
    trackFieldBlur: (fieldPath: string) => void;
    trackFieldChanged: (fieldPath: string) => void;
    trackFieldErrorShown: (fieldPath: string, ruleName?: string) => void;
    trackFieldCorrected: (fieldPath: string) => void;
    trackStepViewed: (stepName: string) => void;
    trackStepCompleted: (stepName: string, durationMs?: number) => void;
    trackStepDropped: (stepName: string) => void;
    trackValidationFailed: (fieldPath: string, ruleName?: string) => void;
    trackSubmitAttempted: () => void;
    trackFormSubmitted: () => void;
    trackExperimentExposed: (key: string, variant: string) => void;
    trackAbandoned: () => void;
    flush: (opts?: { useBeacon?: boolean }) => void;
}

/**
 * Privacy-preserving analytics collector matching E12 §6 & TelemetryController.
 * Never accepts or transmits field values — only `event_type`, normalized `field_path`,
 * `step_name`, `rule_name`, and clamped `duration_ms`.
 */
export function useAnalytics(options: UseAnalyticsOptions): UseAnalyticsReturn {
    const config = computed<AnalyticsConfig | null>(() => toValue(options.config) ?? null);
    const consentOverride = shallowRef<boolean | null>(null);
    const consent = computed<boolean>(
        () => consentOverride.value ?? config.value?.consent === true,
    );
    const enabled = computed<boolean>(() => config.value?.enabled === true && consent.value);

    // Random per-view session ID held in memory only (never written to cookies or storage).
    const sessionId = createRandomSessionId();
    const now = options.clock ?? (() => Date.now());

    const focusStartByPath = new Map<string, number>();
    const activeErrorPaths = new Set<string>();
    const exposedExperiments = new Set<string>();
    let formViewedSent = false;
    let formStartedSent = false;
    let formSubmitted = false;
    let lastFocusedPath: string | undefined;
    let buffer: AnalyticsEventItem[] = [];
    let flushTimer: ReturnType<typeof setTimeout> | null = null;
    let disposed = false;

    const maxEvents = computed<number>(() => {
        const raw = config.value?.maxEvents ?? DEFAULT_MAX_EVENTS;
        return Math.max(1, Math.min(MAX_SERVER_BATCH_SIZE, Math.floor(raw)));
    });

    const flushMs = computed<number>(() => {
        const raw = config.value?.flushMs ?? DEFAULT_FLUSH_MS;
        return Math.max(100, Math.floor(raw));
    });

    const excludedSet = computed<Set<string>>(() => {
        const set = new Set<string>();
        for (const path of config.value?.excludeFields ?? []) {
            const norm = normalizeAnalyticsPath(path);
            if (norm) {
                set.add(norm);
            }
        }
        for (const path of toValue(options.excludedFields) ?? []) {
            const norm = normalizeAnalyticsPath(path);
            if (norm) {
                set.add(norm);
            }
        }
        return set;
    });

    function resolveEndpoint(): string | null {
        const explicit = config.value?.endpoint;
        if (explicit) {
            return sanitizeSameOriginUrl(explicit);
        }
        const formKey = toValue(options.formKey);
        if (typeof formKey === 'string' && formKey.length > 0 && SAFE_IDENTIFIER_RE.test(formKey)) {
            return sanitizeSameOriginUrl(`/_form-builder/${encodeURIComponent(formKey)}/telemetry`);
        }
        return null;
    }

    function clearTimer(): void {
        if (flushTimer !== null) {
            clearTimeout(flushTimer);
            flushTimer = null;
        }
    }

    function dispatchBatch(events: AnalyticsEventItem[], useBeacon: boolean): void {
        if (events.length === 0 || !enabled.value) {
            return;
        }
        const endpoint = resolveEndpoint();
        if (!endpoint) {
            return;
        }

        const contextToken = options.getContextToken?.() ?? undefined;
        const bodyObject: { contextToken?: string; events: AnalyticsEventItem[] } = {
            ...(contextToken ? { contextToken } : {}),
            events,
        };
        const serialized = JSON.stringify(bodyObject);

        if (
            useBeacon &&
            typeof navigator !== 'undefined' &&
            typeof navigator.sendBeacon === 'function' &&
            typeof Blob !== 'undefined'
        ) {
            try {
                const blob = new Blob([serialized], { type: 'application/json' });
                if (navigator.sendBeacon(endpoint, blob)) {
                    return;
                }
            } catch {
                // Fall through to fetch(keepalive) silently.
            }
        }

        const doFetch = options.fetchImpl ?? (typeof fetch === 'function' ? fetch : null);
        if (!doFetch) {
            return;
        }

        try {
            const headers = getFormHeaders(
                contextToken,
                { 'Content-Type': 'application/json' },
                options.getLocale?.() ?? undefined,
            );
            void doFetch(endpoint, {
                method: 'POST',
                headers,
                body: JSON.stringify({ events }),
                credentials: 'same-origin',
                keepalive: true,
            }).catch(() => {
                // Analytics is strictly non-blocking; swallow failures silently.
            });
        } catch {
            // Swallow synchronous fetch errors.
        }
    }

    function flush(flushOpts?: { useBeacon?: boolean }): void {
        clearTimer();
        if (buffer.length === 0) {
            return;
        }
        if (!enabled.value) {
            buffer = [];
            return;
        }
        const pending = buffer;
        buffer = [];
        const useBeacon = flushOpts?.useBeacon ?? false;
        for (let i = 0; i < pending.length; i += MAX_SERVER_BATCH_SIZE) {
            dispatchBatch(pending.slice(i, i + MAX_SERVER_BATCH_SIZE), useBeacon);
        }
    }

    function scheduleFlush(): void {
        if (flushTimer !== null || disposed) {
            return;
        }
        flushTimer = setTimeout(() => {
            flushTimer = null;
            flush({ useBeacon: false });
        }, flushMs.value);
    }

    function enqueue(
        eventType: AnalyticsEventType,
        meta?: {
            fieldPath?: string;
            stepName?: string;
            ruleName?: string;
            durationMs?: number;
            maxDurationMs?: number;
        },
    ): boolean {
        if (disposed || !enabled.value) {
            return false;
        }

        const normalizedField = meta?.fieldPath
            ? normalizeAnalyticsPath(meta.fieldPath)
            : undefined;
        if (meta?.fieldPath && (!normalizedField || excludedSet.value.has(normalizedField))) {
            return false;
        }

        // Strict allowlist: never include values or unexpected keys.
        const item: AnalyticsEventItem = {
            event_type: eventType,
        };
        if (normalizedField) {
            item.field_path = normalizedField;
        }
        const stepName = sanitizeIdentifier(meta?.stepName);
        if (stepName) {
            item.step_name = stepName;
        }
        const ruleName = sanitizeIdentifier(meta?.ruleName);
        if (ruleName) {
            item.rule_name = ruleName;
        }
        const duration = clampDurationMs(meta?.durationMs, meta?.maxDurationMs ?? MAX_DURATION_MS);
        if (duration !== undefined) {
            item.duration_ms = duration;
        }

        buffer.push(item);
        if (buffer.length >= maxEvents.value) {
            flush({ useBeacon: false });
        } else {
            scheduleFlush();
        }
        return true;
    }

    function grantConsent(): void {
        consentOverride.value = true;
    }

    function revokeConsent(): void {
        consentOverride.value = false;
        buffer = [];
        clearTimer();
        focusStartByPath.clear();
    }

    function trackFormViewed(): void {
        if (formViewedSent) {
            return;
        }
        if (enqueue('form_viewed')) {
            formViewedSent = true;
        }
    }

    function trackFormStarted(): void {
        if (formStartedSent) {
            return;
        }
        if (enqueue('form_started')) {
            formStartedSent = true;
        }
    }

    function trackFieldFocus(fieldPath: string): void {
        const norm = normalizeAnalyticsPath(fieldPath);
        if (!norm || excludedSet.value.has(norm)) {
            return;
        }
        trackFormStarted();
        lastFocusedPath = norm;
        focusStartByPath.set(norm, now());
        enqueue('field_focus', { fieldPath: norm });
    }

    function trackFieldBlur(fieldPath: string): void {
        const norm = normalizeAnalyticsPath(fieldPath);
        if (!norm || excludedSet.value.has(norm)) {
            return;
        }
        const startedAt = focusStartByPath.get(norm);
        focusStartByPath.delete(norm);
        const dwell = startedAt !== undefined ? Math.max(0, now() - startedAt) : undefined;
        enqueue('field_blur', {
            fieldPath: norm,
            durationMs: dwell,
            maxDurationMs: MAX_DWELL_MS,
        });
    }

    function trackFieldChanged(fieldPath: string): void {
        trackFormStarted();
        enqueue('field_changed', { fieldPath });
    }

    function trackFieldErrorShown(fieldPath: string, ruleName?: string): void {
        const norm = normalizeAnalyticsPath(fieldPath);
        if (!norm || excludedSet.value.has(norm)) {
            return;
        }
        activeErrorPaths.add(norm);
        enqueue('field_error_shown', { fieldPath: norm, ruleName });
    }

    function trackFieldCorrected(fieldPath: string): void {
        const norm = normalizeAnalyticsPath(fieldPath);
        if (!norm || !activeErrorPaths.has(norm)) {
            return;
        }
        activeErrorPaths.delete(norm);
        enqueue('field_corrected', { fieldPath: norm });
    }

    function trackStepViewed(stepName: string): void {
        enqueue('step_viewed', { stepName });
    }

    function trackStepCompleted(stepName: string, durationMs?: number): void {
        enqueue('step_completed', { stepName, durationMs });
    }

    function trackStepDropped(stepName: string): void {
        enqueue('step_dropped', { stepName });
    }

    function trackValidationFailed(fieldPath: string, ruleName?: string): void {
        enqueue('validation_failed', { fieldPath, ruleName });
    }

    function trackSubmitAttempted(): void {
        enqueue('submit_attempted');
    }

    function trackFormSubmitted(): void {
        formSubmitted = true;
        flush({ useBeacon: false });
    }

    function trackExperimentExposed(key: string, variant: string): void {
        const token = `${key}:${variant}`;
        if (exposedExperiments.has(token)) {
            return;
        }
        const safeKey = sanitizeIdentifier(key, 255);
        const safeVariant = sanitizeIdentifier(variant, 128);
        if (!safeKey || !safeVariant) {
            return;
        }
        if (enqueue('experiment_exposed', { fieldPath: safeKey, ruleName: safeVariant })) {
            exposedExperiments.add(token);
            options.emitEvent?.('experiment-exposed', { key: safeKey, variant: safeVariant });
        }
    }

    function trackAbandoned(): void {
        if (formSubmitted) {
            return;
        }
        enqueue('form_abandoned', { fieldPath: lastFocusedPath });
        flush({ useBeacon: true });
    }

    const onVisibilityChange = (): void => {
        if (typeof document !== 'undefined' && document.visibilityState === 'hidden') {
            flush({ useBeacon: true });
        }
    };

    const onPageHide = (): void => {
        trackAbandoned();
    };

    if (typeof window !== 'undefined' && typeof document !== 'undefined') {
        document.addEventListener('visibilitychange', onVisibilityChange);
        window.addEventListener('pagehide', onPageHide);
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            flush({ useBeacon: true });
            disposed = true;
            clearTimer();
            focusStartByPath.clear();
            if (typeof document !== 'undefined') {
                document.removeEventListener('visibilitychange', onVisibilityChange);
            }
            if (typeof window !== 'undefined') {
                window.removeEventListener('pagehide', onPageHide);
            }
        });
    }

    return {
        enabled,
        consent: readonly(consent),
        sessionId,
        grantConsent,
        revokeConsent,
        trackFormViewed,
        trackFormStarted,
        trackFieldFocus,
        trackFieldBlur,
        trackFieldChanged,
        trackFieldErrorShown,
        trackFieldCorrected,
        trackStepViewed,
        trackStepCompleted,
        trackStepDropped,
        trackValidationFailed,
        trackSubmitAttempted,
        trackFormSubmitted,
        trackExperimentExposed,
        trackAbandoned,
        flush,
    };
}

import { getCurrentScope, onScopeDispose, toValue, type MaybeRefOrGetter } from 'vue';
import { formFetch } from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type {
    FormTelemetryConfig,
    FormTelemetryController,
    TelemetryEventPayload,
    TelemetryEventType,
} from '../types';

const MAX_DURATION_MS = 86_400_000;
const MAX_BATCH_SIZE = 25;
const TELEMETRY_TIMEOUT_MS = 4000;

export interface UseFormTelemetryOptions {
    config: MaybeRefOrGetter<FormTelemetryConfig | null | undefined>;
    formId: MaybeRefOrGetter<string>;
    getContextToken?: () => string | null | undefined;
    enabled?: MaybeRefOrGetter<boolean>;
}

export interface UseFormTelemetryReturn extends FormTelemetryController {
    flush: (options?: { keepalive?: boolean }) => void;
}

interface QueuedBatch {
    endpoint: string;
    contextToken: string | undefined;
    formId: string;
    events: TelemetryEventPayload[];
}

function buildPayload(
    eventType: TelemetryEventType,
    extras?: {
        stepName?: string;
        fieldPath?: string;
        ruleName?: string;
        durationMs?: number;
    },
): TelemetryEventPayload {
    const payload: TelemetryEventPayload = {
        event_type: eventType,
    };

    if (typeof extras?.stepName === 'string' && extras.stepName.length > 0) {
        payload.step_name = extras.stepName;
    }
    if (typeof extras?.fieldPath === 'string' && extras.fieldPath.length > 0) {
        payload.field_path = extras.fieldPath;
    }
    if (typeof extras?.ruleName === 'string' && extras.ruleName.length > 0) {
        payload.rule_name = extras.ruleName;
    }
    if (
        typeof extras?.durationMs === 'number' &&
        Number.isFinite(extras.durationMs) &&
        extras.durationMs >= 0
    ) {
        payload.duration_ms = Math.min(MAX_DURATION_MS, Math.max(0, Math.round(extras.durationMs)));
    }

    return payload;
}

export function useFormTelemetry(options: UseFormTelemetryOptions): UseFormTelemetryReturn {
    const viewedFormIds = new Set<string>();
    let disposed = false;
    let permanentlyClosed = false;
    let flushScheduled = false;
    let pendingBatch: QueuedBatch | null = null;

    function resolveEndpoint(allowAfterDispose = false): string | null {
        if (permanentlyClosed || (disposed && !allowAfterDispose) || typeof window === 'undefined') {
            return null;
        }
        const explicitEnabled = toValue(options.enabled);
        if (explicitEnabled === false) {
            return null;
        }
        const config = toValue(options.config);
        if (!config?.enabled) {
            return null;
        }
        return sanitizeSameOriginUrl(config.endpoint);
    }

    function resolveContextToken(): string | undefined {
        try {
            const rawToken = options.getContextToken?.();
            if (typeof rawToken === 'string' && rawToken.length > 0) {
                return rawToken;
            }
        } catch {
            // Swallow token getter errors so telemetry never interrupts form UX.
        }
        return undefined;
    }

    function sendBatch(
        endpoint: string,
        contextToken: string | undefined,
        events: TelemetryEventPayload[],
        keepalive: boolean,
    ): void {
        if (events.length === 0) {
            return;
        }
        try {
            void formFetch<void>(endpoint, {
                method: 'POST',
                contextToken,
                body: { events },
                timeoutMs: TELEMETRY_TIMEOUT_MS,
                ...(keepalive ? { keepalive: true } : {}),
            }).catch(() => {
                // Telemetry is strictly non-blocking; swallow network/HTTP errors silently.
            });
        } catch {
            // Swallow synchronous fetch errors so telemetry never interrupts form UX.
        }
    }

    function flush(flushOptions?: { keepalive?: boolean }): void {
        flushScheduled = false;
        if (!pendingBatch || pendingBatch.events.length === 0) {
            pendingBatch = null;
            return;
        }
        const batch = pendingBatch;
        pendingBatch = null;
        const keepalive = flushOptions?.keepalive ?? true;
        for (let i = 0; i < batch.events.length; i += MAX_BATCH_SIZE) {
            sendBatch(
                batch.endpoint,
                batch.contextToken,
                batch.events.slice(i, i + MAX_BATCH_SIZE),
                keepalive,
            );
        }
    }

    function enqueue(payload: TelemetryEventPayload, allowAfterDispose = false): boolean {
        const endpoint = resolveEndpoint(allowAfterDispose);
        if (!endpoint) {
            return false;
        }
        const contextToken = resolveContextToken();
        const formId = toValue(options.formId);

        if (disposed && allowAfterDispose) {
            sendBatch(endpoint, contextToken, [payload], true);
            return true;
        }

        if (
            pendingBatch &&
            (pendingBatch.endpoint !== endpoint ||
                pendingBatch.contextToken !== contextToken ||
                pendingBatch.formId !== formId)
        ) {
            flush({ keepalive: false });
        }

        if (!pendingBatch) {
            pendingBatch = {
                endpoint,
                contextToken,
                formId,
                events: [],
            };
        }

        pendingBatch.events.push(payload);

        if (pendingBatch.events.length >= MAX_BATCH_SIZE) {
            flush({ keepalive: false });
            return true;
        }

        if (!flushScheduled) {
            flushScheduled = true;
            queueMicrotask(() => {
                if (flushScheduled) {
                    flush({ keepalive: false });
                }
            });
        }

        return true;
    }

    const onPageHide = (): void => {
        flush({ keepalive: true });
    };

    if (getCurrentScope()) {
        if (typeof window !== 'undefined') {
            window.addEventListener('pagehide', onPageHide);
        }
        onScopeDispose(() => {
            if (typeof window !== 'undefined') {
                window.removeEventListener('pagehide', onPageHide);
            }
            flush({ keepalive: true });
            disposed = true;
            // Allow sibling onScopeDispose hooks (Vue runs them FIFO) in the same turn
            // to emit step_dropped before closing permanently.
            queueMicrotask(() => {
                permanentlyClosed = true;
            });
        });
    }

    function trackFormViewed(): void {
        const formId = toValue(options.formId);
        if (viewedFormIds.has(formId)) {
            return;
        }
        if (enqueue(buildPayload('form_viewed'))) {
            viewedFormIds.add(formId);
        }
    }

    function trackStepCompleted(stepName: string, durationMs?: number): void {
        enqueue(buildPayload('step_completed', { stepName, durationMs }));
    }

    function trackStepDropped(stepName: string): void {
        enqueue(buildPayload('step_dropped', { stepName }), true);
    }

    function trackValidationFailed(fieldPath: string, ruleName?: string): void {
        enqueue(buildPayload('validation_failed', { fieldPath, ruleName }));
    }

    /**
     * Client opt-in helper for custom backends. The built-in FormTelemetryController
     * records `form_submitted` server-side on commit and rejects client-forged submissions.
     */
    function trackFormSubmitted(durationMs?: number): void {
        enqueue(buildPayload('form_submitted', { durationMs }));
    }

    return {
        trackFormViewed,
        trackStepCompleted,
        trackStepDropped,
        trackValidationFailed,
        trackFormSubmitted,
        flush,
    };
}

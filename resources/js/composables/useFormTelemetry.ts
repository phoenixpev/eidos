import { getCurrentScope, onScopeDispose, toValue, type MaybeRefOrGetter } from 'vue';
import { formFetch } from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type {
    FormTelemetryConfig,
    FormTelemetryController,
    TelemetryEventPayload,
    TelemetryEventType,
} from '../types';

export interface UseFormTelemetryOptions {
    config: MaybeRefOrGetter<FormTelemetryConfig | null | undefined>;
    formId: MaybeRefOrGetter<string>;
    getContextToken?: () => string | null | undefined;
    enabled?: MaybeRefOrGetter<boolean>;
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
        payload.duration_ms = Math.round(extras.durationMs);
    }

    return payload;
}

export function useFormTelemetry(options: UseFormTelemetryOptions): FormTelemetryController {
    const viewedFormIds = new Set<string>();
    let disposed = false;

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
        });
    }

    function resolveEndpoint(): string | null {
        if (disposed || typeof window === 'undefined') {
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

    function sendEvent(payload: TelemetryEventPayload): boolean {
        const endpoint = resolveEndpoint();
        if (!endpoint) {
            return false;
        }

        let contextToken: string | undefined;
        try {
            const rawToken = options.getContextToken?.();
            if (typeof rawToken === 'string' && rawToken.length > 0) {
                contextToken = rawToken;
            }
        } catch {
            contextToken = undefined;
        }

        try {
            void formFetch<void>(endpoint, {
                method: 'POST',
                contextToken,
                body: payload,
            }).catch(() => {
                // Telemetry is strictly non-blocking; swallow network/HTTP errors silently.
            });
            return true;
        } catch {
            // Swallow synchronous fetch errors so telemetry never interrupts form UX.
            return false;
        }
    }

    function trackFormViewed(): void {
        const formId = toValue(options.formId);
        if (viewedFormIds.has(formId)) {
            return;
        }
        if (sendEvent(buildPayload('form_viewed'))) {
            viewedFormIds.add(formId);
        }
    }

    function trackStepCompleted(stepName: string, durationMs?: number): void {
        sendEvent(buildPayload('step_completed', { stepName, durationMs }));
    }

    function trackStepDropped(stepName: string): void {
        sendEvent(buildPayload('step_dropped', { stepName }));
    }

    function trackValidationFailed(fieldPath: string, ruleName?: string): void {
        sendEvent(buildPayload('validation_failed', { fieldPath, ruleName }));
    }

    function trackFormSubmitted(durationMs?: number): void {
        sendEvent(buildPayload('form_submitted', { durationMs }));
    }

    return {
        trackFormViewed,
        trackStepCompleted,
        trackStepDropped,
        trackValidationFailed,
        trackFormSubmitted,
    };
}

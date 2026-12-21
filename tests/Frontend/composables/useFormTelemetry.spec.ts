import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, effectScope, h, onScopeDispose, ref } from 'vue';
import {
    useFormTelemetry,
    type UseFormTelemetryOptions,
    type UseFormTelemetryReturn,
} from '@/composables/useFormTelemetry';

function okNoContent(): Response {
    return new Response(null, { status: 204 });
}

interface ParsedBatchCall {
    url: string;
    method: string;
    headers: Headers;
    keepalive: boolean | undefined;
    events: Array<Record<string, unknown>>;
    body: Record<string, unknown>;
}

function parseFetchCall(mock: ReturnType<typeof vi.fn<typeof fetch>>, index = 0): ParsedBatchCall {
    const call = mock.mock.calls[index];
    expect(call).toBeDefined();
    const [rawUrl, init] = call ?? ['', undefined];
    const body = JSON.parse(String(init?.body ?? '{}')) as Record<string, unknown>;
    const events = Array.isArray(body.events)
        ? (body.events as Array<Record<string, unknown>>)
        : [];
    return {
        url: String(rawUrl),
        method: init?.method ?? 'GET',
        headers: new Headers(init?.headers),
        keepalive: init?.keepalive,
        events,
        body,
    };
}

function mountTelemetry(options: UseFormTelemetryOptions): {
    telemetry: UseFormTelemetryReturn;
    unmount: () => void;
} {
    let telemetry!: UseFormTelemetryReturn;
    const Host = defineComponent({
        setup() {
            telemetry = useFormTelemetry(options);
            return () => h('div');
        },
    });
    const wrapper = mount(Host);
    return {
        telemetry,
        unmount: () => wrapper.unmount(),
    };
}

describe('useFormTelemetry', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('fires form_viewed only once per formId and batches into { events: [...] } with X-Form-Context-Token', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);

        const formId = ref('contact-form');
        const token = ref('ctx-tok-abc');
        const { telemetry, unmount } = mountTelemetry({
            config: { enabled: true, endpoint: '/_form-builder/contact/telemetry' },
            formId,
            getContextToken: () => token.value,
            enabled: true,
        });

        telemetry.trackFormViewed();
        telemetry.trackFormViewed();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const first = parseFetchCall(fetchMock, 0);
        expect(first.url).toBe('/_form-builder/contact/telemetry');
        expect(first.method).toBe('POST');
        expect(first.headers.get('X-Form-Context-Token')).toBe('ctx-tok-abc');
        expect(first.body).toEqual({ events: [{ event_type: 'form_viewed' }] });

        // Switching formId and token synchronously flushes distinct batches without token bleed
        telemetry.trackValidationFailed('email', 'required');
        formId.value = 'support-form';
        token.value = 'ctx-tok-support';
        telemetry.trackFormViewed();
        telemetry.trackFormViewed();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(3);
        const second = parseFetchCall(fetchMock, 1);
        expect(second.headers.get('X-Form-Context-Token')).toBe('ctx-tok-abc');
        expect(second.events).toEqual([
            { event_type: 'validation_failed', field_path: 'email', rule_name: 'required' },
        ]);

        const third = parseFetchCall(fetchMock, 2);
        expect(third.headers.get('X-Form-Context-Token')).toBe('ctx-tok-support');
        expect(third.events).toEqual([{ event_type: 'form_viewed' }]);

        unmount();
    });

    it('refuses cross-origin and unsafe endpoints without calling fetch or leaking X-Form-Context-Token', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);

        const unsafeEndpoints: Array<string | null> = [
            'https://evil.example/telemetry',
            'http://attacker.invalid/collect',
            '//evil.example/telemetry',
            'javascript:alert(1)',
            '/_form-builder\\evil/telemetry',
            '',
            null,
        ];

        for (const endpoint of unsafeEndpoints) {
            const { telemetry, unmount } = mountTelemetry({
                config: { enabled: true, endpoint },
                formId: 'contact-form',
                getContextToken: () => 'secret-token',
                enabled: true,
            });
            telemetry.trackFormViewed();
            telemetry.trackStepCompleted('step-1', 1200);
            telemetry.trackStepDropped('step-1');
            telemetry.trackValidationFailed('email', 'required');
            telemetry.trackFormSubmitted(5000);
            telemetry.flush({ keepalive: true });
            unmount();
        }

        await flushPromises();
        expect(fetchMock).not.toHaveBeenCalled();

        // Same-origin absolute URL normalizes to relative path
        const sameOriginUrl = `${window.location.origin}/_form-builder/contact/telemetry?v=1`;
        const { telemetry, unmount } = mountTelemetry({
            config: { enabled: true, endpoint: sameOriginUrl },
            formId: 'contact-form',
            getContextToken: () => 'ctx-ok',
            enabled: true,
        });
        telemetry.trackFormViewed();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const call = parseFetchCall(fetchMock, 0);
        expect(call.url).toBe('/_form-builder/contact/telemetry?v=1');
        expect(call.headers.get('X-Form-Context-Token')).toBe('ctx-ok');
        unmount();
    });

    it('batches strictly allowlisted non-PII keys and clamps duration_ms to [0, 86_400_000]', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);

        const { telemetry, unmount } = mountTelemetry({
            config: { enabled: true, endpoint: '/_form-builder/intake/telemetry' },
            formId: 'intake-form',
            getContextToken: () => 'ctx-intake',
        });

        telemetry.trackFormViewed();
        telemetry.trackStepCompleted('details', 1534.7);
        telemetry.trackStepDropped('billing');
        telemetry.trackValidationFailed('email', 'email');
        telemetry.trackFormSubmitted(8920.2);

        // Invalid optional fields omitted; huge duration clamped to 86_400_000
        telemetry.trackStepCompleted('review', -10);
        telemetry.trackStepCompleted('huge', 999_999_999);
        telemetry.trackValidationFailed('phone', '');
        telemetry.trackFormSubmitted(Number.NaN);
        telemetry.trackFormSubmitted(Number.POSITIVE_INFINITY);

        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        const batch = parseFetchCall(fetchMock, 0);
        expect(batch.events).toEqual([
            { event_type: 'form_viewed' },
            { event_type: 'step_completed', step_name: 'details', duration_ms: 1535 },
            { event_type: 'step_dropped', step_name: 'billing' },
            { event_type: 'validation_failed', field_path: 'email', rule_name: 'email' },
            { event_type: 'form_submitted', duration_ms: 8920 },
            { event_type: 'step_completed', step_name: 'review' },
            { event_type: 'step_completed', step_name: 'huge', duration_ms: 86_400_000 },
            { event_type: 'validation_failed', field_path: 'phone' },
            { event_type: 'form_submitted' },
            { event_type: 'form_submitted' },
        ]);

        const allowedKeys = new Set([
            'event_type',
            'step_name',
            'field_path',
            'rule_name',
            'duration_ms',
        ]);
        for (const event of batch.events) {
            for (const key of Object.keys(event)) {
                expect(allowedKeys.has(key)).toBe(true);
            }
        }

        unmount();
    });

    it('chunks batches at max 25 events per POST', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);

        const { telemetry, unmount } = mountTelemetry({
            config: { enabled: true, endpoint: '/_form-builder/bulk/telemetry' },
            formId: 'bulk-form',
            getContextToken: () => 'ctx-bulk',
        });

        for (let i = 0; i < 28; i += 1) {
            telemetry.trackValidationFailed(`field_${i}`, 'validation');
        }
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        const first = parseFetchCall(fetchMock, 0);
        const second = parseFetchCall(fetchMock, 1);
        expect(first.events).toHaveLength(25);
        expect(second.events).toHaveLength(3);
        expect(first.events[0]?.field_path).toBe('field_0');
        expect(first.events[24]?.field_path).toBe('field_24');
        expect(second.events[0]?.field_path).toBe('field_25');
        expect(second.events[2]?.field_path).toBe('field_27');

        unmount();
    });

    it('flushes immediately with keepalive: true on flush() and pagehide', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);

        const { telemetry, unmount } = mountTelemetry({
            config: { enabled: true, endpoint: '/_form-builder/contact/telemetry' },
            formId: 'contact-form',
            getContextToken: () => 'ctx-keepalive',
        });

        telemetry.trackFormViewed();
        telemetry.flush();

        // Synchronous dispatch before microtask checkpoint
        expect(fetchMock).toHaveBeenCalledTimes(1);
        const flushCall = parseFetchCall(fetchMock, 0);
        expect(flushCall.keepalive).toBe(true);
        expect(flushCall.events).toEqual([{ event_type: 'form_viewed' }]);

        telemetry.trackStepDropped('details');
        window.dispatchEvent(new Event('pagehide'));

        expect(fetchMock).toHaveBeenCalledTimes(2);
        const pageHideCall = parseFetchCall(fetchMock, 1);
        expect(pageHideCall.keepalive).toBe(true);
        expect(pageHideCall.events).toEqual([
            { event_type: 'step_dropped', step_name: 'details' },
        ]);

        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(2);
        unmount();
    });

    it('allows trackStepDropped from sibling FIFO onScopeDispose hooks while blocking post-unmount form_submitted', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);

        const scope = effectScope();
        let telemetry!: UseFormTelemetryReturn;
        scope.run(() => {
            telemetry = useFormTelemetry({
                config: { enabled: true, endpoint: '/_form-builder/wizard/telemetry' },
                formId: 'wizard-form',
                getContextToken: () => 'ctx-wizard',
            });
            onScopeDispose(() => {
                // Runs AFTER useFormTelemetry's own onScopeDispose due to Vue FIFO ordering
                telemetry.trackStepDropped('payment');
            });
        });

        scope.stop();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        const dropCall = parseFetchCall(fetchMock, 0);
        expect(dropCall.keepalive).toBe(true);
        expect(dropCall.events).toEqual([{ event_type: 'step_dropped', step_name: 'payment' }]);

        // Non-drop events after dispose are dropped
        telemetry.trackFormSubmitted(500);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // After the microtask turn, permanentlyClosed blocks late step_dropped calls too
        telemetry.trackStepDropped('late');
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it('swallows rejected and synchronous fetch errors silently without throwing', async () => {
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockRejectedValueOnce(new TypeError('Failed to fetch'))
            .mockImplementationOnce(() => {
                throw new Error('Sync failure');
            });
        vi.stubGlobal('fetch', fetchMock);

        const { telemetry, unmount } = mountTelemetry({
            config: { enabled: true, endpoint: '/_form-builder/contact/telemetry' },
            formId: 'contact-form',
            getContextToken: () => 'ctx-err',
        });

        expect(() => telemetry.trackFormViewed()).not.toThrow();
        expect(() => telemetry.flush()).not.toThrow();
        expect(() => telemetry.trackFormSubmitted(200)).not.toThrow();
        expect(() => telemetry.flush()).not.toThrow();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        unmount();
    });

    it('respects enabled: false and config.enabled: false', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);

        const enabled = ref(false);
        const first = mountTelemetry({
            config: { enabled: true, endpoint: '/_form-builder/contact/telemetry' },
            formId: 'contact-form',
            getContextToken: () => 'ctx-disabled',
            enabled,
        });

        first.telemetry.trackFormViewed();
        first.telemetry.trackFormSubmitted(100);
        await flushPromises();
        expect(fetchMock).not.toHaveBeenCalled();

        // Enabling afterwards allows tracking (form_viewed was not falsely marked sent)
        enabled.value = true;
        first.telemetry.trackFormViewed();
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        first.unmount();

        // Disposed scope stops sending
        first.telemetry.trackFormSubmitted(500);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // config.enabled === false overrides explicit enabled: true
        const second = mountTelemetry({
            config: { enabled: false, endpoint: '/_form-builder/contact/telemetry' },
            formId: 'other-form',
            enabled: true,
        });
        second.telemetry.trackFormViewed();
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        second.unmount();
    });

    it('is a safe no-op during SSR when window is undefined', () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);
        vi.stubGlobal('window', undefined);

        const telemetry = useFormTelemetry({
            config: { enabled: true, endpoint: '/_form-builder/contact/telemetry' },
            formId: 'ssr-form',
            getContextToken: () => 'ctx-ssr',
            enabled: true,
        });

        expect(() => telemetry.trackFormViewed()).not.toThrow();
        expect(() => telemetry.trackStepCompleted('s1', 50)).not.toThrow();
        expect(() => telemetry.trackStepDropped('s1')).not.toThrow();
        expect(() => telemetry.trackValidationFailed('name', 'required')).not.toThrow();
        expect(() => telemetry.trackFormSubmitted(100)).not.toThrow();
        expect(() => telemetry.flush({ keepalive: true })).not.toThrow();
        expect(fetchMock).not.toHaveBeenCalled();
    });
});

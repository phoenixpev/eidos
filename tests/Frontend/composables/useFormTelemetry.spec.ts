import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, ref } from 'vue';
import {
    useFormTelemetry,
    type UseFormTelemetryOptions,
} from '@/composables/useFormTelemetry';
import type { FormTelemetryController } from '@/types';

function okNoContent(): Response {
    return new Response(null, { status: 204 });
}

function parseFetchCall(mock: ReturnType<typeof vi.fn<typeof fetch>>, index = 0): {
    url: string;
    method: string;
    headers: Headers;
    body: Record<string, unknown>;
} {
    const call = mock.mock.calls[index];
    expect(call).toBeDefined();
    const [rawUrl, init] = call ?? ['', undefined];
    return {
        url: String(rawUrl),
        method: init?.method ?? 'GET',
        headers: new Headers(init?.headers),
        body: JSON.parse(String(init?.body ?? '{}')) as Record<string, unknown>,
    };
}

function mountTelemetry(options: UseFormTelemetryOptions): {
    telemetry: FormTelemetryController;
    unmount: () => void;
} {
    let telemetry!: FormTelemetryController;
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

    it('fires form_viewed only once per formId within the same instance and sends X-Form-Context-Token', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);

        const formId = ref('contact-form');
        const { telemetry, unmount } = mountTelemetry({
            config: { enabled: true, endpoint: '/_form-builder/contact/telemetry' },
            formId,
            getContextToken: () => 'ctx-tok-abc',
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
        expect(first.body).toEqual({ event_type: 'form_viewed' });
        expect(Object.keys(first.body)).toEqual(['event_type']);

        // Distinct formId fires once for that form, then dedupes again
        formId.value = 'support-form';
        telemetry.trackFormViewed();
        telemetry.trackFormViewed();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(parseFetchCall(fetchMock, 1).body).toEqual({ event_type: 'form_viewed' });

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

    it('sends strictly allowlisted non-PII keys for every telemetry method', async () => {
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

        // Invalid optional fields are omitted rather than sent malformed
        telemetry.trackStepCompleted('review', -10);
        telemetry.trackValidationFailed('phone', '');
        telemetry.trackFormSubmitted(Number.NaN);

        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(8);

        expect(parseFetchCall(fetchMock, 0).body).toEqual({ event_type: 'form_viewed' });
        expect(parseFetchCall(fetchMock, 1).body).toEqual({
            event_type: 'step_completed',
            step_name: 'details',
            duration_ms: 1535,
        });
        expect(parseFetchCall(fetchMock, 2).body).toEqual({
            event_type: 'step_dropped',
            step_name: 'billing',
        });
        expect(parseFetchCall(fetchMock, 3).body).toEqual({
            event_type: 'validation_failed',
            field_path: 'email',
            rule_name: 'email',
        });
        expect(parseFetchCall(fetchMock, 4).body).toEqual({
            event_type: 'form_submitted',
            duration_ms: 8920,
        });
        expect(parseFetchCall(fetchMock, 5).body).toEqual({
            event_type: 'step_completed',
            step_name: 'review',
        });
        expect(parseFetchCall(fetchMock, 6).body).toEqual({
            event_type: 'validation_failed',
            field_path: 'phone',
        });
        expect(parseFetchCall(fetchMock, 7).body).toEqual({
            event_type: 'form_submitted',
        });

        const allowedKeys = new Set([
            'event_type',
            'step_name',
            'field_path',
            'rule_name',
            'duration_ms',
        ]);
        for (let i = 0; i < 8; i += 1) {
            for (const key of Object.keys(parseFetchCall(fetchMock, i).body)) {
                expect(allowedKeys.has(key)).toBe(true);
            }
        }

        unmount();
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
        expect(() => telemetry.trackFormSubmitted(200)).not.toThrow();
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
        expect(fetchMock).not.toHaveBeenCalled();
    });
});

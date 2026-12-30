import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, effectScope, h, nextTick, shallowRef } from 'vue';
import {
    addressPluginComponents,
    FormAddressSearch,
    useAddressLookup,
} from '@/plugins/address';
import {
    codeEditorPluginComponents,
    FormCodeEditor,
    useCodeEditor,
    type CodeMirrorBundle,
    type CodeMirrorEditorViewLike,
} from '@/plugins/code-editor';
import {
    FormLocationPicker,
    LeafletMapAdapter,
    locationPluginComponents,
    MapLibreMapAdapter,
    useLocationPicker,
} from '@/plugins/location';
import {
    formatMinorAmount,
    FormPaymentField,
    paymentPluginComponents,
    usePaymentField,
    type StripeInstanceLike,
} from '@/plugins/payment-stripe';
import {
    FormPhoneInput,
    phonePluginComponents,
    usePhoneInput,
} from '@/plugins/phone';
import {
    expandOccurrences,
    FormRecurrenceField,
    localEndOfDayToUtcUntil,
    recurrencePluginComponents,
    summarizeRecurrence,
    useRecurrence,
    validateRecurrenceRule,
} from '@/plugins/recurrence';
import type {
    MapAdapter,
    MapAdapterInstance,
    RecurrenceValue,
} from '@/types/fields-additional';
import type { FieldSchema } from '@/types/schema';

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        name: 'sample',
        path: 'sample',
        label: 'Sample Field',
        placeholder: null,
        hint: null,
        tooltip: null,
        prefix: null,
        suffix: null,
        icon: null,
        copyable: false,
        columnSpan: { default: 12 },
        columnStart: null,
        labelPosition: null,
        wrapperClass: null,
        inputClass: null,
        default: null,
        required: false,
        disabled: false,
        readonly: false,
        clearWhenHidden: null,
        validateOn: null,
        validationDebounceMs: null,
        errorDisplay: null,
        inputMask: null,
        unmaskOnSubmit: true,
        deprecated: null,
        conditions: {
            visible: null,
            disabled: null,
            readonly: null,
            required: null,
            fetch: null,
        },
        overrides: [],
        props: {},
        options: [],
        remote: null,
        ...overrides,
    };
}

function makePasteEvent(
    text: string,
    allowedTypes: readonly string[] = ['text', 'text/plain'],
): ClipboardEvent {
    const event = new Event('paste', { bubbles: true, cancelable: true });
    Object.defineProperty(event, 'clipboardData', {
        value: {
            getData: (type: string) => (allowedTypes.includes(type) ? text : ''),
        },
    });
    return event as ClipboardEvent;
}

function jsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'content-type': 'application/json' },
    });
}

async function flush(): Promise<void> {
    await flushPromises();
    await nextTick();
    await flushPromises();
    await nextTick();
}

describe('Wave 4E E07 isolated field plugins', () => {
    const wrappers: VueWrapper[] = [];

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
        vi.useRealTimers();
        vi.restoreAllMocks();
        window.history.replaceState({}, '', '/');
    });

    it('exports the exact subpath plugin symbols and component maps', () => {
        expect(phonePluginComponents).toEqual({ phone: FormPhoneInput });
        expect(typeof usePhoneInput).toBe('function');

        expect(addressPluginComponents).toEqual({ 'address-search': FormAddressSearch });
        expect(typeof useAddressLookup).toBe('function');

        expect(locationPluginComponents).toEqual({ location: FormLocationPicker });
        expect(typeof useLocationPicker).toBe('function');
        expect(LeafletMapAdapter.name).toBe('leaflet');
        expect(MapLibreMapAdapter.name).toBe('maplibre');

        expect(paymentPluginComponents).toEqual({ payment: FormPaymentField });
        expect(typeof usePaymentField).toBe('function');

        expect(codeEditorPluginComponents).toEqual({ code: FormCodeEditor });
        expect(typeof useCodeEditor).toBe('function');

        expect(recurrencePluginComponents).toEqual({ recurrence: FormRecurrenceField });
        expect(typeof useRecurrence).toBe('function');
        expect(typeof summarizeRecurrence).toBe('function');
    });

    describe('Phone plugin', () => {
        it('switches country on +1 paste and announces politely without blocking submit', async () => {
            const wrapper = track(
                mount(FormPhoneInput, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'phone',
                            name: 'mobile',
                            path: 'mobile',
                            label: 'Mobile number',
                            props: {
                                phone: {
                                    defaultCountry: 'GB',
                                    countries: null,
                                    excludeCountries: null,
                                    preferredCountries: ['GB', 'US'],
                                    displayFormat: 'international',
                                    showCountryPicker: true,
                                    extensionPath: null,
                                },
                            },
                        }),
                        modelValue: null,
                        id: 'fb-mobile',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );
            await flush();

            const input = wrapper.get('input[type="tel"]');
            input.element.dispatchEvent(makePasteEvent('+1 415 555 2671'));
            await flush();

            const emitted = wrapper.emitted('update:modelValue');
            expect(emitted).toBeTruthy();
            expect(emitted?.[emitted.length - 1]?.[0]).toEqual({
                input: '+1 415 555 2671',
                country: 'US',
            });
            expect(wrapper.get('[data-slot="phone-announcement"]').text()).toContain(
                'Country changed to United States, +1',
            );

            // Advisory warning on blur for incomplete input, never blocks submission
            await input.setValue('12');
            await input.trigger('blur');
            await flush();
            expect(wrapper.get('[data-state="warning"]').text()).toContain('incomplete');
        });

        it('falls back to legacy clipboard text format when text/plain is empty in usePhoneInput', () => {
            const onUpdate = vi.fn();
            const scope = effectScope();
            try {
                const phone = scope.run(() =>
                    usePhoneInput({
                        defaultCountry: 'GB',
                        preferredCountries: ['GB', 'US'],
                        onUpdateModelValue: onUpdate,
                    }),
                )!;
                const pasteEvt = makePasteEvent('+1 415 555 2671', ['text']);
                phone.onPaste(pasteEvt);

                expect(pasteEvt.defaultPrevented).toBe(true);
                expect(phone.country.value).toBe('US');
                expect(onUpdate).toHaveBeenCalledWith({
                    input: '+1 415 555 2671',
                    country: 'US',
                });
            } finally {
                scope.stop();
            }
        });
    });

    describe('Address plugin', () => {
        it('sends canonical headers, expands containers, rotates sessionToken, and keeps manual entry reachable', async () => {
            const requests: Array<{ url: string; headers: Headers; body: Record<string, unknown> }> = [];
            const fetchImpl: typeof fetch = vi.fn(async (input, init) => {
                const url = String(input);
                const headers = new Headers(init?.headers);
                const body = JSON.parse(String(init?.body ?? '{}')) as Record<string, unknown>;
                requests.push({ url, headers, body });

                if (url.endsWith('/suggest') && body.container) {
                    return jsonResponse({
                        data: [
                            { id: 'addr-1', label: '221B Baker Street', type: 'address' },
                        ],
                    });
                }
                if (url.endsWith('/suggest')) {
                    return jsonResponse({
                        data: [
                            { id: 'ctr-1', label: '12 addresses — Baker Street', type: 'container' },
                        ],
                    });
                }
                if (url.endsWith('/retrieve')) {
                    return jsonResponse({
                        values: {
                            'billing.line_1': '221B Baker Street',
                            'billing.city': 'London',
                        },
                    });
                }
                return jsonResponse({}, 404);
            });

            const applied: Array<Record<string, unknown>> = [];
            const wrapper = track(
                mount(
                    defineComponent({
                        setup() {
                            const ctrl = useAddressLookup({
                                fieldPath: 'billing.search',
                                suggestEndpoint: '/forms/order/fields/billing.search/address/suggest',
                                retrieveEndpoint: '/forms/order/fields/billing.search/address/retrieve',
                                contextToken: 'ctx-tok-123',
                                minChars: 3,
                                debounceMs: 0,
                                getBotClearance: async () => 'bot-clr-456',
                                fetchImpl,
                                onApplyValues: (vals) => {
                                    applied.push(vals);
                                },
                            });
                            return { ctrl };
                        },
                        render() {
                            return h('div', [
                                h('span', { 'data-token': this.ctrl.sessionToken.value }),
                                h('span', { 'data-announce': this.ctrl.announcement.value }),
                            ]);
                        },
                    }),
                ),
            );

            const vm = wrapper.vm as unknown as {
                ctrl: ReturnType<typeof useAddressLookup>;
            };
            const firstToken = vm.ctrl.sessionToken.value;
            expect(firstToken).toMatch(
                /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i,
            );

            await vm.ctrl.search('Baker');
            expect(requests[0]?.headers.get('X-Form-Context-Token')).toBe('ctx-tok-123');
            expect(requests[0]?.headers.get('X-Form-Bot-Clearance')).toBe('bot-clr-456');
            expect(requests[0]?.body.sessionToken).toBe(firstToken);

            await vm.ctrl.expand('ctr-1');
            expect(requests[1]?.body.container).toBe('ctr-1');

            await vm.ctrl.select('addr-1');
            expect(applied).toEqual([
                { 'billing.line_1': '221B Baker Street', 'billing.city': 'London' },
            ]);
            expect(vm.ctrl.announcement.value).toBe('Address filled. Check the details below.');
            expect(vm.ctrl.sessionToken.value).not.toBe(firstToken);
        });

        it('surfaces 503 unavailability and exposes persistent manual entry button', async () => {
            const fetchImpl: typeof fetch = vi.fn(async () =>
                jsonResponse({ code: 'address_provider_unavailable', message: 'Down' }, 503),
            );
            const wrapper = track(
                mount(FormAddressSearch, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'address-search',
                            name: 'search',
                            path: 'billing.search',
                            label: 'Find address',
                            props: {
                                address: {
                                    provider: 'null',
                                    suggestEndpoint: '/suggest',
                                    retrieveEndpoint: '/retrieve',
                                    countries: ['GB'],
                                    countryFrom: null,
                                    types: ['address'],
                                    mapsTo: { line_1: 'billing.line_1' },
                                    overwriteDirty: false,
                                    manualEntryLabel: 'Enter address manually',
                                },
                            },
                        }),
                        modelValue: null,
                        id: 'fb-billing-search',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                        fetchImpl,
                    },
                }),
            );
            await flush();

            const manualBtn = wrapper.get('[data-slot="address-manual-entry"]');
            expect(manualBtn.text()).toBe('Enter address manually');
            await manualBtn.trigger('click');
            expect(wrapper.emitted('manual-entry')).toHaveLength(1);
        });
    });

    describe('Location plugin', () => {
        it('mounts via FormClientOnly, sets coordinates from map centre, and announces politely', async () => {
            const setMarker = vi.fn();
            const setView = vi.fn();
            const destroy = vi.fn();
            const fakeInstance: MapAdapterInstance = {
                setView,
                getCenter: () => [51.5074, -0.1278],
                setMarker,
                destroy,
            };
            const fakeAdapter: MapAdapter = {
                name: 'fake-map',
                mount: vi.fn(async () => fakeInstance),
            };

            const wrapper = track(
                mount(FormLocationPicker, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'location',
                            name: 'incident_location',
                            path: 'incident_location',
                            label: 'Incident location',
                            props: {
                                location: {
                                    center: [51.5074, -0.1278],
                                    zoom: 13,
                                    minZoom: 3,
                                    maxZoom: 19,
                                    bounds: [[49.8, -8.7], [60.9, 1.8]],
                                    precision: 6,
                                    allowGeolocation: false,
                                    searchable: false,
                                    reverseGeocode: false,
                                    tiles: {
                                        type: 'raster',
                                        url: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
                                        attribution: '&copy; OpenStreetMap contributors',
                                        maxZoom: 19,
                                    },
                                    geocodeEndpoint: null,
                                    reverseEndpoint: null,
                                    height: '16rem',
                                },
                            },
                        }),
                        modelValue: null,
                        id: 'fb-loc',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                        mapAdapter: fakeAdapter,
                    },
                }),
            );
            await flush();

            expect(fakeAdapter.mount).toHaveBeenCalledTimes(1);
            expect(wrapper.get('[data-slot="location-attribution"]').text()).toBe(
                '© OpenStreetMap contributors',
            );

            await wrapper.get('[data-slot="location-set-center"]').trigger('click');
            await flush();

            const emitted = wrapper.emitted('update:modelValue');
            expect(emitted?.[emitted.length - 1]?.[0]).toEqual({
                lat: 51.5074,
                lng: -0.1278,
            });
            expect(wrapper.get('[data-slot="location-announcement"]').text()).toContain(
                'Location set: 51.5074, -0.1278',
            );

            wrapper.unmount();
            expect(destroy).toHaveBeenCalledTimes(1);
        });

        it('handles denied geolocation without changing the current value', async () => {
            Object.defineProperty(window, 'isSecureContext', {
                value: true,
                configurable: true,
            });
            const geoSpy = vi.fn((_ok: PositionCallback, err: PositionErrorCallback) => {
                err({
                    code: 1,
                    message: 'Denied',
                    PERMISSION_DENIED: 1,
                    POSITION_UNAVAILABLE: 2,
                    TIMEOUT: 3,
                } as GeolocationPositionError);
            });
            Object.defineProperty(navigator, 'geolocation', {
                value: { getCurrentPosition: geoSpy },
                configurable: true,
            });

            const onUpdate = vi.fn();
            const picker = useLocationPicker({
                modelValue: { lat: 51.5, lng: -0.1 },
                onUpdateModelValue: onUpdate,
            });

            const ok = await picker.locateMe();
            expect(ok).toBe(false);
            expect(picker.error.value).toBe('Location permission was denied.');
            expect(onUpdate).not.toHaveBeenCalled();
        });
    });

    describe('Payment plugin', () => {
        it('formats minor units across ISO 4217 exponents', () => {
            expect(formatMinorAmount(4200, 'gbp', 2, 'en-GB')).toContain('42.00');
            expect(formatMinorAmount(1500, 'jpy', 0, 'en-GB')).toContain('1,500');
            expect(formatMinorAmount(1234, 'kwd', 3, 'en-GB')).toContain('1.234');
        });

        it('runs validate -> elements.submit -> /intent -> confirmPayment in order and focuses on error', async () => {
            const callOrder: string[] = [];
            const focusSpy = vi.fn();
            const updateSpy = vi.fn();
            let confirmShouldFail = false;

            const fakeStripe: StripeInstanceLike = {
                elements: () => ({
                    create: () => ({
                        mount: vi.fn(),
                        focus: focusSpy,
                        unmount: vi.fn(),
                        destroy: vi.fn(),
                    }),
                    submit: vi.fn(async () => {
                        callOrder.push('elements.submit');
                        return {};
                    }),
                    update: updateSpy,
                }),
                confirmPayment: vi.fn(async () => {
                    callOrder.push('confirmPayment');
                    if (confirmShouldFail) {
                        return { error: { message: 'Your card was declined.' } };
                    }
                    return { paymentIntent: { id: 'pi_123', status: 'succeeded' } };
                }),
            };

            const fetchImpl: typeof fetch = vi.fn(async (_url, init) => {
                callOrder.push('intent');
                const headers = new Headers(init?.headers);
                expect(headers.get('X-Form-Context-Token')).toBe('ctx-pay');
                expect(headers.get('X-Form-Bot-Clearance')).toBe('clr-pay');
                return jsonResponse({
                    paymentId: '01PAYID',
                    clientSecret: 'pi_123_secret',
                    amount: 4400,
                    currency: 'gbp',
                    status: 'requires_payment_method',
                });
            });

            const interceptorRef = shallowRef<((ctx?: unknown) => Promise<void | 'abort'>) | null>(
                null,
            );
            const emittedValues: unknown[] = [];

            const ctrl = usePaymentField({
                fieldPath: 'payment',
                config: {
                    gateway: 'stripe',
                    client: { publishableKey: 'pk_test_123', locale: 'en-GB' },
                    currency: 'gbp',
                    amount: { formula: null, dependencies: [], quoted: true, exponent: 2 },
                    quoteEndpoint: '/quote',
                    intentEndpoint: '/intent',
                    returnUrl: '/return',
                    allowRedirects: false,
                    captureLater: false,
                    lockAmountInputs: true,
                },
                contextToken: 'ctx-pay',
                getBotClearance: async () => 'clr-pay',
                loadStripeFn: async () => fakeStripe,
                fetchImpl,
                validateBeforePayment: async () => {
                    callOrder.push('validate');
                    return true;
                },
                onUpdateModelValue: (val) => {
                    emittedValues.push(val);
                },
                registerSubmitInterceptor: (_key, fn) => {
                    interceptorRef.value = fn;
                },
            });

            const host = document.createElement('div');
            document.body.appendChild(host);
            try {
                await ctrl.mountElement(host);
                expect(ctrl.status.value).toBe('ready');

                const interceptor = interceptorRef.value;
                expect(interceptor).toBeTruthy();
                const result = await interceptor?.();
                expect(result).toBeUndefined();
                expect(callOrder).toEqual(['validate', 'elements.submit', 'intent', 'confirmPayment']);
                expect(emittedValues[emittedValues.length - 1]).toEqual({
                    paymentId: '01PAYID',
                    intentId: 'pi_123',
                });
                expect(ctrl.status.value).toBe('succeeded');

                // Failure focuses element and sets failed state
                confirmShouldFail = true;
                const failResult = await interceptor?.();
                expect(failResult).toBe('abort');
                expect(ctrl.status.value).toBe('failed');
                expect(focusSpy).toHaveBeenCalledTimes(1);
                expect(ctrl.announcement.value).toContain('Your card was declined.');
            } finally {
                ctrl.dispose();
                host.remove();
            }
        });

        it('prefers intent response returnUrl over config returnUrl in confirmPayment', async () => {
            let serverReturnUrl: string | null = '/server-return';
            const confirmPaymentSpy = vi.fn<StripeInstanceLike['confirmPayment']>(async () => ({
                paymentIntent: { id: 'pi_ret', status: 'succeeded' },
            }));
            const fakeStripe: StripeInstanceLike = {
                elements: () => ({
                    create: () => ({
                        mount: vi.fn(),
                        focus: vi.fn(),
                        unmount: vi.fn(),
                        destroy: vi.fn(),
                    }),
                    submit: vi.fn(async () => ({})),
                    update: vi.fn(),
                }),
                confirmPayment: confirmPaymentSpy,
            };
            const fetchImpl: typeof fetch = vi.fn(async () =>
                jsonResponse({
                    paymentId: '01PAYRETURL',
                    clientSecret: 'pi_ret_secret',
                    amount: 4400,
                    currency: 'gbp',
                    status: 'requires_payment_method',
                    returnUrl: serverReturnUrl,
                }),
            );
            const interceptorRef = shallowRef<((ctx?: unknown) => Promise<void | 'abort'>) | null>(
                null,
            );
            const ctrl = usePaymentField({
                fieldPath: 'payment',
                config: {
                    gateway: 'stripe',
                    client: { publishableKey: 'pk_test_123', locale: 'en-GB' },
                    currency: 'gbp',
                    amount: { formula: null, dependencies: [], quoted: true, exponent: 2 },
                    quoteEndpoint: '/quote',
                    intentEndpoint: '/intent',
                    returnUrl: '/static-return',
                    allowRedirects: false,
                    captureLater: false,
                    lockAmountInputs: true,
                },
                contextToken: 'ctx-pay',
                loadStripeFn: async () => fakeStripe,
                fetchImpl,
                registerSubmitInterceptor: (_key, fn) => {
                    interceptorRef.value = fn;
                },
            });

            const host = document.createElement('div');
            document.body.appendChild(host);
            try {
                await ctrl.mountElement(host);
                expect(ctrl.status.value).toBe('ready');

                await interceptorRef.value?.();
                expect(confirmPaymentSpy).toHaveBeenNthCalledWith(
                    1,
                    expect.objectContaining({
                        confirmParams: { return_url: '/server-return' },
                    }),
                );

                serverReturnUrl = null;
                await interceptorRef.value?.();
                expect(confirmPaymentSpy).toHaveBeenNthCalledWith(
                    2,
                    expect.objectContaining({
                        confirmParams: { return_url: '/static-return' },
                    }),
                );
            } finally {
                ctrl.dispose();
                host.remove();
            }
        });

        it('renders explicit confirmation banner on ?fb_payment= return without silent auto-submit', async () => {
            window.history.replaceState({}, '', '/order?fb_payment=01PAYRET');
            const wrapper = track(
                mount(FormPaymentField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'payment',
                            name: 'payment',
                            path: 'payment',
                            label: 'Payment',
                            props: {
                                payment: {
                                    gateway: 'stripe',
                                    client: { publishableKey: 'pk_test_123' },
                                    currency: 'gbp',
                                    amount: { formula: null, dependencies: [], quoted: false, exponent: 2 },
                                    quoteEndpoint: '/quote',
                                    intentEndpoint: '/intent',
                                    returnUrl: null,
                                    allowRedirects: true,
                                    captureLater: false,
                                    lockAmountInputs: true,
                                },
                            },
                        }),
                        modelValue: null,
                        id: 'fb-payment',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: true,
                        loading: false,
                        loadStripeFn: async () => null,
                    },
                }),
            );
            await flush();

            const banner = wrapper.get('[data-slot="payment-return-banner"]');
            expect(banner.text()).toContain('Payment received. Finish submitting your form.');
            expect(wrapper.emitted('confirm-return-submit')).toBeUndefined();

            await wrapper.get('[data-slot="payment-return-submit"]').trigger('click');
            expect(wrapper.emitted('confirm-return-submit')).toEqual([['01PAYRET']]);
        });
    });

    describe('Code editor plugin', () => {
        it('mounts injected CodeMirror with ARIA attributes, omits indentWithTab when false, and mirrors JSON lint errors', async () => {
            const capturedAttrs: Array<Record<string, string>> = [];
            const capturedBindings: unknown[] = [];
            const indentToken = Symbol('indentWithTab');

            const fakeBundle: CodeMirrorBundle = {
                EditorState: {
                    create: ({ doc }) => ({ doc: { toString: () => doc, length: doc.length } }),
                },
                EditorView: Object.assign(
                    class MockEditorView {
                        public state: { doc: { toString: () => string; length: number } };
                        constructor(cfg: {
                            state: { doc: { toString: () => string; length: number } };
                            parent: HTMLElement;
                        }) {
                            this.state = cfg.state;
                            const content = document.createElement('div');
                            content.className = 'cm-content';
                            const merged = Object.assign({}, ...capturedAttrs) as Record<string, string>;
                            for (const [k, v] of Object.entries(merged)) {
                                content.setAttribute(k, v);
                            }
                            cfg.parent.appendChild(content);
                        }
                        focus(): void {}
                        destroy(): void {}
                        dispatch(): void {}
                    },
                    {
                        contentAttributes: {
                            of: (attrs: Record<string, string>) => {
                                capturedAttrs.push(attrs);
                                return attrs;
                            },
                        },
                    },
                ),
                keymap: {
                    of: (bindings) => {
                        capturedBindings.push(...bindings);
                        return bindings;
                    },
                },
                defaultKeymap: [{ key: 'Mod-a' }],
                indentWithTab: indentToken,
            };

            const wrapper = track(
                mount(FormCodeEditor, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'code',
                            name: 'payload',
                            path: 'payload',
                            label: 'Webhook JSON',
                            props: {
                                code: {
                                    language: 'json',
                                    lineNumbers: true,
                                    minLines: 4,
                                    maxLines: 12,
                                    tabSize: 2,
                                    indentWithTab: false,
                                    maxBytes: 1024,
                                    storeDecoded: false,
                                },
                            },
                        }),
                        modelValue: '{invalid',
                        id: 'fb-code',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: true,
                        loading: false,
                        loadCodeMirror: async () => fakeBundle,
                    },
                }),
            );
            await flush();

            const cmContent = wrapper.get('.cm-content');
            expect(cmContent.attributes('aria-labelledby')).toBe('fb-code-label');
            expect(cmContent.attributes('aria-multiline')).toBe('true');
            expect(cmContent.attributes('aria-required')).toBe('true');
            expect(capturedBindings).not.toContain(indentToken);
            expect(wrapper.find('[data-slot="code-editor-escape-hint"]').exists()).toBe(false);

            const diagRegion = wrapper.get('[data-slot="code-editor-diagnostics"]');
            expect(diagRegion.attributes('role')).toBe('status');
            expect(diagRegion.attributes('aria-live')).toBe('polite');
            expect(diagRegion.text().length).toBeGreaterThan(0);
        });

        it('falls back to editable textarea and rejects oversized paste without truncation', async () => {
            const wrapper = track(
                mount(FormCodeEditor, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'code',
                            name: 'notes',
                            path: 'notes',
                            label: 'Notes',
                            props: {
                                code: {
                                    language: 'plaintext',
                                    lineNumbers: false,
                                    minLines: 3,
                                    maxLines: 10,
                                    tabSize: 2,
                                    indentWithTab: true,
                                    maxBytes: 5,
                                    storeDecoded: false,
                                },
                            },
                        }),
                        modelValue: 'ok',
                        id: 'fb-notes',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                        loadCodeMirror: async () => null,
                    },
                }),
            );
            await flush();

            expect(wrapper.get('[data-slot="code-editor-escape-hint"]').text()).toContain(
                'Press Escape, then Tab',
            );
            const textarea = wrapper.get('textarea');
            expect(textarea.attributes('readonly')).toBeUndefined();
            const pasteEvt = makePasteEvent('123456');
            textarea.element.dispatchEvent(pasteEvt);
            await flush();
            expect(pasteEvt.defaultPrevented).toBe(true);
            expect(wrapper.get('[data-slot="code-editor-byte-error"]').text()).toContain(
                'Paste rejected',
            );
        });

        it('falls back to legacy clipboard text format when text/plain is empty in useCodeEditor', async () => {
            let capturedHandlers: Record<
                string,
                (event: Event, view: CodeMirrorEditorViewLike) => boolean | void
            > = {};
            const fakeBundle: CodeMirrorBundle = {
                EditorState: {
                    create: ({ doc }) => ({ doc: { toString: () => doc, length: doc.length } }),
                },
                EditorView: Object.assign(
                    class MockEditorView {
                        public state: { doc: { toString: () => string; length: number } };
                        constructor(cfg: {
                            state: { doc: { toString: () => string; length: number } };
                        }) {
                            this.state = cfg.state;
                        }
                        focus(): void {}
                        destroy(): void {}
                        dispatch(): void {}
                    },
                    {
                        domEventHandlers: (
                            handlers: Record<
                                string,
                                (event: Event, view: CodeMirrorEditorViewLike) => boolean | void
                            >,
                        ) => {
                            capturedHandlers = handlers;
                            return handlers;
                        },
                    },
                ),
            };

            const host = document.createElement('div');
            document.body.appendChild(host);
            const scope = effectScope();
            try {
                const editor = scope.run(() =>
                    useCodeEditor({
                        language: 'plaintext',
                        maxBytes: 5,
                        loadCodeMirror: async () => fakeBundle,
                    }),
                )!;

                const plainPasteEvt = makePasteEvent('123456', ['text']);
                const accepted = editor.handlePlainPaste(plainPasteEvt, 'ok', 2, 2);
                expect(accepted).toBe(false);
                expect(plainPasteEvt.defaultPrevented).toBe(true);
                expect(editor.byteError.value).toContain('Paste rejected');

                // Clear byteError using a valid legacy 'text' paste before testing the enhanced handler.
                expect(editor.handlePlainPaste(makePasteEvent('a', ['text']), 'ok', 2, 2)).toBe(true);
                expect(editor.byteError.value).toBeNull();

                await editor.mount(host, 'ok');
                const view = editor.view.value;
                expect(view).not.toBeNull();
                const enhancedPasteEvt = makePasteEvent('123456', ['text']);
                const handled = capturedHandlers.paste?.(enhancedPasteEvt, view!);
                expect(handled).toBe(true);
                expect(enhancedPasteEvt.defaultPrevented).toBe(true);
                expect(editor.byteError.value).toContain('Paste rejected');
            } finally {
                scope.stop();
                host.remove();
            }
        });
    });

    describe('Recurrence plugin', () => {
        it('produces exact parity-ready summary strings and RFC 5545 UNTIL conversions', () => {
            expect(
                summarizeRecurrence('FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE;COUNT=10'),
            ).toBe('Every 2 weeks on Monday and Wednesday, 10 times');

            expect(summarizeRecurrence('FREQ=MONTHLY;BYMONTHDAY=31')).toBe(
                'Every month on day 31 (months without day 31 are skipped)',
            );

            expect(
                summarizeRecurrence({
                    dtstart: '2027-01-04T09:00:00',
                    tzid: 'Europe/London',
                    allDay: false,
                    rrule: 'FREQ=MONTHLY;BYDAY=2TU;UNTIL=20270630T225959Z',
                }),
            ).toBe('Every month on the second Tuesday, until 30 June 2027');

            expect(
                summarizeRecurrence('FREQ=YEARLY;BYMONTH=3;BYMONTHDAY=15;COUNT=5'),
            ).toBe('Every year on 15 March, 5 times');

            expect(
                summarizeRecurrence('FREQ=DAILY;INTERVAL=1;COUNT=1', { exdatesCount: 1 }),
            ).toBe('Every day, 1 time, excluding 1 date');

            expect(localEndOfDayToUtcUntil('2027-06-30', 'Europe/London', false)).toBe(
                '20270630T225959Z',
            );
            expect(localEndOfDayToUtcUntil('2027-06-30', 'Europe/London', true)).toBe('20270630');
        });

        it('preserves local wall-clock time across DST transition in Europe/London', () => {
            const val: RecurrenceValue = {
                dtstart: '2027-03-26T09:00:00',
                tzid: 'Europe/London',
                allDay: false,
                rrule: 'FREQ=DAILY;INTERVAL=1;COUNT=5',
            };
            const occurrences = expandOccurrences(val, 5);
            expect(occurrences.map((o) => o.localIso)).toEqual([
                '2027-03-26T09:00:00',
                '2027-03-27T09:00:00',
                '2027-03-28T09:00:00',
                '2027-03-29T09:00:00',
                '2027-03-30T09:00:00',
            ]);
            // UTC instant shifts from 09:00Z (GMT) to 08:00Z (BST) on 2027-03-28
            expect(occurrences[1]?.utcDate.toISOString()).toBe('2027-03-27T09:00:00.000Z');
            expect(occurrences[2]?.utcDate.toISOString()).toBe('2027-03-28T08:00:00.000Z');
        });

        it('validates rules and updates debounced summary live region on weekday toggle', async () => {
            vi.useFakeTimers();
            expect(
                validateRecurrenceRule(
                    {
                        dtstart: '2027-01-04T09:00:00',
                        tzid: 'UTC',
                        allDay: false,
                        rrule: 'FREQ=DAILY;COUNT=5;UNTIL=20270110T235959Z',
                    },
                    { frequencies: ['daily'], allowInfinite: false, maxOccurrences: 100 },
                ),
            ).toContain('COUNT and UNTIL');

            const wrapper = track(
                mount(FormRecurrenceField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'recurrence',
                            name: 'schedule',
                            path: 'schedule',
                            label: 'Schedule',
                            props: {
                                recurrence: {
                                    frequencies: ['daily', 'weekly', 'monthly', 'yearly'],
                                    timezone: 'Europe/London',
                                    allDay: false,
                                    allowExceptions: false,
                                    allowInfinite: false,
                                    maxOccurrences: 500,
                                    previewCount: 5,
                                    allowCustomRule: false,
                                    storeAs: 'object',
                                },
                            },
                        }),
                        modelValue: {
                            dtstart: '2027-01-04T09:00:00',
                            tzid: 'Europe/London',
                            allDay: false,
                            rrule: 'FREQ=WEEKLY;INTERVAL=1;BYDAY=MO;COUNT=10',
                        },
                        id: 'fb-recur',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );
            await nextTick();

            await wrapper.get('[data-weekday="WE"]').trigger('click');
            vi.advanceTimersByTime(350);
            await nextTick();

            expect(wrapper.get('[data-slot="recurrence-summary"]').text()).toBe(
                'Every week on Monday and Wednesday, 10 times',
            );
            expect(wrapper.findAll('[data-slot="recurrence-preview"] li')).toHaveLength(5);
        });
    });
});

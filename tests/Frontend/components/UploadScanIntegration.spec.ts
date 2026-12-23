import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { defineComponent, h, nextTick, provide, readonly, ref, shallowRef } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { FORM_RUNTIME_KEY } from '@/composables/context';
import { useFormBuilder } from '@/composables/useFormBuilder';
import { useFormShortcuts } from '@/composables/useFormShortcuts';
import ActionButton from '@/components/actions/ActionButton.vue';
import FileUploadField from '@/components/fields/FileUploadField.vue';
import ImageUploadField from '@/components/fields/ImageUploadField.vue';
import {
    CONTEXT_TOKEN_HEADER,
    DEFAULT_RESCAN_NOT_ALLOWED_MESSAGE,
    FormUploadScanStatus,
    deriveUploadItemState,
    isTerminalUploadStatus,
    useUploadStatus,
    type ActionSchema,
    type FieldSchema,
    type FileFieldScanSchema,
    type FormSchema,
    type TempUploadStatusResponse,
    type TempUploadWireStatus,
    type UploadedFilePayload,
} from '@/index';

type UploadModelValue = UploadedFilePayload | UploadedFilePayload[] | null;

const UPLOAD_ENDPOINT = '/_form-builder/demo/uploads/temp';
const STATUS_ENDPOINT_TEMPLATE = '/_form-builder/demo/uploads/temp/{token}/status';
const RESCAN_ENDPOINT_TEMPLATE = '/_form-builder/demo/uploads/temp/{token}/rescan';
const TOKEN_A = 'tmp_11111111-1111-1111-1111-111111111111';
const TOKEN_B = 'tmp_22222222-2222-2222-2222-222222222222';
const PREVIEW_URL_A = `${UPLOAD_ENDPOINT}/${TOKEN_A}/preview?signature=clean-a`;
const PREVIEW_URL_B = `${UPLOAD_ENDPOINT}/${TOKEN_B}/preview?signature=clean-b`;

function makeScanSchema(overrides: Partial<FileFieldScanSchema> = {}): FileFieldScanSchema {
    return {
        enabled: true,
        statusEndpoint: STATUS_ENDPOINT_TEMPLATE,
        rescanEndpoint: RESCAN_ENDPOINT_TEMPLATE,
        pollInitialMs: 1000,
        pollMaxMs: 5000,
        timeoutSeconds: 60,
        ...overrides,
    };
}

function makeUploadField(
    component: 'file' | 'image',
    propsOverrides: Record<string, unknown> = {},
    overrides: Partial<FieldSchema> = {},
): FieldSchema {
    const isImage = component === 'image';
    return {
        nodeType: 'field',
        component,
        name: isImage ? 'photo' : 'document',
        path: isImage ? 'photo' : 'document',
        label: isImage ? 'Photo' : 'Document',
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
        props: {
            uploadEndpoint: UPLOAD_ENDPOINT,
            ...propsOverrides,
        },
        options: [],
        remote: null,
        ...overrides,
    };
}

function makeJsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: {
            'content-type': 'application/json',
        },
    });
}

function makeUploadPayload(
    token: string,
    overrides: Partial<UploadedFilePayload> = {},
): UploadedFilePayload {
    return {
        token,
        name: 'report.pdf',
        size: 2048,
        mime: 'application/pdf',
        previewUrl: null,
        status: 'scanning',
        scan: { status: 'pending' },
        ...overrides,
    };
}

function makeStatusResponse(
    token: string,
    status: TempUploadWireStatus,
    overrides: Partial<TempUploadStatusResponse> = {},
): TempUploadStatusResponse {
    return {
        token,
        status,
        scan:
            status === 'clean'
                ? { status: 'clean' }
                : status === 'infected' || status === 'quarantined'
                  ? { status: 'infected', message: 'Threat detected.' }
                  : status === 'scan_failed'
                    ? { status: 'error', message: 'Scanner timeout.' }
                    : status === 'rejected'
                      ? { status: 'unscannable', message: 'File too large to scan.' }
                      : { status: 'pending' },
        previewUrl: status === 'clean' ? `${UPLOAD_ENDPOINT}/${token}/preview?signature=ok` : null,
        ...overrides,
    };
}

function makeFile(name: string, type: string): File {
    return new File(['sample-bytes'], name, { type });
}

function triggerFileSelection(wrapper: VueWrapper, files: File[]): Promise<void> {
    const inputWrapper = wrapper.get('input[type="file"]');
    const inputEl = inputWrapper.element;
    if (!(inputEl instanceof HTMLInputElement)) {
        throw new Error('Expected <input type="file"> element.');
    }
    Object.defineProperty(inputEl, 'files', {
        configurable: true,
        value: files,
    });
    return inputWrapper.trigger('change');
}

function payloadContainsToken(value: UploadModelValue, token: string): boolean {
    if (value === null) {
        return false;
    }
    if (Array.isArray(value)) {
        return value.some((item) => item.token === token);
    }
    return value.token === token;
}

function readSinglePayload(value: UploadModelValue): UploadedFilePayload | null {
    if (value === null || Array.isArray(value)) {
        return null;
    }
    return value;
}

function resolveUrl(input: RequestInfo | URL): string {
    if (typeof input === 'string') {
        return input;
    }
    if (input instanceof URL) {
        return input.toString();
    }
    return input.url;
}

async function settle(): Promise<void> {
    await flushPromises();
    await nextTick();
    await flushPromises();
    await nextTick();
}

describe('Upload scan integration (FileUploadField & ImageUploadField)', () => {
    const fetchMock = vi.fn<typeof fetch>();
    const wrappers: VueWrapper[] = [];
    const originalCreateObjectURL = URL.createObjectURL;
    const originalRevokeObjectURL = URL.revokeObjectURL;
    let originalVisibilityDescriptor: PropertyDescriptor | undefined;

    function mountHostedField(options: {
        component: 'file' | 'image';
        initialValue?: UploadModelValue;
        fieldProps?: Record<string, unknown>;
        initialContextToken?: string;
        submitPreDisabled?: boolean;
        onSubmit?: () => void;
    }) {
        const model = ref<UploadModelValue>(options.initialValue ?? null);
        const emittedValues: UploadModelValue[] = [];
        const contextToken = shallowRef(options.initialContextToken ?? 'ctx_initial');
        const schemaRef = shallowRef({
            id: 'demo',
            validation: { endpoint: '/_form-builder/demo/validate' },
            ui: {
                theme: 'default',
                density: 'comfortable',
                labelPosition: 'top',
                errorDisplay: { strategy: 'all', placement: 'inline' },
            },
        });
        const onSubmit = options.onSubmit ?? vi.fn();
        const runtimeKey: symbol = FORM_RUNTIME_KEY;
        const fieldComponent =
            options.component === 'image' ? ImageUploadField : FileUploadField;
        const fieldSchema = makeUploadField(options.component, options.fieldProps);

        const Host = defineComponent({
            name: 'UploadScanHost',
            setup() {
                return () =>
                    h(
                        'form',
                        {
                            'data-testid': 'host-form',
                            onSubmit: (event: Event) => {
                                event.preventDefault();
                                onSubmit();
                            },
                        },
                        [
                            h(fieldComponent, {
                                field: fieldSchema,
                                modelValue: model.value,
                                id: `fb-${options.component}-scan`,
                                errors: [],
                                disabled: false,
                                readonly: false,
                                required: false,
                                loading: false,
                                'onUpdate:modelValue': (next: UploadModelValue) => {
                                    model.value = next;
                                    emittedValues.push(next);
                                },
                            }),
                            h(
                                'button',
                                {
                                    type: 'submit',
                                    'data-testid': 'submit-btn',
                                    ...(options.submitPreDisabled
                                        ? { 'aria-disabled': 'true' }
                                        : {}),
                                },
                                'Submit',
                            ),
                        ],
                    );
            },
        });

        const wrapper = mount(Host, {
            attachTo: document.body,
            global: {
                provide: {
                    [runtimeKey]: {
                        schema: readonly(schemaRef),
                        contextToken: readonly(contextToken),
                        interpolate: (text: string | null | undefined) => text ?? '',
                        getWarnings: () => [],
                        getPositiveFeedback: () => null,
                        getInfoFeedback: () => null,
                        getActionableErrors: () => [],
                    },
                },
            },
        });
        wrappers.push(wrapper);

        return {
            wrapper,
            model,
            emittedValues,
            contextToken,
            onSubmit,
        };
    }

    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-21T20:00:00.000Z'));
        originalVisibilityDescriptor = Object.getOwnPropertyDescriptor(
            document,
            'visibilityState',
        );
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            value: 'visible',
        });
        URL.createObjectURL = vi.fn(() => 'blob:mock-preview');
        URL.revokeObjectURL = vi.fn<(url: string) => void>();
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
        URL.createObjectURL = originalCreateObjectURL;
        URL.revokeObjectURL = originalRevokeObjectURL;
        vi.useRealTimers();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
        if (originalVisibilityDescriptor) {
            Object.defineProperty(document, 'visibilityState', originalVisibilityDescriptor);
        } else {
            Object.defineProperty(document, 'visibilityState', {
                configurable: true,
                value: 'visible',
            });
        }
    });

    it('re-exports upload scan helpers and FormUploadScanStatus from the core barrel', () => {
        expect(typeof useUploadStatus).toBe('function');
        expect(typeof deriveUploadItemState).toBe('function');
        expect(typeof isTerminalUploadStatus).toBe('function');
        expect(FormUploadScanStatus).toBeDefined();
    });

    it.each<['file' | 'image', string, string]>([
        ['file', 'cv.pdf', 'application/pdf'],
        ['image', 'photo.png', 'image/png'],
    ])(
        '%s stays 100%% inert when scanning.enabled is false or absent',
        async (component, fileName, mime) => {
            for (const scanningProp of [undefined, makeScanSchema({ enabled: false })]) {
                fetchMock.mockReset();
                fetchMock.mockResolvedValueOnce(
                    makeJsonResponse(
                        makeUploadPayload(TOKEN_A, {
                            name: fileName,
                            mime,
                            previewUrl: PREVIEW_URL_A,
                            status: 'scanning',
                            scan: { status: 'pending' },
                        }),
                    ),
                );

                const onSubmit = vi.fn();
                const { wrapper, model } = mountHostedField({
                    component,
                    fieldProps: scanningProp === undefined ? {} : { scanning: scanningProp },
                    onSubmit,
                });

                await triggerFileSelection(wrapper, [makeFile(fileName, mime)]);
                await settle();

                expect(wrapper.find('[data-slot="upload-item"]').exists()).toBe(false);
                expect(wrapper.find('[data-slot="upload-scan-status"]').exists()).toBe(false);

                const form = wrapper.get('[data-testid="host-form"]');
                const submitBtn = wrapper.get('[data-testid="submit-btn"]');
                expect(form.attributes('data-pending-scans')).toBeUndefined();
                expect(submitBtn.attributes('aria-disabled')).toBeUndefined();

                expect(readSinglePayload(model.value)?.previewUrl).toBe(PREVIEW_URL_A);
                if (component === 'image') {
                    expect(wrapper.get('img').attributes('src')).toBe(PREVIEW_URL_A);
                }

                await vi.advanceTimersByTimeAsync(15_000);
                expect(fetchMock).toHaveBeenCalledTimes(1);

                await form.trigger('submit');
                expect(onSubmit).toHaveBeenCalledTimes(1);
            }
        },
    );

    it('polls FileUploadField scanning -> clean with reactive contextToken and clears submit guard', async () => {
        fetchMock
            .mockResolvedValueOnce(
                makeJsonResponse(
                    makeUploadPayload(TOKEN_A, {
                        name: 'contract.pdf',
                        mime: 'application/pdf',
                        previewUrl: null,
                        status: 'scanning',
                        scan: { status: 'pending' },
                    }),
                ),
            )
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse(TOKEN_A, 'scanning')))
            .mockResolvedValueOnce(
                makeJsonResponse(
                    makeStatusResponse(TOKEN_A, 'clean', {
                        previewUrl: PREVIEW_URL_A,
                    }),
                ),
            );

        const onSubmit = vi.fn();
        const { wrapper, model, contextToken } = mountHostedField({
            component: 'file',
            fieldProps: { scanning: makeScanSchema() },
            initialContextToken: 'ctx_v1',
            onSubmit,
        });

        await triggerFileSelection(wrapper, [makeFile('contract.pdf', 'application/pdf')]);
        await settle();

        const uploadItem = wrapper.get('[data-slot="upload-item"]');
        expect(uploadItem.attributes('data-state')).toBe('scanning');
        expect(uploadItem.attributes('data-form-upload')).toBe(TOKEN_A);
        expect(wrapper.find('[role="status"]').exists()).toBe(true);
        expect(wrapper.find('[role="alert"]').exists()).toBe(false);

        const form = wrapper.get('[data-testid="host-form"]');
        const submitBtn = wrapper.get('[data-testid="submit-btn"]');
        expect(form.attributes('data-pending-scans')).toBe('true');
        expect(submitBtn.attributes('aria-disabled')).toBe('true');

        // Submit event is blocked and focuses the first pending upload item.
        await form.trigger('submit');
        expect(onSubmit).not.toHaveBeenCalled();
        expect(document.activeElement).toBe(uploadItem.element);

        // First poll sends ctx_v1 and stays scanning.
        await vi.advanceTimersByTimeAsync(1000);
        await settle();
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(resolveUrl(fetchMock.mock.calls[1]![0])).toBe(
            `${UPLOAD_ENDPOINT}/${TOKEN_A}/status`,
        );
        expect(new Headers(fetchMock.mock.calls[1]?.[1]?.headers).get(CONTEXT_TOKEN_HEADER)).toBe(
            'ctx_v1',
        );

        // Clicking aria-disabled submit button is also intercepted and keeps focus on pending item.
        if (submitBtn.element instanceof HTMLElement) {
            submitBtn.element.focus();
        }
        await submitBtn.trigger('click');
        expect(onSubmit).not.toHaveBeenCalled();
        expect(document.activeElement).toBe(uploadItem.element);

        // Rotate context token; next poll picks up ctx_v2 and returns clean.
        contextToken.value = 'ctx_v2';
        await vi.advanceTimersByTimeAsync(2000);
        await settle();

        expect(fetchMock).toHaveBeenCalledTimes(3);
        expect(new Headers(fetchMock.mock.calls[2]?.[1]?.headers).get(CONTEXT_TOKEN_HEADER)).toBe(
            'ctx_v2',
        );

        expect(uploadItem.attributes('data-state')).toBe('ready');
        expect(readSinglePayload(model.value)).toMatchObject({
            token: TOKEN_A,
            status: 'clean',
            scan: { status: 'clean' },
            previewUrl: PREVIEW_URL_A,
        });
        expect(form.attributes('data-pending-scans')).toBeUndefined();
        expect(submitBtn.attributes('aria-disabled')).toBeUndefined();

        await form.trigger('submit');
        expect(onSubmit).toHaveBeenCalledTimes(1);
    });

    it('restores ImageUploadField previewUrl in DOM and modelValue after scanning -> clean (standard and avatar modes)', async () => {
        for (const avatarMode of [false, true]) {
            fetchMock.mockReset();
            fetchMock
                .mockResolvedValueOnce(
                    makeJsonResponse(
                        makeUploadPayload(TOKEN_A, {
                            name: 'avatar.png',
                            mime: 'image/png',
                            width: 600,
                            height: 600,
                            previewUrl: null,
                            status: 'scanning',
                            scan: { status: 'pending' },
                        }),
                    ),
                )
                .mockResolvedValueOnce(
                    makeJsonResponse(
                        makeStatusResponse(TOKEN_A, 'clean', {
                            previewUrl: PREVIEW_URL_A,
                        }),
                    ),
                );

            const { wrapper, model } = mountHostedField({
                component: 'image',
                fieldProps: {
                    avatarMode,
                    scanning: makeScanSchema(),
                },
            });

            await triggerFileSelection(wrapper, [makeFile('avatar.png', 'image/png')]);
            await settle();

            const item = wrapper.get('[data-slot="upload-item"]');
            expect(item.attributes('data-state')).toBe('scanning');
            expect(item.attributes('data-form-upload')).toBe(TOKEN_A);
            expect(wrapper.find('img').exists()).toBe(false);

            await vi.advanceTimersByTimeAsync(1000);
            await settle();

            expect(item.attributes('data-state')).toBe('ready');
            expect(wrapper.get('img').attributes('src')).toBe(PREVIEW_URL_A);
            expect(readSinglePayload(model.value)).toMatchObject({
                token: TOKEN_A,
                status: 'clean',
                previewUrl: PREVIEW_URL_A,
            });
        }
    });

    it.each<['file' | 'image', TempUploadWireStatus]>([
        ['file', 'infected'],
        ['image', 'quarantined'],
    ])(
        '%s transitions scanning -> %s with assertive alert, excludes token from modelValue, and clears on Remove',
        async (component, terminalStatus) => {
            const isImage = component === 'image';
            const fileName = isImage ? 'eicar.png' : 'eicar.pdf';
            const mime = isImage ? 'image/png' : 'application/pdf';

            fetchMock
                .mockResolvedValueOnce(
                    makeJsonResponse(
                        makeUploadPayload(TOKEN_A, {
                            name: fileName,
                            mime,
                            previewUrl: null,
                            status: 'scanning',
                            scan: { status: 'pending' },
                        }),
                    ),
                )
                .mockResolvedValueOnce(
                    makeJsonResponse(
                        makeStatusResponse(TOKEN_A, terminalStatus, {
                            scan: { status: 'infected', message: 'EICAR test threat detected.' },
                            previewUrl: null,
                        }),
                    ),
                )
                .mockResolvedValueOnce(new Response(null, { status: 204 }));

            const { wrapper, model } = mountHostedField({
                component,
                fieldProps: { scanning: makeScanSchema() },
            });

            await triggerFileSelection(wrapper, [makeFile(fileName, mime)]);
            await settle();

            expect(wrapper.get('[data-slot="upload-item"]').attributes('data-state')).toBe(
                'scanning',
            );

            await vi.advanceTimersByTimeAsync(1000);
            await settle();

            const item = wrapper.get('[data-slot="upload-item"]');
            expect(item.attributes('data-state')).toBe('infected');
            expect(item.attributes('data-form-upload')).toBe(TOKEN_A);

            const alert = item.get('[role="alert"]');
            expect(alert.attributes('aria-live')).toBe('assertive');
            expect(alert.text()).toContain('EICAR test threat detected.');
            expect(item.find('[role="status"]').exists()).toBe(false);

            // Infected item is strictly excluded from modelValue and preview.
            expect(model.value).toBeNull();
            if (isImage) {
                expect(wrapper.find('img').exists()).toBe(false);
            }

            // Exactly one Remove control is rendered (from FormUploadScanStatus).
            const removeButtons = wrapper.findAll(`button[aria-label="Remove ${fileName}"]`);
            expect(removeButtons).toHaveLength(1);

            await wrapper.get('[data-action="remove-upload"]').trigger('click');
            await settle();

            expect(wrapper.find('[data-slot="upload-item"]').exists()).toBe(false);
            expect(fetchMock).toHaveBeenCalledTimes(3);
            expect(fetchMock.mock.calls[2]?.[1]?.method).toBe('DELETE');
            expect(resolveUrl(fetchMock.mock.calls[2]![0])).toBe(`${UPLOAD_ENDPOINT}/${TOKEN_A}`);
        },
    );

    it('never emits an infected token on direct upload or initial hydration and preserves clean siblings in multiple mode', async () => {
        // Direct infected response in multiple mode alongside a clean upload.
        fetchMock
            .mockResolvedValueOnce(
                makeJsonResponse(
                    makeUploadPayload(TOKEN_A, {
                        name: 'good.pdf',
                        status: 'clean',
                        scan: { status: 'clean' },
                        previewUrl: PREVIEW_URL_A,
                    }),
                ),
            )
            .mockResolvedValueOnce(
                makeJsonResponse(
                    makeUploadPayload(TOKEN_B, {
                        name: 'bad.pdf',
                        status: 'infected',
                        scan: { status: 'infected', message: 'Blocked.' },
                        previewUrl: null,
                    }),
                ),
            );

        const { wrapper, model, emittedValues } = mountHostedField({
            component: 'file',
            fieldProps: {
                multiple: true,
                scanning: makeScanSchema(),
            },
        });

        await triggerFileSelection(wrapper, [
            makeFile('good.pdf', 'application/pdf'),
            makeFile('bad.pdf', 'application/pdf'),
        ]);
        await settle();

        expect(emittedValues.some((val) => payloadContainsToken(val, TOKEN_B))).toBe(false);
        expect(payloadContainsToken(model.value, TOKEN_A)).toBe(true);
        expect(payloadContainsToken(model.value, TOKEN_B)).toBe(false);
        expect(wrapper.find(`[data-form-upload="${TOKEN_A}"]`).attributes('data-state')).toBe(
            'ready',
        );
        expect(wrapper.find(`[data-form-upload="${TOKEN_B}"]`).attributes('data-state')).toBe(
            'infected',
        );

        // Initial hydration containing a quarantined image excludes it immediately.
        const hydrated = mountHostedField({
            component: 'image',
            initialValue: makeUploadPayload(TOKEN_B, {
                name: 'quarantined.png',
                mime: 'image/png',
                status: 'quarantined',
                scan: { status: 'infected', message: 'Quarantined.' },
                previewUrl: PREVIEW_URL_B,
            }),
            fieldProps: { scanning: makeScanSchema() },
        });
        await settle();

        expect(hydrated.model.value).toBeNull();
        expect(hydrated.wrapper.find('img').exists()).toBe(false);
        expect(hydrated.wrapper.get('[data-slot="upload-item"]').attributes('data-state')).toBe(
            'infected',
        );
        expect(hydrated.wrapper.get('[role="alert"]').attributes('aria-live')).toBe('assertive');
    });

    it('handles scan_failed Retry -> 202 -> clean, 409 rescan_not_allowed, and Remove disposing active poller', async () => {
        fetchMock
            .mockResolvedValueOnce(makeJsonResponse({ status: 'scanning' }, 202))
            .mockResolvedValueOnce(
                makeJsonResponse(
                    makeStatusResponse(TOKEN_A, 'clean', {
                        previewUrl: PREVIEW_URL_A,
                    }),
                ),
            );

        const { wrapper, model } = mountHostedField({
            component: 'image',
            initialValue: makeUploadPayload(TOKEN_A, {
                name: 'retry.png',
                mime: 'image/png',
                status: 'scan_failed',
                scan: { status: 'error', message: 'Temporary scanner outage.' },
                previewUrl: null,
            }),
            fieldProps: { scanning: makeScanSchema() },
        });
        await settle();

        const form = wrapper.get('[data-testid="host-form"]');
        const submitBtn = wrapper.get('[data-testid="submit-btn"]');
        const item = wrapper.get('[data-slot="upload-item"]');
        expect(item.attributes('data-state')).toBe('scan_failed');
        expect(wrapper.findAll('button[aria-label="Remove retry.png"]')).toHaveLength(1);
        expect(form.attributes('data-pending-scans')).toBeUndefined();

        await wrapper.get('[data-action="retry-scan"]').trigger('click');
        await settle();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(resolveUrl(fetchMock.mock.calls[0]![0])).toBe(
            `${UPLOAD_ENDPOINT}/${TOKEN_A}/rescan`,
        );
        expect(fetchMock.mock.calls[0]?.[1]?.method).toBe('POST');
        expect(item.attributes('data-state')).toBe('scanning');
        expect(form.attributes('data-pending-scans')).toBe('true');
        expect(submitBtn.attributes('aria-disabled')).toBe('true');

        await vi.advanceTimersByTimeAsync(1000);
        await settle();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(item.attributes('data-state')).toBe('ready');
        expect(wrapper.get('img').attributes('src')).toBe(PREVIEW_URL_A);
        expect(readSinglePayload(model.value)).toMatchObject({
            token: TOKEN_A,
            status: 'clean',
            previewUrl: PREVIEW_URL_A,
        });
        expect(form.attributes('data-pending-scans')).toBeUndefined();
        expect(submitBtn.attributes('aria-disabled')).toBeUndefined();

        // 409 rescan_not_allowed surfaces server/fallback message and stays stopped.
        fetchMock.mockReset();
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({ code: 'rescan_not_allowed' }, 409),
        );

        const denied = mountHostedField({
            component: 'file',
            initialValue: makeUploadPayload(TOKEN_B, {
                name: 'locked.pdf',
                status: 'scan_failed',
                scan: { status: 'error', message: 'Failed.' },
                previewUrl: null,
            }),
            fieldProps: { scanning: makeScanSchema() },
        });
        await settle();

        await denied.wrapper.get('[data-action="retry-scan"]').trigger('click');
        await settle();

        expect(denied.wrapper.get('[data-slot="upload-item"]').attributes('data-state')).toBe(
            'scan_failed',
        );
        expect(denied.wrapper.text()).toContain(DEFAULT_RESCAN_NOT_ALLOWED_MESSAGE);
        expect(denied.wrapper.find('[data-action="retry-scan"]').exists()).toBe(false);
        await vi.advanceTimersByTimeAsync(10_000);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // Removing a scan_failed item clears it and disposes its controller.
        fetchMock.mockResolvedValueOnce(new Response(null, { status: 204 }));
        await denied.wrapper.get('[data-action="remove-upload"]').trigger('click');
        await settle();
        expect(denied.wrapper.find('[data-slot="upload-item"]').exists()).toBe(false);
        expect(denied.model.value).toBeNull();
    });

    it('preserves pre-existing aria-disabled, coordinates two pending fields, and cleans up pollers/listeners on unmount', async () => {
        const preDisabled = mountHostedField({
            component: 'file',
            initialValue: makeUploadPayload(TOKEN_A, {
                status: 'scanning',
                scan: { status: 'pending' },
            }),
            fieldProps: { scanning: makeScanSchema() },
            submitPreDisabled: true,
        });
        await settle();

        fetchMock.mockResolvedValueOnce(
            makeJsonResponse(makeStatusResponse(TOKEN_A, 'clean')),
        );
        await vi.advanceTimersByTimeAsync(1000);
        await settle();

        // Pre-existing aria-disabled="true" must remain untouched after scan finishes.
        expect(preDisabled.wrapper.get('[data-testid="submit-btn"]').attributes('aria-disabled')).toBe(
            'true',
        );
        expect(
            preDisabled.wrapper.get('[data-testid="host-form"]').attributes('data-pending-scans'),
        ).toBeUndefined();
        preDisabled.wrapper.unmount();

        // Two fields in one form: guard remains until BOTH finish.
        fetchMock.mockReset();
        let tokenBStatus: TempUploadWireStatus = 'scanning';
        fetchMock.mockImplementation((input) => {
            const url = resolveUrl(input);
            if (url.includes(TOKEN_A)) {
                return Promise.resolve(makeJsonResponse(makeStatusResponse(TOKEN_A, 'clean')));
            }
            return Promise.resolve(makeJsonResponse(makeStatusResponse(TOKEN_B, tokenBStatus)));
        });

        const fileVal = ref<UploadModelValue>(
            makeUploadPayload(TOKEN_A, { name: 'a.pdf', status: 'scanning', scan: { status: 'pending' } }),
        );
        const imgVal = ref<UploadModelValue>(
            makeUploadPayload(TOKEN_B, {
                name: 'b.png',
                mime: 'image/png',
                status: 'scanning',
                scan: { status: 'pending' },
            }),
        );
        const fileSchema = makeUploadField('file', { scanning: makeScanSchema() });
        const imgSchema = makeUploadField('image', { scanning: makeScanSchema() });

        const DualHost = defineComponent({
            name: 'DualUploadHost',
            setup() {
                return () =>
                    h('form', { 'data-testid': 'dual-form' }, [
                        h(FileUploadField, {
                            field: fileSchema,
                            modelValue: fileVal.value,
                            id: 'fb-dual-file',
                            errors: [],
                            disabled: false,
                            readonly: false,
                            required: false,
                            loading: false,
                            'onUpdate:modelValue': (next: UploadModelValue) => {
                                fileVal.value = next;
                            },
                        }),
                        h(ImageUploadField, {
                            field: imgSchema,
                            modelValue: imgVal.value,
                            id: 'fb-dual-img',
                            errors: [],
                            disabled: false,
                            readonly: false,
                            required: false,
                            loading: false,
                            'onUpdate:modelValue': (next: UploadModelValue) => {
                                imgVal.value = next;
                            },
                        }),
                        h('button', { type: 'submit', 'data-testid': 'dual-submit' }, 'Submit'),
                    ]);
            },
        });

        const dualWrapper = mount(DualHost, { attachTo: document.body });
        wrappers.push(dualWrapper);
        await settle();

        expect(dualWrapper.get('[data-testid="dual-form"]').attributes('data-pending-scans')).toBe(
            'true',
        );
        expect(dualWrapper.get('[data-testid="dual-submit"]').attributes('aria-disabled')).toBe(
            'true',
        );

        // TOKEN_A finishes clean, TOKEN_B still scanning -> guard stays active.
        await vi.advanceTimersByTimeAsync(1000);
        await settle();

        expect(dualWrapper.get('[data-testid="dual-form"]').attributes('data-pending-scans')).toBe(
            'true',
        );
        expect(dualWrapper.get('[data-testid="dual-submit"]').attributes('aria-disabled')).toBe(
            'true',
        );

        // Once TOKEN_B finishes clean, guard releases cleanly.
        tokenBStatus = 'clean';
        await vi.advanceTimersByTimeAsync(2000);
        await settle();

        expect(
            dualWrapper.get('[data-testid="dual-form"]').attributes('data-pending-scans'),
        ).toBeUndefined();
        expect(
            dualWrapper.get('[data-testid="dual-submit"]').attributes('aria-disabled'),
        ).toBeUndefined();
        dualWrapper.unmount();

        // Unmount aborts in-flight poll, removes visibilitychange listener, clears form guard.
        fetchMock.mockReset();
        let capturedSignal: AbortSignal | undefined;
        fetchMock.mockImplementationOnce((_input, init) => {
            capturedSignal = init?.signal ?? undefined;
            return new Promise<Response>(() => {
                // Intentionally unresolved to assert abort on unmount.
            });
        });

        const removeListenerSpy = vi.spyOn(document, 'removeEventListener');
        const onSubmit = vi.fn();
        const unmounting = mountHostedField({
            component: 'file',
            initialValue: makeUploadPayload(TOKEN_A, {
                status: 'scanning',
                scan: { status: 'pending' },
            }),
            fieldProps: { scanning: makeScanSchema() },
            onSubmit,
        });
        await settle();

        const formEl = unmounting.wrapper.get('[data-testid="host-form"]').element;
        const submitEl = unmounting.wrapper.get('[data-testid="submit-btn"]').element;
        expect(formEl.getAttribute('data-pending-scans')).toBe('true');
        expect(submitEl.getAttribute('aria-disabled')).toBe('true');

        await vi.advanceTimersByTimeAsync(1000);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(capturedSignal?.aborted).toBe(false);

        const formRemoveListenerSpy = vi.spyOn(formEl, 'removeEventListener');
        unmounting.wrapper.unmount();

        expect(capturedSignal?.aborted).toBe(true);
        expect(formEl.getAttribute('data-pending-scans')).toBeNull();
        expect(submitEl.getAttribute('aria-disabled')).toBeNull();
        expect(removeListenerSpy).toHaveBeenCalledWith(
            'visibilitychange',
            expect.any(Function),
        );
        expect(formRemoveListenerSpy).toHaveBeenCalledWith('submit', expect.any(Function), true);
        expect(formRemoveListenerSpy).toHaveBeenCalledWith('click', expect.any(Function), true);

        await vi.advanceTimersByTimeAsync(15_000);
        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it('commits FileUploadField multi-file uploads immediately so early scan completion survives and unmount mid-batch suppresses emits', async () => {
        let resolveUploadB!: (res: Response) => void;
        fetchMock
            .mockResolvedValueOnce(
                makeJsonResponse(
                    makeUploadPayload(TOKEN_A, {
                        name: 'first.pdf',
                        status: 'scanning',
                        scan: { status: 'pending' },
                    }),
                ),
            )
            .mockImplementationOnce(
                () =>
                    new Promise<Response>((resolve) => {
                        resolveUploadB = resolve;
                    }),
            )
            .mockResolvedValueOnce(
                makeJsonResponse(
                    makeStatusResponse(TOKEN_A, 'clean', {
                        previewUrl: PREVIEW_URL_A,
                    }),
                ),
            );

        const { wrapper, model } = mountHostedField({
            component: 'file',
            fieldProps: {
                multiple: true,
                scanning: makeScanSchema(),
            },
        });

        await triggerFileSelection(wrapper, [
            makeFile('first.pdf', 'application/pdf'),
            makeFile('second.pdf', 'application/pdf'),
        ]);
        await settle();

        // File A is already committed before File B finishes uploading.
        expect(payloadContainsToken(model.value, TOKEN_A)).toBe(true);

        // File A's scan completes clean while File B is still uploading.
        await vi.advanceTimersByTimeAsync(1000);
        await settle();

        const listAfterCleanA = Array.isArray(model.value) ? model.value : [];
        expect(listAfterCleanA.find((item) => item.token === TOKEN_A)?.status).toBe('clean');

        // File B resolves -> both A (clean) and B (scanning) are preserved.
        resolveUploadB(
            makeJsonResponse(
                makeUploadPayload(TOKEN_B, {
                    name: 'second.pdf',
                    status: 'scanning',
                    scan: { status: 'pending' },
                }),
            ),
        );
        await settle();

        const finalList = Array.isArray(model.value) ? model.value : [];
        expect(finalList.find((item) => item.token === TOKEN_A)?.status).toBe('clean');
        expect(finalList.find((item) => item.token === TOKEN_B)?.status).toBe('scanning');

        // Unmount mid-batch suppresses post-unmount emit and attempts DELETE cleanup.
        fetchMock.mockReset();
        let resolveLateUpload!: (res: Response) => void;
        fetchMock
            .mockImplementationOnce(
                () =>
                    new Promise<Response>((resolve) => {
                        resolveLateUpload = resolve;
                    }),
            )
            .mockResolvedValueOnce(new Response(null, { status: 204 }));

        const unmounting = mountHostedField({
            component: 'file',
            fieldProps: {
                multiple: true,
                scanning: makeScanSchema(),
            },
        });

        await triggerFileSelection(unmounting.wrapper, [
            makeFile('late-a.pdf', 'application/pdf'),
            makeFile('late-b.pdf', 'application/pdf'),
        ]);
        await flushPromises();

        unmounting.wrapper.unmount();
        resolveLateUpload(
            makeJsonResponse(
                makeUploadPayload(TOKEN_A, {
                    name: 'late-a.pdf',
                    status: 'scanning',
                    scan: { status: 'pending' },
                }),
            ),
        );
        await settle();

        expect(unmounting.emittedValues).toHaveLength(0);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(fetchMock.mock.calls[1]?.[1]?.method).toBe('DELETE');
    });

    it('excludes rejected and quarantined+unscannable items from modelValue with polite status, supports case-insensitive %7btoken%7d, and guards implicit submit buttons', async () => {
        fetchMock
            .mockResolvedValueOnce(
                makeJsonResponse(
                    makeUploadPayload(TOKEN_A, {
                        name: 'oversize.pdf',
                        status: 'quarantined',
                        scan: { status: 'unscannable', message: 'File exceeds scan limit.' },
                        previewUrl: null,
                    }),
                ),
            )
            .mockResolvedValueOnce(
                makeJsonResponse(
                    makeUploadPayload(TOKEN_B, {
                        name: 'rejected.pdf',
                        status: 'rejected',
                        scan: { status: 'unscannable', message: 'Rejected by policy.' },
                        previewUrl: null,
                    }),
                ),
            );

        const { wrapper, model, emittedValues } = mountHostedField({
            component: 'file',
            fieldProps: {
                multiple: true,
                scanning: makeScanSchema({
                    statusEndpoint: `${UPLOAD_ENDPOINT}/%7btoken%7d/status`,
                    rescanEndpoint: `${UPLOAD_ENDPOINT}/%7BTOKEN%7D/rescan`,
                }),
            },
        });

        await triggerFileSelection(wrapper, [
            makeFile('oversize.pdf', 'application/pdf'),
            makeFile('rejected.pdf', 'application/pdf'),
        ]);
        await settle();

        expect(emittedValues).toHaveLength(0);
        expect(model.value).toBeNull();
        expect(wrapper.find('[role="alert"]').exists()).toBe(false);
        expect(wrapper.find(`[data-form-upload="${TOKEN_A}"]`).attributes('data-state')).toBe(
            'rejected',
        );
        expect(wrapper.find(`[data-form-upload="${TOKEN_B}"]`).attributes('data-state')).toBe(
            'rejected',
        );

        // Verify lowercase %7btoken%7d resolution and implicit <button> submit guard.
        fetchMock.mockReset();
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse(makeStatusResponse(TOKEN_A, 'clean')),
        );
        const onImplicitSubmit = vi.fn();
        const implicitVal = ref<UploadModelValue>(
            makeUploadPayload(TOKEN_A, {
                name: 'scan-me.pdf',
                status: 'scanning',
                scan: { status: 'pending' },
            }),
        );
        const implicitField = makeUploadField('file', {
            scanning: makeScanSchema({
                statusEndpoint: `${UPLOAD_ENDPOINT}/%7btoken%7d/status`,
            }),
        });
        const ImplicitHost = defineComponent({
            setup() {
                return () =>
                    h(
                        'form',
                        {
                            'data-testid': 'implicit-form',
                            onSubmit: (event: Event) => {
                                event.preventDefault();
                                onImplicitSubmit();
                            },
                        },
                        [
                            h(FileUploadField, {
                                field: implicitField,
                                modelValue: implicitVal.value,
                                id: 'fb-implicit-file',
                                errors: [],
                                disabled: false,
                                readonly: false,
                                required: false,
                                loading: false,
                                'onUpdate:modelValue': (next: UploadModelValue) => {
                                    implicitVal.value = next;
                                },
                            }),
                            h('button', { 'data-testid': 'implicit-submit' }, 'Send'),
                        ],
                    );
            },
        });
        const implicitWrapper = mount(ImplicitHost, { attachTo: document.body });
        wrappers.push(implicitWrapper);
        await settle();

        const implicitBtn = implicitWrapper.get('[data-testid="implicit-submit"]');
        expect(implicitBtn.attributes('aria-disabled')).toBe('true');
        await implicitBtn.trigger('click');
        expect(onImplicitSubmit).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(1000);
        await settle();
        expect(resolveUrl(fetchMock.mock.calls[0]![0])).toBe(
            `${UPLOAD_ENDPOINT}/${TOKEN_A}/status`,
        );
        expect(implicitBtn.attributes('aria-disabled')).toBeUndefined();
    });

    it('renders responsive scanning grid classes, Checking.../Blocked states, avatar replacement overlay, and restores focus on Remove', async () => {
        // Scanning grid classes + Checking... + Blocked
        const scanningGrid = mountHostedField({
            component: 'image',
            initialValue: [
                makeUploadPayload(TOKEN_A, {
                    name: 'pending.png',
                    mime: 'image/png',
                    status: 'scanning',
                    scan: { status: 'pending' },
                    previewUrl: null,
                }),
                makeUploadPayload(TOKEN_B, {
                    name: 'bad.png',
                    mime: 'image/png',
                    status: 'infected',
                    scan: { status: 'infected', message: 'Malware' },
                    previewUrl: null,
                }),
            ],
            fieldProps: {
                multiple: true,
                scanning: makeScanSchema(),
            },
        });
        await settle();

        const grid = scanningGrid.wrapper.get('.grid');
        expect(grid.classes()).toContain('grid-cols-1');
        expect(grid.classes()).toContain('sm:grid-cols-2');
        expect(grid.classes()).toContain('lg:grid-cols-3');
        expect(scanningGrid.wrapper.get(`[data-form-upload="${TOKEN_A}"]`).text()).toContain(
            'Checking…',
        );
        expect(scanningGrid.wrapper.get(`[data-form-upload="${TOKEN_B}"]`).text()).toContain(
            'Blocked',
        );
        expect(scanningGrid.wrapper.get(`[data-form-upload="${TOKEN_A}"]`).classes()).toContain(
            'scroll-mt-6',
        );
        expect(scanningGrid.wrapper.get(`[data-form-upload="${TOKEN_A}"]`).classes()).toContain(
            'focus:ring-2',
        );

        // Focus restoration on Remove (infected item removed -> focus falls back to field-input or neighbor)
        fetchMock.mockResolvedValueOnce(new Response(null, { status: 204 }));
        const removeInfectedBtn = scanningGrid.wrapper.get(
            `[data-form-upload="${TOKEN_B}"] [data-action="remove-upload"]`,
        );
        (removeInfectedBtn.element as HTMLElement).focus();
        await removeInfectedBtn.trigger('click');
        await settle();
        expect(document.activeElement).toBe(
            scanningGrid.wrapper.get(`[data-form-upload="${TOKEN_A}"]`).element,
        );

        // Inert grid keeps original column classes untouched.
        const inertGrid = mountHostedField({
            component: 'image',
            initialValue: makeUploadPayload(TOKEN_A, {
                name: 'inert.png',
                mime: 'image/png',
                previewUrl: PREVIEW_URL_A,
            }),
        });
        await settle();
        const inertEl = inertGrid.wrapper.get('.grid');
        expect(inertEl.classes()).toContain('grid-cols-2');
        expect(inertEl.classes()).toContain('sm:grid-cols-3');
        expect(inertEl.classes()).toContain('lg:grid-cols-4');

        // Avatar mode replacement dims preview, shows spinner, and suppresses superseded "Ready" banner.
        let resolveReplace!: (res: Response) => void;
        fetchMock.mockImplementationOnce(
            () =>
                new Promise<Response>((resolve) => {
                    resolveReplace = resolve;
                }),
        );
        const avatar = mountHostedField({
            component: 'image',
            initialValue: makeUploadPayload(TOKEN_A, {
                name: 'old.png',
                mime: 'image/png',
                status: 'clean',
                scan: { status: 'clean' },
                previewUrl: PREVIEW_URL_A,
            }),
            fieldProps: {
                avatarMode: true,
                scanning: makeScanSchema(),
            },
        });
        await settle();
        expect(avatar.wrapper.text()).toContain('Ready');

        await triggerFileSelection(avatar.wrapper, [makeFile('new.png', 'image/png')]);
        await settle();

        expect(avatar.wrapper.get('img').classes()).toContain('opacity-40');
        expect(avatar.wrapper.find('svg.motion-safe\\:animate-spin').exists()).toBe(true);
        expect(avatar.wrapper.text()).not.toContain('Ready');
        expect(avatar.wrapper.text()).toContain('Uploading…');

        resolveReplace(
            makeJsonResponse(
                makeUploadPayload(TOKEN_B, {
                    name: 'new.png',
                    mime: 'image/png',
                    status: 'clean',
                    scan: { status: 'clean' },
                    previewUrl: PREVIEW_URL_B,
                }),
            ),
        );
        await settle();
        expect(avatar.wrapper.text()).toContain('Ready');
    });

    it('blocks runtime.submit(), Mod+Enter shortcut, and confirm-enabled ActionButton while scans are pending', async () => {
        const submitAction: ActionSchema = {
            type: 'submit',
            name: 'submit',
            label: 'Submit',
            loadingLabel: 'Submitting…',
            variant: 'primary',
            icon: null,
            disabled: false,
            shortcut: null,
            conditions: { visible: null, disabled: null },
            confirm: {
                title: 'Confirm submit',
                description: 'Proceed?',
                confirmLabel: 'Yes',
                cancelLabel: 'No',
                destructive: false,
            },
            url: null,
            postSubmit: 'stay_and_rehydrate',
            preserveFields: [],
            reloadOnly: [],
        };
        const uploadField = makeUploadField('file', { scanning: makeScanSchema() });
        const formSchema: FormSchema = {
            id: 'guarded-upload-form',
            version: 1,
            contextToken: 'ctx_guard',
            errorBag: 'guarded-upload-form',
            mode: 'single_page',
            endpoint: { url: '/guarded-submit', method: 'POST' },
            ui: {
                theme: 'default',
                density: 'comfortable',
                columns: 12,
                gap: 4,
                labelPosition: 'top',
                showProgress: false,
                dirtyGuard: false,
                clearWhenHidden: 'on_submit',
                timezone: 'UTC',
                wizardNavigation: 'linear',
                errorDisplay: { strategy: 'all', placement: 'inline' },
                modal: { size: 'lg', side: 'right', hideTitle: false },
                shortcuts: {
                    enabled: true,
                    submit: 'Mod+Enter',
                    saveDraft: 'Mod+S',
                    escape: 'auto',
                },
            },
            validation: {
                mode: 'on_submit',
                usePrecognition: false,
                endpoint: '',
                debounceMs: 350,
            },
            autosave: {
                enabled: false,
                driver: 'null',
                debounceMs: 1500,
                endpoint: null,
                ttlHours: 72,
                pendingRestore: null,
            },
            drafts: {
                enabled: false,
                activeDraftId: null,
                endpoint: null,
                availableDrafts: [],
            },
            initialValues: {
                document: makeUploadPayload(TOKEN_A, {
                    name: 'pending.pdf',
                    status: 'scanning',
                    scan: { status: 'pending' },
                }),
            },
            readOnlyValues: {},
            deprecatedFields: {},
            schema: [uploadField],
            actions: {
                position: 'footer',
                align: 'end',
                items: [submitAction],
            },
        };

        let capturedRuntime: ReturnType<typeof useFormBuilder> | null = null;
        const initialPendingDoc = makeUploadPayload(TOKEN_A, {
            name: 'pending.pdf',
            status: 'scanning',
            scan: { status: 'pending' },
        });
        const docValue = ref<UploadModelValue>(initialPendingDoc);
        const GuardedHost = defineComponent({
            setup() {
                const runtime = useFormBuilder(() => formSchema, { submitMode: 'json' });
                capturedRuntime = runtime;
                provide(FORM_RUNTIME_KEY, runtime);
                const formEl = ref<HTMLFormElement | null>(null);
                useFormShortcuts({ target: formEl, runtime, isMac: false });

                return () =>
                    h(
                        'form',
                        {
                            ref: formEl,
                            'data-form-id': formSchema.id,
                            'data-testid': 'guarded-form',
                            onSubmit: (event: Event) => event.preventDefault(),
                        },
                        [
                            h(FileUploadField, {
                                field: uploadField,
                                modelValue: docValue.value,
                                id: 'fb-guarded-doc',
                                errors: [],
                                disabled: false,
                                readonly: false,
                                required: false,
                                loading: false,
                                'onUpdate:modelValue': (next: UploadModelValue) => {
                                    docValue.value = next;
                                    runtime.setValue('document', next);
                                },
                            }),
                            h(ActionButton, { action: submitAction }),
                        ],
                    );
            },
        });

        const wrapper = mount(GuardedHost, { attachTo: document.body });
        wrappers.push(wrapper);
        await settle();

        const pendingItem = wrapper.get('[data-slot="upload-item"]');
        const form = wrapper.get('[data-testid="guarded-form"]');
        expect(form.attributes('data-pending-scans')).toBe('true');

        // 1. Direct runtime.submit() is blocked and focuses pending upload item.
        await capturedRuntime!.submit();
        expect(fetchMock).not.toHaveBeenCalled();
        expect(document.activeElement).toBe(pendingItem.element);

        // 2. Ctrl+Enter shortcut is blocked and focuses pending upload item.
        (wrapper.get('[data-slot="action-button"]').element as HTMLElement).focus();
        await form.trigger('keydown', { key: 'Enter', ctrlKey: true });
        await settle();
        expect(fetchMock).not.toHaveBeenCalled();
        expect(capturedRuntime!.pendingConfirmAction.value).toBeNull();
        expect(document.activeElement).toBe(pendingItem.element);

        // 3. confirm-enabled type="button" ActionButton cannot bypass pending scan guard.
        const actionBtn = wrapper.get('[data-slot="action-button"]');
        expect(actionBtn.attributes('type')).toBe('button');
        await actionBtn.trigger('click');
        await settle();
        expect(fetchMock).not.toHaveBeenCalled();
        expect(capturedRuntime!.pendingConfirmAction.value).toBeNull();
        expect(document.activeElement).toBe(pendingItem.element);
    });

    it.each<['file' | 'image']>([['file'], ['image']])(
        '%s treats scan_failed + scan.status=infected as blocked infected across hydration, polling, and direct upload',
        async (component) => {
            const isImage = component === 'image';
            const fileName = isImage ? 'double-fault.png' : 'double-fault.pdf';
            const mime = isImage ? 'image/png' : 'application/pdf';

            // 1. Initial hydration excludes token immediately and suppresses preview.
            const hydrated = mountHostedField({
                component,
                initialValue: makeUploadPayload(TOKEN_A, {
                    name: fileName,
                    mime,
                    status: 'scan_failed',
                    scan: { status: 'infected', message: 'Quarantine copy failed.' },
                    previewUrl: PREVIEW_URL_A,
                }),
                fieldProps: { scanning: makeScanSchema() },
            });
            await settle();

            expect(hydrated.model.value).toBeNull();
            expect(
                hydrated.wrapper.get('[data-slot="upload-item"]').attributes('data-state'),
            ).toBe('infected');
            const hydratedAlert = hydrated.wrapper.get('[role="alert"]');
            expect(hydratedAlert.attributes('aria-live')).toBe('assertive');
            expect(hydratedAlert.text()).toContain('Quarantine copy failed.');
            expect(hydrated.wrapper.find('[data-action="retry-scan"]').exists()).toBe(false);
            if (isImage) {
                expect(hydrated.wrapper.find('img').exists()).toBe(false);
            }
            hydrated.wrapper.unmount();

            // 2. Polling transition scanning -> scan_failed + infected removes token from modelValue.
            fetchMock.mockReset();
            fetchMock.mockResolvedValueOnce(
                makeJsonResponse(
                    makeStatusResponse(TOKEN_B, 'scan_failed', {
                        scan: { status: 'infected', message: 'Threat detected.' },
                        previewUrl: PREVIEW_URL_B,
                    }),
                ),
            );

            const polled = mountHostedField({
                component,
                initialValue: makeUploadPayload(TOKEN_B, {
                    name: fileName,
                    mime,
                    status: 'scanning',
                    scan: { status: 'pending' },
                    previewUrl: null,
                }),
                fieldProps: { scanning: makeScanSchema() },
            });
            await settle();

            await vi.advanceTimersByTimeAsync(1000);
            await settle();

            expect(polled.model.value).toBeNull();
            expect(polled.wrapper.get('[data-slot="upload-item"]').attributes('data-state')).toBe(
                'infected',
            );
            expect(polled.wrapper.get('[role="alert"]').attributes('aria-live')).toBe('assertive');
            expect(polled.wrapper.find('[data-action="retry-scan"]').exists()).toBe(false);
            if (isImage) {
                expect(polled.wrapper.find('img').exists()).toBe(false);
            }
            polled.wrapper.unmount();

            // 3. Direct upload response with scan_failed + infected is never emitted into modelValue.
            fetchMock.mockReset();
            fetchMock.mockResolvedValueOnce(
                makeJsonResponse(
                    makeUploadPayload(TOKEN_A, {
                        name: fileName,
                        mime,
                        status: 'scan_failed',
                        scan: { status: 'infected', message: 'Blocked on upload.' },
                        previewUrl: PREVIEW_URL_A,
                    }),
                ),
            );

            const direct = mountHostedField({
                component,
                fieldProps: { scanning: makeScanSchema() },
            });
            await triggerFileSelection(direct.wrapper, [makeFile(fileName, mime)]);
            await settle();

            expect(direct.emittedValues).toHaveLength(0);
            expect(direct.model.value).toBeNull();
            expect(direct.wrapper.get('[data-slot="upload-item"]').attributes('data-state')).toBe(
                'infected',
            );
            expect(direct.wrapper.get('[role="alert"]').attributes('aria-live')).toBe('assertive');
            expect(direct.wrapper.find('[data-action="retry-scan"]').exists()).toBe(false);
            if (isImage) {
                expect(direct.wrapper.find('img').exists()).toBe(false);
            }
        },
    );

    it('moves focus to [data-slot="upload-item"] when timeout-recovery Retry resolves directly to clean', async () => {
        const { wrapper } = mountHostedField({
            component: 'file',
            initialValue: makeUploadPayload(TOKEN_A, {
                name: 'timeout-recover.pdf',
                status: 'scanning',
                scan: { status: 'pending' },
            }),
            fieldProps: {
                scanning: makeScanSchema({
                    pollInitialMs: 1000,
                    pollMaxMs: 5000,
                    timeoutSeconds: 1,
                }),
            },
        });
        await settle();

        await vi.advanceTimersByTimeAsync(1000);
        await settle();

        const item = wrapper.get('[data-slot="upload-item"]');
        expect(item.attributes('data-state')).toBe('scan_failed');

        let resolvePoll!: (res: Response) => void;
        fetchMock.mockImplementationOnce(
            () =>
                new Promise<Response>((resolve) => {
                    resolvePoll = resolve;
                }),
        );

        const retryBtn = wrapper.get('[data-action="retry-scan"]');
        (retryBtn.element as HTMLElement).focus();
        await retryBtn.trigger('click');
        await nextTick();
        expect(document.activeElement).toBe(retryBtn.element);

        resolvePoll(
            makeJsonResponse(
                makeStatusResponse(TOKEN_A, 'clean', {
                    previewUrl: PREVIEW_URL_A,
                }),
            ),
        );
        await settle();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0]?.[1]?.method).toBe('GET');
        expect(item.attributes('data-state')).toBe('ready');
        expect(document.activeElement).toBe(item.element);
    });
});

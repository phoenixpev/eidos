import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    computed,
    defineComponent,
    effectScope,
    h,
    nextTick,
    readonly,
    ref,
    shallowRef,
    type PropType,
} from 'vue';
import FormQuizFeedback from '@/components/core/FormQuizFeedback.vue';
import FormRendererBody from '@/components/core/FormRendererBody.vue';
import FormTimer from '@/components/core/FormTimer.vue';
import ImageUploadField from '@/components/fields/ImageUploadField.vue';
import TreeSelectField from '@/components/fields/TreeSelectField.vue';
import { FORM_BUILDER_PLUGIN_KEY, FORM_RUNTIME_KEY } from '@/composables/context';
import { useQuiz } from '@/composables/useQuiz';
import {
    useUploadStatus,
    type TempUploadStatusResponse,
    type TempUploadWireStatus,
} from '@/composables/useUploadStatus';
import {
    registerVirtualizer,
    resetVirtualizerCacheForTests,
    type UseVirtualizerFn,
    type VirtualItemSlice,
} from '@/composables/useVirtualOptions';
import {
    FormAudioRecorder,
    FormCameraCapture,
    FormVideoRecorder,
} from '@/plugins/media-capture';
import {
    usePaymentField,
    type StripeInstanceLike,
} from '@/plugins/payment-stripe';
import {
    UPLOAD_INDEXED_DB_BLOB_STORE,
    UPLOAD_INDEXED_DB_NAME,
    UPLOAD_INDEXED_DB_STORE,
    buildUploadStoreKey,
    createUploadIndexedDbStore,
    type UploadIndexedDbRecord,
} from '@/plugins/resumable/uploadIndexedDb';
import { createRegistry } from '@/registry/createRegistry';
import type { TreeOptionItem } from '@/types/fields-additional';
import type { QuizCheckResult } from '@/types/quiz';
import type {
    FieldSchema,
    FileFieldScanSchema,
    FormSchema,
    UploadedFilePayload,
} from '@/types/schema';
import type { TimerState } from '@/types/timer';

type UploadModelValue = UploadedFilePayload | UploadedFilePayload[] | null;

interface LocalAnnotationLayer {
    version: 1;
    image: {
        width: number;
        height: number;
        sha256: string;
    };
    shapes: unknown[];
}

type HydratedAnnotatedItem = UploadedFilePayload & {
    annotation: LocalAnnotationLayer;
};

interface FakeTransactionLog {
    storeNames: string[];
    mode: IDBTransactionMode;
}

interface FakeStoreOpLog {
    store: string;
    op: 'get' | 'getAll' | 'put' | 'delete' | 'clear';
    key?: string;
}

interface FakeCreatedStoreLog {
    name: string;
    keyPath: string | string[] | null | undefined;
}

const UPLOAD_ENDPOINT = '/_form-builder/demo/uploads/temp';
const STATUS_ENDPOINT_TEMPLATE = '/_form-builder/demo/uploads/temp/{token}/status';
const RESCAN_ENDPOINT_TEMPLATE = '/_form-builder/demo/uploads/temp/{token}/rescan';

function makeJsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: {
            'content-type': 'application/json',
        },
    });
}

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        name: 'field',
        path: 'field',
        label: 'Field',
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

function makeMinimalSchema(
    nodes: FormSchema['schema'],
    overrides: Partial<FormSchema> = {},
): FormSchema {
    return {
        id: 'wave4e-c2-regressions',
        version: 1,
        contextToken: 'ctx-wave4e-c2',
        errorBag: 'default',
        mode: 'single_page',
        endpoint: { url: '/forms/wave4e-c2/submit', method: 'POST' },
        ui: {
            theme: 'default',
            density: 'comfortable',
            columns: 12,
            gap: 4,
            labelPosition: 'top',
            showProgress: false,
            dirtyGuard: false,
            clearWhenHidden: 'never',
            timezone: 'UTC',
            wizardNavigation: 'linear',
            errorDisplay: { strategy: 'all', placement: 'inline' },
            modal: { size: 'md', side: 'right', hideTitle: false },
        },
        validation: {
            mode: 'on_submit',
            usePrecognition: false,
            endpoint: '/forms/wave4e-c2/validate',
            debounceMs: 300,
        },
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 500,
            endpoint: null,
            ttlHours: 24,
            pendingRestore: null,
        },
        drafts: {
            enabled: false,
            activeDraftId: null,
            endpoint: null,
            availableDrafts: [],
        },
        initialValues: {},
        readOnlyValues: {},
        deprecatedFields: {},
        schema: nodes,
        actions: { position: 'footer', align: 'end', items: [] },
        ...overrides,
    };
}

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

function makeQuizCheckResult(
    question: string,
    outcome: QuizCheckResult['outcome'] = 'correct',
    awarded: number | null = 2,
): QuizCheckResult {
    return {
        question,
        outcome,
        awarded,
        feedback: outcome === 'correct' ? 'Well done.' : 'Try again.',
        explanation: 'Expected answer explanation.',
    };
}

function makeTimer(overrides: Partial<TimerState> = {}): TimerState {
    return {
        id: 'timer-step-1',
        scope: 'step:part-1',
        status: 'running',
        startedAt: '2026-12-23T03:00:00.000Z',
        deadlineAt: '2026-12-23T03:05:00.000Z',
        durationSeconds: 300,
        multiplier: 1,
        onExpire: 'lock_and_advance',
        warnAt: [120, 60],
        graceSeconds: 15,
        extension: null,
        pause: null,
        essential: false,
        ...overrides,
    };
}

function makeFakeTrack(kind: 'video' | 'audio'): {
    track: MediaStreamTrack;
    stop: ReturnType<typeof vi.fn>;
} {
    const stop = vi.fn();
    const listeners = new Map<string, Array<() => void>>();
    const track = {
        kind,
        readyState: 'live',
        stop,
        addEventListener: vi.fn((event: string, cb: () => void) => {
            const list = listeners.get(event) ?? [];
            list.push(cb);
            listeners.set(event, list);
        }),
        removeEventListener: vi.fn((event: string, cb: () => void) => {
            const list = listeners.get(event) ?? [];
            listeners.set(
                event,
                list.filter((fn) => fn !== cb),
            );
        }),
    } as unknown as MediaStreamTrack;
    return { track, stop };
}

function makeFakeStream(tracks: MediaStreamTrack[]): MediaStream {
    return {
        getTracks: () => tracks,
        getVideoTracks: () => tracks.filter((t) => t.kind === 'video'),
        getAudioTracks: () => tracks.filter((t) => t.kind === 'audio'),
    } as unknown as MediaStream;
}

function createFakeVirtualizer(): UseVirtualizerFn {
    return (options) =>
        computed(() => {
            const visibleCount = Math.min(options.value.count, 5);
            const items: VirtualItemSlice[] = [];
            for (let i = 0; i < visibleCount; i += 1) {
                const size = options.value.estimateSize(i);
                items.push({
                    key: i,
                    index: i,
                    start: i * size,
                    end: (i + 1) * size,
                    size,
                });
            }
            return {
                getVirtualItems: () => items,
                getTotalSize: () => options.value.count * options.value.estimateSize(0),
                scrollToIndex: vi.fn(),
                measure: vi.fn(),
            };
        });
}

const InlinePortalStub = defineComponent({
    name: 'InlinePortalStub',
    setup(_props, { slots }) {
        return () => slots.default?.() ?? null;
    },
});

interface FakeIdbRequestLike<TResult> {
    result: TResult;
    error: DOMException | null;
    onsuccess: ((ev: Event) => void) | null;
    onerror: ((ev: Event) => void) | null;
}

class FakeUploadIdbControl {
    readonly stores = new Map<string, Map<string, unknown>>();
    readonly keyPaths = new Map<string, string>();
    readonly openCalls: Array<{ name: string; version: number | undefined }> = [];
    readonly createdStores: FakeCreatedStoreLog[] = [];
    readonly transactions: FakeTransactionLog[] = [];
    readonly ops: FakeStoreOpLog[] = [];
    version: number;
    closed = false;

    constructor(initialVersion = 0) {
        this.version = initialVersion;
    }

    resetLogs(): void {
        this.transactions.length = 0;
        this.ops.length = 0;
    }

    seed(storeName: string, key: string, value: unknown, keyPath = 'key'): void {
        let store = this.stores.get(storeName);
        if (!store) {
            store = new Map<string, unknown>();
            this.stores.set(storeName, store);
            this.keyPaths.set(storeName, keyPath);
        }
        store.set(key, value);
    }

    readRaw(storeName: string, key: string): unknown {
        return this.stores.get(storeName)?.get(key);
    }

    storeSize(storeName: string): number {
        return this.stores.get(storeName)?.size ?? 0;
    }

    private extractRecordKey(storeName: string, value: unknown): string {
        const keyPath = this.keyPaths.get(storeName) ?? 'key';
        if (typeof value === 'object' && value !== null && !Array.isArray(value)) {
            const candidate = Reflect.get(value, keyPath);
            if (typeof candidate === 'string') {
                return candidate;
            }
        }
        return '';
    }

    createFactory(): IDBFactory {
        const control = this;

        const db = {
            objectStoreNames: {
                contains: (name: string): boolean => control.stores.has(name),
            },
            onversionchange: null as ((ev: Event) => void) | null,
            close(): void {
                control.closed = true;
            },
            createObjectStore(
                name: string,
                options?: IDBObjectStoreParameters,
            ): IDBObjectStore {
                control.createdStores.push({ name, keyPath: options?.keyPath });
                if (!control.stores.has(name)) {
                    control.stores.set(name, new Map<string, unknown>());
                }
                if (typeof options?.keyPath === 'string') {
                    control.keyPaths.set(name, options.keyPath);
                }
                return {} as unknown as IDBObjectStore;
            },
            transaction(
                storeNames: string | string[],
                mode?: IDBTransactionMode,
            ): IDBTransaction {
                const scopedNames = Array.isArray(storeNames) ? [...storeNames] : [storeNames];
                control.transactions.push({
                    storeNames: scopedNames,
                    mode: mode ?? 'readonly',
                });

                let pending = 0;
                let completeScheduled = false;
                const tx = {
                    error: null as DOMException | null,
                    oncomplete: null as ((ev: Event) => void) | null,
                    onerror: null as ((ev: Event) => void) | null,
                    onabort: null as ((ev: Event) => void) | null,
                    abort(): void {
                        tx.onabort?.(new Event('abort'));
                    },
                    objectStore(name: string): IDBObjectStore {
                        if (!scopedNames.includes(name)) {
                            throw new DOMException(
                                `Object store "${name}" is not in transaction scope.`,
                                'NotFoundError',
                            );
                        }
                        const backing = control.stores.get(name);
                        if (!backing) {
                            throw new DOMException(
                                `Object store "${name}" not found.`,
                                'NotFoundError',
                            );
                        }

                        const schedule = <TResult>(
                            compute: () => TResult,
                        ): IDBRequest<TResult> => {
                            const req: FakeIdbRequestLike<TResult> = {
                                result: undefined as unknown as TResult,
                                error: null,
                                onsuccess: null,
                                onerror: null,
                            };
                            pending += 1;
                            completeScheduled = false;
                            queueMicrotask(() => {
                                req.result = compute();
                                req.onsuccess?.(new Event('success'));
                                pending -= 1;
                                if (pending === 0 && !completeScheduled) {
                                    completeScheduled = true;
                                    queueMicrotask(() => {
                                        if (pending === 0) {
                                            tx.oncomplete?.(new Event('complete'));
                                        }
                                    });
                                }
                            });
                            return req as unknown as IDBRequest<TResult>;
                        };

                        return {
                            get(key: IDBValidKey): IDBRequest<unknown> {
                                const stringKey = String(key);
                                control.ops.push({ store: name, op: 'get', key: stringKey });
                                return schedule(() => backing.get(stringKey));
                            },
                            getAll(): IDBRequest<unknown[]> {
                                control.ops.push({ store: name, op: 'getAll' });
                                return schedule(() => Array.from(backing.values()));
                            },
                            put(value: unknown): IDBRequest<IDBValidKey> {
                                const recordKey = control.extractRecordKey(name, value);
                                control.ops.push({ store: name, op: 'put', key: recordKey });
                                return schedule<IDBValidKey>(() => {
                                    backing.set(recordKey, value);
                                    return recordKey;
                                });
                            },
                            delete(key: IDBValidKey): IDBRequest<undefined> {
                                const stringKey = String(key);
                                control.ops.push({ store: name, op: 'delete', key: stringKey });
                                return schedule(() => {
                                    backing.delete(stringKey);
                                    return undefined;
                                });
                            },
                            clear(): IDBRequest<undefined> {
                                control.ops.push({ store: name, op: 'clear' });
                                return schedule(() => {
                                    backing.clear();
                                    return undefined;
                                });
                            },
                        } as unknown as IDBObjectStore;
                    },
                };

                return tx as unknown as IDBTransaction;
            },
        } as unknown as IDBDatabase;

        const factory = {
            open(name: string, version?: number): IDBOpenDBRequest {
                control.openCalls.push({ name, version });
                const requestedVersion = version ?? 1;
                const openReq = {
                    result: db,
                    error: null as DOMException | null,
                    onupgradeneeded: null as ((ev: Event) => void) | null,
                    onsuccess: null as ((ev: Event) => void) | null,
                    onerror: null as ((ev: Event) => void) | null,
                    onblocked: null as ((ev: Event) => void) | null,
                };

                queueMicrotask(() => {
                    if (requestedVersion > control.version) {
                        control.version = requestedVersion;
                        openReq.onupgradeneeded?.(new Event('upgradeneeded'));
                    }
                    openReq.onsuccess?.(new Event('success'));
                });

                return openReq as unknown as IDBOpenDBRequest;
            },
        };

        return factory as unknown as IDBFactory;
    }
}

function makeFakeStripe(
    overrides: Partial<{
        confirmPayment: StripeInstanceLike['confirmPayment'];
    }> = {},
): StripeInstanceLike {
    return {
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
        confirmPayment:
            overrides.confirmPayment ??
            vi.fn(async () => ({
                paymentIntent: { id: 'pi_c2', status: 'succeeded' },
            })),
    };
}

function makeUploadRecord(
    key: string,
    overrides: Partial<UploadIndexedDbRecord> = {},
): UploadIndexedDbRecord {
    return {
        key,
        protocol: 'tus',
        id: 'upload-c2-1',
        uploadUrl: '/forms/demo/uploads/tus/upload-c2-1',
        fieldPath: 'video',
        formKey: 'form-c2',
        fingerprint: 'fp-c2-1',
        createdAt: '2026-12-23T03:00:00.000Z',
        filename: 'clip.mp4',
        size: 5,
        lastPercent: 0,
        ...overrides,
    };
}

describe('Wave 4E Cycle 2 frontend regression tests', () => {
    const wrappers: VueWrapper[] = [];
    const fetchMock = vi.fn<typeof fetch>();
    const originalMediaDevices = navigator.mediaDevices;
    const originalPermissions = navigator.permissions;
    const originalSrcObjectDescriptor = Object.getOwnPropertyDescriptor(
        HTMLMediaElement.prototype,
        'srcObject',
    );
    const originalVisibilityDescriptor = Object.getOwnPropertyDescriptor(
        document,
        'visibilityState',
    );
    const srcObjectStore = new WeakMap<HTMLMediaElement, MediaProvider | null>();

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    function restoreVisibilityDescriptor(): void {
        if (originalVisibilityDescriptor) {
            Object.defineProperty(document, 'visibilityState', originalVisibilityDescriptor);
        } else {
            Object.defineProperty(document, 'visibilityState', {
                configurable: true,
                value: 'visible',
            });
        }
    }

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
        vi.useRealTimers();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        resetVirtualizerCacheForTests();
        window.history.replaceState({}, '', '/');
        restoreVisibilityDescriptor();
        if (originalSrcObjectDescriptor) {
            Object.defineProperty(
                HTMLMediaElement.prototype,
                'srcObject',
                originalSrcObjectDescriptor,
            );
        } else {
            delete (HTMLMediaElement.prototype as { srcObject?: unknown }).srcObject;
        }
        Object.defineProperty(navigator, 'mediaDevices', {
            configurable: true,
            value: originalMediaDevices,
        });
        Object.defineProperty(navigator, 'permissions', {
            configurable: true,
            value: originalPermissions,
        });
    });

    describe('1. useUploadStatus meta preservation', () => {
        beforeEach(() => {
            fetchMock.mockReset();
            vi.stubGlobal('fetch', fetchMock);
            Object.defineProperty(document, 'visibilityState', {
                configurable: true,
                value: 'visible',
            });
        });

        it('preserves valid meta fields, lowercases and trims 64-char hex sha256, drops invalid fields, and omits meta when none remain', async () => {
            const validUpperSha = `  ${'AB'.repeat(32)}  `;
            const expectedSha = 'ab'.repeat(32);

            const cases: Array<{
                rawMeta: unknown;
                expectHasMeta: boolean;
                expectedMeta?: TempUploadStatusResponse['meta'];
            }> = [
                {
                    rawMeta: {
                        width: 1200,
                        height: 800,
                        sha256: validUpperSha,
                        duration_seconds: 0,
                    },
                    expectHasMeta: true,
                    expectedMeta: {
                        width: 1200,
                        height: 800,
                        sha256: expectedSha,
                        duration_seconds: 0,
                    },
                },
                {
                    rawMeta: {
                        width: 0,
                        height: -5,
                        sha256: 'g'.repeat(64),
                        duration_seconds: 12.5,
                    },
                    expectHasMeta: true,
                    expectedMeta: {
                        duration_seconds: 12.5,
                    },
                },
                {
                    rawMeta: {
                        width: '1200',
                        height: null,
                        sha256: 'a'.repeat(63),
                        duration_seconds: -0.1,
                    },
                    expectHasMeta: false,
                },
                {
                    rawMeta: {
                        width: -1,
                        height: 0,
                        sha256: 'a'.repeat(65),
                        duration_seconds: '5',
                    },
                    expectHasMeta: false,
                },
                {
                    rawMeta: {},
                    expectHasMeta: false,
                },
                {
                    rawMeta: null,
                    expectHasMeta: false,
                },
                {
                    rawMeta: 'invalid',
                    expectHasMeta: false,
                },
            ];

            for (const testCase of cases) {
                fetchMock.mockReset();
                fetchMock.mockResolvedValueOnce(
                    makeJsonResponse({
                        token: 'tmp_meta_case',
                        status: 'clean',
                        scan: { status: 'clean' },
                        previewUrl: '/_form-builder/demo/uploads/temp/tmp_meta_case/preview',
                        meta: testCase.rawMeta,
                    }),
                );

                const received: TempUploadStatusResponse[] = [];
                const scope = effectScope();
                const state = scope.run(() =>
                    useUploadStatus({
                        statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_meta_case/status',
                        initialStatus: 'scanning',
                        initialScan: { status: 'pending' },
                        immediate: false,
                        onStatus: (resp) => {
                            received.push(resp);
                        },
                    }),
                );
                expect(state).toBeDefined();
                const ok = await state!.pollOnce();
                expect(ok).toBe(true);
                expect(received).toHaveLength(1);

                const response = received[0]!;
                if (testCase.expectHasMeta) {
                    expect(Object.prototype.hasOwnProperty.call(response, 'meta')).toBe(true);
                    expect(response.meta).toEqual(testCase.expectedMeta);
                } else {
                    expect(Object.prototype.hasOwnProperty.call(response, 'meta')).toBe(false);
                    expect(response.meta).toBeUndefined();
                }

                scope.stop();
            }
        });
    });

    describe('2. ImageUploadField annotator meta seam', () => {
        const StubAnnotator = defineComponent({
            name: 'StubAnnotator',
            props: {
                open: { type: Boolean, default: false },
                fieldPath: { type: String, default: '' },
                index: { type: Number, default: 0 },
                token: { type: String, default: '' },
                filename: { type: String, default: '' },
                imageSrc: { type: String as PropType<string | null>, default: null },
                imageMeta: {
                    type: Object as PropType<{
                        width: number;
                        height: number;
                        sha256: string;
                    } | null>,
                    default: null,
                },
                uploadStatus: {
                    type: String as PropType<TempUploadWireStatus | null>,
                    default: null,
                },
                initialLayer: {
                    type: Object as PropType<Record<string, unknown> | null>,
                    default: null,
                },
                annotation: {
                    type: Object as PropType<Record<string, unknown> | null>,
                    default: null,
                },
                hideTrigger: { type: Boolean, default: true },
            },
            setup(stubProps) {
                return () =>
                    h('div', {
                        'data-testid': 'stub-annotator',
                        'data-open': String(stubProps.open),
                        'data-upload-status': stubProps.uploadStatus ?? '',
                    });
            },
        });

        function mountImageField(options: {
            initialValue: UploadModelValue;
            scanning?: FileFieldScanSchema;
            useAnnotatorSlot?: boolean;
            onSlotCapture?: (payload: {
                imageMeta: unknown;
                uploadStatus: unknown;
            }) => void;
        }) {
            const model = ref<UploadModelValue>(options.initialValue);
            const emittedValues: UploadModelValue[] = [];
            const contextToken = shallowRef('ctx_image_c2');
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
            const registry = createRegistry();
            registry.registerComponent('image-annotator', StubAnnotator);

            const fieldSchema = makeField({
                component: 'image',
                name: 'photo',
                path: 'photo',
                label: 'Photo',
                annotation: { tools: ['pen'] },
                props: {
                    uploadEndpoint: UPLOAD_ENDPOINT,
                    annotation: { tools: ['pen'] },
                    ...(options.scanning ? { scanning: options.scanning } : {}),
                },
            });

            const runtimeKey: symbol = FORM_RUNTIME_KEY;
            const pluginKey: symbol = FORM_BUILDER_PLUGIN_KEY;

            const Host = defineComponent({
                name: 'ImageAnnotatorHost',
                setup() {
                    return () =>
                        h(
                            ImageUploadField,
                            {
                                field: fieldSchema,
                                modelValue: model.value,
                                id: 'fb-photo-c2',
                                errors: [],
                                disabled: false,
                                readonly: false,
                                required: false,
                                loading: false,
                                'onUpdate:modelValue': (next: UploadModelValue) => {
                                    model.value = next;
                                    emittedValues.push(next);
                                },
                            },
                            options.useAnnotatorSlot
                                ? {
                                      annotator: (slotProps: {
                                          imageMeta: unknown;
                                          uploadStatus: unknown;
                                          open: boolean;
                                      }) => {
                                          options.onSlotCapture?.({
                                              imageMeta: slotProps.imageMeta,
                                              uploadStatus: slotProps.uploadStatus,
                                          });
                                          return h('div', {
                                              'data-testid': 'annotator-slot',
                                              'data-open': String(slotProps.open),
                                              'data-upload-status': String(
                                                  slotProps.uploadStatus ?? '',
                                              ),
                                          });
                                      },
                                  }
                                : undefined,
                        );
                },
            });

            const wrapper = track(
                mount(Host, {
                    attachTo: document.body,
                    global: {
                        provide: {
                            [pluginKey]: { registry },
                            [runtimeKey]: {
                                schema: readonly(schemaRef),
                                contextToken: readonly(contextToken),
                                interpolate: (text: string | null | undefined) => text ?? '',
                                getWarnings: () => [],
                                getPositiveFeedback: () => null,
                                getInfoFeedback: () => null,
                                getActionableErrors: () => [],
                                emitEvent: vi.fn(),
                            },
                        },
                    },
                }),
            );

            return { wrapper, model, emittedValues };
        }

        beforeEach(() => {
            vi.useFakeTimers();
            vi.setSystemTime(new Date('2026-12-23T03:00:00.000Z'));
            Object.defineProperty(document, 'visibilityState', {
                configurable: true,
                value: 'visible',
            });
            fetchMock.mockReset();
            vi.stubGlobal('fetch', fetchMock);
        });

        it('enables annotation and passes normalized imageMeta when only item.meta is present on a sync clean upload', async () => {
            const upperSha = 'A1'.repeat(32);
            const expectedSha = 'a1'.repeat(32);

            const { wrapper } = mountImageField({
                initialValue: {
                    token: 'tmp_sync_clean',
                    name: 'sync.png',
                    size: 1024,
                    mime: 'image/png',
                    previewUrl: `${UPLOAD_ENDPOINT}/tmp_sync_clean/preview`,
                    status: 'clean',
                    scan: { status: 'clean' },
                    meta: {
                        width: 1280,
                        height: 720,
                        sha256: `  ${upperSha}  `,
                    },
                },
            });

            const annotateBtn = wrapper.get('[data-slot="annotate-button"]');
            await annotateBtn.trigger('click');
            await nextTick();

            const annotator = wrapper.getComponent(StubAnnotator);
            expect(annotator.props('open')).toBe(true);
            expect(annotator.props('uploadStatus')).toBe('clean');
            expect(annotator.props('imageMeta')).toEqual({
                width: 1280,
                height: 720,
                sha256: expectedSha,
            });
        });

        it('merges response.meta when async scan transitions scanning -> clean and omits meta when blocked', async () => {
            const cleanSha = 'CD'.repeat(32);
            fetchMock.mockResolvedValueOnce(
                makeJsonResponse({
                    token: 'tmp_async_clean',
                    status: 'clean',
                    scan: { status: 'clean' },
                    previewUrl: `${UPLOAD_ENDPOINT}/tmp_async_clean/preview?signature=ok`,
                    meta: {
                        width: 640,
                        height: 480,
                        sha256: cleanSha,
                    },
                }),
            );

            const cleanMount = mountImageField({
                scanning: makeScanSchema(),
                initialValue: {
                    token: 'tmp_async_clean',
                    name: 'async.png',
                    size: 512,
                    mime: 'image/png',
                    previewUrl: null,
                    status: 'scanning',
                    scan: { status: 'pending' },
                },
            });

            expect(cleanMount.wrapper.find('[data-slot="annotate-button"]').exists()).toBe(false);

            await vi.advanceTimersByTimeAsync(1000);
            await flushPromises();
            await nextTick();

            expect(cleanMount.model.value).toMatchObject({
                token: 'tmp_async_clean',
                status: 'clean',
                meta: {
                    width: 640,
                    height: 480,
                    sha256: 'cd'.repeat(32),
                },
            });

            await cleanMount.wrapper.get('[data-slot="annotate-button"]').trigger('click');
            await nextTick();
            const annotator = cleanMount.wrapper.getComponent(StubAnnotator);
            expect(annotator.props('imageMeta')).toEqual({
                width: 640,
                height: 480,
                sha256: 'cd'.repeat(32),
            });
            expect(annotator.props('uploadStatus')).toBe('clean');
            cleanMount.wrapper.unmount();

            // Blocked transition (quarantined + infected) must not emit or merge response.meta.
            fetchMock.mockReset();
            fetchMock.mockResolvedValueOnce(
                makeJsonResponse({
                    token: 'tmp_async_blocked',
                    status: 'quarantined',
                    scan: { status: 'infected', message: 'Threat detected.' },
                    previewUrl: null,
                    meta: {
                        width: 640,
                        height: 480,
                        sha256: 'EF'.repeat(32),
                    },
                }),
            );

            const blockedMount = mountImageField({
                scanning: makeScanSchema(),
                initialValue: {
                    token: 'tmp_async_blocked',
                    name: 'blocked.png',
                    size: 512,
                    mime: 'image/png',
                    previewUrl: null,
                    status: 'scanning',
                    scan: { status: 'pending' },
                },
            });

            await vi.advanceTimersByTimeAsync(1000);
            await flushPromises();
            await nextTick();

            expect(blockedMount.model.value).toBeNull();
            expect(blockedMount.emittedValues).toEqual([null]);
            expect(
                blockedMount.wrapper
                    .find('[data-slot="upload-item"][data-state="infected"]')
                    .exists(),
            ).toBe(true);
            expect(blockedMount.wrapper.find('[data-slot="annotate-button"]').exists()).toBe(false);
        });

        it('keeps hydrated record with annotation.image and status === undefined annotatable and passes uploadStatus: clean', async () => {
            const hydratedSha = '12'.repeat(32);
            const hydratedItem: HydratedAnnotatedItem = {
                token: 'stored_hydrated_1',
                name: 'hydrated.png',
                size: 2048,
                mime: 'image/png',
                previewUrl: `${UPLOAD_ENDPOINT}/stored_hydrated_1/preview`,
                annotation: {
                    version: 1,
                    image: {
                        width: 800,
                        height: 600,
                        sha256: hydratedSha,
                    },
                    shapes: [],
                },
            };

            // Default annotator component path
            const componentMount = mountImageField({ initialValue: hydratedItem });
            await componentMount.wrapper.get('[data-slot="annotate-button"]').trigger('click');
            await nextTick();
            const annotator = componentMount.wrapper.getComponent(StubAnnotator);
            expect(annotator.props('open')).toBe(true);
            expect(annotator.props('uploadStatus')).toBe('clean');
            expect(annotator.props('imageMeta')).toEqual({
                width: 800,
                height: 600,
                sha256: hydratedSha,
            });
            expect(annotator.props('initialLayer')).toEqual(hydratedItem.annotation);
            componentMount.wrapper.unmount();

            // Scoped #annotator slot path
            const capturedSlots: Array<{ imageMeta: unknown; uploadStatus: unknown }> = [];
            const slotMount = mountImageField({
                initialValue: hydratedItem,
                useAnnotatorSlot: true,
                onSlotCapture: (payload) => {
                    capturedSlots.push(payload);
                },
            });
            await slotMount.wrapper.get('[data-slot="annotate-button"]').trigger('click');
            await nextTick();
            const latestSlot = capturedSlots[capturedSlots.length - 1];
            expect(latestSlot).toEqual({
                imageMeta: {
                    width: 800,
                    height: 600,
                    sha256: hydratedSha,
                },
                uploadStatus: 'clean',
            });
        });
    });

    describe('3. Quiz live-region centralization', () => {
        it('mounts exactly one quiz-live-status region in FormRendererBody with multiple graded RadioGroupFields', async () => {
            const q1 = makeField({
                component: 'radio-group',
                name: 'q1',
                path: 'q1',
                label: 'Question 1',
                quiz: { points: 2, graded: true },
                options: [
                    { value: 'a', label: 'Choice A' },
                    { value: 'b', label: 'Choice B' },
                ],
            });
            const q2 = makeField({
                component: 'radio-group',
                name: 'q2',
                path: 'q2',
                label: 'Question 2',
                quiz: { points: 3, graded: true },
                options: [
                    { value: 'x', label: 'Choice X' },
                    { value: 'y', label: 'Choice Y' },
                ],
            });

            const schema = makeMinimalSchema([q1, q2], {
                initialValues: { q1: 'a', q2: 'x' },
                quiz: {
                    attemptId: 'att-c2-1',
                    attemptNumber: 1,
                    attemptsAllowed: 2,
                    feedback: 'immediate',
                    passMark: 60,
                    showPoints: true,
                    locked: {
                        q1: makeQuizCheckResult('q1', 'correct', 2),
                        q2: makeQuizCheckResult('q2', 'incorrect', 0),
                    },
                    checkEndpoint: '/forms/wave4e-c2/quiz/check',
                    startEndpoint: '/forms/wave4e-c2/quiz/attempts',
                },
            });

            const wrapper = track(
                mount(FormRendererBody, {
                    props: { schema },
                    attachTo: document.body,
                }),
            );
            await flushPromises();
            await nextTick();

            const liveRegions = wrapper.findAll('[data-slot="quiz-live-status"]');
            expect(liveRegions).toHaveLength(1);
            expect(liveRegions[0]?.attributes('role')).toBe('status');
            expect(liveRegions[0]?.attributes('aria-live')).toBe('polite');
            expect(liveRegions[0]?.attributes('aria-atomic')).toBe('true');

            const feedbacks = wrapper.findAll('[data-slot="quiz-feedback"]');
            expect(feedbacks).toHaveLength(2);
            for (const fb of feedbacks) {
                expect(fb.attributes('role')).toBeUndefined();
                expect(fb.attributes('aria-live')).toBeUndefined();
                expect(fb.attributes('aria-atomic')).toBeUndefined();
            }
        });

        it('omits role/aria-live/aria-atomic on FormQuizFeedback inside active runtime.quiz and retains them standalone', () => {
            const scope = effectScope();
            const quiz = scope.run(() =>
                useQuiz({
                    spec: {
                        attemptId: 'att-standalone-check',
                        attemptNumber: 1,
                        attemptsAllowed: 2,
                        feedback: 'immediate',
                        passMark: 70,
                        showPoints: true,
                        locked: {},
                    },
                    contextToken: 'ctx-quiz-fb',
                }),
            );
            expect(quiz).toBeDefined();

            const runtimeKey: symbol = FORM_RUNTIME_KEY;
            const insideQuiz = track(
                mount(FormQuizFeedback, {
                    props: {
                        result: makeQuizCheckResult('q1', 'correct', 2),
                        maxPoints: 2,
                    },
                    global: {
                        provide: {
                            [runtimeKey]: { quiz },
                        },
                    },
                }),
            );
            expect(insideQuiz.attributes('role')).toBeUndefined();
            expect(insideQuiz.attributes('aria-live')).toBeUndefined();
            expect(insideQuiz.attributes('aria-atomic')).toBeUndefined();
            insideQuiz.unmount();
            scope.stop();

            const standalone = track(
                mount(FormQuizFeedback, {
                    props: {
                        result: makeQuizCheckResult('q1', 'correct', 2),
                        maxPoints: 2,
                    },
                }),
            );
            expect(standalone.attributes('role')).toBe('status');
            expect(standalone.attributes('aria-live')).toBe('polite');
            expect(standalone.attributes('aria-atomic')).toBe('true');
        });
    });

    describe('4. Step-only timer live region', () => {
        it('renders live-region spans when secondary=true with default suppressLiveRegions=false and suppresses them when true', () => {
            const withLiveRegions = track(
                mount(FormTimer, {
                    props: {
                        timer: makeTimer({ id: 'timer-step-live' }),
                        remainingMs: 120_000,
                        secondary: true,
                    },
                }),
            );
            const polite = withLiveRegions.find('[data-slot="timer-live-polite"]');
            const assertive = withLiveRegions.find('[data-slot="timer-live-assertive"]');
            expect(polite.exists()).toBe(true);
            expect(polite.attributes('role')).toBe('status');
            expect(polite.attributes('aria-live')).toBe('polite');
            expect(polite.attributes('aria-atomic')).toBe('true');
            expect(assertive.exists()).toBe(true);
            expect(assertive.attributes('role')).toBe('alert');
            expect(assertive.attributes('aria-live')).toBe('assertive');
            expect(assertive.attributes('aria-atomic')).toBe('true');
            withLiveRegions.unmount();

            const suppressed = track(
                mount(FormTimer, {
                    props: {
                        timer: makeTimer({ id: 'timer-step-suppressed' }),
                        remainingMs: 120_000,
                        secondary: true,
                        suppressLiveRegions: true,
                    },
                }),
            );
            expect(suppressed.find('[data-slot="timer-live-polite"]').exists()).toBe(false);
            expect(suppressed.find('[data-slot="timer-live-assertive"]').exists()).toBe(false);
        });
    });

    describe('5. TreeSelectField ARIA roles', () => {
        it('sets role="group" aria-label="Selected options" on chips wrapper and role="none" on virtualizer spacer', async () => {
            registerVirtualizer(createFakeVirtualizer());

            const options: TreeOptionItem[] = Array.from({ length: 201 }, (_, idx) => ({
                value: `node-${idx}`,
                label: `Node ${idx}`,
            }));

            const wrapper = track(
                mount(TreeSelectField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'tree-select',
                            name: 'categories',
                            path: 'categories',
                            label: 'Categories',
                            options,
                            props: {
                                tree: {
                                    multiple: true,
                                    selectable: 'any',
                                    cascade: false,
                                    storeStrategy: 'all',
                                    lazy: false,
                                    expandToLevel: 0,
                                    showPath: false,
                                    virtualizeAbove: 200,
                                },
                            },
                        }),
                        modelValue: ['node-0', 'node-1'],
                        id: 'fb-tree-c2',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                    global: {
                        stubs: {
                            PopoverPortal: InlinePortalStub,
                        },
                    },
                }),
            );
            await flushPromises();
            await nextTick();

            const chipsGroup = wrapper.get('div[role="group"]');
            expect(chipsGroup.attributes('aria-label')).toBe('Selected options');
            expect(chipsGroup.text()).toContain('Node 0');
            expect(chipsGroup.text()).toContain('Node 1');

            await wrapper.get('button[role="combobox"]').trigger('click');
            await flushPromises();
            await nextTick();
            await flushPromises();
            await nextTick();

            const spacer = wrapper.get('[role="tree"] div[role="none"]');
            expect(spacer.element.tagName).toBe('DIV');
            expect(spacer.attributes('role')).toBe('none');
            expect(spacer.attributes('style')).toContain('height: 7236px');
        });
    });

    describe('6. Media capture idle focus return', () => {
        beforeEach(() => {
            Object.defineProperty(HTMLMediaElement.prototype, 'srcObject', {
                configurable: true,
                get(this: HTMLMediaElement): MediaProvider | null {
                    return srcObjectStore.get(this) ?? null;
                },
                set(this: HTMLMediaElement, value: MediaProvider | null): void {
                    srcObjectStore.set(this, value);
                },
            });
            Object.defineProperty(document, 'visibilityState', {
                configurable: true,
                value: 'visible',
            });
        });

        function mockGrantedMedia(trackKinds: Array<'video' | 'audio'>): Array<ReturnType<typeof vi.fn>> {
            const fakes = trackKinds.map((kind) => makeFakeTrack(kind));
            const stream = makeFakeStream(fakes.map((f) => f.track));
            Object.defineProperty(navigator, 'mediaDevices', {
                configurable: true,
                value: {
                    getUserMedia: vi.fn(async () => stream),
                    enumerateDevices: vi.fn(async () => []),
                },
            });
            Object.defineProperty(navigator, 'permissions', {
                configurable: true,
                value: {
                    query: vi.fn(async () => ({ state: 'granted' })),
                },
            });
            return fakes.map((f) => f.stop);
        }

        async function assertNoMountStealAndFocusReturn(
            mountComponent: () => VueWrapper,
            trackKinds: Array<'video' | 'audio'>,
        ): Promise<void> {
            const stopSpies = mockGrantedMedia(trackKinds);

            const outsideInput = document.createElement('input');
            outsideInput.type = 'text';
            document.body.appendChild(outsideInput);
            outsideInput.focus();
            expect(document.activeElement).toBe(outsideInput);

            const wrapper = track(mountComponent());
            await flushPromises();
            await nextTick();

            expect(wrapper.find('[data-state="idle"]').exists()).toBe(true);
            expect(document.activeElement).toBe(outsideInput);

            const startBtn = wrapper.get('[data-state-primary]');
            expect(startBtn.element).toBeInstanceOf(HTMLButtonElement);
            (startBtn.element as HTMLButtonElement).focus();
            await startBtn.trigger('click');
            await flushPromises();
            await nextTick();

            expect(wrapper.find('[data-state="ready"]').exists()).toBe(true);

            const cancelBtn = wrapper
                .findAll('button')
                .find((btn) => btn.text().trim() === 'Cancel');
            expect(cancelBtn).toBeDefined();
            (cancelBtn!.element as HTMLButtonElement).focus();
            await cancelBtn!.trigger('click');
            await flushPromises();
            await nextTick();

            expect(wrapper.find('[data-state="idle"]').exists()).toBe(true);
            for (const stopSpy of stopSpies) {
                expect(stopSpy).toHaveBeenCalledTimes(1);
            }

            const returnedPrimary = wrapper.get('[data-state-primary]').element;
            expect(returnedPrimary).toBeInstanceOf(HTMLButtonElement);
            expect((returnedPrimary as HTMLButtonElement).disabled).toBe(false);
            expect(document.activeElement).toBe(returnedPrimary);

            outsideInput.remove();
        }

        it('FormCameraCapture does not steal focus on mount and returns focus to idle primary button on cancel', async () => {
            await assertNoMountStealAndFocusReturn(
                () =>
                    mount(FormCameraCapture, {
                        attachTo: document.body,
                        props: {
                            fieldPath: 'photo_capture',
                            label: 'Photo',
                            capture: { facingMode: 'environment' },
                        },
                    }),
                ['video'],
            );
        });

        it('FormAudioRecorder does not steal focus on mount and returns focus to idle primary button on cancel', async () => {
            await assertNoMountStealAndFocusReturn(
                () =>
                    mount(FormAudioRecorder, {
                        attachTo: document.body,
                        props: {
                            fieldPath: 'voice_note',
                            label: 'Voice note',
                            capture: { maxDuration: 60 },
                        },
                    }),
                ['audio'],
            );
        });

        it('FormVideoRecorder does not steal focus on mount and returns focus to idle primary button on cancel', async () => {
            await assertNoMountStealAndFocusReturn(
                () =>
                    mount(FormVideoRecorder, {
                        attachTo: document.body,
                        props: {
                            fieldPath: 'video_clip',
                            label: 'Video clip',
                            capture: { audio: true, maxDuration: 60 },
                        },
                    }),
                ['video', 'audio'],
            );
        });
    });

    describe('7. usePaymentField returnTo', () => {
        it('includes relative returnTo with fb_payment and fb_payment_error stripped when allowRedirects is true', async () => {
            const capturedBodies: Array<Record<string, unknown>> = [];
            const fetchImpl: typeof fetch = vi.fn(async (_url, init) => {
                capturedBodies.push(
                    JSON.parse(String(init?.body ?? '{}')) as Record<string, unknown>,
                );
                return makeJsonResponse({
                    paymentId: '01PAYC2A',
                    clientSecret: 'pi_c2a_secret',
                    amount: 2500,
                    currency: 'gbp',
                    status: 'requires_payment_method',
                });
            });

            window.history.replaceState(
                {},
                '',
                '/checkout?step=2&fb_payment=01OLD&fb_payment_error=mismatch&ref=abc',
            );

            const ctrl = usePaymentField({
                fieldPath: 'payment',
                config: {
                    gateway: 'stripe',
                    client: { publishableKey: 'pk_test_c2', locale: 'en-GB' },
                    currency: 'gbp',
                    amount: { formula: null, dependencies: [], quoted: true, exponent: 2 },
                    quoteEndpoint: '/quote',
                    intentEndpoint: '/intent',
                    returnUrl: '/return',
                    allowRedirects: true,
                    captureLater: false,
                    lockAmountInputs: true,
                },
                contextToken: 'ctx-pay-c2',
                loadStripeFn: async () => makeFakeStripe(),
                fetchImpl,
                validateBeforePayment: async () => true,
            });

            const host = document.createElement('div');
            document.body.appendChild(host);
            try {
                await ctrl.mountElement(host);
                await ctrl.prepare();
                expect(capturedBodies).toHaveLength(1);
                expect(capturedBodies[0]?.returnTo).toBe('/checkout?step=2&ref=abc');

                window.history.replaceState(
                    {},
                    '',
                    '/checkout?fb_payment=01OLD&fb_payment_error=failed',
                );
                await ctrl.prepare();
                expect(capturedBodies).toHaveLength(2);
                expect(capturedBodies[1]?.returnTo).toBe('/checkout');
            } finally {
                ctrl.dispose();
                host.remove();
            }
        });

        it('omits returnTo from POST /intent when allowRedirects is false', async () => {
            const capturedBodies: Array<Record<string, unknown>> = [];
            const fetchImpl: typeof fetch = vi.fn(async (_url, init) => {
                capturedBodies.push(
                    JSON.parse(String(init?.body ?? '{}')) as Record<string, unknown>,
                );
                return makeJsonResponse({
                    paymentId: '01PAYC2B',
                    clientSecret: 'pi_c2b_secret',
                    amount: 2500,
                    currency: 'gbp',
                    status: 'requires_payment_method',
                });
            });

            window.history.replaceState(
                {},
                '',
                '/checkout?step=2&fb_payment=01OLD&fb_payment_error=mismatch&ref=abc',
            );

            const ctrl = usePaymentField({
                fieldPath: 'payment',
                config: {
                    gateway: 'stripe',
                    client: { publishableKey: 'pk_test_c2', locale: 'en-GB' },
                    currency: 'gbp',
                    amount: { formula: null, dependencies: [], quoted: true, exponent: 2 },
                    quoteEndpoint: '/quote',
                    intentEndpoint: '/intent',
                    returnUrl: '/return',
                    allowRedirects: false,
                    captureLater: false,
                    lockAmountInputs: true,
                },
                contextToken: 'ctx-pay-c2',
                loadStripeFn: async () => makeFakeStripe(),
                fetchImpl,
                validateBeforePayment: async () => true,
            });

            const host = document.createElement('div');
            document.body.appendChild(host);
            try {
                await ctrl.mountElement(host);
                await ctrl.prepare();
                expect(capturedBodies).toHaveLength(1);
                const body = capturedBodies[0]!;
                expect(Object.prototype.hasOwnProperty.call(body, 'returnTo')).toBe(false);
                expect(body.returnTo).toBeUndefined();
            } finally {
                ctrl.dispose();
                host.remove();
            }
        });
    });

    describe('8. uploadIndexedDb split blob store (DB_VERSION = 2)', () => {
        it('opens at version 2 creating fb-uploads and fb-upload-blobs with keyPath "key"', async () => {
            const control = new FakeUploadIdbControl(0);
            const store = createUploadIndexedDbStore({
                indexedDb: control.createFactory(),
            });

            const key = buildUploadStoreKey('form-c2', 'video', 'fp-open');
            expect(await store.get(key)).toBeNull();
            expect(store.isUsingFallback()).toBe(false);
            expect(control.openCalls).toEqual([
                { name: UPLOAD_INDEXED_DB_NAME, version: 2 },
            ]);
            expect(control.createdStores).toEqual([
                { name: UPLOAD_INDEXED_DB_STORE, keyPath: 'key' },
                { name: UPLOAD_INDEXED_DB_BLOB_STORE, keyPath: 'key' },
            ]);
            store.dispose();
        });

        it('keeps metadata-only put updates scoped to fb-uploads without touching fb-upload-blobs', async () => {
            const control = new FakeUploadIdbControl(0);
            const store = createUploadIndexedDbStore({
                indexedDb: control.createFactory(),
            });
            const blob = new Blob(['video'], { type: 'video/mp4' });
            const key = buildUploadStoreKey('form-c2', 'video', 'fp-split');

            await store.put(makeUploadRecord(key, { lastPercent: 10, blob }));
            control.resetLogs();

            await store.put(makeUploadRecord(key, { lastPercent: 60 }));

            expect(control.transactions).toEqual([
                { storeNames: [UPLOAD_INDEXED_DB_STORE], mode: 'readwrite' },
            ]);
            expect(
                control.ops.some((op) => op.store === UPLOAD_INDEXED_DB_BLOB_STORE),
            ).toBe(false);

            const rawMeta = control.readRaw(UPLOAD_INDEXED_DB_STORE, key) as Record<
                string,
                unknown
            >;
            expect(rawMeta.lastPercent).toBe(60);
            expect(Object.prototype.hasOwnProperty.call(rawMeta, 'blob')).toBe(false);

            const joined = await store.get(key);
            expect(joined?.lastPercent).toBe(60);
            expect(joined?.blob).toBe(blob);
            store.dispose();
        });

        it('splits put blobs into fb-upload-blobs, joins them on get/findByField, and deletes from both stores on remove/clear', async () => {
            const control = new FakeUploadIdbControl(0);
            const store = createUploadIndexedDbStore({
                indexedDb: control.createFactory(),
            });
            const blobA = new Blob(['aaaaa'], { type: 'video/mp4' });
            const blobB = new Blob(['bbbbb'], { type: 'video/mp4' });
            const keyA = buildUploadStoreKey('form-c2', 'video', 'fp-a');
            const keyB = buildUploadStoreKey('form-c2', 'video', 'fp-b');

            await store.put(makeUploadRecord(keyA, { id: 'up-a', fingerprint: 'fp-a', blob: blobA }));
            await store.put(makeUploadRecord(keyB, { id: 'up-b', fingerprint: 'fp-b', blob: blobB }));

            const rawMetaA = control.readRaw(UPLOAD_INDEXED_DB_STORE, keyA) as Record<
                string,
                unknown
            >;
            expect(Object.prototype.hasOwnProperty.call(rawMetaA, 'blob')).toBe(false);
            expect(control.readRaw(UPLOAD_INDEXED_DB_BLOB_STORE, keyA)).toEqual({
                key: keyA,
                blob: blobA,
            });

            expect((await store.get(keyA))?.blob).toBe(blobA);
            const found = await store.findByField('form-c2', 'video');
            expect(found).toHaveLength(2);
            expect(found.find((item) => item.key === keyA)?.blob).toBe(blobA);
            expect(found.find((item) => item.key === keyB)?.blob).toBe(blobB);

            await store.remove(keyA);
            expect(control.readRaw(UPLOAD_INDEXED_DB_STORE, keyA)).toBeUndefined();
            expect(control.readRaw(UPLOAD_INDEXED_DB_BLOB_STORE, keyA)).toBeUndefined();
            expect(control.storeSize(UPLOAD_INDEXED_DB_STORE)).toBe(1);
            expect(control.storeSize(UPLOAD_INDEXED_DB_BLOB_STORE)).toBe(1);

            await store.clear();
            expect(control.storeSize(UPLOAD_INDEXED_DB_STORE)).toBe(0);
            expect(control.storeSize(UPLOAD_INDEXED_DB_BLOB_STORE)).toBe(0);
            store.dispose();
        });

        it('returns legacy v1 inline record.blob from get and findByField when fb-upload-blobs has no entry', async () => {
            const control = new FakeUploadIdbControl(1);
            const legacyBlob = new Blob(['legacy'], { type: 'video/mp4' });
            const key = buildUploadStoreKey('form-legacy', 'video', 'fp-legacy');
            control.seed(
                UPLOAD_INDEXED_DB_STORE,
                key,
                makeUploadRecord(key, {
                    formKey: 'form-legacy',
                    fieldPath: 'video',
                    fingerprint: 'fp-legacy',
                    blob: legacyBlob,
                }),
            );

            const store = createUploadIndexedDbStore({
                indexedDb: control.createFactory(),
            });

            const fetched = await store.get(key);
            expect(control.createdStores).toEqual([
                { name: UPLOAD_INDEXED_DB_BLOB_STORE, keyPath: 'key' },
            ]);
            expect(control.readRaw(UPLOAD_INDEXED_DB_BLOB_STORE, key)).toBeUndefined();
            expect(fetched?.blob).toBe(legacyBlob);

            const listed = await store.findByField('form-legacy', 'video');
            expect(listed).toHaveLength(1);
            expect(listed[0]?.blob).toBe(legacyBlob);
            store.dispose();
        });
    });
});

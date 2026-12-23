import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, ref } from 'vue';
import {
    BOT_CLEARANCE_HEADER,
    CONTEXT_TOKEN_HEADER,
    FormHttpError,
} from '@/engine/http';
import {
    FormImageAnnotator,
    MAX_HISTORY_SIZE,
    annotatorPluginComponents,
    useImageAnnotator,
    type AnnotationLayer,
    type ImageAnnotationMeta,
} from '@/plugins/annotator';
import {
    FormAudioRecorder,
    FormCameraCapture,
    FormVideoRecorder,
    TEN_SECONDS_WARNING_MESSAGE,
    buildCaptureFilename,
    mediaCapturePluginComponents,
    selectSupportedMimeType,
    useMediaCapture,
    useMediaRecorder,
    type CaptureState,
} from '@/plugins/media-capture';
import {
    TUS_RESUMABLE_VERSION,
    createS3MultipartClient,
    createTusClient,
    createUploadIndexedDbStore,
    encodeTusMetadata,
    resumablePluginHelpers,
    useResumableUpload,
    type ResumableConfig,
    type TempUploadResponse,
} from '@/plugins/resumable';

function makeJsonResponse(
    body: unknown,
    status = 200,
    headers: Record<string, string> = {},
): Response {
    return new Response(
        status === 204 || (status === 200 && body === null) ? null : JSON.stringify(body),
        {
        status,
        headers: {
            ...(status === 204 ? {} : { 'Content-Type': 'application/json' }),
            ...headers,
        },
    });
}

function getHeader(init: RequestInit | undefined, name: string): string | null {
    const raw = init?.headers;
    if (!raw) {
        return null;
    }
    if (raw instanceof Headers) {
        return raw.get(name);
    }
    const lower = name.toLowerCase();
    if (Array.isArray(raw)) {
        const hit = raw.find(([k]) => k.toLowerCase() === lower);
        return hit ? hit[1] : null;
    }
    const record = raw as Record<string, string>;
    for (const [k, v] of Object.entries(record)) {
        if (k.toLowerCase() === lower) {
            return v;
        }
    }
    return null;
}

function makeTempUpload(overrides: Partial<TempUploadResponse> = {}): TempUploadResponse {
    return {
        token: 'tmp_01JTEST.sig',
        name: 'survey.mp4',
        size: 100,
        mime: 'video/mp4',
        previewUrl: '/forms/demo/uploads/tmp_01JTEST/preview',
        status: 'clean',
        scan: { status: 'clean' },
        ...overrides,
    };
}

function makeFakeTrack(kind: 'video' | 'audio' = 'video'): {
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

class FakeMediaRecorder {
    static supportedTypes = new Set<string>(['video/webm;codecs=vp9,opus', 'audio/webm;codecs=opus']);
    static instances: FakeMediaRecorder[] = [];

    static isTypeSupported(mimeType: string): boolean {
        return FakeMediaRecorder.supportedTypes.has(mimeType);
    }

    state: RecordingState = 'inactive';
    mimeType: string;
    ondataavailable: ((event: BlobEvent) => void) | null = null;
    onstop: (() => void) | null = null;
    onerror: ((event: Event) => void) | null = null;

    constructor(
        _stream: MediaStream,
        options?: MediaRecorderOptions,
    ) {
        this.mimeType = options?.mimeType ?? 'video/webm';
        FakeMediaRecorder.instances.push(this);
    }

    start(_timeslice?: number): void {
        this.state = 'recording';
    }

    pause(): void {
        this.state = 'paused';
    }

    resume(): void {
        this.state = 'recording';
    }

    stop(): void {
        this.state = 'inactive';
        this.onstop?.();
    }

    emitData(size: number, type = this.mimeType): void {
        const data = new Blob([new Uint8Array(size)], { type });
        this.ondataavailable?.({ data } as unknown as BlobEvent);
    }
}

function mountComposable<T>(factory: () => T): {
    result: T;
    unmount: () => void;
} {
    let result!: T;
    const Host = defineComponent({
        setup() {
            result = factory();
            return () => h('div');
        },
    });
    const wrapper = mount(Host);
    return { result, unmount: () => wrapper.unmount() };
}

function makeImageMeta(): ImageAnnotationMeta {
    return {
        width: 1000,
        height: 800,
        sha256: 'a'.repeat(64),
    };
}

describe('Wave 4E E08 plugin exports', () => {
    it('exports all required symbols from resumable, media-capture, and annotator entries', () => {
        expect(typeof useResumableUpload).toBe('function');
        expect(typeof createTusClient).toBe('function');
        expect(typeof createS3MultipartClient).toBe('function');
        expect(resumablePluginHelpers.useResumableUpload).toBe(useResumableUpload);

        expect(FormCameraCapture).toBeDefined();
        expect(FormAudioRecorder).toBeDefined();
        expect(FormVideoRecorder).toBeDefined();
        expect(typeof useMediaCapture).toBe('function');
        expect(typeof useMediaRecorder).toBe('function');
        expect(mediaCapturePluginComponents['camera-capture']).toBe(FormCameraCapture);
        expect(mediaCapturePluginComponents['audio-recorder']).toBe(FormAudioRecorder);
        expect(mediaCapturePluginComponents['video-recorder']).toBe(FormVideoRecorder);

        expect(FormImageAnnotator).toBeDefined();
        expect(typeof useImageAnnotator).toBe('function');
        expect(annotatorPluginComponents['image-annotator']).toBe(FormImageAnnotator);
    });
});

describe('resumable upload plugin', () => {
    afterEach(() => {
        vi.useRealTimers();
        vi.restoreAllMocks();
    });

    it('encodes tus Upload-Metadata safely for UTF-8 filenames', () => {
        const encoded = encodeTusMetadata({
            filename: 'résumé.pdf',
            filetype: 'application/pdf',
            field: 'cv',
        });
        expect(encoded).toContain('filename ');
        expect(encoded).toContain('filetype YXBwbGljYXRpb24vcGRm');
        expect(encoded).toContain('field Y3Y=');
    });

    it('sends canonical X-Form-Context-Token everywhere and X-Form-Bot-Clearance only on tus create', async () => {
        const calls: Array<{ url: string; method: string; init: RequestInit | undefined }> = [];
        const fetchImpl: typeof fetch = vi.fn(async (input, init) => {
            const url = String(input);
            const method = init?.method ?? 'GET';
            calls.push({ url, method, init });

            if (method === 'POST') {
                return new Response(null, {
                    status: 201,
                    headers: {
                        'Tus-Resumable': TUS_RESUMABLE_VERSION,
                        Location: '/forms/demo/uploads/tus/sess-1',
                        'Upload-Offset': '0',
                    },
                });
            }
            if (method === 'HEAD') {
                return new Response(null, {
                    status: 200,
                    headers: {
                        'Tus-Resumable': TUS_RESUMABLE_VERSION,
                        'Upload-Offset': '0',
                        'Upload-Length': '10',
                    },
                });
            }
            if (method === 'PATCH') {
                return new Response(null, {
                    status: 204,
                    headers: {
                        'Tus-Resumable': TUS_RESUMABLE_VERSION,
                        'Upload-Offset': '10',
                    },
                });
            }
            if (method === 'GET' && url.endsWith('/result')) {
                return makeJsonResponse(makeTempUpload({ size: 10 }), 200);
            }
            return new Response(null, { status: 204 });
        });

        const client = createTusClient({
            endpoint: '/forms/demo/uploads/tus',
            contextToken: 'ctx-tus-token',
            checksum: 'sha256',
            fetchImpl,
        });

        const file = new File(['0123456789'], 'clip.mp4', { type: 'video/mp4' });
        const created = await client.create(file, {
            fieldPath: 'video',
            botClearance: 'clr-123',
        });
        expect(created.uploadUrl).toBe('/forms/demo/uploads/tus/sess-1');
        await client.head(created.uploadUrl);
        const patched = await client.patch(created.uploadUrl, file, 0, { checksum: 'sha256' });
        expect(patched.offset).toBe(10);
        const res = await client.result(created.uploadUrl);
        expect(res.state).toBe('completed');
        await client.terminate(created.uploadUrl);

        for (const call of calls) {
            expect(getHeader(call.init, CONTEXT_TOKEN_HEADER)).toBe('ctx-tus-token');
            expect(getHeader(call.init, 'X-Form-Context')).toBeNull();
            expect(getHeader(call.init, 'Tus-Resumable')).toBe('1.0.0');
        }

        expect(getHeader(calls[0]?.init, BOT_CLEARANCE_HEADER)).toBe('clr-123');
        for (const call of calls.slice(1)) {
            expect(getHeader(call.init, BOT_CLEARANCE_HEADER)).toBeNull();
        }

        const patchChecksum = getHeader(calls[2]?.init, 'Upload-Checksum');
        if (globalThis.crypto?.subtle) {
            expect(patchChecksum).toMatch(/^sha256 [A-Za-z0-9+/]+=*$/);
        }
    });

    it('surfaces tus 460 checksum_mismatch as FormHttpError', async () => {
        const fetchImpl: typeof fetch = vi.fn(async () =>
            makeJsonResponse(
                { code: 'checksum_mismatch', message: 'Chunk checksum mismatch.' },
                460,
            ),
        );

        const client = createTusClient({
            endpoint: '/forms/demo/uploads/tus',
            contextToken: 'ctx-tus',
            fetchImpl,
        });

        let caught: unknown;
        try {
            await client.patch('/forms/demo/uploads/tus/s1', new Blob(['abc']), 0);
        } catch (err) {
            caught = err;
        }
        expect(caught).toBeInstanceOf(FormHttpError);
        expect(caught).toMatchObject({
            name: 'FormHttpError',
            status: 460,
            code: 'checksum_mismatch',
        });
    });

    it('handles S3 multipart batching, ListParts resume, 403 re-presign retry, and begin-only bot clearance', async () => {
        const controlCalls: Array<{ url: string; method: string; init: RequestInit | undefined }> = [];
        let presignCounter = 0;
        let part2PutAttempts = 0;

        const fetchImpl: typeof fetch = vi.fn(async (input, init) => {
            const url = String(input);
            const method = init?.method ?? 'GET';
            controlCalls.push({ url, method, init });

            if (url === '/forms/demo/uploads/multipart' && method === 'POST') {
                return makeJsonResponse(
                    {
                        sessionId: 'mpu-1',
                        partSize: 5,
                        partCount: 3,
                        expiresAt: '2026-12-23T00:00:00Z',
                    },
                    201,
                );
            }
            if (url === '/forms/demo/uploads/multipart/mpu-1' && method === 'GET') {
                return makeJsonResponse({
                    status: 'active',
                    partSize: 5,
                    partCount: 3,
                    uploaded: [{ partNumber: 1, size: 5, etag: '"etag-1"' }],
                });
            }
            if (url === '/forms/demo/uploads/multipart/mpu-1/parts' && method === 'POST') {
                presignCounter += 1;
                const body = JSON.parse(String(init?.body)) as {
                    parts: Array<{ partNumber: number }>;
                };
                return makeJsonResponse({
                    parts: body.parts.map((p) => ({
                        partNumber: p.partNumber,
                        url: `https://s3.example.test/mpu-1/part-${p.partNumber}?v=${presignCounter}`,
                        method: 'PUT',
                        headers: { 'x-amz-checksum-sha256': 'abc' },
                        expiresAt: '2026-12-23T00:15:00Z',
                    })),
                });
            }
            if (url === '/forms/demo/uploads/multipart/mpu-1/complete' && method === 'POST') {
                return makeJsonResponse(makeTempUpload({ size: 15 }), 200);
            }
            return new Response(null, { status: 204 });
        });

        const putFetchImpl: typeof fetch = vi.fn(async (input) => {
            const url = String(input);
            if (url.includes('/part-2?')) {
                part2PutAttempts += 1;
                if (part2PutAttempts === 1) {
                    return new Response('Expired', { status: 403 });
                }
                return new Response(null, { status: 200, headers: { ETag: '"etag-2"' } });
            }
            return new Response(null, { status: 200, headers: { ETag: '"etag-3"' } });
        });

        const client = createS3MultipartClient({
            endpoint: '/forms/demo/uploads/multipart',
            contextToken: 'ctx-s3',
            maxPartsPerPresignRequest: 1,
            retryDelaysMs: [0, 0],
            fetchImpl,
            putFetchImpl,
        });

        const began = await client.begin({
            field: 'dataset',
            filename: 'data.bin',
            mime: 'application/octet-stream',
            size: 15,
            botClearance: 'clr-s3',
        });
        expect(began.sessionId).toBe('mpu-1');

        const status = await client.listParts('mpu-1');
        const file = new File(['123456789012345'], 'data.bin', { type: 'application/octet-stream' });
        const parts = await client.uploadMissingParts({
            file,
            sessionId: 'mpu-1',
            partSize: status.partSize,
            partCount: status.partCount,
            alreadyUploaded: status.uploaded,
            parallelParts: 2,
        });
        expect(parts).toEqual([
            { partNumber: 1, etag: '"etag-1"' },
            { partNumber: 2, etag: '"etag-2"' },
            { partNumber: 3, etag: '"etag-3"' },
        ]);
        expect(part2PutAttempts).toBe(2);

        const done = await client.complete('mpu-1', parts);
        expect(done.state).toBe('completed');
        await client.abort('mpu-1');

        expect(getHeader(controlCalls[0]?.init, BOT_CLEARANCE_HEADER)).toBe('clr-s3');
        for (const call of controlCalls.slice(1)) {
            expect(getHeader(call.init, BOT_CLEARANCE_HEADER)).toBeNull();
            expect(getHeader(call.init, CONTEXT_TOKEN_HEADER)).toBe('ctx-s3');
            expect(getHeader(call.init, 'X-Form-Context')).toBeNull();
        }
    });

    it('falls back to in-memory store when IndexedDB is unavailable, supports pause/resume, removes on success, and announces at 25% steps', async () => {
        const store = createUploadIndexedDbStore({ indexedDb: null });
        expect(store.isUsingFallback()).toBe(true);

        const announcements: string[] = [];
        let serverOffset = 0;
        let patchCalls = 0;
        let shouldPauseAfterFirst = true;
        const file = new File([new Uint8Array(100)], 'survey.mp4', { type: 'video/mp4' });

        const config: ResumableConfig = {
            transport: 'tus',
            thresholdBytes: 10,
            chunkSize: 25,
            parallelParts: 2,
            endpoints: { tus: '/forms/demo/uploads/tus' },
            checksum: 'sha256',
            persistBlobs: false,
        };

        let controllerRef!: ReturnType<typeof useResumableUpload>;
        const { result: upload, unmount } = mountComposable(() => {
            controllerRef = useResumableUpload('video', file, {
                formKey: 'survey-form',
                config,
                contextToken: 'ctx-res',
                store,
                pollIntervalMs: 1,
                onAnnouncement: (msg) => announcements.push(msg),
                tusClient: {
                    create: vi.fn(async () => ({
                        uploadUrl: '/forms/demo/uploads/tus/u1',
                        sessionId: 'u1',
                        offset: 0,
                        expiresAt: null,
                    })),
                    head: vi.fn(async () => ({
                        offset: serverOffset,
                        length: 100,
                        expiresAt: null,
                    })),
                    patch: vi.fn(async (_url, chunk, offset) => {
                        patchCalls += 1;
                        serverOffset = offset + chunk.size;
                        if (shouldPauseAfterFirst && patchCalls === 1) {
                            shouldPauseAfterFirst = false;
                            controllerRef.pause();
                        }
                        return { offset: serverOffset, expiresAt: null };
                    }),
                    terminate: vi.fn(async () => {}),
                    result: vi.fn(async () => ({
                        state: 'completed' as const,
                        response: makeTempUpload({ size: 100 }),
                    })),
                },
            });
            return controllerRef;
        });

        await upload.start();
        expect(upload.state.value).toBe('paused');
        expect((await store.findByField('survey-form', 'video')).length).toBe(1);

        const finished = await upload.resume();
        expect(finished?.token).toBe('tmp_01JTEST.sig');
        expect(upload.state.value).toBe('ready');
        expect(upload.progress.value.percent).toBe(100);
        expect((await store.findByField('survey-form', 'video')).length).toBe(0);

        expect(announcements.some((a) => a.includes('25%'))).toBe(true);
        expect(announcements.some((a) => a.includes('50%'))).toBe(true);
        expect(announcements.some((a) => a.includes('75%'))).toBe(true);
        expect(announcements.some((a) => a.includes('upload complete'))).toBe(true);

        unmount();
    });

    it('preserves stored blob on metadata-only put updates and clears when blob is null', async () => {
        const store = createUploadIndexedDbStore({ indexedDb: null });
        const file = new File(['hello'], 'clip.mp4', { type: 'video/mp4' });
        const key = store.buildKey('form-a', 'video', 'fp-1');

        await store.put({
            key,
            protocol: 'tus',
            id: 'u-blob',
            uploadUrl: '/tus/u-blob',
            fieldPath: 'video',
            formKey: 'form-a',
            fingerprint: 'fp-1',
            createdAt: '2026-12-23T00:00:00Z',
            filename: file.name,
            size: file.size,
            lastPercent: 0,
            blob: file,
        });

        await store.put({
            key,
            protocol: 'tus',
            id: 'u-blob',
            uploadUrl: '/tus/u-blob',
            fieldPath: 'video',
            formKey: 'form-a',
            fingerprint: 'fp-1',
            createdAt: '2026-12-23T00:00:00Z',
            filename: file.name,
            size: file.size,
            lastPercent: 50,
        });

        expect((await store.get(key))?.blob).toBe(file);
        expect((await store.get(key))?.lastPercent).toBe(50);

        await store.put({
            key,
            protocol: 'tus',
            id: 'u-blob',
            uploadUrl: '/tus/u-blob',
            fieldPath: 'video',
            formKey: 'form-a',
            fingerprint: 'fp-1',
            createdAt: '2026-12-23T00:00:00Z',
            filename: file.name,
            size: file.size,
            lastPercent: 75,
            blob: null,
        });

        expect((await store.get(key))?.blob).toBeNull();
    });
});

describe('media capture plugin', () => {
    const originalMediaDevices = navigator.mediaDevices;
    const originalPermissions = navigator.permissions;
    const originalMediaRecorder = globalThis.MediaRecorder;
    const originalSrcObjectDescriptor = Object.getOwnPropertyDescriptor(
        HTMLMediaElement.prototype,
        'srcObject',
    );
    const originalVisibilityStateDescriptor = Object.getOwnPropertyDescriptor(
        document,
        'visibilityState',
    );
    const srcObjectStore = new WeakMap<HTMLMediaElement, MediaProvider | null>();
    const pendingUnmounts = new Set<() => void>();

    function trackUnmount(fn: () => void): () => void {
        const run = (): void => {
            if (pendingUnmounts.delete(run)) {
                fn();
            }
        };
        pendingUnmounts.add(run);
        return run;
    }

    beforeEach(() => {
        FakeMediaRecorder.instances = [];
        vi.stubGlobal('MediaRecorder', FakeMediaRecorder);
        // happy-dom v21 rejects plain-object fake MediaStreams in HTMLMediaElement.srcObject setter.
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
            get: () => 'visible',
        });
    });

    afterEach(() => {
        for (const cleanup of Array.from(pendingUnmounts)) {
            cleanup();
        }
        vi.useRealTimers();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        if (originalSrcObjectDescriptor) {
            Object.defineProperty(
                HTMLMediaElement.prototype,
                'srcObject',
                originalSrcObjectDescriptor,
            );
        } else {
            delete (HTMLMediaElement.prototype as { srcObject?: unknown }).srcObject;
        }
        if (originalVisibilityStateDescriptor) {
            Object.defineProperty(
                document,
                'visibilityState',
                originalVisibilityStateDescriptor,
            );
        } else {
            delete (document as { visibilityState?: unknown }).visibilityState;
        }
        Object.defineProperty(navigator, 'mediaDevices', {
            configurable: true,
            value: originalMediaDevices,
        });
        Object.defineProperty(navigator, 'permissions', {
            configurable: true,
            value: originalPermissions,
        });
        if (originalMediaRecorder) {
            vi.stubGlobal('MediaRecorder', originalMediaRecorder);
        }
    });

    it('transitions through explainer -> requesting -> ready, retries OverconstrainedError, and stops tracks on unmount/hidden/inactive', async () => {
        const fakeTrack = makeFakeTrack('video');
        const fakeStream = makeFakeStream([fakeTrack.track]);
        const getUserMedia = vi
            .fn()
            .mockRejectedValueOnce(new DOMException('Overconstrained', 'OverconstrainedError'))
            .mockResolvedValue(fakeStream);

        Object.defineProperty(navigator, 'mediaDevices', {
            configurable: true,
            value: {
                getUserMedia,
                enumerateDevices: vi.fn(async () => []),
            },
        });
        Object.defineProperty(navigator, 'permissions', {
            configurable: true,
            value: {
                query: vi.fn(async () => ({ state: 'prompt' })),
            },
        });

        const active = ref(true);
        const states: CaptureState[] = [];

        const mounted = mountComposable(() =>
            useMediaCapture({
                kind: 'camera',
                active,
                onStateChange: (s) => states.push(s),
            }),
        );
        const { result } = mounted;
        const unmount = trackUnmount(mounted.unmount);

        await result.startFlow();
        expect(result.state.value).toBe('explaining');

        await result.requestPermission();
        expect(getUserMedia).toHaveBeenCalledTimes(2);
        expect(getUserMedia.mock.calls[1]?.[0]).toEqual({ video: true, audio: false });
        expect(result.state.value).toBe('ready');

        // Step change / hidden condition stops all tracks.
        active.value = false;
        await nextTick();
        expect(fakeTrack.stop).toHaveBeenCalledTimes(1);

        // Re-acquire and verify visibilitychange hidden stops tracks.
        await result.requestPermission();
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            get: () => 'hidden',
        });
        document.dispatchEvent(new Event('visibilitychange'));
        expect(fakeTrack.stop).toHaveBeenCalledTimes(2);

        // Re-acquire and verify unmount stops tracks.
        await result.requestPermission();
        unmount();
        expect(fakeTrack.stop).toHaveBeenCalledTimes(3);

        expect(states).toContain('explaining');
        expect(states).toContain('requesting');
        expect(states).toContain('ready');
    });

    it('falls back to file capture input on NotAllowedError and renders muted live video preview', async () => {
        const getUserMedia = vi.fn().mockRejectedValue(new DOMException('Denied', 'NotAllowedError'));
        Object.defineProperty(navigator, 'mediaDevices', {
            configurable: true,
            value: {
                getUserMedia,
                enumerateDevices: vi.fn(async () => []),
            },
        });
        Object.defineProperty(navigator, 'permissions', {
            configurable: true,
            value: {
                query: vi.fn(async () => ({ state: 'prompt' })),
            },
        });

        const wrapper = mount(FormCameraCapture, {
            props: {
                fieldPath: 'damage_photo',
                label: 'Damage photo',
                capture: { facingMode: 'environment', allowFileFallback: true },
            },
        });
        const unmountCamera = trackUnmount(() => wrapper.unmount());
        await flushPromises();

        await wrapper.find('button').trigger('click');
        await flushPromises();

        const continueBtn = wrapper.findAll('button').find((b) => b.text().includes('Continue'));
        expect(continueBtn).toBeDefined();
        await continueBtn!.trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-slot="camera-capture"]').attributes('data-state')).toBe('fallback');
        const fallbackInput = wrapper.find('input[type="file"]');
        expect(fallbackInput.exists()).toBe(true);
        expect(fallbackInput.attributes('capture')).toBe('environment');
        unmountCamera();

        // Verify live video preview is muted when ready.
        const track = makeFakeTrack('video');
        const stream = makeFakeStream([track.track]);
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

        const readyWrapper = mount(FormVideoRecorder, {
            props: {
                fieldPath: 'walkthrough',
                label: 'Walkthrough',
                capture: { audio: true, maxDuration: 60 },
            },
        });
        const unmountVideo = trackUnmount(() => readyWrapper.unmount());
        await flushPromises();
        await readyWrapper.find('button').trigger('click');
        await flushPromises();

        const videoEl = readyWrapper.find('video');
        expect(videoEl.exists()).toBe(true);
        expect((videoEl.element as HTMLVideoElement).muted).toBe(true);
        unmountVideo();
        expect(track.stop).toHaveBeenCalled();
    });

    it('selects supported MIME order, enforces maxDuration + 10s warning, minDuration gate, and 95% maxFileSize cap', () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-22T12:00:00.000Z'));

        expect(
            selectSupportedMimeType(['video/mp4;codecs=avc1', 'video/webm;codecs=vp9,opus', 'video/webm']),
        ).toBe('video/webm;codecs=vp9,opus');

        expect(buildCaptureFilename('voice note', 'audio/webm;codecs=opus', new Date('2026-12-22T12:00:00.000Z'))).toBe(
            'capture-voice-note-20261222T120000Z.webm',
        );

        const warnings: string[] = [];
        const onMaxDuration = vi.fn();
        const stream = makeFakeStream([makeFakeTrack('audio').track]);

        const mountedRecorder = mountComposable(() =>
            useMediaRecorder(stream, {
                mimeTypes: ['audio/webm;codecs=opus'],
                maxDuration: 15,
                minDuration: 3,
                maxFileSize: 1000,
                onWarning: (msg) => warnings.push(msg),
                onMaxDuration,
            }),
        );
        const { result } = mountedRecorder;
        const unmount = trackUnmount(mountedRecorder.unmount);

        expect(result.start()).toBe(true);
        expect(result.belowMinDuration.value).toBe(true);

        vi.advanceTimersByTime(5000);
        expect(result.belowMinDuration.value).toBe(false);
        expect(warnings).toContain(TEN_SECONDS_WARNING_MESSAGE);

        vi.advanceTimersByTime(10000);
        expect(onMaxDuration).toHaveBeenCalledTimes(1);
        expect(result.state.value).toBe('stopped');

        // Start second recording and verify 95% maxFileSize cap stops it.
        expect(result.start()).toBe(true);
        const latestRecorder = FakeMediaRecorder.instances[FakeMediaRecorder.instances.length - 1];
        expect(latestRecorder).toBeDefined();
        latestRecorder!.emitData(950);
        expect(result.state.value).toBe('stopped');

        unmount();
    });

    it('renders FormAudioRecorder inside FormClientOnly with fallback', async () => {
        const wrapper = mount(FormAudioRecorder, {
            props: {
                fieldPath: 'voice_note',
                label: 'Voice note',
                capture: { minDuration: 2, maxDuration: 30, allowFileFallback: true },
            },
        });
        const unmountAudio = trackUnmount(() => wrapper.unmount());
        await flushPromises();
        expect(wrapper.find('[data-slot="audio-recorder"]').attributes('data-state')).toBe('idle');
        expect(wrapper.find('input[type="file"]').attributes('capture')).toBeDefined();
        unmountAudio();
    });
});

describe('image annotator plugin', () => {
    const pendingUnmounts = new Set<() => void>();

    function trackUnmount(fn: () => void): () => void {
        const run = (): void => {
            if (pendingUnmounts.delete(run)) {
                fn();
            }
        };
        pendingUnmounts.add(run);
        return run;
    }

    afterEach(() => {
        for (const cleanup of Array.from(pendingUnmounts)) {
            cleanup();
        }
        vi.restoreAllMocks();
        document.body.innerHTML = '';
    });

    it('disables annotator trigger until upload status is clean', async () => {
        const wrapper = mount(FormImageAnnotator, {
            props: {
                fieldPath: 'damage_photos',
                token: 'tmp_1.sig',
                filename: 'car.jpg',
                imageSrc: '/preview/car.jpg',
                imageMeta: makeImageMeta(),
                uploadStatus: 'scanning',
                open: false,
            },
        });
        const unmountAnnotator = trackUnmount(() => wrapper.unmount());

        const trigger = wrapper.find('[data-slot="annotator-trigger"]');
        expect(trigger.attributes('disabled')).toBeDefined();
        expect(trigger.text()).toBe('Available after security check');

        await wrapper.setProps({ uploadStatus: 'clean' });
        expect(trigger.attributes('disabled')).toBeUndefined();
        expect(trigger.text()).toBe('Annotate');
        unmountAnnotator();
    });

    it('caps undo/redo history at 100 snapshots and supports nudge/resize', () => {
        const meta = makeImageMeta();
        const mountedAnnotator = mountComposable(() =>
            useImageAnnotator('/preview/car.jpg', null, {
                imageMeta: meta,
                tools: ['arrow', 'rectangle', 'text', 'blur', 'redact'],
                maxShapes: 200,
            }),
        );
        const { result } = mountedAnnotator;
        const unmount = trackUnmount(mountedAnnotator.unmount);

        for (let i = 0; i < 120; i += 1) {
            result.addShape({
                id: `s${i}`,
                type: 'rectangle',
                rect: [100, 100, 200, 100],
                stroke: '#e11d48',
                strokeWidth: 4,
            });
        }
        expect(result.historyLength.value).toBe(MAX_HISTORY_SIZE);
        expect(result.canUndo.value).toBe(true);

        const countBeforeUndo = result.layer.value.shapes.length;
        expect(result.undo()).toBe(true);
        expect(result.layer.value.shapes.length).toBe(countBeforeUndo - 1);
        expect(result.canRedo.value).toBe(true);
        expect(result.redo()).toBe(true);
        expect(result.layer.value.shapes.length).toBe(countBeforeUndo);

        const lastId = result.layer.value.shapes[result.layer.value.shapes.length - 1]?.id ?? null;
        result.selectShape(lastId);
        expect(result.nudgeSelected('right')).toBe(true);
        const moved = result.layer.value.shapes.find((s) => s.id === lastId);
        expect(moved?.type).toBe('rectangle');
        if (moved?.type === 'rectangle') {
            expect(moved.rect[0]).toBe(110); // 1% of 1000px
        }
        expect(result.resizeSelected('grow')).toBe(true);
        const grown = result.layer.value.shapes.find((s) => s.id === lastId);
        if (grown?.type === 'rectangle') {
            expect(grown.rect[2]).toBeGreaterThan(200);
        }
        unmount();
    });

    it('supports 2-click arrow creation without drag, nudge buttons, safe text rendering, and zero document keydown listeners', async () => {
        const docAddListener = vi.spyOn(document, 'addEventListener');
        const initialLayer: AnnotationLayer = {
            version: 1,
            image: makeImageMeta(),
            shapes: [],
        };

        const wrapper = mount(FormImageAnnotator, {
            attachTo: document.body,
            props: {
                fieldPath: 'damage_photos',
                token: 'tmp_1.sig',
                filename: 'car.jpg',
                imageSrc: '/preview/car.jpg',
                imageMeta: makeImageMeta(),
                uploadStatus: 'clean',
                initialLayer,
                annotation: {
                    tools: ['arrow', 'rectangle', 'text', 'blur', 'redact'],
                    colors: ['#e11d48', '#2563eb', '#000000', '#ffffff'],
                    required: false,
                    redactOriginal: true,
                    maxShapes: 50,
                },
                open: true,
            },
        });
        const unmountAnnotator = trackUnmount(() => wrapper.unmount());
        await flushPromises();

        // Confirm zero document keydown listeners registered by the annotator.
        const keydownCalls = docAddListener.mock.calls.filter(([type]) => type === 'keydown');
        expect(keydownCalls).toHaveLength(0);

        const svg = document.body.querySelector('svg[role="img"]');
        expect(svg).not.toBeNull();
        vi.spyOn(svg!, 'getBoundingClientRect').mockReturnValue({
            left: 0,
            top: 0,
            width: 1000,
            height: 800,
            right: 1000,
            bottom: 800,
            x: 0,
            y: 0,
            toJSON: () => ({}),
        });

        // Two-click arrow creation (no dragging!).
        svg!.dispatchEvent(new PointerEvent('pointerdown', { pointerId: 1, clientX: 100, clientY: 120 }));
        svg!.dispatchEvent(new PointerEvent('pointerup', { pointerId: 1, clientX: 100, clientY: 120 }));
        await nextTick();
        svg!.dispatchEvent(new PointerEvent('pointerdown', { pointerId: 1, clientX: 400, clientY: 320 }));
        svg!.dispatchEvent(new PointerEvent('pointerup', { pointerId: 1, clientX: 400, clientY: 320 }));
        await nextTick();

        const arrowGroup = document.body.querySelector('[data-form-annotation-shape]');
        expect(arrowGroup).not.toBeNull();

        // Accessible nudge button moves selected arrow.
        const nudgeRightBtn = document.body.querySelector('button[aria-label="Nudge right"]') as HTMLButtonElement | null;
        expect(nudgeRightBtn).not.toBeNull();
        nudgeRightBtn!.click();
        await nextTick();

        // Verify text shapes render safely via SVG <text> interpolation without injecting HTML elements.
        const textToolBtn = Array.from(document.body.querySelectorAll('button')).find(
            (btn) => btn.textContent?.trim() === 'Text',
        );
        expect(textToolBtn).toBeDefined();
        textToolBtn!.click();
        await nextTick();
        svg!.dispatchEvent(new PointerEvent('pointerdown', { pointerId: 2, clientX: 200, clientY: 200 }));
        svg!.dispatchEvent(new PointerEvent('pointerup', { pointerId: 2, clientX: 200, clientY: 200 }));
        await nextTick();
        const textInput = document.body.querySelector('input[dir="auto"]') as HTMLInputElement | null;
        expect(textInput).not.toBeNull();
        textInput!.value = '<img src=x onerror=alert(1)>';
        textInput!.dispatchEvent(new Event('input'));
        await nextTick();
        const addTextBtn = Array.from(document.body.querySelectorAll('button')).find(
            (btn) => btn.textContent?.trim() === 'Add text',
        );
        addTextBtn!.click();
        await nextTick();
        expect(svg!.querySelector('img')).toBeNull();
        expect(svg!.querySelector('text')?.textContent).toBe('<img src=x onerror=alert(1)>');

        const saveBtn = Array.from(document.body.querySelectorAll('button')).find(
            (btn) => btn.textContent?.trim() === 'Save',
        );
        expect(saveBtn).toBeDefined();
        saveBtn!.click();
        await nextTick();

        const savedEvents = wrapper.emitted('save');
        expect(savedEvents).toBeDefined();
        const savedPayload = savedEvents?.[0]?.[0];
        expect(savedPayload).toBeDefined();
        expect(savedPayload?.token).toBe('tmp_1.sig');
        expect(savedPayload?.annotation?.shapes).toHaveLength(2);
        const savedArrow = savedPayload?.annotation?.shapes[0];
        expect(savedArrow?.type).toBe('arrow');
        if (savedArrow?.type === 'arrow') {
            expect(savedArrow.points).toEqual([110, 120, 410, 320]);
        }

        unmountAnnotator();
    });
});

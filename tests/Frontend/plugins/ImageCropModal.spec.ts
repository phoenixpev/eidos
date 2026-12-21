import { mount, type VueWrapper } from '@vue/test-utils';
import { nextTick } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    ImageCropModal,
    MAX_EXPORT_DIMENSION,
    MAX_EXPORT_PIXELS,
    buildCroppedFilename,
    clampCropPan,
    clampExportDimensions,
    computeCropRect,
    cropperPluginComponents,
    getRotatedDimensions,
    resolveCropOutputType,
} from '@/plugins/cropper';

interface FakeImageController {
    instances: FakeImage[];
    nextWidth: number;
    nextHeight: number;
    autoLoad: boolean;
    shouldError: boolean;
}

class FakeImage {
    onload: ((event?: Event) => void) | null = null;
    onerror: ((event?: Event) => void) | null = null;
    naturalWidth = 0;
    naturalHeight = 0;
    private currentSrc = '';

    constructor(private readonly controller: FakeImageController) {
        controller.instances.push(this);
    }

    get src(): string {
        return this.currentSrc;
    }

    set src(value: string) {
        this.currentSrc = value;
        if (!this.controller.autoLoad) {
            return;
        }
        queueMicrotask(() => {
            if (this.controller.shouldError) {
                this.triggerError();
            } else {
                this.triggerLoad(this.controller.nextWidth, this.controller.nextHeight);
            }
        });
    }

    triggerLoad(width: number, height: number): void {
        this.naturalWidth = width;
        this.naturalHeight = height;
        this.onload?.(new Event('load'));
    }

    triggerError(): void {
        this.onerror?.(new Event('error'));
    }
}

function createMockCanvasContext() {
    return {
        clearRect: vi.fn(),
        fillRect: vi.fn(),
        save: vi.fn(),
        restore: vi.fn(),
        translate: vi.fn(),
        scale: vi.fn(),
        rotate: vi.fn(),
        drawImage: vi.fn(),
        beginPath: vi.fn(),
        moveTo: vi.fn(),
        lineTo: vi.fn(),
        stroke: vi.fn(),
        fillStyle: '',
        strokeStyle: '',
        lineWidth: 1,
    };
}

async function flush(): Promise<void> {
    await Promise.resolve();
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
    await nextTick();
}

function findButtonByText(label: string): HTMLButtonElement | undefined {
    return Array.from(document.body.querySelectorAll('button')).find((btn) =>
        btn.textContent?.trim().includes(label),
    );
}

describe('cropper geometry helpers', () => {
    it('computes inscribed aspect-locked crop rect for landscape and portrait sources', () => {
        const landscapeTo16x9 = computeCropRect({
            naturalWidth: 1600,
            naturalHeight: 1200,
            aspectRatio: 16 / 9,
        });
        expect(landscapeTo16x9.width).toBeCloseTo(1600, 5);
        expect(landscapeTo16x9.height).toBeCloseTo(900, 5);
        expect(landscapeTo16x9.x).toBeCloseTo(0, 5);
        expect(landscapeTo16x9.y).toBeCloseTo(150, 5);
        expect(landscapeTo16x9.outputWidth).toBe(1600);
        expect(landscapeTo16x9.outputHeight).toBe(900);
        expect(landscapeTo16x9.maxPanX).toBe(0);
        expect(landscapeTo16x9.maxPanY).toBeCloseTo(150, 5);

        const landscapeToSquare = computeCropRect({
            naturalWidth: 1600,
            naturalHeight: 1200,
            aspectRatio: 1,
        });
        expect(landscapeToSquare.width).toBeCloseTo(1200, 5);
        expect(landscapeToSquare.height).toBeCloseTo(1200, 5);
        expect(landscapeToSquare.x).toBeCloseTo(200, 5);
        expect(landscapeToSquare.y).toBeCloseTo(0, 5);
        expect(landscapeToSquare.outputWidth).toBe(1200);
        expect(landscapeToSquare.outputHeight).toBe(1200);
        expect(landscapeToSquare.maxPanX).toBeCloseTo(200, 5);
        expect(landscapeToSquare.maxPanY).toBe(0);
    });

    it('swaps dimensions on 90/270 rotation and clamps zoom and pan bounds', () => {
        expect(getRotatedDimensions(1600, 1200, 90)).toEqual({ width: 1200, height: 1600 });
        expect(getRotatedDimensions(1600, 1200, 270)).toEqual({ width: 1200, height: 1600 });
        expect(getRotatedDimensions(1600, 1200, 180)).toEqual({ width: 1600, height: 1200 });
        expect(getRotatedDimensions(1600, 1200, -90)).toEqual({ width: 1200, height: 1600 });

        const rotatedZoomed = computeCropRect({
            naturalWidth: 1600,
            naturalHeight: 1200,
            aspectRatio: 16 / 9,
            rotation: 90,
            zoom: 5,
            panX: 9999,
            panY: -9999,
        });
        expect(rotatedZoomed.rotation).toBe(90);
        expect(rotatedZoomed.rotatedWidth).toBe(1200);
        expect(rotatedZoomed.rotatedHeight).toBe(1600);
        expect(rotatedZoomed.zoom).toBe(3);
        expect(rotatedZoomed.width).toBeCloseTo(400, 5);
        expect(rotatedZoomed.height).toBeCloseTo(225, 5);
        expect(rotatedZoomed.panX).toBeCloseTo(rotatedZoomed.maxPanX, 5);
        expect(rotatedZoomed.panY).toBeCloseTo(-rotatedZoomed.maxPanY, 5);
        expect(rotatedZoomed.x + rotatedZoomed.width).toBeCloseTo(1200, 5);
        expect(rotatedZoomed.y).toBeCloseTo(0, 5);
    });

    it('handles unconstrained aspect ratio, tiny image tolerance scaling, and zero dimensions', () => {
        const free = computeCropRect({
            naturalWidth: 1000,
            naturalHeight: 500,
            aspectRatio: null,
            zoom: 2,
        });
        expect(free.width).toBeCloseTo(500, 5);
        expect(free.height).toBeCloseTo(250, 5);
        expect(free.outputWidth).toBe(500);
        expect(free.outputHeight).toBe(250);

        const tiny = computeCropRect({
            naturalWidth: 10,
            naturalHeight: 10,
            aspectRatio: 16 / 9,
            aspectRatioTolerance: 0.02,
        });
        expect(Math.abs(tiny.outputWidth / tiny.outputHeight - 16 / 9) / (16 / 9)).toBeLessThanOrEqual(
            0.02,
        );

        const empty = computeCropRect({
            naturalWidth: 0,
            naturalHeight: 0,
            aspectRatio: 1,
        });
        expect(empty.outputWidth).toBe(0);
        expect(empty.outputHeight).toBe(0);
        expect(clampCropPan(Number.NaN, 100)).toBe(0);
        expect(clampCropPan(-0, 100)).toBe(0);
    });

    it('resolves output mime types and preserves original filename stem', () => {
        const jpegFile = new File(['abc'], 'portrait.photo.jpeg', { type: 'image/jpeg' });
        expect(resolveCropOutputType(undefined, jpegFile)).toBe('image/jpeg');
        expect(resolveCropOutputType('image/webp', jpegFile)).toBe('image/webp');
        expect(resolveCropOutputType('image/jpg', jpegFile)).toBe('image/jpeg');
        expect(resolveCropOutputType('image/gif', new File(['x'], 'anim.gif', { type: 'image/gif' }))).toBe(
            'image/png',
        );

        expect(buildCroppedFilename('portrait.photo.jpeg', 'image/webp')).toBe('portrait.photo.webp');
        expect(buildCroppedFilename('avatar', 'image/png')).toBe('avatar.png');
        expect(buildCroppedFilename('.hidden', 'image/jpeg')).toBe('.hidden.jpg');
        expect(buildCroppedFilename('   ', 'image/png')).toBe('cropped-image.png');
    });

    it('caps export dimensions at MAX_EXPORT_DIMENSION and MAX_EXPORT_PIXELS while preserving aspect ratio and exports cropperPluginComponents', () => {
        expect(cropperPluginComponents).toEqual({ 'image-crop-modal': ImageCropModal });

        const oversized = clampExportDimensions(8000, 6000);
        expect(oversized).toEqual({ outputWidth: 4096, outputHeight: 3072 });
        expect(oversized.outputWidth * oversized.outputHeight).toBeLessThanOrEqual(MAX_EXPORT_PIXELS);

        const squareOversized = clampExportDimensions(5000, 5000);
        expect(squareOversized).toEqual({ outputWidth: 4000, outputHeight: 4000 });
        expect(squareOversized.outputWidth).toBeLessThanOrEqual(MAX_EXPORT_DIMENSION);
        expect(squareOversized.outputWidth * squareOversized.outputHeight).toBe(MAX_EXPORT_PIXELS);

        const rect = computeCropRect({
            naturalWidth: 6000,
            naturalHeight: 6000,
            aspectRatio: 1,
        });
        expect(rect.outputWidth).toBe(4000);
        expect(rect.outputHeight).toBe(4000);
    });
});

describe('ImageCropModal', () => {
    const wrappers: VueWrapper[] = [];
    let imageController: FakeImageController;
    let objectUrlCounter = 0;
    let createObjectUrlSpy: ReturnType<typeof vi.fn>;
    let revokeObjectUrlSpy: ReturnType<typeof vi.fn>;
    let mockCtx: ReturnType<typeof createMockCanvasContext>;
    let getContextSpy: { mockRestore: () => void };
    let toBlobSpy: ReturnType<typeof vi.fn>;
    let exportCapture: {
        canvas: { width: number; height: number; mime?: string } | null;
        element: HTMLCanvasElement | null;
    };

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    beforeEach(() => {
        objectUrlCounter = 0;
        imageController = {
            instances: [],
            nextWidth: 1600,
            nextHeight: 1200,
            autoLoad: true,
            shouldError: false,
        };

        class MockImage extends FakeImage {
            constructor() {
                super(imageController);
            }
        }
        vi.stubGlobal('Image', MockImage);

        createObjectUrlSpy = vi.fn(() => `blob:crop-test-${++objectUrlCounter}`);
        revokeObjectUrlSpy = vi.fn();
        Object.defineProperty(URL, 'createObjectURL', {
            writable: true,
            configurable: true,
            value: createObjectUrlSpy,
        });
        Object.defineProperty(URL, 'revokeObjectURL', {
            writable: true,
            configurable: true,
            value: revokeObjectUrlSpy,
        });

        mockCtx = createMockCanvasContext();
        exportCapture = { canvas: null, element: null };
        getContextSpy = vi
            .spyOn(HTMLCanvasElement.prototype, 'getContext')
            .mockImplementation((() => mockCtx) as unknown as HTMLCanvasElement['getContext']);
        const toBlobImpl = vi.fn(function (
            this: HTMLCanvasElement,
            callback: BlobCallback,
            type?: string,
        ) {
            exportCapture.element = this;
            exportCapture.canvas = {
                width: this.width,
                height: this.height,
                mime: type,
            };
            callback(new Blob(['cropped-bytes'], { type: type ?? 'image/png' }));
        });
        toBlobSpy = toBlobImpl;
        vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation(
            toBlobImpl as unknown as HTMLCanvasElement['toBlob'],
        );
    });

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
        getContextSpy.mockRestore();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    it('renders accessible DialogTitle, DialogDescription, and fb-touch-target on all interactive controls', async () => {
        const file = new File(['raw'], 'hero-banner.png', { type: 'image/png' });
        track(
            mount(ImageCropModal, {
                attachTo: document.body,
                props: {
                    open: true,
                    file,
                    aspectRatio: 16 / 9,
                    aspectRatioLabel: '16:9',
                },
            }),
        );
        await flush();

        const dialog = document.body.querySelector('[role="dialog"]');
        expect(dialog).not.toBeNull();
        const labelledBy = dialog?.getAttribute('aria-labelledby');
        const describedBy = dialog?.getAttribute('aria-describedby');
        expect(labelledBy).toBeTruthy();
        expect(describedBy).toBeTruthy();

        const titleEl = labelledBy ? document.getElementById(labelledBy) : null;
        const descEl = describedBy ? document.getElementById(describedBy) : null;
        expect(titleEl?.textContent?.trim()).toBe('Crop image');
        expect(descEl?.textContent).toContain('16:9');
        expect(document.body.textContent).toContain('Output: 1600 × 900 px');

        const interactiveControls = Array.from(
            dialog?.querySelectorAll('button, input[type="range"]') ?? [],
        );
        expect(interactiveControls.length).toBeGreaterThanOrEqual(7);
        for (const control of interactiveControls) {
            expect(control.classList.contains('fb-touch-target')).toBe(true);
        }
    });

    it('supports keyboard arrow panning with Shift step multiplier and Home re-center', async () => {
        const file = new File(['raw'], 'banner.png', { type: 'image/png' });
        track(
            mount(ImageCropModal, {
                attachTo: document.body,
                props: {
                    open: true,
                    file,
                    aspectRatio: 16 / 9,
                },
            }),
        );
        await flush();

        const viewport = document.body.querySelector('[data-slot="image-crop-viewport"]') as HTMLElement;
        expect(viewport).not.toBeNull();

        const initialTranslateCalls = mockCtx.translate.mock.calls.filter(
            (call) => call[0] === 0 && call[1] === 0,
        ).length;
        expect(initialTranslateCalls).toBeGreaterThan(0);

        mockCtx.translate.mockClear();
        viewport.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
        await flush();

        // Rotated height = 1200, normal step = 2.5% = 30px -> crop panY becomes +30 -> canvas translates -30
        expect(mockCtx.translate).toHaveBeenCalledWith(0, -30);

        mockCtx.translate.mockClear();
        viewport.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'ArrowDown', shiftKey: true, bubbles: true }),
        );
        await flush();

        // Shift step = 10% = 120px -> 30 + 120 = 150 (clamped at maxPanY = 150)
        expect(mockCtx.translate).toHaveBeenCalledWith(0, -150);

        mockCtx.translate.mockClear();
        viewport.dispatchEvent(new KeyboardEvent('keydown', { key: 'Home', bubbles: true }));
        await flush();

        expect(mockCtx.translate).toHaveBeenCalledWith(0, 0);
    });

    it('updates zoom via range slider, rotates 90 degrees, and resets state', async () => {
        const file = new File(['raw'], 'avatar.png', { type: 'image/png' });
        track(
            mount(ImageCropModal, {
                attachTo: document.body,
                props: {
                    open: true,
                    file,
                    aspectRatio: 16 / 9,
                },
            }),
        );
        await flush();

        const zoomSlider = document.body.querySelector('input[type="range"]') as HTMLInputElement;
        expect(zoomSlider.min).toBe('1');
        expect(zoomSlider.max).toBe('3');
        zoomSlider.value = '2';
        zoomSlider.dispatchEvent(new Event('input', { bubbles: true }));
        await flush();

        expect(document.body.textContent).toContain('200%');
        expect(document.body.textContent).toContain('Output: 800 × 450 px');

        const rotateRight = document.body.querySelector(
            'button[aria-label="Rotate right 90 degrees"]',
        ) as HTMLButtonElement;
        rotateRight.click();
        await flush();

        // Rotated 90° -> 1200×1600, 16:9 at 2x zoom -> 600 × 338 px
        expect(document.body.textContent).toContain('90°');
        expect(document.body.textContent).toContain('Output: 600 × 338 px');
        expect(mockCtx.rotate).toHaveBeenLastCalledWith(Math.PI / 2);

        const rotateLeft = document.body.querySelector(
            'button[aria-label="Rotate left 90 degrees"]',
        ) as HTMLButtonElement;
        rotateLeft.click();
        await flush();
        expect(document.body.textContent).toContain('0°');

        const resetBtn = findButtonByText('Reset');
        resetBtn?.click();
        await flush();
        expect(document.body.textContent).toContain('100%');
        expect(document.body.textContent).toContain('Output: 1600 × 900 px');
    });

    it('emits cropped File preserving original stem and output extension on Apply', async () => {
        const file = new File(['raw'], 'team.cover.jpeg', { type: 'image/jpeg' });
        const wrapper = track(
            mount(ImageCropModal, {
                attachTo: document.body,
                props: {
                    open: true,
                    file,
                    aspectRatio: 16 / 9,
                    outputType: 'image/webp',
                },
            }),
        );
        await flush();

        const applyBtn = findButtonByText('Apply crop');
        expect(applyBtn).toBeDefined();
        applyBtn?.click();
        await flush();

        expect(toBlobSpy).toHaveBeenCalledTimes(1);
        expect(exportCapture.canvas).toEqual({
            width: 1600,
            height: 900,
            mime: 'image/webp',
        });
        const emittedCrop = wrapper.emitted('crop');
        expect(emittedCrop).toHaveLength(1);
        const croppedFile = emittedCrop?.[0]?.[0] as File;
        expect(croppedFile).toBeInstanceOf(File);
        expect(croppedFile.name).toBe('team.cover.webp');
        expect(croppedFile.type).toBe('image/webp');
        expect(wrapper.emitted('update:open')?.[0]).toEqual([false]);
        expect(wrapper.emitted('cancel')).toBeUndefined();
        expect(revokeObjectUrlSpy).toHaveBeenCalledWith('blob:crop-test-1');
    });

    it('shows inline role=alert error when toBlob returns null and keeps modal open', async () => {
        toBlobSpy.mockImplementationOnce(function (
            this: HTMLCanvasElement,
            callback: BlobCallback,
        ) {
            callback(null);
        });

        const file = new File(['raw'], 'photo.png', { type: 'image/png' });
        const wrapper = track(
            mount(ImageCropModal, {
                attachTo: document.body,
                props: {
                    open: true,
                    file,
                    aspectRatio: 1,
                },
            }),
        );
        await flush();

        const applyBtn = findButtonByText('Apply crop');
        applyBtn?.click();
        await flush();

        const alert = document.body.querySelector('[role="alert"]');
        expect(alert?.textContent).toContain('Failed to export');
        expect(wrapper.emitted('crop')).toBeUndefined();
        expect(wrapper.emitted('update:open')).toBeUndefined();
    });

    it('pans smoothly in natural direction on pointer drag and clamps to bounds', async () => {
        const file = new File(['raw'], 'drag-pan.png', { type: 'image/png' });
        track(
            mount(ImageCropModal, {
                attachTo: document.body,
                props: {
                    open: true,
                    file,
                    aspectRatio: 16 / 9,
                },
            }),
        );
        await flush();

        const viewport = document.body.querySelector('[data-slot="image-crop-viewport"]') as HTMLElement;
        vi.spyOn(viewport, 'getBoundingClientRect').mockReturnValue({
            x: 0,
            y: 0,
            width: 400,
            height: 225,
            top: 0,
            left: 0,
            right: 400,
            bottom: 225,
            toJSON: () => ({}),
        });

        mockCtx.translate.mockClear();
        viewport.dispatchEvent(
            new PointerEvent('pointerdown', {
                pointerId: 1,
                pointerType: 'mouse',
                button: 0,
                clientX: 200,
                clientY: 100,
                bubbles: true,
            }),
        );
        viewport.dispatchEvent(
            new PointerEvent('pointermove', {
                pointerId: 1,
                pointerType: 'mouse',
                clientX: 200,
                clientY: 120,
                bubbles: true,
            }),
        );
        viewport.dispatchEvent(
            new PointerEvent('pointerup', {
                pointerId: 1,
                pointerType: 'mouse',
                clientX: 200,
                clientY: 120,
                bubbles: true,
            }),
        );
        await flush();

        // Dragging down 20px at scaleY = 900/225 = 4 moves crop center up 80px (panY = -80) -> canvas translates +80
        expect(mockCtx.translate).toHaveBeenCalledWith(0, 80);
    });

    it('emits cancel, closes dialog, and revokes object URLs on cancel, file switch, and unmount', async () => {
        const firstFile = new File(['1'], 'first.png', { type: 'image/png' });
        const secondFile = new File(['2'], 'second.png', { type: 'image/png' });

        const wrapper = track(
            mount(ImageCropModal, {
                attachTo: document.body,
                props: {
                    open: true,
                    file: firstFile,
                    aspectRatio: 1,
                },
            }),
        );
        await flush();
        expect(createObjectUrlSpy).toHaveBeenCalledWith(firstFile);

        await wrapper.setProps({ file: secondFile });
        await flush();
        expect(revokeObjectUrlSpy).toHaveBeenCalledWith('blob:crop-test-1');
        expect(createObjectUrlSpy).toHaveBeenCalledWith(secondFile);

        const cancelBtn = findButtonByText('Cancel');
        cancelBtn?.click();
        await flush();

        expect(revokeObjectUrlSpy).toHaveBeenCalledWith('blob:crop-test-2');
        expect(wrapper.emitted('update:open')?.[0]).toEqual([false]);
        expect(wrapper.emitted('cancel')).toHaveLength(1);
    });

    it('revokes object URL on unmount without leaking', async () => {
        const file = new File(['1'], 'leak-check.png', { type: 'image/png' });
        const wrapper = mount(ImageCropModal, {
            attachTo: document.body,
            props: {
                open: true,
                file,
                aspectRatio: 1,
            },
        });
        await flush();
        expect(createObjectUrlSpy).toHaveBeenCalledTimes(1);
        expect(revokeObjectUrlSpy).not.toHaveBeenCalled();

        wrapper.unmount();
        expect(revokeObjectUrlSpy).toHaveBeenCalledWith('blob:crop-test-1');
    });

    it('displays inline error alert and disables apply when image fails to load', async () => {
        imageController.shouldError = true;
        const file = new File(['bad'], 'corrupt.png', { type: 'image/png' });
        track(
            mount(ImageCropModal, {
                attachTo: document.body,
                props: {
                    open: true,
                    file,
                    aspectRatio: 4 / 3,
                },
            }),
        );
        await flush();

        const alert = document.body.querySelector('[role="alert"]');
        expect(alert?.textContent).toContain('Failed to load the selected image');
        const applyBtn = findButtonByText('Apply crop');
        expect(applyBtn?.disabled).toBe(true);
    });

    it('caps oversized export canvas dimensions and clears canvas backing store after toBlob', async () => {
        imageController.nextWidth = 8000;
        imageController.nextHeight = 6000;

        const file = new File(['huge'], 'huge-photo.png', { type: 'image/png' });
        track(
            mount(ImageCropModal, {
                attachTo: document.body,
                props: {
                    open: true,
                    file,
                    aspectRatio: 4 / 3,
                },
            }),
        );
        await flush();

        expect(document.body.textContent).toContain('Output: 4096 × 3072 px');

        findButtonByText('Apply crop')?.click();
        await flush();

        expect(exportCapture.canvas).toEqual({
            width: 4096,
            height: 3072,
            mime: 'image/png',
        });
        expect(exportCapture.canvas?.width).toBeLessThanOrEqual(MAX_EXPORT_DIMENSION);
        expect((exportCapture.canvas?.width ?? 0) * (exportCapture.canvas?.height ?? 0)).toBeLessThanOrEqual(
            MAX_EXPORT_PIXELS,
        );
        expect(exportCapture.element?.width).toBe(0);
        expect(exportCapture.element?.height).toBe(0);
    });

    it('restores focus to crop viewport after clicking Reset', async () => {
        const file = new File(['raw'], 'focus-reset.png', { type: 'image/png' });
        track(
            mount(ImageCropModal, {
                attachTo: document.body,
                props: {
                    open: true,
                    file,
                    aspectRatio: 16 / 9,
                },
            }),
        );
        await flush();

        const rotateRight = document.body.querySelector(
            'button[aria-label="Rotate right 90 degrees"]',
        ) as HTMLButtonElement;
        rotateRight.click();
        await flush();

        const resetBtn = findButtonByText('Reset')!;
        expect(resetBtn.disabled).toBe(false);
        resetBtn.focus();
        resetBtn.click();
        await flush();

        const viewport = document.body.querySelector('[data-slot="image-crop-viewport"]') as HTMLElement;
        expect(document.activeElement).toBe(viewport);
    });

    it('caches drag bounding rect on pointerdown, coalesces pointermove redraws via rAF, and cancels rAF on unmount', async () => {
        const rafQueue = new Map<number, FrameRequestCallback>();
        let nextRafId = 1;
        const rafSpy = vi
            .spyOn(globalThis, 'requestAnimationFrame')
            .mockImplementation((cb: FrameRequestCallback) => {
                const id = nextRafId++;
                rafQueue.set(id, cb);
                return id;
            });
        const cancelRafSpy = vi
            .spyOn(globalThis, 'cancelAnimationFrame')
            .mockImplementation((id: number) => {
                rafQueue.delete(id);
            });

        const file = new File(['raw'], 'raf-drag.png', { type: 'image/png' });
        const wrapper = mount(ImageCropModal, {
            attachTo: document.body,
            props: {
                open: true,
                file,
                aspectRatio: 16 / 9,
            },
        });
        await flush();

        const viewport = document.body.querySelector('[data-slot="image-crop-viewport"]') as HTMLElement;
        const rectSpy = vi.spyOn(viewport, 'getBoundingClientRect').mockReturnValue({
            x: 0,
            y: 0,
            width: 400,
            height: 225,
            top: 0,
            left: 0,
            right: 400,
            bottom: 225,
            toJSON: () => ({}),
        });

        mockCtx.translate.mockClear();
        rafSpy.mockClear();
        cancelRafSpy.mockClear();

        viewport.dispatchEvent(
            new PointerEvent('pointerdown', {
                pointerId: 7,
                pointerType: 'mouse',
                button: 0,
                clientX: 200,
                clientY: 100,
                bubbles: true,
            }),
        );
        viewport.dispatchEvent(
            new PointerEvent('pointermove', { pointerId: 7, pointerType: 'mouse', clientX: 200, clientY: 110, bubbles: true }),
        );
        viewport.dispatchEvent(
            new PointerEvent('pointermove', { pointerId: 7, pointerType: 'mouse', clientX: 200, clientY: 115, bubbles: true }),
        );
        viewport.dispatchEvent(
            new PointerEvent('pointermove', { pointerId: 7, pointerType: 'mouse', clientX: 200, clientY: 120, bubbles: true }),
        );

        expect(rectSpy).toHaveBeenCalledTimes(1);
        expect(rafSpy).toHaveBeenCalledTimes(1);
        expect(mockCtx.translate).not.toHaveBeenCalled();

        const pendingCallbacks = Array.from(rafQueue.values());
        rafQueue.clear();
        for (const cb of pendingCallbacks) {
            cb(16);
        }
        expect(mockCtx.translate).toHaveBeenCalledWith(0, 80);

        viewport.dispatchEvent(
            new PointerEvent('pointermove', { pointerId: 7, pointerType: 'mouse', clientX: 200, clientY: 125, bubbles: true }),
        );
        expect(rafQueue.size).toBe(1);
        wrapper.unmount();
        expect(cancelRafSpy).toHaveBeenCalledTimes(1);
        expect(rafQueue.size).toBe(0);
    });
});

<script lang="ts">
export interface ImageCropModalProps {
    open: boolean;
    file: File | null;
    aspectRatio: number | null;
    aspectRatioLabel?: string | null;
    aspectRatioTolerance?: number;
    outputType?: string;
}

export interface CropGeometryInput {
    naturalWidth: number;
    naturalHeight: number;
    aspectRatio: number | null;
    zoom?: number;
    panX?: number;
    panY?: number;
    rotation?: number;
    aspectRatioTolerance?: number;
}

export interface CropRect {
    /** Source X offset in rotated image pixel space. */
    x: number;
    /** Source Y offset in rotated image pixel space. */
    y: number;
    /** Source crop width in rotated image pixel space. */
    width: number;
    /** Source crop height in rotated image pixel space. */
    height: number;
    /** Integer output canvas width preserving locked aspect ratio. */
    outputWidth: number;
    /** Integer output canvas height preserving locked aspect ratio. */
    outputHeight: number;
    /** Full rotated image width in pixels. */
    rotatedWidth: number;
    /** Full rotated image height in pixels. */
    rotatedHeight: number;
    /** Normalized clockwise rotation angle in degrees. */
    rotation: 0 | 90 | 180 | 270;
    /** Clamped zoom factor (1.0 .. 3.0). */
    zoom: number;
    /** Clamped X pan offset from image center in rotated pixel space. */
    panX: number;
    /** Clamped Y pan offset from image center in rotated pixel space. */
    panY: number;
    /** Maximum absolute X pan offset in rotated pixel space. */
    maxPanX: number;
    /** Maximum absolute Y pan offset in rotated pixel space. */
    maxPanY: number;
}

export type CropOutputMime = 'image/png' | 'image/jpeg' | 'image/webp';

export const CROP_MIN_ZOOM = 1;
export const CROP_MAX_ZOOM = 3;
export const CROP_ZOOM_STEP = 0.05;
export const DEFAULT_CROP_ASPECT_TOLERANCE = 0.02;
export const MAX_EXPORT_DIMENSION = 4096;
export const MAX_EXPORT_PIXELS = 16_000_000;

const SUPPORTED_OUTPUT_MIMES = new Set<string>(['image/png', 'image/jpeg', 'image/webp']);

const MIME_EXTENSIONS: Record<CropOutputMime, string> = {
    'image/png': 'png',
    'image/jpeg': 'jpg',
    'image/webp': 'webp',
};

function normalizeZero(value: number): number {
    return value === 0 ? 0 : value;
}

function normalizeRotation(rotation: number): 0 | 90 | 180 | 270 {
    if (!Number.isFinite(rotation)) {
        return 0;
    }
    const snapped = (((Math.round(rotation / 90) * 90) % 360) + 360) % 360;
    if (snapped === 90 || snapped === 180 || snapped === 270) {
        return snapped;
    }
    return 0;
}

export function getRotatedDimensions(
    naturalWidth: number,
    naturalHeight: number,
    rotation: number,
): { width: number; height: number } {
    const safeW = Number.isFinite(naturalWidth) && naturalWidth > 0 ? naturalWidth : 0;
    const safeH = Number.isFinite(naturalHeight) && naturalHeight > 0 ? naturalHeight : 0;
    const angle = normalizeRotation(rotation);
    if (angle === 90 || angle === 270) {
        return { width: safeH, height: safeW };
    }
    return { width: safeW, height: safeH };
}

export function clampCropPan(pan: number, maxPan: number): number {
    if (!Number.isFinite(pan) || !Number.isFinite(maxPan) || maxPan <= 0) {
        return 0;
    }
    return normalizeZero(Math.max(-maxPan, Math.min(maxPan, pan)));
}

export function clampExportDimensions(
    width: number,
    height: number,
): { outputWidth: number; outputHeight: number } {
    let outW = Math.max(1, Math.round(width));
    let outH = Math.max(1, Math.round(height));

    const maxSide = Math.max(outW, outH);
    if (maxSide > MAX_EXPORT_DIMENSION) {
        const sideScale = MAX_EXPORT_DIMENSION / maxSide;
        outW = Math.max(1, Math.min(MAX_EXPORT_DIMENSION, Math.round(outW * sideScale)));
        outH = Math.max(1, Math.min(MAX_EXPORT_DIMENSION, Math.round(outH * sideScale)));
    }

    const pixels = outW * outH;
    if (pixels > MAX_EXPORT_PIXELS) {
        const pixelScale = Math.sqrt(MAX_EXPORT_PIXELS / pixels);
        outW = Math.max(1, Math.floor(outW * pixelScale));
        outH = Math.max(1, Math.floor(outH * pixelScale));
    }

    return { outputWidth: outW, outputHeight: outH };
}

function computeOutputDimensions(
    cropWidth: number,
    cropHeight: number,
    targetRatio: number,
    hasLockedRatio: boolean,
    tolerance: number,
): { outputWidth: number; outputHeight: number } {
    if (!hasLockedRatio) {
        return clampExportDimensions(cropWidth, cropHeight);
    }

    const safeTolerance =
        Number.isFinite(tolerance) && tolerance > 0 ? tolerance : DEFAULT_CROP_ASPECT_TOLERANCE;

    let outW: number;
    let outH: number;
    if (targetRatio >= 1) {
        outW = Math.max(1, Math.round(cropWidth));
        outH = Math.max(1, Math.round(outW / targetRatio));
    } else {
        outH = Math.max(1, Math.round(cropHeight));
        outW = Math.max(1, Math.round(outH * targetRatio));
    }

    const initialError = Math.abs(outW / outH - targetRatio) / targetRatio;
    if (initialError > safeTolerance) {
        let bestW = outW;
        let bestH = outH;
        let bestError = initialError;
        for (let scale = 2; scale <= 32; scale += 1) {
            const candW =
                targetRatio >= 1
                    ? Math.max(1, Math.round(cropWidth * scale))
                    : Math.max(
                          1,
                          Math.round(Math.max(1, Math.round(cropHeight * scale)) * targetRatio),
                      );
            const candH =
                targetRatio >= 1
                    ? Math.max(1, Math.round(candW / targetRatio))
                    : Math.max(1, Math.round(cropHeight * scale));
            const error = Math.abs(candW / candH - targetRatio) / targetRatio;
            if (error < bestError) {
                bestError = error;
                bestW = candW;
                bestH = candH;
            }
            if (error <= safeTolerance) {
                break;
            }
        }
        outW = bestW;
        outH = bestH;
    }

    return clampExportDimensions(outW, outH);
}

export function computeCropRect(input: CropGeometryInput): CropRect {
    const rotation = normalizeRotation(input.rotation ?? 0);
    const { width: rotatedWidth, height: rotatedHeight } = getRotatedDimensions(
        input.naturalWidth,
        input.naturalHeight,
        rotation,
    );

    if (rotatedWidth <= 0 || rotatedHeight <= 0) {
        return {
            x: 0,
            y: 0,
            width: 0,
            height: 0,
            outputWidth: 0,
            outputHeight: 0,
            rotatedWidth: 0,
            rotatedHeight: 0,
            rotation,
            zoom: CROP_MIN_ZOOM,
            panX: 0,
            panY: 0,
            maxPanX: 0,
            maxPanY: 0,
        };
    }

    const hasLockedRatio =
        input.aspectRatio !== null &&
        Number.isFinite(input.aspectRatio) &&
        input.aspectRatio > 0;
    const targetRatio = hasLockedRatio
        ? (input.aspectRatio as number)
        : rotatedWidth / rotatedHeight;

    const rawZoom = input.zoom ?? CROP_MIN_ZOOM;
    const zoom = Number.isFinite(rawZoom)
        ? Math.min(CROP_MAX_ZOOM, Math.max(CROP_MIN_ZOOM, rawZoom))
        : CROP_MIN_ZOOM;

    const imageRatio = rotatedWidth / rotatedHeight;
    let baseWidth: number;
    let baseHeight: number;
    if (imageRatio > targetRatio) {
        baseHeight = rotatedHeight;
        baseWidth = rotatedHeight * targetRatio;
    } else {
        baseWidth = rotatedWidth;
        baseHeight = rotatedWidth / targetRatio;
    }

    const width = baseWidth / zoom;
    const height = baseHeight / zoom;

    const maxPanX = normalizeZero(Math.max(0, (rotatedWidth - width) / 2));
    const maxPanY = normalizeZero(Math.max(0, (rotatedHeight - height) / 2));

    const panX = clampCropPan(input.panX ?? 0, maxPanX);
    const panY = clampCropPan(input.panY ?? 0, maxPanY);

    const x = normalizeZero(Math.max(0, Math.min(rotatedWidth - width, (rotatedWidth - width) / 2 + panX)));
    const y = normalizeZero(Math.max(0, Math.min(rotatedHeight - height, (rotatedHeight - height) / 2 + panY)));

    const { outputWidth, outputHeight } = computeOutputDimensions(
        width,
        height,
        targetRatio,
        hasLockedRatio,
        input.aspectRatioTolerance ?? DEFAULT_CROP_ASPECT_TOLERANCE,
    );

    return {
        x,
        y,
        width,
        height,
        outputWidth,
        outputHeight,
        rotatedWidth,
        rotatedHeight,
        rotation,
        zoom,
        panX,
        panY,
        maxPanX,
        maxPanY,
    };
}

export function resolveCropOutputType(
    outputType: string | undefined,
    sourceFile: File | null,
): CropOutputMime {
    const requested = outputType?.split(';', 1)[0]?.trim().toLowerCase();
    if (requested === 'image/jpg') {
        return 'image/jpeg';
    }
    if (requested && SUPPORTED_OUTPUT_MIMES.has(requested)) {
        return requested as CropOutputMime;
    }
    const sourceMime = sourceFile?.type.split(';', 1)[0]?.trim().toLowerCase();
    if (sourceMime === 'image/jpg') {
        return 'image/jpeg';
    }
    if (sourceMime && SUPPORTED_OUTPUT_MIMES.has(sourceMime)) {
        return sourceMime as CropOutputMime;
    }
    return 'image/png';
}

export function buildCroppedFilename(originalName: string, mime: CropOutputMime): string {
    const extension = MIME_EXTENSIONS[mime];
    const trimmed = originalName.trim();
    if (!trimmed) {
        return `cropped-image.${extension}`;
    }
    const lastDot = trimmed.lastIndexOf('.');
    const stem = lastDot > 0 ? trimmed.slice(0, lastDot) : trimmed;
    return `${stem || 'cropped-image'}.${extension}`;
}
</script>

<script setup lang="ts">
import {
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogRoot,
    DialogTitle,
} from 'reka-ui';
import {
    computed,
    getCurrentInstance,
    inject,
    nextTick,
    onBeforeUnmount,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
    type InjectionKey,
} from 'vue';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';

// Shared via Symbol.for() to stack cleanly above FormModal without circular imports.
const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

const KEYBOARD_PAN_STEP_FRACTION = 0.025;
const KEYBOARD_PAN_SHIFT_FRACTION = 0.1;
const FALLBACK_PREVIEW_MAX_SIDE = 480;
const EXPORT_LOSSY_QUALITY = 0.92;

const props = withDefaults(defineProps<ImageCropModalProps>(), {
    aspectRatioLabel: null,
    aspectRatioTolerance: DEFAULT_CROP_ASPECT_TOLERANCE,
    outputType: undefined,
});

const emit = defineEmits<{
    'update:open': [value: boolean];
    crop: [file: File];
    cancel: [];
}>();

const parentModalDepth = getCurrentInstance() ? inject(FORM_MODAL_DEPTH_KEY, 0) : 0;
const overlayStyle = { zIndex: 50 + parentModalDepth * 10 };
const contentStyle = { zIndex: 55 + parentModalDepth * 10 };

const zoomInputId = useId();
const viewportHelpId = useId();

const canvasRef = useTemplateRef<HTMLCanvasElement>('cropCanvas');
const viewportRef = useTemplateRef<HTMLDivElement>('cropViewport');

const naturalWidth = shallowRef(0);
const naturalHeight = shallowRef(0);
const zoom = shallowRef(CROP_MIN_ZOOM);
const panX = shallowRef(0);
const panY = shallowRef(0);
const rotation = shallowRef<0 | 90 | 180 | 270>(0);

const isLoading = shallowRef(false);
const imageReady = shallowRef(false);
const isExporting = shallowRef(false);
const isDragging = shallowRef(false);
const imageError = shallowRef<string | null>(null);
const cropError = shallowRef<string | null>(null);
const statusAnnouncement = shallowRef('');

let activeObjectUrl: string | null = null;
let loadedImage: HTMLImageElement | null = null;
let loadSeq = 0;
let isUnmounted = false;

let activePointerId: number | null = null;
let dragStartX = 0;
let dragStartY = 0;
let dragStartPanX = 0;
let dragStartPanY = 0;
let dragBoundsWidth = 0;
let dragBoundsHeight = 0;
let pendingDragRafId: number | null = null;

let viewportObserver: ResizeObserver | null = null;

const hasLockedAspect = computed(
    () =>
        props.aspectRatio !== null &&
        Number.isFinite(props.aspectRatio) &&
        props.aspectRatio > 0,
);

const cropRect = computed<CropRect>(() =>
    computeCropRect({
        naturalWidth: naturalWidth.value,
        naturalHeight: naturalHeight.value,
        aspectRatio: props.aspectRatio,
        zoom: zoom.value,
        panX: panX.value,
        panY: panY.value,
        rotation: rotation.value,
        aspectRatioTolerance: props.aspectRatioTolerance,
    }),
);

const previewAspectRatio = computed<number>(() => {
    if (hasLockedAspect.value) {
        return props.aspectRatio as number;
    }
    if (cropRect.value.rotatedWidth > 0 && cropRect.value.rotatedHeight > 0) {
        return cropRect.value.rotatedWidth / cropRect.value.rotatedHeight;
    }
    return 1;
});

const viewportStyle = computed(() => {
    const ratio = previewAspectRatio.value;
    return {
        aspectRatio: `${ratio}`,
        width: '100%',
        maxWidth: `min(100%, calc(22rem * ${ratio}))`,
        maxHeight: '22rem',
    };
});

const displayRatioLabel = computed<string | null>(() => {
    const explicit = props.aspectRatioLabel?.trim();
    if (explicit) {
        return explicit;
    }
    if (!hasLockedAspect.value) {
        return null;
    }
    const ratio = props.aspectRatio as number;
    const rounded = Number.isInteger(ratio) ? `${ratio}` : ratio.toFixed(2).replace(/\.?0+$/, '');
    return `${rounded}:1`;
});

const dialogDescription = computed<string>(() => {
    if (displayRatioLabel.value) {
        return `Adjust framing for the ${displayRatioLabel.value} aspect ratio. Drag or use arrow keys to pan, and use the slider to zoom.`;
    }
    return 'Adjust image framing. Drag or use arrow keys to pan, and use the slider to zoom.';
});

const zoomPercent = computed(() => Math.round(cropRect.value.zoom * 100));
const canInteract = computed(() => imageReady.value && !isLoading.value && !isExporting.value);
const canPan = computed(
    () => canInteract.value && (cropRect.value.maxPanX > 0 || cropRect.value.maxPanY > 0),
);
const canReset = computed(
    () =>
        canInteract.value &&
        (zoom.value !== CROP_MIN_ZOOM ||
            panX.value !== 0 ||
            panY.value !== 0 ||
            rotation.value !== 0),
);

const outputDimensionsLabel = computed(() => {
    if (!imageReady.value || cropRect.value.outputWidth <= 0 || cropRect.value.outputHeight <= 0) {
        return '';
    }
    return `${cropRect.value.outputWidth} × ${cropRect.value.outputHeight} px`;
});

const primaryButtonClasses = computed(() =>
    cn(
        'fb-touch-target inline-flex items-center justify-center gap-2 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium',
        'motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
        ACTION_VARIANT_CLASSES.primary,
    ),
);

const outlineButtonClasses = computed(() =>
    cn(
        'fb-touch-target inline-flex items-center justify-center gap-1.5 rounded-[var(--radius-fb-input)] px-3 py-2 text-sm font-medium',
        'motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
        ACTION_VARIANT_CLASSES.outline,
    ),
);

const iconButtonClasses = computed(() =>
    cn(
        'fb-touch-target inline-flex items-center justify-center gap-1.5 rounded-[var(--radius-fb-input)] px-2.5 py-1.5 text-xs font-medium',
        'motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
        ACTION_VARIANT_CLASSES.outline,
    ),
);

function cancelPendingDragFrame(): void {
    if (pendingDragRafId !== null && typeof cancelAnimationFrame === 'function') {
        cancelAnimationFrame(pendingDragRafId);
    }
    pendingDragRafId = null;
}

function scheduleDragPreview(): void {
    if (typeof requestAnimationFrame !== 'function') {
        drawPreview();
        return;
    }
    if (pendingDragRafId !== null) {
        return;
    }
    pendingDragRafId = requestAnimationFrame(() => {
        pendingDragRafId = null;
        if (!isUnmounted && imageReady.value) {
            drawPreview();
        }
    });
}

function stopActiveDrag(): void {
    cancelPendingDragFrame();
    const viewport = viewportRef.value;
    if (viewport && activePointerId !== null) {
        try {
            if (viewport.hasPointerCapture?.(activePointerId)) {
                viewport.releasePointerCapture(activePointerId);
            }
        } catch {
            // Synthetic or detached pointer events may reject capture release.
        }
    }
    activePointerId = null;
    dragBoundsWidth = 0;
    dragBoundsHeight = 0;
    isDragging.value = false;
}

function releaseImageResources(): void {
    loadSeq += 1;
    if (loadedImage) {
        loadedImage.onload = null;
        loadedImage.onerror = null;
        loadedImage = null;
    }
    if (activeObjectUrl) {
        const urlToRevoke = activeObjectUrl;
        activeObjectUrl = null;
        URL.revokeObjectURL(urlToRevoke);
    }
}

function resetTransformState(): void {
    zoom.value = CROP_MIN_ZOOM;
    panX.value = 0;
    panY.value = 0;
    rotation.value = 0;
    cropError.value = null;
    statusAnnouncement.value = '';
}

function announcePosition(): void {
    const rect = cropRect.value;
    const pctX = rect.maxPanX > 0 ? Math.round((rect.panX / rect.maxPanX) * 100) : 0;
    const pctY = rect.maxPanY > 0 ? Math.round((rect.panY / rect.maxPanY) * 100) : 0;
    statusAnnouncement.value = `Position ${pctX}%, ${pctY}%`;
}

function drawCroppedToCanvas(
    ctx: CanvasRenderingContext2D,
    img: HTMLImageElement,
    sourceWidth: number,
    sourceHeight: number,
    rect: CropRect,
    destWidth: number,
    destHeight: number,
    fillBackground?: string,
): void {
    if (rect.width <= 0 || rect.height <= 0 || destWidth <= 0 || destHeight <= 0) {
        return;
    }

    if (typeof ctx.clearRect === 'function') {
        ctx.clearRect(0, 0, destWidth, destHeight);
    }
    if (fillBackground && typeof ctx.fillRect === 'function') {
        ctx.fillStyle = fillBackground;
        ctx.fillRect(0, 0, destWidth, destHeight);
    }

    const scaleX = destWidth / rect.width;
    const scaleY = destHeight / rect.height;

    ctx.save();
    try {
        ctx.translate(destWidth / 2, destHeight / 2);
        ctx.scale(scaleX, scaleY);
        ctx.translate(normalizeZero(-rect.panX), normalizeZero(-rect.panY));
        ctx.rotate((rect.rotation * Math.PI) / 180);
        ctx.drawImage(img, -sourceWidth / 2, -sourceHeight / 2, sourceWidth, sourceHeight);
    } finally {
        ctx.restore();
    }
}

function drawRuleOfThirdsGrid(
    ctx: CanvasRenderingContext2D,
    width: number,
    height: number,
): void {
    if (
        typeof ctx.beginPath !== 'function' ||
        typeof ctx.moveTo !== 'function' ||
        typeof ctx.lineTo !== 'function' ||
        typeof ctx.stroke !== 'function'
    ) {
        return;
    }

    ctx.save();
    try {
        ctx.strokeStyle = 'rgba(255, 255, 255, 0.42)';
        ctx.lineWidth = 1;
        ctx.beginPath();
        ctx.moveTo(width / 3, 0);
        ctx.lineTo(width / 3, height);
        ctx.moveTo((width * 2) / 3, 0);
        ctx.lineTo((width * 2) / 3, height);
        ctx.moveTo(0, height / 3);
        ctx.lineTo(width, height / 3);
        ctx.moveTo(0, (height * 2) / 3);
        ctx.lineTo(width, (height * 2) / 3);
        ctx.stroke();
    } finally {
        ctx.restore();
    }
}

function drawPreview(): void {
    const canvas = canvasRef.value;
    const img = loadedImage;
    if (!canvas || !img || !imageReady.value) {
        return;
    }

    const ratio = previewAspectRatio.value;
    const rect = viewportRef.value?.getBoundingClientRect();
    let cssWidth: number;
    let cssHeight: number;
    if (rect && rect.width > 0 && rect.height > 0) {
        cssWidth = rect.width;
        cssHeight = rect.height;
    } else if (ratio >= 1) {
        cssWidth = FALLBACK_PREVIEW_MAX_SIDE;
        cssHeight = Math.max(1, Math.round(FALLBACK_PREVIEW_MAX_SIDE / ratio));
    } else {
        cssHeight = FALLBACK_PREVIEW_MAX_SIDE;
        cssWidth = Math.max(1, Math.round(FALLBACK_PREVIEW_MAX_SIDE * ratio));
    }

    const dpr =
        typeof window !== 'undefined' && Number.isFinite(window.devicePixelRatio)
            ? Math.min(2, Math.max(1, window.devicePixelRatio))
            : 1;
    const targetWidth = Math.max(1, Math.min(1280, Math.round(cssWidth * dpr)));
    const targetHeight = Math.max(1, Math.min(1280, Math.round(cssHeight * dpr)));

    if (canvas.width !== targetWidth) {
        canvas.width = targetWidth;
    }
    if (canvas.height !== targetHeight) {
        canvas.height = targetHeight;
    }

    const ctx = canvas.getContext('2d');
    if (!ctx) {
        return;
    }

    drawCroppedToCanvas(
        ctx,
        img,
        naturalWidth.value,
        naturalHeight.value,
        cropRect.value,
        targetWidth,
        targetHeight,
    );
    drawRuleOfThirdsGrid(ctx, targetWidth, targetHeight);
}

function loadFile(file: File): void {
    stopActiveDrag();
    releaseImageResources();
    resetTransformState();

    imageReady.value = false;
    imageError.value = null;
    isExporting.value = false;
    naturalWidth.value = 0;
    naturalHeight.value = 0;
    isLoading.value = true;

    const seq = loadSeq;
    let url: string;
    try {
        url = URL.createObjectURL(file);
    } catch {
        isLoading.value = false;
        imageError.value = 'Unable to read the selected image file.';
        return;
    }

    activeObjectUrl = url;
    const img = new Image();
    loadedImage = img;

    img.onload = () => {
        if (seq !== loadSeq) {
            return;
        }
        if (img.naturalWidth <= 0 || img.naturalHeight <= 0) {
            isLoading.value = false;
            imageReady.value = false;
            imageError.value = 'The selected image has invalid dimensions.';
            return;
        }
        naturalWidth.value = img.naturalWidth;
        naturalHeight.value = img.naturalHeight;
        isLoading.value = false;
        imageReady.value = true;
        imageError.value = null;
        void nextTick(() => {
            drawPreview();
        });
    };

    img.onerror = () => {
        if (seq !== loadSeq) {
            return;
        }
        isLoading.value = false;
        imageReady.value = false;
        imageError.value = 'Failed to load the selected image. Please choose another file.';
    };

    img.src = url;
}

watch(
    () => [props.open, props.file] as const,
    ([open, file]) => {
        if (!open || !file) {
            stopActiveDrag();
            releaseImageResources();
            resetTransformState();
            imageReady.value = false;
            imageError.value = null;
            isLoading.value = false;
            isExporting.value = false;
            naturalWidth.value = 0;
            naturalHeight.value = 0;
            return;
        }
        loadFile(file);
    },
    { immediate: true },
);

watch(
    () => [props.aspectRatio, props.aspectRatioTolerance] as const,
    () => {
        if (!imageReady.value) {
            return;
        }
        panX.value = cropRect.value.panX;
        panY.value = cropRect.value.panY;
        drawPreview();
    },
);

watch(
    [canvasRef, imageReady],
    ([canvas, ready]) => {
        if (canvas && ready) {
            drawPreview();
        }
    },
);

watch(
    viewportRef,
    (viewport, _prev, onCleanup) => {
        if (!viewport || typeof ResizeObserver === 'undefined') {
            return;
        }
        viewportObserver?.disconnect();
        const observer = new ResizeObserver(() => {
            if (imageReady.value) {
                drawPreview();
            }
        });
        observer.observe(viewport);
        viewportObserver = observer;
        onCleanup(() => {
            observer.disconnect();
            if (viewportObserver === observer) {
                viewportObserver = null;
            }
        });
    },
);

onBeforeUnmount(() => {
    isUnmounted = true;
    stopActiveDrag();
    viewportObserver?.disconnect();
    viewportObserver = null;
    releaseImageResources();
});

function setZoomValue(nextZoom: number): void {
    if (!canInteract.value || !Number.isFinite(nextZoom)) {
        return;
    }
    zoom.value = Math.min(CROP_MAX_ZOOM, Math.max(CROP_MIN_ZOOM, nextZoom));
    panX.value = cropRect.value.panX;
    panY.value = cropRect.value.panY;
    cropError.value = null;
    statusAnnouncement.value = `Zoom ${zoomPercent.value}%`;
    drawPreview();
}

function handleZoomInput(event: Event): void {
    const target = event.target as HTMLInputElement | null;
    if (!target) {
        return;
    }
    setZoomValue(Number.parseFloat(target.value));
}

function rotateBy(deltaDegrees: -90 | 90): void {
    if (!canInteract.value) {
        return;
    }
    rotation.value = normalizeRotation(rotation.value + deltaDegrees);
    panX.value = cropRect.value.panX;
    panY.value = cropRect.value.panY;
    cropError.value = null;
    statusAnnouncement.value = `Rotation ${rotation.value}°`;
    drawPreview();
}

function handleReset(): void {
    if (!canInteract.value) {
        return;
    }
    stopActiveDrag();
    resetTransformState();
    statusAnnouncement.value = 'Crop reset';
    drawPreview();
    void nextTick(() => {
        if (!isUnmounted) {
            viewportRef.value?.focus();
        }
    });
}

function handleViewportKeydown(event: KeyboardEvent): void {
    if (!canInteract.value) {
        return;
    }

    const rect = cropRect.value;
    if (event.key === 'Home') {
        event.preventDefault();
        panX.value = 0;
        panY.value = 0;
        statusAnnouncement.value = 'Centered';
        drawPreview();
        return;
    }

    const stepFraction = event.shiftKey ? KEYBOARD_PAN_SHIFT_FRACTION : KEYBOARD_PAN_STEP_FRACTION;
    const stepX = Math.max(1, rect.rotatedWidth * stepFraction);
    const stepY = Math.max(1, rect.rotatedHeight * stepFraction);

    let nextPanX = panX.value;
    let nextPanY = panY.value;

    switch (event.key) {
        case 'ArrowLeft':
            nextPanX -= stepX;
            break;
        case 'ArrowRight':
            nextPanX += stepX;
            break;
        case 'ArrowUp':
            nextPanY -= stepY;
            break;
        case 'ArrowDown':
            nextPanY += stepY;
            break;
        default:
            return;
    }

    event.preventDefault();
    panX.value = clampCropPan(nextPanX, rect.maxPanX);
    panY.value = clampCropPan(nextPanY, rect.maxPanY);
    announcePosition();
    drawPreview();
}

function handlePointerDown(event: PointerEvent): void {
    if (!canPan.value) {
        return;
    }
    if (event.pointerType === 'mouse' && event.button !== 0) {
        return;
    }

    const viewport = viewportRef.value;
    if (!viewport) {
        return;
    }

    const bounds = viewport.getBoundingClientRect();
    dragBoundsWidth = bounds.width;
    dragBoundsHeight = bounds.height;
    activePointerId = event.pointerId;
    dragStartX = event.clientX;
    dragStartY = event.clientY;
    dragStartPanX = cropRect.value.panX;
    dragStartPanY = cropRect.value.panY;
    isDragging.value = true;

    try {
        viewport.setPointerCapture?.(event.pointerId);
    } catch {
        // Synthetic pointer events in unit tests may not have an active capture state.
    }
}

function handlePointerMove(event: PointerEvent): void {
    if (!isDragging.value || event.pointerId !== activePointerId) {
        return;
    }

    const rect = cropRect.value;
    const scaleX = dragBoundsWidth > 0 ? rect.width / dragBoundsWidth : 1;
    const scaleY = dragBoundsHeight > 0 ? rect.height / dragBoundsHeight : 1;

    const deltaX = event.clientX - dragStartX;
    const deltaY = event.clientY - dragStartY;

    panX.value = clampCropPan(dragStartPanX - deltaX * scaleX, rect.maxPanX);
    panY.value = clampCropPan(dragStartPanY - deltaY * scaleY, rect.maxPanY);
    scheduleDragPreview();
}

function handlePointerUp(event: PointerEvent): void {
    if (event.pointerId !== activePointerId) {
        return;
    }
    const hadPendingFrame = pendingDragRafId !== null;
    stopActiveDrag();
    if (hadPendingFrame && imageReady.value && !isUnmounted) {
        drawPreview();
    }
    announcePosition();
}

function handleCancel(): void {
    if (isExporting.value) {
        return;
    }
    stopActiveDrag();
    releaseImageResources();
    imageReady.value = false;
    emit('update:open', false);
    emit('cancel');
}

function handleOpenChange(nextOpen: boolean): void {
    if (nextOpen) {
        emit('update:open', true);
        return;
    }
    if (isExporting.value) {
        return;
    }
    handleCancel();
}

function handleEscapeOrOutside(event: Event): void {
    if (isExporting.value) {
        event.preventDefault();
    }
}

function handleApply(): void {
    const activeFile = props.file;
    const img = loadedImage;
    if (!activeFile || !img || !imageReady.value || isExporting.value) {
        return;
    }

    const rect = cropRect.value;
    if (rect.outputWidth <= 0 || rect.outputHeight <= 0) {
        cropError.value = 'Unable to calculate valid crop dimensions.';
        return;
    }

    cropError.value = null;
    isExporting.value = true;

    const outputMime = resolveCropOutputType(props.outputType, activeFile);
    const outputName = buildCroppedFilename(activeFile.name, outputMime);
    const quality = outputMime === 'image/png' ? undefined : EXPORT_LOSSY_QUALITY;
    const captureSeq = loadSeq;
    const lastModified = Date.now();

    const offscreen = document.createElement('canvas');
    offscreen.width = rect.outputWidth;
    offscreen.height = rect.outputHeight;

    const releaseOffscreen = (): void => {
        offscreen.width = 0;
        offscreen.height = 0;
    };

    const ctx = offscreen.getContext('2d');
    if (!ctx) {
        releaseOffscreen();
        isExporting.value = false;
        cropError.value = 'Canvas rendering is unavailable in this browser.';
        return;
    }

    drawCroppedToCanvas(
        ctx,
        img,
        naturalWidth.value,
        naturalHeight.value,
        rect,
        rect.outputWidth,
        rect.outputHeight,
        outputMime === 'image/jpeg' ? '#ffffff' : undefined,
    );

    if (typeof offscreen.toBlob !== 'function') {
        releaseOffscreen();
        isExporting.value = false;
        cropError.value = 'Failed to export the cropped image. Please try again.';
        return;
    }

    try {
        const onBlob = (blob: Blob | null): void => {
            releaseOffscreen();
            if (captureSeq !== loadSeq) {
                isExporting.value = false;
                return;
            }
            isExporting.value = false;
            if (!blob) {
                cropError.value = 'Failed to export the cropped image. Please try again.';
                return;
            }
            const croppedFile = new File([blob], outputName, {
                type: outputMime,
                lastModified,
            });
            stopActiveDrag();
            releaseImageResources();
            imageReady.value = false;
            emit('crop', croppedFile);
            emit('update:open', false);
        };

        if (quality === undefined) {
            offscreen.toBlob(onBlob, outputMime);
        } else {
            offscreen.toBlob(onBlob, outputMime, quality);
        }
    } catch {
        releaseOffscreen();
        isExporting.value = false;
        cropError.value = 'Failed to export the cropped image. Please try again.';
    }
}
</script>

<template>
    <DialogRoot :open="props.open" @update:open="handleOpenChange">
        <DialogPortal>
            <DialogOverlay
                :style="overlayStyle"
                class="fixed inset-0 bg-black/50 backdrop-blur-[1px] motion-safe:transition-opacity"
            />
            <DialogContent
                data-slot="image-crop-modal"
                :data-state="props.open ? 'open' : 'closed'"
                :style="contentStyle"
                class="fixed start-1/2 top-1/2 flex max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-lg -translate-x-1/2 -translate-y-1/2 flex-col overflow-hidden rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface text-fb-foreground shadow-2xl focus:outline-none rtl:translate-x-1/2"
                @escape-key-down="handleEscapeOrOutside"
                @pointer-down-outside="handleEscapeOrOutside"
            >
                <div class="flex shrink-0 items-start justify-between gap-4 border-b border-fb-border-subtle px-5 py-4 text-start">
                    <div class="min-w-0 flex-1 space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <DialogTitle class="text-base font-semibold text-fb-foreground">
                                Crop image
                            </DialogTitle>
                            <span
                                v-if="displayRatioLabel"
                                class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted px-2 py-0.5 text-xs font-medium text-fb-muted tabular-nums"
                            >
                                {{ displayRatioLabel }}
                            </span>
                        </div>
                        <DialogDescription class="text-xs text-fb-muted">
                            {{ dialogDescription }}
                        </DialogDescription>
                    </div>

                    <button
                        type="button"
                        aria-label="Close crop dialog"
                        :disabled="isExporting"
                        class="fb-touch-target inline-flex shrink-0 items-center justify-center rounded-[var(--radius-fb-input)] p-1.5 text-fb-muted motion-safe:transition-colors hover:bg-fb-surface-muted hover:text-fb-foreground disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        @click="handleCancel"
                    >
                        <svg
                            class="size-4"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >
                            <path d="M18 6 6 18M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <div class="flex-1 space-y-4 overflow-y-auto overscroll-contain px-5 py-4">
                    <div
                        class="flex min-h-48 items-center justify-center rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface-muted p-3"
                    >
                        <div
                            v-if="isLoading"
                            role="status"
                            aria-live="polite"
                            class="flex flex-col items-center gap-2 py-10 text-sm text-fb-muted"
                        >
                            <svg
                                class="size-6 text-fb-primary motion-safe:animate-spin"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                                aria-hidden="true"
                            >
                                <path d="M21 12a9 9 0 1 1-6.219-8.56" />
                            </svg>
                            <span>Loading image…</span>
                        </div>

                        <div
                            v-else-if="imageError"
                            role="alert"
                            class="w-full rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-4 py-3 text-start text-sm text-fb-danger"
                        >
                            {{ imageError }}
                        </div>

                        <div
                            v-else-if="!props.file"
                            class="py-10 text-center text-sm text-fb-muted"
                        >
                            No image selected.
                        </div>

                        <div
                            v-show="imageReady && !isLoading && !imageError"
                            ref="cropViewport"
                            data-slot="image-crop-viewport"
                            role="group"
                            tabindex="0"
                            aria-label="Image crop area"
                            :aria-describedby="viewportHelpId"
                            :style="viewportStyle"
                            :class="
                                cn(
                                    'relative mx-auto overflow-hidden rounded-[var(--radius-fb-input)] border border-fb-border bg-black/90 touch-none select-none',
                                    'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2',
                                    canPan ? 'cursor-grab active:cursor-grabbing' : 'cursor-default',
                                )
                            "
                            @keydown="handleViewportKeydown"
                            @pointerdown="handlePointerDown"
                            @pointermove="handlePointerMove"
                            @pointerup="handlePointerUp"
                            @pointercancel="handlePointerUp"
                            @lostpointercapture="handlePointerUp"
                        >
                            <canvas
                                ref="cropCanvas"
                                aria-hidden="true"
                                class="block size-full"
                            />
                        </div>
                    </div>

                    <p :id="viewportHelpId" class="text-xs text-fb-muted">
                        Drag or use arrow keys to pan (hold Shift for larger steps). Press Home to re-center.
                    </p>

                    <span class="sr-only" role="status" aria-live="polite">
                        {{ statusAnnouncement }}
                    </span>

                    <div class="space-y-3">
                        <div class="space-y-1">
                            <div class="flex items-center justify-between gap-2 text-xs">
                                <label :for="zoomInputId" class="font-medium text-fb-foreground">
                                    Zoom
                                </label>
                                <span class="text-fb-muted tabular-nums">
                                    {{ zoomPercent }}%
                                </span>
                            </div>
                            <input
                                :id="zoomInputId"
                                type="range"
                                :min="CROP_MIN_ZOOM"
                                :max="CROP_MAX_ZOOM"
                                :step="CROP_ZOOM_STEP"
                                :value="zoom"
                                :disabled="!canInteract"
                                aria-label="Zoom level"
                                :aria-valuetext="`${zoomPercent}%`"
                                class="fb-touch-target w-full cursor-pointer accent-fb-primary disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2"
                                @input="handleZoomInput"
                            />
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                :disabled="!canInteract"
                                aria-label="Rotate left 90 degrees"
                                :class="iconButtonClasses"
                                @click="rotateBy(-90)"
                            >
                                <svg
                                    class="size-4"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    aria-hidden="true"
                                >
                                    <path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8" />
                                    <path d="M3 3v5h5" />
                                </svg>
                                <span>Rotate left</span>
                            </button>

                            <button
                                type="button"
                                :disabled="!canInteract"
                                aria-label="Rotate right 90 degrees"
                                :class="iconButtonClasses"
                                @click="rotateBy(90)"
                            >
                                <svg
                                    class="size-4"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    aria-hidden="true"
                                >
                                    <path d="M21 12a9 9 0 1 1-9-9c2.52 0 4.93 1 6.74 2.74L21 8" />
                                    <path d="M21 3v5h-5" />
                                </svg>
                                <span>Rotate right</span>
                            </button>

                            <span class="text-xs text-fb-muted tabular-nums">
                                {{ cropRect.rotation }}°
                            </span>

                            <button
                                type="button"
                                :disabled="!canReset"
                                :class="cn(iconButtonClasses, 'ms-auto')"
                                @click="handleReset"
                            >
                                Reset
                            </button>
                        </div>
                    </div>

                    <div
                        v-if="cropError && !imageError"
                        role="alert"
                        class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3 py-2 text-start text-xs text-fb-danger"
                    >
                        {{ cropError }}
                    </div>
                </div>

                <div class="flex shrink-0 flex-col gap-3 border-t border-fb-border-subtle px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                    <p class="text-xs text-fb-muted tabular-nums">
                        <template v-if="outputDimensionsLabel">
                            Output: {{ outputDimensionsLabel }}
                        </template>
                    </p>

                    <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <button
                            type="button"
                            :disabled="isExporting"
                            :class="outlineButtonClasses"
                            @click="handleCancel"
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            :disabled="!canInteract"
                            :class="primaryButtonClasses"
                            @click="handleApply"
                        >
                            <svg
                                v-if="isExporting"
                                class="size-4 motion-safe:animate-spin"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                                aria-hidden="true"
                            >
                                <path d="M21 12a9 9 0 1 1-6.219-8.56" />
                            </svg>
                            <span>{{ isExporting ? 'Applying…' : 'Apply crop' }}</span>
                        </button>
                    </div>
                </div>
            </DialogContent>
        </DialogPortal>
    </DialogRoot>
</template>

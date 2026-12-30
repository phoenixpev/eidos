<script lang="ts">
import type { AnnotationLayer } from './useImageAnnotator';

export interface AnnotationSavePayload {
    token: string;
    annotation: AnnotationLayer | null;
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
    RadioGroupItem,
    RadioGroupRoot,
    ToolbarButton,
    ToolbarRoot,
    ToolbarSeparator,
} from 'reka-ui';
import {
    computed,
    getCurrentInstance,
    inject,
    nextTick,
    onBeforeUnmount,
    provide,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
    type InjectionKey,
} from 'vue';
import ConfirmModal from '../../components/actions/ConfirmModal.vue';
import type { TempUploadWireStatus } from '../../composables/useUploadStatus';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import {
    ANNOTATION_TOOL_LABELS,
    DEFAULT_ANNOTATION_COLORS,
    DEFAULT_ANNOTATION_TOOLS,
    DEFAULT_MAX_SHAPES,
    MAX_TEXT_LENGTH,
    cloneAnnotationLayer,
    describeAnnotationShape,
    getColorLabel,
    useImageAnnotator,
    type AnnotatableSchema,
    type AnnotationShape,
    type AnnotationTool,
    type ImageAnnotationMeta,
} from './useImageAnnotator';

// Shared via Symbol.for() to stack cleanly above FormModal without circular imports.
const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

const MIN_ZOOM = 0.5;
const MAX_ZOOM = 4;
const ZOOM_STEP = 0.25;
const DRAG_THRESHOLD_PX = 6;

const props = withDefaults(
    defineProps<{
        open?: boolean;
        fieldPath: string;
        index?: number;
        token: string;
        filename: string;
        imageSrc: string | null;
        imageMeta: ImageAnnotationMeta | null;
        uploadStatus?: TempUploadWireStatus | null;
        initialLayer?: AnnotationLayer | null;
        annotation?: Partial<AnnotatableSchema> | null;
        disabled?: boolean;
        hideTrigger?: boolean;
    }>(),
    {
        open: false,
        index: 0,
        uploadStatus: null,
        initialLayer: null,
        annotation: null,
        disabled: false,
        hideTrigger: false,
    },
);

const emit = defineEmits<{
    'update:open': [value: boolean];
    save: [payload: AnnotationSavePayload];
    cancel: [];
    'annotation-saved': [payload: { path: string; token: string; layerHash?: string | null }];
}>();

const titleId = useId();
const strokeWidthId = useId();
const textInputId = useId();
const editTextInputId = useId();
const svgRef = useTemplateRef<SVGSVGElement>('overlaySvg');
const textInputRef = useTemplateRef<HTMLInputElement>('textInputEl');
const editTextInputRefs = useTemplateRef<HTMLInputElement[]>('editTextInputEl');

const parentModalDepth = getCurrentInstance() ? inject(FORM_MODAL_DEPTH_KEY, 0) : 0;
provide(FORM_MODAL_DEPTH_KEY, parentModalDepth + 1);
const overlayStyle = computed(() => ({ zIndex: 50 + parentModalDepth * 10 }));
const contentStyle = computed(() => ({ zIndex: 55 + parentModalDepth * 10 }));

const enabledTools = computed<readonly AnnotationTool[]>(() =>
    props.annotation?.tools && props.annotation.tools.length > 0
        ? props.annotation.tools
        : DEFAULT_ANNOTATION_TOOLS,
);

const palette = computed<readonly string[]>(() =>
    props.annotation?.colors && props.annotation.colors.length > 0
        ? props.annotation.colors
        : DEFAULT_ANNOTATION_COLORS,
);

const required = computed<boolean>(() => props.annotation?.required === true);
const maxShapes = computed<number>(() => props.annotation?.maxShapes ?? DEFAULT_MAX_SHAPES);

const isCleanAndReady = computed<boolean>(
    () =>
        props.uploadStatus === 'clean' &&
        props.imageMeta !== null &&
        props.imageMeta.width > 0 &&
        props.imageMeta.height > 0 &&
        props.imageMeta.sha256.trim().length === 64,
);

const triggerDisabled = computed<boolean>(() => props.disabled || !isCleanAndReady.value);

const triggerLabel = computed<string>(() =>
    isCleanAndReady.value ? 'Annotate' : 'Available after security check',
);

const imageWidth = computed<number>(() =>
    props.imageMeta?.width && props.imageMeta.width > 0 ? Math.round(props.imageMeta.width) : 800,
);

const imageHeight = computed<number>(() =>
    props.imageMeta?.height && props.imageMeta.height > 0 ? Math.round(props.imageMeta.height) : 600,
);

const annotator = useImageAnnotator(
    () => props.imageSrc,
    props.initialLayer,
    {
        imageMeta: () => props.imageMeta,
        tools: enabledTools.value,
        colors: palette.value,
        maxShapes: maxShapes.value,
    },
);

const zoom = shallowRef<number>(1);
const pendingStart = shallowRef<{ x: number; y: number } | null>(null);
const draftShape = shallowRef<AnnotationShape | null>(null);
const pendingTextPos = shallowRef<{ x: number; y: number } | null>(null);
const pendingTextValue = shallowRef<string>('');
const editingTextId = shallowRef<string | null>(null);
const editingTextValue = shallowRef<string>('');
const confirmDiscardOpen = shallowRef<boolean>(false);
const saveError = shallowRef<string | null>(null);
const localAnnouncement = shallowRef<string>('');
const isSaving = shallowRef<boolean>(false);

let shapeCounter = 0;
let activeDrawPointerId: number | null = null;
let dragOriginClientX = 0;
let dragOriginClientY = 0;
let dragOriginImageX = 0;
let dragOriginImageY = 0;
let didDragMove = false;
let penPoints: number[] = [];

const activePointers = new Map<number, { x: number; y: number }>();
let pinchStartDistance: number | null = null;
let pinchStartZoom = 1;

const isOpen = computed<boolean>(() => props.open);

const editorState = computed<'idle' | 'drawing' | 'selecting' | 'saving'>(() => {
    if (isSaving.value) {
        return 'saving';
    }
    if (draftShape.value !== null || pendingStart.value !== null || pendingTextPos.value !== null) {
        return 'drawing';
    }
    if (annotator.selectedShapeId.value !== null) {
        return 'selecting';
    }
    return 'idle';
});

const liveAnnouncement = computed<string>(
    () => localAnnouncement.value || annotator.announcement.value,
);

const selectedShape = computed<AnnotationShape | null>(() => {
    const id = annotator.selectedShapeId.value;
    if (!id) {
        return null;
    }
    return annotator.layer.value.shapes.find((shape) => shape.id === id) ?? null;
});

const selectedShapeBounds = computed<{ x: number; y: number; width: number; height: number } | null>(() => {
    const shape = selectedShape.value;
    if (!shape) {
        return null;
    }
    switch (shape.type) {
        case 'rectangle':
        case 'ellipse':
        case 'highlight':
        case 'blur':
        case 'redact':
            return { x: shape.rect[0], y: shape.rect[1], width: shape.rect[2], height: shape.rect[3] };
        case 'arrow': {
            const x1 = Math.min(shape.points[0], shape.points[2]);
            const y1 = Math.min(shape.points[1], shape.points[3]);
            const x2 = Math.max(shape.points[0], shape.points[2]);
            const y2 = Math.max(shape.points[1], shape.points[3]);
            return { x: x1, y: y1, width: Math.max(1, x2 - x1), height: Math.max(1, y2 - y1) };
        }
        case 'pen': {
            let minX = Infinity;
            let minY = Infinity;
            let maxX = -Infinity;
            let maxY = -Infinity;
            for (let i = 0; i < shape.points.length; i += 2) {
                const px = shape.points[i] ?? 0;
                const py = shape.points[i + 1] ?? 0;
                minX = Math.min(minX, px);
                maxX = Math.max(maxX, px);
                minY = Math.min(minY, py);
                maxY = Math.max(maxY, py);
            }
            if (!Number.isFinite(minX)) {
                return null;
            }
            return { x: minX, y: minY, width: Math.max(1, maxX - minX), height: Math.max(1, maxY - minY) };
        }
        case 'text':
            return {
                x: Math.max(0, shape.x - 4),
                y: Math.max(0, shape.y - 4),
                width: Math.max(shape.fontSize, shape.text.length * shape.fontSize * 0.6),
                height: shape.fontSize * 1.3,
            };
    }
});

const hasRedactionTool = computed<boolean>(() => props.annotation?.redactOriginal === true);

function capturePointerSafe(pointerId: number): void {
    const svg = svgRef.value;
    if (!svg || typeof svg.setPointerCapture !== 'function') {
        return;
    }
    try {
        svg.setPointerCapture(pointerId);
    } catch {
        // Synthetic or detached pointers may reject pointer capture.
    }
}

function releasePointerSafe(pointerId: number): void {
    const svg = svgRef.value;
    if (!svg || typeof svg.releasePointerCapture !== 'function') {
        return;
    }
    try {
        if (typeof svg.hasPointerCapture !== 'function' || svg.hasPointerCapture(pointerId)) {
            svg.releasePointerCapture(pointerId);
        }
    } catch {
        // Ignore release failures when capture has already been dropped.
    }
}

function clearPointerState(): void {
    for (const pointerId of activePointers.keys()) {
        releasePointerSafe(pointerId);
    }
    activePointers.clear();
    activeDrawPointerId = null;
    pinchStartDistance = null;
    penPoints = [];
    draftShape.value = null;
}

watch(
    () => props.open,
    (nextOpen) => {
        clearPointerState();
        if (nextOpen) {
            annotator.reset(props.initialLayer);
            zoom.value = 1;
            pendingStart.value = null;
            pendingTextPos.value = null;
            pendingTextValue.value = '';
            editingTextId.value = null;
            saveError.value = null;
            localAnnouncement.value = '';
            confirmDiscardOpen.value = false;
        }
    },
);

watch(pendingTextPos, (pos) => {
    if (pos) {
        void nextTick(() => {
            textInputRef.value?.focus();
        });
    }
});

onBeforeUnmount(() => {
    clearPointerState();
});

function nextShapeId(): string {
    shapeCounter += 1;
    return `s${shapeCounter}`;
}

function pointToImageCoords(clientX: number, clientY: number): { x: number; y: number } {
    const svg = svgRef.value;
    if (!svg) {
        return { x: 0, y: 0 };
    }
    const rect = svg.getBoundingClientRect();
    const width = rect.width > 0 ? rect.width : imageWidth.value;
    const height = rect.height > 0 ? rect.height : imageHeight.value;
    const rawX = ((clientX - rect.left) / width) * imageWidth.value;
    const rawY = ((clientY - rect.top) / height) * imageHeight.value;
    return {
        x: Math.max(0, Math.min(imageWidth.value, Math.round(rawX))),
        y: Math.max(0, Math.min(imageHeight.value, Math.round(rawY))),
    };
}

function buildBoxShape(
    toolType: 'rectangle' | 'ellipse' | 'highlight' | 'blur' | 'redact',
    startX: number,
    startY: number,
    endX: number,
    endY: number,
    id: string,
): AnnotationShape {
    const x = Math.min(startX, endX);
    const y = Math.min(startY, endY);
    const w = Math.max(1, Math.abs(endX - startX));
    const h = Math.max(1, Math.abs(endY - startY));
    const rect: [number, number, number, number] = [x, y, w, h];

    if (toolType === 'highlight') {
        return { id, type: 'highlight', rect, color: annotator.color.value, opacity: 0.35 };
    }
    if (toolType === 'blur') {
        return { id, type: 'blur', rect, strength: 24 };
    }
    if (toolType === 'redact') {
        return { id, type: 'redact', rect, color: '#000000' };
    }
    return {
        id,
        type: toolType,
        rect,
        stroke: annotator.color.value,
        strokeWidth: annotator.strokeWidth.value,
        fill: null,
    };
}

function buildShapeBetweenPoints(
    toolType: AnnotationTool,
    x1: number,
    y1: number,
    x2: number,
    y2: number,
    id: string,
): AnnotationShape | null {
    if (toolType === 'arrow') {
        return {
            id,
            type: 'arrow',
            points: [x1, y1, x2, y2],
            stroke: annotator.color.value,
            strokeWidth: annotator.strokeWidth.value,
        };
    }
    if (
        toolType === 'rectangle' ||
        toolType === 'ellipse' ||
        toolType === 'highlight' ||
        toolType === 'blur' ||
        toolType === 'redact'
    ) {
        return buildBoxShape(toolType, x1, y1, x2, y2, id);
    }
    return null;
}

function arrowHeadPoints(points: [number, number, number, number], strokeWidth: number): string {
    const [x1, y1, x2, y2] = points;
    const angle = Math.atan2(y2 - y1, x2 - x1);
    const headLen = Math.max(12, strokeWidth * 3);
    const leftX = Math.round(x2 - headLen * Math.cos(angle - Math.PI / 6));
    const leftY = Math.round(y2 - headLen * Math.sin(angle - Math.PI / 6));
    const rightX = Math.round(x2 - headLen * Math.cos(angle + Math.PI / 6));
    const rightY = Math.round(y2 - headLen * Math.sin(angle + Math.PI / 6));
    return `${x2},${y2} ${leftX},${leftY} ${rightX},${rightY}`;
}

function formatPolylinePoints(points: readonly number[]): string {
    const pairs: string[] = [];
    for (let i = 0; i < points.length; i += 2) {
        pairs.push(`${points[i] ?? 0},${points[i + 1] ?? 0}`);
    }
    return pairs.join(' ');
}

function selectTool(nextTool: AnnotationTool): void {
    annotator.tool.value = nextTool;
    pendingStart.value = null;
    draftShape.value = null;
    pendingTextPos.value = null;
    localAnnouncement.value = `${ANNOTATION_TOOL_LABELS[nextTool]} tool selected.`;
}

function insertCenteredShape(): void {
    if (!isCleanAndReady.value || isSaving.value) {
        return;
    }
    const activeTool = annotator.tool.value;
    if (activeTool === 'pen') {
        return;
    }
    const cx = Math.round(imageWidth.value / 2);
    const cy = Math.round(imageHeight.value / 2);
    if (activeTool === 'text') {
        pendingStart.value = null;
        draftShape.value = null;
        pendingTextPos.value = { x: cx, y: cy };
        pendingTextValue.value = '';
        localAnnouncement.value = 'Enter annotation text and press Add text.';
        return;
    }
    const halfW = Math.max(20, Math.round(imageWidth.value * 0.15));
    const halfH = Math.max(20, Math.round(imageHeight.value * 0.15));
    const x1 = Math.max(0, cx - halfW);
    const y1 = Math.max(0, cy - halfH);
    const x2 = Math.min(imageWidth.value, cx + halfW);
    const y2 = Math.min(imageHeight.value, cy + halfH);
    const created = buildShapeBetweenPoints(activeTool, x1, y1, x2, y2, nextShapeId());
    if (created) {
        annotator.addShape(created);
        localAnnouncement.value = '';
    }
}

function pointerDistance(
    a: { x: number; y: number },
    b: { x: number; y: number },
): number {
    return Math.hypot(b.x - a.x, b.y - a.y);
}

function handleSvgPointerDown(event: PointerEvent): void {
    if (!isCleanAndReady.value || isSaving.value) {
        return;
    }

    activePointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
    if (activePointers.size === 2) {
        const pts = Array.from(activePointers.values());
        if (pts[0] && pts[1]) {
            pinchStartDistance = pointerDistance(pts[0], pts[1]);
            pinchStartZoom = zoom.value;
        }
        draftShape.value = null;
        activeDrawPointerId = null;
        return;
    }

    const pt = pointToImageCoords(event.clientX, event.clientY);
    const activeTool = annotator.tool.value;

    if (activeTool === 'text') {
        pendingStart.value = null;
        draftShape.value = null;
        pendingTextPos.value = pt;
        pendingTextValue.value = '';
        localAnnouncement.value = 'Enter annotation text and press Add text.';
        return;
    }

    activeDrawPointerId = event.pointerId;
    capturePointerSafe(event.pointerId);
    dragOriginClientX = event.clientX;
    dragOriginClientY = event.clientY;
    dragOriginImageX = pt.x;
    dragOriginImageY = pt.y;
    didDragMove = false;

    if (activeTool === 'pen') {
        penPoints = [pt.x, pt.y];
        draftShape.value = {
            id: 'draft',
            type: 'pen',
            points: [...penPoints],
            stroke: annotator.color.value,
            strokeWidth: annotator.strokeWidth.value,
        };
    }
}

function handleSvgPointerMove(event: PointerEvent): void {
    if (activePointers.has(event.pointerId)) {
        activePointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
    }

    if (activePointers.size === 2 && pinchStartDistance !== null && pinchStartDistance > 0) {
        const pts = Array.from(activePointers.values());
        if (pts[0] && pts[1]) {
            const nextDist = pointerDistance(pts[0], pts[1]);
            const nextZoom = pinchStartZoom * (nextDist / pinchStartDistance);
            zoom.value = Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, Number(nextZoom.toFixed(2))));
        }
        return;
    }

    if (activeDrawPointerId !== event.pointerId) {
        return;
    }

    const moveDist = Math.hypot(
        event.clientX - dragOriginClientX,
        event.clientY - dragOriginClientY,
    );
    if (moveDist >= DRAG_THRESHOLD_PX) {
        didDragMove = true;
    }

    const pt = pointToImageCoords(event.clientX, event.clientY);
    const activeTool = annotator.tool.value;

    if (activeTool === 'pen') {
        penPoints.push(pt.x, pt.y);
        draftShape.value = {
            id: 'draft',
            type: 'pen',
            points: [...penPoints],
            stroke: annotator.color.value,
            strokeWidth: annotator.strokeWidth.value,
        };
        return;
    }

    if (didDragMove) {
        draftShape.value = buildShapeBetweenPoints(
            activeTool,
            dragOriginImageX,
            dragOriginImageY,
            pt.x,
            pt.y,
            'draft',
        );
    }
}

function handleSvgPointerUp(event: PointerEvent): void {
    releasePointerSafe(event.pointerId);
    activePointers.delete(event.pointerId);
    if (activePointers.size < 2) {
        pinchStartDistance = null;
    }

    if (activeDrawPointerId !== event.pointerId) {
        return;
    }
    activeDrawPointerId = null;

    const pt = pointToImageCoords(event.clientX, event.clientY);
    const activeTool = annotator.tool.value;

    if (activeTool === 'pen') {
        if (penPoints.length >= 2) {
            annotator.addShape({
                id: nextShapeId(),
                type: 'pen',
                points: [...penPoints],
                stroke: annotator.color.value,
                strokeWidth: annotator.strokeWidth.value,
            });
            localAnnouncement.value = '';
        }
        penPoints = [];
        draftShape.value = null;
        return;
    }

    if (didDragMove) {
        const finalShape = buildShapeBetweenPoints(
            activeTool,
            dragOriginImageX,
            dragOriginImageY,
            pt.x,
            pt.y,
            nextShapeId(),
        );
        draftShape.value = null;
        pendingStart.value = null;
        if (finalShape) {
            annotator.addShape(finalShape);
            localAnnouncement.value = '';
        }
        return;
    }

    // Two-click / single-pointer creation alternative (WCAG 2.2 SC 2.5.7).
    if (pendingStart.value === null) {
        pendingStart.value = pt;
        localAnnouncement.value = `Start point set at ${pt.x}, ${pt.y}. Click or tap the end point.`;
        return;
    }

    const startPt = pendingStart.value;
    pendingStart.value = null;
    draftShape.value = null;

    const created = buildShapeBetweenPoints(
        activeTool,
        startPt.x,
        startPt.y,
        pt.x,
        pt.y,
        nextShapeId(),
    );
    if (created) {
        annotator.addShape(created);
        localAnnouncement.value = '';
    }
}

function handleSvgPointerCancel(event: PointerEvent): void {
    releasePointerSafe(event.pointerId);
    activePointers.delete(event.pointerId);
    if (activePointers.size < 2) {
        pinchStartDistance = null;
    }
    if (activeDrawPointerId === event.pointerId) {
        activeDrawPointerId = null;
        draftShape.value = null;
        penPoints = [];
    }
}

function commitPendingText(): void {
    const pos = pendingTextPos.value;
    const text = pendingTextValue.value.trim();
    if (!pos || text.length === 0) {
        return;
    }
    const fontSize = Math.max(16, Math.min(96, Math.round(imageHeight.value * 0.04)));
    annotator.addShape({
        id: nextShapeId(),
        type: 'text',
        x: pos.x,
        y: pos.y,
        text: text.slice(0, MAX_TEXT_LENGTH),
        fontSize,
        color: annotator.color.value,
        background: annotator.color.value.toLowerCase() === '#ffffff' ? '#111827' : '#ffffff',
    });
    pendingTextPos.value = null;
    pendingTextValue.value = '';
    localAnnouncement.value = '';
}

function cancelPendingPlacement(): void {
    pendingStart.value = null;
    pendingTextPos.value = null;
    pendingTextValue.value = '';
    localAnnouncement.value = 'Placement cancelled.';
}

function startEditingText(shape: AnnotationShape): void {
    if (shape.type !== 'text') {
        return;
    }
    annotator.selectShape(shape.id);
    editingTextId.value = shape.id;
    editingTextValue.value = shape.text;
    void nextTick(() => {
        editTextInputRefs.value?.[0]?.focus();
    });
}

function saveEditedText(): void {
    const id = editingTextId.value;
    const nextText = editingTextValue.value.trim();
    if (!id || nextText.length === 0) {
        return;
    }
    annotator.updateShape(id, { text: nextText.slice(0, MAX_TEXT_LENGTH) });
    editingTextId.value = null;
    editingTextValue.value = '';
    localAnnouncement.value = '';
}

function zoomIn(): void {
    zoom.value = Math.min(MAX_ZOOM, Number((zoom.value + ZOOM_STEP).toFixed(2)));
    localAnnouncement.value = `Zoom ${Math.round(zoom.value * 100)}%.`;
}

function zoomOut(): void {
    zoom.value = Math.max(MIN_ZOOM, Number((zoom.value - ZOOM_STEP).toFixed(2)));
    localAnnouncement.value = `Zoom ${Math.round(zoom.value * 100)}%.`;
}

function zoomFit(): void {
    zoom.value = 1;
    localAnnouncement.value = 'Zoom reset to fit.';
}

function handleDeleteSelected(): void {
    const id = annotator.selectedShapeId.value;
    if (id) {
        annotator.removeShape(id);
        localAnnouncement.value = '';
    }
}

function requestOpen(): void {
    if (triggerDisabled.value) {
        return;
    }
    emit('update:open', true);
}

function requestClose(): void {
    if (annotator.dirty.value) {
        confirmDiscardOpen.value = true;
        return;
    }
    emit('update:open', false);
    emit('cancel');
}

function handleDialogOpenChange(nextOpen: boolean): void {
    if (nextOpen) {
        emit('update:open', true);
        return;
    }
    requestClose();
}

function handleDiscardConfirmed(): void {
    confirmDiscardOpen.value = false;
    annotator.reset(props.initialLayer);
    emit('update:open', false);
    emit('cancel');
}

function handleDiscardCancelled(): void {
    confirmDiscardOpen.value = false;
}

function handleSave(): void {
    if (!isCleanAndReady.value || isSaving.value) {
        return;
    }
    const shapeCount = annotator.layer.value.shapes.length;
    if (required.value && shapeCount === 0) {
        saveError.value = 'Please add at least one annotation before saving.';
        localAnnouncement.value = saveError.value;
        return;
    }
    saveError.value = null;
    isSaving.value = true;

    const layer = shapeCount === 0 ? null : cloneAnnotationLayer(annotator.layer.value);
    const payload: AnnotationSavePayload = {
        token: props.token,
        annotation: layer,
    };

    emit('save', payload);
    emit('annotation-saved', {
        path: props.fieldPath,
        token: props.token,
        layerHash: null,
    });
    isSaving.value = false;
    emit('update:open', false);
}

function handleEscapeOrOutside(event: Event): void {
    if (annotator.dirty.value) {
        event.preventDefault();
        confirmDiscardOpen.value = true;
    }
}

function handleStrokeWidthChange(event: Event): void {
    const target = event.target as HTMLSelectElement | null;
    const parsed = Number(target?.value);
    if (Number.isFinite(parsed) && parsed >= 1 && parsed <= 128) {
        annotator.strokeWidth.value = Math.round(parsed);
    }
}

function handleColorChange(value: unknown): void {
    if (typeof value === 'string' && value.length > 0) {
        annotator.color.value = value;
    }
}
</script>

<template>
    <div :class="props.hideTrigger ? 'contents' : 'inline-flex'">
        <button
            v-if="!props.hideTrigger"
            type="button"
            data-slot="annotator-trigger"
            :disabled="triggerDisabled"
            :aria-disabled="triggerDisabled ? 'true' : undefined"
            :class="
                cn(
                    'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-3 py-1.5 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-60',
                    ACTION_VARIANT_CLASSES.outline,
                )
            "
            @click="requestOpen"
        >
            {{ triggerLabel }}
        </button>

        <DialogRoot :open="isOpen" @update:open="handleDialogOpenChange">
            <DialogPortal>
                <DialogOverlay
                    :style="overlayStyle"
                    class="fixed inset-0 bg-black/70"
                />
                <DialogContent
                    data-slot="annotator"
                    :data-state="editorState"
                    :aria-labelledby="titleId"
                    :style="contentStyle"
                    class="fixed inset-2 flex flex-col overflow-hidden rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface text-fb-foreground shadow-2xl focus:outline-none sm:inset-4"
                    @escape-key-down="handleEscapeOrOutside"
                    @pointer-down-outside="handleEscapeOrOutside"
                >
                    <header class="flex shrink-0 flex-wrap items-center justify-between gap-3 border-b border-fb-border-subtle px-4 py-3">
                        <div class="min-w-0">
                            <DialogTitle :id="titleId" class="truncate text-base font-semibold text-fb-foreground">
                                Annotate {{ props.filename }}
                            </DialogTitle>
                            <DialogDescription class="text-xs text-fb-muted">
                                Click twice or drag to place shapes. For pen freehand alternatives, use arrow, rectangle, and text tools.
                            </DialogDescription>
                        </div>

                        <div class="flex items-center gap-2">
                            <button
                                type="button"
                                :class="
                                    cn(
                                        'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-3 py-1.5 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                                        ACTION_VARIANT_CLASSES.outline,
                                    )
                                "
                                @click="requestClose"
                            >
                                Cancel
                            </button>
                            <button
                                type="button"
                                :disabled="isSaving"
                                :class="
                                    cn(
                                        'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-1.5 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                                        ACTION_VARIANT_CLASSES.primary,
                                    )
                                "
                                @click="handleSave"
                            >
                                Save
                            </button>
                        </div>
                    </header>

                    <div class="sr-only" role="status" aria-live="polite" aria-atomic="true">
                        {{ liveAnnouncement }}
                    </div>

                    <div
                        v-if="saveError"
                        role="alert"
                        class="mx-4 mt-2 rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/10 px-3 py-2 text-sm text-fb-danger"
                    >
                        {{ saveError }}
                    </div>

                    <ToolbarRoot
                        aria-label="Annotation tools"
                        class="flex shrink-0 flex-wrap items-center gap-2 border-b border-fb-border-subtle bg-fb-surface-muted px-4 py-2"
                    >
                        <ToolbarButton
                            v-for="toolName in enabledTools"
                            :key="toolName"
                            type="button"
                            :aria-pressed="annotator.tool.value === toolName"
                            :class="
                                cn(
                                    'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] border px-2.5 py-1 text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                                    annotator.tool.value === toolName
                                        ? 'border-fb-primary bg-fb-primary text-fb-primary-foreground'
                                        : 'border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted',
                                )
                            "
                            @click="selectTool(toolName)"
                        >
                            {{ ANNOTATION_TOOL_LABELS[toolName] }}
                        </ToolbarButton>

                        <ToolbarButton
                            v-if="annotator.tool.value !== 'pen'"
                            type="button"
                            data-slot="annotator-insert-centered"
                            :disabled="!isCleanAndReady || isSaving"
                            class="fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1 text-xs font-medium text-fb-foreground disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            @click="insertCenteredShape"
                        >
                            Insert {{ ANNOTATION_TOOL_LABELS[annotator.tool.value] }}
                        </ToolbarButton>

                        <ToolbarSeparator class="mx-1 h-6 w-px bg-fb-border-subtle" />

                        <RadioGroupRoot
                            :model-value="annotator.color.value"
                            orientation="horizontal"
                            aria-label="Annotation color"
                            class="flex items-center gap-1"
                            @update:model-value="handleColorChange"
                        >
                            <RadioGroupItem
                                v-for="hex in palette"
                                :key="hex"
                                :value="hex"
                                :aria-label="getColorLabel(hex)"
                                :style="{ backgroundColor: hex }"
                                class="size-6 rounded-full border border-fb-border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-1 data-[state=checked]:ring-2 data-[state=checked]:ring-fb-primary"
                            />
                        </RadioGroupRoot>

                        <ToolbarSeparator class="mx-1 h-6 w-px bg-fb-border-subtle" />

                        <div class="flex items-center gap-1.5">
                            <label :for="strokeWidthId" class="text-xs text-fb-muted">
                                Width
                            </label>
                            <select
                                :id="strokeWidthId"
                                :value="annotator.strokeWidth.value"
                                class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2 py-1 text-xs text-fb-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-fb-ring"
                                @change="handleStrokeWidthChange"
                            >
                                <option :value="2">2 px</option>
                                <option :value="4">4 px</option>
                                <option :value="6">6 px</option>
                                <option :value="10">10 px</option>
                                <option :value="16">16 px</option>
                                <option :value="24">24 px</option>
                            </select>
                        </div>

                        <ToolbarSeparator class="mx-1 h-6 w-px bg-fb-border-subtle" />

                        <ToolbarButton
                            type="button"
                            :disabled="!annotator.canUndo.value"
                            class="fb-touch-target rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1 text-xs font-medium text-fb-foreground disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            @click="annotator.undo()"
                        >
                            Undo
                        </ToolbarButton>
                        <ToolbarButton
                            type="button"
                            :disabled="!annotator.canRedo.value"
                            class="fb-touch-target rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1 text-xs font-medium text-fb-foreground disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            @click="annotator.redo()"
                        >
                            Redo
                        </ToolbarButton>
                        <ToolbarButton
                            type="button"
                            :disabled="annotator.selectedShapeId.value === null"
                            class="fb-touch-target rounded-[var(--radius-fb-input)] border border-fb-danger/50 bg-fb-surface px-2.5 py-1 text-xs font-medium text-fb-danger disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            @click="handleDeleteSelected"
                        >
                            Delete selected
                        </ToolbarButton>

                        <ToolbarSeparator class="mx-1 h-6 w-px bg-fb-border-subtle" />

                        <ToolbarButton
                            type="button"
                            class="fb-touch-target rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2 py-1 text-xs font-medium text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            @click="zoomOut"
                        >
                            Zoom out
                        </ToolbarButton>
                        <span class="min-w-12 text-center text-xs tabular-nums text-fb-muted">
                            {{ Math.round(zoom * 100) }}%
                        </span>
                        <ToolbarButton
                            type="button"
                            class="fb-touch-target rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2 py-1 text-xs font-medium text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            @click="zoomIn"
                        >
                            Zoom in
                        </ToolbarButton>
                        <ToolbarButton
                            type="button"
                            class="fb-touch-target rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2 py-1 text-xs font-medium text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            @click="zoomFit"
                        >
                            Fit
                        </ToolbarButton>
                    </ToolbarRoot>

                    <div class="flex min-h-0 flex-1 flex-col lg:flex-row">
                        <div class="relative flex min-h-64 flex-1 items-center justify-center overflow-auto bg-black/90 p-4">
                            <div
                                v-if="pendingStart"
                                class="absolute start-4 top-4 z-10 flex items-center gap-2 rounded-[var(--radius-fb-input)] bg-fb-surface px-3 py-1.5 text-xs text-fb-foreground shadow"
                            >
                                <span>Start point set. Click or tap the end point.</span>
                                <button
                                    type="button"
                                    class="fb-touch-target rounded px-1.5 py-0.5 underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                    @click="cancelPendingPlacement"
                                >
                                    Cancel placement
                                </button>
                            </div>

                            <div
                                v-if="pendingTextPos"
                                class="absolute start-4 top-4 z-10 flex flex-wrap items-center gap-2 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface p-2 text-xs shadow"
                            >
                                <label :for="textInputId" class="font-medium text-fb-foreground">
                                    Text
                                </label>
                                <input
                                    :id="textInputId"
                                    ref="textInputEl"
                                    v-model="pendingTextValue"
                                    dir="auto"
                                    :maxlength="MAX_TEXT_LENGTH"
                                    type="text"
                                    class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2 py-1 text-sm text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                />
                                <button
                                    type="button"
                                    :class="
                                        cn(
                                            'fb-touch-target rounded-[var(--radius-fb-input)] px-2.5 py-1 font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                                            ACTION_VARIANT_CLASSES.primary,
                                        )
                                    "
                                    @click="commitPendingText"
                                >
                                    Add text
                                </button>
                                <button
                                    type="button"
                                    class="fb-touch-target rounded-[var(--radius-fb-input)] px-2 py-1 text-fb-muted underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                    @click="cancelPendingPlacement"
                                >
                                    Cancel
                                </button>
                            </div>

                            <div
                                class="relative inline-block origin-center"
                                :style="{ transform: `scale(${zoom})` }"
                            >
                                <img
                                    v-if="props.imageSrc"
                                    :src="props.imageSrc"
                                    :alt="props.filename"
                                    style="image-orientation: from-image"
                                    class="block max-h-[65vh] max-w-full select-none object-contain"
                                    draggable="false"
                                />
                                <svg
                                    ref="overlaySvg"
                                    :viewBox="`0 0 ${imageWidth} ${imageHeight}`"
                                    class="absolute inset-0 h-full w-full touch-none select-none"
                                    role="img"
                                    :aria-label="`Annotation canvas for ${props.filename}`"
                                    @pointerdown="handleSvgPointerDown"
                                    @pointermove="handleSvgPointerMove"
                                    @pointerup="handleSvgPointerUp"
                                    @pointercancel="handleSvgPointerCancel"
                                >
                                    <g
                                        v-for="shape in annotator.layer.value.shapes"
                                        :key="shape.id"
                                        :data-form-annotation-shape="shape.id"
                                        @click.stop="annotator.selectShape(shape.id)"
                                    >
                                        <polyline
                                            v-if="shape.type === 'pen'"
                                            :points="formatPolylinePoints(shape.points)"
                                            fill="none"
                                            :stroke="shape.stroke"
                                            :stroke-width="shape.strokeWidth"
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                        />
                                        <g v-else-if="shape.type === 'arrow'">
                                            <line
                                                :x1="shape.points[0]"
                                                :y1="shape.points[1]"
                                                :x2="shape.points[2]"
                                                :y2="shape.points[3]"
                                                :stroke="shape.stroke"
                                                :stroke-width="shape.strokeWidth"
                                                stroke-linecap="round"
                                            />
                                            <polygon
                                                :points="arrowHeadPoints(shape.points, shape.strokeWidth)"
                                                :fill="shape.stroke"
                                            />
                                        </g>
                                        <rect
                                            v-else-if="shape.type === 'rectangle'"
                                            :x="shape.rect[0]"
                                            :y="shape.rect[1]"
                                            :width="shape.rect[2]"
                                            :height="shape.rect[3]"
                                            :stroke="shape.stroke"
                                            :stroke-width="shape.strokeWidth"
                                            :fill="shape.fill ?? 'none'"
                                        />
                                        <ellipse
                                            v-else-if="shape.type === 'ellipse'"
                                            :cx="shape.rect[0] + shape.rect[2] / 2"
                                            :cy="shape.rect[1] + shape.rect[3] / 2"
                                            :rx="shape.rect[2] / 2"
                                            :ry="shape.rect[3] / 2"
                                            :stroke="shape.stroke"
                                            :stroke-width="shape.strokeWidth"
                                            :fill="shape.fill ?? 'none'"
                                        />
                                        <rect
                                            v-else-if="shape.type === 'highlight'"
                                            :x="shape.rect[0]"
                                            :y="shape.rect[1]"
                                            :width="shape.rect[2]"
                                            :height="shape.rect[3]"
                                            :fill="shape.color"
                                            :fill-opacity="shape.opacity"
                                        />
                                        <rect
                                            v-else-if="shape.type === 'blur'"
                                            :x="shape.rect[0]"
                                            :y="shape.rect[1]"
                                            :width="shape.rect[2]"
                                            :height="shape.rect[3]"
                                            fill="rgba(128,128,128,0.75)"
                                            stroke="#ffffff"
                                            stroke-dasharray="8 6"
                                            stroke-width="2"
                                        />
                                        <rect
                                            v-else-if="shape.type === 'redact'"
                                            :x="shape.rect[0]"
                                            :y="shape.rect[1]"
                                            :width="shape.rect[2]"
                                            :height="shape.rect[3]"
                                            :fill="shape.color"
                                        />
                                        <g v-else-if="shape.type === 'text'">
                                            <text
                                                :x="shape.x"
                                                :y="shape.y + shape.fontSize"
                                                :font-size="shape.fontSize"
                                                :fill="shape.color"
                                                font-weight="600"
                                            >{{ shape.text }}</text>
                                        </g>
                                    </g>

                                    <g v-if="draftShape" pointer-events="none" opacity="0.8">
                                        <polyline
                                            v-if="draftShape.type === 'pen'"
                                            :points="formatPolylinePoints(draftShape.points)"
                                            fill="none"
                                            :stroke="draftShape.stroke"
                                            :stroke-width="draftShape.strokeWidth"
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                        />
                                        <line
                                            v-else-if="draftShape.type === 'arrow'"
                                            :x1="draftShape.points[0]"
                                            :y1="draftShape.points[1]"
                                            :x2="draftShape.points[2]"
                                            :y2="draftShape.points[3]"
                                            :stroke="draftShape.stroke"
                                            :stroke-width="draftShape.strokeWidth"
                                        />
                                        <rect
                                            v-else-if="
                                                draftShape.type === 'rectangle' ||
                                                draftShape.type === 'highlight' ||
                                                draftShape.type === 'blur' ||
                                                draftShape.type === 'redact'
                                            "
                                            :x="draftShape.rect[0]"
                                            :y="draftShape.rect[1]"
                                            :width="draftShape.rect[2]"
                                            :height="draftShape.rect[3]"
                                            fill="rgba(37,99,235,0.18)"
                                            stroke="#2563eb"
                                            stroke-width="3"
                                        />
                                        <ellipse
                                            v-else-if="draftShape.type === 'ellipse'"
                                            :cx="draftShape.rect[0] + draftShape.rect[2] / 2"
                                            :cy="draftShape.rect[1] + draftShape.rect[3] / 2"
                                            :rx="draftShape.rect[2] / 2"
                                            :ry="draftShape.rect[3] / 2"
                                            fill="rgba(37,99,235,0.18)"
                                            stroke="#2563eb"
                                            stroke-width="3"
                                        />
                                    </g>

                                    <circle
                                        v-if="pendingStart"
                                        :cx="pendingStart.x"
                                        :cy="pendingStart.y"
                                        r="8"
                                        fill="var(--color-fb-primary)"
                                        stroke="#ffffff"
                                        stroke-width="3"
                                        pointer-events="none"
                                    />

                                    <g v-if="selectedShapeBounds" pointer-events="none">
                                        <rect
                                            :x="selectedShapeBounds.x"
                                            :y="selectedShapeBounds.y"
                                            :width="selectedShapeBounds.width"
                                            :height="selectedShapeBounds.height"
                                            fill="none"
                                            stroke="#ffffff"
                                            stroke-width="4"
                                        />
                                        <rect
                                            :x="selectedShapeBounds.x"
                                            :y="selectedShapeBounds.y"
                                            :width="selectedShapeBounds.width"
                                            :height="selectedShapeBounds.height"
                                            fill="none"
                                            stroke="var(--color-fb-primary)"
                                            stroke-width="2"
                                        />
                                    </g>
                                </svg>
                            </div>
                        </div>

                        <aside
                            aria-label="Shapes"
                            class="flex w-full shrink-0 flex-col border-t border-fb-border-subtle bg-fb-surface lg:w-72 lg:border-s lg:border-t-0"
                        >
                            <div class="border-b border-fb-border-subtle px-4 py-2.5">
                                <h2 class="text-sm font-semibold text-fb-foreground">
                                    Shapes ({{ annotator.layer.value.shapes.length }})
                                </h2>
                                <p v-if="hasRedactionTool" class="mt-0.5 text-xs text-fb-muted">
                                    Original file will be removed when blur or redact is applied.
                                </p>
                            </div>

                            <div class="flex-1 overflow-y-auto p-3">
                                <p
                                    v-if="annotator.layer.value.shapes.length === 0"
                                    class="text-xs text-fb-muted"
                                >
                                    No annotations yet.
                                </p>
                                <ul v-else class="space-y-2">
                                    <li
                                        v-for="(shape, idx) in annotator.layer.value.shapes"
                                        :key="shape.id"
                                        :class="
                                            cn(
                                                'rounded-[var(--radius-fb-input)] border p-2 text-xs',
                                                annotator.selectedShapeId.value === shape.id
                                                    ? 'border-fb-primary bg-fb-surface-muted'
                                                    : 'border-fb-border-subtle bg-fb-surface',
                                            )
                                        "
                                    >
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="truncate font-medium text-fb-foreground">
                                                {{ describeAnnotationShape(shape, idx) }}
                                            </span>
                                            <div class="flex shrink-0 items-center gap-1">
                                                <button
                                                    type="button"
                                                    :aria-label="`Select ${describeAnnotationShape(shape, idx)}`"
                                                    class="fb-touch-target rounded px-1.5 py-0.5 text-fb-primary underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                                    @click="annotator.selectShape(shape.id)"
                                                >
                                                    Select
                                                </button>
                                                <button
                                                    v-if="shape.type === 'text'"
                                                    type="button"
                                                    :aria-label="`Edit text for ${describeAnnotationShape(shape, idx)}`"
                                                    class="fb-touch-target rounded px-1.5 py-0.5 text-fb-foreground underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                                    @click="startEditingText(shape)"
                                                >
                                                    Edit text
                                                </button>
                                                <button
                                                    type="button"
                                                    :aria-label="`Delete ${describeAnnotationShape(shape, idx)}`"
                                                    class="fb-touch-target rounded px-1.5 py-0.5 text-fb-danger underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                                    @click="annotator.removeShape(shape.id)"
                                                >
                                                    Delete
                                                </button>
                                            </div>
                                        </div>

                                        <div
                                            v-if="editingTextId === shape.id && shape.type === 'text'"
                                            class="mt-2 flex items-center gap-1"
                                        >
                                            <label :for="editTextInputId" class="sr-only">
                                                Edit text
                                            </label>
                                            <input
                                                :id="editTextInputId"
                                                ref="editTextInputEl"
                                                v-model="editingTextValue"
                                                dir="auto"
                                                :maxlength="MAX_TEXT_LENGTH"
                                                type="text"
                                                class="min-w-0 flex-1 rounded border border-fb-border bg-fb-surface px-2 py-1 text-xs text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                            />
                                            <button
                                                type="button"
                                                class="fb-touch-target rounded bg-fb-primary px-2 py-1 text-xs text-fb-primary-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                                @click="saveEditedText"
                                            >
                                                Apply
                                            </button>
                                        </div>
                                    </li>
                                </ul>
                            </div>

                            <div
                                v-if="selectedShape"
                                class="space-y-2 border-t border-fb-border-subtle bg-fb-surface-muted p-3"
                            >
                                <p class="text-xs font-medium text-fb-foreground">
                                    Position & size
                                </p>
                                <div class="flex flex-wrap gap-1">
                                    <button
                                        type="button"
                                        aria-label="Nudge up"
                                        class="fb-touch-target rounded border border-fb-border bg-fb-surface px-2 py-1 text-xs text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                        @click="annotator.nudgeSelected('up')"
                                    >
                                        ↑ Up
                                    </button>
                                    <button
                                        type="button"
                                        aria-label="Nudge down"
                                        class="fb-touch-target rounded border border-fb-border bg-fb-surface px-2 py-1 text-xs text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                        @click="annotator.nudgeSelected('down')"
                                    >
                                        ↓ Down
                                    </button>
                                    <button
                                        type="button"
                                        aria-label="Nudge left"
                                        class="fb-touch-target rounded border border-fb-border bg-fb-surface px-2 py-1 text-xs text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                        @click="annotator.nudgeSelected('left')"
                                    >
                                        ← Left
                                    </button>
                                    <button
                                        type="button"
                                        aria-label="Nudge right"
                                        class="fb-touch-target rounded border border-fb-border bg-fb-surface px-2 py-1 text-xs text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                        @click="annotator.nudgeSelected('right')"
                                    >
                                        → Right
                                    </button>
                                </div>
                                <div class="flex gap-1">
                                    <button
                                        type="button"
                                        class="fb-touch-target rounded border border-fb-border bg-fb-surface px-2.5 py-1 text-xs text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                        @click="annotator.resizeSelected('grow')"
                                    >
                                        Grow
                                    </button>
                                    <button
                                        type="button"
                                        class="fb-touch-target rounded border border-fb-border bg-fb-surface px-2.5 py-1 text-xs text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                        @click="annotator.resizeSelected('shrink')"
                                    >
                                        Shrink
                                    </button>
                                </div>
                            </div>
                        </aside>
                    </div>
                </DialogContent>
            </DialogPortal>
        </DialogRoot>

        <ConfirmModal
            :open="confirmDiscardOpen"
            title="Discard annotations?"
            description="You have unsaved annotation changes. Discard them and close the editor?"
            confirm-label="Discard"
            cancel-label="Keep editing"
            destructive
            @update:open="confirmDiscardOpen = $event"
            @confirm="handleDiscardConfirmed"
            @cancel="handleDiscardCancelled"
        />
    </div>
</template>

import {
    computed,
    readonly,
    shallowRef,
    toValue,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';

export type AnnotationTool =
    | 'pen'
    | 'arrow'
    | 'rectangle'
    | 'ellipse'
    | 'text'
    | 'highlight'
    | 'blur'
    | 'redact';

export type AnnotationShape =
    | { id: string; type: 'pen'; points: number[]; stroke: string; strokeWidth: number }
    | {
          id: string;
          type: 'arrow';
          points: [number, number, number, number];
          stroke: string;
          strokeWidth: number;
      }
    | {
          id: string;
          type: 'rectangle' | 'ellipse';
          rect: [number, number, number, number];
          stroke: string;
          strokeWidth: number;
          fill?: string | null;
      }
    | {
          id: string;
          type: 'text';
          x: number;
          y: number;
          text: string;
          fontSize: number;
          color: string;
          background?: string | null;
      }
    | {
          id: string;
          type: 'highlight';
          rect: [number, number, number, number];
          color: string;
          opacity: number;
      }
    | { id: string; type: 'blur'; rect: [number, number, number, number]; strength: number }
    | { id: string; type: 'redact'; rect: [number, number, number, number]; color: string };

export interface ImageAnnotationMeta {
    width: number;
    height: number;
    sha256: string;
}

export interface AnnotationLayer {
    version: 1;
    image: ImageAnnotationMeta;
    shapes: AnnotationShape[];
}

export interface AnnotatedImageWire {
    token: string;
    annotation: AnnotationLayer | null;
}

export interface AnnotatableSchema {
    tools: readonly AnnotationTool[];
    colors: readonly string[];
    required: boolean;
    redactOriginal: boolean;
    maxShapes: number;
}

export type NudgeDirection = 'up' | 'down' | 'left' | 'right';
export type ResizeAction = 'grow' | 'shrink';

export interface UseImageAnnotatorOptions {
    imageMeta?: MaybeRefOrGetter<ImageAnnotationMeta | null | undefined>;
    tools?: readonly AnnotationTool[];
    colors?: readonly string[];
    maxShapes?: number;
    defaultStrokeWidth?: number;
    maxHistory?: number;
}

export interface UseImageAnnotatorReturn {
    layer: Readonly<Ref<AnnotationLayer>>;
    tool: Ref<AnnotationTool>;
    color: Ref<string>;
    strokeWidth: Ref<number>;
    selectedShapeId: Readonly<Ref<string | null>>;
    dirty: Readonly<Ref<boolean>>;
    announcement: Readonly<Ref<string>>;
    canUndo: ComputedRef<boolean>;
    canRedo: ComputedRef<boolean>;
    historyLength: ComputedRef<number>;
    selectShape: (id: string | null) => void;
    addShape: (shape: AnnotationShape) => boolean;
    updateShape: (id: string, patch: Partial<AnnotationShape>) => boolean;
    removeShape: (id: string) => boolean;
    nudgeSelected: (direction: NudgeDirection, stepFraction?: number) => boolean;
    resizeSelected: (action: ResizeAction, scaleFactor?: number) => boolean;
    undo: () => boolean;
    redo: () => boolean;
    reset: (nextInitial?: AnnotationLayer | null) => void;
    exportPreview: () => Promise<Blob | null>;
}

export const MAX_HISTORY_SIZE = 100;
export const DEFAULT_MAX_SHAPES = 200;
export const HARD_MAX_SHAPES = 500;
export const MAX_PEN_POINTS = 10_000;
export const MAX_TEXT_LENGTH = 200;
export const MAX_PREVIEW_SIDE = 4096;
export const DEFAULT_NUDGE_FRACTION = 0.01;
export const DEFAULT_RESIZE_FACTOR = 1.15;

export const DEFAULT_ANNOTATION_TOOLS: readonly AnnotationTool[] = [
    'pen',
    'arrow',
    'rectangle',
    'ellipse',
    'text',
    'highlight',
    'blur',
];

export const DEFAULT_ANNOTATION_COLORS: readonly string[] = [
    '#e11d48',
    '#f59e0b',
    '#16a34a',
    '#2563eb',
    '#111827',
    '#ffffff',
    '#000000',
];

export const ANNOTATION_TOOL_LABELS: Record<AnnotationTool, string> = {
    pen: 'Pen',
    arrow: 'Arrow',
    rectangle: 'Rectangle',
    ellipse: 'Ellipse',
    text: 'Text',
    highlight: 'Highlight',
    blur: 'Blur',
    redact: 'Redact',
};

export const ANNOTATION_COLOR_LABELS: Record<string, string> = {
    '#e11d48': 'Red',
    '#f59e0b': 'Amber',
    '#16a34a': 'Green',
    '#2563eb': 'Blue',
    '#111827': 'Charcoal',
    '#ffffff': 'White',
    '#000000': 'Black',
};

const CONTROL_CHAR_RE = /[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/g;

function clamp(value: number, min: number, max: number): number {
    return Math.max(min, Math.min(max, value));
}

function clampInt(value: number, min: number, max: number): number {
    if (!Number.isFinite(value)) {
        return min;
    }
    return clamp(Math.round(value), min, max);
}

export function getColorLabel(hex: string): string {
    return ANNOTATION_COLOR_LABELS[hex.toLowerCase()] ?? hex;
}

export function countAnnotationsLabel(count: number): string {
    return count === 1 ? '1 annotation' : `${count} annotations`;
}

export function describeAnnotationShape(shape: AnnotationShape, index: number): string {
    const label = ANNOTATION_TOOL_LABELS[shape.type];
    if (shape.type === 'text') {
        const snippet = shape.text.trim();
        return snippet.length > 0 ? `${label}: ${snippet}` : `${label} ${index + 1}`;
    }
    return `${label} ${index + 1}`;
}

export function cloneShape(shape: AnnotationShape): AnnotationShape {
    switch (shape.type) {
        case 'pen':
            return { ...shape, points: [...shape.points] };
        case 'arrow':
            return { ...shape, points: [shape.points[0], shape.points[1], shape.points[2], shape.points[3]] };
        case 'rectangle':
        case 'ellipse':
            return { ...shape, rect: [shape.rect[0], shape.rect[1], shape.rect[2], shape.rect[3]] };
        case 'highlight':
            return { ...shape, rect: [shape.rect[0], shape.rect[1], shape.rect[2], shape.rect[3]] };
        case 'blur':
            return { ...shape, rect: [shape.rect[0], shape.rect[1], shape.rect[2], shape.rect[3]] };
        case 'redact':
            return { ...shape, rect: [shape.rect[0], shape.rect[1], shape.rect[2], shape.rect[3]] };
        case 'text':
            return { ...shape };
    }
}

export function cloneAnnotationLayer(layer: AnnotationLayer): AnnotationLayer {
    return {
        version: 1,
        image: {
            width: layer.image.width,
            height: layer.image.height,
            sha256: layer.image.sha256,
        },
        shapes: layer.shapes.map(cloneShape),
    };
}

/**
 * Clamps shape coordinates to oriented original image pixel bounds, rounds to integers,
 * strips control characters from text, and drops empty-area shapes.
 */
export function clampShapeToBounds(
    shape: AnnotationShape,
    imageWidth: number,
    imageHeight: number,
): AnnotationShape | null {
    const w = Math.max(1, Math.round(imageWidth));
    const h = Math.max(1, Math.round(imageHeight));

    switch (shape.type) {
        case 'rectangle':
        case 'ellipse':
        case 'highlight':
        case 'blur':
        case 'redact': {
            const x1 = clampInt(shape.rect[0], 0, w);
            const y1 = clampInt(shape.rect[1], 0, h);
            const x2 = clampInt(shape.rect[0] + shape.rect[2], 0, w);
            const y2 = clampInt(shape.rect[1] + shape.rect[3], 0, h);
            const rx = Math.min(x1, x2);
            const ry = Math.min(y1, y2);
            const rw = Math.abs(x2 - x1);
            const rh = Math.abs(y2 - y1);
            if (rw <= 0 || rh <= 0) {
                return null;
            }
            if (shape.type === 'highlight') {
                return {
                    ...shape,
                    rect: [rx, ry, rw, rh],
                    opacity: clamp(shape.opacity, 0.1, 0.8),
                };
            }
            if (shape.type === 'blur') {
                return {
                    ...shape,
                    rect: [rx, ry, rw, rh],
                    strength: clampInt(shape.strength, 4, 64),
                };
            }
            if (shape.type === 'redact') {
                return { ...shape, rect: [rx, ry, rw, rh] };
            }
            return {
                ...shape,
                rect: [rx, ry, rw, rh],
                strokeWidth: clampInt(shape.strokeWidth, 1, 128),
            };
        }
        case 'arrow': {
            return {
                ...shape,
                points: [
                    clampInt(shape.points[0], 0, w),
                    clampInt(shape.points[1], 0, h),
                    clampInt(shape.points[2], 0, w),
                    clampInt(shape.points[3], 0, h),
                ],
                strokeWidth: clampInt(shape.strokeWidth, 1, 128),
            };
        }
        case 'pen': {
            if (shape.points.length < 2 || shape.points.length % 2 !== 0) {
                return null;
            }
            const capped = shape.points.slice(0, MAX_PEN_POINTS);
            const clamped: number[] = [];
            for (let i = 0; i < capped.length; i += 2) {
                clamped.push(clampInt(capped[i] ?? 0, 0, w));
                clamped.push(clampInt(capped[i + 1] ?? 0, 0, h));
            }
            return {
                ...shape,
                points: clamped,
                strokeWidth: clampInt(shape.strokeWidth, 1, 128),
            };
        }
        case 'text': {
            const cleaned = shape.text.replace(CONTROL_CHAR_RE, '').slice(0, MAX_TEXT_LENGTH);
            return {
                ...shape,
                x: clampInt(shape.x, 0, w),
                y: clampInt(shape.y, 0, h),
                text: cleaned,
                fontSize: clampInt(shape.fontSize, 8, 512),
            };
        }
    }
}

export function translateShape(
    shape: AnnotationShape,
    dx: number,
    dy: number,
    imageWidth: number,
    imageHeight: number,
): AnnotationShape | null {
    const w = Math.max(1, Math.round(imageWidth));
    const h = Math.max(1, Math.round(imageHeight));

    switch (shape.type) {
        case 'rectangle':
        case 'ellipse':
        case 'highlight':
        case 'blur':
        case 'redact': {
            const [, , rw, rh] = shape.rect;
            const nx = clampInt(shape.rect[0] + dx, 0, Math.max(0, w - rw));
            const ny = clampInt(shape.rect[1] + dy, 0, Math.max(0, h - rh));
            return {
                ...shape,
                rect: [nx, ny, rw, rh],
            };
        }
        case 'arrow': {
            const minX = Math.min(shape.points[0], shape.points[2]);
            const maxX = Math.max(shape.points[0], shape.points[2]);
            const minY = Math.min(shape.points[1], shape.points[3]);
            const maxY = Math.max(shape.points[1], shape.points[3]);
            const effDx = clamp(dx, -minX, w - maxX);
            const effDy = clamp(dy, -minY, h - maxY);
            return {
                ...shape,
                points: [
                    clampInt(shape.points[0] + effDx, 0, w),
                    clampInt(shape.points[1] + effDy, 0, h),
                    clampInt(shape.points[2] + effDx, 0, w),
                    clampInt(shape.points[3] + effDy, 0, h),
                ],
            };
        }
        case 'pen': {
            let minX = Infinity;
            let maxX = -Infinity;
            let minY = Infinity;
            let maxY = -Infinity;
            for (let i = 0; i < shape.points.length; i += 2) {
                const px = shape.points[i] ?? 0;
                const py = shape.points[i + 1] ?? 0;
                minX = Math.min(minX, px);
                maxX = Math.max(maxX, px);
                minY = Math.min(minY, py);
                maxY = Math.max(maxY, py);
            }
            const effDx = clamp(dx, -minX, w - maxX);
            const effDy = clamp(dy, -minY, h - maxY);
            const moved: number[] = [];
            for (let i = 0; i < shape.points.length; i += 2) {
                moved.push(clampInt((shape.points[i] ?? 0) + effDx, 0, w));
                moved.push(clampInt((shape.points[i + 1] ?? 0) + effDy, 0, h));
            }
            return { ...shape, points: moved };
        }
        case 'text': {
            return {
                ...shape,
                x: clampInt(shape.x + dx, 0, w),
                y: clampInt(shape.y + dy, 0, h),
            };
        }
    }
}

export function scaleShape(
    shape: AnnotationShape,
    factor: number,
    imageWidth: number,
    imageHeight: number,
): AnnotationShape | null {
    const safeFactor = Number.isFinite(factor) && factor > 0 ? factor : 1;
    switch (shape.type) {
        case 'rectangle':
        case 'ellipse':
        case 'highlight':
        case 'blur':
        case 'redact': {
            const [rx, ry, rw, rh] = shape.rect;
            const cx = rx + rw / 2;
            const cy = ry + rh / 2;
            const nw = Math.max(4, Math.round(rw * safeFactor));
            const nh = Math.max(4, Math.round(rh * safeFactor));
            return clampShapeToBounds(
                {
                    ...shape,
                    rect: [cx - nw / 2, cy - nh / 2, nw, nh],
                },
                imageWidth,
                imageHeight,
            );
        }
        case 'arrow': {
            const [x1, y1, x2, y2] = shape.points;
            const cx = (x1 + x2) / 2;
            const cy = (y1 + y2) / 2;
            return clampShapeToBounds(
                {
                    ...shape,
                    points: [
                        cx + (x1 - cx) * safeFactor,
                        cy + (y1 - cy) * safeFactor,
                        cx + (x2 - cx) * safeFactor,
                        cy + (y2 - cy) * safeFactor,
                    ],
                },
                imageWidth,
                imageHeight,
            );
        }
        case 'text': {
            return clampShapeToBounds(
                {
                    ...shape,
                    fontSize: clampInt(shape.fontSize * safeFactor, 8, 512),
                },
                imageWidth,
                imageHeight,
            );
        }
        case 'pen': {
            return clampShapeToBounds(
                {
                    ...shape,
                    strokeWidth: clampInt(shape.strokeWidth * safeFactor, 1, 128),
                },
                imageWidth,
                imageHeight,
            );
        }
    }
}

function buildInitialLayer(
    initialLayer: AnnotationLayer | null | undefined,
    meta: ImageAnnotationMeta | null | undefined,
): AnnotationLayer {
    if (initialLayer) {
        return cloneAnnotationLayer(initialLayer);
    }
    return {
        version: 1,
        image: {
            width: meta?.width && meta.width > 0 ? Math.round(meta.width) : 1,
            height: meta?.height && meta.height > 0 ? Math.round(meta.height) : 1,
            sha256: meta?.sha256 ?? '',
        },
        shapes: [],
    };
}

function drawShapeOnCanvas(ctx: CanvasRenderingContext2D, shape: AnnotationShape): void {
    ctx.save();
    switch (shape.type) {
        case 'pen': {
            if (shape.points.length < 2) {
                break;
            }
            ctx.strokeStyle = shape.stroke;
            ctx.lineWidth = shape.strokeWidth;
            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';
            ctx.beginPath();
            ctx.moveTo(shape.points[0] ?? 0, shape.points[1] ?? 0);
            for (let i = 2; i < shape.points.length; i += 2) {
                ctx.lineTo(shape.points[i] ?? 0, shape.points[i + 1] ?? 0);
            }
            ctx.stroke();
            break;
        }
        case 'arrow': {
            const [x1, y1, x2, y2] = shape.points;
            ctx.strokeStyle = shape.stroke;
            ctx.fillStyle = shape.stroke;
            ctx.lineWidth = shape.strokeWidth;
            ctx.lineCap = 'round';
            ctx.beginPath();
            ctx.moveTo(x1, y1);
            ctx.lineTo(x2, y2);
            ctx.stroke();
            const angle = Math.atan2(y2 - y1, x2 - x1);
            const headLen = Math.max(12, shape.strokeWidth * 3);
            ctx.beginPath();
            ctx.moveTo(x2, y2);
            ctx.lineTo(
                x2 - headLen * Math.cos(angle - Math.PI / 6),
                y2 - headLen * Math.sin(angle - Math.PI / 6),
            );
            ctx.lineTo(
                x2 - headLen * Math.cos(angle + Math.PI / 6),
                y2 - headLen * Math.sin(angle + Math.PI / 6),
            );
            ctx.closePath();
            ctx.fill();
            break;
        }
        case 'rectangle': {
            const [x, y, w, h] = shape.rect;
            if (shape.fill) {
                ctx.fillStyle = shape.fill;
                ctx.fillRect(x, y, w, h);
            }
            ctx.strokeStyle = shape.stroke;
            ctx.lineWidth = shape.strokeWidth;
            ctx.strokeRect(x, y, w, h);
            break;
        }
        case 'ellipse': {
            const [x, y, w, h] = shape.rect;
            ctx.beginPath();
            ctx.ellipse(x + w / 2, y + h / 2, w / 2, h / 2, 0, 0, Math.PI * 2);
            if (shape.fill) {
                ctx.fillStyle = shape.fill;
                ctx.fill();
            }
            ctx.strokeStyle = shape.stroke;
            ctx.lineWidth = shape.strokeWidth;
            ctx.stroke();
            break;
        }
        case 'highlight': {
            const [x, y, w, h] = shape.rect;
            ctx.globalAlpha = shape.opacity;
            ctx.fillStyle = shape.color;
            ctx.fillRect(x, y, w, h);
            break;
        }
        case 'blur': {
            const [x, y, w, h] = shape.rect;
            ctx.fillStyle = 'rgba(128, 128, 128, 0.72)';
            ctx.fillRect(x, y, w, h);
            break;
        }
        case 'redact': {
            const [x, y, w, h] = shape.rect;
            ctx.fillStyle = shape.color;
            ctx.fillRect(x, y, w, h);
            break;
        }
        case 'text': {
            ctx.font = `600 ${shape.fontSize}px sans-serif`;
            ctx.textBaseline = 'top';
            if (shape.background) {
                const metrics = ctx.measureText(shape.text);
                ctx.fillStyle = shape.background;
                ctx.fillRect(
                    shape.x - 4,
                    shape.y - 2,
                    metrics.width + 8,
                    shape.fontSize * 1.2 + 4,
                );
            }
            ctx.fillStyle = shape.color;
            ctx.fillText(shape.text, shape.x, shape.y);
            break;
        }
    }
    ctx.restore();
}

/**
 * Manages immutable vector annotation state, undo/redo history (capped at 100 snapshots),
 * coordinate clamping, non-dragging nudge/resize operations, and cosmetic client preview export.
 */
export function useImageAnnotator(
    imageSrc: MaybeRefOrGetter<string | null | undefined>,
    initialLayer: AnnotationLayer | null | undefined = null,
    options: UseImageAnnotatorOptions = {},
): UseImageAnnotatorReturn {
    const allowedTools = new Set<AnnotationTool>(
        options.tools && options.tools.length > 0 ? options.tools : DEFAULT_ANNOTATION_TOOLS,
    );
    const palette =
        options.colors && options.colors.length > 0 ? options.colors : DEFAULT_ANNOTATION_COLORS;
    const maxShapes = clampInt(
        options.maxShapes ?? DEFAULT_MAX_SHAPES,
        1,
        HARD_MAX_SHAPES,
    );
    const maxHistory = clampInt(options.maxHistory ?? MAX_HISTORY_SIZE, 1, MAX_HISTORY_SIZE);

    const startMeta = options.imageMeta !== undefined ? toValue(options.imageMeta) : undefined;
    const initial = buildInitialLayer(initialLayer, startMeta);

    const layer = shallowRef<AnnotationLayer>(cloneAnnotationLayer(initial));
    const tool = shallowRef<AnnotationTool>(
        (options.tools?.[0] ?? DEFAULT_ANNOTATION_TOOLS[0]) as AnnotationTool,
    );
    const color = shallowRef<string>(palette[0] ?? '#e11d48');
    const strokeWidth = shallowRef<number>(
        clampInt(options.defaultStrokeWidth ?? 6, 1, 128),
    );
    const selectedShapeId = shallowRef<string | null>(null);
    const announcement = shallowRef<string>('');

    const history = shallowRef<AnnotationLayer[]>([cloneAnnotationLayer(initial)]);
    const historyIndex = shallowRef<number>(0);
    const baselineIndex = shallowRef<number>(0);
    const dirty = shallowRef<boolean>(false);

    const canUndo = computed<boolean>(() => historyIndex.value > 0);
    const canRedo = computed<boolean>(() => historyIndex.value < history.value.length - 1);
    const historyLength = computed<number>(() => history.value.length);

    function currentImageBounds(): ImageAnnotationMeta {
        const external = options.imageMeta !== undefined ? toValue(options.imageMeta) : null;
        if (external && external.width > 0 && external.height > 0) {
            return external;
        }
        return layer.value.image;
    }

    function commitLayer(nextLayer: AnnotationLayer, message?: string): void {
        const snapshot = cloneAnnotationLayer(nextLayer);
        const sliced = history.value.slice(0, historyIndex.value + 1);
        sliced.push(snapshot);

        let nextBaseline = baselineIndex.value;
        while (sliced.length > maxHistory) {
            sliced.shift();
            nextBaseline -= 1;
        }

        history.value = sliced;
        historyIndex.value = sliced.length - 1;
        baselineIndex.value = nextBaseline;
        layer.value = cloneAnnotationLayer(snapshot);
        dirty.value = historyIndex.value !== baselineIndex.value;

        if (message !== undefined) {
            announcement.value = message;
        }
    }

    function selectShape(id: string | null): void {
        if (id === null) {
            selectedShapeId.value = null;
            return;
        }
        if (layer.value.shapes.some((shape) => shape.id === id)) {
            selectedShapeId.value = id;
        }
    }

    function addShape(rawShape: AnnotationShape): boolean {
        if (!allowedTools.has(rawShape.type)) {
            announcement.value = `${ANNOTATION_TOOL_LABELS[rawShape.type]} tool is not enabled.`;
            return false;
        }
        if (layer.value.shapes.length >= maxShapes) {
            announcement.value = `Maximum of ${maxShapes} annotations reached.`;
            return false;
        }

        const bounds = currentImageBounds();
        const clamped = clampShapeToBounds(rawShape, bounds.width, bounds.height);
        if (!clamped) {
            announcement.value = 'Annotation was outside the image bounds and was skipped.';
            return false;
        }

        const nextShapes = [...layer.value.shapes, clamped];
        const nextLayer: AnnotationLayer = {
            version: 1,
            image: {
                width: bounds.width,
                height: bounds.height,
                sha256: bounds.sha256,
            },
            shapes: nextShapes,
        };
        selectedShapeId.value = clamped.id;
        commitLayer(
            nextLayer,
            `${ANNOTATION_TOOL_LABELS[clamped.type]} added. ${countAnnotationsLabel(nextShapes.length)}.`,
        );
        return true;
    }

    function updateShape(id: string, patch: Partial<AnnotationShape>): boolean {
        const idx = layer.value.shapes.findIndex((shape) => shape.id === id);
        if (idx === -1) {
            return false;
        }
        const existing = layer.value.shapes[idx];
        if (!existing) {
            return false;
        }
        const merged = { ...existing, ...patch, id: existing.id, type: existing.type } as AnnotationShape;
        const bounds = currentImageBounds();
        const clamped = clampShapeToBounds(merged, bounds.width, bounds.height);
        if (!clamped) {
            return false;
        }
        const nextShapes = layer.value.shapes.map((item, i) => (i === idx ? clamped : item));
        commitLayer(
            {
                version: 1,
                image: {
                    width: bounds.width,
                    height: bounds.height,
                    sha256: bounds.sha256,
                },
                shapes: nextShapes,
            },
            `${ANNOTATION_TOOL_LABELS[existing.type]} updated.`,
        );
        return true;
    }

    function removeShape(id: string): boolean {
        const target = layer.value.shapes.find((shape) => shape.id === id);
        if (!target) {
            return false;
        }
        const bounds = currentImageBounds();
        const nextShapes = layer.value.shapes.filter((shape) => shape.id !== id);
        if (selectedShapeId.value === id) {
            selectedShapeId.value = null;
        }
        commitLayer(
            {
                version: 1,
                image: {
                    width: bounds.width,
                    height: bounds.height,
                    sha256: bounds.sha256,
                },
                shapes: nextShapes,
            },
            `${ANNOTATION_TOOL_LABELS[target.type]} removed. ${countAnnotationsLabel(nextShapes.length)}.`,
        );
        return true;
    }

    function nudgeSelected(
        direction: NudgeDirection,
        stepFraction: number = DEFAULT_NUDGE_FRACTION,
    ): boolean {
        const id = selectedShapeId.value;
        if (!id) {
            return false;
        }
        const target = layer.value.shapes.find((shape) => shape.id === id);
        if (!target) {
            return false;
        }
        const bounds = currentImageBounds();
        const safeFraction = Number.isFinite(stepFraction) && stepFraction > 0 ? stepFraction : DEFAULT_NUDGE_FRACTION;
        const stepX = Math.max(1, Math.round(bounds.width * safeFraction));
        const stepY = Math.max(1, Math.round(bounds.height * safeFraction));

        const dx = direction === 'left' ? -stepX : direction === 'right' ? stepX : 0;
        const dy = direction === 'up' ? -stepY : direction === 'down' ? stepY : 0;

        const moved = translateShape(target, dx, dy, bounds.width, bounds.height);
        if (!moved) {
            return false;
        }
        const nextShapes = layer.value.shapes.map((item) => (item.id === id ? moved : item));
        commitLayer(
            {
                version: 1,
                image: { ...bounds },
                shapes: nextShapes,
            },
            `${ANNOTATION_TOOL_LABELS[target.type]} moved ${direction}.`,
        );
        return true;
    }

    function resizeSelected(
        action: ResizeAction,
        scaleFactor: number = DEFAULT_RESIZE_FACTOR,
    ): boolean {
        const id = selectedShapeId.value;
        if (!id) {
            return false;
        }
        const target = layer.value.shapes.find((shape) => shape.id === id);
        if (!target) {
            return false;
        }
        const bounds = currentImageBounds();
        const safeFactor =
            Number.isFinite(scaleFactor) && scaleFactor > 1 ? scaleFactor : DEFAULT_RESIZE_FACTOR;
        const factor = action === 'grow' ? safeFactor : 1 / safeFactor;

        const resized = scaleShape(target, factor, bounds.width, bounds.height);
        if (!resized) {
            return false;
        }
        const nextShapes = layer.value.shapes.map((item) => (item.id === id ? resized : item));
        commitLayer(
            {
                version: 1,
                image: { ...bounds },
                shapes: nextShapes,
            },
            `${ANNOTATION_TOOL_LABELS[target.type]} ${action === 'grow' ? 'enlarged' : 'reduced'}.`,
        );
        return true;
    }

    function undo(): boolean {
        if (!canUndo.value) {
            return false;
        }
        const nextIdx = historyIndex.value - 1;
        const snapshot = history.value[nextIdx];
        if (!snapshot) {
            return false;
        }
        historyIndex.value = nextIdx;
        layer.value = cloneAnnotationLayer(snapshot);
        dirty.value = nextIdx !== baselineIndex.value;
        if (
            selectedShapeId.value !== null &&
            !layer.value.shapes.some((shape) => shape.id === selectedShapeId.value)
        ) {
            selectedShapeId.value = null;
        }
        announcement.value = `Undone. ${countAnnotationsLabel(layer.value.shapes.length)}.`;
        return true;
    }

    function redo(): boolean {
        if (!canRedo.value) {
            return false;
        }
        const nextIdx = historyIndex.value + 1;
        const snapshot = history.value[nextIdx];
        if (!snapshot) {
            return false;
        }
        historyIndex.value = nextIdx;
        layer.value = cloneAnnotationLayer(snapshot);
        dirty.value = nextIdx !== baselineIndex.value;
        announcement.value = `Redone. ${countAnnotationsLabel(layer.value.shapes.length)}.`;
        return true;
    }

    function reset(nextInitial?: AnnotationLayer | null): void {
        const meta = options.imageMeta !== undefined ? toValue(options.imageMeta) : undefined;
        const base = buildInitialLayer(nextInitial, meta);
        layer.value = cloneAnnotationLayer(base);
        history.value = [cloneAnnotationLayer(base)];
        historyIndex.value = 0;
        baselineIndex.value = 0;
        selectedShapeId.value = null;
        dirty.value = false;
        announcement.value = '';
    }

    async function exportPreview(): Promise<Blob | null> {
        const src = toValue(imageSrc);
        if (!src || typeof document === 'undefined' || typeof Image === 'undefined') {
            return null;
        }

        const loaded = await new Promise<HTMLImageElement | null>((resolve) => {
            const img = new Image();
            img.crossOrigin = 'anonymous';
            img.onload = () => resolve(img);
            img.onerror = () => resolve(null);
            img.src = src;
        });

        if (!loaded) {
            return null;
        }

        const origW = Math.max(1, layer.value.image.width || loaded.naturalWidth || 1);
        const origH = Math.max(1, layer.value.image.height || loaded.naturalHeight || 1);
        const maxSide = Math.max(origW, origH);
        const scale = maxSide > MAX_PREVIEW_SIDE ? MAX_PREVIEW_SIDE / maxSide : 1;
        const outW = Math.max(1, Math.round(origW * scale));
        const outH = Math.max(1, Math.round(origH * scale));

        const canvas = document.createElement('canvas');
        canvas.width = outW;
        canvas.height = outH;
        const ctx = canvas.getContext('2d');
        if (!ctx) {
            canvas.width = 0;
            canvas.height = 0;
            return null;
        }

        ctx.drawImage(loaded, 0, 0, outW, outH);
        ctx.save();
        ctx.scale(scale, scale);
        for (const shape of layer.value.shapes) {
            drawShapeOnCanvas(ctx, shape);
        }
        ctx.restore();

        return await new Promise<Blob | null>((resolve) => {
            if (typeof canvas.toBlob !== 'function') {
                canvas.width = 0;
                canvas.height = 0;
                resolve(null);
                return;
            }
            canvas.toBlob(
                (blob) => {
                    canvas.width = 0;
                    canvas.height = 0;
                    resolve(blob);
                },
                'image/webp',
                0.85,
            );
        });
    }

    return {
        layer: computed(() => layer.value),
        tool,
        color,
        strokeWidth,
        selectedShapeId: readonly(selectedShapeId),
        dirty: readonly(dirty),
        announcement: readonly(announcement),
        canUndo,
        canRedo,
        historyLength,
        selectShape,
        addShape,
        updateShape,
        removeShape,
        nudgeSelected,
        resizeSelected,
        undo,
        redo,
        reset,
        exportPreview,
    };
}

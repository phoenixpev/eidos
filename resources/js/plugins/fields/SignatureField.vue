<script setup lang="ts">
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    shallowRef,
    useTemplateRef,
    watch,
} from 'vue';
import FieldWrapper from '../../components/fields/shared/FieldWrapper.vue';
import { cn } from '../../engine/cn';
import type { FieldComponentProps } from '../../types';
import { sanitizeSignatureSvg } from '../shared/sanitizeHtml';
import type { SignatureFormat, SignatureValue } from '../signature';

interface Point {
    x: number;
    y: number;
}

type Stroke = Point[];

const MAX_STROKES = 200;
const MAX_POINTS_PER_STROKE = 2000;
const MAX_SVG_BYTES = 512 * 1024;
const SAFE_COLOR_RE =
    /^(?:none|transparent|#[0-9a-f]{3,4}|#[0-9a-f]{6}|#[0-9a-f]{8}|rgba?\(\s*\d{1,3}(?:\.\d+)?%?(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%?(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%?(?:\s*(?:,|\/)\s*(?:0|1|0?\.\d+|\d{1,3}%))?\s*\)|hsla?\(\s*-?\d+(?:\.\d+)?(?:deg|rad|grad|turn)?(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%(?:\s*(?:,|\/)\s*(?:0|1|0?\.\d+|\d{1,3}%))?\s*\)|oklch\(\s*\d+(?:\.\d+)?%?\s+\d+(?:\.\d+)?\s+-?\d+(?:\.\d+)?(?:deg|rad|grad|turn)?(?:\s*\/\s*(?:0|1|0?\.\d+|\d{1,3}%))?\s*\))$/i;
const SAFE_PREVIEW_DATA_URL_RE =
    /^data:image\/(?:png|svg\+xml);base64,[A-Za-z0-9+/=]+$/i;

// Compact single-stroke vector glyphs (cell box 0..10 x 0..14) so typed SVG signatures
// are strictly path-only and pass sanitizeSignatureSvg() without <text> elements.
const VECTOR_GLYPHS: Readonly<Record<string, string>> = {
    A: 'M0 14 L5 0 L10 14 M2 9 L8 9',
    B: 'M1 14 L1 0 L6 0 L9 2 L9 5 L6 7 L1 7 M6 7 L9 9 L9 12 L6 14 L1 14',
    C: 'M9 3 L7 0 L3 0 L1 3 L1 11 L3 14 L7 14 L9 11',
    D: 'M1 14 L1 0 L6 0 L9 3 L9 11 L6 14 L1 14',
    E: 'M9 0 L1 0 L1 14 L9 14 M1 7 L7 7',
    F: 'M9 0 L1 0 L1 14 M1 7 L7 7',
    G: 'M9 3 L7 0 L3 0 L1 3 L1 11 L3 14 L7 14 L9 11 L9 8 L5 8',
    H: 'M1 0 L1 14 M9 0 L9 14 M1 7 L9 7',
    I: 'M3 0 L7 0 M5 0 L5 14 M3 14 L7 14',
    J: 'M2 0 L8 0 M6 0 L6 11 L4 14 L2 14 L1 11',
    K: 'M1 0 L1 14 M9 0 L1 8 L9 14',
    L: 'M1 0 L1 14 L9 14',
    M: 'M0 14 L0 0 L5 8 L10 0 L10 14',
    N: 'M1 14 L1 0 L9 14 L9 0',
    O: 'M3 0 L7 0 L9 3 L9 11 L7 14 L3 14 L1 11 L1 3 Z',
    P: 'M1 14 L1 0 L6 0 L9 2 L9 5 L6 7 L1 7',
    Q: 'M3 0 L7 0 L9 3 L9 11 L7 14 L3 14 L1 11 L1 3 Z M6 10 L10 14',
    R: 'M1 14 L1 0 L6 0 L9 2 L9 5 L6 7 L1 7 M5 7 L9 14',
    S: 'M9 2 L7 0 L3 0 L1 2 L1 5 L3 7 L7 7 L9 9 L9 12 L7 14 L3 14 L1 12',
    T: 'M0 0 L10 0 M5 0 L5 14',
    U: 'M1 0 L1 11 L3 14 L7 14 L9 11 L9 0',
    V: 'M0 0 L5 14 L10 0',
    W: 'M0 0 L2 14 L5 6 L8 14 L10 0',
    X: 'M1 0 L9 14 M9 0 L1 14',
    Y: 'M1 0 L5 7 L9 0 M5 7 L5 14',
    Z: 'M1 0 L9 0 L1 14 L9 14',
    '0': 'M3 0 L7 0 L9 3 L9 11 L7 14 L3 14 L1 11 L1 3 Z',
    '1': 'M3 3 L5 0 L5 14 M3 14 L7 14',
    '2': 'M1 3 L3 0 L7 0 L9 3 L9 5 L1 14 L9 14',
    '3': 'M1 2 L3 0 L7 0 L9 3 L9 5 L6 7 L9 9 L9 12 L7 14 L3 14 L1 12',
    '4': 'M7 14 L7 0 L1 9 L9 9',
    '5': 'M9 0 L1 0 L1 6 L7 6 L9 9 L9 12 L7 14 L3 14 L1 12',
    '6': 'M8 2 L6 0 L3 0 L1 3 L1 11 L3 14 L7 14 L9 11 L9 9 L7 7 L1 7',
    '7': 'M1 0 L9 0 L4 14',
    '8': 'M3 7 L1 5 L1 2 L3 0 L7 0 L9 2 L9 5 L7 7 L3 7 L1 9 L1 12 L3 14 L7 14 L9 12 L9 9 L7 7',
    '9': 'M9 7 L3 7 L1 5 L1 2 L3 0 L7 0 L9 2 L9 11 L7 14 L3 14',
    '-': 'M2 7 L8 7',
    '.': 'M5 13 L5 14',
    "'": 'M5 0 L4 4',
    ',': 'M5 12 L4 15',
    '/': 'M2 14 L8 0',
};

const props = defineProps<FieldComponentProps<SignatureValue | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: SignatureValue | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const canvasRef = useTemplateRef<HTMLCanvasElement>('canvasEl');
const drawTabRef = useTemplateRef<HTMLButtonElement>('drawTabEl');
const typeTabRef = useTemplateRef<HTMLButtonElement>('typeTabEl');

const activeTab = shallowRef<'draw' | 'type'>('draw');
const strokes = ref<Stroke[]>([]);
const typedName = shallowRef<string>(props.modelValue?.typedName ?? '');
const isDrawing = shallowRef(false);
const isMounted = shallowRef(false);
const isDarkMode = shallowRef(false);
let activePointerId: number | null = null;
let isUnmounted = false;
let themeObserver: MutationObserver | null = null;
let colorSchemeQuery: MediaQueryList | null = null;

function detectDarkMode(): boolean {
    if (typeof document !== 'undefined') {
        const root = document.documentElement;
        if (root.classList.contains('dark') || root.dataset.theme === 'dark') {
            return true;
        }
        if (root.classList.contains('light') || root.dataset.theme === 'light') {
            return false;
        }
    }
    if (typeof window !== 'undefined' && typeof window.matchMedia === 'function') {
        return window.matchMedia('(prefers-color-scheme: dark)').matches;
    }
    return false;
}

function syncDarkMode(): void {
    isDarkMode.value = detectDarkMode();
}

const labelId = computed(() => `${props.id}-label`);
const drawTabId = computed(() => `${props.id}-tab-draw`);
const typeTabId = computed(() => `${props.id}-tab-type`);
const drawPanelId = computed(() => `${props.id}-panel-draw`);
const typePanelId = computed(() => `${props.id}-panel-type`);
const typedInputId = computed(() => `${props.id}-typed-name`);
const drawTypedNameInputId = computed(() => `${props.id}-signer-name`);

const outputFormat = computed<SignatureFormat>(() =>
    props.field.props.outputFormat === 'svg' ? 'svg' : 'png',
);

const canvasWidth = computed<number>(() => {
    const raw = props.field.props.width;
    const value = typeof raw === 'number' && Number.isFinite(raw) ? Math.round(raw) : 800;
    return Math.min(1200, Math.max(120, value));
});

const canvasHeight = computed<number>(() => {
    const raw = props.field.props.height;
    const value = typeof raw === 'number' && Number.isFinite(raw) ? Math.round(raw) : 160;
    return Math.min(600, Math.max(60, value));
});

const explicitPenColor = computed<string | null>(() => {
    const raw = props.field.props.penColor;
    return typeof raw === 'string' && SAFE_COLOR_RE.test(raw.trim()) ? raw.trim() : null;
});

const explicitBackgroundColor = computed<string | null>(() => {
    const raw = props.field.props.backgroundColor;
    return typeof raw === 'string' && SAFE_COLOR_RE.test(raw.trim()) ? raw.trim() : null;
});

const penColor = computed<string>(
    () => explicitPenColor.value ?? (isDarkMode.value ? '#f8fafc' : '#111827'),
);

const backgroundColor = computed<string>(
    () => explicitBackgroundColor.value ?? (isDarkMode.value ? '#0f172a' : '#ffffff'),
);

const useLightExportPalette = computed<boolean>(
    () => explicitBackgroundColor.value === null && explicitPenColor.value === null,
);

const exportPenColor = computed<string>(() =>
    useLightExportPalette.value ? '#111827' : penColor.value,
);

const exportBackgroundColor = computed<string>(() =>
    useLightExportPalette.value ? '#ffffff' : backgroundColor.value,
);

const consentText = computed<string | null>(() => {
    const raw = props.field.props.consentText;
    return typeof raw === 'string' && raw.trim().length > 0 ? raw.trim() : null;
});

const requireTypedName = computed(() => props.field.props.requireTypedName === true);
const isEditable = computed(() => !props.disabled && !props.readonly);

const canvasAriaLabel = computed(
    () =>
        `Signature drawing pad for ${props.field.label}. Switch to the Type signature tab for keyboard entry.`,
);

const typedPlaceholderColor = computed<string | undefined>(() => {
    const bg = backgroundColor.value.toLowerCase();
    if (bg === '#ffffff' || bg === '#fff' || bg === 'white') {
        return '#4b5563';
    }
    if (explicitBackgroundColor.value === null && isDarkMode.value) {
        return '#cbd5e1';
    }
    return undefined;
});

function decodeBase64Utf8(base64: string): string | null {
    if (typeof atob !== 'function') {
        return null;
    }
    try {
        const binary = atob(base64);
        if (binary.length > MAX_SVG_BYTES) {
            return null;
        }
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i += 1) {
            bytes[i] = binary.charCodeAt(i);
        }
        if (typeof TextDecoder !== 'undefined') {
            return new TextDecoder('utf-8', { fatal: true }).decode(bytes);
        }
        return binary;
    } catch {
        return null;
    }
}

const safeExistingPreviewUrl = computed<string | null>(() => {
    const url = props.modelValue?.dataUrl;
    if (typeof url !== 'string' || !SAFE_PREVIEW_DATA_URL_RE.test(url)) {
        return null;
    }
    if (/^data:image\/svg\+xml;base64,/i.test(url)) {
        if (!isMounted.value) {
            return null;
        }
        const commaIndex = url.indexOf(',');
        const base64 = commaIndex >= 0 ? url.slice(commaIndex + 1) : '';
        if (base64.length === 0 || base64.length > Math.ceil((MAX_SVG_BYTES * 4) / 3) + 4) {
            return null;
        }
        const decoded = decodeBase64Utf8(base64);
        if (decoded === null) {
            return null;
        }
        const sanitized = sanitizeSignatureSvg(decoded);
        if (!sanitized) {
            return null;
        }
        const reencoded = encodeBase64Utf8(sanitized);
        return reencoded ? `data:image/svg+xml;base64,${reencoded}` : null;
    }
    return url;
});

const hasDrawnStrokes = computed(() => strokes.value.length > 0);
const hasTypedSignature = computed(() => typedName.value.trim().length > 0);
const canClear = computed(
    () => isEditable.value && (hasDrawnStrokes.value || hasTypedSignature.value || props.modelValue !== null),
);

function encodeBase64Utf8(value: string): string {
    if (typeof TextEncoder !== 'undefined' && typeof btoa === 'function') {
        const bytes = new TextEncoder().encode(value);
        let binary = '';
        for (let i = 0; i < bytes.length; i += 1) {
            const byte = bytes[i];
            if (byte !== undefined) {
                binary += String.fromCharCode(byte);
            }
        }
        return btoa(binary);
    }
    return '';
}

function formatNum(num: number): string {
    return (Math.round(num * 10) / 10).toString();
}

function buildStrokePathD(stroke: Stroke): string {
    if (stroke.length === 0) {
        return '';
    }
    const first = stroke[0];
    if (!first) {
        return '';
    }
    if (stroke.length === 1) {
        return `M${formatNum(first.x)} ${formatNum(first.y)} L${formatNum(first.x + 0.5)} ${formatNum(first.y)}`;
    }
    const commands: string[] = [`M${formatNum(first.x)} ${formatNum(first.y)}`];
    for (let i = 1; i < stroke.length; i += 1) {
        const pt = stroke[i];
        if (pt) {
            commands.push(`L${formatNum(pt.x)} ${formatNum(pt.y)}`);
        }
    }
    return commands.join(' ');
}

function buildTypedVectorPathD(text: string, width: number, height: number): string {
    const cleaned = text.trim().toUpperCase().slice(0, 60);
    if (cleaned.length === 0) {
        return '';
    }

    const padding = 20;
    const availWidth = Math.max(40, width - padding * 2);
    const cellW = 10;
    const cellH = 14;
    const gap = 3;
    const rawTotalW = cleaned.length * (cellW + gap) - gap;
    const scale = Math.min(2.6, Math.max(0.7, availWidth / Math.max(1, rawTotalW)));
    const scaledTotalW = rawTotalW * scale;
    const startX = Math.max(padding, (width - scaledTotalW) / 2);
    const startY = Math.max(12, (height - cellH * scale) / 2);

    const commands: string[] = [];
    for (let idx = 0; idx < cleaned.length; idx += 1) {
        const char = cleaned[idx] ?? ' ';
        const glyph = VECTOR_GLYPHS[char];
        if (!glyph) {
            continue;
        }
        const offsetX = startX + idx * (cellW + gap) * scale;
        const tokens = glyph.split(/\s+/);
        let t = 0;
        while (t < tokens.length) {
            const cmd = tokens[t];
            if (cmd === 'Z') {
                commands.push('Z');
                t += 1;
                continue;
            }
            if (cmd && (cmd.startsWith('M') || cmd.startsWith('L')) && t + 1 < tokens.length) {
                const op = cmd[0];
                const rawX = Number(cmd.slice(1));
                const rawY = Number(tokens[t + 1]);
                if (Number.isFinite(rawX) && Number.isFinite(rawY)) {
                    const slant = (cellH - rawY) * 0.18;
                    const x = offsetX + (rawX + slant) * scale;
                    const y = startY + rawY * scale;
                    commands.push(`${op}${formatNum(x)} ${formatNum(y)}`);
                }
                t += 2;
                continue;
            }
            t += 1;
        }
    }

    // Subtle baseline flourish beneath the typed signature
    const lineY = Math.min(height - 12, startY + cellH * scale + 10);
    const lineEndX = Math.min(width - padding, startX + scaledTotalW + 12);
    commands.push(`M${formatNum(startX)} ${formatNum(lineY)} L${formatNum(lineEndX)} ${formatNum(lineY - 2)}`);
    return commands.join(' ');
}

function buildSvgDataUrl(mode: 'draw' | 'type'): string {
    const w = canvasWidth.value;
    const h = canvasHeight.value;
    const paths: string[] = [];

    if (exportBackgroundColor.value !== 'transparent' && exportBackgroundColor.value !== 'none') {
        paths.push(`<path d="M0 0 H${w} V${h} H0 Z" fill="${exportBackgroundColor.value}" />`);
    }

    if (mode === 'draw') {
        for (const stroke of strokes.value) {
            const d = buildStrokePathD(stroke);
            if (d.length > 0) {
                paths.push(
                    `<path d="${d}" fill="none" stroke="${exportPenColor.value}" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" />`,
                );
            }
        }
    } else {
        const d = buildTypedVectorPathD(typedName.value, w, h);
        if (d.length > 0) {
            paths.push(
                `<path d="${d}" fill="none" stroke="${exportPenColor.value}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />`,
            );
        }
    }

    const rawSvg = `<svg xmlns="http://www.w3.org/2000/svg" width="${w}" height="${h}" viewBox="0 0 ${w} ${h}" role="img" aria-label="Signature">${paths.join('')}</svg>`;
    const sanitized = sanitizeSignatureSvg(rawSvg);
    if (!sanitized || sanitized.length > MAX_SVG_BYTES) {
        return '';
    }

    const encoded = encodeBase64Utf8(sanitized);
    return encoded ? `data:image/svg+xml;base64,${encoded}` : '';
}

function renderStrokesToContext(
    ctx: CanvasRenderingContext2D,
    bg: string,
    fg: string,
): void {
    ctx.clearRect(0, 0, canvasWidth.value, canvasHeight.value);
    if (bg !== 'transparent' && bg !== 'none') {
        ctx.fillStyle = bg;
        ctx.fillRect(0, 0, canvasWidth.value, canvasHeight.value);
    }

    ctx.strokeStyle = fg;
    ctx.lineWidth = 2.5;
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';

    for (const stroke of strokes.value) {
        const first = stroke[0];
        if (!first) {
            continue;
        }
        ctx.beginPath();
        ctx.moveTo(first.x, first.y);
        if (stroke.length === 1) {
            ctx.lineTo(first.x + 0.5, first.y);
        } else {
            for (let i = 1; i < stroke.length; i += 1) {
                const pt = stroke[i];
                if (pt) {
                    ctx.lineTo(pt.x, pt.y);
                }
            }
        }
        ctx.stroke();
    }
}

function redrawCanvas(): void {
    const canvas = canvasRef.value;
    if (!canvas) {
        return;
    }
    let ctx: CanvasRenderingContext2D | null = null;
    try {
        ctx = canvas.getContext('2d');
    } catch {
        return;
    }
    if (!ctx) {
        return;
    }
    renderStrokesToContext(ctx, backgroundColor.value, penColor.value);
}

function buildTypedPngDataUrl(): string {
    const name = typedName.value.trim();
    if (!name || typeof document === 'undefined') {
        return '';
    }
    const offscreen = document.createElement('canvas');
    offscreen.width = canvasWidth.value;
    offscreen.height = canvasHeight.value;
    let ctx: CanvasRenderingContext2D | null = null;
    try {
        ctx = offscreen.getContext('2d');
    } catch {
        return '';
    }
    if (!ctx) {
        return '';
    }

    if (exportBackgroundColor.value !== 'transparent' && exportBackgroundColor.value !== 'none') {
        ctx.fillStyle = exportBackgroundColor.value;
        ctx.fillRect(0, 0, canvasWidth.value, canvasHeight.value);
    }

    ctx.fillStyle = exportPenColor.value;
    ctx.font = 'italic 32px Georgia, "Times New Roman", serif';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText(name, canvasWidth.value / 2, canvasHeight.value / 2, canvasWidth.value - 32);

    ctx.strokeStyle = exportPenColor.value;
    ctx.lineWidth = 1.5;
    ctx.beginPath();
    ctx.moveTo(32, canvasHeight.value - 32);
    ctx.lineTo(canvasWidth.value - 32, canvasHeight.value - 34);
    ctx.stroke();

    try {
        const dataUrl = offscreen.toDataURL('image/png');
        return dataUrl.startsWith('data:image/png;base64,') ? dataUrl : '';
    } catch {
        return '';
    }
}

function buildDrawPngDataUrl(): string {
    const canvas = canvasRef.value;
    if (!canvas) {
        return '';
    }
    const useExportSurface =
        useLightExportPalette.value && isDarkMode.value && typeof document !== 'undefined';
    if (useExportSurface) {
        const offscreen = document.createElement('canvas');
        offscreen.width = canvasWidth.value;
        offscreen.height = canvasHeight.value;
        let ctx: CanvasRenderingContext2D | null = null;
        try {
            ctx = offscreen.getContext('2d');
        } catch {
            ctx = null;
        }
        if (ctx) {
            renderStrokesToContext(ctx, exportBackgroundColor.value, exportPenColor.value);
            try {
                const dataUrl = offscreen.toDataURL('image/png');
                return dataUrl.startsWith('data:image/png;base64,') ? dataUrl : '';
            } catch {
                return '';
            }
        }
    }
    redrawCanvas();
    try {
        const dataUrl = canvas.toDataURL('image/png');
        return dataUrl.startsWith('data:image/png;base64,') ? dataUrl : '';
    } catch {
        return '';
    }
}

function emitSignature(mode: 'draw' | 'type'): void {
    const format = outputFormat.value;
    const dataUrl =
        format === 'svg'
            ? buildSvgDataUrl(mode)
            : mode === 'draw'
              ? buildDrawPngDataUrl()
              : buildTypedPngDataUrl();

    const trimmedTyped = typedName.value.trim();
    const payload: SignatureValue = {
        format,
        dataUrl,
        strokesCount: mode === 'draw' ? strokes.value.length : 0,
        signedAt: new Date().toISOString(),
        typedName: trimmedTyped.length > 0 ? trimmedTyped : null,
        consentText: consentText.value,
    };
    emit('update:modelValue', payload);
}

function getCanvasPoint(event: PointerEvent): Point {
    const canvas = canvasRef.value;
    if (!canvas) {
        return { x: event.offsetX, y: event.offsetY };
    }
    const rect = canvas.getBoundingClientRect();
    if (rect.width > 0 && rect.height > 0) {
        return {
            x: ((event.clientX - rect.left) / rect.width) * canvasWidth.value,
            y: ((event.clientY - rect.top) / rect.height) * canvasHeight.value,
        };
    }
    return {
        x: Math.max(0, Math.min(canvasWidth.value, event.clientX || event.offsetX || 0)),
        y: Math.max(0, Math.min(canvasHeight.value, event.clientY || event.offsetY || 0)),
    };
}

function handlePointerDown(event: PointerEvent): void {
    if (!isEditable.value || strokes.value.length >= MAX_STROKES) {
        return;
    }
    event.preventDefault();
    const canvas = canvasRef.value;
    if (canvas && typeof canvas.setPointerCapture === 'function') {
        try {
            canvas.setPointerCapture(event.pointerId);
        } catch {
            // Pointer capture can throw in headless/synthetic environments.
        }
    }
    activePointerId = event.pointerId;
    isDrawing.value = true;
    const pt = getCanvasPoint(event);
    strokes.value = [...strokes.value, [pt]];
    redrawCanvas();
}

function handlePointerMove(event: PointerEvent): void {
    if (!isDrawing.value || activePointerId !== event.pointerId || !isEditable.value) {
        return;
    }
    const currentStrokes = strokes.value;
    const lastStroke = currentStrokes[currentStrokes.length - 1];
    if (!lastStroke || lastStroke.length >= MAX_POINTS_PER_STROKE) {
        return;
    }
    event.preventDefault();
    lastStroke.push(getCanvasPoint(event));
    redrawCanvas();
}

function finishStroke(event: PointerEvent): void {
    if (!isDrawing.value || activePointerId !== event.pointerId) {
        return;
    }
    const canvas = canvasRef.value;
    if (canvas && typeof canvas.releasePointerCapture === 'function') {
        try {
            canvas.releasePointerCapture(event.pointerId);
        } catch {
            // Ignore synthetic release errors.
        }
    }
    isDrawing.value = false;
    activePointerId = null;
    emitSignature('draw');
}

function handleUndo(): void {
    if (!isEditable.value || strokes.value.length === 0) {
        return;
    }
    const next = strokes.value.slice(0, -1);
    strokes.value = next;
    redrawCanvas();
    if (next.length === 0) {
        emit('update:modelValue', null);
        void nextTick(() => {
            if (isUnmounted) {
                return;
            }
            drawTabRef.value?.focus();
        });
    } else {
        emitSignature('draw');
    }
}

function handleClear(): void {
    if (!isEditable.value) {
        return;
    }
    strokes.value = [];
    typedName.value = '';
    isDrawing.value = false;
    activePointerId = null;
    redrawCanvas();
    emit('update:modelValue', null);
    void nextTick(() => {
        if (isUnmounted) {
            return;
        }
        if (activeTab.value === 'draw') {
            drawTabRef.value?.focus();
        } else {
            typeTabRef.value?.focus();
        }
    });
}

function handleTypedSignatureInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    typedName.value = target.value;
    if (!isEditable.value) {
        return;
    }
    if (activeTab.value === 'type') {
        if (target.value.trim().length === 0) {
            emit('update:modelValue', null);
        } else {
            emitSignature('type');
        }
    } else if (strokes.value.length > 0) {
        emitSignature('draw');
    }
}

function switchTab(next: 'draw' | 'type', focusTab = false): void {
    activeTab.value = next;
    void nextTick(() => {
        if (isUnmounted) {
            return;
        }
        if (next === 'draw') {
            if (focusTab) {
                drawTabRef.value?.focus();
            }
            redrawCanvas();
        } else if (focusTab) {
            typeTabRef.value?.focus();
        }
    });
}

function handleTabKeydown(event: KeyboardEvent): void {
    if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
        event.preventDefault();
        switchTab(activeTab.value === 'draw' ? 'type' : 'draw', true);
    } else if (event.key === 'Home') {
        event.preventDefault();
        switchTab('draw', true);
    } else if (event.key === 'End') {
        event.preventDefault();
        switchTab('type', true);
    }
}

watch(
    () => props.modelValue,
    (next) => {
        if (next === null) {
            strokes.value = [];
            typedName.value = '';
            redrawCanvas();
        } else if (typeof next.typedName === 'string' && next.typedName !== typedName.value) {
            typedName.value = next.typedName;
        }
    },
);

watch(
    [penColor, backgroundColor, canvasWidth, canvasHeight],
    () => {
        redrawCanvas();
    },
    { flush: 'post' },
);

onMounted(() => {
    isMounted.value = true;
    syncDarkMode();
    if (typeof MutationObserver !== 'undefined' && typeof document !== 'undefined') {
        themeObserver = new MutationObserver(syncDarkMode);
        themeObserver.observe(document.documentElement, {
            attributes: true,
            attributeFilter: ['class', 'data-theme'],
        });
    }
    if (typeof window !== 'undefined' && typeof window.matchMedia === 'function') {
        colorSchemeQuery = window.matchMedia('(prefers-color-scheme: dark)');
        colorSchemeQuery.addEventListener?.('change', syncDarkMode);
    }
    redrawCanvas();
});

onBeforeUnmount(() => {
    isUnmounted = true;
    themeObserver?.disconnect();
    themeObserver = null;
    colorSchemeQuery?.removeEventListener?.('change', syncDarkMode);
    colorSchemeQuery = null;
});
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :warnings="warnings"
        :positive="positiveMessage"
        :info="infoMessage"
        :actionable-errors="actionableErrors"
        :disabled="disabled"
        :readonly="readonly"
        :required="required"
        :loading="loading"
        :hide-chrome="true"
    >
        <template #label="{ label, required: isRequired }">
            <span
                :id="labelId"
                :class="
                    cn(
                        'text-fb-foreground inline-flex items-center gap-1.5 text-sm font-medium',
                        disabled && 'opacity-60',
                    )
                "
            >
                <span>{{ label }}</span>
                <span v-if="isRequired" aria-hidden="true" class="text-fb-danger font-semibold">*</span>
            </span>
        </template>

        <template #default="{ describedBy, invalid, required: ariaRequired }">
            <div
                :class="
                    cn(
                        'overflow-hidden rounded-[var(--radius-fb-input)] border',
                        invalid
                            ? 'border-fb-danger'
                            : disabled
                              ? 'border-fb-border-subtle'
                              : 'border-fb-border',
                        disabled ? 'bg-fb-surface-muted/60' : 'bg-fb-surface',
                    )
                "
            >
                <!-- Mode Tabs (WCAG 2.2 SC 2.5.7 keyboard fallback alongside pointer canvas) -->
                <div
                    class="border-fb-border-subtle bg-fb-surface-muted/40 flex flex-wrap items-center justify-between gap-2 border-b px-2.5 py-1.5"
                >
                    <div
                        role="tablist"
                        aria-label="Signature input method"
                        class="inline-flex items-center gap-1"
                        @keydown="handleTabKeydown"
                    >
                        <button
                            :id="drawTabId"
                            ref="drawTabEl"
                            type="button"
                            role="tab"
                            :data-slot="activeTab === 'draw' ? 'field-input' : undefined"
                            :aria-selected="activeTab === 'draw' ? 'true' : 'false'"
                            :aria-controls="drawPanelId"
                            :tabindex="activeTab === 'draw' ? 0 : -1"
                            class="fb-touch-target rounded px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            :class="[
                                activeTab === 'draw'
                                    ? 'bg-fb-primary text-fb-primary-foreground'
                                    : 'text-fb-foreground hover:bg-fb-surface-muted',
                            ]"
                            @click="switchTab('draw')"
                        >
                            Draw
                        </button>
                        <button
                            :id="typeTabId"
                            ref="typeTabEl"
                            type="button"
                            role="tab"
                            :aria-selected="activeTab === 'type' ? 'true' : 'false'"
                            :aria-controls="typePanelId"
                            :tabindex="activeTab === 'type' ? 0 : -1"
                            class="fb-touch-target rounded px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            :class="[
                                activeTab === 'type'
                                    ? 'bg-fb-primary text-fb-primary-foreground'
                                    : 'text-fb-foreground hover:bg-fb-surface-muted',
                            ]"
                            @click="switchTab('type')"
                        >
                            Type signature
                        </button>
                    </div>

                    <div class="inline-flex items-center gap-1.5">
                        <button
                            v-if="activeTab === 'draw'"
                            type="button"
                            class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted rounded border px-2.5 py-1 text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50"
                            :disabled="!isEditable || !hasDrawnStrokes"
                            @click="handleUndo"
                        >
                            Undo
                        </button>
                        <button
                            type="button"
                            class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted rounded border px-2.5 py-1 text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50"
                            :disabled="!canClear"
                            @click="handleClear"
                        >
                            Clear
                        </button>
                    </div>
                </div>

                <!-- Draw Panel -->
                <div
                    v-show="activeTab === 'draw'"
                    :id="drawPanelId"
                    role="tabpanel"
                    :aria-labelledby="drawTabId"
                    class="flex flex-col gap-2 p-3"
                >
                    <canvas
                        :id="id"
                        ref="canvasEl"
                        role="img"
                        :width="canvasWidth"
                        :height="canvasHeight"
                        :aria-label="canvasAriaLabel"
                        :aria-describedby="describedBy"
                        data-slot="signature-canvas"
                        :class="
                            cn(
                                'border-fb-border-subtle w-full rounded border border-dashed',
                                disabled && 'opacity-60',
                            )
                        "
                        :style="{
                            backgroundColor: backgroundColor,
                            touchAction: 'none',
                            cursor: isEditable ? 'crosshair' : 'not-allowed',
                        }"
                        @pointerdown="handlePointerDown"
                        @pointermove="handlePointerMove"
                        @pointerup="finishStroke"
                        @pointercancel="finishStroke"
                        @focus="emit('focus', $event)"
                        @blur="emit('blur', $event)"
                    />
                    <div v-if="requireTypedName" class="flex flex-col gap-1">
                        <label
                            :for="drawTypedNameInputId"
                            class="text-fb-foreground text-xs font-medium"
                        >
                            Typed full name
                        </label>
                        <input
                            :id="drawTypedNameInputId"
                            type="text"
                            :value="typedName"
                            placeholder="Enter your full name"
                            :disabled="disabled"
                            :readonly="readonly"
                            :required="requireTypedName && required"
                            class="border-fb-border bg-fb-surface text-fb-foreground rounded-[var(--radius-fb-input)] border px-2.5 py-1.5 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-60"
                            @input="handleTypedSignatureInput"
                            @focus="emit('focus', $event)"
                            @blur="emit('blur', $event)"
                        />
                        <p
                            v-if="hasDrawnStrokes && !hasTypedSignature"
                            class="text-fb-warning text-xs"
                        >
                            Typed full name is required alongside your signature.
                        </p>
                        <span role="status" aria-live="polite" class="sr-only">
                            {{
                                hasDrawnStrokes && !hasTypedSignature
                                    ? 'Typed full name is required alongside your signature.'
                                    : ''
                            }}
                        </span>
                    </div>
                </div>

                <!-- Type Signature Keyboard Fallback Panel -->
                <div
                    v-show="activeTab === 'type'"
                    :id="typePanelId"
                    role="tabpanel"
                    :aria-labelledby="typeTabId"
                    class="flex flex-col gap-2.5 p-3"
                >
                    <label :for="typedInputId" class="text-fb-foreground text-xs font-medium">
                        Type your signature
                    </label>
                    <input
                        :id="typedInputId"
                        type="text"
                        :value="typedName"
                        placeholder="Your full name"
                        :disabled="disabled"
                        :readonly="readonly"
                        :aria-describedby="describedBy"
                        :aria-invalid="invalid"
                        :aria-required="ariaRequired"
                        :data-slot="activeTab === 'type' ? 'field-input' : undefined"
                        class="border-fb-border bg-fb-surface text-fb-foreground rounded-[var(--radius-fb-input)] border px-3 py-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-60"
                        @input="handleTypedSignatureInput"
                        @focus="emit('focus', $event)"
                        @blur="emit('blur', $event)"
                    />
                    <div
                        class="border-fb-border-subtle flex min-h-[5rem] items-center justify-center rounded border border-dashed px-4 py-3"
                        :style="{ backgroundColor: backgroundColor, color: penColor }"
                        data-slot="signature-typed-preview"
                    >
                        <span v-if="hasTypedSignature" class="font-serif text-3xl italic">
                            {{ typedName }}
                        </span>
                        <span v-else class="text-xs" :style="{ color: typedPlaceholderColor }">
                            Typed signature preview appears here.
                        </span>
                    </div>
                </div>

                <!-- Persisted Signature Preview (safe data URL only) -->
                <div
                    v-if="safeExistingPreviewUrl && !hasDrawnStrokes && activeTab === 'draw'"
                    class="border-fb-border-subtle flex flex-col gap-1 border-t px-3 py-2"
                >
                    <span class="text-fb-muted text-xs">Saved signature</span>
                    <img
                        :src="safeExistingPreviewUrl"
                        alt="Saved signature"
                        class="max-h-20 max-w-full self-start rounded border border-fb-border-subtle object-contain"
                    />
                </div>

                <!-- Optional Consent Text -->
                <p
                    v-if="consentText"
                    data-slot="signature-consent"
                    class="border-fb-border-subtle bg-fb-surface-muted/30 text-fb-muted border-t px-3 py-2 text-xs"
                >
                    {{ consentText }}
                </p>
            </div>
        </template>
    </FieldWrapper>
</template>

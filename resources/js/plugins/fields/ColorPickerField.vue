<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, shallowRef, useTemplateRef, watch } from 'vue';
import FieldWrapper from '../../components/fields/shared/FieldWrapper.vue';
import { cn } from '../../engine/cn';
import type { FieldComponentProps } from '../../types';

type ColorFormat = 'hex' | 'rgb' | 'hsl' | 'oklch';

interface RgbaColor {
    r: number;
    g: number;
    b: number;
    a: number;
}

const props = defineProps<FieldComponentProps<string | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: string | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const format = computed<ColorFormat>(() => {
    const raw = props.field.props.format;
    if (raw === 'rgb' || raw === 'hsl' || raw === 'oklch' || raw === 'hex') {
        return raw;
    }
    return 'hex';
});

const allowOpacity = computed(() => props.field.props.allowOpacity === true);

const swatches = computed<string[]>(() => {
    const raw = props.field.props.swatches;
    if (!Array.isArray(raw)) {
        return [];
    }
    return raw.filter((item): item is string => typeof item === 'string' && item.trim().length > 0);
});

const defaultPlaceholder = computed<string>(() => {
    switch (format.value) {
        case 'rgb':
            return allowOpacity.value ? 'rgba(59, 130, 246, 0.8)' : 'rgb(59, 130, 246)';
        case 'hsl':
            return allowOpacity.value ? 'hsla(217, 91%, 60%, 0.8)' : 'hsl(217, 91%, 60%)';
        case 'oklch':
            return allowOpacity.value ? 'oklch(0.62 0.21 260 / 0.8)' : 'oklch(0.62 0.21 260)';
        default:
            return allowOpacity.value ? '#3b82f6cc' : '#3b82f6';
    }
});

const draftText = shallowRef<string>(props.modelValue ?? '');
const textInputRef = useTemplateRef<HTMLInputElement>('textInput');
let isUnmounted = false;

onBeforeUnmount(() => {
    isUnmounted = true;
});

watch(
    () => props.modelValue,
    (next) => {
        const normalized = next ?? '';
        if (normalized !== draftText.value) {
            draftText.value = normalized;
        }
    },
);

function clampByte(value: number): number {
    return Math.min(255, Math.max(0, Math.round(value)));
}

function clampAlpha(value: number): number {
    return Math.min(1, Math.max(0, Math.round(value * 100) / 100));
}

function parseAlphaToken(raw: string | undefined): number | null {
    if (raw === undefined) {
        return 1;
    }
    const token = raw.trim();
    if (token.endsWith('%')) {
        const pct = Number(token.slice(0, -1));
        return Number.isFinite(pct) ? clampAlpha(pct / 100) : null;
    }
    const num = Number(token);
    return Number.isFinite(num) ? clampAlpha(num) : null;
}

function parseHexColor(raw: string): RgbaColor | null {
    const match = raw.match(/^#([0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/);
    const hex = match?.[1];
    if (!hex) {
        return null;
    }
    if (hex.length === 3 || hex.length === 4) {
        const r = Number.parseInt(`${hex[0]}${hex[0]}`, 16);
        const g = Number.parseInt(`${hex[1]}${hex[1]}`, 16);
        const b = Number.parseInt(`${hex[2]}${hex[2]}`, 16);
        const a = hex.length === 4 ? Number.parseInt(`${hex[3]}${hex[3]}`, 16) / 255 : 1;
        return { r, g, b, a: clampAlpha(a) };
    }
    const r = Number.parseInt(hex.slice(0, 2), 16);
    const g = Number.parseInt(hex.slice(2, 4), 16);
    const b = Number.parseInt(hex.slice(4, 6), 16);
    const a = hex.length === 8 ? Number.parseInt(hex.slice(6, 8), 16) / 255 : 1;
    return { r, g, b, a: clampAlpha(a) };
}

function parseRgbColor(raw: string): RgbaColor | null {
    const match = raw.match(/^rgba?\(([^)]+)\)$/i);
    const body = match?.[1]?.trim();
    if (!body) {
        return null;
    }
    const [channelsPart, alphaPart] = body.split('/');
    if (!channelsPart) {
        return null;
    }
    const parts = channelsPart
        .trim()
        .split(/[\s,]+/)
        .filter(Boolean);
    if (parts.length < 3) {
        return null;
    }
    const r = Number(parts[0]);
    const g = Number(parts[1]);
    const b = Number(parts[2]);
    if (![r, g, b].every((n) => Number.isFinite(n))) {
        return null;
    }
    const alphaRaw = alphaPart ?? parts[3];
    const a = parseAlphaToken(alphaRaw);
    if (a === null) {
        return null;
    }
    return { r: clampByte(r), g: clampByte(g), b: clampByte(b), a };
}

function hslToRgb(h: number, sPercent: number, lPercent: number): { r: number; g: number; b: number } {
    const hue = ((h % 360) + 360) % 360;
    const s = Math.min(1, Math.max(0, sPercent / 100));
    const l = Math.min(1, Math.max(0, lPercent / 100));
    const c = (1 - Math.abs(2 * l - 1)) * s;
    const x = c * (1 - Math.abs(((hue / 60) % 2) - 1));
    const m = l - c / 2;
    let r1 = 0;
    let g1 = 0;
    let b1 = 0;
    if (hue < 60) {
        r1 = c;
        g1 = x;
    } else if (hue < 120) {
        r1 = x;
        g1 = c;
    } else if (hue < 180) {
        g1 = c;
        b1 = x;
    } else if (hue < 240) {
        g1 = x;
        b1 = c;
    } else if (hue < 300) {
        r1 = x;
        b1 = c;
    } else {
        r1 = c;
        b1 = x;
    }
    return {
        r: clampByte((r1 + m) * 255),
        g: clampByte((g1 + m) * 255),
        b: clampByte((b1 + m) * 255),
    };
}

function parseHslColor(raw: string): RgbaColor | null {
    const match = raw.match(/^hsla?\(([^)]+)\)$/i);
    const body = match?.[1]?.trim();
    if (!body) {
        return null;
    }
    const [channelsPart, alphaPart] = body.split('/');
    if (!channelsPart) {
        return null;
    }
    const parts = channelsPart
        .trim()
        .split(/[\s,]+/)
        .filter(Boolean);
    if (parts.length < 3) {
        return null;
    }
    const h = Number((parts[0] ?? '').replace(/deg$/i, ''));
    const s = Number((parts[1] ?? '').replace(/%$/, ''));
    const l = Number((parts[2] ?? '').replace(/%$/, ''));
    if (![h, s, l].every((n) => Number.isFinite(n))) {
        return null;
    }
    const alphaRaw = alphaPart ?? parts[3];
    const a = parseAlphaToken(alphaRaw);
    if (a === null) {
        return null;
    }
    return { ...hslToRgb(h, s, l), a };
}

function linearToSrgb(channel: number): number {
    const clamped = Math.min(1, Math.max(0, channel));
    return clamped <= 0.0031308 ? 12.92 * clamped : 1.055 * Math.pow(clamped, 1 / 2.4) - 0.055;
}

function srgbToLinear(channel: number): number {
    const normalized = Math.min(1, Math.max(0, channel / 255));
    return normalized <= 0.04045 ? normalized / 12.92 : Math.pow((normalized + 0.055) / 1.055, 2.4);
}

function parseOklchColor(raw: string): RgbaColor | null {
    const match = raw.match(/^oklch\(([^)]+)\)$/i);
    const body = match?.[1]?.trim();
    if (!body) {
        return null;
    }
    const [channelsPart, alphaPart] = body.split('/');
    if (!channelsPart) {
        return null;
    }
    const parts = channelsPart.trim().split(/\s+/).filter(Boolean);
    if (parts.length !== 3) {
        return null;
    }
    const lToken = parts[0] ?? '';
    const cToken = parts[1] ?? '';
    const hToken = parts[2] ?? '';
    const L = lToken.endsWith('%') ? Number(lToken.slice(0, -1)) / 100 : Number(lToken);
    const C = Number(cToken);
    const H = hToken.toLowerCase() === 'none' ? 0 : Number(hToken.replace(/deg$/i, ''));
    if (![L, C, H].every((n) => Number.isFinite(n))) {
        return null;
    }
    const a = parseAlphaToken(alphaPart);
    if (a === null) {
        return null;
    }
    const rad = (H * Math.PI) / 180;
    const okA = C * Math.cos(rad);
    const okB = C * Math.sin(rad);
    const lPrime = L + 0.3963377774 * okA + 0.2158037573 * okB;
    const mPrime = L - 0.1055613458 * okA - 0.0638541728 * okB;
    const sPrime = L - 0.0894841775 * okA - 1.291485548 * okB;
    const lCubed = lPrime * lPrime * lPrime;
    const mCubed = mPrime * mPrime * mPrime;
    const sCubed = sPrime * sPrime * sPrime;
    const rLin = 4.0767416621 * lCubed - 3.3077115913 * mCubed + 0.2309699292 * sCubed;
    const gLin = -1.2684380046 * lCubed + 2.6097574011 * mCubed - 0.3413193965 * sCubed;
    const bLin = -0.0041960863 * lCubed - 0.7034186147 * mCubed + 1.707614701 * sCubed;
    return {
        r: clampByte(linearToSrgb(rLin) * 255),
        g: clampByte(linearToSrgb(gLin) * 255),
        b: clampByte(linearToSrgb(bLin) * 255),
        a,
    };
}

function parseColor(value: string | null | undefined): RgbaColor | null {
    if (!value) {
        return null;
    }
    const trimmed = value.trim();
    if (!trimmed) {
        return null;
    }
    return (
        parseHexColor(trimmed) ??
        parseRgbColor(trimmed) ??
        parseHslColor(trimmed) ??
        parseOklchColor(trimmed)
    );
}

function toHexByte(value: number): string {
    return clampByte(value).toString(16).padStart(2, '0');
}

function rgbToHex({ r, g, b }: RgbaColor): string {
    return `#${toHexByte(r)}${toHexByte(g)}${toHexByte(b)}`;
}

function rgbToHsl({ r, g, b }: RgbaColor): { h: number; s: number; l: number } {
    const rn = r / 255;
    const gn = g / 255;
    const bn = b / 255;
    const maxC = Math.max(rn, gn, bn);
    const minC = Math.min(rn, gn, bn);
    const delta = maxC - minC;
    const l = (maxC + minC) / 2;
    let h = 0;
    let s = 0;
    if (delta !== 0) {
        s = delta / (1 - Math.abs(2 * l - 1));
        if (maxC === rn) {
            h = 60 * (((gn - bn) / delta) % 6);
        } else if (maxC === gn) {
            h = 60 * ((bn - rn) / delta + 2);
        } else {
            h = 60 * ((rn - gn) / delta + 4);
        }
    }
    if (h < 0) {
        h += 360;
    }
    return {
        h: Math.round(h),
        s: Math.round(s * 100),
        l: Math.round(l * 100),
    };
}

function rgbToOklch({ r, g, b }: RgbaColor): { l: number; c: number; h: number } {
    const rLin = srgbToLinear(r);
    const gLin = srgbToLinear(g);
    const bLin = srgbToLinear(b);
    const lCone = 0.4122214708 * rLin + 0.5363325363 * gLin + 0.0514459929 * bLin;
    const mCone = 0.2119034982 * rLin + 0.6806995451 * gLin + 0.1073969566 * bLin;
    const sCone = 0.0883024619 * rLin + 0.2817188376 * gLin + 0.6299787005 * bLin;
    const lPrime = Math.cbrt(lCone);
    const mPrime = Math.cbrt(mCone);
    const sPrime = Math.cbrt(sCone);
    const L = 0.2104542553 * lPrime + 0.793617785 * mPrime - 0.0040720468 * sPrime;
    const okA = 1.9779984951 * lPrime - 2.428592205 * mPrime + 0.4505937099 * sPrime;
    const okB = 0.0259040371 * lPrime + 0.7827717662 * mPrime - 0.808675766 * sPrime;
    const C = Math.hypot(okA, okB);
    const normalizedC = C < 0.0001 ? 0 : C;
    let H = normalizedC === 0 ? 0 : (Math.atan2(okB, okA) * 180) / Math.PI;
    if (H < 0) {
        H += 360;
    }
    return {
        l: Math.round(L * 100) / 100,
        c: Math.round(normalizedC * 1000) / 1000,
        h: Math.round(H),
    };
}

function formatColor(color: RgbaColor, targetFormat: ColorFormat, includeAlpha: boolean): string {
    const alpha = clampAlpha(color.a);
    const hasAlpha = includeAlpha && alpha < 1;

    switch (targetFormat) {
        case 'rgb':
            return hasAlpha
                ? `rgba(${clampByte(color.r)}, ${clampByte(color.g)}, ${clampByte(color.b)}, ${alpha})`
                : `rgb(${clampByte(color.r)}, ${clampByte(color.g)}, ${clampByte(color.b)})`;
        case 'hsl': {
            const { h, s, l } = rgbToHsl(color);
            return hasAlpha ? `hsla(${h}, ${s}%, ${l}%, ${alpha})` : `hsl(${h}, ${s}%, ${l}%)`;
        }
        case 'oklch': {
            const { l, c, h } = rgbToOklch(color);
            return hasAlpha ? `oklch(${l} ${c} ${h} / ${alpha})` : `oklch(${l} ${c} ${h})`;
        }
        default: {
            const base = rgbToHex(color);
            return hasAlpha ? `${base}${toHexByte(alpha * 255)}` : base;
        }
    }
}

const parsedColor = computed<RgbaColor | null>(() => parseColor(props.modelValue));
const showNativePicker = computed<boolean>(() => format.value === 'hex' || parsedColor.value !== null);
const nativeHexValue = computed<string>(() => (parsedColor.value ? rgbToHex(parsedColor.value) : '#000000'));
const opacityPercent = computed<number>(() => Math.round((parsedColor.value?.a ?? 1) * 100));

function isSwatchSelected(swatch: string): boolean {
    if (!props.modelValue) {
        return false;
    }
    const currentTrimmed = props.modelValue.trim().toLowerCase();
    const swatchTrimmed = swatch.trim().toLowerCase();
    if (currentTrimmed === swatchTrimmed) {
        return true;
    }
    const parsedSwatch = parseColor(swatch);
    if (!parsedSwatch || !parsedColor.value) {
        return false;
    }
    return (
        rgbToHex(parsedSwatch) === rgbToHex(parsedColor.value) &&
        Math.abs(parsedSwatch.a - parsedColor.value.a) < 0.01
    );
}

function getSwatchCheckmarkClass(swatch: string): string {
    const parsed = parseColor(swatch);
    if (!parsed) {
        return 'text-white drop-shadow-[0_1px_1px_rgba(0,0,0,0.85)]';
    }
    const alpha = clampAlpha(parsed.a);
    const r = parsed.r * alpha + 255 * (1 - alpha);
    const g = parsed.g * alpha + 255 * (1 - alpha);
    const b = parsed.b * alpha + 255 * (1 - alpha);
    const luminance =
        0.2126 * srgbToLinear(r) +
        0.7152 * srgbToLinear(g) +
        0.0722 * srgbToLinear(b);
    return luminance > 0.179 ? 'text-neutral-900' : 'text-white';
}

function handleTextInput(event: Event): void {
    if (props.disabled || props.readonly) {
        return;
    }
    const target = event.target as HTMLInputElement;
    draftText.value = target.value;
    const trimmed = target.value.trim();
    emit('update:modelValue', trimmed === '' ? null : trimmed);
}

function handleNativeColorInput(event: Event): void {
    if (props.disabled || props.readonly) {
        return;
    }
    const target = event.target as HTMLInputElement;
    const nextRgb = parseHexColor(target.value);
    if (!nextRgb) {
        return;
    }
    const nextColor: RgbaColor = {
        ...nextRgb,
        a: allowOpacity.value ? (parsedColor.value?.a ?? 1) : 1,
    };
    const formatted = formatColor(nextColor, format.value, allowOpacity.value);
    draftText.value = formatted;
    emit('update:modelValue', formatted);
}

function handleOpacityInput(event: Event): void {
    if (props.disabled || props.readonly || !allowOpacity.value) {
        return;
    }
    const target = event.target as HTMLInputElement;
    const pct = Number(target.value);
    if (!Number.isFinite(pct)) {
        return;
    }
    const base = parsedColor.value ?? { r: 0, g: 0, b: 0, a: 1 };
    const formatted = formatColor(
        { ...base, a: clampAlpha(pct / 100) },
        format.value,
        true,
    );
    draftText.value = formatted;
    emit('update:modelValue', formatted);
}

function selectSwatch(swatch: string): void {
    if (props.disabled || props.readonly) {
        return;
    }
    draftText.value = swatch;
    emit('update:modelValue', swatch);
}

function handleClear(): void {
    if (props.disabled || props.readonly) {
        return;
    }
    draftText.value = '';
    emit('update:modelValue', null);
    void nextTick(() => {
        if (isUnmounted) {
            return;
        }
        textInputRef.value?.focus();
    });
}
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
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <div class="space-y-2.5">
                <div class="flex flex-wrap items-center gap-2">
                    <input
                        v-if="showNativePicker"
                        :id="`${id}-native`"
                        type="color"
                        :value="nativeHexValue"
                        :disabled="disabled || readonly"
                        aria-label="Choose color visually"
                        data-slot="color-native-input"
                        :class="
                            cn(
                                'fb-touch-target border-fb-border bg-fb-surface focus-visible:ring-fb-ring h-9 w-11 shrink-0 cursor-pointer rounded-[var(--radius-fb-input)] border p-0.5 focus-visible:outline-none focus-visible:ring-2',
                                (disabled || readonly) && 'cursor-not-allowed opacity-60',
                                invalid && 'border-fb-danger',
                            )
                        "
                        @input="handleNativeColorInput"
                        @focus="emit('focus', $event)"
                        @blur="emit('blur', $event)"
                    />

                    <span
                        v-else
                        aria-hidden="true"
                        data-slot="color-preview"
                        class="border-fb-border inline-flex size-9 shrink-0 rounded-[var(--radius-fb-input)] border"
                        :style="{ backgroundColor: props.modelValue ?? 'transparent' }"
                    />

                    <input
                        ref="textInput"
                        :id="id"
                        :name="field.path"
                        type="text"
                        :value="draftText"
                        :placeholder="field.placeholder ?? defaultPlaceholder"
                        :disabled="disabled"
                        :readonly="readonly"
                        :required="required"
                        autocomplete="off"
                        spellcheck="false"
                        :aria-describedby="describedBy"
                        :aria-invalid="invalid"
                        :aria-required="ariaRequired"
                        data-slot="field-input"
                        :class="cn(inputClasses, 'flex-1 font-mono tabular-nums')"
                        @input="handleTextInput"
                        @focus="emit('focus', $event)"
                        @blur="emit('blur', $event)"
                    />

                    <button
                        v-if="props.modelValue && !disabled && !readonly"
                        type="button"
                        aria-label="Clear color"
                        class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex shrink-0 items-center justify-center rounded-[var(--radius-fb-input)] px-2 text-xs underline-offset-2 hover:underline focus-visible:outline-none focus-visible:ring-2"
                        @click="handleClear"
                    >
                        Clear
                    </button>
                </div>

                <div
                    v-if="allowOpacity"
                    class="flex items-center gap-3"
                >
                    <label
                        :for="`${id}-opacity`"
                        class="text-fb-muted shrink-0 text-xs font-medium"
                    >
                        Opacity
                    </label>
                    <input
                        :id="`${id}-opacity`"
                        type="range"
                        min="0"
                        max="100"
                        step="1"
                        :value="opacityPercent"
                        :disabled="disabled || readonly"
                        :aria-valuetext="`${opacityPercent}%`"
                        data-slot="color-opacity-slider"
                        class="fb-touch-target accent-fb-primary flex-1 cursor-pointer disabled:cursor-not-allowed disabled:opacity-60"
                        @input="handleOpacityInput"
                    />
                    <span class="text-fb-foreground w-10 text-end text-xs font-medium tabular-nums">
                        {{ opacityPercent }}%
                    </span>
                </div>

                <div
                    v-if="swatches.length > 0"
                    role="group"
                    aria-label="Color swatches"
                    class="flex flex-wrap items-center gap-1.5"
                >
                    <button
                        v-for="swatch in swatches"
                        :key="swatch"
                        type="button"
                        :disabled="disabled || readonly"
                        :aria-pressed="isSwatchSelected(swatch) ? 'true' : 'false'"
                        :aria-label="`Select color ${swatch}`"
                        :class="
                            cn(
                                'fb-touch-target border-fb-border focus-visible:ring-fb-ring relative inline-flex size-7 items-center justify-center rounded-[var(--radius-fb-input)] border transition-transform motion-safe:duration-150 focus-visible:outline-none focus-visible:ring-2',
                                isSwatchSelected(swatch) && 'ring-fb-primary ring-2 ring-offset-1',
                                !disabled && !readonly && 'cursor-pointer hover:scale-105',
                                (disabled || readonly) && 'cursor-not-allowed opacity-60',
                            )
                        "
                        :style="{ backgroundColor: swatch }"
                        @click="selectSwatch(swatch)"
                    >
                        <svg
                            v-if="isSwatchSelected(swatch)"
                            aria-hidden="true"
                            :class="cn('size-3.5', getSwatchCheckmarkClass(swatch))"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="3"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        >
                            <path d="M20 6 9 17l-5-5" />
                        </svg>
                    </button>
                </div>
            </div>
        </template>
    </FieldWrapper>
</template>

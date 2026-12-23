import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    watch,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import type { BrandingReport, BrandLogo, FormBrandingSchema } from '../types/ux';

const MAX_SVG_DATA_URI_BYTES = 64 * 1024;
const MAX_PNG_DATA_URI_BYTES = 256 * 1024;
const MAX_LOGO_HEIGHT_PX = 80;
const MAX_RADIUS_REM = 2;
const MAX_RADIUS_PX = 32;

const ALLOWED_COLOR_VARS = new Set<string>([
    '--color-fb-primary',
    '--color-fb-primary-foreground',
    '--color-fb-surface',
    '--color-fb-surface-muted',
    '--color-fb-foreground',
    '--color-fb-muted',
    '--color-fb-border',
    '--color-fb-border-subtle',
    '--color-fb-ring',
    '--color-fb-danger',
    '--color-fb-danger-foreground',
    '--color-fb-warning',
    '--color-fb-warning-foreground',
    '--color-fb-success',
    '--color-fb-success-foreground',
]);

const ALLOWED_RADIUS_VARS = new Set<string>(['--radius-fb-input', '--radius-fb-card']);

const OKLCH_RE =
    /^oklch\(\s*([+-]?(?:\d+\.?\d*|\.\d+)(%?))\s+([+-]?(?:\d+\.?\d*|\.\d+))\s+([+-]?(?:\d+\.?\d*|\.\d+)(?:deg|rad|grad|turn)?)(?:\s*\/\s*([+-]?(?:\d+\.?\d*|\.\d+)(%?)))?\s*\)$/i;

const RADIUS_RE = /^(\d+(?:\.\d+)?)(rem|px)$/;
const FONT_FAMILY_RE = /^[A-Za-z0-9 _-]{1,64}$/;
const UNSAFE_CSS_CHARS_RE = /[;{}()<>\\/*\x00-\x1F\x7F]/;
const CONTROL_CHARS_RE = /[\x00-\x1F\x7F]/;
const DATA_SVG_RE = /^data:image\/svg\+xml(?:;charset=utf-8)?(?:;base64)?,/i;
const DATA_PNG_RE = /^data:image\/png;base64,/i;

export function isValidOklchColor(raw: string): boolean {
    if (typeof raw !== 'string') {
        return false;
    }
    const trimmed = raw.trim();
    if (trimmed !== raw || CONTROL_CHARS_RE.test(trimmed)) {
        return false;
    }
    const match = OKLCH_RE.exec(trimmed);
    if (!match) {
        return false;
    }
    const lightnessRaw = match[1];
    const lightnessPercent = match[2] === '%';
    const chromaRaw = match[3];
    const hueRaw = match[4];
    const alphaRaw = match[5];
    const alphaPercent = match[6] === '%';
    if (!lightnessRaw || !chromaRaw || !hueRaw) {
        return false;
    }

    const lightness = Number.parseFloat(lightnessRaw);
    const chroma = Number.parseFloat(chromaRaw);
    const hue = Number.parseFloat(hueRaw);
    if (!Number.isFinite(lightness) || !Number.isFinite(chroma) || !Number.isFinite(hue)) {
        return false;
    }
    if (lightnessPercent ? lightness < 0 || lightness > 100 : lightness < 0 || lightness > 1) {
        return false;
    }
    if (chroma < 0 || chroma > 0.5) {
        return false;
    }
    if (hue < -360 || hue > 720) {
        return false;
    }
    if (alphaRaw !== undefined) {
        const alpha = Number.parseFloat(alphaRaw);
        if (!Number.isFinite(alpha)) {
            return false;
        }
        if (alphaPercent ? alpha < 0 || alpha > 100 : alpha < 0 || alpha > 1) {
            return false;
        }
    }
    return true;
}

export function isValidBrandRadius(raw: string): boolean {
    if (typeof raw !== 'string') {
        return false;
    }
    const trimmed = raw.trim();
    if (trimmed !== raw) {
        return false;
    }
    const match = RADIUS_RE.exec(trimmed);
    if (!match || !match[1] || !match[2]) {
        return false;
    }
    const value = Number.parseFloat(match[1]);
    if (!Number.isFinite(value) || value < 0) {
        return false;
    }
    return match[2] === 'rem' ? value <= MAX_RADIUS_REM : value <= MAX_RADIUS_PX;
}

export function sanitizeBrandFontFamily(
    raw: string | null | undefined,
    allowedFonts?: readonly string[],
): string | null {
    if (typeof raw !== 'string') {
        return null;
    }
    const trimmed = raw.trim();
    if (trimmed.length === 0 || !FONT_FAMILY_RE.test(trimmed) || UNSAFE_CSS_CHARS_RE.test(trimmed)) {
        return null;
    }
    if (allowedFonts && allowedFonts.length > 0 && !allowedFonts.includes(trimmed)) {
        return null;
    }
    return trimmed === 'system-ui' ? 'system-ui' : `"${trimmed}", system-ui`;
}

export function filterSafeBrandVars(
    rawVars: Record<string, string> | null | undefined,
): Record<string, string> {
    if (!rawVars || typeof rawVars !== 'object') {
        return {};
    }
    const safe: Record<string, string> = {};
    for (const [key, value] of Object.entries(rawVars)) {
        if (typeof value !== 'string') {
            continue;
        }
        if (ALLOWED_COLOR_VARS.has(key) && isValidOklchColor(value)) {
            safe[key] = value;
        } else if (ALLOWED_RADIUS_VARS.has(key) && isValidBrandRadius(value)) {
            safe[key] = value;
        }
    }
    return safe;
}

function estimateDataUriBytes(uri: string): number {
    const commaIdx = uri.indexOf(',');
    if (commaIdx === -1) {
        return Number.POSITIVE_INFINITY;
    }
    const meta = uri.slice(0, commaIdx).toLowerCase();
    const payload = uri.slice(commaIdx + 1);
    if (meta.includes(';base64')) {
        const padding = payload.endsWith('==') ? 2 : payload.endsWith('=') ? 1 : 0;
        return Math.max(0, Math.floor((payload.length * 3) / 4) - padding);
    }
    return payload.length;
}

/**
 * Validates logo URLs for `<img>`-only rendering (SVG logos are NEVER inlined).
 * Allows relative same-origin paths, `https:` URLs (and `http:` only if matching
 * current browser origin), and byte-capped `data:image/png;base64,` / `data:image/svg+xml`.
 */
export function validateSafeLogoUrl(rawUrl: string | null | undefined): string | null {
    if (typeof rawUrl !== 'string') {
        return null;
    }
    const trimmed = rawUrl.trim();
    if (trimmed.length === 0 || trimmed !== rawUrl || CONTROL_CHARS_RE.test(trimmed)) {
        return null;
    }
    if (trimmed.includes('\\')) {
        return null;
    }

    if (DATA_PNG_RE.test(trimmed)) {
        return estimateDataUriBytes(trimmed) <= MAX_PNG_DATA_URI_BYTES ? trimmed : null;
    }
    if (DATA_SVG_RE.test(trimmed)) {
        return estimateDataUriBytes(trimmed) <= MAX_SVG_DATA_URI_BYTES ? trimmed : null;
    }
    if (trimmed.toLowerCase().startsWith('data:')) {
        return null;
    }

    if (trimmed.startsWith('/')) {
        return trimmed.startsWith('//') ? null : trimmed;
    }

    try {
        const parsed = new URL(trimmed);
        if (parsed.username !== '' || parsed.password !== '') {
            return null;
        }
        if (parsed.protocol === 'https:') {
            return parsed.toString();
        }
        if (
            parsed.protocol === 'http:' &&
            typeof window !== 'undefined' &&
            parsed.origin === window.location.origin
        ) {
            return parsed.toString();
        }
        return null;
    } catch {
        return null;
    }
}

export interface UseBrandingOptions {
    branding: MaybeRefOrGetter<FormBrandingSchema | null | undefined>;
    allowedFonts?: MaybeRefOrGetter<readonly string[] | undefined>;
    rootEl?: MaybeRefOrGetter<HTMLElement | null | undefined>;
    dark?: MaybeRefOrGetter<boolean | undefined>;
}

export interface UseBrandingReturn {
    branding: ComputedRef<FormBrandingSchema | null>;
    logo: ComputedRef<BrandLogo | null>;
    safeLogoUrl: ComputedRef<string | null>;
    fontFamily: ComputedRef<string | null>;
    cssVars: ComputedRef<Record<string, string>>;
    cssVarsDark: ComputedRef<Record<string, string>>;
    isDark: ComputedRef<boolean>;
    rootStyle: ComputedRef<Record<string, string>>;
    contrastReport: ComputedRef<BrandingReport | null>;
    detectedDark: Readonly<Ref<boolean>>;
}

export function useBranding(options: UseBrandingOptions): UseBrandingReturn {
    const branding = computed<FormBrandingSchema | null>(() => toValue(options.branding) ?? null);
    const detectedDark = shallowRef<boolean>(false);

    const cssVars = computed<Record<string, string>>(() =>
        filterSafeBrandVars(branding.value?.cssVars),
    );
    const cssVarsDark = computed<Record<string, string>>(() =>
        filterSafeBrandVars(branding.value?.cssVarsDark),
    );
    const fontFamily = computed<string | null>(() =>
        sanitizeBrandFontFamily(branding.value?.fontFamily, toValue(options.allowedFonts)),
    );
    const safeLogoUrl = computed<string | null>(() =>
        validateSafeLogoUrl(branding.value?.logo?.url),
    );
    const logo = computed<BrandLogo | null>(() => {
        const raw = branding.value?.logo;
        const url = safeLogoUrl.value;
        if (!raw || !url || typeof raw.alt !== 'string') {
            return null;
        }
        const height =
            typeof raw.height === 'number' && Number.isFinite(raw.height) && raw.height > 0
                ? Math.min(MAX_LOGO_HEIGHT_PX, Math.round(raw.height))
                : 32;
        return { url, alt: raw.alt, height };
    });
    const contrastReport = computed<BrandingReport | null>(
        () => branding.value?.contrastReport ?? null,
    );

    const isDark = computed<boolean>(() => {
        const explicit = toValue(options.dark);
        if (typeof explicit === 'boolean') {
            return explicit;
        }
        return detectedDark.value;
    });

    const rootStyle = computed<Record<string, string>>(() => {
        const style: Record<string, string> = {
            ...cssVars.value,
            ...(isDark.value ? cssVarsDark.value : {}),
        };
        if (fontFamily.value) {
            style.fontFamily = fontFamily.value;
        }
        return style;
    });

    let mediaQuery: MediaQueryList | null = null;
    let mutationObserver: MutationObserver | null = null;

    function refreshDarkDetection(): void {
        if (typeof document === 'undefined') {
            detectedDark.value = false;
            return;
        }
        const el = toValue(options.rootEl) ?? document.documentElement;
        const darkAncestor = el.closest('.dark, [data-theme="dark"]');
        const lightAncestor = el.closest('.light, [data-theme="light"]');
        if (lightAncestor && (!darkAncestor || darkAncestor.contains(lightAncestor))) {
            detectedDark.value = false;
            return;
        }
        if (darkAncestor) {
            detectedDark.value = true;
            return;
        }
        detectedDark.value = mediaQuery?.matches === true;
    }

    const onMediaChange = (): void => {
        refreshDarkDetection();
    };

    if (typeof window !== 'undefined' && typeof document !== 'undefined') {
        if (typeof window.matchMedia === 'function') {
            mediaQuery = window.matchMedia('(prefers-color-scheme: dark)');
            mediaQuery.addEventListener?.('change', onMediaChange);
        }
        refreshDarkDetection();

        if (typeof MutationObserver !== 'undefined') {
            mutationObserver = new MutationObserver(() => {
                refreshDarkDetection();
            });
            mutationObserver.observe(document.documentElement, {
                attributes: true,
                attributeFilter: ['class', 'data-theme'],
            });
        }
    }

    watch(
        () => toValue(options.rootEl),
        (nextEl) => {
            refreshDarkDetection();
            if (typeof document !== 'undefined' && nextEl && mutationObserver) {
                let cursor: HTMLElement | null = nextEl.parentElement;
                while (cursor && cursor !== document.documentElement) {
                    mutationObserver.observe(cursor, {
                        attributes: true,
                        attributeFilter: ['class', 'data-theme'],
                    });
                    cursor = cursor.parentElement;
                }
            }
        },
        { immediate: true },
    );

    if (getCurrentScope()) {
        onScopeDispose(() => {
            mediaQuery?.removeEventListener?.('change', onMediaChange);
            mediaQuery = null;
            mutationObserver?.disconnect();
            mutationObserver = null;
        });
    }

    return {
        branding,
        logo,
        safeLogoUrl,
        fontFamily,
        cssVars,
        cssVarsDark,
        isDark,
        rootStyle,
        contrastReport,
        detectedDark: readonly(detectedDark),
    };
}

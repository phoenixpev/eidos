/**
 * Zero-dependency iframe embed loader (< 3 KB gzip).
 * Strictly validates exact origins, event.source, instance IDs, and http/https redirects.
 */

// Constants intentionally inlined (aligned with @eidos/form-builder-core/embed-protocol)
// to stay standalone (no shared chunk) and <= 3 KB gzip (importing core pulls path.ts > 5 KB gzip).
const SOURCE = 'vendor-form-builder';
const VERSION = 1;
const SAFE_KEY_RE = /^[A-Za-z0-9_-]{1,120}$/;
const CTRL_RE = /[\x00-\x1F\x7F;\\]/;
const ALLOWED_INBOUND = new Set([
    'ready',
    'resize',
    'step-change',
    'validation-failed',
    'submit-success',
    'submit-error',
    'redirect',
]);

export interface MountedEmbed {
    instance: string;
    formKey: string;
    iframe: HTMLIFrameElement;
    setLocale: (locale: string) => void;
    requestResize: () => void;
    destroy: () => void;
}

function isPlain(v: unknown): v is Record<string, unknown> {
    return typeof v === 'object' && v !== null && !Array.isArray(v);
}

export function isSafeRedirectUrl(raw: unknown): raw is string {
    if (typeof raw !== 'string' || raw.length === 0 || CTRL_RE.test(raw) || raw.trim() !== raw) {
        return false;
    }
    try {
        const u = new URL(raw);
        return (
            (u.protocol === 'http:' || u.protocol === 'https:') &&
            u.username === '' &&
            u.password === ''
        );
    } catch {
        return false;
    }
}

function parseOrigin(raw: string): string | null {
    if (!raw || CTRL_RE.test(raw) || raw.includes('*')) {
        return null;
    }
    try {
        const u = new URL(raw);
        if (
            (u.protocol !== 'http:' && u.protocol !== 'https:') ||
            u.username !== '' ||
            u.password !== '' ||
            u.origin === 'null'
        ) {
            return null;
        }
        return u.origin;
    } catch {
        return null;
    }
}

function makeInstanceId(): string {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }
    return `fb-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;
}

function collectPrefill(ds: DOMStringMap): Record<string, string> {
    const out: Record<string, string> = {};
    for (const [k, v] of Object.entries(ds)) {
        if (!k.startsWith('prefill') || k.length <= 7 || typeof v !== 'string') {
            continue;
        }
        const raw = k.slice(7);
        const key = raw.charAt(0).toLowerCase() + raw.slice(1);
        if (key && key !== '__proto__' && key !== 'constructor' && key !== 'prototype') {
            out[key] = v;
        }
    }
    return out;
}

function parseAllowedRedirects(raw: string | undefined): Set<string> {
    const set = new Set<string>();
    if (!raw) {
        return set;
    }
    for (const entry of raw.split(',')) {
        const origin = parseOrigin(entry.trim());
        if (origin) {
            set.add(origin);
        }
    }
    return set;
}

export function mountEmbed(container: HTMLElement): MountedEmbed | null {
    if (typeof window === 'undefined' || container.dataset.vendorFormMounted === '1') {
        return null;
    }

    const ds = container.dataset;
    const formKey = ds.vendorForm ?? '';
    const rawSrc = ds.src ?? '';
    const appOrigin = parseOrigin(rawSrc);
    if (!SAFE_KEY_RE.test(formKey) || !appOrigin) {
        return null;
    }

    const prefix = (ds.routePrefix ?? '_form-builder').replace(/^\/+|\/+$/g, '');
    const instance = ds.instance || makeInstanceId();
    const minHeight = Math.max(100, Number.parseInt(ds.minHeight ?? '200', 10) || 200);
    const followRedirects = ds.followRedirects === 'true';
    const allowedRedirects = parseAllowedRedirects(ds.allowedRedirectOrigins);
    allowedRedirects.add(window.location.origin);
    allowedRedirects.add(appOrigin);

    const url = new URL(`${appOrigin}/${prefix}/${encodeURIComponent(formKey)}/embed`);
    url.searchParams.set('origin', window.location.origin);
    url.searchParams.set('instance', instance);
    if (ds.locale) {
        url.searchParams.set('locale', ds.locale);
    }
    if (ds.token) {
        url.searchParams.set('token', ds.token);
    }
    if (ds.consent === 'analytics') {
        url.searchParams.set('consent', 'analytics');
    }

    const iframe = document.createElement('iframe');
    iframe.src = url.toString();
    iframe.loading = 'lazy';
    iframe.style.width = '100%';
    iframe.style.border = '0';
    iframe.style.minHeight = `${minHeight}px`;
    iframe.dataset.vendorFormInstance = instance;

    const explicitTitle = ds.title?.trim() ?? '';
    iframe.title = explicitTitle || `Embedded form: ${formKey}`;
    if (!explicitTitle) {
        console.warn(`[vendor-form] Missing data-title for embedded form "${formKey}".`);
    }
    if (ds.capture === 'true') {
        iframe.allow = 'camera; microphone';
    }

    const postToIframe = (type: string, payload: Record<string, unknown>): void => {
        iframe.contentWindow?.postMessage(
            { source: SOURCE, version: VERSION, instance, formKey, type, payload },
            appOrigin,
        );
    };

    const prefill = collectPrefill(ds);

    const onMessage = (event: MessageEvent): void => {
        if (event.source !== iframe.contentWindow || event.origin !== appOrigin) {
            return;
        }
        const data = event.data;
        if (
            !isPlain(data) ||
            data.source !== SOURCE ||
            data.version !== VERSION ||
            data.instance !== instance ||
            data.formKey !== formKey ||
            typeof data.type !== 'string' ||
            !ALLOWED_INBOUND.has(data.type) ||
            !isPlain(data.payload)
        ) {
            return;
        }

        const payload = data.payload;
        if (data.type === 'ready') {
            if (!explicitTitle && typeof payload.title === 'string' && payload.title) {
                iframe.title = payload.title;
            }
            if (Object.keys(prefill).length > 0) {
                postToIframe('prefill', { values: prefill });
            }
        } else if (data.type === 'resize') {
            const h = payload.height;
            if (typeof h === 'number' && Number.isFinite(h)) {
                iframe.style.height = `${Math.max(minHeight, Math.ceil(h))}px`;
            }
        } else if (data.type === 'redirect' && followRedirects) {
            if (isSafeRedirectUrl(payload.url)) {
                const target = new URL(payload.url);
                if (allowedRedirects.has(target.origin)) {
                    window.location.assign(target.toString());
                }
            }
        }

        container.dispatchEvent(
            new CustomEvent(`vendor-form:${data.type}`, {
                detail: payload,
                bubbles: true,
            }),
        );
    };

    container.dataset.vendorFormMounted = '1';
    container.appendChild(iframe);
    window.addEventListener('message', onMessage);

    return {
        instance,
        formKey,
        iframe,
        setLocale: (locale: string) => postToIframe('set-locale', { locale }),
        requestResize: () => postToIframe('request-resize', {}),
        destroy: () => {
            window.removeEventListener('message', onMessage);
            iframe.remove();
            delete container.dataset.vendorFormMounted;
        },
    };
}

export function initEmbeds(root: ParentNode = document): MountedEmbed[] {
    if (typeof document === 'undefined') {
        return [];
    }
    const mounted: MountedEmbed[] = [];
    const nodes = root.querySelectorAll<HTMLElement>('[data-vendor-form]');
    for (const el of nodes) {
        const handle = mountEmbed(el);
        if (handle) {
            mounted.push(handle);
        }
    }
    return mounted;
}

if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => initEmbeds(), { once: true });
    } else {
        initEmbeds();
    }
}

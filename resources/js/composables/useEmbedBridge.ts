import { getCurrentScope, onScopeDispose, readonly, shallowRef, type Ref } from 'vue';
import { isPlainObject } from '../engine/path';
import type {
    EmbedBridgeOptions,
    EmbedMessage,
    EmbedMessageType,
    EmbedPayloads,
} from '../types/ux';

export const EMBED_MESSAGE_SOURCE = 'vendor-form-builder' as const;
export const EMBED_PROTOCOL_VERSION = 1 as const;
const DEFAULT_MIN_HEIGHT = 200;
const CONTROL_OR_DELIMITER_RE = /[\x00-\x1F\x7F;]/;

const VALID_MESSAGE_TYPES = new Set<EmbedMessageType>([
    'ready',
    'resize',
    'step-change',
    'validation-failed',
    'submit-success',
    'submit-error',
    'redirect',
    'prefill',
    'set-locale',
    'request-resize',
]);

const HOST_ONLY_MESSAGE_TYPES = new Set<EmbedMessageType>(['prefill']);

/**
 * Validates that a string is an exact `http:` or `https:` origin with no wildcard,
 * path, query, fragment, credentials, semicolon, or control characters.
 */
export function isValidEmbedOrigin(rawOrigin: string | null | undefined): rawOrigin is string {
    if (typeof rawOrigin !== 'string') {
        return false;
    }
    const trimmed = rawOrigin.trim();
    if (
        trimmed.length === 0 ||
        trimmed !== rawOrigin ||
        trimmed === '*' ||
        trimmed.includes('*') ||
        CONTROL_OR_DELIMITER_RE.test(trimmed)
    ) {
        return false;
    }
    try {
        const parsed = new URL(trimmed);
        if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
            return false;
        }
        if (parsed.username !== '' || parsed.password !== '') {
            return false;
        }
        return parsed.origin === trimmed && parsed.origin !== 'null';
    } catch {
        return false;
    }
}

/**
 * Validates that a redirect URL uses strictly `http:` or `https:` with no control characters
 * or embedded credentials. Rejects `javascript:`, `data:`, `vbscript:`, etc.
 */
export function isSafeEmbedRedirectUrl(rawUrl: string | null | undefined): rawUrl is string {
    if (typeof rawUrl !== 'string' || rawUrl.length === 0 || CONTROL_OR_DELIMITER_RE.test(rawUrl)) {
        return false;
    }
    if (rawUrl.trim() !== rawUrl || rawUrl.includes('\\')) {
        return false;
    }
    try {
        const parsed = new URL(rawUrl);
        if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
            return false;
        }
        return parsed.username === '' && parsed.password === '';
    } catch {
        return false;
    }
}

export function isValidEmbedMessage(
    data: unknown,
    expectedInstance: string,
    expectedFormKey: string | null = null,
): data is EmbedMessage {
    if (!isPlainObject(data)) {
        return false;
    }
    if (data.source !== EMBED_MESSAGE_SOURCE || data.version !== EMBED_PROTOCOL_VERSION) {
        return false;
    }
    if (typeof data.instance !== 'string' || data.instance !== expectedInstance) {
        return false;
    }
    if (typeof data.formKey !== 'string' || data.formKey.length === 0) {
        return false;
    }
    if (expectedFormKey !== null && data.formKey !== expectedFormKey) {
        return false;
    }
    if (typeof data.type !== 'string' || !VALID_MESSAGE_TYPES.has(data.type as EmbedMessageType)) {
        return false;
    }
    return isPlainObject(data.payload);
}

type MessageCallback<T extends EmbedMessageType> = (payload: EmbedPayloads[T]) => void;

export interface UseEmbedBridgeReturn {
    inEmbed: Readonly<Ref<boolean>>;
    parentOrigin: string | null;
    instance: string | null;
    formKey: string | null;
    post: <T extends EmbedMessageType>(type: T, payload: EmbedPayloads[T]) => boolean;
    onMessage: <T extends EmbedMessageType>(type: T, cb: MessageCallback<T>) => () => void;
    emitResize: (overrideHeight?: number) => boolean;
    requestResize: () => boolean;
    startResizeObserver: (target?: HTMLElement | null) => void;
    stopResizeObserver: () => void;
}

export function useEmbedBridge(options: EmbedBridgeOptions = {}): UseEmbedBridgeReturn {
    const validParentOrigin = isValidEmbedOrigin(options.parentOrigin)
        ? options.parentOrigin
        : null;
    const instance =
        typeof options.instance === 'string' && options.instance.length > 0
            ? options.instance
            : null;
    const formKey =
        typeof options.formKey === 'string' && options.formKey.length > 0
            ? options.formKey
            : null;
    const minHeight =
        typeof options.minHeight === 'number' && Number.isFinite(options.minHeight) && options.minHeight > 0
            ? options.minHeight
            : DEFAULT_MIN_HEIGHT;

    const isFramed =
        typeof window !== 'undefined' &&
        typeof window.parent !== 'undefined' &&
        window.parent !== window;

    const inEmbed = shallowRef<boolean>(
        isFramed && validParentOrigin !== null && instance !== null && formKey !== null,
    );

    const listeners = new Map<EmbedMessageType, Set<(payload: unknown) => void>>();
    let resizeObserver: ResizeObserver | null = null;
    let observedEl: HTMLElement | null = null;
    let resizeRafId: number | null = null;
    let lastPostedHeight = -1;

    function post<T extends EmbedMessageType>(type: T, payload: EmbedPayloads[T]): boolean {
        if (
            !inEmbed.value ||
            !validParentOrigin ||
            !instance ||
            !formKey ||
            typeof window === 'undefined' ||
            window.parent === window
        ) {
            return false;
        }
        // Iframe never transmits field values (prefill is host -> iframe only).
        if (HOST_ONLY_MESSAGE_TYPES.has(type)) {
            return false;
        }
        if (type === 'redirect') {
            const redirectUrl = (payload as { url?: unknown }).url;
            if (typeof redirectUrl !== 'string' || !isSafeEmbedRedirectUrl(redirectUrl)) {
                return false;
            }
        }
        const message: EmbedMessage<T> = {
            source: EMBED_MESSAGE_SOURCE,
            version: EMBED_PROTOCOL_VERSION,
            instance,
            formKey,
            type,
            payload,
        };
        window.parent.postMessage(message, validParentOrigin);
        return true;
    }

    function emitResize(overrideHeight?: number): boolean {
        if (typeof document === 'undefined') {
            return false;
        }
        const rawHeight =
            typeof overrideHeight === 'number' && Number.isFinite(overrideHeight)
                ? overrideHeight
                : (observedEl?.scrollHeight ?? document.documentElement.scrollHeight);
        const clamped = Math.max(minHeight, Math.ceil(rawHeight));
        if (lastPostedHeight >= 0 && Math.abs(clamped - lastPostedHeight) < 1) {
            return false;
        }
        lastPostedHeight = clamped;
        return post('resize', { height: clamped });
    }

    function requestResize(): boolean {
        return emitResize();
    }

    function scheduleResizeEmit(): void {
        if (resizeRafId !== null) {
            return;
        }
        if (typeof requestAnimationFrame === 'function') {
            resizeRafId = requestAnimationFrame(() => {
                resizeRafId = null;
                emitResize();
            });
        } else {
            emitResize();
        }
    }

    function startResizeObserver(target?: HTMLElement | null): void {
        stopResizeObserver();
        if (!inEmbed.value || typeof ResizeObserver === 'undefined' || typeof document === 'undefined') {
            return;
        }
        observedEl = target ?? document.documentElement;
        resizeObserver = new ResizeObserver(() => {
            scheduleResizeEmit();
        });
        resizeObserver.observe(observedEl);
        scheduleResizeEmit();
    }

    function stopResizeObserver(): void {
        if (resizeRafId !== null && typeof cancelAnimationFrame === 'function') {
            cancelAnimationFrame(resizeRafId);
            resizeRafId = null;
        }
        if (resizeObserver) {
            resizeObserver.disconnect();
            resizeObserver = null;
        }
        observedEl = null;
    }

    const handleWindowMessage = (event: MessageEvent): void => {
        if (!inEmbed.value || !validParentOrigin || !instance || !formKey) {
            return;
        }
        if (event.origin !== validParentOrigin) {
            return;
        }
        if (event.source !== window.parent) {
            return;
        }
        if (!isValidEmbedMessage(event.data, instance, formKey)) {
            return;
        }
        const msg = event.data;
        if (msg.type === 'request-resize') {
            emitResize();
        }
        options.onEvent?.(msg.type, msg.payload);
        const set = listeners.get(msg.type);
        if (set) {
            for (const cb of set) {
                cb(msg.payload);
            }
        }
    };

    function onMessage<T extends EmbedMessageType>(type: T, cb: MessageCallback<T>): () => void {
        let set = listeners.get(type);
        if (!set) {
            set = new Set();
            listeners.set(type, set);
        }
        const wrapped = (payload: unknown): void => {
            cb(payload as EmbedPayloads[T]);
        };
        set.add(wrapped);
        return () => {
            set?.delete(wrapped);
        };
    }

    if (typeof window !== 'undefined' && inEmbed.value) {
        window.addEventListener('message', handleWindowMessage);
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            if (typeof window !== 'undefined') {
                window.removeEventListener('message', handleWindowMessage);
            }
            stopResizeObserver();
            listeners.clear();
        });
    }

    return {
        inEmbed: readonly(inEmbed),
        parentOrigin: validParentOrigin,
        instance,
        formKey,
        post,
        onMessage,
        emitResize,
        requestResize,
        startResizeObserver,
        stopResizeObserver,
    };
}

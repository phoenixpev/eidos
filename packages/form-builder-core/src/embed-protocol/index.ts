/**
 * Zero-dependency, DOM-free embed postMessage protocol helpers (ES2022).
 * Shared by iframe loader, Vue embed bridge, and Node protocol tests.
 */
import { isPlainObject } from '../engine/path';

export const EMBED_MESSAGE_SOURCE = 'vendor-form-builder' as const;
export const EMBED_PROTOCOL_VERSION = 1 as const;

export type EmbedMessageType =
    | 'ready'
    | 'resize'
    | 'step-change'
    | 'validation-failed'
    | 'submit-success'
    | 'submit-error'
    | 'redirect'
    | 'prefill'
    | 'set-locale'
    | 'request-resize';

export interface EmbedPayloads {
    ready: { title: string; locale: string };
    resize: { height: number };
    'step-change': { step: string; index: number };
    'validation-failed': { count: number };
    'submit-success': { reference?: string; receipt: boolean };
    'submit-error': { code: string };
    redirect: { url: string };
    prefill: { values: Record<string, unknown> };
    'set-locale': { locale: string };
    'request-resize': Record<string, never>;
}

export interface EmbedMessage<T extends EmbedMessageType = EmbedMessageType> {
    source: typeof EMBED_MESSAGE_SOURCE;
    version: typeof EMBED_PROTOCOL_VERSION;
    instance: string;
    formKey: string;
    type: T;
    payload: EmbedPayloads[T];
}

const CONTROL_OR_DELIMITER_RE = /[\x00-\x1F\x7F;]/;
const ORIGIN_RE = /^(https?):\/\/(\[[0-9A-Fa-f:]+\]|[A-Za-z0-9.-]+)(?::(\d{1,5}))?$/;
const URL_SCHEME_RE = /^(https?):\/\/([^/?#\\]+)(?:[/?#].*)?$/;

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

function isValidPort(rawPort: string | undefined): boolean {
    if (rawPort === undefined) {
        return true;
    }
    const port = Number(rawPort);
    return Number.isInteger(port) && port >= 1 && port <= 65535;
}

function isDefaultPortForScheme(scheme: string, rawPort: string | undefined): boolean {
    if (rawPort === undefined) {
        return false;
    }
    return (scheme === 'http' && rawPort === '80') || (scheme === 'https' && rawPort === '443');
}

function isValidHost(host: string): boolean {
    if (host.length === 0 || host.includes('*') || host.includes('@')) {
        return false;
    }
    if (host.startsWith('[') && host.endsWith(']')) {
        return host.length > 2;
    }
    return !host.startsWith('.') && !host.endsWith('.') && !host.includes('..');
}

/**
 * Validates that a string is an exact `http:` or `https:` origin with no wildcard,
 * path, query, fragment, credentials, semicolon, control characters, or default port suffix.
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
        trimmed === 'null' ||
        CONTROL_OR_DELIMITER_RE.test(trimmed)
    ) {
        return false;
    }
    const match = ORIGIN_RE.exec(trimmed);
    if (!match) {
        return false;
    }
    const scheme = match[1];
    const host = match[2];
    const port = match[3];
    if (!scheme || !host || !isValidHost(host) || !isValidPort(port)) {
        return false;
    }
    if (isDefaultPortForScheme(scheme, port)) {
        return false;
    }
    return true;
}

/**
 * Validates that a redirect URL uses strictly `http:` or `https:` with no control characters,
 * backslashes, or embedded credentials.
 */
export function isSafeEmbedRedirectUrl(rawUrl: string | null | undefined): rawUrl is string {
    if (typeof rawUrl !== 'string' || rawUrl.length === 0 || CONTROL_OR_DELIMITER_RE.test(rawUrl)) {
        return false;
    }
    if (rawUrl.trim() !== rawUrl || rawUrl.includes('\\')) {
        return false;
    }
    const match = URL_SCHEME_RE.exec(rawUrl);
    if (!match) {
        return false;
    }
    const authority = match[2];
    if (!authority || authority.includes('@')) {
        return false;
    }
    const ipv6Match = /^(\[[0-9A-Fa-f:]+\])(?::(\d{1,5}))?$/.exec(authority);
    if (ipv6Match) {
        return isValidHost(ipv6Match[1] ?? '') && isValidPort(ipv6Match[2]);
    }
    const hostPortMatch = /^([A-Za-z0-9.-]+)(?::(\d{1,5}))?$/.exec(authority);
    if (!hostPortMatch) {
        return false;
    }
    return isValidHost(hostPortMatch[1] ?? '') && isValidPort(hostPortMatch[2]);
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
    if (
        typeof data.type !== 'string' ||
        !VALID_MESSAGE_TYPES.has(data.type as EmbedMessageType)
    ) {
        return false;
    }
    return isPlainObject(data.payload);
}

export function createEmbedMessage<T extends EmbedMessageType>(
    instance: string,
    formKey: string,
    type: T,
    payload: EmbedPayloads[T],
): EmbedMessage<T> {
    return {
        source: EMBED_MESSAGE_SOURCE,
        version: EMBED_PROTOCOL_VERSION,
        instance,
        formKey,
        type,
        payload,
    };
}

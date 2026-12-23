export type ScriptLoadErrorCode = 'script_blocked' | 'timeout' | 'network';

export interface ScriptLoadOptions {
    nonce?: string | null;
    timeoutMs?: number;
    attributes?: Record<string, string>;
    trustedTypesPolicyName?: string;
    referrerPolicy?: ReferrerPolicy;
    crossOrigin?: '' | 'anonymous' | 'use-credentials';
}

interface TrustedScriptUrlLike {
    readonly __brand?: 'TrustedScriptURL';
}

interface TrustedTypesPolicyLike {
    createScriptURL: (input: string) => TrustedScriptUrlLike | string;
}

interface TrustedTypesFactoryLike {
    createPolicy: (
        name: string,
        rules: { createScriptURL: (input: string) => string },
    ) => TrustedTypesPolicyLike;
}

const DEFAULT_SCRIPT_TIMEOUT_MS = 8_000;
const DEFAULT_TRUSTED_TYPES_POLICY = 'form-builder';
const CONTROL_CHAR_RE = /[\x00-\x1F\x7F]/;
const WHITESPACE_RE = /\s/;
const LOOPBACK_HOSTS = new Set<string>(['localhost', '127.0.0.1', '[::1]']);
const FORBIDDEN_ATTRIBUTE_NAMES = new Set<string>([
    'src',
    'nonce',
    'innerhtml',
    'outerhtml',
    'textcontent',
    'async',
    'defer',
]);

export class ScriptLoadError extends Error {
    public readonly code: ScriptLoadErrorCode;

    constructor(code: ScriptLoadErrorCode, message: string) {
        super(message);
        this.name = 'ScriptLoadError';
        this.code = code;
    }
}

const loadedScripts = new Map<string, Promise<void>>();
const trustedPolicies = new Map<string, TrustedTypesPolicyLike | null>();

function isTrustedTypesFactory(value: unknown): value is TrustedTypesFactoryLike {
    return (
        typeof value === 'object' &&
        value !== null &&
        'createPolicy' in value &&
        typeof (value as { createPolicy?: unknown }).createPolicy === 'function'
    );
}

/**
 * Validates that an external script URL is an absolute HTTP(S) URL with no control chars,
 * whitespace, or embedded credentials. Plain `http:` is permitted only for loopback hosts.
 */
export function validateScriptSrc(rawSrc: string | null | undefined): string | null {
    if (typeof rawSrc !== 'string' || rawSrc.length === 0 || rawSrc.length > 2048) {
        return null;
    }
    if (rawSrc.trim() !== rawSrc || CONTROL_CHAR_RE.test(rawSrc) || WHITESPACE_RE.test(rawSrc)) {
        return null;
    }
    if (rawSrc.startsWith('//') || rawSrc.includes('\\')) {
        return null;
    }

    let parsed: URL;
    try {
        parsed = new URL(rawSrc);
    } catch {
        return null;
    }

    if (parsed.username !== '' || parsed.password !== '') {
        return null;
    }

    const protocol = parsed.protocol.toLowerCase();
    const hostname = parsed.hostname.toLowerCase();
    if (!hostname) {
        return null;
    }
    if (protocol === 'https:') {
        return parsed.toString();
    }
    if (protocol === 'http:' && LOOPBACK_HOSTS.has(hostname)) {
        return parsed.toString();
    }

    return null;
}

/**
 * Safely appends or updates a query parameter on a validated external script URL.
 */
export function appendScriptQueryParam(src: string, key: string, value: string): string {
    const validated = validateScriptSrc(src);
    if (!validated) {
        throw new ScriptLoadError('script_blocked', 'Refusing to modify an invalid script URL.');
    }
    const parsed = new URL(validated);
    parsed.searchParams.set(key, value);
    return parsed.toString();
}

/**
 * Resolves a CSP nonce from an explicit override first, then `<meta name="csp-nonce">`.
 * Returns `null` under SSR or when no valid nonce is present.
 */
export function resolveCspNonce(explicitNonce?: string | null): string | null {
    if (typeof explicitNonce === 'string') {
        const trimmed = explicitNonce.trim();
        if (trimmed.length > 0 && !CONTROL_CHAR_RE.test(trimmed)) {
            return trimmed;
        }
    }

    if (typeof document === 'undefined') {
        return null;
    }

    const meta = document.querySelector<HTMLMetaElement>('meta[name="csp-nonce"]');
    const content = typeof meta?.content === 'string' ? meta.content.trim() : '';
    if (content.length > 0 && !CONTROL_CHAR_RE.test(content)) {
        return content;
    }

    return null;
}

function getTrustedTypesPolicy(policyName: string): TrustedTypesPolicyLike | null {
    if (typeof window === 'undefined') {
        return null;
    }

    if (trustedPolicies.has(policyName)) {
        return trustedPolicies.get(policyName) ?? null;
    }

    const rawFactory: unknown = Reflect.get(window, 'trustedTypes');
    if (!isTrustedTypesFactory(rawFactory)) {
        trustedPolicies.set(policyName, null);
        return null;
    }

    try {
        const policy = rawFactory.createPolicy(policyName, {
            createScriptURL: (input: string): string => {
                const validated = validateScriptSrc(input);
                if (!validated) {
                    throw new TypeError(`Blocked untrusted script URL: ${input}`);
                }
                return validated;
            },
        });
        trustedPolicies.set(policyName, policy);
        return policy;
    } catch {
        trustedPolicies.set(policyName, null);
        return null;
    }
}

function assignScriptSrc(
    script: HTMLScriptElement,
    validatedSrc: string,
    policyName: string,
): void {
    const policy = getTrustedTypesPolicy(policyName);
    if (policy) {
        const trustedUrl = policy.createScriptURL(validatedSrc);
        // Assign via Reflect so TrustedScriptURL passes through under strict Trusted Types
        // without resorting to `any` or unsafe assertions.
        Reflect.set(script, 'src', trustedUrl);
        return;
    }
    script.src = validatedSrc;
}

function findLoadedDomScript(validatedSrc: string): HTMLScriptElement | null {
    if (typeof document === 'undefined') {
        return null;
    }
    const scripts = document.querySelectorAll('script');
    for (const element of scripts) {
        const srcAttr = element.getAttribute('src');
        if (srcAttr === validatedSrc && element.getAttribute('data-fb-script-loaded') === 'true') {
            return element;
        }
    }
    return null;
}

/**
 * Loads an external script once per normalized `scriptSrc` with CSP nonce and Trusted Types support.
 * Safe no-op during SSR (`typeof window === 'undefined'`). Never executes inline scripts or `eval`.
 */
export function loadExternalScript(
    scriptSrc: string,
    options: ScriptLoadOptions = {},
): Promise<void> {
    if (typeof window === 'undefined' || typeof document === 'undefined') {
        return Promise.resolve();
    }

    const validatedSrc = validateScriptSrc(scriptSrc);
    if (!validatedSrc) {
        return Promise.reject(
            new ScriptLoadError('script_blocked', 'Invalid or disallowed script URL.'),
        );
    }

    const existingPromise = loadedScripts.get(validatedSrc);
    if (existingPromise) {
        return existingPromise;
    }

    if (findLoadedDomScript(validatedSrc)) {
        const resolved = Promise.resolve();
        loadedScripts.set(validatedSrc, resolved);
        return resolved;
    }

    const timeoutMs =
        typeof options.timeoutMs === 'number' && Number.isFinite(options.timeoutMs) && options.timeoutMs > 0
            ? options.timeoutMs
            : DEFAULT_SCRIPT_TIMEOUT_MS;
    const policyName = options.trustedTypesPolicyName ?? DEFAULT_TRUSTED_TYPES_POLICY;
    const nonce = resolveCspNonce(options.nonce);

    let failedSync = false;

    const promise = new Promise<void>((resolve, reject) => {
        const script = document.createElement('script');
        script.async = true;

        if (nonce) {
            script.setAttribute('nonce', nonce);
            script.nonce = nonce;
        }

        if (options.referrerPolicy) {
            script.referrerPolicy = options.referrerPolicy;
        }

        if (options.crossOrigin !== undefined) {
            script.crossOrigin = options.crossOrigin;
        }

        if (options.attributes) {
            for (const [key, value] of Object.entries(options.attributes)) {
                const lower = key.toLowerCase();
                if (
                    !lower ||
                    lower.startsWith('on') ||
                    FORBIDDEN_ATTRIBUTE_NAMES.has(lower) ||
                    CONTROL_CHAR_RE.test(value)
                ) {
                    continue;
                }
                script.setAttribute(key, value);
            }
        }

        let settled = false;
        let timeoutId: ReturnType<typeof setTimeout> | null = null;

        const cleanup = (): void => {
            if (timeoutId !== null) {
                clearTimeout(timeoutId);
                timeoutId = null;
            }
            script.removeEventListener('load', handleLoad);
            script.removeEventListener('error', handleError);
        };

        const handleLoad = (): void => {
            if (settled) {
                return;
            }
            settled = true;
            cleanup();
            script.setAttribute('data-fb-script-loaded', 'true');
            resolve();
        };

        const handleError = (): void => {
            if (settled) {
                return;
            }
            settled = true;
            failedSync = true;
            cleanup();
            loadedScripts.delete(validatedSrc);
            script.remove();
            reject(
                new ScriptLoadError(
                    'script_blocked',
                    `Failed to load bot detection script: ${validatedSrc}`,
                ),
            );
        };

        script.addEventListener('load', handleLoad, { once: true });
        script.addEventListener('error', handleError, { once: true });

        timeoutId = setTimeout(() => {
            if (settled) {
                return;
            }
            settled = true;
            failedSync = true;
            cleanup();
            loadedScripts.delete(validatedSrc);
            script.remove();
            reject(
                new ScriptLoadError(
                    'timeout',
                    `Timed out loading bot detection script after ${timeoutMs} ms.`,
                ),
            );
        }, timeoutMs);

        try {
            assignScriptSrc(script, validatedSrc, policyName);
        } catch (err) {
            if (!settled) {
                settled = true;
                failedSync = true;
                cleanup();
                loadedScripts.delete(validatedSrc);
                script.remove();
                const message = err instanceof Error ? err.message : 'Unable to assign script URL.';
                reject(new ScriptLoadError('script_blocked', message));
            }
            return;
        }

        const target = document.head ?? document.body ?? document.documentElement;
        if (!target) {
            settled = true;
            failedSync = true;
            cleanup();
            loadedScripts.delete(validatedSrc);
            reject(new ScriptLoadError('script_blocked', 'No document element available for script injection.'));
            return;
        }

        try {
            target.appendChild(script);
        } catch (err) {
            if (!settled) {
                settled = true;
                failedSync = true;
                cleanup();
                loadedScripts.delete(validatedSrc);
                script.remove();
                const message = err instanceof Error ? err.message : 'Unable to inject script element.';
                reject(new ScriptLoadError('script_blocked', message));
            }
        }
    });

    if (!failedSync) {
        loadedScripts.set(validatedSrc, promise);
    }
    return promise;
}

/**
 * Clears cached script load promises and Trusted Types policy handles (intended for unit tests).
 */
export function resetScriptLoaderCache(): void {
    loadedScripts.clear();
    trustedPolicies.clear();
}

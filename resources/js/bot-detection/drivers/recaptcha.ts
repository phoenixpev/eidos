import type {
    BotClientDriver,
    BotClientError,
    BotDetectorDescriptor,
    BotDetectorPayload,
    BotDriverContext,
    BotEndpoint,
    RecaptchaDescriptor,
} from '../../composables/useBotDetection';
import {
    ScriptLoadError,
    appendScriptQueryParam,
    loadExternalScript,
} from '../scriptLoader';

interface GrecaptchaApi {
    render: (container: HTMLElement, parameters: Record<string, unknown>) => number;
    execute: (widgetId: number, options?: { action?: string }) => Promise<string> | void;
    reset: (widgetId?: number) => void;
    ready?: (callback: () => void) => void;
}

const DEFAULT_TIMEOUT_MS = 8_000;
const readyCallbacksByKey = new Map<string, Promise<void>>();

function isRecaptchaDescriptor(descriptor: BotDetectorDescriptor): descriptor is RecaptchaDescriptor {
    return (
        descriptor.driver === 'recaptcha' &&
        typeof Reflect.get(descriptor, 'siteKey') === 'string' &&
        typeof Reflect.get(descriptor, 'scriptSrc') === 'string' &&
        typeof Reflect.get(descriptor, 'version') === 'string' &&
        typeof Reflect.get(descriptor, 'render') === 'object' &&
        Reflect.get(descriptor, 'render') !== null
    );
}

function isGrecaptchaApi(value: unknown): value is GrecaptchaApi {
    return (
        typeof value === 'object' &&
        value !== null &&
        typeof Reflect.get(value, 'render') === 'function' &&
        typeof Reflect.get(value, 'execute') === 'function' &&
        typeof Reflect.get(value, 'reset') === 'function'
    );
}

function resolveGrecaptchaApi(enterprise: boolean): GrecaptchaApi | null {
    if (typeof window === 'undefined') {
        return null;
    }
    const rawRoot: unknown = Reflect.get(window, 'grecaptcha');
    if (typeof rawRoot !== 'object' || rawRoot === null) {
        return null;
    }
    if (enterprise) {
        const enterpriseObj: unknown = Reflect.get(rawRoot, 'enterprise');
        return isGrecaptchaApi(enterpriseObj) ? enterpriseObj : null;
    }
    return isGrecaptchaApi(rawRoot) ? rawRoot : null;
}

function hashScriptUrl(input: string): string {
    let hash = 2166136261;
    for (let i = 0; i < input.length; i += 1) {
        hash ^= input.charCodeAt(i);
        hash = Math.imul(hash, 16777619);
    }
    return (hash >>> 0).toString(36);
}

function loadRecaptchaScript(
    descriptor: RecaptchaDescriptor,
    nonce: string | null,
    timeoutMs: number,
): Promise<GrecaptchaApi> {
    const isEnterprise = descriptor.version === 'enterprise';
    const existingApi = resolveGrecaptchaApi(isEnterprise);
    if (existingApi) {
        return Promise.resolve(existingApi);
    }

    const callbackName = `__fb_rc_${hashScriptUrl(descriptor.scriptSrc)}`;
    const urlWithOnload = appendScriptQueryParam(descriptor.scriptSrc, 'onload', callbackName);

    let readyPromise = readyCallbacksByKey.get(callbackName);
    if (!readyPromise) {
        readyPromise = new Promise<void>((resolve, reject) => {
            let settled = false;
            let timeoutId: ReturnType<typeof setTimeout> | null = null;

            const cleanup = (): void => {
                if (timeoutId !== null) {
                    clearTimeout(timeoutId);
                    timeoutId = null;
                }
                if (typeof window !== 'undefined') {
                    Reflect.deleteProperty(window, callbackName);
                }
            };

            const finishReady = (): void => {
                if (settled) {
                    return;
                }
                const api = resolveGrecaptchaApi(isEnterprise);
                if (api && typeof api.ready === 'function') {
                    api.ready(() => {
                        if (!settled) {
                            settled = true;
                            cleanup();
                            resolve();
                        }
                    });
                    return;
                }
                settled = true;
                cleanup();
                resolve();
            };

            timeoutId = setTimeout(() => {
                if (!settled) {
                    settled = true;
                    cleanup();
                    readyCallbacksByKey.delete(callbackName);
                    reject(new ScriptLoadError('timeout', 'Timed out waiting for reCAPTCHA ready callback.'));
                }
            }, timeoutMs);

            if (typeof window !== 'undefined') {
                Reflect.set(window, callbackName, finishReady);
            }

            loadExternalScript(urlWithOnload, { nonce, timeoutMs })
                .then(() => {
                    if (!settled && resolveGrecaptchaApi(isEnterprise)) {
                        finishReady();
                    }
                })
                .catch((err: unknown) => {
                    if (!settled) {
                        settled = true;
                        cleanup();
                        readyCallbacksByKey.delete(callbackName);
                        reject(err);
                    }
                });
        });

        readyCallbacksByKey.set(callbackName, readyPromise);
    }

    return readyPromise.then(() => {
        const api = resolveGrecaptchaApi(isEnterprise);
        if (!api) {
            readyCallbacksByKey.delete(callbackName);
            throw new ScriptLoadError('script_blocked', 'reCAPTCHA global API was not initialized.');
        }
        return api;
    });
}

function mapLoadError(err: unknown): BotClientError {
    if (err instanceof ScriptLoadError) {
        return err.code;
    }
    return 'script_blocked';
}

export function createRecaptchaDriver(): BotClientDriver {
    let descriptor: RecaptchaDescriptor | null = null;
    let context: BotDriverContext | null = null;
    let api: GrecaptchaApi | null = null;
    let widgetId: number | null = null;
    let ownedContainer: HTMLElement | null = null;
    let renderedContainer: HTMLElement | null = null;
    let currentToken: string | null = null;
    let loadError: BotClientError | null = null;
    let destroyed = false;
    let pendingCallbackResolve: ((token: string | null) => void) | null = null;
    let pendingCallbackTimeout: ReturnType<typeof setTimeout> | null = null;

    function clearPendingCallback(token: string | null, invoke = true): void {
        if (pendingCallbackTimeout !== null) {
            clearTimeout(pendingCallbackTimeout);
            pendingCallbackTimeout = null;
        }
        const resolver = pendingCallbackResolve;
        pendingCallbackResolve = null;
        if (invoke) {
            resolver?.(token);
        }
    }

    function ensureWidget(container?: HTMLElement): number | null {
        if (!api || !descriptor || !context) {
            return null;
        }
        if (widgetId !== null && !container) {
            return widgetId;
        }
        if (widgetId !== null && container && renderedContainer === container) {
            return widgetId;
        }

        let target = container;
        if (!target) {
            if (typeof document === 'undefined' || !document.body) {
                return null;
            }
            const hiddenEl = document.createElement('div');
            hiddenEl.setAttribute('data-fb-recaptcha-container', descriptor.name);
            document.body.appendChild(hiddenEl);
            ownedContainer = hiddenEl;
            target = hiddenEl;
        }

        const isScoreMode =
            descriptor.version === 'v3' ||
            (descriptor.version === 'enterprise' && descriptor.enterpriseKeyType !== 'checkbox');
        const isInvisibleV2 = descriptor.version === 'v2_invisible';
        const resolvedTheme =
            descriptor.render.theme === 'auto' ? context.colorScheme : descriptor.render.theme;

        const baseParams: Record<string, unknown> = {
            sitekey: descriptor.siteKey,
            isolated: descriptor.render.isolated,
        };

        if (isScoreMode || isInvisibleV2) {
            const badge =
                descriptor.render.badge === 'hidden' ? 'bottomright' : descriptor.render.badge;
            baseParams.size = 'invisible';
            baseParams.badge = badge;
        } else {
            baseParams.theme = resolvedTheme;
            baseParams.size = descriptor.render.size === 'compact' ? 'compact' : 'normal';
            baseParams.tabindex = 0;
        }

        if (!isScoreMode) {
            baseParams.callback = (token: string): void => {
                if (destroyed) {
                    return;
                }
                currentToken = typeof token === 'string' && token.length > 0 ? token : null;
                context?.onToken(currentToken);
                if (currentToken) {
                    context?.onStatus('verified');
                }
                clearPendingCallback(currentToken);
            };
            baseParams['expired-callback'] = (): void => {
                if (destroyed) {
                    return;
                }
                currentToken = null;
                context?.onToken(null);
                context?.onStatus('expired');
                clearPendingCallback(null);
            };
            baseParams['error-callback'] = (): void => {
                if (destroyed) {
                    return;
                }
                currentToken = null;
                context?.onToken(null);
                context?.onStatus('error');
                clearPendingCallback(null);
            };
        }

        widgetId = api.render(target, baseParams);
        renderedContainer = target;
        return widgetId;
    }

    return {
        async load(rawDescriptor: BotDetectorDescriptor, ctx: BotDriverContext): Promise<void> {
            if (!isRecaptchaDescriptor(rawDescriptor)) {
                loadError = 'unknown';
                ctx.onStatus('error');
                return;
            }

            destroyed = false;
            descriptor = rawDescriptor;
            context = ctx;
            loadError = null;

            if (typeof window === 'undefined') {
                return;
            }

            ctx.onStatus('loading');
            try {
                api = await loadRecaptchaScript(rawDescriptor, ctx.nonce, DEFAULT_TIMEOUT_MS);
                if (destroyed) {
                    return;
                }
                ctx.onStatus('ready');
            } catch (err) {
                if (destroyed) {
                    return;
                }
                loadError = mapLoadError(err);
                ctx.onStatus('error');
            }
        },

        async render(el: HTMLElement): Promise<void> {
            if (destroyed || !api || !descriptor) {
                return;
            }
            if (widgetId !== null && renderedContainer === el) {
                return;
            }
            // Clear previous widget reference when mounting into a new explicit container.
            if (ownedContainer && ownedContainer !== el) {
                ownedContainer.remove();
                ownedContainer = null;
                widgetId = null;
                renderedContainer = null;
            } else if (renderedContainer && renderedContainer !== el) {
                widgetId = null;
                renderedContainer = null;
            }
            ensureWidget(el);
        },

        async payload(endpoint: BotEndpoint): Promise<BotDetectorPayload> {
            const action = descriptor?.actions?.[endpoint];
            if (!descriptor || loadError) {
                return {
                    driver: 'recaptcha',
                    token: null,
                    ...(action ? { action } : {}),
                    error: loadError ?? 'unknown',
                };
            }

            const isScoreMode =
                descriptor.version === 'v3' ||
                (descriptor.version === 'enterprise' && descriptor.enterpriseKeyType !== 'checkbox');

            if (!isScoreMode && descriptor.version !== 'v2_invisible') {
                return {
                    driver: 'recaptcha',
                    token: currentToken,
                    ...(action ? { action } : {}),
                    ...(currentToken ? {} : { error: 'unknown' }),
                };
            }

            const id = ensureWidget();
            if (!api || id === null) {
                return {
                    driver: 'recaptcha',
                    token: null,
                    ...(action ? { action } : {}),
                    error: 'script_blocked',
                };
            }

            context?.onStatus('executing');
            if (isScoreMode) {
                try {
                    const result = await Promise.resolve(
                        api.execute(id, action ? { action } : undefined),
                    );
                    const token = typeof result === 'string' && result.length > 0 ? result : null;
                    currentToken = token;
                    context?.onToken(token);
                    context?.onStatus(token ? 'verified' : 'error');
                    return {
                        driver: 'recaptcha',
                        token,
                        ...(action ? { action } : {}),
                        ...(token ? {} : { error: 'unknown' }),
                    };
                } catch {
                    context?.onStatus('error');
                    return {
                        driver: 'recaptcha',
                        token: null,
                        ...(action ? { action } : {}),
                        error: 'network',
                    };
                }
            }

            // Invisible v2 resolves via `callback`.
            return await new Promise<BotDetectorPayload>((resolve) => {
                clearPendingCallback(null);
                pendingCallbackResolve = (token: string | null): void => {
                    resolve({
                        driver: 'recaptcha',
                        token,
                        ...(action ? { action } : {}),
                        ...(token ? {} : { error: 'expired' }),
                    });
                };
                pendingCallbackTimeout = setTimeout(() => {
                    clearPendingCallback(null, false);
                    context?.onStatus('error');
                    resolve({
                        driver: 'recaptcha',
                        token: null,
                        ...(action ? { action } : {}),
                        error: 'timeout',
                    });
                }, DEFAULT_TIMEOUT_MS);

                try {
                    api?.execute(id);
                } catch {
                    clearPendingCallback(null, false);
                    context?.onStatus('error');
                    resolve({
                        driver: 'recaptcha',
                        token: null,
                        ...(action ? { action } : {}),
                        error: 'network',
                    });
                }
            });
        },

        reset(): void {
            currentToken = null;
            clearPendingCallback(null);
            context?.onToken(null);
            if (api && widgetId !== null) {
                try {
                    api.reset(widgetId);
                } catch {
                    // Ignore provider reset errors on detached widgets.
                }
            }
        },

        destroy(): void {
            destroyed = true;
            currentToken = null;
            clearPendingCallback(null);
            if (ownedContainer) {
                ownedContainer.remove();
                ownedContainer = null;
            }
            renderedContainer = null;
            widgetId = null;
            api = null;
            context = null;
        },
    };
}

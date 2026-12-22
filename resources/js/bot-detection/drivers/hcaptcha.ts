import type {
    BotClientDriver,
    BotClientError,
    BotDetectorDescriptor,
    BotDetectorPayload,
    BotDriverContext,
    HcaptchaDescriptor,
} from '../../composables/useBotDetection';
import { ScriptLoadError, loadExternalScript } from '../scriptLoader';

interface HcaptchaExecuteResult {
    response?: string;
}

interface HcaptchaApi {
    render: (container: HTMLElement, params: Record<string, unknown>) => string;
    execute: (
        widgetId?: string,
        options?: { async?: boolean },
    ) => Promise<HcaptchaExecuteResult | string> | void;
    reset: (widgetId?: string) => void;
    remove?: (widgetId: string) => void;
}

const DEFAULT_TIMEOUT_MS = 8_000;

function isHcaptchaDescriptor(descriptor: BotDetectorDescriptor): descriptor is HcaptchaDescriptor {
    return (
        descriptor.driver === 'hcaptcha' &&
        typeof Reflect.get(descriptor, 'siteKey') === 'string' &&
        typeof Reflect.get(descriptor, 'scriptSrc') === 'string' &&
        typeof Reflect.get(descriptor, 'render') === 'object' &&
        Reflect.get(descriptor, 'render') !== null
    );
}

function isHcaptchaApi(value: unknown): value is HcaptchaApi {
    return (
        typeof value === 'object' &&
        value !== null &&
        typeof Reflect.get(value, 'render') === 'function' &&
        typeof Reflect.get(value, 'execute') === 'function' &&
        typeof Reflect.get(value, 'reset') === 'function'
    );
}

function resolveHcaptchaApi(): HcaptchaApi | null {
    if (typeof window === 'undefined') {
        return null;
    }
    const candidate: unknown = Reflect.get(window, 'hcaptcha');
    return isHcaptchaApi(candidate) ? candidate : null;
}

function extractResponseToken(result: HcaptchaExecuteResult | string | void): string | null {
    if (typeof result === 'string' && result.length > 0) {
        return result;
    }
    if (typeof result === 'object' && result !== null && typeof result.response === 'string') {
        return result.response.length > 0 ? result.response : null;
    }
    return null;
}

function mapLoadError(err: unknown): BotClientError {
    if (err instanceof ScriptLoadError) {
        return err.code;
    }
    return 'script_blocked';
}

export function createHcaptchaDriver(): BotClientDriver {
    let descriptor: HcaptchaDescriptor | null = null;
    let context: BotDriverContext | null = null;
    let api: HcaptchaApi | null = null;
    let widgetId: string | null = null;
    let renderedContainer: HTMLElement | null = null;
    let currentToken: string | null = null;
    let loadError: BotClientError | null = null;
    let destroyed = false;
    let pendingResolve: ((token: string | null) => void) | null = null;
    let pendingTimeout: ReturnType<typeof setTimeout> | null = null;

    function settlePending(token: string | null): void {
        if (pendingTimeout !== null) {
            clearTimeout(pendingTimeout);
            pendingTimeout = null;
        }
        const resolver = pendingResolve;
        pendingResolve = null;
        resolver?.(token);
    }

    return {
        async load(rawDescriptor: BotDetectorDescriptor, ctx: BotDriverContext): Promise<void> {
            if (!isHcaptchaDescriptor(rawDescriptor)) {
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

            const existing = resolveHcaptchaApi();
            if (existing) {
                api = existing;
                ctx.onStatus('ready');
                return;
            }

            ctx.onStatus('loading');
            try {
                await loadExternalScript(rawDescriptor.scriptSrc, {
                    nonce: ctx.nonce,
                    timeoutMs: DEFAULT_TIMEOUT_MS,
                });
                if (destroyed) {
                    return;
                }
                const resolved = resolveHcaptchaApi();
                if (!resolved) {
                    loadError = 'script_blocked';
                    ctx.onStatus('error');
                    return;
                }
                api = resolved;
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
            if (destroyed || !api || !descriptor || !context) {
                return;
            }

            if (widgetId !== null && renderedContainer === el) {
                return;
            }

            if (widgetId !== null) {
                if (typeof api.remove === 'function') {
                    try {
                        api.remove(widgetId);
                    } catch {
                        // Ignore provider removal errors.
                    }
                }
                widgetId = null;
                renderedContainer = null;
            }

            const resolvedTheme =
                descriptor.render.theme === 'auto' ? context.colorScheme : descriptor.render.theme;

            widgetId = api.render(el, {
                sitekey: descriptor.siteKey,
                size: descriptor.render.size,
                theme: resolvedTheme,
                callback: (token: string): void => {
                    if (destroyed) {
                        return;
                    }
                    currentToken = typeof token === 'string' && token.length > 0 ? token : null;
                    context?.onToken(currentToken);
                    if (currentToken) {
                        context?.onStatus('verified');
                    }
                    settlePending(currentToken);
                },
                'expired-callback': (): void => {
                    if (destroyed) {
                        return;
                    }
                    currentToken = null;
                    context?.onToken(null);
                    context?.onStatus('expired');
                    settlePending(null);
                },
                'error-callback': (): void => {
                    if (destroyed) {
                        return;
                    }
                    currentToken = null;
                    context?.onToken(null);
                    context?.onStatus('error');
                    settlePending(null);
                },
            });
            renderedContainer = el;
        },

        async payload(): Promise<BotDetectorPayload> {
            if (!descriptor || loadError) {
                return {
                    driver: 'hcaptcha',
                    token: null,
                    error: loadError ?? 'unknown',
                };
            }

            if (descriptor.render.size !== 'invisible') {
                return {
                    driver: 'hcaptcha',
                    token: currentToken,
                };
            }

            if (!api || widgetId === null) {
                return {
                    driver: 'hcaptcha',
                    token: null,
                    error: 'script_blocked',
                };
            }

            const currentApi = api;
            const currentWidgetId = widgetId;
            context?.onStatus('executing');
            try {
                const execResult = await new Promise<string | null>((resolve) => {
                    settlePending(null);
                    pendingResolve = resolve;
                    pendingTimeout = setTimeout(() => {
                        settlePending(null);
                    }, DEFAULT_TIMEOUT_MS);

                    Promise.resolve(currentApi.execute(currentWidgetId, { async: true }))
                        .then((raw) => {
                            const extracted = extractResponseToken(raw);
                            if (extracted) {
                                settlePending(extracted);
                            }
                        })
                        .catch(() => {
                            settlePending(null);
                        });
                });

                currentToken = execResult;
                context?.onToken(execResult);
                context?.onStatus(execResult ? 'verified' : 'error');
                return {
                    driver: 'hcaptcha',
                    token: execResult,
                    ...(execResult ? {} : { error: 'timeout' }),
                };
            } catch {
                context?.onStatus('error');
                return {
                    driver: 'hcaptcha',
                    token: null,
                    error: 'network',
                };
            }
        },

        reset(): void {
            currentToken = null;
            settlePending(null);
            context?.onToken(null);
            if (api && widgetId !== null) {
                try {
                    api.reset(widgetId);
                } catch {
                    // Ignore provider reset errors.
                }
            }
        },

        destroy(): void {
            destroyed = true;
            currentToken = null;
            settlePending(null);
            if (api && widgetId !== null && typeof api.remove === 'function') {
                try {
                    api.remove(widgetId);
                } catch {
                    // Ignore provider removal errors.
                }
            }
            renderedContainer = null;
            widgetId = null;
            api = null;
            context = null;
        },
    };
}

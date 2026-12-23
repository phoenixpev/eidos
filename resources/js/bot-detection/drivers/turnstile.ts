import type {
    BotClientDriver,
    BotClientError,
    BotDetectorDescriptor,
    BotDetectorPayload,
    BotDriverContext,
    BotEndpoint,
    TurnstileDescriptor,
} from '../../composables/useBotDetection';
import { ScriptLoadError, loadExternalScript } from '../scriptLoader';

interface TurnstileApi {
    render: (container: HTMLElement, params: Record<string, unknown>) => string;
    execute?: (widgetId: string | HTMLElement) => void;
    reset: (widgetId?: string) => void;
    remove?: (widgetId: string) => void;
}

const DEFAULT_TIMEOUT_MS = 8_000;

function isTurnstileDescriptor(descriptor: BotDetectorDescriptor): descriptor is TurnstileDescriptor {
    return (
        descriptor.driver === 'turnstile' &&
        typeof Reflect.get(descriptor, 'siteKey') === 'string' &&
        typeof Reflect.get(descriptor, 'scriptSrc') === 'string' &&
        typeof Reflect.get(descriptor, 'render') === 'object' &&
        Reflect.get(descriptor, 'render') !== null
    );
}

function isTurnstileApi(value: unknown): value is TurnstileApi {
    return (
        typeof value === 'object' &&
        value !== null &&
        typeof Reflect.get(value, 'render') === 'function' &&
        typeof Reflect.get(value, 'reset') === 'function'
    );
}

function resolveTurnstileApi(): TurnstileApi | null {
    if (typeof window === 'undefined') {
        return null;
    }
    const candidate: unknown = Reflect.get(window, 'turnstile');
    return isTurnstileApi(candidate) ? candidate : null;
}

function mapLoadError(err: unknown): BotClientError {
    if (err instanceof ScriptLoadError) {
        return err.code;
    }
    return 'script_blocked';
}

export function createTurnstileDriver(): BotClientDriver {
    let descriptor: TurnstileDescriptor | null = null;
    let context: BotDriverContext | null = null;
    let api: TurnstileApi | null = null;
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
            if (!isTurnstileDescriptor(rawDescriptor)) {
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

            const existing = resolveTurnstileApi();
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
                const resolved = resolveTurnstileApi();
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
            const submitAction = descriptor.actions?.submit;

            widgetId = api.render(el, {
                sitekey: descriptor.siteKey,
                ...(submitAction ? { action: submitAction } : {}),
                theme: resolvedTheme,
                appearance: descriptor.render.appearance,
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

        async payload(endpoint: BotEndpoint): Promise<BotDetectorPayload> {
            const action = descriptor?.actions?.[endpoint];
            if (!descriptor || loadError) {
                return {
                    driver: 'turnstile',
                    token: null,
                    ...(action ? { action } : {}),
                    error: loadError ?? 'unknown',
                };
            }

            if (currentToken) {
                return {
                    driver: 'turnstile',
                    token: currentToken,
                    ...(action ? { action } : {}),
                };
            }

            if (
                descriptor.render.appearance === 'execute' &&
                api &&
                widgetId !== null &&
                typeof api.execute === 'function'
            ) {
                const currentApi = api;
                const currentWidgetId = widgetId;
                context?.onStatus('executing');
                const executedToken = await new Promise<string | null>((resolve) => {
                    settlePending(null);
                    pendingResolve = resolve;
                    pendingTimeout = setTimeout(() => {
                        settlePending(null);
                    }, DEFAULT_TIMEOUT_MS);
                    try {
                        currentApi.execute?.(currentWidgetId);
                    } catch {
                        settlePending(null);
                    }
                });
                return {
                    driver: 'turnstile',
                    token: executedToken,
                    ...(action ? { action } : {}),
                    ...(executedToken ? {} : { error: 'timeout' }),
                };
            }

            return {
                driver: 'turnstile',
                token: null,
                ...(action ? { action } : {}),
            };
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

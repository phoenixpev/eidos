import { flushPromises } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import {
    computeHoneypotProof,
    hasLeadingZeroBits,
} from '@/bot-detection/drivers/honeypot';
import {
    ScriptLoadError,
    loadExternalScript,
    resetScriptLoaderCache,
    resolveCspNonce,
    validateScriptSrc,
} from '@/bot-detection/scriptLoader';
import {
    BOT_CLEARANCE_HEADER,
    resetBotClearanceCache,
    useBotDetection,
    type BotClientDriver,
    type BotConsentAdapter,
    type BotDetectionSchema,
    type BotDriverContext,
    type FormSchemaWithBotDetection,
} from '@/composables/useBotDetection';
import { FormHttpError } from '@/engine/http';

function makeBaseSchema(
    botDetection: BotDetectionSchema | null,
    overrides: Partial<FormSchemaWithBotDetection> = {},
): FormSchemaWithBotDetection {
    return {
        id: 'signup-form',
        version: 1,
        contextToken: 'ctx_initial',
        errorBag: 'signup-form',
        mode: 'single_page',
        endpoint: { url: '/signup', method: 'POST' },
        ui: {
            theme: 'default',
            density: 'comfortable',
            columns: 12,
            gap: 4,
            labelPosition: 'top',
            showProgress: false,
            dirtyGuard: false,
            clearWhenHidden: 'on_submit',
            timezone: 'UTC',
            wizardNavigation: 'linear',
            errorDisplay: { strategy: 'first', placement: 'inline' },
            modal: { size: 'lg', side: 'right', hideTitle: false },
        },
        validation: {
            mode: 'on_submit',
            usePrecognition: false,
            endpoint: '',
            debounceMs: 350,
        },
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 1500,
            endpoint: null,
            ttlHours: 72,
            pendingRestore: null,
        },
        drafts: {
            enabled: false,
            activeDraftId: null,
            endpoint: null,
            availableDrafts: [],
        },
        initialValues: {},
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [],
        actions: { position: 'footer', align: 'end', items: [] },
        botDetection,
        ...overrides,
    };
}

function makeBotConfig(overrides: Partial<BotDetectionSchema> = {}): BotDetectionSchema {
    return {
        version: 1,
        endpoints: { submit: 'token', verify: 'token', drafts: 'clearance' },
        verifyEndpoint: '/_form-builder/signup-form/bot/verify',
        load: 'interaction',
        clientTimeoutMs: 2000,
        detectors: [
            {
                name: 'honeypot',
                driver: 'honeypot',
                fieldName: 'website',
                nonce: 'nonce-abc',
                jsProof: { enabled: true, difficulty: 0 },
            },
            {
                name: 'fake_check',
                driver: 'fake',
                token: 'fake-pass',
            },
        ],
        stepUp: null,
        disclosure: null,
        consent: null,
        ...overrides,
    };
}

function jsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'content-type': 'application/json' },
    });
}

describe('scriptLoader', () => {
    let stagingHead: HTMLHeadElement;

    beforeEach(() => {
        resetScriptLoaderCache();
        document.head.innerHTML = '';
        stagingHead = document.createElement('head');

        const originalAppendChild = HTMLHeadElement.prototype.appendChild;
        // Intercept script injection into a detached <head> so happy-dom does not emit a
        // synchronous NotSupportedError error event when JavaScript file loading is disabled.
        vi.spyOn(HTMLHeadElement.prototype, 'appendChild').mockImplementation(function <
            T extends Node,
        >(this: Node, node: T): T {
            if (this === document.head && node instanceof HTMLScriptElement) {
                originalAppendChild.call(stagingHead, node);
                return node;
            }
            originalAppendChild.call(this, node);
            return node;
        });
    });

    afterEach(() => {
        vi.restoreAllMocks();
        resetScriptLoaderCache();
        stagingHead.innerHTML = '';
        document.head.innerHTML = '';
        vi.useRealTimers();
    });

    it('validates allowed script URLs and rejects unsafe schemes', () => {
        expect(validateScriptSrc('https://www.google.com/recaptcha/api.js?render=explicit')).toBe(
            'https://www.google.com/recaptcha/api.js?render=explicit',
        );
        expect(validateScriptSrc('http://localhost:8080/mock.js')).toBe('http://localhost:8080/mock.js');
        expect(validateScriptSrc('javascript:alert(1)')).toBeNull();
        expect(validateScriptSrc('data:text/javascript,alert(1)')).toBeNull();
        expect(validateScriptSrc('http://evil.example/script.js')).toBeNull();
        expect(validateScriptSrc('//evil.example/script.js')).toBeNull();
    });

    it('deduplicates script tags per scriptSrc and applies CSP nonce from meta tag', async () => {
        const meta = document.createElement('meta');
        meta.setAttribute('name', 'csp-nonce');
        meta.setAttribute('content', 'nonce-from-meta');
        document.head.appendChild(meta);

        expect(resolveCspNonce()).toBe('nonce-from-meta');
        expect(resolveCspNonce('explicit-nonce')).toBe('explicit-nonce');

        const url = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
        const first = loadExternalScript(url);
        const second = loadExternalScript(url);

        const scripts = stagingHead.querySelectorAll('script');
        expect(scripts).toHaveLength(1);
        const injected = scripts[0];
        expect(injected?.getAttribute('nonce')).toBe('nonce-from-meta');
        expect(injected?.nonce).toBe('nonce-from-meta');

        injected?.dispatchEvent(new Event('load'));
        await Promise.all([first, second]);
        expect(injected?.getAttribute('data-fb-script-loaded')).toBe('true');
    });

    it('applies Trusted Types createScriptURL when available', async () => {
        const createScriptURL = vi.fn((input: string) => ({
            __brand: 'TrustedScriptURL' as const,
            input,
            toString: () => input,
        }));
        const createPolicy = vi.fn(() => ({ createScriptURL }));
        const originalDescriptor = Object.getOwnPropertyDescriptor(window, 'trustedTypes');
        Object.defineProperty(window, 'trustedTypes', {
            configurable: true,
            value: { createPolicy },
        });

        try {
            const url = 'https://www.google.com/recaptcha/api.js?render=explicit&trustedtypes=true';
            const promise = loadExternalScript(url);
            expect(createPolicy).toHaveBeenCalledWith('form-builder', expect.any(Object));
            expect(createScriptURL).toHaveBeenCalledWith(url);
            const script = stagingHead.querySelector('script');
            expect(script).not.toBeNull();
            expect(script?.getAttribute('src')).toBe(url);
            script?.dispatchEvent(new Event('load'));
            await promise;
        } finally {
            if (originalDescriptor) {
                Object.defineProperty(window, 'trustedTypes', originalDescriptor);
            } else {
                Reflect.deleteProperty(window, 'trustedTypes');
            }
        }
    });

    it('evicts failed or timed-out script loads so retries can proceed', async () => {
        const url = 'https://js.hcaptcha.com/1/api.js?render=explicit';
        const first = loadExternalScript(url);
        const firstScript = stagingHead.querySelector('script');
        expect(firstScript).not.toBeNull();
        firstScript?.dispatchEvent(new Event('error'));
        await expect(first).rejects.toBeInstanceOf(ScriptLoadError);
        expect(stagingHead.querySelectorAll('script')).toHaveLength(0);

        const retry = loadExternalScript(url);
        const retryScript = stagingHead.querySelector('script');
        expect(retryScript).not.toBeNull();
        retryScript?.dispatchEvent(new Event('load'));
        await expect(retry).resolves.toBeUndefined();
    });
});

describe('honeypot proof helper', () => {
    it('checks leading zero bits accurately', () => {
        expect(hasLeadingZeroBits(new Uint8Array([0x00, 0x0f]), 12)).toBe(true);
        expect(hasLeadingZeroBits(new Uint8Array([0x00, 0x10]), 12)).toBe(false);
        expect(hasLeadingZeroBits(new Uint8Array([0xff]), 0)).toBe(true);
    });

    it('echoes nonce for difficulty 0 and computes valid SHA-256 PoW for difficulty > 0', async () => {
        expect(await computeHoneypotProof('nonce-xyz', 0)).toBe('nonce-xyz');

        if (globalThis.crypto?.subtle) {
            const proof = await computeHoneypotProof('nonce-pow', 4);
            expect(proof).not.toBeNull();
            const digest = await globalThis.crypto.subtle.digest(
                'SHA-256',
                new TextEncoder().encode(`nonce-pow:${proof}`),
            );
            expect(hasLeadingZeroBits(new Uint8Array(digest), 4)).toBe(true);
        }
    });
});

describe('useBotDetection', () => {
    beforeEach(() => {
        resetBotClearanceCache();
        resetScriptLoaderCache();
    });

    afterEach(() => {
        resetBotClearanceCache();
        vi.unstubAllGlobals();
    });

    it('returns null payload when botDetection is absent', async () => {
        const schema = ref(makeBaseSchema(null));
        const bot = useBotDetection(schema);

        expect(bot.enabled.value).toBe(false);
        expect(await bot.getPayload('submit')).toBeNull();
        bot.dispose();
    });

    it('collects honeypot and fake payloads and includes live honeypot value', async () => {
        const schema = ref(makeBaseSchema(makeBotConfig()));
        const bot = useBotDetection(schema);

        await bot.load();
        bot.setHoneypotValue('honeypot', 'bot-filled');
        const payload = await bot.getPayload('submit');

        expect(payload).toEqual({
            v: 1,
            detectors: {
                honeypot: {
                    driver: 'honeypot',
                    value: 'bot-filled',
                    nonce: 'nonce-abc',
                    proof: 'nonce-abc',
                },
                fake_check: {
                    driver: 'fake',
                    token: 'fake-pass',
                },
            },
        });
        bot.dispose();
    });

    it('gates remote detector loading behind consent and emits consent_denied when declined', async () => {
        let granted = false;
        const loadSpy = vi.fn(async () => undefined);
        const consent: BotConsentAdapter = {
            granted: vi.fn(async () => granted),
            request: vi.fn(async () => {
                granted = true;
                return true;
            }),
        };

        const schema = ref(
            makeBaseSchema(
                makeBotConfig({
                    detectors: [
                        {
                            name: 'recaptcha',
                            driver: 'recaptcha',
                            version: 'v3',
                            siteKey: 'site-1',
                            scriptSrc: 'https://www.google.com/recaptcha/api.js?render=explicit',
                            render: {
                                badge: 'hidden',
                                theme: 'auto',
                                size: 'invisible',
                                isolated: true,
                            },
                        },
                    ],
                    consent: { required: true, category: 'functional', provider: 'reCAPTCHA' },
                }),
            ),
        );

        const bot = useBotDetection(schema, {
            consent,
            loadDriver: async () => ({
                load: loadSpy,
                payload: async () => ({ driver: 'recaptcha', token: 'tok-ok' }),
            }),
        });

        await bot.load();
        expect(bot.consentRequired.value).toBe(true);
        expect(bot.status.value).toBe('consent-required');
        expect(loadSpy).not.toHaveBeenCalled();

        const deniedPayload = await bot.getPayload('submit');
        expect(deniedPayload?.detectors.recaptcha).toEqual({
            driver: 'recaptcha',
            token: null,
            error: 'consent_denied',
        });

        await bot.grantConsent();
        expect(bot.consentRequired.value).toBe(false);
        expect(loadSpy).toHaveBeenCalledTimes(1);
        const grantedPayload = await bot.getPayload('submit');
        expect(grantedPayload?.detectors.recaptcha).toEqual({
            driver: 'recaptcha',
            token: 'tok-ok',
        });
        bot.dispose();
    });

    it('deduplicates concurrent getClearance calls and retries once on HTTP 428', async () => {
        let verifyCount = 0;
        const customFetch = vi.fn<typeof fetch>(async () => {
            verifyCount += 1;
            return jsonResponse({
                clearance: `clr-${verifyCount}`,
                expiresAt: new Date(Date.now() + 600_000).toISOString(),
                scopes: ['drafts'],
            });
        });

        const schema = ref(makeBaseSchema(makeBotConfig()));
        const bot = useBotDetection(schema, { fetchImpl: customFetch });

        const [c1, c2, c3] = await Promise.all([
            bot.getClearance(),
            bot.getClearance(),
            bot.getClearance(),
        ]);
        expect(c1).toBe('clr-1');
        expect(c2).toBe('clr-1');
        expect(c3).toBe('clr-1');
        expect(customFetch).toHaveBeenCalledTimes(1);

        let draftAttempts = 0;
        const globalFetch = vi.fn<typeof fetch>(async (_input, init) => {
            draftAttempts += 1;
            const headers = new Headers(init?.headers);
            if (draftAttempts === 1) {
                expect(headers.get(BOT_CLEARANCE_HEADER)).toBe('clr-1');
                return jsonResponse({ message: 'Clearance expired', code: 'bot_clearance_required' }, 428);
            }
            expect(headers.get(BOT_CLEARANCE_HEADER)).toBe('clr-2');
            return jsonResponse({ saved: true }, 200);
        });
        vi.stubGlobal('fetch', globalFetch);

        const result = await bot.fetchWithClearance<{ saved: boolean }>('/drafts', 'drafts', {
            method: 'POST',
            body: { title: 'Draft' },
        });
        expect(result.saved).toBe(true);
        expect(draftAttempts).toBe(2);
        expect(customFetch).toHaveBeenCalledTimes(2);
        bot.dispose();
    });

    it('handles token_expired retry limit, step-up challenge, and auto-resubmit', async () => {
        const onAutoResubmit = vi.fn();
        const capturedStepUp: { ctx: BotDriverContext | null } = { ctx: null };
        const stepUpDriver: BotClientDriver = {
            load: async (_descriptor, ctx) => {
                capturedStepUp.ctx = ctx;
                ctx.onStatus('ready');
            },
            payload: async () => ({ driver: 'fake', token: 'step-ok' }),
        };

        const schema = ref(
            makeBaseSchema(
                makeBotConfig({
                    stepUp: {
                        name: 'step_fake',
                        driver: 'fake',
                        token: 'step-ok',
                        autoResubmit: true,
                    },
                }),
            ),
        );

        const bot = useBotDetection(schema, {
            onAutoResubmit,
            loadDriver: async () => stepUpDriver,
        });

        expect(await bot.handleError('bot_check_failed', { reason: 'token_expired' })).toBe('retry');
        expect(await bot.handleError('bot_check_failed', { reason: 'token_expired' })).toBe('fail');

        expect(await bot.handleError('bot_challenge_required')).toBe('challenge');
        expect(bot.challengeRequired.value).toBe(true);
        expect(bot.status.value).toBe('challenge');

        await flushPromises();
        expect(capturedStepUp.ctx).not.toBeNull();
        capturedStepUp.ctx?.onToken('solved-step-up-token');

        expect(bot.challengeRequired.value).toBe(false);
        expect(bot.status.value).toBe('verified');
        expect(onAutoResubmit).toHaveBeenCalledTimes(1);

        const payload = await bot.getPayload('submit');
        expect(payload?.stepUp).toEqual({
            name: 'step_fake',
            driver: 'fake',
            token: 'solved-step-up-token',
        });

        expect(await bot.handleError('bot_unavailable')).toBe('fail');
        expect(bot.status.value).toBe('error');
        expect(bot.error.value).toBe('bot_unavailable');
        bot.dispose();
    });

    it('rejects non-428 errors from fetchWithClearance without retrying', async () => {
        const customFetch = vi.fn<typeof fetch>(async () =>
            jsonResponse({
                clearance: 'clr-ok',
                expiresAt: new Date(Date.now() + 600_000).toISOString(),
                scopes: ['drafts'],
            }),
        );
        const globalFetch = vi.fn<typeof fetch>(async () =>
            jsonResponse({ message: 'Server error', code: 'server_error' }, 500),
        );
        vi.stubGlobal('fetch', globalFetch);

        const schema = ref(makeBaseSchema(makeBotConfig()));
        const bot = useBotDetection(schema, { fetchImpl: customFetch });

        await expect(bot.fetchWithClearance('/drafts', 'drafts', { method: 'POST' })).rejects.toBeInstanceOf(
            FormHttpError,
        );
        expect(customFetch).toHaveBeenCalledTimes(1);
        expect(globalFetch).toHaveBeenCalledTimes(1);
        bot.dispose();
    });
});

import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick, ref } from 'vue';
import FormBotDetection from '@/components/core/FormBotDetection.vue';
import {
    useBotDetection,
    type BotClientDriver,
    type BotDetectionSchema,
    type FormSchemaWithBotDetection,
} from '@/composables/useBotDetection';

function makeSchema(botDetection: BotDetectionSchema | null): FormSchemaWithBotDetection {
    return {
        id: 'contact-form',
        version: 1,
        contextToken: 'ctx_tok',
        errorBag: 'contact-form',
        mode: 'single_page',
        endpoint: { url: '/contact', method: 'POST' },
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
    };
}

function makeRecaptchaHiddenConfig(overrides: Partial<BotDetectionSchema> = {}): BotDetectionSchema {
    return {
        version: 1,
        endpoints: { submit: 'token' },
        verifyEndpoint: '/_form-builder/contact-form/bot/verify',
        load: 'interaction',
        clientTimeoutMs: 2000,
        detectors: [
            {
                name: 'honeypot',
                driver: 'honeypot',
                fieldName: 'company_url',
                nonce: 'hp-nonce',
                jsProof: { enabled: true, difficulty: 0 },
            },
            {
                name: 'recaptcha',
                driver: 'recaptcha',
                version: 'v3',
                siteKey: '6LcTestKey',
                scriptSrc: 'https://www.google.com/recaptcha/api.js?render=explicit',
                render: {
                    badge: 'hidden',
                    theme: 'auto',
                    size: 'invisible',
                    isolated: true,
                },
            },
        ],
        stepUp: {
            name: 'recaptcha_v2',
            driver: 'recaptcha',
            version: 'v2_checkbox',
            siteKey: '6LdStepUpKey',
            scriptSrc: 'https://www.google.com/recaptcha/api.js?render=explicit',
            render: {
                badge: 'bottomright',
                theme: 'auto',
                size: 'normal',
                isolated: true,
            },
            autoResubmit: true,
        },
        disclosure: null,
        consent: null,
        ...overrides,
    };
}

describe('FormBotDetection', () => {
    afterEach(() => {
        vi.restoreAllMocks();
        document.body.innerHTML = '';
    });

    it('renders nothing when bot detection is disabled', () => {
        const bot = useBotDetection(ref(makeSchema(null)));
        const wrapper = mount(FormBotDetection, { props: { bot } });
        expect(wrapper.find('[data-slot="bot-detection"]').exists()).toBe(false);
        wrapper.unmount();
        bot.dispose();
    });

    it('renders offscreen aria-hidden honeypot, live region, and enforces hidden badge disclosure', async () => {
        const errorSpy = vi.spyOn(console, 'error').mockImplementation(() => undefined);
        const bot = useBotDetection(ref(makeSchema(makeRecaptchaHiddenConfig())), {
            loadDriver: async () => ({
                load: async (_d, ctx) => ctx.onStatus('ready'),
                payload: async () => ({ driver: 'fake', token: 'ok' }),
            }),
        });

        const wrapper = mount(FormBotDetection, {
            props: { bot },
            slots: {
                // Intentionally empty disclosure override to verify enforcement.
                'bot-disclosure': '   ',
            },
        });

        const hp = wrapper.find('[data-slot="bot-honeypot"]');
        expect(hp.exists()).toBe(true);
        expect(hp.attributes('aria-hidden')).toBe('true');

        const input = hp.find('input[name="company_url"]');
        expect(input.attributes('tabindex')).toBe('-1');
        expect(input.attributes('autocomplete')).toBe('off');
        await input.setValue('spammer');
        expect(bot.honeypotValues.value.honeypot).toBe('spammer');

        const statusRegion = wrapper.find('[data-slot="bot-status"]');
        expect(statusRegion.attributes('role')).toBe('status');
        expect(statusRegion.attributes('aria-live')).toBe('polite');

        const disclosure = wrapper.find('[data-slot="bot-disclosure"]');
        expect(disclosure.exists()).toBe(true);
        expect(disclosure.text()).toContain('This site is protected by reCAPTCHA');
        const links = disclosure.findAll('a');
        expect(links).toHaveLength(2);
        expect(links[0]?.attributes('href')).toBe('https://policies.google.com/privacy');
        expect(links[1]?.attributes('href')).toBe('https://policies.google.com/terms');
        expect(errorSpy).toHaveBeenCalled();

        wrapper.unmount();
        bot.dispose();
    });

    it('focuses step-up challenge heading when challenge is required and mounts widget', async () => {
        const renderSpy = vi.fn(async () => undefined);
        const stepUpDriver: BotClientDriver = {
            load: async (_d, ctx) => ctx.onStatus('ready'),
            render: renderSpy,
            payload: async () => ({ driver: 'recaptcha', token: null }),
        };

        const bot = useBotDetection(ref(makeSchema(makeRecaptchaHiddenConfig())), {
            loadDriver: async () => stepUpDriver,
        });

        const wrapper = mount(FormBotDetection, {
            props: { bot },
            attachTo: document.body,
        });

        await bot.handleError('bot_challenge_required');
        await flushPromises();
        await nextTick();

        const challenge = wrapper.find('[data-slot="bot-challenge"]');
        expect(challenge.exists()).toBe(true);
        expect(challenge.attributes('role')).toBe('group');
        expect(challenge.attributes('aria-labelledby')).toBe('fb-contact-form-bot-challenge-heading');
        expect(challenge.attributes('aria-describedby')).toBe('fb-contact-form-bot-challenge-hint');

        const heading = challenge.find('h2');
        expect(document.activeElement).toBe(heading.element);
        expect(renderSpy).toHaveBeenCalled();

        wrapper.unmount();
        bot.dispose();
    });

    it('shows consent prompt and invokes grantConsent on click', async () => {
        const request = vi.fn(async () => true);
        const bot = useBotDetection(
            ref(
                makeSchema(
                    makeRecaptchaHiddenConfig({
                        consent: { required: true, category: 'functional', provider: 'reCAPTCHA' },
                    }),
                ),
            ),
            {
                consent: {
                    granted: async () => false,
                    request,
                },
                loadDriver: async () => ({
                    load: async (_d, ctx) => ctx.onStatus('ready'),
                    payload: async () => ({ driver: 'recaptcha', token: 'ok' }),
                }),
            },
        );

        await bot.load();
        const wrapper = mount(FormBotDetection, { props: { bot } });

        const consentBox = wrapper.find('[data-slot="bot-consent"]');
        expect(consentBox.exists()).toBe(true);
        await consentBox.find('button').trigger('click');
        await flushPromises();
        await nextTick();

        expect(request).toHaveBeenCalledWith('functional', 'reCAPTCHA');
        expect(wrapper.find('[data-slot="bot-consent"]').exists()).toBe(false);

        wrapper.unmount();
        bot.dispose();
    });
});

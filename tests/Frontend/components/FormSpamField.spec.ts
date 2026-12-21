import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { h } from 'vue';
import FormSpamField, {
    CAPTCHA_FIELD_NAMES,
    DEFAULT_CUSTOM_CAPTCHA_FIELD,
    getCaptchaFieldName,
} from '@/components/core/FormSpamField.vue';
import { DATA_SLOT } from '@/registry/constants';
import type { FormSpamConfig } from '@/types';

describe('FormSpamField', () => {
    it('exports SPAM_HONEYPOT and SPAM_CAPTCHA constants matching data-slot attributes', () => {
        expect(DATA_SLOT.SPAM_HONEYPOT).toBe('spam-honeypot');
        expect(DATA_SLOT.SPAM_CAPTCHA).toBe('spam-captcha');
        expect(DEFAULT_CUSTOM_CAPTCHA_FIELD).toBe('_spam_token');
    });

    it('renders nothing when spam config is null or undefined', () => {
        const nullWrapper = mount(FormSpamField, {
            props: { spam: null },
        });
        expect(nullWrapper.find(`[data-slot="${DATA_SLOT.SPAM_HONEYPOT}"]`).exists()).toBe(false);
        expect(nullWrapper.find(`[data-slot="${DATA_SLOT.SPAM_CAPTCHA}"]`).exists()).toBe(false);
        expect(nullWrapper.findAll('input')).toHaveLength(0);
        expect(nullWrapper.findAll('label')).toHaveLength(0);
        nullWrapper.unmount();

        const undefinedWrapper = mount(FormSpamField, {
            props: { spam: undefined },
        });
        expect(undefinedWrapper.findAll('input')).toHaveLength(0);
        undefinedWrapper.unmount();
    });

    it('renders an offscreen aria-hidden honeypot input with password-manager ignore attrs and signed hidden token', async () => {
        const spam: FormSpamConfig = {
            drivers: ['honeypot'],
            honeypot: {
                fieldName: '_fb_hp_website',
                tokenField: '_fb_hp_token',
                token: 'signed-hp-token-123',
            },
        };

        const wrapper = mount(FormSpamField, {
            props: {
                spam,
                honeypotValue: '',
            },
        });

        const container = wrapper.find(`[data-slot="${DATA_SLOT.SPAM_HONEYPOT}"]`);
        expect(container.exists()).toBe(true);
        expect(container.attributes('aria-hidden')).toBe('true');

        const style = (container.attributes('style') ?? '').replace(/\s+/g, '');
        expect(style).toContain('position:absolute');
        expect(style).toContain('inset-inline-start:-9999px');
        expect(style).toContain('width:1px');
        expect(style).toContain('height:1px');
        expect(style).toContain('overflow:hidden');

        // Zero visible label clutter
        expect(wrapper.findAll('label')).toHaveLength(0);

        const trapInput = container.find('input[name="_fb_hp_website"]');
        expect(trapInput.exists()).toBe(true);
        expect(trapInput.attributes('type')).toBe('text');
        expect(trapInput.attributes('tabindex')).toBe('-1');
        expect(trapInput.attributes('autocomplete')).toBe('new-password');
        expect(trapInput.attributes('data-1p-ignore')).toBeDefined();
        expect(trapInput.attributes('data-lpignore')).toBe('true');
        expect(trapInput.attributes('data-bwignore')).toBe('true');
        expect(trapInput.attributes('data-form-type')).toBe('other');
        expect(trapInput.attributes('aria-hidden')).toBe('true');
        expect(trapInput.attributes('required')).toBeUndefined();

        const tokenInput = container.find('input[name="_fb_hp_token"]');
        expect(tokenInput.exists()).toBe(true);
        expect(tokenInput.attributes('type')).toBe('hidden');
        expect((tokenInput.element as HTMLInputElement).value).toBe('signed-hp-token-123');

        await trapInput.setValue('bot-spam-url.example');
        expect(wrapper.emitted('update:honeypotValue')).toEqual([['bot-spam-url.example']]);

        wrapper.unmount();
    });

    it.each([
        ['empty fieldName', { fieldName: '', tokenField: '_fb_hp_token', token: 'tok' }],
        ['whitespace fieldName', { fieldName: '   ', tokenField: '_fb_hp_token', token: 'tok' }],
        ['empty tokenField', { fieldName: '_fb_hp_website', tokenField: '', token: 'tok' }],
        ['whitespace tokenField', { fieldName: '_fb_hp_website', tokenField: '  ', token: 'tok' }],
        ['identical fieldName and tokenField', { fieldName: 'same_name', tokenField: 'same_name', token: 'tok' }],
        ['identical after trim', { fieldName: ' same_name ', tokenField: 'same_name', token: 'tok' }],
        ['__proto__ fieldName', { fieldName: '__proto__', tokenField: '_fb_hp_token', token: 'tok' }],
        ['constructor tokenField', { fieldName: '_fb_hp_website', tokenField: 'constructor', token: 'tok' }],
        ['prototype fieldName', { fieldName: 'prototype', tokenField: '_fb_hp_token', token: 'tok' }],
    ])('skips rendering honeypot when config has %s', (_label, honeypot) => {
        const wrapper = mount(FormSpamField, {
            props: {
                spam: {
                    drivers: ['honeypot'],
                    honeypot,
                },
            },
        });

        expect(wrapper.find(`[data-slot="${DATA_SLOT.SPAM_HONEYPOT}"]`).exists()).toBe(false);
        expect(wrapper.findAll('input')).toHaveLength(0);
        wrapper.unmount();
    });

    it.each([
        ['turnstile', 'cf-turnstile-response'],
        ['hcaptcha', 'h-captcha-response'],
        ['recaptcha', 'g-recaptcha-response'],
        ['custom-captcha', '_spam_token'],
    ] as const)(
        'renders captcha hidden token input and provider hooks for %s',
        (provider, expectedFieldName) => {
            const spam: FormSpamConfig = {
                drivers: [provider],
                captcha: {
                    provider,
                    siteKey: `${provider}-site-key`,
                    version: provider === 'recaptcha' ? 'v3' : undefined,
                    action: provider === 'recaptcha' ? 'submit' : undefined,
                },
            };

            const wrapper = mount(FormSpamField, {
                props: {
                    spam,
                    captchaToken: 'tok-verified-456',
                },
            });

            const captchaBox = wrapper.find(`[data-slot="${DATA_SLOT.SPAM_CAPTCHA}"]`);
            expect(captchaBox.exists()).toBe(true);
            expect(captchaBox.attributes('data-form-captcha-provider')).toBe(provider);
            expect(captchaBox.attributes('data-form-captcha-sitekey')).toBe(
                `${provider}-site-key`,
            );

            if (provider === 'recaptcha') {
                expect(captchaBox.attributes('data-form-captcha-version')).toBe('v3');
                expect(captchaBox.attributes('data-form-captcha-action')).toBe('submit');
            } else {
                expect(captchaBox.attributes('data-form-captcha-version')).toBeUndefined();
                expect(captchaBox.attributes('data-form-captcha-action')).toBeUndefined();
            }

            const hiddenInput = captchaBox.find(`input[name="${expectedFieldName}"]`);
            expect(hiddenInput.exists()).toBe(true);
            expect(hiddenInput.attributes('type')).toBe('hidden');
            expect((hiddenInput.element as HTMLInputElement).value).toBe('tok-verified-456');

            // No visible labels or honeypot box
            expect(wrapper.findAll('label')).toHaveLength(0);
            expect(wrapper.find(`[data-slot="${DATA_SLOT.SPAM_HONEYPOT}"]`).exists()).toBe(false);

            wrapper.unmount();
        },
    );

    it('exposes captcha scoped slot with setToken callback emitting update:captchaToken', async () => {
        const spam: FormSpamConfig = {
            drivers: ['honeypot', 'turnstile'],
            honeypot: {
                fieldName: '_fb_hp_website',
                tokenField: '_fb_hp_token',
                token: 'hp-tok',
            },
            captcha: {
                provider: 'turnstile',
                siteKey: 'ts-key-abc',
            },
        };

        const wrapper = mount(FormSpamField, {
            props: {
                spam,
                captchaToken: '',
            },
            slots: {
                captcha: (slotProps: Record<string, unknown>) =>
                    h(
                        'button',
                        {
                            type: 'button',
                            'data-test': 'captcha-trigger',
                            'data-field': String(slotProps.fieldName ?? ''),
                            'data-sitekey': String(slotProps.siteKey ?? ''),
                            onClick: () => {
                                if (typeof slotProps.setToken === 'function') {
                                    slotProps.setToken('cf-token-xyz');
                                }
                            },
                        },
                        String(slotProps.provider ?? ''),
                    ),
            },
        });

        expect(wrapper.find(`[data-slot="${DATA_SLOT.SPAM_HONEYPOT}"]`).exists()).toBe(true);
        const trigger = wrapper.find('[data-test="captcha-trigger"]');
        expect(trigger.exists()).toBe(true);
        expect(trigger.attributes('data-field')).toBe('cf-turnstile-response');
        expect(trigger.attributes('data-sitekey')).toBe('ts-key-abc');
        expect(trigger.text()).toBe('turnstile');

        await trigger.trigger('click');
        expect(wrapper.emitted('update:captchaToken')).toEqual([['cf-token-xyz']]);

        wrapper.unmount();
    });

    it('maps known providers, falls back to _spam_token for safe custom providers, and rejects unsafe or empty keys', () => {
        expect(CAPTCHA_FIELD_NAMES).toEqual({
            turnstile: 'cf-turnstile-response',
            hcaptcha: 'h-captcha-response',
            recaptcha: 'g-recaptcha-response',
        });
        expect(getCaptchaFieldName('turnstile')).toBe('cf-turnstile-response');
        expect(getCaptchaFieldName(' turnstile ')).toBe('cf-turnstile-response');
        expect(getCaptchaFieldName('hcaptcha')).toBe('h-captcha-response');
        expect(getCaptchaFieldName('recaptcha')).toBe('g-recaptcha-response');

        expect(getCaptchaFieldName('custom-provider')).toBe('_spam_token');
        expect(getCaptchaFieldName('friendly_captcha')).toBe('_spam_token');
        expect(getCaptchaFieldName('unknown')).toBe('_spam_token');
        expect(getCaptchaFieldName('toString')).toBe('_spam_token');

        expect(getCaptchaFieldName('')).toBeNull();
        expect(getCaptchaFieldName('   ')).toBeNull();
        expect(getCaptchaFieldName('__proto__')).toBeNull();
        expect(getCaptchaFieldName('constructor')).toBeNull();
        expect(getCaptchaFieldName('prototype')).toBeNull();
        expect(getCaptchaFieldName(null)).toBeNull();
        expect(getCaptchaFieldName(undefined)).toBeNull();
    });
});

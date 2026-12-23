import { router } from '@inertiajs/vue3';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import FormAccessGate from '@/components/core/FormAccessGate.vue';
import { useBotDetection } from '@/composables/useBotDetection';
import type { FormAccessSchema } from '@/composables/useFormAccess';

vi.mock('@inertiajs/vue3', () => ({
    router: {
        reload: vi.fn(),
    },
}));

function jsonResponse(body: unknown, status = 200, headers: Record<string, string> = {}): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: {
            'content-type': 'application/json',
            ...headers,
        },
    });
}

function makePasswordAccess(overrides: Partial<FormAccessSchema> = {}): FormAccessSchema {
    return {
        state: 'locked',
        gate: 'password',
        reason: null,
        title: 'Members only',
        message: 'Enter the password to continue.',
        unlockEndpoint: '/_form-builder/alumni/access/unlock',
        ...overrides,
    };
}

describe('FormAccessGate', () => {
    afterEach(() => {
        vi.useRealTimers();
        vi.clearAllMocks();
        document.body.innerHTML = '';
    });

    it('focuses the password input on mount and toggles visibility', async () => {
        const wrapper = mount(FormAccessGate, {
            props: {
                access: makePasswordAccess(),
                contextToken: 'ctx-locked',
            },
            attachTo: document.body,
        });

        const input = wrapper.find('input[name="password"]');
        expect(input.exists()).toBe(true);
        expect(document.activeElement).toBe(input.element);
        expect(input.attributes('type')).toBe('password');
        expect(input.attributes('autocomplete')).toBe('current-password');

        const toggle = wrapper.find('button[aria-label="Show password"]');
        expect(toggle.exists()).toBe(true);
        expect(toggle.attributes('aria-pressed')).toBe('false');
        await toggle.trigger('click');
        expect(input.attributes('type')).toBe('text');
        expect(wrapper.find('button[aria-label="Show password"]').attributes('aria-pressed')).toBe('true');

        wrapper.unmount();
    });

    it('shows accessible error alert on invalid password and calls router.reload on unlock', async () => {
        let call = 0;
        const fetchImpl = vi.fn<typeof fetch>(async () => {
            call += 1;
            if (call === 1) {
                return jsonResponse(
                    {
                        message: 'Incorrect password.',
                        code: 'access_password_invalid',
                        details: { attemptsRemaining: 4 },
                    },
                    403,
                );
            }
            return jsonResponse({ granted: true, reload: true }, 200);
        });

        const wrapper = mount(FormAccessGate, {
            props: {
                access: makePasswordAccess(),
                contextToken: 'ctx-locked',
                fetchImpl,
            },
        });

        const input = wrapper.find('input[name="password"]');
        await input.setValue('wrong-pass');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        const alert = wrapper.find('[role="alert"]');
        expect(alert.exists()).toBe(true);
        expect(alert.text()).toContain('Incorrect password.');
        expect(alert.text()).toContain('4 attempts remaining.');
        expect(input.attributes('aria-invalid')).toBe('true');
        expect(input.attributes('aria-describedby')).toBe(alert.attributes('id'));

        await input.setValue('correct-pass');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(router.reload).toHaveBeenCalledTimes(1);
        expect(wrapper.emitted('unlocked')).toHaveLength(1);
        expect((input.element as HTMLInputElement).value).toBe('');

        wrapper.unmount();
    });

    it('announces lockout on 429 and updates countdown once per minute', async () => {
        vi.useFakeTimers();
        const startTime = Date.parse('2026-12-22T10:00:00.000Z');
        vi.setSystemTime(startTime);

        const fetchImpl = vi.fn<typeof fetch>(async () =>
            jsonResponse(
                {
                    message: 'Too many attempts.',
                    code: 'rate_limited',
                    details: {
                        reason: 'locked_out',
                        lockedUntil: new Date(startTime + 14 * 60_000).toISOString(),
                    },
                },
                429,
            ),
        );

        const wrapper = mount(FormAccessGate, {
            props: {
                access: makePasswordAccess(),
                contextToken: 'ctx-locked',
                fetchImpl,
                now: () => Date.now(),
            },
        });

        await wrapper.find('input[name="password"]').setValue('guess');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        const root = wrapper.find('[data-slot="access-gate"]');
        expect(root.attributes('data-state')).toBe('locked-out');
        expect(wrapper.find('input[name="password"]').attributes('disabled')).toBeDefined();
        expect(wrapper.find('[role="alert"]').exists()).toBe(false);

        const live = wrapper.find('[role="status"][aria-live="polite"]');
        expect(live.text()).toBe('Too many attempts. Try again in 14 minutes.');

        vi.advanceTimersByTime(60_000);
        await flushPromises();
        expect(live.text()).toBe('Too many attempts. Try again in 13 minutes.');

        wrapper.unmount();
    });

    it('blocks unsafe cross-origin endpoints without calling fetch', async () => {
        const fetchImpl = vi.fn<typeof fetch>();
        const wrapper = mount(FormAccessGate, {
            props: {
                access: makePasswordAccess({
                    unlockEndpoint: 'https://evil.example/steal',
                }),
                fetchImpl,
            },
        });

        const submitButton = wrapper.find('button[type="submit"]');
        expect(submitButton.attributes('disabled')).toBeDefined();
        expect(fetchImpl).not.toHaveBeenCalled();

        wrapper.unmount();
    });

    it('renders enumeration-safe invitation resend confirmation in polite live region', async () => {
        const fetchImpl = vi.fn<typeof fetch>(async () =>
            jsonResponse({ status: 'accepted' }, 202),
        );

        const wrapper = mount(FormAccessGate, {
            props: {
                access: {
                    state: 'locked',
                    gate: 'invitation',
                    reason: 'invitation_expired',
                    title: 'Invitation required',
                    message: 'Request a new invitation link below.',
                    invitationResendEndpoint: '/_form-builder/survey/invitations/resend',
                },
                contextToken: 'ctx-invite',
                fetchImpl,
            },
        });

        expect(wrapper.text()).toContain('This invitation link has expired.');
        await wrapper.find('input[type="email"]').setValue('ada@example.com');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(fetchImpl).toHaveBeenCalledTimes(1);
        const status = wrapper.find('[data-slot="access-resend-status"]');
        expect(status.exists()).toBe(true);
        expect(status.attributes('aria-live')).toBe('polite');
        expect(status.text()).toBe("If that address is on the invitation list, we've sent a new link.");
        expect(wrapper.emitted('resent')).toHaveLength(1);

        wrapper.unmount();
    });

    it('links section aria-labelledby to dynamic heading and forwards bot errors for single retry', async () => {
        const realBot = useBotDetection(
            ref({
                id: 'alumni',
                version: 1,
                contextToken: 'ctx-locked',
                errorBag: 'alumni',
                mode: 'single_page' as const,
                endpoint: { url: '/submit', method: 'POST' as const },
                ui: {
                    theme: 'default' as const,
                    density: 'comfortable' as const,
                    columns: 12,
                    gap: 4,
                    labelPosition: 'top' as const,
                    showProgress: false,
                    dirtyGuard: false,
                    clearWhenHidden: 'on_submit' as const,
                    timezone: 'UTC',
                    wizardNavigation: 'linear' as const,
                    errorDisplay: { strategy: 'first' as const, placement: 'inline' as const },
                    modal: { size: 'lg' as const, side: 'right' as const, hideTitle: false },
                },
                validation: {
                    mode: 'on_submit' as const,
                    usePrecognition: false,
                    endpoint: '',
                    debounceMs: 300,
                },
                autosave: {
                    enabled: false,
                    driver: 'null' as const,
                    debounceMs: 50,
                    endpoint: null,
                    ttlHours: 24,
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
                actions: { position: 'footer' as const, align: 'end' as const, items: [] },
                botDetection: {
                    version: 1 as const,
                    endpoints: { access_unlock: 'token' as const },
                    verifyEndpoint: '/_form-builder/alumni/bot/verify',
                    load: 'submit' as const,
                    clientTimeoutMs: 1000,
                    detectors: [{ name: 'fake', driver: 'fake', token: 'pass' }],
                    stepUp: null,
                    disclosure: null,
                    consent: null,
                },
            }),
        );
        const handleError = vi.spyOn(realBot, 'handleError').mockResolvedValueOnce('retry');
        let attempt = 0;
        const fetchImpl = vi.fn<typeof fetch>(async () => {
            attempt += 1;
            if (attempt === 1) {
                return jsonResponse(
                    {
                        message: 'Verification expired.',
                        code: 'bot_check_failed',
                        details: { reason: 'token_expired' },
                    },
                    422,
                );
            }
            return jsonResponse({ granted: true, reload: false }, 200);
        });

        const wrapper = mount(FormAccessGate, {
            props: {
                access: makePasswordAccess(),
                contextToken: 'ctx-locked',
                bot: realBot,
                fetchImpl,
            },
            global: {
                stubs: {
                    FormBotDetection: true,
                },
            },
        });

        const section = wrapper.find('section[data-slot="access-gate"]');
        const headingId = section.attributes('aria-labelledby');
        expect(headingId).toBeTruthy();
        expect(wrapper.find(`#${headingId}`).exists()).toBe(true);

        await wrapper.find('input[name="password"]').setValue('secret');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(handleError).toHaveBeenCalledWith('bot_check_failed', {
            reason: 'token_expired',
            message: 'Verification expired.',
        });
        expect(fetchImpl).toHaveBeenCalledTimes(2);
        expect(wrapper.emitted('unlocked')).toHaveLength(1);

        wrapper.unmount();
        realBot.dispose();
    });
});

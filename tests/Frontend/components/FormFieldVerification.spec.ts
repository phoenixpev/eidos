import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, ref } from 'vue';
import FormFieldVerification from '@/components/fields/shared/FormFieldVerification.vue';
import { FORM_BUILDER_PLUGIN_KEY } from '@/composables/context';
import type { FieldVerificationSchema } from '@/composables/useFieldVerification';
import { createRegistry } from '@/registry/createRegistry';

function jsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'content-type': 'application/json' },
    });
}

function makeConfig(overrides: Partial<FieldVerificationSchema> = {}): FieldVerificationSchema {
    return {
        channel: 'email',
        required: true,
        codeLength: 6,
        sendEndpoint: '/_form-builder/signup/fields/email/verification/send',
        confirmEndpoint: '/_form-builder/signup/fields/email/verification/confirm',
        ...overrides,
    };
}

describe('FormFieldVerification', () => {
    afterEach(() => {
        vi.useRealTimers();
        document.body.innerHTML = '';
    });

    it('falls back to native numeric one-time-code input, handles cooldown announcements, and confirms OTP', async () => {
        vi.useFakeTimers();
        const baseNow = Date.parse('2026-12-22T12:00:00.000Z');
        vi.setSystemTime(baseNow);

        const fetchImpl = vi.fn<typeof fetch>(async (url) => {
            if (String(url).endsWith('/send')) {
                return jsonResponse(
                    {
                        verificationId: 'ver-1',
                        status: 'sent',
                        channel: 'email',
                        targetHint: 'a•••@example.com',
                        codeLength: 6,
                        expiresAt: new Date(baseNow + 600_000).toISOString(),
                        resendAvailableAt: new Date(baseNow + 30_000).toISOString(),
                        sendsRemaining: 4,
                    },
                    202,
                );
            }
            return jsonResponse(
                {
                    status: 'verified',
                    verificationToken: 'vtok-123',
                    verifiedAt: new Date(baseNow + 5_000).toISOString(),
                    alreadySubmitted: true,
                },
                200,
            );
        });

        const fieldValue = ref('ada@example.com');
        const wrapper = mount(FormFieldVerification, {
            props: {
                fieldPath: 'email',
                fieldLabel: 'Email',
                verification: makeConfig(),
                value: fieldValue.value,
                contextToken: 'ctx-1',
                fetchImpl,
                now: () => Date.now(),
            },
            attachTo: document.body,
        });

        const verifyButton = wrapper.find('[data-slot="verification-action"]');
        expect(verifyButton.exists()).toBe(true);
        expect(verifyButton.attributes('data-form-action')).toBe('verify-email');

        await verifyButton.trigger('click');
        await flushPromises();
        await nextTick();

        const codeInput = wrapper.find('input[autocomplete="one-time-code"]');
        expect(codeInput.exists()).toBe(true);
        expect(codeInput.attributes('inputmode')).toBe('numeric');
        expect(document.activeElement).toBe(codeInput.element);

        const statusRegion = wrapper.find('[data-slot="verification-status"]');
        expect(statusRegion.text()).toBe('We sent a code to a•••@example.com.');

        // Countdown ticks do not spam live region until resend becomes available.
        vi.advanceTimersByTime(15_000);
        await nextTick();
        expect(statusRegion.text()).toBe('We sent a code to a•••@example.com.');
        const resendBtn = wrapper.find('[data-slot="verification-resend"]');
        expect(resendBtn.attributes('disabled')).toBeDefined();

        vi.advanceTimersByTime(15_000);
        await nextTick();
        expect(statusRegion.text()).toBe('You can now request a new verification code.');
        expect(resendBtn.attributes('disabled')).toBeUndefined();

        await codeInput.setValue('123456');
        const confirmBtn = wrapper
            .findAll('button')
            .find((btn) => btn.text() === 'Confirm');
        expect(confirmBtn).toBeDefined();
        await confirmBtn?.trigger('click');
        await flushPromises();
        await nextTick();

        expect(wrapper.find('[data-slot="verification"]').attributes('data-state')).toBe('verified');
        expect(wrapper.text()).toContain('Verified');
        expect(wrapper.text()).toContain('already submitted');
        expect(wrapper.emitted('verified')).toEqual([
            [{ fieldPath: 'email', token: 'vtok-123', alreadySubmitted: true }],
        ]);

        // Editing value invalidates verified state and politely announces.
        await wrapper.setProps({ value: 'other@example.com' });
        await nextTick();
        expect(wrapper.find('[data-slot="verification"]').attributes('data-state')).toBe('unverified');
        expect(statusRegion.text()).toBe('Email changed — please verify again.');
        expect(wrapper.emitted('tokenChange')?.at(-1)).toEqual([
            { fieldPath: 'email', token: null },
        ]);

        wrapper.unmount();
    });

    it('uses optional registry.resolveField("otp") component when registered', async () => {
        const CustomOtp = defineComponent({
            name: 'CustomOtpStub',
            props: ['id', 'modelValue', 'field', 'errors', 'disabled', 'readonly', 'required', 'loading'],
            emits: ['update:modelValue'],
            setup(props, { emit }) {
                return () =>
                    h('input', {
                        id: String(props.id),
                        'data-test': 'custom-otp',
                        value: String(props.modelValue ?? ''),
                        onInput: (e: Event) => {
                            const target = e.target as HTMLInputElement;
                            emit('update:modelValue', target.value);
                        },
                    });
            },
        });

        const registry = createRegistry({ fields: { otp: CustomOtp } });
        const fetchImpl = vi.fn<typeof fetch>(async () =>
            jsonResponse(
                {
                    verificationId: 'ver-otp',
                    status: 'sent',
                    channel: 'email',
                    targetHint: 'a•••@example.com',
                    codeLength: 6,
                    expiresAt: new Date(Date.now() + 600_000).toISOString(),
                    resendAvailableAt: new Date(Date.now() + 30_000).toISOString(),
                    sendsRemaining: 3,
                },
                202,
            ),
        );

        const wrapper = mount(FormFieldVerification, {
            props: {
                fieldPath: 'email',
                verification: makeConfig(),
                value: 'ada@example.com',
                fetchImpl,
            },
            global: {
                provide: {
                    [FORM_BUILDER_PLUGIN_KEY as symbol]: { registry },
                },
            },
        });

        await wrapper.find('[data-slot="verification-action"]').trigger('click');
        await flushPromises();
        expect(wrapper.find('[data-test="custom-otp"]').exists()).toBe(true);

        wrapper.unmount();
    });

    it('transitions to locked on 423 exhausted attempts and exposes focusVerify', async () => {
        let step = 0;
        const fetchImpl = vi.fn<typeof fetch>(async () => {
            step += 1;
            if (step === 1) {
                return jsonResponse(
                    {
                        verificationId: 'ver-lock',
                        status: 'sent',
                        channel: 'email',
                        targetHint: 'a•••@example.com',
                        codeLength: 6,
                        expiresAt: new Date(Date.now() + 600_000).toISOString(),
                        resendAvailableAt: new Date(Date.now() + 30_000).toISOString(),
                        sendsRemaining: 2,
                    },
                    202,
                );
            }
            return jsonResponse(
                {
                    message: 'Too many incorrect codes. Request a new code.',
                    code: 'verification_invalid',
                    details: { reason: 'attempts_exhausted', attemptsRemaining: 0 },
                },
                423,
            );
        });

        const wrapper = mount(FormFieldVerification, {
            props: {
                fieldPath: 'email',
                verification: makeConfig(),
                value: 'ada@example.com',
                fetchImpl,
            },
            attachTo: document.body,
        });

        wrapper.vm.focusVerify();
        expect(document.activeElement).toBe(wrapper.find('[data-slot="verification-action"]').element);

        await wrapper.find('[data-slot="verification-action"]').trigger('click');
        await flushPromises();
        await wrapper.find('input[autocomplete="one-time-code"]').setValue('000000');
        await wrapper
            .findAll('button')
            .find((btn) => btn.text() === 'Confirm')
            ?.trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-slot="verification"]').attributes('data-state')).toBe('locked');
        expect(wrapper.find('[role="alert"]').text()).toContain('Too many incorrect codes');

        wrapper.unmount();
    });

    it('aborts pending WebOTP requests on unmount', async () => {
        let capturedSignal: AbortSignal | undefined;
        const getMock = vi.fn((opts?: CredentialRequestOptions) => {
            capturedSignal = opts?.signal;
            return new Promise<Credential | null>(() => undefined);
        });

        const originalDescriptor = Object.getOwnPropertyDescriptor(navigator, 'credentials');
        Object.defineProperty(navigator, 'credentials', {
            configurable: true,
            value: { get: getMock },
        });

        const fetchImpl = vi.fn<typeof fetch>(async () =>
            jsonResponse(
                {
                    verificationId: 'ver-sms',
                    status: 'sent',
                    channel: 'sms',
                    targetHint: '•••• 1234',
                    codeLength: 6,
                    expiresAt: new Date(Date.now() + 600_000).toISOString(),
                    resendAvailableAt: new Date(Date.now() + 30_000).toISOString(),
                    sendsRemaining: 3,
                },
                202,
            ),
        );

        try {
            const wrapper = mount(FormFieldVerification, {
                props: {
                    fieldPath: 'mobile',
                    fieldLabel: 'Mobile',
                    verification: makeConfig({ channel: 'sms' }),
                    value: '+447700900123',
                    fetchImpl,
                },
            });

            await wrapper.find('[data-slot="verification-action"]').trigger('click');
            await flushPromises();

            expect(getMock).toHaveBeenCalledTimes(1);
            expect(capturedSignal?.aborted).toBe(false);

            wrapper.unmount();
            expect(capturedSignal?.aborted).toBe(true);
        } finally {
            if (originalDescriptor) {
                Object.defineProperty(navigator, 'credentials', originalDescriptor);
            } else {
                Reflect.deleteProperty(navigator, 'credentials');
            }
        }
    });
});

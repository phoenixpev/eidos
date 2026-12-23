import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import FormReferenceDisplay from '@/components/core/FormReferenceDisplay.vue';
import FormResumeLaterDialog from '@/components/core/FormResumeLaterDialog.vue';
import FormResumeSupersededBanner from '@/components/core/FormResumeSupersededBanner.vue';
import {
    RESUME_SESSION_SUPERSEDED_CODE,
    useGuestResume,
} from '@/composables/useGuestResume';
import {
    BOT_CLEARANCE_HEADER,
    CONTEXT_TOKEN_HEADER,
    FORM_BUILDER_HEADER,
} from '@/engine/http';
import type { FieldSchema, SchemaNode } from '@/types/schema';

function jsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'content-type': 'application/json' },
    });
}

function makeField(overrides: Partial<FieldSchema>): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        name: 'field',
        path: 'field',
        label: 'Field',
        placeholder: null,
        hint: null,
        tooltip: null,
        prefix: null,
        suffix: null,
        icon: null,
        copyable: false,
        columnSpan: null,
        columnStart: null,
        labelPosition: null,
        wrapperClass: null,
        inputClass: null,
        default: null,
        required: false,
        disabled: false,
        readonly: false,
        clearWhenHidden: null,
        validateOn: null,
        validationDebounceMs: null,
        errorDisplay: null,
        inputMask: null,
        unmaskOnSubmit: false,
        deprecated: null,
        conditions: { visible: null, disabled: null, readonly: null, required: null, fetch: null },
        overrides: [],
        props: {},
        options: [],
        remote: null,
        ...overrides,
    };
}

function getDialogEl(): HTMLElement | null {
    return document.body.querySelector<HTMLElement>('[data-slot="resume-later-dialog"]');
}

function clearCookies(): void {
    document.cookie = 'XSRF-TOKEN=; Max-Age=0; path=/';
}

describe('useGuestResume', () => {
    afterEach(() => {
        clearCookies();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        document.head.querySelectorAll('meta[name="csrf-token"]').forEach((el) => el.remove());
    });

    it('sends draft payload with context/CSRF/form-builder headers, browser timezone, and stripped excludeFromDrafts fields', async () => {
        document.cookie = 'XSRF-TOKEN=test-xsrf-token; path=/';
        const expectedTz = Intl.DateTimeFormat().resolvedOptions().timeZone;

        const schemaNodes: SchemaNode[] = [
            makeField({ name: 'full_name', path: 'full_name' }),
            makeField({ name: 'secret_pin', path: 'secret_pin', excludeFromDrafts: true }),
            makeField({ name: 'password', path: 'password', component: 'password' }),
            makeField({
                name: 'tax_id',
                path: 'tax_id',
                masked: {
                    display: '••••6789',
                    maskToken: 'mask-tok-1',
                    revealable: false,
                    reasonRequired: false,
                    remaskAfterSeconds: 30,
                    hasValue: true,
                },
            }),
            {
                nodeType: 'container',
                component: 'repeater',
                name: 'members',
                path: 'members',
                label: 'Members',
                description: null,
                icon: null,
                columnSpan: null,
                columnStart: null,
                disabled: false,
                readonly: false,
                conditions: { visible: null, disabled: null, readonly: null },
                props: {},
                children: [
                    makeField({ name: 'name', path: '$.name' }),
                    makeField({ name: 'ssn', path: '$.ssn', excludeFromDrafts: true }),
                ],
            },
        ];

        const fetchImpl = vi.fn<typeof fetch>(async () =>
            jsonResponse(
                {
                    message: 'Resume link sent.',
                    maskedEmail: 'a•••@e•••.com',
                    expiresAt: '2027-01-21T12:00:00Z',
                },
                202,
            ),
        );

        const resume = useGuestResume({
            config: {
                enabled: true,
                endpoint: '/_form-builder/apply/resume-links',
                resendEndpoint: '/_form-builder/apply/resume-links/resend',
                bound: null,
                askReminderConsent: true,
            },
            contextToken: 'ctx-token-123',
            schemaNodes,
            excludePaths: ['internal.token'],
            getValues: () => ({
                full_name: 'Ada Lovelace',
                secret_pin: '9999',
                password: 'hunter2',
                tax_id: '123-45-6789',
                internal: { token: 'drop-me', keep: 'yes' },
                members: [
                    { name: 'Grace', ssn: '111-11-1111' },
                    { name: 'Alan', ssn: '222-22-2222' },
                ],
            }),
            getActiveStep: () => 'details',
            returnUrl: '/apply?step=2',
            fetchImpl,
        });

        expect(resume.status.value).toBe('idle');
        expect(resume.maskedEmail.value).toBeNull();
        expect(resume.superseded.value).toBe(false);

        const promise = resume.send('ada@example.com', {
            reminderConsent: true,
            botClearance: 'clearance-abc',
        });
        expect(resume.status.value).toBe('sending');

        const result = await promise;
        expect(result?.maskedEmail).toBe('a•••@e•••.com');
        expect(resume.status.value).toBe('sent');
        expect(resume.maskedEmail.value).toBe('a•••@e•••.com');
        expect(resume.expiresAt.value).toBe('2027-01-21T12:00:00Z');
        expect(resume.isBound.value).toBe(true);

        expect(fetchImpl).toHaveBeenCalledTimes(1);
        const call = fetchImpl.mock.calls[0];
        expect(call?.[0]).toBe('/_form-builder/apply/resume-links');

        const init = call?.[1];
        const headers = new Headers(init?.headers);
        expect(headers.get(CONTEXT_TOKEN_HEADER)).toBe('ctx-token-123');
        expect(headers.get(FORM_BUILDER_HEADER)).toBe('1');
        expect(headers.get('X-XSRF-TOKEN')).toBe('test-xsrf-token');
        expect(headers.get(BOT_CLEARANCE_HEADER)).toBe('clearance-abc');

        const body = JSON.parse(String(init?.body)) as Record<string, unknown>;
        expect(body.email).toBe('ada@example.com');
        expect(body.reminderConsent).toBe(true);
        expect(body.lastActiveStep).toBe('details');
        expect(body.returnUrl).toBe('/apply?step=2');
        expect(body.timezone).toBe(expectedTz);
        expect(body.values).toEqual({
            full_name: 'Ada Lovelace',
            internal: { keep: 'yes' },
            members: [{ name: 'Grace' }, { name: 'Alan' }],
        });

        resume.dispose();
    });

    it('uses CSRF meta header fallback and omits timezone when Intl throws', async () => {
        const meta = document.createElement('meta');
        meta.setAttribute('name', 'csrf-token');
        meta.setAttribute('content', 'meta-csrf-456');
        document.head.appendChild(meta);

        const originalDateTimeFormat = Intl.DateTimeFormat;
        Object.defineProperty(Intl, 'DateTimeFormat', {
            configurable: true,
            writable: true,
            value: function () {
                throw new Error('Intl unavailable');
            },
        });

        try {
            const fetchImpl = vi.fn<typeof fetch>(async () =>
                jsonResponse(
                    {
                        message: 'Sent.',
                        maskedEmail: 'b•••@e•••.com',
                        expiresAt: '2027-01-21T12:00:00Z',
                    },
                    202,
                ),
            );

            const resume = useGuestResume({
                contextToken: 'ctx-meta',
                fetchImpl,
            });

            await resume.send('bob@example.com');
            const call = fetchImpl.mock.calls[0];
            expect(call?.[0]).toBe('resume-links');
            const headers = new Headers(call?.[1]?.headers);
            expect(headers.get('X-CSRF-TOKEN')).toBe('meta-csrf-456');
            const body = JSON.parse(String(call?.[1]?.body)) as Record<string, unknown>;
            expect(body.timezone).toBeUndefined();

            resume.dispose();
        } finally {
            Object.defineProperty(Intl, 'DateTimeFormat', {
                configurable: true,
                writable: true,
                value: originalDateTimeFormat,
            });
        }
    });

    it('resends via resume-links/resend and marks superseded on 409 resume_session_superseded', async () => {
        const fetchImpl = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(jsonResponse({ message: 'Link resent.' }, 202))
            .mockResolvedValueOnce(
                jsonResponse(
                    {
                        error: 'conflict',
                        code: RESUME_SESSION_SUPERSEDED_CODE,
                        message: 'This form was opened from a newer link. Reload to continue there.',
                    },
                    409,
                ),
            );

        const onSuperseded = vi.fn();
        const resume = useGuestResume({
            config: {
                enabled: true,
                endpoint: '/_form-builder/apply/resume-links',
                resendEndpoint: '/_form-builder/apply/resume-links/resend',
                bound: {
                    maskedEmail: 'a•••@e•••.com',
                    expiresAt: '2027-01-21T12:00:00Z',
                },
                askReminderConsent: false,
            },
            contextToken: 'ctx-1',
            fetchImpl,
            onSuperseded,
        });

        expect(resume.isBound.value).toBe(true);
        const resendRes = await resume.resend('ada@example.com');
        expect(resendRes?.message).toBe('Link resent.');
        expect(resume.status.value).toBe('sent');
        expect(fetchImpl.mock.calls[0]?.[0]).toBe('/_form-builder/apply/resume-links/resend');

        // Bound send omits email and hits 409 resume_session_superseded
        const sendRes = await resume.send();
        expect(sendRes).toBeNull();
        expect(resume.status.value).toBe('error');
        expect(resume.superseded.value).toBe(true);
        expect(resume.errorCode.value).toBe(RESUME_SESSION_SUPERSEDED_CODE);
        expect(resume.errorMessage.value).toContain('newer link');
        expect(onSuperseded).toHaveBeenCalledTimes(1);
        const boundBody = JSON.parse(String(fetchImpl.mock.calls[1]?.[1]?.body)) as Record<
            string,
            unknown
        >;
        expect(boundBody.email).toBeUndefined();

        resume.reset();
        expect(resume.status.value).toBe('idle');
        expect(resume.superseded.value).toBe(false);
        expect(resume.maskedEmail.value).toBe('a•••@e•••.com');

        resume.markSuperseded('Session replaced.');
        expect(resume.superseded.value).toBe(true);
        expect(resume.errorMessage.value).toBe('Session replaced.');

        resume.reset({ clearBound: true });
        expect(resume.maskedEmail.value).toBeNull();
        expect(resume.expiresAt.value).toBeNull();
        expect(resume.isBound.value).toBe(false);

        resume.dispose();
    });

    it('resets transient state on openDialog, aborts+resets on closeDialog while sending, reads details.errors, and nests botPayload under _fb_bot', async () => {
        const abortSignals: AbortSignal[] = [];
        const fetchImpl = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(
                jsonResponse(
                    {
                        error: 'validation_failed',
                        message: 'Validation failed.',
                        details: {
                            errors: {
                                email: ['Email domain is blocked.'],
                            },
                        },
                    },
                    422,
                ),
            )
            .mockImplementationOnce((_input, init) => {
                if (init?.signal) {
                    abortSignals.push(init.signal);
                }
                return new Promise<Response>(() => {});
            });

        const resume = useGuestResume({
            config: {
                enabled: true,
                endpoint: '/_form-builder/apply/resume-links',
                resendEndpoint: '/_form-builder/apply/resume-links/resend',
                bound: {
                    maskedEmail: 'a•••@e•••.com',
                    expiresAt: '2027-01-21T12:00:00Z',
                },
                askReminderConsent: false,
            },
            contextToken: 'ctx-2',
            fetchImpl,
        });

        await resume.send('ada@example.com', {
            botPayload: { v: 1, detectors: { hp: { driver: 'fake', token: 'ok' } } },
        });
        expect(resume.status.value).toBe('error');
        expect(resume.errorMessage.value).toBe('Email domain is blocked.');
        const firstBody = JSON.parse(String(fetchImpl.mock.calls[0]?.[1]?.body)) as Record<
            string,
            unknown
        >;
        expect(firstBody._fb_bot).toEqual({
            v: 1,
            detectors: { hp: { driver: 'fake', token: 'ok' } },
        });
        expect(firstBody.detectors).toBeUndefined();

        // Reopening clears transient error state while keeping bound maskedEmail/expiresAt.
        resume.openDialog();
        expect(resume.status.value).toBe('idle');
        expect(resume.errorMessage.value).toBeNull();
        expect(resume.maskedEmail.value).toBe('a•••@e•••.com');

        // Closing while sending aborts the request and resets status to idle.
        void resume.send();
        expect(resume.status.value).toBe('sending');
        resume.closeDialog();
        expect(abortSignals[0]?.aborted).toBe(true);
        expect(resume.open.value).toBe(false);
        expect(resume.status.value).toBe('idle');

        resume.dispose();
    });
});

describe('FormResumeLaterDialog', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('renders unbound email input with linked label, privacy hint, unchecked consent default, and inline validation', async () => {
        const wrapper = mount(FormResumeLaterDialog, {
            props: {
                open: true,
                askReminderConsent: true,
                privacyHint: 'We only use this email to send your link.',
            },
            attachTo: document.body,
        });
        await nextTick();
        await nextTick();

        const dialog = getDialogEl();
        expect(dialog).not.toBeNull();
        expect(dialog?.getAttribute('data-state')).toBe('unbound');

        const emailInput = dialog?.querySelector<HTMLInputElement>('input[type="email"]');
        expect(emailInput).not.toBeNull();
        expect(emailInput?.getAttribute('autocomplete')).toBe('email');

        const label = dialog?.querySelector<HTMLLabelElement>(`label[for="${emailInput?.id}"]`);
        expect(label?.textContent?.trim()).toBe('Email address');

        const privacyHint = dialog?.querySelector<HTMLElement>('[data-slot="resume-privacy-hint"]');
        expect(privacyHint?.textContent?.trim()).toBe('We only use this email to send your link.');
        expect(emailInput?.getAttribute('aria-describedby')).toContain(privacyHint?.id ?? '');

        const consentCheckbox = dialog?.querySelector<HTMLInputElement>('input[type="checkbox"]');
        expect(consentCheckbox).not.toBeNull();
        expect(consentCheckbox?.checked).toBe(false);

        // Invalid email triggers aria-invalid + inline alert without emitting submit
        const form = dialog?.querySelector<HTMLFormElement>('form');
        form?.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
        await nextTick();
        expect(emailInput?.getAttribute('aria-invalid')).toBe('true');
        const errorAlert = dialog?.querySelector('[role="alert"]');
        expect(errorAlert?.textContent).toContain('enter your email');
        expect(wrapper.emitted('submit')).toBeUndefined();

        // Valid email + checked consent emits submit payload
        if (emailInput) {
            emailInput.value = 'ada@example.com';
            emailInput.dispatchEvent(new Event('input', { bubbles: true }));
        }
        if (consentCheckbox) {
            consentCheckbox.checked = true;
            consentCheckbox.dispatchEvent(new Event('change', { bubbles: true }));
        }
        form?.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
        await nextTick();

        expect(wrapper.emitted('submit')).toEqual([
            [{ email: 'ada@example.com', reminderConsent: true }],
        ]);

        // Sending state keeps submit focusable with aria-disabled and aria-busy (no native disabled).
        await wrapper.setProps({ status: 'sending' });
        await nextTick();
        const submitBtn = dialog?.querySelector<HTMLButtonElement>(
            '[data-slot="resume-later-submit"]',
        );
        expect(submitBtn?.disabled).toBe(false);
        expect(submitBtn?.getAttribute('aria-disabled')).toBe('true');
        expect(submitBtn?.getAttribute('aria-busy')).toBe('true');

        wrapper.unmount();
    });

    it('renders bound confirmation copy without re-prompting email and supports Use a different email', async () => {
        const wrapper = mount(FormResumeLaterDialog, {
            props: {
                open: true,
                maskedEmail: 'a•••@e•••.com',
                askReminderConsent: true,
            },
            attachTo: document.body,
        });
        await nextTick();
        await nextTick();

        const dialog = getDialogEl();
        expect(dialog?.getAttribute('data-state')).toBe('bound');
        expect(dialog?.textContent).toContain("We'll send a fresh link to a•••@e•••.com.");
        expect(dialog?.textContent).toContain('Send a new link to a•••@e•••.com?');
        expect(dialog?.querySelector('input[type="email"]')).toBeNull();

        const form = dialog?.querySelector<HTMLFormElement>('form');
        form?.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
        await nextTick();
        expect(wrapper.emitted('submit')).toEqual([[{ email: '', reminderConsent: false }]]);

        const switchBtn = Array.from(dialog?.querySelectorAll('button') ?? []).find((btn) =>
            btn.textContent?.includes('Use a different email'),
        );
        switchBtn?.click();
        expect(wrapper.emitted('use-different-email')).toHaveLength(1);

        wrapper.unmount();
    });

    it('announces success via role=status, focuses success heading, and restores focus to trigger on close', async () => {
        const trigger = document.createElement('button');
        trigger.textContent = 'Save and continue later';
        document.body.appendChild(trigger);
        trigger.focus();
        expect(document.activeElement).toBe(trigger);

        const wrapper = mount(FormResumeLaterDialog, {
            props: {
                open: false,
                status: 'idle',
            },
            attachTo: document.body,
        });

        await wrapper.setProps({ open: true });
        await nextTick();
        await nextTick();

        // Persistent sr-only role="status" exists before transitioning to sent.
        const initialDialog = getDialogEl();
        const persistentStatus = initialDialog?.querySelector<HTMLElement>(
            '[data-slot="resume-later-status"][role="status"]',
        );
        expect(persistentStatus).not.toBeNull();
        expect(persistentStatus?.classList.contains('sr-only')).toBe(true);

        await wrapper.setProps({
            status: 'sent',
            maskedEmail: 'a•••@e•••.com',
            expiresAt: '2027-01-21T12:00:00Z',
        });
        await nextTick();
        await nextTick();

        const dialog = getDialogEl();
        const statusRegion = dialog?.querySelector<HTMLElement>('[role="status"]');
        expect(statusRegion).not.toBeNull();
        expect(statusRegion?.textContent).toContain('Check your email');
        expect(statusRegion?.textContent).toContain('a•••@e•••.com');

        const successContainer = dialog?.querySelector<HTMLElement>(
            '[data-slot="resume-later-success"]',
        );
        const successHeading = successContainer?.querySelector<HTMLHeadingElement>('h3');
        expect(successHeading).not.toBeNull();
        expect(document.activeElement).toBe(successHeading);

        await wrapper.setProps({ open: false });
        await nextTick();
        await nextTick();
        expect(document.activeElement).toBe(trigger);

        wrapper.unmount();
    });
});

describe('FormResumeSupersededBanner', () => {
    it('renders role=alert and invokes reload handler and event when Reload is clicked', async () => {
        const reloadHandler = vi.fn();
        const wrapper = mount(FormResumeSupersededBanner, {
            props: {
                reloadHandler,
            },
        });

        const alert = wrapper.find('[role="alert"]');
        expect(alert.exists()).toBe(true);
        expect(alert.text()).toContain(
            'This form was opened from a newer link. Reload to continue there.',
        );

        const reloadBtn = wrapper.find('[data-slot="resume-superseded-reload"]');
        expect(reloadBtn.exists()).toBe(true);
        await reloadBtn.trigger('click');

        expect(reloadHandler).toHaveBeenCalledTimes(1);
        expect(wrapper.emitted('reload')).toHaveLength(1);
    });
});

describe('FormReferenceDisplay', () => {
    const originalClipboardDescriptor = Object.getOwnPropertyDescriptor(navigator, 'clipboard');
    const originalExecCommandDescriptor = Object.getOwnPropertyDescriptor(document, 'execCommand');

    afterEach(() => {
        vi.useRealTimers();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        if (originalClipboardDescriptor) {
            Object.defineProperty(navigator, 'clipboard', originalClipboardDescriptor);
        } else {
            Reflect.deleteProperty(navigator, 'clipboard');
        }
        if (originalExecCommandDescriptor) {
            Object.defineProperty(document, 'execCommand', originalExecCommandDescriptor);
        } else {
            Reflect.deleteProperty(document, 'execCommand');
        }
    });

    it('renders tabular-nums reference, copies via clipboard API, announces Copied, and resets cleanly', async () => {
        vi.useFakeTimers();
        const writeText = vi.fn<(text: string) => Promise<void>>(async () => undefined);
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        });

        const wrapper = mount(FormReferenceDisplay, {
            props: {
                reference: 'REF-2026-0042',
                resetDelayMs: 2000,
            },
        });

        const refEl = wrapper.find('[data-slot="reference-value"]');
        expect(refEl.text()).toBe('REF-2026-0042');
        expect(refEl.classes()).toContain('tabular-nums');

        const copyBtn = wrapper.find('button[aria-label="Copy reference"]');
        expect(copyBtn.exists()).toBe(true);

        const status = wrapper.find('[role="status"]');
        expect(status.text()).toBe('');

        await copyBtn.trigger('click');
        await flushPromises();

        expect(writeText).toHaveBeenCalledWith('REF-2026-0042');
        expect(status.text()).toBe('Copied');
        expect(wrapper.emitted('copied')).toEqual([['REF-2026-0042']]);

        vi.advanceTimersByTime(2000);
        await nextTick();
        expect(status.text()).toBe('');
    });

    it('falls back to document.execCommand when navigator.clipboard is unavailable', async () => {
        vi.useFakeTimers();
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: undefined,
        });
        const execCommand = vi.fn(() => true);
        Object.defineProperty(document, 'execCommand', {
            configurable: true,
            value: execCommand,
        });
        const capturedTextareas: HTMLTextAreaElement[] = [];
        const originalAppendChild = document.body.appendChild.bind(document.body);
        vi.spyOn(document.body, 'appendChild').mockImplementation((node) => {
            if (node instanceof HTMLTextAreaElement) {
                capturedTextareas.push(node);
            }
            return originalAppendChild(node);
        });

        const wrapper = mount(FormReferenceDisplay, {
            props: {
                reference: 'REF-9999',
            },
            attachTo: document.body,
        });

        await wrapper.find('button[aria-label="Copy reference"]').trigger('click');
        await flushPromises();

        expect(execCommand).toHaveBeenCalledWith('copy');
        expect(capturedTextareas[0]?.getAttribute('aria-hidden')).toBe('true');
        expect(capturedTextareas[0]?.tabIndex).toBe(-1);
        expect(wrapper.find('[role="status"]').text()).toBe('Copied');

        wrapper.unmount();
    });
});

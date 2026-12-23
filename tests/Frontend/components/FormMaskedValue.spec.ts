import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { defineComponent, h, nextTick } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import FormMaskedValue from '@/components/fields/shared/FormMaskedValue.vue';

function makeJsonResponse(
    body: unknown,
    status = 200,
    extraHeaders: Record<string, string> = {},
): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: {
            'content-type': 'application/json',
            ...extraHeaders,
        },
    });
}

async function flushUi(): Promise<void> {
    await flushPromises();
    await nextTick();
    await Promise.resolve();
    await nextTick();
}

describe('FormMaskedValue', () => {
    const fetchMock = vi.fn<typeof fetch>();
    const wrappers: VueWrapper[] = [];
    let originalVisibilityDescriptor: PropertyDescriptor | undefined;

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    function setVisibilityState(state: DocumentVisibilityState): void {
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            value: state,
        });
        document.dispatchEvent(new Event('visibilitychange'));
    }

    beforeEach(() => {
        originalVisibilityDescriptor = Object.getOwnPropertyDescriptor(
            document,
            'visibilityState',
        );
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            value: 'visible',
        });
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
        vi.useRealTimers();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        if (originalVisibilityDescriptor) {
            Object.defineProperty(document, 'visibilityState', originalVisibilityDescriptor);
        } else {
            Object.defineProperty(document, 'visibilityState', {
                configurable: true,
                value: 'visible',
            });
        }
    });

    it('renders aria-hidden bullets with sr-only description and zero plaintext while masked', () => {
        const wrapper = track(
            mount(FormMaskedValue, {
                props: {
                    path: 'tax_id',
                    label: 'Tax ID',
                    display: '•••• 6789',
                    maskToken: 'mt_tax_1',
                    revealEndpoint: '/forms/vendor/fields/tax_id/reveal',
                    contextToken: 'ctx_1',
                },
            }),
        );

        const root = wrapper.get('[data-slot="masked-value"]');
        expect(root.attributes('data-state')).toBe('masked');
        expect(root.attributes('data-form-field')).toBe('tax_id');

        const display = wrapper.get('[data-slot="masked-display"]');
        const bullets = display.get('[aria-hidden="true"]');
        expect(bullets.text()).toBe('•••• 6789');
        expect(display.get('.sr-only').text()).toBe('Hidden value ending in 6789');

        const revealBtn = wrapper.get('[data-slot="masked-reveal"]');
        expect(revealBtn.attributes('aria-label')).toBe('Reveal Tax ID');
        expect(revealBtn.classes()).toContain('fb-touch-target');
        expect(wrapper.find('[data-slot="masked-revealed"]').exists()).toBe(false);
        expect(wrapper.find('[data-slot="masked-change"]').exists()).toBe(false);

        const emailMasked = track(
            mount(FormMaskedValue, {
                props: {
                    path: 'email',
                    label: 'Email',
                    display: 'a•••@example.com',
                    revealable: false,
                },
            }),
        );
        expect(emailMasked.get('[data-slot="masked-display"] .sr-only').text()).toBe(
            'Hidden email address at example.com',
        );

        const prefixMasked = track(
            mount(FormMaskedValue, {
                props: {
                    path: 'code',
                    label: 'Code',
                    display: 'A ••••',
                    revealable: false,
                },
            }),
        );
        expect(prefixMasked.get('[data-slot="masked-display"] .sr-only').text()).toBe(
            'Hidden value starting with A',
        );
    });

    it('hides Reveal button when revealable is false or hasValue is false', () => {
        const unrevealable = track(
            mount(FormMaskedValue, {
                props: {
                    path: 'ssn',
                    label: 'SSN',
                    display: '••••••••',
                    revealable: false,
                },
            }),
        );
        expect(unrevealable.find('[data-slot="masked-reveal"]').exists()).toBe(false);
        expect(unrevealable.get('[data-slot="masked-display"] .sr-only').text()).toBe(
            'Hidden value',
        );

        const empty = track(
            mount(FormMaskedValue, {
                props: {
                    path: 'optional_secret',
                    label: 'Optional Secret',
                    hasValue: false,
                },
            }),
        );
        expect(empty.find('[data-slot="masked-reveal"]').exists()).toBe(false);
        expect(empty.get('[data-slot="masked-display"] [aria-hidden="true"]').text()).toBe('—');
        expect(empty.get('[data-slot="masked-display"] .sr-only').text()).toBe('Empty value');
    });

    it('reveals into <output>, announces ONLY at reveal/10s/re-mask, extends up to maxExtensions, and re-masks', async () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-22T00:00:00.000Z'));

        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                value: 'AB123456C',
                remaskAfterSeconds: 30,
                maxExtensions: 1,
                accessLogId: '01JLOG_A',
            }),
        );

        const wrapper = track(
            mount(FormMaskedValue, {
                attachTo: document.body,
                props: {
                    path: 'tax_id',
                    label: 'Tax ID',
                    display: '•••• 456C',
                    maskToken: 'mt_tax_1',
                    revealEndpoint: '/forms/vendor/fields/tax_id/reveal',
                    contextToken: 'ctx_1',
                    maxExtensions: 1,
                },
            }),
        );

        const status = wrapper.get('[data-slot="masked-status"]');
        expect(status.attributes('role')).toBe('status');
        expect(status.attributes('aria-live')).toBe('polite');
        expect(status.attributes('aria-atomic')).toBe('true');
        expect(status.text()).toBe('');

        await wrapper.get('[data-slot="masked-reveal"]').trigger('click');
        await flushUi();

        expect(wrapper.get('[data-slot="masked-value"]').attributes('data-state')).toBe('revealed');
        expect(wrapper.get('output[data-slot="masked-revealed"]').text()).toBe('AB123456C');
        expect(wrapper.get('[data-slot="masked-countdown"]').attributes('aria-hidden')).toBe(
            'true',
        );
        expect(status.text()).toBe('Tax ID revealed. It will be hidden again in 30 seconds.');

        // Emitted event must never include plaintext.
        const revealedEmit = wrapper.emitted('revealed');
        expect(revealedEmit).toEqual([[{ path: 'tax_id', accessLogId: '01JLOG_A' }]]);
        expect(JSON.stringify(revealedEmit)).not.toContain('AB123456C');

        // Focus moves to Hide now button on reveal.
        expect(document.activeElement).toBe(wrapper.get('[data-slot="masked-hide"]').element);

        // No per-second announcement while ticking from 30s -> 11s.
        await vi.advanceTimersByTimeAsync(19_000);
        await nextTick();
        expect(wrapper.get('[data-slot="masked-countdown"]').text()).toBe('11s');
        expect(status.text()).toBe('Tax ID revealed. It will be hidden again in 30 seconds.');

        // Single polite warning at 10s remaining.
        await vi.advanceTimersByTimeAsync(1_000);
        await nextTick();
        expect(wrapper.get('[data-slot="masked-countdown"]').text()).toBe('10s');
        expect(status.text()).toBe('Tax ID will be hidden again in 10 seconds.');

        // Extend (Keep visible) honors maxExtensions = 1 (WCAG 2.2.1).
        const extendBtn = wrapper.get('[data-slot="masked-extend"]');
        expect(extendBtn.classes()).toContain('fb-touch-target');
        await extendBtn.trigger('click');
        await nextTick();
        expect(wrapper.get('[data-slot="masked-countdown"]').text()).toBe('40s');
        expect(extendBtn.attributes('aria-disabled')).toBe('true');
        // Announcement strictly stays unchanged on extend.
        expect(status.text()).toBe('Tax ID will be hidden again in 10 seconds.');

        // Clicking again at limit does not extend.
        await extendBtn.trigger('click');
        await nextTick();
        expect(wrapper.get('[data-slot="masked-countdown"]').text()).toBe('40s');

        // Manual Hide now immediately re-masks and returns focus to Reveal button.
        await wrapper.get('[data-slot="masked-hide"]').trigger('click');
        await flushUi();
        expect(wrapper.get('[data-slot="masked-value"]').attributes('data-state')).toBe('masked');
        expect(wrapper.find('[data-slot="masked-revealed"]').exists()).toBe(false);
        expect(wrapper.html()).not.toContain('AB123456C');
        expect(status.text()).toBe('Tax ID hidden again.');
        expect(wrapper.emitted('remasked')).toEqual([[{ path: 'tax_id', cause: 'manual' }]]);
        expect(document.activeElement).toBe(wrapper.get('[data-slot="masked-reveal"]').element);
    });

    it('re-masks when document visibilityState becomes hidden', async () => {
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                value: 'SECRET-VIS',
                remaskAfterSeconds: 30,
                accessLogId: 'log_vis',
            }),
        );

        const wrapper = track(
            mount(FormMaskedValue, {
                props: {
                    path: 'secret',
                    label: 'Secret Code',
                    display: '••••••••',
                    maskToken: 'mt_vis',
                    revealEndpoint: '/forms/a/fields/secret/reveal',
                },
            }),
        );

        await wrapper.get('[data-slot="masked-reveal"]').trigger('click');
        await flushUi();
        expect(wrapper.get('output[data-slot="masked-revealed"]').text()).toBe('SECRET-VIS');

        setVisibilityState('hidden');
        await flushUi();
        expect(wrapper.find('[data-slot="masked-revealed"]').exists()).toBe(false);
        expect(wrapper.html()).not.toContain('SECRET-VIS');
        expect(wrapper.get('[data-slot="masked-status"]').text()).toBe(
            'Secret Code hidden again.',
        );
        expect(wrapper.emitted('remasked')).toEqual([[{ path: 'secret', cause: 'hidden' }]]);
    });

    it('opens Reka Dialog for required reason, validates min length, returns focus on cancel, and submits when valid', async () => {
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                value: 'MED-RECORD-42',
                remaskAfterSeconds: 30,
                accessLogId: 'log_med',
            }),
        );

        const wrapper = track(
            mount(FormMaskedValue, {
                attachTo: document.body,
                props: {
                    path: 'medical_notes',
                    label: 'Medical Notes',
                    display: '••••••••',
                    maskToken: 'mt_med',
                    revealEndpoint: '/forms/health/fields/medical_notes/reveal',
                    contextToken: 'ctx_med',
                    reasonRequired: true,
                    reasonMinLength: 10,
                },
            }),
        );

        const revealBtn = wrapper.get('[data-slot="masked-reveal"]');
        (revealBtn.element as HTMLElement).focus();
        await revealBtn.trigger('click');
        await flushUi();

        let dialog = document.body.querySelector('[data-slot="masked-reason"]');
        expect(dialog).not.toBeNull();
        expect(dialog?.getAttribute('role')).toBe('dialog');
        const textarea = dialog?.querySelector<HTMLTextAreaElement>('textarea');
        expect(textarea).not.toBeNull();
        expect(textarea?.getAttribute('aria-describedby')).toBeTruthy();

        // Cancel returns focus to Reveal button without issuing any network call.
        const cancelBtn = dialog?.querySelector<HTMLButtonElement>(
            '[data-slot="masked-reason-cancel"]',
        );
        cancelBtn?.click();
        await flushUi();
        expect(document.body.querySelector('[data-slot="masked-reason"]')).toBeNull();
        expect(fetchMock).not.toHaveBeenCalled();
        expect(document.activeElement).toBe(wrapper.get('[data-slot="masked-reveal"]').element);

        // Escape also closes dialog without fetching and restores focus to Reveal button.
        await wrapper.get('[data-slot="masked-reveal"]').trigger('click');
        await flushUi();
        dialog = document.body.querySelector('[data-slot="masked-reason"]');
        dialog?.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        await flushUi();
        expect(document.body.querySelector('[data-slot="masked-reason"]')).toBeNull();
        expect(fetchMock).not.toHaveBeenCalled();
        expect(document.activeElement).toBe(wrapper.get('[data-slot="masked-reveal"]').element);

        // Re-open, submit too-short reason -> inline validation error, no fetch.
        await wrapper.get('[data-slot="masked-reveal"]').trigger('click');
        await flushUi();
        dialog = document.body.querySelector('[data-slot="masked-reason"]');
        const reopenTextarea = dialog?.querySelector<HTMLTextAreaElement>('textarea');
        const form = dialog?.querySelector('form');
        if (reopenTextarea) {
            reopenTextarea.value = 'short';
            reopenTextarea.dispatchEvent(new Event('input'));
        }
        await nextTick();
        form?.dispatchEvent(new Event('submit', { cancelable: true }));
        await flushUi();

        expect(reopenTextarea?.getAttribute('aria-invalid')).toBe('true');
        expect(dialog?.querySelector('[role="alert"]')?.textContent).toContain('10');
        expect(fetchMock).not.toHaveBeenCalled();

        // Submit valid reason -> dialog closes and value reveals in <output>.
        if (reopenTextarea) {
            reopenTextarea.value = 'Audit review ticket 9921';
            reopenTextarea.dispatchEvent(new Event('input'));
        }
        await nextTick();
        form?.dispatchEvent(new Event('submit', { cancelable: true }));
        await flushUi();

        expect(document.body.querySelector('[data-slot="masked-reason"]')).toBeNull();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(JSON.parse(String(fetchMock.mock.calls[0]?.[1]?.body))).toEqual({
            maskToken: 'mt_med',
            reason: 'Audit review ticket 9921',
        });
        expect(wrapper.get('output[data-slot="masked-revealed"]').text()).toBe('MED-RECORD-42');
    });

    it('opens optional reason dialog for reasonMode="optional", allows blank submit, and forwards trimmed reason', async () => {
        fetchMock
            .mockResolvedValueOnce(
                makeJsonResponse({
                    value: 'OPT-SECRET-1',
                    remaskAfterSeconds: 30,
                    accessLogId: 'log_opt_1',
                }),
            )
            .mockResolvedValueOnce(
                makeJsonResponse({
                    value: 'OPT-SECRET-2',
                    remaskAfterSeconds: 30,
                    accessLogId: 'log_opt_2',
                }),
            );

        const wrapper = track(
            mount(FormMaskedValue, {
                attachTo: document.body,
                props: {
                    path: 'national_id',
                    label: 'National ID',
                    display: '•••• 1234',
                    maskToken: 'mt_opt',
                    revealEndpoint: '/forms/hr/fields/national_id/reveal',
                    reasonRequired: false,
                    reasonMode: 'optional',
                    reasonMinLength: 10,
                },
            }),
        );

        // Blank submit succeeds without blocking or sending a reason field.
        await wrapper.get('[data-slot="masked-reveal"]').trigger('click');
        await flushUi();

        let dialog = document.body.querySelector('[data-slot="masked-reason"]');
        expect(dialog).not.toBeNull();
        expect(dialog?.querySelector('label')?.textContent?.trim()).toBe('Reason (optional)');
        dialog?.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
        await flushUi();

        expect(document.body.querySelector('[data-slot="masked-reason"]')).toBeNull();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(JSON.parse(String(fetchMock.mock.calls[0]?.[1]?.body))).toEqual({
            maskToken: 'mt_opt',
        });
        expect(wrapper.get('output[data-slot="masked-revealed"]').text()).toBe('OPT-SECRET-1');

        // Re-mask, then submit a short provided reason -> trimmed and forwarded without min-length blocking.
        await wrapper.get('[data-slot="masked-hide"]').trigger('click');
        await flushUi();
        await wrapper.get('[data-slot="masked-reveal"]').trigger('click');
        await flushUi();

        dialog = document.body.querySelector('[data-slot="masked-reason"]');
        const textarea = dialog?.querySelector<HTMLTextAreaElement>('textarea');
        if (textarea) {
            textarea.value = '  Case #7  ';
            textarea.dispatchEvent(new Event('input'));
        }
        await nextTick();
        dialog?.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
        await flushUi();

        expect(document.body.querySelector('[data-slot="masked-reason"]')).toBeNull();
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(JSON.parse(String(fetchMock.mock.calls[1]?.[1]?.body))).toEqual({
            maskToken: 'mt_opt',
            reason: 'Case #7',
        });
        expect(wrapper.get('output[data-slot="masked-revealed"]').text()).toBe('OPT-SECRET-2');
    });

    it('renders server errors as plain text and keeps plaintext absent from the DOM', async () => {
        const xssPayload = '<img src=x onerror=alert(1)>';
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({ code: 'access_log_failed', message: xssPayload }, 500),
        );

        const wrapper = track(
            mount(FormMaskedValue, {
                props: {
                    path: 'tax_id',
                    label: 'Tax ID',
                    display: '•••• 456C',
                    maskToken: 'mt_1',
                    revealEndpoint: '/forms/vendor/fields/tax_id/reveal',
                },
            }),
        );

        await wrapper.get('[data-slot="masked-reveal"]').trigger('click');
        await flushUi();

        expect(wrapper.get('[data-slot="masked-value"]').attributes('data-state')).toBe('error');
        expect(wrapper.find('[data-slot="masked-revealed"]').exists()).toBe(false);
        expect(wrapper.find('img').exists()).toBe(false);
        expect(wrapper.get('[data-slot="masked-error"]').text()).toContain(xssPayload);
    });

    it('supports Edit-mode Change / Cancel change flow without prefilling plaintext', async () => {
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                value: 'DO-NOT-PREFILL-ME',
                remaskAfterSeconds: 30,
            }),
        );

        const wrapper = track(
            mount(FormMaskedValue, {
                attachTo: document.body,
                props: {
                    path: 'tax_id',
                    label: 'Tax ID',
                    display: '•••• 456C',
                    maskToken: 'mt_1',
                    revealEndpoint: '/forms/vendor/fields/tax_id/reveal',
                    editable: true,
                },
            }),
        );

        await wrapper.get('[data-slot="masked-reveal"]').trigger('click');
        await flushUi();
        expect(wrapper.get('output[data-slot="masked-revealed"]').text()).toBe('DO-NOT-PREFILL-ME');

        await wrapper.get('[data-slot="masked-change"]').trigger('click');
        await flushUi();

        const editInput = wrapper.get('[data-slot="masked-edit-input"]');
        expect((editInput.element as HTMLInputElement).value).toBe('');
        expect(wrapper.html()).not.toContain('DO-NOT-PREFILL-ME');
        expect(document.activeElement).toBe(editInput.element);
        expect(wrapper.emitted('change')).toHaveLength(1);

        await editInput.setValue('NEW-TAX-ID');
        expect(wrapper.emitted('editInput')).toEqual([['NEW-TAX-ID']]);

        await wrapper.get('[data-slot="masked-cancel-change"]').trigger('click');
        await flushUi();
        expect(wrapper.find('[data-slot="masked-editor"]').exists()).toBe(false);
        expect(wrapper.get('[data-slot="masked-display"]').text()).toContain('•••• 456C');
        expect(wrapper.emitted('cancelChange')).toHaveLength(1);
        expect(document.activeElement).toBe(wrapper.get('[data-slot="masked-change"]').element);
    });

    it('supports custom #editor slot in Edit mode, copyable button, and safe file links', async () => {
        const wrapper = track(
            mount(
                defineComponent({
                    setup() {
                        return () =>
                            h(
                                FormMaskedValue,
                                {
                                    path: 'tax_id',
                                    label: 'Tax ID',
                                    display: '•••• 456C',
                                    editable: true,
                                },
                                {
                                    editor: (slotProps: { cancel: () => void }) =>
                                        h('input', {
                                            type: 'text',
                                            'data-testid': 'custom-editor',
                                            onKeydown: (e: KeyboardEvent) => {
                                                if (e.key === 'Escape') {
                                                    slotProps.cancel();
                                                }
                                            },
                                        }),
                                },
                            );
                    },
                }),
            ),
        );

        await wrapper.get('[data-slot="masked-change"]').trigger('click');
        await flushUi();
        expect(wrapper.find('[data-testid="custom-editor"]').exists()).toBe(true);
        await wrapper.get('[data-testid="custom-editor"]').trigger('keydown', { key: 'Escape' });
        await flushUi();
        expect(wrapper.find('[data-testid="custom-editor"]').exists()).toBe(false);

        const originalClipboardDescriptor = Object.getOwnPropertyDescriptor(
            navigator,
            'clipboard',
        );
        const writeTextMock = vi.fn<(text: string) => Promise<void>>(() => Promise.resolve());
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText: writeTextMock },
        });
        try {
            fetchMock.mockResolvedValueOnce(
                makeJsonResponse({
                    value: 'COPY-ME-42',
                    remaskAfterSeconds: 30,
                }),
            );
            const copyWrapper = track(
                mount(FormMaskedValue, {
                    props: {
                        path: 'api_key',
                        label: 'API Key',
                        display: '•••• E-42',
                        maskToken: 'mt_copy',
                        revealEndpoint: '/forms/dev/fields/api_key/reveal',
                        copyable: true,
                    },
                }),
            );
            await copyWrapper.get('[data-slot="masked-reveal"]').trigger('click');
            await flushUi();
            const copyBtn = copyWrapper.get('[data-slot="masked-copy"]');
            expect(copyBtn.classes()).toContain('fb-touch-target');
            await copyBtn.trigger('click');
            await flushUi();
            expect(writeTextMock).toHaveBeenCalledWith('COPY-ME-42');
            expect(copyBtn.text()).toBe('Copied');
        } finally {
            if (originalClipboardDescriptor) {
                Object.defineProperty(navigator, 'clipboard', originalClipboardDescriptor);
            } else {
                Reflect.deleteProperty(navigator, 'clipboard');
            }
        }

        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                value: null,
                file: {
                    url: '/forms/vendor/fields/passport/reveal-file?signature=ok',
                    expiresAt: '2026-12-22T00:01:00Z',
                },
                remaskAfterSeconds: 30,
            }),
        );

        const fileWrapper = track(
            mount(FormMaskedValue, {
                props: {
                    path: 'passport',
                    label: 'Passport',
                    display: 'Hidden file (PDF)',
                    maskToken: 'mt_pdf',
                    revealEndpoint: '/forms/vendor/fields/passport/reveal',
                },
            }),
        );

        await fileWrapper.get('[data-slot="masked-reveal"]').trigger('click');
        await flushUi();
        expect(fileWrapper.find('[data-slot="masked-revealed"]').exists()).toBe(false);
        const link = fileWrapper.get('[data-slot="masked-file-link"]');
        expect(link.attributes('href')).toBe(
            '/forms/vendor/fields/passport/reveal-file?signature=ok',
        );
        expect(link.attributes('rel')).toBe('noopener noreferrer');
    });
});

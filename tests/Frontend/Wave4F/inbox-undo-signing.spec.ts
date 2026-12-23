import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import FormDeclineDialog from '@/components/signing/FormDeclineDialog.vue';
import FormSigningPanel from '@/components/signing/FormSigningPanel.vue';
import FormSubmissionTable from '@/components/submissions/FormSubmissionTable.vue';
import FormUndoToast from '@/components/submissions/FormUndoToast.vue';
import type { SigningSessionProps } from '@/types/signing';
import type { InboxColumn, QueuedSubmissionState, SubmissionSummary } from '@/types/submissions';

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue');
    return {
        usePage: () => vue.reactive({ props: { flash: {} } }),
        router: { reload: vi.fn() },
        Link: vue.defineComponent({
            props: { href: { type: String, default: '#' } },
            setup(props, { slots }) {
                return () => vue.h('a', { href: props.href }, slots.default?.());
            },
        }),
        useForm: (initial: Record<string, unknown>) => ({
            ...initial,
            errors: {},
            processing: false,
            validating: false,
            transform() {
                return this;
            },
            withPrecognition() {
                return this;
            },
            withAllErrors() {
                return this;
            },
            setValidationTimeout() {
                return this;
            },
            clearErrors() {},
            validate() {},
            post() {},
            submit() {},
            reset() {},
        }),
    };
});

function makeJsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'content-type': 'application/json' },
    });
}

function makeQueuedState(overrides: Partial<QueuedSubmissionState> = {}): QueuedSubmissionState {
    return {
        id: 'sub-42',
        reference: 'REF-0042',
        processingStatus: 'pending',
        serverNow: '2026-12-23T12:00:00.000Z',
        releaseAt: '2026-12-23T12:00:10.000Z',
        statusUrl: '/_form-builder/submissions/sub-42/status',
        cancelUrl: '/_form-builder/submissions/sub-42/cancel',
        ...overrides,
    };
}

function makeSigningProps(overrides: Partial<SigningSessionProps> = {}): SigningSessionProps {
    return {
        envelope: {
            label: 'Master Services Agreement',
            expiresAt: '2026-12-30T12:00:00.000Z',
            contentHash: 'sha256-abc',
        },
        signer: {
            role: 'customer',
            label: 'Customer',
            name: 'Ada Lovelace',
        },
        documentUrl: null,
        submissionView: null,
        signerForm: null,
        contextToken: 'tok_sign_1',
        consentText: 'I agree to sign this document electronically.',
        declineReasonRequired: true,
        signUrl: '/_form-builder/signing/env-1/sign',
        declineUrl: '/_form-builder/signing/env-1/decline',
        ...overrides,
    };
}

describe('inbox, undo toast, and signing components', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-23T12:00:00.000Z'));
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('announces undo window politely, warns at 3s, and cancels via POST', async () => {
        const fetchMock = vi.fn<typeof fetch>(async () =>
            makeJsonResponse({ processingStatus: 'cancelled' }),
        );
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(FormUndoToast, {
            props: {
                queuedState: makeQueuedState(),
                contextToken: 'tok_undo',
            },
        });

        const liveRegion = wrapper.find('[role="status"][aria-live="polite"]');
        expect(liveRegion.exists()).toBe(true);
        expect(liveRegion.attributes('aria-atomic')).toBe('true');
        expect(liveRegion.text()).toContain('Submission sent. You can undo for 10 seconds.');

        await vi.advanceTimersByTimeAsync(7000);
        expect(liveRegion.text()).toBe('3 seconds left to undo');

        const undoBtn = wrapper.find('[data-slot="undo-send-button"]');
        expect(undoBtn.exists()).toBe(true);
        await undoBtn.trigger('click');
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0]?.[0]).toBe('/_form-builder/submissions/sub-42/cancel');
        expect(wrapper.emitted('cancelled')).toEqual([[{ id: 'sub-42' }]]);
        expect(wrapper.find('[data-slot="undo-toast"]').attributes('data-state')).toBe(
            'cancelled',
        );
        expect(liveRegion.text()).toBe('Submission cancelled. Your answers are still here.');

        wrapper.unmount();
    });

    it('surfaces 409 conflict on late undo attempts and emits conflict', async () => {
        const fetchMock = vi.fn<typeof fetch>(async () =>
            makeJsonResponse({ message: 'Already processing' }, 409),
        );
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(FormUndoToast, {
            props: {
                queuedState: makeQueuedState(),
            },
        });

        await wrapper.find('[data-slot="undo-send-button"]').trigger('click');
        await flushPromises();

        expect(wrapper.emitted('conflict')).toEqual([[{ id: 'sub-42' }]]);
        expect(wrapper.find('[data-slot="undo-toast"]').attributes('data-state')).toBe('expired');
        expect(wrapper.text()).toContain('Too late to undo');

        wrapper.unmount();
    });

    it('renders accessible aria-sort headers and sanitizes detail URLs in FormSubmissionTable', async () => {
        const columns: InboxColumn[] = [
            { path: 'amount', label: 'Amount', sortable: true, component: 'number' },
            { path: 'notes', label: 'Notes', sortable: false, component: 'textarea' },
        ];
        const rows: SubmissionSummary[] = [
            {
                id: 'sub-1',
                reference: 'REF-1001',
                status: 'submitted',
                statusLabel: 'Submitted',
                processingStatus: 'completed',
                submittedAt: '2026-12-22T15:30:00.000Z',
                submitter: { label: 'Grace Hopper', type: 'user' },
                stage: { name: 'review', label: 'Review', dueAt: null, overdue: true },
                columns: { amount: 250, notes: 'Rush order' },
            },
        ];

        const wrapper = mount(FormSubmissionTable, {
            props: {
                formKey: 'orders',
                columns,
                rows,
                sort: 'submitted_at',
                dir: 'desc',
                detailUrlBuilder: () => 'javascript:alert(1)',
            },
        });

        const headers = wrapper.findAll('thead th');
        expect(headers[0]?.attributes('aria-sort')).toBe('none');
        expect(headers[1]?.attributes('aria-sort')).toBe('none');
        expect(headers[2]?.attributes('aria-sort')).toBe('descending');
        expect(headers[3]?.attributes('aria-sort')).toBeUndefined();
        expect(headers[4]?.attributes('aria-sort')).toBe('none');
        expect(headers[5]?.attributes('aria-sort')).toBeUndefined();

        await headers[0]?.find('button').trigger('click');
        await headers[4]?.find('button').trigger('click');
        expect(wrapper.emitted('sort')).toEqual([['reference'], ['amount']]);

        // Overdue non-color text marker and sanitized link
        expect(wrapper.text()).toContain('Overdue');
        expect(wrapper.find('tbody a').attributes('href')).toBe('#');

        await wrapper.setProps({ sort: 'reference', dir: 'asc' });
        expect(wrapper.findAll('thead th')[0]?.attributes('aria-sort')).toBe('ascending');
        expect(wrapper.findAll('thead th')[2]?.attributes('aria-sort')).toBe('none');

        wrapper.unmount();
    });

    it('gates signing on consent and enforces required decline reasons in FormSigningPanel and FormDeclineDialog', async () => {
        const fetchMock = vi.fn<typeof fetch>(async () => makeJsonResponse({ ok: true }));
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(FormSigningPanel, {
            attachTo: document.body,
            props: {
                signing: makeSigningProps(),
            },
        });

        // Submit without consent -> inline alert, zero HTTP calls
        await wrapper.find('form').trigger('submit');
        await nextTick();
        expect(wrapper.find('[role="alert"]').text()).toContain(
            'You must agree to the consent statement before signing.',
        );
        expect(fetchMock).not.toHaveBeenCalled();

        // Check consent and sign -> emits signed
        await wrapper.find('input[type="checkbox"]').setValue(true);
        await wrapper.find('form').trigger('submit');
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0]?.[0]).toBe('/_form-builder/signing/env-1/sign');
        expect(wrapper.emitted('signed')).toHaveLength(1);

        // Open decline dialog -> verify required reason validation
        const declineBtn = wrapper
            .findAll('button')
            .find((btn) => btn.text().includes('Decline to sign'));
        expect(declineBtn).toBeDefined();
        await declineBtn?.trigger('click');
        await nextTick();

        const dialog = document.body.querySelector('[data-slot="decline-dialog"]');
        expect(dialog).not.toBeNull();
        const form = dialog?.querySelector('form');
        form?.dispatchEvent(new Event('submit', { cancelable: true }));
        await nextTick();
        expect(dialog?.querySelector('[role="alert"]')?.textContent).toContain(
            'Please enter a reason for declining.',
        );
        expect(fetchMock).toHaveBeenCalledTimes(1);

        const textarea = dialog?.querySelector('textarea') as HTMLTextAreaElement;
        textarea.value = 'Terms need revision';
        textarea.dispatchEvent(new Event('input'));
        await nextTick();
        form?.dispatchEvent(new Event('submit', { cancelable: true }));
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(fetchMock.mock.calls[1]?.[0]).toBe('/_form-builder/signing/env-1/decline');
        expect(wrapper.emitted('declined')).toHaveLength(1);

        wrapper.unmount();

        // Standalone FormDeclineDialog rejects reasons over 2000 characters
        const standalone = mount(FormDeclineDialog, {
            attachTo: document.body,
            props: {
                open: true,
                reasonRequired: true,
            },
        });
        await nextTick();
        const standaloneDialog = document.body.querySelector('[data-slot="decline-dialog"]');
        const standaloneTextarea = standaloneDialog?.querySelector('textarea') as HTMLTextAreaElement;
        standaloneTextarea.value = 'x'.repeat(2001);
        standaloneTextarea.dispatchEvent(new Event('input'));
        await nextTick();
        standaloneDialog?.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
        await nextTick();
        expect(standaloneDialog?.querySelector('[role="alert"]')?.textContent).toContain(
            '2000 characters',
        );
        expect(standalone.emitted('decline')).toBeUndefined();

        standalone.unmount();
    });
});

import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import FormReceiptView, { type FormReceiptPayload } from '@/components/core/FormReceiptView.vue';

function jsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    });
}

describe('FormReceiptView', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
        Object.defineProperty(document, 'hidden', {
            configurable: true,
            value: false,
        });
    });

    it('renders plain-text summary (no XSS HTML injection), focuses heading on mount, and drops unsafe URLs', () => {
        const xssPayload = '<img src=x onerror=alert(1)>';
        const receipt: FormReceiptPayload = {
            title: `Received ${xssPayload}`,
            message: 'Thank you for submitting.',
            reference: 'ORD-2026-0042',
            submittedAt: '2026-12-21T12:00:00Z',
            status: 'completed',
            summary: [{ label: 'Note', value: xssPayload }],
            actions: [
                { label: 'Safe relative', url: '/orders/42', variant: 'outline' },
                { label: 'Safe https', url: 'https://example.com/orders/42', external: true },
                { label: 'Drop js', url: 'javascript:alert(1)' },
                { label: 'Drop data', url: 'data:text/html,<script>alert(1)</script>' },
                { label: 'Drop vbscript', url: 'vbscript:msgbox(1)' },
                { label: 'Drop protocol-relative', url: '//evil.example.com/phish' },
            ],
        };

        const wrapper = mount(FormReceiptView, {
            props: { receipt },
            attachTo: document.body,
        });

        const root = wrapper.find('[data-slot="receipt-view"]');
        expect(root.attributes('data-state')).toBe('completed');
        expect(root.attributes('role')).toBe('region');
        expect(root.attributes('aria-live')).toBe('polite');

        // Heading has tabindex="-1" and receives focus on mount
        const heading = wrapper.find('h2');
        expect(heading.attributes('tabindex')).toBe('-1');
        expect(document.activeElement).toBe(heading.element);

        // Zero HTML injection
        expect(wrapper.find('img').exists()).toBe(false);
        expect(heading.text()).toContain(xssPayload);
        expect(wrapper.find('dd').text()).toBe(xssPayload);
        expect(wrapper.text()).toContain('ORD-2026-0042');

        // Only safe URLs remain
        const links = wrapper.findAll('a');
        expect(links.map((a) => a.attributes('href'))).toEqual([
            '/orders/42',
            'https://example.com/orders/42',
        ]);
        expect(links[1]?.attributes('rel')).toBe('noopener noreferrer');
        expect(links[1]?.attributes('target')).toBe('_blank');

        wrapper.unmount();
    });

    it('renders print:hidden Print button and emits new-submission on Submit another click', async () => {
        const printSpy = vi.fn();
        Object.defineProperty(window, 'print', {
            configurable: true,
            writable: true,
            value: printSpy,
        });

        const wrapper = mount(FormReceiptView, {
            props: {
                receipt: {
                    title: 'Done',
                    allowNewSubmission: true,
                    printable: true,
                },
            },
        });

        const printBtn = wrapper.find('[data-receipt-action="print"]');
        expect(printBtn.exists()).toBe(true);
        expect(printBtn.element.closest('.print\\:hidden')).not.toBeNull();
        await printBtn.trigger('click');
        expect(printSpy).toHaveBeenCalledTimes(1);

        const newBtn = wrapper.find('[data-receipt-action="new-submission"]');
        await newBtn.trigger('click');
        expect(wrapper.emitted('new-submission')).toHaveLength(1);

        wrapper.unmount();
    });

    it('polls statusEndpoint with capped exponential backoff until completed and emits status-change', async () => {
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(jsonResponse({ id: 'sub-1', status: 'processing' }))
            .mockResolvedValueOnce(
                jsonResponse({
                    id: 'sub-1',
                    status: 'completed',
                    completedAt: '2026-12-21T12:00:05Z',
                    result: {
                        message: 'Order processed.',
                        receipt: {
                            title: 'Order confirmed',
                            reference: 'ORD-99',
                            summary: [{ label: 'Status', value: 'Paid' }],
                        },
                    },
                }),
            );
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(FormReceiptView, {
            props: {
                contextToken: 'tok_abc',
                receipt: {
                    title: 'Submitting...',
                    status: 'queued',
                    submissionId: 'sub-1',
                    statusEndpoint: '/_form-builder/order/submissions/sub-1/status',
                },
            },
        });

        // First poll after 2000ms
        await vi.advanceTimersByTimeAsync(1999);
        expect(fetchMock).toHaveBeenCalledTimes(0);

        await vi.advanceTimersByTimeAsync(1);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(wrapper.find('[data-slot="receipt-view"]').attributes('data-state')).toBe(
            'processing',
        );

        // Second poll after 3000ms backoff
        await vi.advanceTimersByTimeAsync(2999);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        await vi.advanceTimersByTimeAsync(1);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(wrapper.find('[data-slot="receipt-view"]').attributes('data-state')).toBe(
            'completed',
        );
        expect(wrapper.find('h2').text()).toBe('Order confirmed');
        expect(wrapper.text()).toContain('ORD-99');
        expect(wrapper.text()).toContain('Order processed.');
        expect(wrapper.emitted('status-change')).toEqual([['processing'], ['completed']]);

        // Stops polling after completion
        await vi.advanceTimersByTimeAsync(30_000);
        expect(fetchMock).toHaveBeenCalledTimes(2);

        wrapper.unmount();
    });

    it('renders role="alert" and stops polling when deferred submission fails', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockResolvedValueOnce(
            jsonResponse({
                id: 'sub-2',
                status: 'failed',
                failedAt: '2026-12-21T12:00:02Z',
                error: 'Payment authorization failed.',
            }),
        );
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(FormReceiptView, {
            props: {
                receipt: {
                    title: 'Processing payment',
                    status: 'queued',
                    statusEndpoint: '/_form-builder/pay/submissions/sub-2/status',
                },
            },
        });

        await vi.advanceTimersByTimeAsync(2000);
        await flushPromises();

        expect(wrapper.find('[data-slot="receipt-view"]').attributes('data-state')).toBe('failed');
        expect(wrapper.find('[role="alert"]').text()).toBe('Payment authorization failed.');
        expect(wrapper.emitted('status-change')).toEqual([['failed']]);

        await vi.advanceTimersByTimeAsync(30_000);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        wrapper.unmount();
    });

    it('pauses polling when document.hidden is true and aborts in-flight poll on unmount', async () => {
        let capturedSignal: AbortSignal | undefined;
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(
            (_url, init) =>
                new Promise<Response>((_resolve, reject) => {
                    capturedSignal = init?.signal as AbortSignal | undefined;
                    capturedSignal?.addEventListener('abort', () => {
                        reject(new DOMException('Aborted', 'AbortError'));
                    });
                }),
        );
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(FormReceiptView, {
            props: {
                receipt: {
                    title: 'Queued',
                    status: 'queued',
                    statusEndpoint: '/_form-builder/order/submissions/sub-3/status',
                },
            },
        });

        // Hide tab before first poll fires
        Object.defineProperty(document, 'hidden', { configurable: true, value: true });
        document.dispatchEvent(new Event('visibilitychange'));
        await vi.advanceTimersByTimeAsync(10_000);
        expect(fetchMock).toHaveBeenCalledTimes(0);

        // Reveal tab -> resumes polling immediately because due time passed
        Object.defineProperty(document, 'hidden', { configurable: true, value: false });
        document.dispatchEvent(new Event('visibilitychange'));
        await vi.advanceTimersByTimeAsync(0);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(capturedSignal?.aborted).toBe(false);

        // Unmount aborts the in-flight request
        wrapper.unmount();
        expect(capturedSignal?.aborted).toBe(true);
    });

    it('rejects cross-origin statusEndpoint without calling fetch', async () => {
        const fetchMock = vi.fn<typeof fetch>();
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(FormReceiptView, {
            props: {
                contextToken: 'tok_secret',
                receipt: {
                    title: 'Queued',
                    status: 'queued',
                    submissionId: 'sub-cross',
                    statusEndpoint: 'https://evil.example/status',
                },
            },
        });

        await vi.advanceTimersByTimeAsync(60_000);
        await flushPromises();
        expect(fetchMock).not.toHaveBeenCalled();

        await wrapper.setProps({
            receipt: {
                title: 'Queued',
                status: 'queued',
                submissionId: 'sub-proto-rel',
                statusEndpoint: '//evil.example/status',
            },
        });
        await vi.advanceTimersByTimeAsync(60_000);
        await flushPromises();
        expect(fetchMock).not.toHaveBeenCalled();

        wrapper.unmount();
    });
});

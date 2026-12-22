import { mount } from '@vue/test-utils';
import { defineComponent, h, nextTick, ref } from 'vue';
import { describe, expect, it } from 'vitest';
import FormUploadScanStatus, {
    type FormUploadScanDisplayState,
} from '@/components/fields/shared/FormUploadScanStatus.vue';

interface NonInfectedStateCase {
    state: FormUploadScanDisplayState;
    expectedDataState: string;
    expectedText: string;
    expectSpinner: boolean;
    expectRetry: boolean;
    expectRemove: boolean;
}

const NON_INFECTED_CASES: readonly NonInfectedStateCase[] = [
    {
        state: 'uploading',
        expectedDataState: 'uploading',
        expectedText: 'Uploading…',
        expectSpinner: true,
        expectRetry: false,
        expectRemove: false,
    },
    {
        state: 'processing',
        expectedDataState: 'processing',
        expectedText: 'Processing…',
        expectSpinner: true,
        expectRetry: false,
        expectRemove: false,
    },
    {
        state: 'scanning',
        expectedDataState: 'scanning',
        expectedText: 'Checking for viruses…',
        expectSpinner: true,
        expectRetry: false,
        expectRemove: false,
    },
    {
        state: 'ready',
        expectedDataState: 'ready',
        expectedText: 'Ready',
        expectSpinner: false,
        expectRetry: false,
        expectRemove: false,
    },
    {
        state: 'clean',
        expectedDataState: 'ready',
        expectedText: 'Ready',
        expectSpinner: false,
        expectRetry: false,
        expectRemove: false,
    },
    {
        state: 'scan_failed',
        expectedDataState: 'scan_failed',
        expectedText: 'Could not complete the security check. Please retry.',
        expectSpinner: false,
        expectRetry: true,
        expectRemove: true,
    },
    {
        state: 'rejected',
        expectedDataState: 'rejected',
        expectedText: 'This file was rejected.',
        expectSpinner: false,
        expectRetry: false,
        expectRemove: true,
    },
];

describe('FormUploadScanStatus', () => {
    it.each(NON_INFECTED_CASES)(
        'renders state $state with polite live region and expected controls',
        ({
            state,
            expectedDataState,
            expectedText,
            expectSpinner,
            expectRetry,
            expectRemove,
        }) => {
            const wrapper = mount(FormUploadScanStatus, {
                props: { state, fileName: 'cv.pdf' },
            });

            const root = wrapper.get('[data-slot="upload-scan-status"]');
            expect(root.attributes('data-state')).toBe(expectedDataState);
            expect(wrapper.text()).toContain(expectedText);

            // Non-infected states use a polite status region and never render role="alert".
            const liveRegion = wrapper.get('[role="status"]');
            expect(liveRegion.attributes('aria-live')).toBe('polite');
            expect(liveRegion.attributes('aria-atomic')).toBe('true');
            expect(wrapper.find('[role="alert"]').exists()).toBe(false);

            const spinner = wrapper.find('svg');
            expect(spinner.attributes('aria-hidden')).toBe('true');
            expect(spinner.classes().includes('motion-safe:animate-spin')).toBe(expectSpinner);

            const retryBtn = wrapper.find('[data-action="retry-scan"]');
            expect(retryBtn.exists()).toBe(expectRetry);
            if (expectRetry) {
                expect(retryBtn.classes()).toContain('fb-touch-target');
                expect(retryBtn.attributes('aria-label')).toBe('Retry check for cv.pdf');
            }

            const removeBtn = wrapper.find('[data-action="remove-upload"]');
            expect(removeBtn.exists()).toBe(expectRemove);
            if (expectRemove) {
                expect(removeBtn.classes()).toContain('fb-touch-target');
                expect(removeBtn.attributes('aria-label')).toBe('Remove cv.pdf');
            }
        },
    );

    it('uses role="alert" with aria-live="assertive" ONLY for infected state', () => {
        const wrapper = mount(FormUploadScanStatus, {
            props: { state: 'infected', fileName: 'malware.exe' },
        });

        const root = wrapper.get('[data-slot="upload-scan-status"]');
        expect(root.attributes('data-state')).toBe('infected');

        const alert = wrapper.get('[role="alert"]');
        expect(alert.attributes('aria-live')).toBe('assertive');
        expect(alert.attributes('aria-atomic')).toBe('true');
        expect(alert.text()).toContain('malware.exe');
        expect(alert.text()).toContain(
            'This file was blocked because a threat was detected.',
        );
        expect(wrapper.find('[role="status"]').exists()).toBe(false);
        expect(wrapper.find('[data-action="retry-scan"]').exists()).toBe(false);

        const removeBtn = wrapper.get('[data-action="remove-upload"]');
        expect(removeBtn.classes()).toContain('fb-touch-target');
        expect(removeBtn.attributes('aria-label')).toBe('Remove malware.exe');
    });

    it('emits retry and remove from scan_failed buttons and disables retry while retrying', async () => {
        const wrapper = mount(FormUploadScanStatus, {
            props: {
                state: 'scan_failed',
                fileName: 'report.pdf',
                message: 'Still checking. Try again later.',
            },
        });

        expect(wrapper.text()).toContain('Still checking. Try again later.');

        await wrapper.get('[data-action="retry-scan"]').trigger('click');
        expect(wrapper.emitted('retry')).toHaveLength(1);

        await wrapper.get('[data-action="remove-upload"]').trigger('click');
        expect(wrapper.emitted('remove')).toHaveLength(1);

        await wrapper.setProps({ retrying: true });
        const retryBtn = wrapper.get('[data-action="retry-scan"]');
        expect(retryBtn.attributes('aria-disabled')).toBe('true');
        expect(retryBtn.attributes('disabled')).toBeUndefined();
        expect(retryBtn.attributes('aria-busy')).toBe('true');
        expect(retryBtn.attributes('aria-label')).toBe('Retrying check for report.pdf');
        expect(retryBtn.find('svg').classes()).toContain('motion-safe:animate-spin');

        const actionsGroup = retryBtn.element.parentElement;
        expect(actionsGroup?.classList.contains('flex-wrap')).toBe(true);
        expect(actionsGroup?.classList.contains('max-w-full')).toBe(true);

        await retryBtn.trigger('click');
        expect(wrapper.emitted('retry')).toHaveLength(1);
    });

    it('hides Retry button when showRetry=false and moves focus to Remove if Retry was focused', async () => {
        const showRetry = ref(true);
        const wrapper = mount(
            defineComponent({
                setup() {
                    return () =>
                        h(FormUploadScanStatus, {
                            state: 'scan_failed',
                            fileName: 'locked.pdf',
                            showRetry: showRetry.value,
                        });
                },
            }),
            { attachTo: document.body },
        );

        try {
            const retryBtn = wrapper.get('[data-action="retry-scan"]');
            (retryBtn.element as HTMLElement).focus();
            expect(document.activeElement).toBe(retryBtn.element);

            showRetry.value = false;
            await nextTick();
            await nextTick();

            expect(wrapper.find('[data-action="retry-scan"]').exists()).toBe(false);
            const removeBtn = wrapper.get('[data-action="remove-upload"]');
            expect(document.activeElement).toBe(removeBtn.element);
        } finally {
            wrapper.unmount();
        }
    });

    it('moves focus to parent [data-slot="upload-item"] when Retry transitions scan_failed -> scanning', async () => {
        const state = ref<FormUploadScanDisplayState>('scan_failed');
        const retrying = ref(false);

        const wrapper = mount(
            defineComponent({
                setup() {
                    return () =>
                        h(
                            'div',
                            {
                                'data-slot': 'upload-item',
                                'data-state': state.value,
                                tabindex: -1,
                            },
                            [
                                h(FormUploadScanStatus, {
                                    state: state.value,
                                    fileName: 'retry.pdf',
                                    retrying: retrying.value,
                                }),
                            ],
                        );
                },
            }),
            { attachTo: document.body },
        );

        try {
            const retryBtn = wrapper.get('[data-action="retry-scan"]');
            (retryBtn.element as HTMLElement).focus();
            await retryBtn.trigger('click');

            retrying.value = true;
            await nextTick();
            // aria-disabled keeps focus on Retry while in flight.
            expect(document.activeElement).toBe(retryBtn.element);

            state.value = 'scanning';
            retrying.value = false;
            await nextTick();
            await nextTick();

            expect(document.activeElement).toBe(wrapper.get('[data-slot="upload-item"]').element);
        } finally {
            wrapper.unmount();
        }
    });

    it.each<FormUploadScanDisplayState>(['ready', 'infected', 'rejected'])(
        'moves focus to parent [data-slot="upload-item"] when Retry transitions scan_failed -> %s',
        async (nextState) => {
            const state = ref<FormUploadScanDisplayState>('scan_failed');
            const retrying = ref(false);

            const wrapper = mount(
                defineComponent({
                    setup() {
                        return () =>
                            h(
                                'div',
                                {
                                    'data-slot': 'upload-item',
                                    'data-state': state.value,
                                },
                                [
                                    h(FormUploadScanStatus, {
                                        state: state.value,
                                        fileName: 'retry.pdf',
                                        retrying: retrying.value,
                                    }),
                                ],
                            );
                    },
                }),
                { attachTo: document.body },
            );

            try {
                const retryBtn = wrapper.get('[data-action="retry-scan"]');
                (retryBtn.element as HTMLElement).focus();
                await retryBtn.trigger('click');

                retrying.value = true;
                await nextTick();
                expect(document.activeElement).toBe(retryBtn.element);

                state.value = nextState;
                retrying.value = false;
                await nextTick();
                await nextTick();

                const uploadItem = wrapper.get('[data-slot="upload-item"]').element;
                expect(uploadItem.getAttribute('tabindex')).toBe('-1');
                expect(document.activeElement).toBe(uploadItem);
            } finally {
                wrapper.unmount();
            }
        },
    );

    it('does not steal focus from another input when Retry resolves, but recovers if focus fell to body', async () => {
        const state = ref<FormUploadScanDisplayState>('scan_failed');
        const retrying = ref(false);

        const wrapper = mount(
            defineComponent({
                setup() {
                    return () =>
                        h('div', [
                            h(
                                'div',
                                {
                                    'data-slot': 'upload-item',
                                    'data-state': state.value,
                                },
                                [
                                    h(FormUploadScanStatus, {
                                        state: state.value,
                                        fileName: 'retry.pdf',
                                        retrying: retrying.value,
                                    }),
                                ],
                            ),
                            h('input', { type: 'text', 'data-testid': 'other-input' }),
                        ]);
                },
            }),
            { attachTo: document.body },
        );

        try {
            const retryBtn = wrapper.get('[data-action="retry-scan"]');
            const otherInput = wrapper.get('[data-testid="other-input"]').element as HTMLElement;

            // User moves focus to another input while retry is in flight -> do not steal focus.
            (retryBtn.element as HTMLElement).focus();
            await retryBtn.trigger('click');
            retrying.value = true;
            await nextTick();

            otherInput.focus();
            expect(document.activeElement).toBe(otherInput);

            state.value = 'ready';
            retrying.value = false;
            await nextTick();
            await nextTick();

            expect(document.activeElement).toBe(otherInput);

            // Reset to scan_failed; focus falls to document.body while retrying -> recover focus.
            state.value = 'scan_failed';
            await nextTick();

            const nextRetryBtn = wrapper.get('[data-action="retry-scan"]');
            (nextRetryBtn.element as HTMLElement).focus();
            await nextRetryBtn.trigger('click');
            retrying.value = true;
            await nextTick();

            (nextRetryBtn.element as HTMLElement).blur();
            expect(document.activeElement).toBe(document.body);

            state.value = 'scanning';
            retrying.value = false;
            await nextTick();
            await nextTick();

            expect(document.activeElement).toBe(wrapper.get('[data-slot="upload-item"]').element);
        } finally {
            wrapper.unmount();
        }
    });

    it('emits remove on rejected and infected states and honors showRemove=false and disabled=true', async () => {
        const rejected = mount(FormUploadScanStatus, {
            props: {
                state: 'rejected',
                message: 'File exceeds scan limit.',
            },
        });

        expect(rejected.text()).toContain('File exceeds scan limit.');
        const removeBtn = rejected.get('[data-action="remove-upload"]');
        expect(removeBtn.attributes('aria-label')).toBe('Remove file');
        await removeBtn.trigger('click');
        expect(rejected.emitted('remove')).toHaveLength(1);

        await rejected.setProps({ showRemove: false });
        expect(rejected.find('[data-action="remove-upload"]').exists()).toBe(false);

        await rejected.setProps({ showRemove: true, disabled: true });
        expect(rejected.find('[data-action="remove-upload"]').exists()).toBe(false);
    });

    it('switches cleanly from polite live region to assertive alert when transitioning to infected', async () => {
        const wrapper = mount(FormUploadScanStatus, {
            props: { state: 'scanning', fileName: 'attachment.zip' },
        });

        expect(wrapper.find('[role="status"]').exists()).toBe(true);
        expect(wrapper.find('[role="alert"]').exists()).toBe(false);

        await wrapper.setProps({ state: 'infected' });

        expect(wrapper.find('[role="status"]').exists()).toBe(false);
        const alert = wrapper.get('[role="alert"]');
        expect(alert.attributes('aria-live')).toBe('assertive');
    });

    it('renders server messages as plain text rather than HTML', () => {
        const payload = '<img src=x onerror=alert(1)>';
        const wrapper = mount(FormUploadScanStatus, {
            props: { state: 'rejected', message: payload },
        });

        expect(wrapper.find('img').exists()).toBe(false);
        expect(wrapper.text()).toContain(payload);
    });
});

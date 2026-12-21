import { mount } from '@vue/test-utils';
import { createSSRApp, defineComponent, h, nextTick } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { describe, expect, it } from 'vitest';
import FormClosedView, {
    type FormAvailabilityState,
} from '@/components/core/FormClosedView.vue';
import { provideHeadingLevel } from '@/composables/context';

function makeAvailability(
    overrides: Partial<FormAvailabilityState> = {},
): FormAvailabilityState {
    return {
        open: false,
        status: 'closed',
        opensAt: null,
        closesAt: null,
        remaining: null,
        closedView: null,
        ...overrides,
    };
}

describe('FormClosedView', () => {
    it('renders default content and icon+text badge for all closed statuses', () => {
        const cases: Array<{
            status: FormAvailabilityState['status'];
            expectedBadge: string;
            expectedTitle: string;
            expectedMessage: string;
        }> = [
            {
                status: 'not_yet_open',
                expectedBadge: 'Not yet open',
                expectedTitle: 'This form is not open yet',
                expectedMessage:
                    'Submissions are not currently accepted. Please check back when the form opens.',
            },
            {
                status: 'closed',
                expectedBadge: 'Closed',
                expectedTitle: 'This form is closed',
                expectedMessage: 'This form is no longer accepting new submissions.',
            },
            {
                status: 'quota_reached',
                expectedBadge: 'Limit reached',
                expectedTitle: 'Submission limit reached',
                expectedMessage:
                    'This form has reached the maximum number of accepted submissions.',
            },
        ];

        for (const testCase of cases) {
            const wrapper = mount(FormClosedView, {
                props: { availability: makeAvailability({ status: testCase.status }) },
            });

            const root = wrapper.find('[data-slot="form-closed-view"]');
            expect(root.attributes('role')).toBe('status');
            expect(root.attributes('aria-live')).toBe('polite');
            expect(root.attributes('data-status')).toBe(testCase.status);

            const badge = wrapper.find('[data-slot="form-closed-status-badge"]');
            expect(badge.find('svg[aria-hidden="true"]').exists()).toBe(true);
            expect(badge.text()).toBe(testCase.expectedBadge);

            const heading = wrapper.find('h2');
            expect(heading.exists()).toBe(true);
            expect(heading.text()).toBe(testCase.expectedTitle);
            expect(root.attributes('aria-labelledby')).toBe(heading.attributes('id'));
            expect(wrapper.text()).toContain(testCase.expectedMessage);

            wrapper.unmount();
        }
    });

    it('overrides defaults with custom closedView and escapes untrusted HTML', () => {
        const xss = '<img src=x onerror=alert(1)>';
        const wrapper = mount(FormClosedView, {
            props: {
                availability: makeAvailability({
                    status: 'closed',
                    closedView: {
                        title: `Maintenance ${xss}`,
                        message: `Back soon ${xss}`,
                    },
                }),
            },
        });

        expect(wrapper.find('img').exists()).toBe(false);
        expect(wrapper.find('h2').text()).toBe(`Maintenance ${xss}`);
        expect(wrapper.text()).toContain(`Back soon ${xss}`);

        wrapper.unmount();
    });

    it('falls back to default title and message when closedView fields are blank', () => {
        const wrapper = mount(FormClosedView, {
            props: {
                availability: makeAvailability({
                    status: 'quota_reached',
                    closedView: { title: '   ', message: '' },
                }),
            },
        });

        expect(wrapper.find('h2').text()).toBe('Submission limit reached');
        expect(wrapper.text()).toContain(
            'This form has reached the maximum number of accepted submissions.',
        );

        wrapper.unmount();
    });

    it('respects useHeadingLevel context and clamps baseHeadingLevel override', () => {
        const Wrapper = defineComponent({
            setup() {
                provideHeadingLevel(3);
                return () =>
                    h(FormClosedView, {
                        availability: makeAvailability({ status: 'closed' }),
                    });
            },
        });

        const inherited = mount(Wrapper);
        expect(inherited.find('h3').exists()).toBe(true);
        expect(inherited.find('h2').exists()).toBe(false);
        inherited.unmount();

        const clampedHigh = mount(FormClosedView, {
            props: {
                availability: makeAvailability({ status: 'closed' }),
                baseHeadingLevel: 9,
            },
        });
        expect(clampedHigh.find('h6').exists()).toBe(true);
        clampedHigh.unmount();

        const clampedLow = mount(FormClosedView, {
            props: {
                availability: makeAvailability({ status: 'closed' }),
                baseHeadingLevel: 1,
            },
        });
        expect(clampedLow.find('h2').exists()).toBe(true);
        clampedLow.unmount();
    });

    it('formats valid ISO timestamps in <time> with timezone once mounted, stays deterministic in SSR, and handles invalid date strings safely', async () => {
        const ssrHtml = await renderToString(
            createSSRApp(FormClosedView, {
                availability: makeAvailability({
                    status: 'not_yet_open',
                    opensAt: '2026-12-25T09:00:00Z',
                }),
            }),
        );
        expect(ssrHtml).toContain('datetime="2026-12-25T09:00:00Z"');
        expect(ssrHtml).toContain('>2026-12-25T09:00:00Z</time>');

        const validOpen = mount(FormClosedView, {
            props: {
                availability: makeAvailability({
                    status: 'not_yet_open',
                    opensAt: '2026-12-25T09:00:00Z',
                    closesAt: '2026-12-31T23:59:00Z',
                }),
            },
        });
        await nextTick();

        const opensTime = validOpen.find('[data-closed-meta="opens-at"] time');
        expect(opensTime.attributes('datetime')).toBe('2026-12-25T09:00:00Z');
        expect(opensTime.text()).toContain('2026');
        const expectedTzPart = new Intl.DateTimeFormat(undefined, {
            year: 'numeric',
            month: 'short',
            day: 'numeric',
            hour: 'numeric',
            minute: '2-digit',
            timeZoneName: 'short',
        })
            .formatToParts(new Date('2026-12-25T09:00:00Z'))
            .find((part) => part.type === 'timeZoneName')?.value;
        if (expectedTzPart) {
            expect(opensTime.text()).toContain(expectedTzPart);
        }

        const closesTime = validOpen.find('[data-closed-meta="closes-at"] time');
        expect(closesTime.attributes('datetime')).toBe('2026-12-31T23:59:00Z');
        expect(validOpen.find('[data-closed-meta="closes-at"] dt').text()).toBe('Closes');
        validOpen.unmount();

        const closedLabel = mount(FormClosedView, {
            props: {
                availability: makeAvailability({
                    status: 'closed',
                    closesAt: '2026-10-01T12:00:00Z',
                }),
            },
        });
        expect(closedLabel.find('[data-closed-meta="closes-at"] dt').text()).toBe('Closed');
        closedLabel.unmount();

        const invalidDate = mount(FormClosedView, {
            props: {
                availability: makeAvailability({
                    status: 'not_yet_open',
                    opensAt: 'not-a-valid-date',
                }),
            },
        });
        const opensMeta = invalidDate.find('[data-closed-meta="opens-at"]');
        expect(opensMeta.find('time').exists()).toBe(false);
        expect(opensMeta.text()).toContain('not-a-valid-date');
        expect(invalidDate.text()).not.toContain('Invalid Date');
        invalidDate.unmount();
    });
});

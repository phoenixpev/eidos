import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import FormReviewSummary from '@/components/ux/FormReviewSummary.vue';
import FormTaskList from '@/components/ux/FormTaskList.vue';
import type { ResolvedTaskGroup, ResolvedTaskItem, ReviewSummaryGroup } from '@/types/ux';

function makeTask(overrides: Partial<ResolvedTaskItem> = {}): ResolvedTaskItem {
    return {
        name: 'details',
        label: 'Your details',
        hint: 'Provide your legal name',
        optional: false,
        dependsOn: [],
        unmetDependencies: [],
        prerequisiteMessage: '',
        pages: ['details'],
        fieldPaths: ['full_name'],
        status: 'not_started',
        markedComplete: false,
        validatedHash: null,
        completedAt: null,
        ...overrides,
    };
}

describe('FormTaskList and FormReviewSummary accessibility & change links', () => {
    it('renders cannot_start_yet and not_applicable as plain spans without aria-describedby and keeps submit enabled', async () => {
        const readyTask = makeTask({
            name: 'applicant',
            label: 'Applicant details',
            status: 'not_started',
        });
        const lockedTask = makeTask({
            name: 'declaration',
            label: 'Sign declaration',
            hint: null,
            dependsOn: ['applicant'],
            unmetDependencies: ['applicant'],
            prerequisiteMessage: 'Complete Applicant details first',
            status: 'cannot_start_yet',
        });
        const naTask = makeTask({
            name: 'company_tax',
            label: 'Company tax ID',
            hint: null,
            status: 'not_applicable',
        });
        const groups: ResolvedTaskGroup[] = [
            {
                name: 'prepare',
                label: 'Prepare application',
                tasks: [readyTask, lockedTask, naTask],
            },
        ];

        const wrapper = mount(FormTaskList, {
            props: {
                groups,
                progressSummary: 'You have completed 0 of 2 sections',
                incompleteTasks: [readyTask, lockedTask],
                submitAttempted: true,
                draftsEnabled: false,
            },
        });

        // Unsaved-progress warning appears when drafts disabled
        expect(wrapper.find('[role="note"]').text()).toContain('Your progress will be lost');

        // Locked task is plain <span> without aria-describedby, with status tag and prerequisite text adjacent
        const lockedItem = wrapper.find('[data-form-task="declaration"]');
        expect(lockedItem.find('a').exists()).toBe(false);
        expect(lockedItem.find('button').exists()).toBe(false);
        expect(lockedItem.find('span[aria-describedby]').exists()).toBe(false);
        const lockedLabel = lockedItem.find('span');
        expect(lockedLabel.exists()).toBe(true);
        expect(lockedLabel.text()).toBe('Sign declaration');
        expect(lockedItem.find('[data-slot="task-status-tag"]').text()).toBe('Cannot start yet');
        expect(lockedItem.text()).toContain('Complete Applicant details first');

        // N/A task is also plain <span> (not link/button) without aria-describedby and with adjacent status tag
        const naItem = wrapper.find('[data-form-task="company_tax"]');
        expect(naItem.find('a').exists()).toBe(false);
        expect(naItem.find('button').exists()).toBe(false);
        expect(naItem.find('span[aria-describedby]').exists()).toBe(false);
        expect(naItem.find('span').text()).toBe('Company tax ID');
        expect(naItem.find('[data-slot="task-status-tag"]').text()).toBe('Not applicable');

        // Ready task renders a link and emits open
        const readyLink = wrapper.find('[data-form-task="applicant"] a');
        expect(readyLink.exists()).toBe(true);
        await readyLink.trigger('click');
        expect(wrapper.emitted('open')).toEqual([['applicant']]);

        // Error summary renders locked task as plain span and ready task as clickable link
        const summary = wrapper.find('[data-slot="task-list-error-summary"]');
        expect(summary.attributes('role')).toBe('alert');
        expect(summary.findAll('a')).toHaveLength(1);
        expect(summary.text()).toContain('Sign declaration — Complete Applicant details first');

        // Submit button intentionally stays enabled so clicking reveals incomplete tasks
        const submitBtn = wrapper.find('[data-slot="task-list-submit"] button');
        expect(submitBtn.attributes('disabled')).toBeUndefined();
        await submitBtn.trigger('click');
        expect(wrapper.emitted('submit')).toHaveLength(1);

        wrapper.unmount();
    });

    it('renders semantic <dl> rows with WCAG SC 2.4.4 sr-only change links in FormReviewSummary', async () => {
        const groups: ReviewSummaryGroup[] = [
            {
                key: 'contact',
                heading: 'Contact details',
                rows: [
                    {
                        path: 'email',
                        label: 'Email address',
                        displayValue: 'ada@example.com',
                        empty: false,
                        required: true,
                        redacted: false,
                        canChange: true,
                        href: '?step=contact&field=email',
                    },
                    {
                        path: 'phone',
                        label: 'Phone number',
                        displayValue: '',
                        empty: true,
                        required: true,
                        redacted: false,
                        canChange: true,
                        href: '?step=contact&field=phone',
                    },
                    {
                        path: 'ssn',
                        label: 'Tax number',
                        displayValue: '123-45-6789',
                        empty: false,
                        required: true,
                        redacted: true,
                        canChange: false,
                        href: '?step=contact&field=ssn',
                    },
                ],
            },
        ];

        const wrapper = mount(FormReviewSummary, {
            props: { groups },
        });

        expect(wrapper.find('dl').exists()).toBe(true);
        expect(wrapper.findAll('dt').map((dt) => dt.text())).toEqual([
            'Email address',
            'Phone number',
            'Tax number',
        ]);

        const emailLink = wrapper.find('[data-form-change-link="email"]');
        expect(emailLink.exists()).toBe(true);
        expect(emailLink.text()).toContain('Change');
        expect(emailLink.find('.sr-only').text().trim()).toBe('Email address');

        const phoneLink = wrapper.find('[data-form-change-link="phone"]');
        expect(phoneLink.text()).toContain('Enter');
        expect(phoneLink.find('.sr-only').text().trim()).toBe('Phone number');

        // Redacted row never exposes raw value and hides change link when canChange is false
        const ssnRow = wrapper.find('[data-review-row="ssn"]');
        expect(ssnRow.text()).not.toContain('123-45-6789');
        expect(ssnRow.text()).toContain('••••');
        expect(ssnRow.find('.sr-only').text()).toBe('Redacted');
        expect(wrapper.find('[data-form-change-link="ssn"]').exists()).toBe(false);

        await emailLink.trigger('click');
        expect(wrapper.emitted('change')?.[0]?.[0]).toMatchObject({ path: 'email' });

        // Readonly mode omits all change links
        await wrapper.setProps({ readonly: true });
        expect(wrapper.findAll('[data-slot="change-link"]')).toHaveLength(0);

        wrapper.unmount();
    });
});

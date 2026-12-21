import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import FieldReviewBadge, {
    type ReviewCommentItem,
} from '@/components/fields/shared/FieldReviewBadge.vue';
import FormComparisonView from '@/components/modes/FormComparisonView.vue';

function makeComment(overrides: Partial<ReviewCommentItem> = {}): ReviewCommentItem {
    return {
        id: 'c-1',
        fieldPath: 'email',
        authorName: 'Taylor',
        status: 'comment',
        body: 'Please double-check this value.',
        createdAt: '2026-12-20T10:00:00Z',
        resolvedAt: null,
        ...overrides,
    };
}

describe('FormComparisonView', () => {
    it('classifies added, changed, removed, and unchanged keys with semantic table markup and icon+text badges', () => {
        const wrapper = mount(FormComparisonView, {
            props: {
                originalValues: {
                    name: 'Alice',
                    role: 'Member',
                    obsolete: 'old value',
                    active: true,
                    emptyVal: null,
                },
                proposedValues: {
                    name: 'Alice',
                    role: 'Admin',
                    department: 'Engineering',
                    active: true,
                    emptyVal: null,
                },
                labels: {
                    name: 'Full name',
                    role: 'Role',
                    department: 'Department',
                    obsolete: 'Legacy field',
                },
            },
        });

        expect(wrapper.find('table caption').exists()).toBe(true);
        const colHeaders = wrapper.findAll('thead th[scope="col"]').map((th) => th.text());
        expect(colHeaders).toEqual(['Field', 'Status', 'Original', 'Proposed']);

        const expectedRows: Array<{ path: string; status: string; badge: string; label: string }> = [
            { path: 'name', status: 'unchanged', badge: 'Unchanged', label: 'Full name' },
            { path: 'role', status: 'changed', badge: 'Changed', label: 'Role' },
            { path: 'obsolete', status: 'removed', badge: 'Removed', label: 'Legacy field' },
            { path: 'active', status: 'unchanged', badge: 'Unchanged', label: 'active' },
            { path: 'emptyVal', status: 'unchanged', badge: 'Unchanged', label: 'emptyVal' },
            { path: 'department', status: 'added', badge: 'Added', label: 'Department' },
        ];

        for (const expected of expectedRows) {
            const row = wrapper.find(`tr[data-comparison-row="${expected.path}"]`);
            expect(row.exists()).toBe(true);
            expect(row.attributes('data-status')).toBe(expected.status);
            expect(row.find('th[scope="row"]').text()).toBe(expected.label);

            const badge = row.find('[data-slot="comparison-status-badge"]');
            expect(badge.find('svg[aria-hidden="true"]').exists()).toBe(true);
            expect(badge.text()).toBe(expected.badge);
        }

        expect(wrapper.find('tr[data-comparison-row="active"]').text()).toContain('Yes');
        expect(
            wrapper.find('tr[data-comparison-row="emptyVal"] [data-comparison-col="original"]').text(),
        ).toContain('—');
        expect(
            wrapper.find('tr[data-comparison-row="department"] [data-comparison-col="original"]').text(),
        ).toContain('—');
        expect(
            wrapper.find('tr[data-comparison-row="obsolete"] [data-comparison-col="proposed"]').text(),
        ).toContain('—');
        expect(wrapper.find('[role="status"]').text()).toBe('3 changes of 6 fields');

        wrapper.unmount();
    });

    it('handles deep equality for nested objects, arrays, booleans, and empty strings', () => {
        const wrapper = mount(FormComparisonView, {
            props: {
                originalValues: {
                    meta: { a: 1, b: { c: true, d: [1, 2] } },
                    tags: ['alpha', 'beta'],
                    items: [{ id: 1, qty: 2 }],
                    flag: false,
                    note: '',
                },
                proposedValues: {
                    meta: { b: { d: [1, 2], c: true }, a: 1 },
                    tags: ['alpha', 'beta'],
                    items: [{ id: 1, qty: 3 }],
                    flag: true,
                    note: 'Updated',
                },
            },
        });

        expect(wrapper.find('tr[data-comparison-row="meta"]').attributes('data-status')).toBe(
            'unchanged',
        );
        expect(wrapper.find('tr[data-comparison-row="tags"]').attributes('data-status')).toBe(
            'unchanged',
        );
        expect(wrapper.find('tr[data-comparison-row="items"]').attributes('data-status')).toBe(
            'changed',
        );
        expect(
            wrapper.find('tr[data-comparison-row="flag"] [data-comparison-col="original"]').text(),
        ).toContain('No');
        expect(
            wrapper.find('tr[data-comparison-row="flag"] [data-comparison-col="proposed"]').text(),
        ).toContain('Yes');
        expect(
            wrapper.find('tr[data-comparison-row="note"] [data-comparison-col="original"]').text(),
        ).toContain('(empty)');

        expect(wrapper.find('tr[data-comparison-row="items"] pre').exists()).toBe(true);
        expect(wrapper.find('tr[data-comparison-row="tags"]').text()).toContain('alpha, beta');

        wrapper.unmount();
    });

    it('supports onlyChanged prop, Show changes only toggle with fb-touch-target, and empty states', async () => {
        const emptyWrapper = mount(FormComparisonView, {
            props: { originalValues: {}, proposedValues: {} },
        });
        expect(emptyWrapper.find('[data-comparison-empty="no-fields"]').text()).toContain(
            'No fields to compare.',
        );
        emptyWrapper.unmount();

        const wrapper = mount(FormComparisonView, {
            props: {
                originalValues: { a: 'same', b: 'old' },
                proposedValues: { a: 'same', b: 'new' },
                onlyChanged: true,
            },
        });

        const checkbox = wrapper.find('[data-comparison-filter]');
        expect(checkbox.element.closest('.fb-touch-target')).not.toBeNull();
        expect(wrapper.find('tr[data-comparison-row="a"]').exists()).toBe(false);
        expect(wrapper.find('tr[data-comparison-row="b"]').exists()).toBe(true);

        await checkbox.setValue(false);
        expect(wrapper.find('tr[data-comparison-row="a"]').exists()).toBe(true);
        expect(wrapper.find('tr[data-comparison-row="b"]').exists()).toBe(true);

        await wrapper.setProps({
            originalValues: { a: 'same' },
            proposedValues: { a: 'same' },
        });
        await checkbox.setValue(true);
        expect(wrapper.find('[data-comparison-empty="no-changes"]').text()).toContain(
            'No changes detected.',
        );

        wrapper.unmount();
    });

    it('supports fieldPaths ordering and nested dot-paths', () => {
        const wrapper = mount(FormComparisonView, {
            props: {
                originalValues: { address: { city: 'Austin' }, zip: '78701', extra: 'ignore' },
                proposedValues: { address: { city: 'Boston' }, zip: '02101', extra: 'changed' },
                fieldPaths: ['zip', 'address.city', 'constructor.prototype', '__proto__'],
                labels: { 'address.city': 'City', zip: 'Postal code' },
            },
        });

        const rowKeys = wrapper
            .findAll('tbody tr')
            .map((tr) => tr.attributes('data-comparison-row'));
        expect(rowKeys).toEqual(['zip', 'address.city']);
        expect(
            wrapper.find('tr[data-comparison-row="address.city"] th[scope="row"]').text(),
        ).toBe('City');
        expect(
            wrapper.find('tr[data-comparison-row="address.city"] [data-comparison-col="original"]').text(),
        ).toContain('Austin');
        expect(
            wrapper.find('tr[data-comparison-row="address.city"] [data-comparison-col="proposed"]').text(),
        ).toContain('Boston');

        wrapper.unmount();
    });

    it('ignores prototype-pollution keys and handles circular references and XSS without crashing', () => {
        const original = JSON.parse('{"__proto__":{"polluted":true},"name":"Alice","constructor":"bad"}') as Record<string, unknown>;
        const proposed = JSON.parse('{"__proto__":{"polluted":false},"name":"<img src=x onerror=alert(1)>","prototype":"bad"}') as Record<string, unknown>;

        const cyclicA: Record<string, unknown> = { label: 'node' };
        cyclicA.self = cyclicA;
        const cyclicB: Record<string, unknown> = { label: 'node' };
        cyclicB.self = cyclicB;
        const cyclicDiff: Record<string, unknown> = { label: 'other' };
        cyclicDiff.self = cyclicDiff;

        original.loopSame = cyclicA;
        proposed.loopSame = cyclicB;
        original.loopDiff = cyclicA;
        proposed.loopDiff = cyclicDiff;

        const wrapper = mount(FormComparisonView, {
            props: {
                originalValues: original,
                proposedValues: proposed,
            },
        });

        expect(({} as Record<string, unknown>).polluted).toBeUndefined();
        expect(wrapper.find('tr[data-comparison-row="__proto__"]').exists()).toBe(false);
        expect(wrapper.find('tr[data-comparison-row="constructor"]').exists()).toBe(false);
        expect(wrapper.find('tr[data-comparison-row="prototype"]').exists()).toBe(false);

        expect(wrapper.find('tr[data-comparison-row="loopSame"]').attributes('data-status')).toBe(
            'unchanged',
        );
        expect(wrapper.find('tr[data-comparison-row="loopDiff"]').attributes('data-status')).toBe(
            'changed',
        );
        expect(wrapper.find('tr[data-comparison-row="loopDiff"]').text()).toContain('[Circular]');

        expect(wrapper.find('img').exists()).toBe(false);
        expect(wrapper.find('tr[data-comparison-row="name"]').text()).toContain(
            '<img src=x onerror=alert(1)>',
        );

        wrapper.unmount();
    });
});

describe('FieldReviewBadge', () => {
    it('hides when there are no comments, not locked, and canReview is false', () => {
        const wrapper = mount(FieldReviewBadge, {
            props: { fieldPath: 'email', comments: [], canReview: false, locked: false },
        });
        expect(wrapper.find('[data-slot="field-review-badge"]').exists()).toBe(false);
        wrapper.unmount();
    });

    it('derives icon+text badge label from comment history precedence', () => {
        const cases: Array<{ comments: ReviewCommentItem[]; expectedLabel: string; state: string }> = [
            {
                comments: [makeComment({ id: 'c1', status: 'comment' })],
                expectedLabel: '1 comment',
                state: 'comment',
            },
            {
                comments: [
                    makeComment({ id: 'c1', status: 'comment' }),
                    makeComment({ id: 'c2', status: 'comment' }),
                ],
                expectedLabel: '2 comments',
                state: 'comment',
            },
            {
                comments: [
                    makeComment({ id: 'c1', status: 'changes_requested', createdAt: '2026-12-20T10:00:00Z' }),
                    makeComment({ id: 'c2', status: 'comment', createdAt: '2026-12-20T11:00:00Z' }),
                ],
                expectedLabel: 'Changes requested',
                state: 'changes_requested',
            },
            {
                comments: [
                    makeComment({ id: 'c1', status: 'changes_requested', createdAt: '2026-12-20T10:00:00Z' }),
                    makeComment({ id: 'c2', status: 'resolved', createdAt: '2026-12-20T11:00:00Z' }),
                ],
                expectedLabel: 'Resolved',
                state: 'resolved',
            },
            {
                comments: [
                    makeComment({ id: 'c1', status: 'changes_requested', createdAt: '2026-12-20T10:00:00Z' }),
                    makeComment({ id: 'c2', status: 'approved', createdAt: '2026-12-20T11:00:00Z' }),
                ],
                expectedLabel: 'Approved',
                state: 'approved',
            },
        ];

        for (const testCase of cases) {
            const wrapper = mount(FieldReviewBadge, {
                props: { fieldPath: 'email', comments: testCase.comments },
            });

            const trigger = wrapper.find('[data-slot="field-review-trigger"]');
            expect(trigger.classes()).toContain('fb-touch-target');
            expect(trigger.find('svg[aria-hidden="true"]').exists()).toBe(true);
            expect(trigger.text()).toBe(testCase.expectedLabel);
            expect(
                wrapper.find('[data-slot="field-review-badge"]').attributes('data-review-state'),
            ).toBe(testCase.state);

            wrapper.unmount();
        }
    });

    it('toggles popover with aria-expanded/aria-controls, handles Escape focus return and outside click, and renders safe comment content', async () => {
        const xss = '<img src=x onerror=alert(1)>';
        const wrapper = mount(FieldReviewBadge, {
            attachTo: document.body,
            props: {
                fieldPath: 'address.city',
                comments: [
                    makeComment({
                        id: 'c-xss',
                        authorName: null,
                        status: 'changes_requested',
                        body: `Fix city ${xss}`,
                        createdAt: 'not-a-timestamp',
                    }),
                ],
                canReview: false,
            },
        });

        const trigger = wrapper.find('[data-slot="field-review-trigger"]');
        expect(trigger.attributes('aria-expanded')).toBe('false');
        const controlsId = trigger.attributes('aria-controls');
        expect(controlsId).toBeTruthy();
        expect(wrapper.find('[data-slot="field-review-popover"]').exists()).toBe(false);

        await trigger.trigger('click');
        expect(trigger.attributes('aria-expanded')).toBe('true');

        const popover = wrapper.find('[data-slot="field-review-popover"]');
        expect(popover.exists()).toBe(true);
        expect(popover.attributes('id')).toBe(controlsId);
        expect(popover.find('img').exists()).toBe(false);
        expect(popover.text()).toContain('Reviewer');
        expect(popover.text()).toContain(`Fix city ${xss}`);
        expect(popover.text()).toContain('not-a-timestamp');
        expect(popover.text()).not.toContain('Invalid Date');

        // Actions and composer hidden when canReview is false
        expect(popover.find('[data-review-action="approve"]').exists()).toBe(false);
        expect(popover.find('[data-review-composer]').exists()).toBe(false);

        // Escape dismisses popover and returns focus to trigger
        await popover.trigger('keydown', { key: 'Escape' });
        expect(trigger.attributes('aria-expanded')).toBe('false');
        expect(wrapper.find('[data-slot="field-review-popover"]').exists()).toBe(false);
        expect(document.activeElement).toBe(trigger.element);

        // Re-open and dismiss via outside pointerdown
        await trigger.trigger('click');
        expect(wrapper.find('[data-slot="field-review-popover"]').exists()).toBe(true);
        document.body.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true }));
        await wrapper.vm.$nextTick();
        expect(wrapper.find('[data-slot="field-review-popover"]').exists()).toBe(false);

        wrapper.unmount();
    });

    it('emits typed update-status and add-comment events when canReview is true', async () => {
        const wrapper = mount(FieldReviewBadge, {
            props: {
                fieldPath: 'email',
                comments: [
                    makeComment({ id: 'c-req', status: 'changes_requested' }),
                ],
                canReview: true,
                locked: false,
            },
        });

        await wrapper.find('[data-slot="field-review-trigger"]').trigger('click');

        const approveBtn = wrapper.find('[data-review-action="approve"]');
        const requestChangesBtn = wrapper.find('[data-review-action="request-changes"]');
        const resolveBtn = wrapper.find('[data-review-action="resolve"]');
        expect(approveBtn.classes()).toContain('fb-touch-target');
        expect(requestChangesBtn.classes()).toContain('fb-touch-target');
        expect(resolveBtn.classes()).toContain('fb-touch-target');

        await approveBtn.trigger('click');
        await requestChangesBtn.trigger('click');
        await resolveBtn.trigger('click');

        expect(wrapper.emitted('update-status')).toEqual([
            [{ fieldPath: 'email', commentId: null, status: 'approved' }],
            [{ fieldPath: 'email', commentId: null, status: 'changes_requested' }],
            [{ fieldPath: 'email', commentId: 'c-req', status: 'resolved' }],
        ]);

        const composer = wrapper.find('[data-review-composer]');
        const submitBtn = wrapper.find('[data-review-submit]');
        expect(submitBtn.classes()).toContain('fb-touch-target');
        expect((submitBtn.element as HTMLButtonElement).disabled).toBe(true);

        await composer.setValue('   ');
        expect((submitBtn.element as HTMLButtonElement).disabled).toBe(true);

        await composer.setValue('  Updated format looks good  ');
        expect((submitBtn.element as HTMLButtonElement).disabled).toBe(false);
        await wrapper.find('form').trigger('submit');

        expect(wrapper.emitted('add-comment')).toEqual([
            [{ fieldPath: 'email', body: 'Updated format looks good', status: 'comment' }],
        ]);
        expect((composer.element as HTMLTextAreaElement).value).toBe('');

        wrapper.unmount();
    });

    it('renders Approved — locked indicator and disables review controls when locked', async () => {
        const wrapper = mount(FieldReviewBadge, {
            props: {
                fieldPath: 'email',
                comments: [makeComment({ id: 'c-1', status: 'approved' })],
                canReview: true,
                locked: true,
            },
        });

        const root = wrapper.find('[data-slot="field-review-badge"]');
        expect(root.attributes('data-review-state')).toBe('locked');
        expect(root.attributes('data-locked')).toBe('true');

        const trigger = wrapper.find('[data-slot="field-review-trigger"]');
        expect(trigger.find('svg[aria-hidden="true"]').exists()).toBe(true);
        expect(trigger.text()).toBe('Approved — locked');

        await trigger.trigger('click');
        const popover = wrapper.find('[data-slot="field-review-popover"]');
        expect(popover.find('[data-review-locked-banner]').text()).toBe('Approved — locked');
        expect(popover.find('[data-review-action="approve"]').exists()).toBe(false);
        expect(popover.find('[data-review-action="request-changes"]').exists()).toBe(false);
        expect(popover.find('[data-review-action="resolve"]').exists()).toBe(false);
        expect(popover.find('[data-review-composer]').exists()).toBe(false);

        wrapper.unmount();
    });
});

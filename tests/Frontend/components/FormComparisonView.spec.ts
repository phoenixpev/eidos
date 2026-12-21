import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { computed, defineComponent, h, nextTick, ref } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import FormPresenceBanner from '@/components/core/FormPresenceBanner.vue';
import FieldReviewBadge, {
    type ReviewCommentItem,
} from '@/components/fields/shared/FieldReviewBadge.vue';
import FieldWrapper from '@/components/fields/shared/FieldWrapper.vue';
import FormComparisonView from '@/components/modes/FormComparisonView.vue';
import {
    provideFormRuntime,
    provideHeadingLevel,
} from '@/composables/context';
import { FORM_MODAL_DEPTH_KEY } from '@/components/core/FormModal.vue';
import type { FieldSchema, FormBuilderRuntime, FormSchema } from '@/types';

const mountedWrappers: VueWrapper[] = [];

function track<T extends VueWrapper>(wrapper: T): T {
    mountedWrappers.push(wrapper);
    return wrapper;
}

afterEach(() => {
    while (mountedWrappers.length > 0) {
        mountedWrappers.pop()?.unmount();
    }
    document.body.innerHTML = '';
});

function getPopover(): HTMLElement | null {
    return document.body.querySelector('[data-slot="field-review-popover"]');
}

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
    it('classifies added, changed, removed, and unchanged keys with explicit ARIA table roles, icon+text badges, and screen-reader empty labels', () => {
        const wrapper = track(
            mount(FormComparisonView, {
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
            }),
        );

        const scrollRegion = wrapper.find('[role="region"][aria-label="Field comparison table"]');
        expect(scrollRegion.exists()).toBe(true);
        expect(scrollRegion.attributes('tabindex')).toBe('0');
        expect(scrollRegion.classes()).toContain('focus-visible:ring-2');
        expect(scrollRegion.classes()).toContain('focus-visible:ring-fb-ring');

        expect(wrapper.find('table').attributes('role')).toBe('table');
        expect(wrapper.find('thead').attributes('role')).toBe('rowgroup');
        expect(wrapper.find('tbody').attributes('role')).toBe('rowgroup');
        expect(wrapper.find('thead tr').attributes('role')).toBe('row');
        expect(wrapper.find('table caption').exists()).toBe(true);

        const colHeaders = wrapper.findAll('thead th[scope="col"]');
        expect(colHeaders.map((th) => th.text())).toEqual([
            'Field',
            'Status',
            'Original',
            'Proposed',
        ]);
        expect(colHeaders.every((th) => th.attributes('role') === 'columnheader')).toBe(true);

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
            expect(row.attributes('role')).toBe('row');
            expect(row.attributes('data-status')).toBe(expected.status);
            const rowHeader = row.find('th[scope="row"]');
            expect(rowHeader.attributes('role')).toBe('rowheader');
            expect(rowHeader.text()).toBe(expected.label);
            expect(row.findAll('td').every((td) => td.attributes('role') === 'cell')).toBe(true);

            const badge = row.find('[data-slot="comparison-status-badge"]');
            expect(badge.find('svg[aria-hidden="true"]').exists()).toBe(true);
            expect(badge.text()).toBe(expected.badge);

            const mobileLabels = row.findAll('td > span.sm\\:hidden');
            expect(mobileLabels).toHaveLength(2);
            expect(mobileLabels.map((el) => el.text())).toEqual(['Original', 'Proposed']);
            expect(mobileLabels.every((el) => el.attributes('aria-hidden') === undefined)).toBe(true);
        }

        expect(wrapper.find('tr[data-comparison-row="active"]').text()).toContain('Yes');

        const emptyCell = wrapper.find(
            'tr[data-comparison-row="emptyVal"] [data-comparison-col="original"]',
        );
        expect(emptyCell.find('span[aria-hidden="true"]').text()).toBe('—');
        expect(emptyCell.find('span.sr-only').text()).toBe('Empty');

        const addedOriginal = wrapper.find(
            'tr[data-comparison-row="department"] [data-comparison-col="original"]',
        );
        expect(addedOriginal.find('span[aria-hidden="true"]').text()).toBe('—');
        expect(addedOriginal.find('span.sr-only').text()).toBe('Empty');

        const removedProposed = wrapper.find(
            'tr[data-comparison-row="obsolete"] [data-comparison-col="proposed"]',
        );
        expect(removedProposed.find('span[aria-hidden="true"]').text()).toBe('—');
        expect(removedProposed.find('span.sr-only').text()).toBe('Empty');

        expect(wrapper.find('[role="status"]').text()).toBe('3 changes of 6 fields');
    });

    it('respects useHeadingLevel context and clamps baseHeadingLevel override', () => {
        const Inherited = defineComponent({
            setup() {
                provideHeadingLevel(4);
                return () =>
                    h(FormComparisonView, {
                        originalValues: { a: '1' },
                        proposedValues: { a: '2' },
                    });
            },
        });

        const inherited = track(mount(Inherited));
        expect(inherited.find('h4').text()).toBe('Field comparison');
        expect(inherited.find('h2').exists()).toBe(false);

        const clampedHigh = track(
            mount(FormComparisonView, {
                props: {
                    originalValues: { a: '1' },
                    proposedValues: { a: '2' },
                    baseHeadingLevel: 9,
                },
            }),
        );
        expect(clampedHigh.find('h6').exists()).toBe(true);

        const clampedLow = track(
            mount(FormComparisonView, {
                props: {
                    originalValues: { a: '1' },
                    proposedValues: { a: '2' },
                    baseHeadingLevel: 1,
                },
            }),
        );
        expect(clampedLow.find('h2').exists()).toBe(true);
    });

    it('handles deep equality for nested objects, arrays, booleans, and empty strings', () => {
        const wrapper = track(
            mount(FormComparisonView, {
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
            }),
        );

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
    });

    it('supports onlyChanged prop, filter-aware live summary, forced-colors focus outline, and empty states', async () => {
        const emptyWrapper = track(
            mount(FormComparisonView, {
                props: { originalValues: {}, proposedValues: {} },
            }),
        );
        expect(emptyWrapper.find('[data-comparison-empty="no-fields"]').text()).toContain(
            'No fields to compare.',
        );
        expect(emptyWrapper.find('[role="status"]').text()).toBe('No fields');

        const wrapper = track(
            mount(FormComparisonView, {
                props: {
                    originalValues: { a: 'same', b: 'old' },
                    proposedValues: { a: 'same', b: 'new' },
                    onlyChanged: true,
                },
            }),
        );

        const checkbox = wrapper.find('[data-comparison-filter]');
        const filterLabel = checkbox.element.closest('label');
        expect(filterLabel?.classList.contains('fb-touch-target')).toBe(true);
        expect(filterLabel?.classList.contains('focus-within:outline-2')).toBe(true);
        expect(filterLabel?.classList.contains('focus-within:outline-transparent')).toBe(true);

        expect(wrapper.find('tr[data-comparison-row="a"]').exists()).toBe(false);
        expect(wrapper.find('tr[data-comparison-row="b"]').exists()).toBe(true);
        expect(wrapper.find('[role="status"]').text()).toBe('Showing 1 change of 2 fields');

        await checkbox.setValue(false);
        expect(wrapper.find('tr[data-comparison-row="a"]').exists()).toBe(true);
        expect(wrapper.find('tr[data-comparison-row="b"]').exists()).toBe(true);
        expect(wrapper.find('[role="status"]').text()).toBe('1 change of 2 fields');

        await wrapper.setProps({
            originalValues: { a: 'same' },
            proposedValues: { a: 'same' },
        });
        expect(wrapper.find('[role="status"]').text()).toBe('No changes across 1 field');

        await checkbox.setValue(true);
        expect(wrapper.find('[data-comparison-empty="no-changes"]').text()).toContain(
            'No changes detected.',
        );
        expect(wrapper.find('[role="status"]').text()).toBe(
            'Showing 0 of 1 field (no changes)',
        );
    });

    it('supports fieldPaths ordering and nested dot-paths', () => {
        const wrapper = track(
            mount(FormComparisonView, {
                props: {
                    originalValues: { address: { city: 'Austin' }, zip: '78701', extra: 'ignore' },
                    proposedValues: { address: { city: 'Boston' }, zip: '02101', extra: 'changed' },
                    fieldPaths: ['zip', 'address.city', 'constructor.prototype', '__proto__'],
                    labels: { 'address.city': 'City', zip: 'Postal code' },
                },
            }),
        );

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

        const wrapper = track(
            mount(FormComparisonView, {
                props: {
                    originalValues: original,
                    proposedValues: proposed,
                },
            }),
        );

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
    });
});

describe('FieldReviewBadge', () => {
    it('hides when there are no comments, not locked, and canReview is false', () => {
        const wrapper = track(
            mount(FieldReviewBadge, {
                props: { fieldPath: 'email', comments: [], canReview: false, locked: false },
            }),
        );
        expect(wrapper.find('[data-slot="field-review-badge"]').exists()).toBe(false);
    });

    it('derives icon+text badge label and /80 non-text contrast border classes from comment history', () => {
        const cases: Array<{
            comments: ReviewCommentItem[];
            expectedLabel: string;
            state: string;
            expectedBorder?: string;
        }> = [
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
                expectedBorder: 'border-fb-warning/80',
            },
            {
                comments: [
                    makeComment({ id: 'c1', status: 'changes_requested', createdAt: '2026-12-20T10:00:00Z' }),
                    makeComment({ id: 'c2', status: 'resolved', createdAt: '2026-12-20T11:00:00Z' }),
                ],
                expectedLabel: 'Resolved',
                state: 'resolved',
                expectedBorder: 'border-fb-primary/80',
            },
            {
                comments: [
                    makeComment({ id: 'c1', status: 'changes_requested', createdAt: '2026-12-20T10:00:00Z' }),
                    makeComment({ id: 'c2', status: 'approved', createdAt: '2026-12-20T11:00:00Z' }),
                ],
                expectedLabel: 'Approved',
                state: 'approved',
                expectedBorder: 'border-fb-success/80',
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
            if (testCase.expectedBorder) {
                expect(trigger.classes()).toContain(testCase.expectedBorder);
            }
            expect(
                wrapper.find('[data-slot="field-review-badge"]').attributes('data-review-state'),
            ).toBe(testCase.state);

            wrapper.unmount();
        }
    });

    it('portals popover to body with modal-depth z-index, toggles aria-controls, propagates closed-state Escape, and returns focus on open Escape', async () => {
        const xss = '<img src=x onerror=alert(1)>';
        const ModalHost = defineComponent({
            setup() {
                return () =>
                    h(FieldReviewBadge, {
                        fieldPath: 'address.city',
                        fieldLabel: 'City',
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
                    });
            },
            provide: {
                [FORM_MODAL_DEPTH_KEY as symbol]: 2,
            },
        });

        const wrapper = track(
            mount(ModalHost, {
                attachTo: document.body,
            }),
        );

        const trigger = wrapper.find('[data-slot="field-review-trigger"]');
        expect(trigger.attributes('aria-label')).toContain('for City');
        expect(trigger.attributes('aria-expanded')).toBe('false');
        expect(trigger.attributes('aria-controls')).toBeUndefined();
        expect(getPopover()).toBeNull();

        // Persistent live region is mounted even when closed
        const liveRegion = wrapper.find('[role="status"][aria-live="polite"]');
        expect(liveRegion.exists()).toBe(true);
        expect(liveRegion.classes()).toContain('sr-only');

        // Closed-state Escape must NOT preventDefault or stopPropagation
        const closedEscape = new KeyboardEvent('keydown', {
            key: 'Escape',
            bubbles: true,
            cancelable: true,
        });
        let bubbledToBody = false;
        const onBodyEscape = (event: KeyboardEvent): void => {
            if (event === closedEscape) {
                bubbledToBody = true;
            }
        };
        document.body.addEventListener('keydown', onBodyEscape);
        try {
            trigger.element.dispatchEvent(closedEscape);
            expect(closedEscape.defaultPrevented).toBe(false);
            expect(bubbledToBody).toBe(true);
        } finally {
            document.body.removeEventListener('keydown', onBodyEscape);
        }

        // Open popover -> portaled into document.body with modal-depth z-index
        await trigger.trigger('click');
        await flushPromises();
        expect(trigger.attributes('aria-expanded')).toBe('true');

        const popover = getPopover();
        expect(popover).not.toBeNull();
        expect(wrapper.find('[data-slot="field-review-popover"]').exists()).toBe(false);
        expect(popover?.style.zIndex).toBe('58');
        expect(trigger.attributes('aria-controls')).toBe(popover?.getAttribute('id'));
        expect(popover?.textContent).toContain('Review: City');
        expect(popover?.querySelector('img')).toBeNull();
        expect(popover?.textContent).toContain('Reviewer');
        expect(popover?.textContent).toContain(`Fix city ${xss}`);
        expect(popover?.textContent).toContain('not-a-timestamp');
        expect(popover?.textContent).not.toContain('Invalid Date');

        // Escape inside open popover prevents default, stops propagation, closes popover, and restores focus to trigger
        let openEscapeBubbled = false;
        const onOpenBodyEscape = (): void => {
            openEscapeBubbled = true;
        };
        document.body.addEventListener('keydown', onOpenBodyEscape);
        try {
            const openEscape = new KeyboardEvent('keydown', {
                key: 'Escape',
                bubbles: true,
                cancelable: true,
            });
            popover?.dispatchEvent(openEscape);
            await flushPromises();
            expect(openEscape.defaultPrevented).toBe(true);
            expect(openEscapeBubbled).toBe(false);
        } finally {
            document.body.removeEventListener('keydown', onOpenBodyEscape);
        }

        expect(trigger.attributes('aria-expanded')).toBe('false');
        expect(trigger.attributes('aria-controls')).toBeUndefined();
        expect(getPopover()).toBeNull();
        expect(document.activeElement).toBe(trigger.element);
    });

    it('emits transitionable commentId or non-empty default body, uses no nested <form>, supports Mod+Enter, and announces status updates', async () => {
        const wrapper = track(
            mount(FieldReviewBadge, {
                attachTo: document.body,
                props: {
                    fieldPath: 'email',
                    comments: [makeComment({ id: 'c-req', status: 'changes_requested' })],
                    canReview: true,
                    locked: false,
                },
            }),
        );

        await wrapper.find('[data-slot="field-review-trigger"]').trigger('click');
        await flushPromises();

        const popover = getPopover()!;
        expect(popover.querySelector('form')).toBeNull();

        const approveBtn = popover.querySelector('[data-review-action="approve"]') as HTMLButtonElement;
        const requestChangesBtn = popover.querySelector('[data-review-action="request-changes"]') as HTMLButtonElement;
        const resolveBtn = popover.querySelector('[data-review-action="resolve"]') as HTMLButtonElement;
        expect(approveBtn.classList.contains('border-fb-success/80')).toBe(true);
        expect(requestChangesBtn.classList.contains('border-fb-warning/80')).toBe(true);
        expect(resolveBtn.classList.contains('border-fb-primary/80')).toBe(true);

        const liveRegion = wrapper.find('[role="status"][aria-live="polite"]');

        // Approve transitions existing changes_requested comment
        approveBtn.click();
        await flushPromises();
        expect(liveRegion.text()).toBe('Field approved');

        // Request changes on same changes_requested history cannot self-transition -> commentId: null with non-empty default body
        requestChangesBtn.click();
        await flushPromises();
        expect(liveRegion.text()).toBe('Changes requested');

        // Resolve targets unresolved changes_requested comment and moves focus to safe close button
        resolveBtn.click();
        await flushPromises();
        expect(liveRegion.text()).toBe('Review comment resolved');
        expect(document.activeElement).toBe(popover.querySelector('[data-review-close]'));

        expect(wrapper.emitted('update-status')).toEqual([
            [{ fieldPath: 'email', commentId: 'c-req', status: 'approved' }],
            [
                {
                    fieldPath: 'email',
                    commentId: null,
                    status: 'changes_requested',
                    body: 'Changes requested',
                },
            ],
            [{ fieldPath: 'email', commentId: 'c-req', status: 'resolved' }],
        ]);

        // Submit button is type="button", not type="submit"
        const submitBtn = popover.querySelector('[data-review-submit]') as HTMLButtonElement;
        expect(submitBtn.type).toBe('button');
        expect(submitBtn.disabled).toBe(true);

        // Ctrl+Enter submits comment and restores focus to composer
        const composer = popover.querySelector('[data-review-composer]') as HTMLTextAreaElement;
        composer.value = '  Updated format looks good  ';
        composer.dispatchEvent(new Event('input', { bubbles: true }));
        await nextTick();
        expect(submitBtn.disabled).toBe(false);

        const modEnter = new KeyboardEvent('keydown', {
            key: 'Enter',
            ctrlKey: true,
            bubbles: true,
            cancelable: true,
        });
        composer.dispatchEvent(modEnter);
        await flushPromises();

        expect(modEnter.defaultPrevented).toBe(true);
        expect(wrapper.emitted('add-comment')).toEqual([
            [{ fieldPath: 'email', body: 'Updated format looks good', status: 'comment' }],
        ]);
        expect(composer.value).toBe('');
        expect(liveRegion.text()).toBe('Comment posted');
        expect(document.activeElement).toBe(composer);

        // Meta+Enter also works
        composer.value = 'Second comment';
        composer.dispatchEvent(new Event('input', { bubbles: true }));
        await nextTick();
        composer.dispatchEvent(
            new KeyboardEvent('keydown', {
                key: 'Enter',
                metaKey: true,
                bubbles: true,
                cancelable: true,
            }),
        );
        await flushPromises();
        expect(wrapper.emitted('add-comment')?.[1]).toEqual([
            { fieldPath: 'email', body: 'Second comment', status: 'comment' },
        ]);
    });

    it('enforces unresolvedTargetComment ordering without reaching past approved or resolved decisions', async () => {
        // [changes_requested, plain comment] -> targets changes_requested
        const prioritizeDecision = mount(FieldReviewBadge, {
            attachTo: document.body,
            props: {
                fieldPath: 'email',
                canReview: true,
                comments: [
                    makeComment({ id: 'c1', status: 'changes_requested', createdAt: '2026-12-20T10:00:00Z' }),
                    makeComment({ id: 'c2', status: 'comment', createdAt: '2026-12-20T11:00:00Z' }),
                ],
            },
        });
        await prioritizeDecision.find('[data-slot="field-review-trigger"]').trigger('click');
        await flushPromises();
        (getPopover()?.querySelector('[data-review-action="resolve"]') as HTMLButtonElement).click();
        await flushPromises();
        expect(prioritizeDecision.emitted('update-status')?.[0]).toEqual([
            { fieldPath: 'email', commentId: 'c1', status: 'resolved' },
        ]);
        prioritizeDecision.unmount();

        // [changes_requested, approved] -> resolve disabled (must NOT reach backward past approved)
        const afterApproved = mount(FieldReviewBadge, {
            attachTo: document.body,
            props: {
                fieldPath: 'email',
                canReview: true,
                comments: [
                    makeComment({ id: 'c1', status: 'changes_requested', createdAt: '2026-12-20T10:00:00Z' }),
                    makeComment({ id: 'c2', status: 'approved', createdAt: '2026-12-20T11:00:00Z' }),
                ],
            },
        });
        await afterApproved.find('[data-slot="field-review-trigger"]').trigger('click');
        await flushPromises();
        expect(
            (getPopover()?.querySelector('[data-review-action="resolve"]') as HTMLButtonElement).disabled,
        ).toBe(true);
        // Approve when already approved emits commentId: null with non-empty default body
        (getPopover()?.querySelector('[data-review-action="approve"]') as HTMLButtonElement).click();
        await flushPromises();
        expect(afterApproved.emitted('update-status')?.[0]).toEqual([
            { fieldPath: 'email', commentId: null, status: 'approved', body: 'Approved' },
        ]);
        afterApproved.unmount();

        // [changes_requested, approved, comment] -> targets newer plain comment c3, never c1
        const commentAfterApproved = mount(FieldReviewBadge, {
            attachTo: document.body,
            props: {
                fieldPath: 'email',
                canReview: true,
                comments: [
                    makeComment({ id: 'c1', status: 'changes_requested', createdAt: '2026-12-20T10:00:00Z' }),
                    makeComment({ id: 'c2', status: 'approved', createdAt: '2026-12-20T11:00:00Z' }),
                    makeComment({ id: 'c3', status: 'comment', createdAt: '2026-12-20T12:00:00Z' }),
                ],
            },
        });
        await commentAfterApproved.find('[data-slot="field-review-trigger"]').trigger('click');
        await flushPromises();
        (getPopover()?.querySelector('[data-review-action="resolve"]') as HTMLButtonElement).click();
        await flushPromises();
        expect(commentAfterApproved.emitted('update-status')?.[0]).toEqual([
            { fieldPath: 'email', commentId: 'c3', status: 'resolved' },
        ]);
        commentAfterApproved.unmount();

        // [changes_requested, resolved] -> resolve disabled
        const afterResolved = mount(FieldReviewBadge, {
            attachTo: document.body,
            props: {
                fieldPath: 'email',
                canReview: true,
                comments: [
                    makeComment({ id: 'c1', status: 'changes_requested', createdAt: '2026-12-20T10:00:00Z' }),
                    makeComment({ id: 'c2', status: 'resolved', createdAt: '2026-12-20T11:00:00Z' }),
                ],
            },
        });
        await afterResolved.find('[data-slot="field-review-trigger"]').trigger('click');
        await flushPromises();
        expect(
            (getPopover()?.querySelector('[data-review-action="resolve"]') as HTMLButtonElement).disabled,
        ).toBe(true);
        afterResolved.unmount();
    });

    it('guards against double submits, preserves draftBody on failure, and displays inline role=alert error', async () => {
        let resolveRequest!: (value: boolean) => void;
        const submitComment = vi.fn<
            (payload: { fieldPath: string; body: string; status: 'comment' | 'changes_requested' | 'approved' | 'resolved' }) => Promise<boolean>
        >(
            () =>
                new Promise<boolean>((resolve) => {
                    resolveRequest = resolve;
                }),
        );

        const wrapper = track(
            mount(FieldReviewBadge, {
                attachTo: document.body,
                props: {
                    fieldPath: 'email',
                    comments: [],
                    canReview: true,
                    submitComment,
                },
            }),
        );

        await wrapper.find('[data-slot="field-review-trigger"]').trigger('click');
        await flushPromises();

        const popover = getPopover()!;
        const composer = popover.querySelector('[data-review-composer]') as HTMLTextAreaElement;
        const submitBtn = popover.querySelector('[data-review-submit]') as HTMLButtonElement;

        composer.value = 'Keep this draft';
        composer.dispatchEvent(new Event('input', { bubbles: true }));
        await nextTick();

        submitBtn.click();
        await nextTick();
        expect(submitComment).toHaveBeenCalledTimes(1);
        expect(submitBtn.disabled).toBe(true);

        // Second click while pending is ignored
        submitBtn.click();
        expect(submitComment).toHaveBeenCalledTimes(1);

        resolveRequest(false);
        await flushPromises();

        expect(composer.value).toBe('Keep this draft');
        expect(popover.querySelector('[data-review-error][role="alert"]')?.textContent).toContain(
            'Unable to post review comment',
        );
        expect(wrapper.find('[role="status"][aria-live="polite"]').text()).toBe('');
    });

    it('renders Approved — locked indicator and hides review controls when locked', async () => {
        const wrapper = track(
            mount(FieldReviewBadge, {
                attachTo: document.body,
                props: {
                    fieldPath: 'email',
                    comments: [makeComment({ id: 'c-1', status: 'approved' })],
                    canReview: true,
                    locked: true,
                },
            }),
        );

        const root = wrapper.find('[data-slot="field-review-badge"]');
        expect(root.attributes('data-review-state')).toBe('locked');
        expect(root.attributes('data-locked')).toBe('true');

        const trigger = wrapper.find('[data-slot="field-review-trigger"]');
        expect(trigger.find('svg[aria-hidden="true"]').exists()).toBe(true);
        expect(trigger.text()).toBe('Approved — locked');

        await trigger.trigger('click');
        await flushPromises();
        const popover = getPopover()!;
        expect(popover.querySelector('[data-review-locked-banner]')?.textContent).toBe(
            'Approved — locked',
        );
        expect(popover.querySelector('[data-review-action="approve"]')).toBeNull();
        expect(popover.querySelector('[data-review-action="request-changes"]')).toBeNull();
        expect(popover.querySelector('[data-review-action="resolve"]')).toBeNull();
        expect(popover.querySelector('[data-review-composer]')).toBeNull();
    });

    it('renders FieldReviewBadge outside <legend> in FieldWrapper useFieldset mode and forwards fieldLabel and non-empty default body', async () => {
        const submitReviewComment = vi.fn(async () => makeComment({ id: 'new-1', status: 'approved' }));
        const updateReviewStatus = vi.fn(async () => null);
        const field: FieldSchema = {
            nodeType: 'field',
            component: 'radio',
            name: 'choice',
            path: 'choice',
            label: 'Preferred option',
            placeholder: null,
            hint: null,
            tooltip: null,
            prefix: null,
            suffix: null,
            icon: null,
            copyable: false,
            columnSpan: { default: 12 },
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
            unmaskOnSubmit: true,
            deprecated: null,
            conditions: {
                visible: null,
                disabled: null,
                readonly: null,
                required: null,
                fetch: null,
            },
            overrides: [],
            props: {},
            options: [{ value: 'a', label: 'A' }],
            remote: null,
        };
        const schema: FormSchema = {
            id: 'fieldset-review',
            version: 1,
            contextToken: 'ctx-test',
            errorBag: 'fieldset-review',
            mode: 'single_page',
            endpoint: { url: '/forms/demo', method: 'POST' },
            ui: {
                theme: 'default',
                density: 'comfortable',
                columns: 12,
                gap: 4,
                labelPosition: 'top',
                showProgress: true,
                dirtyGuard: false,
                clearWhenHidden: 'on_submit',
                timezone: 'UTC',
                wizardNavigation: 'free',
                errorDisplay: { strategy: 'first', placement: 'inline' },
                modal: { size: 'lg', side: 'right', hideTitle: false },
            },
            validation: {
                mode: 'on_submit',
                usePrecognition: false,
                endpoint: '',
                debounceMs: 350,
            },
            autosave: {
                enabled: false,
                driver: 'null',
                debounceMs: 1500,
                endpoint: null,
                ttlHours: 72,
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
            schema: [field],
            actions: { position: 'footer', align: 'end', items: [] },
            reviews: {
                enabled: true,
                canReview: true,
                endpoint: '/_forms/reviews',
                lockApprovedOnChangesRequested: true,
                lockedFields: [],
                flaggedFields: [],
            },
        };
        const runtimeStub = {
            schema: computed(() => schema),
            interpolate: (text: string) => text,
            getValue: () => null,
            getWarnings: () => [],
            getPositiveFeedback: () => null,
            getInfoFeedback: () => null,
            getActionableErrors: () => [],
            isTouchedByUser: () => false,
            getFieldReviews: () => [],
            isFieldLocked: () => false,
            submitReviewComment,
            updateReviewStatus,
            emitEvent: vi.fn(),
            reviewComments: ref({}),
        } as unknown as FormBuilderRuntime;

        const Host = defineComponent({
            setup() {
                provideFormRuntime(runtimeStub);
                return () =>
                    h(FieldWrapper, {
                        field,
                        id: 'choice-id',
                        useFieldset: true,
                    });
            },
        });

        const wrapper = track(mount(Host, { attachTo: document.body }));
        expect(wrapper.find('legend [data-slot="field-review-badge"]').exists()).toBe(false);
        const badges = wrapper.findAll('[data-slot="field-review-badge"]');
        expect(badges).toHaveLength(1);
        expect(badges[0]?.find('[data-slot="field-review-trigger"]').attributes('aria-label')).toContain(
            'for Preferred option',
        );

        await badges[0]!.find('[data-slot="field-review-trigger"]').trigger('click');
        await flushPromises();
        (getPopover()?.querySelector('[data-review-action="approve"]') as HTMLButtonElement).click();
        await flushPromises();

        expect(submitReviewComment).toHaveBeenCalledWith('choice', 'Approved', 'approved');
    });

    it('keeps flex and gap-2 (not overridden by block) on top label headers in both div and fieldset modes', () => {
        const baseField: FieldSchema = {
            nodeType: 'field',
            component: 'text',
            name: 'full_name',
            path: 'full_name',
            label: 'Full name',
            placeholder: null,
            hint: null,
            tooltip: null,
            prefix: null,
            suffix: null,
            icon: null,
            copyable: false,
            columnSpan: { default: 12 },
            columnStart: null,
            labelPosition: 'top',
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
            unmaskOnSubmit: true,
            deprecated: null,
            conditions: {
                visible: null,
                disabled: null,
                readonly: null,
                required: null,
                fetch: null,
            },
            overrides: [],
            props: {},
            options: [],
            remote: null,
        };

        const divWrapper = track(
            mount(FieldWrapper, {
                props: { field: baseField, id: 'full-name-id' },
            }),
        );
        const headerDiv = divWrapper.element.firstElementChild;
        expect(headerDiv?.tagName).toBe('DIV');
        expect(headerDiv?.querySelector('[data-slot="field-label"]')).not.toBeNull();
        expect(headerDiv?.classList.contains('flex')).toBe(true);
        expect(headerDiv?.classList.contains('gap-2')).toBe(true);
        expect(headerDiv?.classList.contains('block')).toBe(false);

        const fieldsetWrapper = track(
            mount(FieldWrapper, {
                props: { field: baseField, id: 'full-name-fs-id', useFieldset: true },
            }),
        );
        const legend = fieldsetWrapper.get('legend[data-slot="field-label"]');
        expect(legend.classes()).toContain('flex');
        expect(legend.classes()).toContain('gap-2');
        expect(legend.classes()).not.toContain('block');
    });

    it('renders FieldReviewBadge beside the control row instead of detached above when inlineLabel is true', () => {
        const field: FieldSchema = {
            nodeType: 'field',
            component: 'checkbox',
            name: 'accept_terms',
            path: 'accept_terms',
            label: 'Accept terms',
            placeholder: null,
            hint: null,
            tooltip: null,
            prefix: null,
            suffix: null,
            icon: null,
            copyable: false,
            columnSpan: { default: 12 },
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
            unmaskOnSubmit: true,
            deprecated: null,
            conditions: {
                visible: null,
                disabled: null,
                readonly: null,
                required: null,
                fetch: null,
            },
            overrides: [],
            props: {},
            options: [],
            remote: null,
        };
        const schema: FormSchema = {
            id: 'inline-review',
            version: 1,
            contextToken: 'ctx-test',
            errorBag: 'inline-review',
            mode: 'single_page',
            endpoint: { url: '/forms/demo', method: 'POST' },
            ui: {
                theme: 'default',
                density: 'comfortable',
                columns: 12,
                gap: 4,
                labelPosition: 'top',
                showProgress: true,
                dirtyGuard: false,
                clearWhenHidden: 'on_submit',
                timezone: 'UTC',
                wizardNavigation: 'free',
                errorDisplay: { strategy: 'first', placement: 'inline' },
                modal: { size: 'lg', side: 'right', hideTitle: false },
            },
            validation: {
                mode: 'on_submit',
                usePrecognition: false,
                endpoint: '',
                debounceMs: 350,
            },
            autosave: {
                enabled: false,
                driver: 'null',
                debounceMs: 1500,
                endpoint: null,
                ttlHours: 72,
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
            schema: [field],
            actions: { position: 'footer', align: 'end', items: [] },
            reviews: {
                enabled: true,
                canReview: true,
                endpoint: '/_forms/reviews',
                lockApprovedOnChangesRequested: true,
                lockedFields: [],
                flaggedFields: [],
            },
        };
        const runtimeStub = {
            schema: computed(() => schema),
            interpolate: (text: string) => text,
            getValue: () => false,
            getWarnings: () => [],
            getPositiveFeedback: () => null,
            getInfoFeedback: () => null,
            getActionableErrors: () => [],
            isTouchedByUser: () => false,
            getFieldReviews: () => [],
            isFieldLocked: () => false,
            submitReviewComment: vi.fn(async () => null),
            updateReviewStatus: vi.fn(async () => null),
            emitEvent: vi.fn(),
            reviewComments: ref({}),
        } as unknown as FormBuilderRuntime;

        const Host = defineComponent({
            setup() {
                provideFormRuntime(runtimeStub);
                return () =>
                    h(
                        FieldWrapper,
                        { field, id: 'accept-terms-id', inlineLabel: true },
                        {
                            default: ({ id }: { id: string }) =>
                                h('input', {
                                    id,
                                    type: 'checkbox',
                                    'data-test': 'inline-control',
                                }),
                        },
                    );
            },
        });

        const wrapper = track(mount(Host));
        const badges = wrapper.findAll('[data-slot="field-review-badge"]');
        expect(badges).toHaveLength(1);

        const badge = badges[0]!;
        const controlSlotWrapper = wrapper.get('[data-test="inline-control"]').element.parentElement;
        const controlRow = controlSlotWrapper?.parentElement;
        expect(controlRow).not.toBeNull();
        expect(controlRow?.classList.contains('flex')).toBe(true);
        expect(controlRow?.classList.contains('flex-wrap')).toBe(true);
        expect(controlRow?.classList.contains('sm:flex-nowrap')).toBe(true);
        expect(controlRow?.classList.contains('gap-2')).toBe(true);
        expect(controlSlotWrapper?.classList.contains('flex-auto')).toBe(true);
        expect(controlSlotWrapper?.classList.contains('sm:flex-1')).toBe(true);
        expect(controlSlotWrapper?.nextElementSibling).toBe(badge.element);
        expect(badge.element.parentElement).toBe(controlRow);
        expect(badge.classes()).toContain('shrink-0');
    });
});

describe('FormPresenceBanner', () => {
    it('keeps persistent sr-only live region mounted when empty, avoids duplicate role=status, and maps fieldLabels safely', async () => {
        const wrapper = track(
            mount(FormPresenceBanner, {
                props: { peers: [] },
            }),
        );

        const liveRegions = wrapper.findAll('[role="status"]');
        expect(liveRegions).toHaveLength(1);
        expect(liveRegions[0]?.attributes('aria-live')).toBe('polite');
        expect(liveRegions[0]?.attributes('aria-atomic')).toBe('true');
        expect(liveRegions[0]?.classes()).toContain('sr-only');
        expect(liveRegions[0]?.text()).toBe('');
        expect(wrapper.find('[data-slot="presence-banner"]').exists()).toBe(false);

        await wrapper.setProps({
            peers: [{ id: 2, name: 'Maya' }],
            softLockedFields: ['address.city', 'constructor'],
            fieldLabels: { 'address.city': 'City' },
        });
        await nextTick();

        const visualBanner = wrapper.find('[data-slot="presence-banner"]');
        expect(visualBanner.exists()).toBe(true);
        expect(visualBanner.attributes('role')).toBeUndefined();
        expect(wrapper.findAll('[role="status"]')).toHaveLength(1);
        expect(visualBanner.text()).toContain('Maya is also viewing this form');
        expect(visualBanner.text()).toContain('Currently being edited: City, constructor');
        expect(liveRegions[0]?.text()).toBe(
            'Maya is also viewing this form. Currently being edited: City, constructor',
        );
    });
});

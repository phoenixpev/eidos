import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { nextTick } from 'vue';
import FormDownstreamClearDialog from '@/components/ux/FormDownstreamClearDialog.vue';
import type { DownstreamImpact, DownstreamImpactItem } from '@/types/ux';

function makeImpact(count: number, serverDependent = false): DownstreamImpact {
    const items: DownstreamImpactItem[] = Array.from({ length: count }, (_, idx) => ({
        path: `field_${idx + 1}`,
        label: `Question ${idx + 1}`,
        step: idx < 2 ? 'Step 2' : 'Step 3',
        reason: 'hidden_cleared',
    }));
    return { items, serverDependent };
}

describe('FormDownstreamClearDialog', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('opens as an AlertDialog with initial focus on "Keep my answer"', async () => {
        const triggerBtn = document.createElement('button');
        triggerBtn.textContent = 'Change selection';
        document.body.appendChild(triggerBtn);
        triggerBtn.focus();

        const wrapper = mount(FormDownstreamClearDialog, {
            attachTo: document.body,
            props: {
                open: false,
                impact: makeImpact(12, true),
                maxListed: 10,
                announcement: 'Changing this answer will clear 12 later answers.',
            },
        });

        await wrapper.setProps({ open: true });
        await flushPromises();
        await nextTick();

        const dialog = document.body.querySelector('[data-slot="downstream-dialog"]');
        expect(dialog).not.toBeNull();
        expect(dialog?.getAttribute('role')).toBe('alertdialog');
        expect(dialog?.textContent).toContain('Changing this will clear 12 answers in later steps.');
        expect(dialog?.textContent).toContain('Other answers may also be affected.');
        expect(dialog?.textContent).toContain('View affected questions (12)');
        expect(dialog?.textContent).toContain('and 2 more');

        const keepBtn = dialog?.querySelector('[data-downstream-action="keep"]');
        expect(keepBtn).not.toBeNull();
        expect(keepBtn?.textContent?.trim()).toBe('Keep my answer');
        expect(document.activeElement).toBe(keepBtn);

        const polite = wrapper.find('[role="status"][aria-live="polite"]');
        expect(polite.text()).toBe('Changing this answer will clear 12 later answers.');

        wrapper.unmount();
    });

    it('emits cancel on safe action or Escape, and confirm on destructive action', async () => {
        const wrapper = mount(FormDownstreamClearDialog, {
            attachTo: document.body,
            props: {
                open: true,
                impact: makeImpact(1),
            },
        });
        await flushPromises();
        await nextTick();

        const dialog = document.body.querySelector('[data-slot="downstream-dialog"]');
        expect(dialog?.textContent).toContain('Changing this will clear 1 answer in later steps.');

        const keepBtn = dialog?.querySelector(
            '[data-downstream-action="keep"]',
        ) as HTMLButtonElement;
        const confirmBtn = dialog?.querySelector(
            '[data-downstream-action="confirm"]',
        ) as HTMLButtonElement;

        keepBtn.click();
        await nextTick();
        expect(wrapper.emitted('cancel')).toHaveLength(1);

        dialog?.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        await nextTick();
        expect(wrapper.emitted('cancel')?.length).toBeGreaterThanOrEqual(2);

        confirmBtn.click();
        await nextTick();
        expect(wrapper.emitted('confirm')).toHaveLength(1);

        wrapper.unmount();
    });
});

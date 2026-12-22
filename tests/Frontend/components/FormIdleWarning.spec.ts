import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { nextTick } from 'vue';
import FormIdleWarning from '@/components/core/FormIdleWarning.vue';

function getDialogEl(): HTMLElement | null {
    return document.body.querySelector<HTMLElement>('[data-slot="idle-warning"]');
}

describe('FormIdleWarning', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('renders AlertDialog with focus on Stay signed in and aria-hidden visual countdown', async () => {
        const wrapper = mount(FormIdleWarning, {
            props: {
                open: true,
                secondsRemaining: 120,
                draftsEnabled: true,
            },
            attachTo: document.body,
        });
        await nextTick();
        await nextTick();

        const dialog = getDialogEl();
        expect(dialog).not.toBeNull();
        expect(dialog?.getAttribute('role')).toBe('alertdialog');

        const countdown = dialog?.querySelector<HTMLElement>('span[aria-hidden="true"]');
        expect(countdown?.textContent?.trim()).toBe('2:00');

        const buttons = Array.from(dialog?.querySelectorAll('button') ?? []);
        const stayButton = buttons.find((btn) => btn.textContent?.includes('Stay signed in'));
        const saveButton = buttons.find((btn) => btn.textContent?.includes('Save draft'));
        expect(stayButton).toBeDefined();
        expect(saveButton).toBeDefined();
        expect(document.activeElement).toBe(stayButton);

        stayButton?.click();
        expect(wrapper.emitted('stay')).toHaveLength(1);

        saveButton?.click();
        expect(wrapper.emitted('saveDraft')).toHaveLength(1);

        wrapper.unmount();
    });

    it('announces politely only at 120, 60, 30, and 10 second thresholds', async () => {
        const wrapper = mount(FormIdleWarning, {
            props: {
                open: true,
                secondsRemaining: 120,
            },
            attachTo: document.body,
        });
        await nextTick();

        const getAnnouncement = (): string =>
            getDialogEl()?.querySelector('[role="status"][aria-live="polite"]')?.textContent?.trim() ?? '';

        expect(getDialogEl()?.textContent).toContain('For your security, your session will end in 2 minutes.');
        expect(getAnnouncement()).toBe('');

        await wrapper.setProps({ secondsRemaining: 119 });
        expect(getAnnouncement()).toBe('');

        await wrapper.setProps({ secondsRemaining: 61 });
        expect(getAnnouncement()).toBe('');

        // Drift past 60s threshold (61 -> 59) still announces the 60-second threshold once.
        await wrapper.setProps({ secondsRemaining: 59 });
        expect(getAnnouncement()).toBe('Your session will end in 60 seconds.');

        await wrapper.setProps({ secondsRemaining: 45 });
        expect(getAnnouncement()).toBe('Your session will end in 60 seconds.');

        await wrapper.setProps({ secondsRemaining: 30 });
        expect(getAnnouncement()).toBe('Your session will end in 30 seconds.');

        await wrapper.setProps({ secondsRemaining: 15 });
        expect(getAnnouncement()).toBe('Your session will end in 30 seconds.');

        await wrapper.setProps({ secondsRemaining: 10 });
        expect(getAnnouncement()).toBe('Your session will end in 10 seconds.');

        await wrapper.setProps({ secondsRemaining: 5 });
        expect(getAnnouncement()).toBe('Your session will end in 10 seconds.');

        wrapper.unmount();
    });

    it('wires savingDraft busy state and shows Draft saved confirmation', async () => {
        const wrapper = mount(FormIdleWarning, {
            props: {
                open: true,
                secondsRemaining: 90,
                draftsEnabled: true,
                savingDraft: true,
            },
            attachTo: document.body,
        });
        await nextTick();
        await nextTick();

        const dialog = getDialogEl();
        const saveBtn = Array.from(dialog?.querySelectorAll('button') ?? []).find((btn) =>
            btn.textContent?.includes('Saving draft'),
        );
        expect(saveBtn?.getAttribute('aria-busy')).toBe('true');
        expect(saveBtn?.getAttribute('aria-disabled')).toBe('true');

        await wrapper.setProps({ savingDraft: false, draftSaved: true });
        await nextTick();
        expect(dialog?.querySelector('[data-slot="idle-draft-saved"]')?.textContent?.trim()).toBe(
            'Draft saved.',
        );

        wrapper.unmount();
    });

    it('treats Escape as Keep Signed In (emits stay) and uses Continue for guest forms', async () => {
        const wrapper = mount(FormIdleWarning, {
            props: {
                open: true,
                secondsRemaining: 90,
                guest: true,
                draftsEnabled: true,
            },
            attachTo: document.body,
        });
        await nextTick();
        await nextTick();

        const dialog = getDialogEl();
        expect(dialog).not.toBeNull();
        expect(dialog?.textContent).toContain('Continue');
        expect(dialog?.textContent).not.toContain('Save draft');

        dialog?.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
        );
        await nextTick();
        expect(wrapper.emitted('stay')).toHaveLength(1);

        wrapper.unmount();
    });
});

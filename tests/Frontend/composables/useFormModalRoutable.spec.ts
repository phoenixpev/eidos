import { mount, type VueWrapper } from '@vue/test-utils';
import { defineComponent, h, nextTick } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import FormModal from '@/components/core/FormModal.vue';
import {
    useFormModal,
    type UseFormModalOptions,
    type UseFormModalReturn,
} from '@/composables/useFormModal';
import type { FormSchema } from '@/types';

function makeSchema(): FormSchema {
    return {
        id: 'routable-modal-form',
        version: 1,
        contextToken: 'tok_rm',
        errorBag: 'routable-modal-form',
        mode: 'modal',
        endpoint: { url: '/users/42', method: 'PATCH' },
        ui: {
            theme: 'default',
            density: 'comfortable',
            columns: 12,
            gap: 4,
            labelPosition: 'top',
            showProgress: true,
            dirtyGuard: true,
            clearWhenHidden: 'on_submit',
            timezone: 'UTC',
            wizardNavigation: 'linear',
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
        schema: [],
        actions: { position: 'footer', align: 'end', items: [] },
    };
}

function mountModal(options: UseFormModalOptions): {
    modal: UseFormModalReturn;
    wrapper: VueWrapper;
} {
    let modal!: UseFormModalReturn;
    const Host = defineComponent({
        setup() {
            modal = useFormModal(options);
            return () => h('div');
        },
    });
    const wrapper = mount(Host);
    return { modal, wrapper };
}

describe('useFormModal routable URL sync', () => {
    const wrappers: VueWrapper[] = [];

    beforeEach(() => {
        window.history.replaceState({ inertiaScroll: 120, custom: 'keep-me' }, '', '/users');
    });

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        vi.restoreAllMocks();
        window.history.replaceState({}, '', '/');
    });

    it('pushes same-origin modal URL preserving existing history.state and calls history.back on close when pushed by self', async () => {
        const pushSpy = vi.spyOn(window.history, 'pushState');
        const backSpy = vi.spyOn(window.history, 'back').mockImplementation(() => {});

        const { modal, wrapper } = mountModal({
            schema: makeSchema(),
            routable: {
                url: '/users/42/edit',
                historyMode: 'push',
            },
        });
        wrappers.push(wrapper);

        await modal.open();
        expect(modal.isOpen.value).toBe(true);
        expect(window.location.pathname).toBe('/users/42/edit');
        expect(pushSpy).toHaveBeenCalledTimes(1);
        expect(window.history.state.inertiaScroll).toBe(120);
        expect(window.history.state.custom).toBe('keep-me');
        expect(window.history.state.__eidosModal.open).toBe(true);

        modal.forceClose();
        expect(modal.isOpen.value).toBe(false);
        expect(backSpy).toHaveBeenCalledTimes(1);
    });

    it('replaces history with safeBaseUrl on direct deep-link close and NEVER calls off-site history.back()', async () => {
        window.history.replaceState({ existing: true }, '', '/users/42/edit');
        const backSpy = vi.spyOn(window.history, 'back').mockImplementation(() => {});
        const replaceSpy = vi.spyOn(window.history, 'replaceState');

        const { modal, wrapper } = mountModal({
            schema: makeSchema(),
            routable: {
                url: '/users/42/edit',
                baseUrl: '/users',
                openOnMatch: true,
            },
        });
        wrappers.push(wrapper);
        await nextTick();

        expect(modal.isOpen.value).toBe(true);

        modal.forceClose();
        expect(modal.isOpen.value).toBe(false);
        expect(backSpy).not.toHaveBeenCalled();
        expect(replaceSpy).toHaveBeenCalled();
        expect(window.location.pathname).toBe('/users');
        expect(window.history.state.existing).toBe(true);
        expect(window.history.state.__eidosModal).toBeUndefined();
    });

    it('guards Browser Back with discard confirmation when dirty, closes cleanly when clean, and reopens on Forward', async () => {
        const { modal, wrapper } = mountModal({
            schema: makeSchema(),
            dirtyGuard: true,
            routable: {
                url: '/users/42/edit',
                baseUrl: '/users',
                historyMode: 'push',
            },
        });
        wrappers.push(wrapper);

        await modal.open();
        modal.setDirty(true);

        // Simulate Browser Back leaving /users/42/edit while dirty
        window.history.replaceState({ custom: 'back' }, '', '/users');
        window.dispatchEvent(new PopStateEvent('popstate'));
        await nextTick();

        expect(modal.isOpen.value).toBe(true);
        expect(modal.showDiscardConfirm.value).toBe(true);
        expect(window.location.pathname).toBe('/users/42/edit');

        // Clean back closes without extra history writes
        modal.cancelDiscardClose();
        modal.setDirty(false);
        const pushSpy = vi.spyOn(window.history, 'pushState');
        window.history.replaceState({ custom: 'back' }, '', '/users');
        window.dispatchEvent(new PopStateEvent('popstate'));
        await nextTick();

        expect(modal.isOpen.value).toBe(false);
        expect(pushSpy).not.toHaveBeenCalled();

        // Forward back to modal URL reopens without duplicate pushState
        window.history.replaceState({ custom: 'forward' }, '', '/users/42/edit');
        window.dispatchEvent(new PopStateEvent('popstate'));
        await nextTick();

        expect(modal.isOpen.value).toBe(true);
        expect(pushSpy).not.toHaveBeenCalled();
    });

    it('rejects cross-origin, protocol-relative, and javascript: routable URLs cleanly', async () => {
        const pushSpy = vi.spyOn(window.history, 'pushState');
        const replaceSpy = vi.spyOn(window.history, 'replaceState');

        for (const unsafeUrl of [
            'https://evil.example/phish',
            '//evil.example/phish',
            'javascript:alert(1)',
            '/\\evil.example',
        ]) {
            const { modal, wrapper } = mountModal({
                schema: makeSchema(),
                routable: {
                    url: unsafeUrl,
                    baseUrl: 'https://evil.example/home',
                },
            });
            wrappers.push(wrapper);

            await modal.open();
            expect(modal.isOpen.value).toBe(true);
            expect(pushSpy).not.toHaveBeenCalled();
            expect(replaceSpy).not.toHaveBeenCalled();
            modal.forceClose();
        }
    });

    it('supports queryParam mode and restores stripped URL on direct close', async () => {
        window.history.replaceState({ keep: 1 }, '', '/users?page=2&modal=edit-user');
        const backSpy = vi.spyOn(window.history, 'back').mockImplementation(() => {});

        const { modal, wrapper } = mountModal({
            schema: makeSchema(),
            routable: {
                queryParam: 'modal',
                queryValue: 'edit-user',
                openOnMatch: true,
            },
        });
        wrappers.push(wrapper);
        await nextTick();

        expect(modal.isOpen.value).toBe(true);

        modal.forceClose();
        expect(backSpy).not.toHaveBeenCalled();
        expect(`${window.location.pathname}${window.location.search}`).toBe('/users?page=2');
        expect(window.history.state.keep).toBe(1);
    });

    it('auto-opens controlled FormModal on direct deep-link mount via immediate watcher', async () => {
        window.history.replaceState({ deep: true }, '', '/users/42/edit');

        const wrapper = mount(FormModal, {
            props: {
                open: false,
                schema: makeSchema(),
                routable: {
                    url: '/users/42/edit',
                    baseUrl: '/users',
                    openOnMatch: true,
                },
            },
            attachTo: document.body,
        });
        wrappers.push(wrapper);
        await nextTick();

        expect(wrapper.emitted('update:open')?.[0]).toEqual([true]);
    });

    it('rejects cross-origin lazy schema URLs inside loadSchema without calling fetch', async () => {
        const fetchSpy = vi.fn<typeof fetch>();
        vi.stubGlobal('fetch', fetchSpy);

        const { modal, wrapper } = mountModal({
            lazy: {
                url: 'https://evil.example/schema.json',
                token: 'tok_lazy',
            },
        });
        wrappers.push(wrapper);

        await modal.open();
        expect(fetchSpy).not.toHaveBeenCalled();
        expect(modal.error.value).toBe('Unsafe form schema URL.');
        expect(modal.loading.value).toBe(false);
        expect(modal.schema.value).toBeNull();
        vi.unstubAllGlobals();
    });
});

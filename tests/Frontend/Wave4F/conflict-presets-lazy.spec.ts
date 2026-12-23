import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import FormConflictResolver from '@/components/ux/FormConflictResolver.vue';
import FormFilterPresets from '@/components/ux/FormFilterPresets.vue';
import FormLazyNode from '@/components/ux/FormLazyNode.vue';
import type {
    ConflictField,
    ConflictPayload,
    FilterPresetSummary,
    LazyNodeSchema,
} from '@/types/ux';

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue');
    return {
        WhenVisible: vue.defineComponent({
            name: 'WhenVisibleStub',
            setup(_props, { slots }) {
                return () => vue.h('div', { 'data-slot': 'when-visible-stub' }, slots.fallback?.());
            },
        }),
    };
});

function makeJsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'content-type': 'application/json' },
    });
}

describe('FormConflictResolver, FormFilterPresets, and FormLazyNode', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('renders base/yours/theirs columns and masks theirs as "Changed (hidden)" in FormConflictResolver', async () => {
        const titleField: ConflictField = {
            path: 'title',
            label: 'Title',
            status: 'conflict',
            base: 'Old Title',
            mine: 'My Title',
            theirs: 'Their Title',
            masked: false,
            editable: true,
            suggested: null,
        };
        const secretField: ConflictField = {
            path: 'ssn',
            label: 'Tax ID',
            status: 'conflict',
            base: 'base-secret',
            mine: 'my-secret',
            theirs: 'their-secret',
            masked: true,
            editable: false,
            suggested: null,
        };
        const autoField: ConflictField = {
            path: 'city',
            label: 'City',
            status: 'theirs_only',
            base: 'Paris',
            mine: 'Paris',
            theirs: 'Lyon',
            masked: false,
            editable: true,
            suggested: 'theirs',
        };
        const conflict: ConflictPayload = {
            theirs: {
                updatedAt: '2026-12-23T11:55:00.000Z',
                updatedBy: { id: 9, name: 'Linus' },
            },
            baseSource: 'revision',
            fields: [titleField, secretField, autoField],
            resolutionToken: 'res-tok',
        };

        const wrapper = mount(FormConflictResolver, {
            attachTo: document.body,
            props: {
                open: true,
                conflict,
                choices: { city: 'theirs' },
                editedValues: {},
                conflictFields: [titleField, secretField],
                autoMergedFields: [autoField],
                unresolved: [titleField, secretField],
                submitAttempted: true,
            },
        });
        await flushPromises();
        await nextTick();

        const dialog = document.body.querySelector('[data-slot="conflict-resolver"]');
        expect(dialog).not.toBeNull();
        expect(dialog?.textContent).toContain('Linus');

        const titleRow = dialog?.querySelector('[data-conflict-row="title"]');
        expect(titleRow?.textContent).toContain('Old Title');
        expect(titleRow?.textContent).toContain('My Title');
        expect(titleRow?.textContent).toContain('Their Title');

        const secretRow = dialog?.querySelector('[data-conflict-row="ssn"]');
        expect(secretRow?.textContent).toContain('••••');
        expect(secretRow?.textContent).toContain('Changed (hidden)');
        expect(secretRow?.textContent).not.toContain('their-secret');
        expect(secretRow?.textContent).not.toContain('Edit');

        expect(dialog?.textContent).toContain('Resolve all conflicts before resubmitting');

        const overrideBtn = Array.from(dialog?.querySelectorAll('button') ?? []).find(
            (btn) => btn.textContent?.trim() === 'Override',
        );
        overrideBtn?.click();
        await nextTick();
        expect(wrapper.emitted('choose')).toEqual([['city', 'mine']]);

        const applyBtn = Array.from(dialog?.querySelectorAll('button') ?? []).find(
            (btn) => btn.textContent?.trim() === 'Apply and resubmit',
        );
        applyBtn?.click();
        await nextTick();
        expect(wrapper.emitted('apply')).toHaveLength(1);

        wrapper.unmount();

        // Deleted record state exposes Discard and Save as new
        const deletedWrapper = mount(FormConflictResolver, {
            attachTo: document.body,
            props: {
                open: true,
                conflict: null,
                choices: {},
                editedValues: {},
                conflictFields: [],
                autoMergedFields: [],
                unresolved: [],
                subjectDeleted: true,
                canCreateNew: true,
            },
        });
        await nextTick();
        const deletedDialog = document.body.querySelector('[data-slot="conflict-resolver"]');
        expect(deletedDialog?.textContent).toContain('Record no longer exists');
        const buttons = Array.from(deletedDialog?.querySelectorAll('button') ?? []);
        buttons.find((btn) => btn.textContent?.trim() === 'Discard changes')?.click();
        buttons.find((btn) => btn.textContent?.trim() === 'Save as new')?.click();
        await nextTick();
        expect(deletedWrapper.emitted('discard')).toHaveLength(1);
        expect(deletedWrapper.emitted('create-new')).toHaveLength(1);
        deletedWrapper.unmount();
    });

    it('renders modified and stale badges and validates save dialog in FormFilterPresets', async () => {
        const ownPreset: FilterPresetSummary = {
            ref: 'preset-1',
            name: 'Urgent items',
            source: 'own',
            visibility: 'private',
            values: { status: 'open' },
            stale: true,
            editable: true,
        };

        const wrapper = mount(FormFilterPresets, {
            attachTo: document.body,
            props: {
                systemPresets: [],
                ownPresets: [ownPreset],
                sharedPresets: [],
                activeRef: 'preset-1',
                isModified: true,
                allowShared: true,
                staleWarning: 'Some fields in this preset no longer exist.',
            },
        });
        await nextTick();

        expect(wrapper.text()).toContain('Urgent items');
        expect(wrapper.text()).toContain('(modified)');
        expect(wrapper.text()).toContain('Stale');
        expect(wrapper.find('[role="status"]').text()).toContain(
            'Some fields in this preset no longer exist.',
        );

        const saveTrigger = wrapper
            .findAll('button')
            .find((btn) => btn.text().includes('Save current filters'));
        await saveTrigger?.trigger('click');
        await nextTick();

        const form = document.body.querySelector('[role="dialog"] form');
        expect(form).not.toBeNull();
        form?.dispatchEvent(new Event('submit', { cancelable: true }));
        await nextTick();
        expect(document.body.querySelector('[role="dialog"] [role="alert"]')?.textContent).toContain(
            'Enter a name for this filter preset.',
        );

        const input = form?.querySelector('input[type="text"]') as HTMLInputElement;
        input.value = 'My Open Queue';
        input.dispatchEvent(new Event('input'));
        await nextTick();
        form?.dispatchEvent(new Event('submit', { cancelable: true }));
        await nextTick();

        expect(wrapper.emitted('save')).toEqual([['My Open Queue', 'private']]);
        wrapper.unmount();
    });

    it('surfaces HTTP failure with Retry button and recovers cleanly in FormLazyNode', async () => {
        const fetchMock = vi
            .fn()
            .mockResolvedValueOnce(makeJsonResponse({ message: 'Backend timeout' }, 503))
            .mockResolvedValueOnce(
                makeJsonResponse({
                    node: {
                        nodeType: 'display',
                        component: 'paragraph',
                        name: 'loaded_note',
                        path: 'loaded_note',
                        conditions: { visible: null },
                        overrides: [],
                        props: { content: 'Loaded section body' },
                    },
                }),
            );
        vi.stubGlobal('fetch', fetchMock);

        const lazyNode: LazyNodeSchema = {
            nodeType: 'lazy',
            component: 'section',
            name: 'extra_details',
            label: 'Additional details',
            lazy: {
                prop: null,
                endpoint: '/_form-builder/demo/nodes/extra_details',
                trigger: 'expand',
                buffer: 200,
            },
            summary: {
                fieldPaths: ['notes'],
                requiredPaths: [],
                errorCountHint: 1,
            },
        };

        const wrapper = mount(FormLazyNode, {
            props: {
                node: lazyNode,
                contextToken: 'tok_lazy',
            },
            slots: {
                default: (slotProps: Record<string, unknown>) => {
                    const loaded = slotProps.node as { name: string } | undefined;
                    return `Resolved: ${loaded?.name ?? ''}`;
                },
            },
        });

        await wrapper.find('button').trigger('click');
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const alert = wrapper.find('[role="alert"]');
        expect(alert.exists()).toBe(true);
        expect(alert.text()).toContain('Backend timeout');
        expect(wrapper.emitted('error')).toEqual([['Backend timeout']]);

        const retryBtn = alert.find('button');
        expect(retryBtn.text()).toBe('Retry');
        await retryBtn.trigger('click');
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(wrapper.find('[role="alert"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Resolved: loaded_note');
        expect(wrapper.emitted('loaded')?.[0]?.[0]).toMatchObject({
            transport: 'http',
            node: { name: 'loaded_note' },
        });

        wrapper.unmount();

        // Invalid endpoint rejects cleanly without calling fetch
        const badWrapper = mount(FormLazyNode, {
            props: {
                node: {
                    ...lazyNode,
                    lazy: { ...lazyNode.lazy, endpoint: 'javascript:alert(1)' },
                },
                forceLoad: true,
            },
        });
        await flushPromises();
        expect(badWrapper.find('[role="alert"]').text()).toContain(
            'Invalid lazy section endpoint.',
        );
        expect(fetchMock).toHaveBeenCalledTimes(2);
        badWrapper.unmount();
    });
});

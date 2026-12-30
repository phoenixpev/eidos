import { router } from '@inertiajs/vue3';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { h, nextTick } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ActionButton from '@/components/actions/ActionButton.vue';
import FormFieldInline from '@/components/core/FormFieldInline.vue';
import FormOutlineSidebar from '@/components/core/FormOutlineSidebar.vue';
import FormProvider from '@/components/core/FormProvider.vue';
import FormRenderer from '@/components/core/FormRenderer.vue';
import FormWizard from '@/components/core/FormWizard.vue';
import SectionLayout from '@/components/layouts/SectionLayout.vue';
import ActiveFilterChips from '@/components/modes/ActiveFilterChips.vue';
import FormBulkEdit from '@/components/modes/FormBulkEdit.vue';
import FormConversational from '@/components/modes/FormConversational.vue';
import FormFilterBar from '@/components/modes/FormFilterBar.vue';
import FormSplitPreview from '@/components/modes/FormSplitPreview.vue';
import { DATA_SLOT } from '@/registry/constants';
import type {
    ActionSchema,
    ActiveFilterChip,
    BulkFieldMode,
    ContainerSchema,
    FieldSchema,
    FormMode,
    FormSchema,
    SchemaNode,
} from '@/types';

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    const name = overrides.name ?? 'title';
    return {
        nodeType: 'field',
        component: 'text',
        name,
        path: overrides.path ?? name,
        label: overrides.label ?? 'Title',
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
        ...overrides,
    };
}

function makeContainer(
    component: string,
    name: string,
    children: SchemaNode[],
    overrides: Partial<ContainerSchema> = {},
): ContainerSchema {
    return {
        nodeType: 'container',
        component,
        name,
        path: overrides.path ?? name,
        label: overrides.label ?? name,
        description: null,
        icon: null,
        columnSpan: { default: 12 },
        columnStart: null,
        disabled: false,
        readonly: false,
        conditions: { visible: null, disabled: null, readonly: null },
        props: {},
        children,
        ...overrides,
    };
}

function makeSubmitAction(label = 'Submit'): ActionSchema {
    return {
        type: 'submit',
        name: 'submit',
        label,
        loadingLabel: 'Saving...',
        variant: 'primary',
        icon: null,
        disabled: false,
        conditions: { visible: null, disabled: null },
        confirm: null,
        url: null,
        postSubmit: 'stay_and_rehydrate',
        preserveFields: [],
        reloadOnly: [],
    };
}

function makeSchema(
    mode: FormMode,
    nodes: SchemaNode[],
    overrides: Partial<FormSchema> = {},
): FormSchema {
    return {
        id: `test-${mode}`,
        version: 1,
        contextToken: 'tok_initial',
        errorBag: `test-${mode}`,
        mode,
        endpoint: { url: '/submit', method: 'POST' },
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
            ...overrides.ui,
        },
        validation: {
            mode: 'on_submit',
            usePrecognition: false,
            endpoint: '',
            debounceMs: 0,
            ...overrides.validation,
        },
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 1500,
            endpoint: null,
            ttlHours: 72,
            pendingRestore: null,
            ...overrides.autosave,
        },
        drafts: {
            enabled: false,
            activeDraftId: null,
            endpoint: null,
            availableDrafts: [],
            ...overrides.drafts,
        },
        initialValues: {},
        readOnlyValues: {},
        deprecatedFields: {},
        schema: nodes,
        actions: {
            position: 'footer',
            align: 'end',
            items: [makeSubmitAction()],
        },
        ...overrides,
    };
}

type InertiaPostOptions = NonNullable<Parameters<typeof router.post>[2]>;
type InertiaActiveVisit = Parameters<NonNullable<InertiaPostOptions['onFinish']>>[0];

function makeCompletedVisit(): InertiaActiveVisit {
    const noop = (): void => {};
    const visit: Partial<InertiaActiveVisit> = {
        method: 'post',
        data: {},
        replace: false,
        preserveScroll: true,
        preserveState: true,
        only: [],
        except: [],
        headers: {},
        errorBag: null,
        forceFormData: false,
        queryStringArrayFormat: 'brackets',
        async: false,
        showProgress: true,
        prefetch: false,
        fresh: false,
        reset: [],
        preserveUrl: false,
        invalidateCacheTags: [],
        viewTransition: false,
        url: new URL('http://localhost/submit'),
        completed: true,
        cancelled: false,
        interrupted: false,
        onCancelToken: noop,
        onBefore: noop,
        onBeforeUpdate: noop,
        onStart: noop,
        onProgress: noop,
        onFinish: noop,
        onCancel: noop,
        onSuccess: noop,
        onError: noop,
        onFlash: noop,
        onPrefetched: noop,
        onPrefetching: noop,
    };
    return visit as InertiaActiveVisit;
}

async function flush(): Promise<void> {
    await flushPromises();
    await nextTick();
    await Promise.resolve();
}

describe('Extended Modes & Core Components (2D.3)', () => {
    const wrappers: VueWrapper[] = [];

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/');
    });

    afterEach(() => {
        wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
        document.body.innerHTML = '';
        vi.useRealTimers();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
        window.history.replaceState(null, '', '/');
    });

    describe('FormRenderer dispatch', () => {
        it('dispatches filter, bulk_edit, conversational, split_preview, and outlineSidebar modes', async () => {
            const filterSchema = makeSchema('filter', [makeField({ name: 'status', label: 'Status' })], {
                endpoint: { url: '/users', method: 'GET' },
            });
            const filterWrapper = track(
                mount(FormRenderer, { props: { schema: filterSchema } }),
            );
            await flush();
            expect(filterWrapper.find(`[data-slot="${DATA_SLOT.filterBar}"]`).exists()).toBe(true);
            expect(filterWrapper.find('[data-mode="filter"]').attributes('role')).toBe('search');

            const bulkSchema = makeSchema('bulk_edit', [makeField({ name: 'role', label: 'Role' })]);
            const bulkWrapper = track(
                mount(FormRenderer, {
                    props: { schema: bulkSchema, recordIds: [10, 20] },
                }),
            );
            await flush();
            expect(bulkWrapper.find(`[data-slot="${DATA_SLOT.bulkEdit}"]`).exists()).toBe(true);
            expect(bulkWrapper.text()).toContain('Editing 2 records');

            const convSchema = makeSchema('conversational', [makeField({ name: 'name', label: 'Your name' })]);
            const convWrapper = track(
                mount(FormRenderer, { props: { schema: convSchema } }),
            );
            await flush();
            expect(convWrapper.find('[data-mode="conversational"]').exists()).toBe(true);
            expect(convWrapper.find(`[data-slot="${DATA_SLOT.conversationalCard}"]`).exists()).toBe(true);

            const splitSchema = makeSchema('single_page', [makeField({ name: 'headline', label: 'Headline' })], {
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
                    wizardNavigation: 'linear',
                    errorDisplay: { strategy: 'first', placement: 'inline' },
                    modal: { size: 'lg', side: 'right', hideTitle: false },
                    layout: 'split_preview',
                    splitPreview: { ratio: '60/40', previewPosition: 'right', sticky: true },
                },
            });
            const splitWrapper = track(
                mount(FormRenderer, {
                    props: { schema: splitSchema },
                    slots: {
                        preview: () => h('div', { class: 'custom-preview' }, 'Preview pane'),
                    },
                }),
            );
            await flush();
            const splitEl = splitWrapper.find(`[data-slot="${DATA_SLOT.splitPreview}"]`);
            expect(splitEl.exists()).toBe(true);
            expect(splitEl.attributes('data-ratio')).toBe('60/40');
            expect(splitWrapper.find('.custom-preview').text()).toBe('Preview pane');

            const outlineSchema = makeSchema(
                'single_page',
                [
                    makeContainer('section', 'profile', [makeField({ name: 'full_name', label: 'Full name' })], {
                        label: 'Profile',
                    }),
                ],
                {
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
                        wizardNavigation: 'linear',
                        errorDisplay: { strategy: 'first', placement: 'inline' },
                        modal: { size: 'lg', side: 'right', hideTitle: false },
                        outlineSidebar: { enabled: true, position: 'right' },
                    },
                },
            );
            const outlineWrapper = track(
                mount(FormRenderer, { props: { schema: outlineSchema } }),
            );
            await flush();
            expect(outlineWrapper.find(`[data-slot="${DATA_SLOT.outlineSidebar}"]`).exists()).toBe(true);
            const aside = outlineWrapper.get('aside');
            expect(aside.classes()).toContain('hidden');
            expect(aside.classes()).toContain('print:hidden');
            expect(aside.classes()).toContain('lg:block');
        });

        it('renders a single gated submit in bulk_edit mode and blocks Enter/Mod+Enter until recordIds and fields are active', async () => {
            const postSpy = vi.spyOn(router, 'post').mockImplementation((_url, _data, opts) => {
                opts?.onFinish?.(makeCompletedVisit());
            });
            const bulkSchema = makeSchema('bulk_edit', [
                makeField({ name: 'role', label: 'Role' }),
            ]);

            const emptyWrapper = track(
                mount(FormRenderer, {
                    attachTo: document.body,
                    props: { schema: bulkSchema, recordIds: [] },
                }),
            );
            await flush();

            // No duplicate ActionArea submit button — only FormBulkEdit's [data-bulk-submit]
            expect(emptyWrapper.find(`[data-slot="${DATA_SLOT.actionArea}"]`).exists()).toBe(false);
            expect(emptyWrapper.findAll('button[type="submit"]')).toHaveLength(1);
            expect(emptyWrapper.find('[data-bulk-submit]').exists()).toBe(true);

            // Submitting while recordIds is empty is blocked for form submit, Enter, and Mod+Enter
            await emptyWrapper.get('form').trigger('submit');
            await emptyWrapper.get('form').trigger('keydown', { key: 'Enter', ctrlKey: true });
            await emptyWrapper.vm.runtime.submit();
            await flush();
            expect(postSpy).not.toHaveBeenCalled();

            // With recordIds present but 0 active fields, submit remains blocked
            const wrapper = track(
                mount(FormRenderer, {
                    attachTo: document.body,
                    props: { schema: bulkSchema, recordIds: [1, 2] },
                }),
            );
            await flush();
            await wrapper.get('form').trigger('submit');
            await wrapper.get('form').trigger('keydown', { key: 'Enter', ctrlKey: true });
            await flush();
            expect(postSpy).not.toHaveBeenCalled();

            // Activating a field unlocks submit via Mod+Enter / form submit
            await wrapper.get('[data-bulk-field="role"] [data-bulk-mode="set"]').trigger('click');
            await flush();
            await wrapper.get('[data-bulk-field="role"] input').setValue('editor');
            await wrapper.get('form').trigger('submit');
            await flush();
            expect(postSpy).toHaveBeenCalledTimes(1);
        });
    });

    describe('FormFilterBar & ActiveFilterChips', () => {
        it('hydrates only schema-known visible fields, blocks prototype keys, debounces router.get, and omits contextToken', async () => {
            vi.useFakeTimers();
            const getSpy = vi.spyOn(router, 'get').mockImplementation(() => {});
            window.history.replaceState(
                null,
                '',
                '/users?status=active&__proto__[polluted]=1&unknown=xyz&contextToken=secret',
            );

            const schema = makeSchema(
                'filter',
                [
                    makeField({
                        name: 'status',
                        label: 'Status',
                        component: 'select',
                        options: [
                            { value: 'active', label: 'Active' },
                            { value: 'archived', label: 'Archived' },
                        ],
                    }),
                    makeField({
                        name: 'tags',
                        label: 'Tags',
                        component: 'multi-select',
                        options: [
                            { value: 'vip', label: 'VIP' },
                            { value: 'beta', label: 'Beta' },
                        ],
                    }),
                    makeField({
                        name: 'period',
                        label: 'Period',
                        component: 'date-range',
                    }),
                ],
                {
                    endpoint: { url: '/users', method: 'GET' },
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
                        filter: {
                            debounceMs: 250,
                            syncQuery: true,
                            only: ['users'],
                            preserveScroll: true,
                            autoSubmit: true,
                        },
                    },
                    initialValues: {
                        status: null,
                        tags: ['vip', 'beta'],
                        period: { start: '2026-01-01', end: '2026-01-31' },
                    },
                },
            );

            const wrapper = track(
                mount(FormFilterBar, {
                    props: { schema },
                }),
            );
            await flush();

            expect(Object.prototype).not.toHaveProperty('polluted');

            // Active chips resolve option labels, expand multi-value arrays, and format date ranges
            const chipsRegion = wrapper.get(`[data-slot="${DATA_SLOT.activeFilterChips}"]`);
            expect(chipsRegion.text()).toContain('Status:');
            expect(chipsRegion.text()).toContain('Active');
            expect(chipsRegion.text()).toContain('VIP');
            expect(chipsRegion.text()).toContain('Beta');
            expect(chipsRegion.text()).toContain('2026-01-01 – 2026-01-31');

            const removeButtons = chipsRegion.findAll('[data-filter-chip-remove]');
            expect(removeButtons.length).toBe(4);
            expect(removeButtons[0]?.classes()).toContain('fb-touch-target');
            expect(removeButtons[0]?.attributes('aria-label')).toBe('Remove filter Status: Active');

            await removeButtons[0]!.trigger('click');
            await flush();
            expect(wrapper.emitted('remove-chip')?.[0]).toEqual([{ path: 'status' }]);
            expect(getSpy).toHaveBeenCalledTimes(1);
            const firstCall = getSpy.mock.calls[0];
            expect(firstCall?.[0]).toBe('/users');
            expect(firstCall?.[1]).not.toHaveProperty('contextToken');
            expect(firstCall?.[1]).not.toHaveProperty('status');

            // Default FormFilterBar actions render Clear filters without duplicating ActiveFilterChips' clear-all button
            expect(wrapper.get('[role="search"]').attributes('aria-label')).toBe('Filter results');
            expect(wrapper.find('[data-filter-clear-all]').exists()).toBe(false);

            // Clear filters emits clear and sends empty query
            await wrapper.get('[data-filter-clear]').trigger('click');
            await flush();
            expect(wrapper.emitted('clear')).toHaveLength(1);
            expect(getSpy).toHaveBeenLastCalledWith('/users', {}, {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: ['users'],
            });

            // Debounced update on programmatic field change
            getSpy.mockClear();
            wrapper.vm.applyFilters(false);
            expect(getSpy).not.toHaveBeenCalled();
            const searchWrapper = track(
                mount(FormFilterBar, {
                    props: {
                        schema: makeSchema(
                            'filter',
                            [makeField({ name: 'q', label: 'Search' })],
                            {
                                endpoint: { url: '/items', method: 'GET' },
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
                                    filter: {
                                        debounceMs: 250,
                                        syncQuery: true,
                                        only: [],
                                        preserveScroll: true,
                                        autoSubmit: true,
                                    },
                                },
                                initialValues: { q: '' },
                            },
                        ),
                    },
                }),
            );
            await flush();
            getSpy.mockClear();
            await searchWrapper.get('input[name="q"]').setValue('widget');
            await flush();
            expect(getSpy).not.toHaveBeenCalled();
            vi.advanceTimersByTime(250);
            await flush();
            expect(getSpy).toHaveBeenCalledTimes(1);
            expect(getSpy).toHaveBeenCalledWith(
                '/items',
                { q: 'widget' },
                {
                    preserveState: true,
                    preserveScroll: true,
                    replace: true,
                },
            );
        });

        it('rejects cross-origin baseUrl without invoking router.get', async () => {
            const getSpy = vi.spyOn(router, 'get').mockImplementation(() => {});
            const schema = makeSchema('filter', [makeField({ name: 'q', label: 'Search' })], {
                initialValues: { q: 'hello' },
            });

            const wrapper = track(
                mount(FormFilterBar, {
                    props: {
                        schema,
                        baseUrl: 'https://evil.example/search',
                        autoSubmit: false,
                    },
                }),
            );
            await flush();

            await wrapper.get('[data-filter-apply]').trigger('click');
            await flush();
            expect(getSpy).not.toHaveBeenCalled();
            expect(wrapper.emitted('apply')?.[0]).toEqual([{ q: 'hello' }]);
        });

        it('auto-derives chips in standalone ActiveFilterChips and restores focus on remove', async () => {
            const schema = makeSchema(
                'filter',
                [
                    makeField({
                        name: 'role',
                        label: 'Role',
                        options: [{ value: 'admin', label: 'Administrator' }],
                    }),
                    makeField({ name: 'city', label: 'City' }),
                ],
                {
                    initialValues: { role: 'admin', city: 'Berlin' },
                },
            );

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema },
                    slots: {
                        default: () => h(ActiveFilterChips),
                    },
                }),
            );
            await flush();

            const buttons = wrapper.findAll('[data-filter-chip-remove]');
            expect(buttons).toHaveLength(2);
            expect(wrapper.text()).toContain('Administrator');
            expect(wrapper.text()).toContain('Berlin');

            await buttons[0]!.trigger('click');
            await flush();

            const remaining = wrapper.findAll('[data-filter-chip-remove]');
            expect(remaining).toHaveLength(1);
            expect(document.activeElement).toBe(remaining[0]?.element);
        });

        it('emits remove and clear-all cleanly when ActiveFilterChips is controlled', async () => {
            const chips: ActiveFilterChip[] = [
                { id: 'c1', path: 'status', label: 'Status', displayValue: 'Open' },
            ];
            const wrapper = track(
                mount(ActiveFilterChips, {
                    props: { chips },
                }),
            );
            await wrapper.get('[data-filter-chip-remove]').trigger('click');
            expect(wrapper.emitted('remove')?.[0]).toEqual([chips[0]]);

            await wrapper.get('[data-filter-clear-all]').trigger('click');
            expect(wrapper.emitted('clear-all')).toHaveLength(1);
        });

        it('restores focus to first enabled filter input and announces on last-chip removal', async () => {
            vi.spyOn(router, 'get').mockImplementation(() => {});
            const schema = makeSchema(
                'filter',
                [makeField({ name: 'query', label: 'Query' })],
                {
                    endpoint: { url: '/items', method: 'GET' },
                    initialValues: { query: 'laptop' },
                },
            );

            const wrapper = track(
                mount(FormFilterBar, {
                    attachTo: document.body,
                    props: { schema, ariaLabel: 'Filter items' },
                }),
            );
            await flush();

            const search = wrapper.get('[role="search"]');
            expect(search.attributes('aria-label')).toBe('Filter items');
            expect(wrapper.find('[data-filter-clear-all]').exists()).toBe(false);

            await wrapper.get('[data-filter-chip-remove]').trigger('click');
            await flush();

            const input = wrapper.get<HTMLInputElement>('input[name="query"]');
            expect(document.activeElement).toBe(input.element);
            expect(wrapper.get('[role="status"][aria-live="polite"]').text()).toBe(
                'All filters cleared.',
            );
        });

        it('falls back to focusing role="search" on clearAll when no enabled filter inputs exist', async () => {
            vi.spyOn(router, 'get').mockImplementation(() => {});
            const schema = makeSchema(
                'filter',
                [makeField({ name: 'status', label: 'Status', disabled: true })],
                {
                    endpoint: { url: '/items', method: 'GET' },
                    initialValues: { status: 'open' },
                },
            );

            const wrapper = track(
                mount(FormFilterBar, {
                    attachTo: document.body,
                    props: { schema },
                }),
            );
            await flush();

            await wrapper.get('[data-filter-clear]').trigger('click');
            await flush();

            expect(document.activeElement).toBe(wrapper.get('[role="search"]').element);
        });
    });

    describe('FormBulkEdit', () => {
        it('supports unchanged/set/clear modes, disables clear on required fields, transforms payload, and cleans up on unmount', async () => {
            const postSpy = vi.spyOn(router, 'post').mockImplementation((_url, _data, opts) => {
                opts?.onFinish?.(makeCompletedVisit());
            });
            const schema = makeSchema(
                'bulk_edit',
                [
                    makeField({ name: 'status', label: 'Status', required: true }),
                    makeField({ name: 'notes', label: 'Notes', required: false }),
                    makeField({ name: 'untouched', label: 'Untouched', required: false }),
                ],
                {
                    initialValues: {
                        status: 'active',
                        notes: 'Keep me',
                        untouched: 'Should be stripped',
                    },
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
                        wizardNavigation: 'linear',
                        errorDisplay: { strategy: 'first', placement: 'inline' },
                        modal: { size: 'lg', side: 'right', hideTitle: false },
                        bulkEdit: { recordIdsKey: '_record_ids', modesKey: '_bulk_modes' },
                    },
                },
            );

            const onModeChange = vi.fn();
            const onUpdateModes = vi.fn();
            const wrapper = track(
                mount(FormProvider, {
                    props: { schema },
                    slots: {
                        default: () =>
                            h(FormBulkEdit, {
                                recordIds: [101, 202],
                                recordLabel: 'accounts',
                                'onMode-change': onModeChange,
                                'onUpdate:modes': onUpdateModes,
                            }),
                    },
                }),
            );
            await flush();

            const submitBtn = wrapper.get('[data-bulk-submit]');
            expect(submitBtn.attributes('disabled')).toBeDefined();

            const statusFieldset = wrapper.get('[data-bulk-field="status"]');
            expect(statusFieldset.element.firstElementChild?.tagName).toBe('LEGEND');
            const statusClearBtn = statusFieldset.get('[data-bulk-mode="clear"]');
            expect(statusClearBtn.attributes('disabled')).toBeDefined();

            // Initially no field input is mounted
            expect(statusFieldset.find('input').exists()).toBe(false);

            // Set status and clear notes; leave untouched unchanged
            await statusFieldset.get('[data-bulk-mode="set"]').trigger('click');
            await flush();
            await statusFieldset.get('input').setValue('suspended');

            const notesFieldset = wrapper.get('[data-bulk-field="notes"]');
            await notesFieldset.get('[data-bulk-mode="clear"]').trigger('click');
            await flush();

            expect(submitBtn.attributes('disabled')).toBeUndefined();
            expect(onModeChange).toHaveBeenCalledWith({ path: 'status', mode: 'set' });
            expect(onModeChange).toHaveBeenCalledWith({ path: 'notes', mode: 'clear' });
            expect(onUpdateModes).toHaveBeenLastCalledWith({
                status: 'set',
                notes: 'clear',
                untouched: 'unchanged',
            });

            const providerRuntime = wrapper.vm.runtime;
            await providerRuntime.submit();
            await flush();

            expect(postSpy).toHaveBeenCalledTimes(1);
            const sentPayload = postSpy.mock.calls[0]?.[1];
            expect(sentPayload).toEqual({
                contextToken: 'tok_initial',
                status: 'suspended',
                notes: null,
                _record_ids: [101, 202],
                _bulk_modes: {
                    status: 'set',
                    notes: 'clear',
                },
            });
            expect(sentPayload).not.toHaveProperty('untouched');

            // Unmounting clears payload transform cleanly
            const setTransformSpy = vi.spyOn(providerRuntime, 'setPayloadTransform');
            wrapper.unmount();
            expect(setTransformSpy).toHaveBeenCalledWith(null);
            wrappers.pop();
        });

        it('disables submit when recordIds is empty even if fields are active', async () => {
            const defaultModes: Record<string, BulkFieldMode> = { notes: 'clear' };
            const schema = makeSchema('bulk_edit', [makeField({ name: 'notes', label: 'Notes' })]);

            const wrapper = track(
                mount(FormBulkEdit, {
                    props: {
                        schema,
                        recordIds: [],
                        defaultModes,
                    },
                }),
            );
            await flush();
            expect(wrapper.get('[data-bulk-submit]').attributes('disabled')).toBeDefined();
            expect(wrapper.text()).toContain('Select at least one record');
        });
    });

    describe('FormConversational', () => {
        it('paginates flat schemas one field per card, validates required fields, and respects Enter ignore rules', async () => {
            const schema = makeSchema(
                'conversational',
                [
                    makeField({ name: 'first_name', label: 'First name', required: true }),
                    makeField({ name: 'bio', label: 'Bio', component: 'textarea', required: false }),
                    makeField({ name: 'company', label: 'Company', required: false }),
                ],
                {
                    initialValues: { first_name: '', bio: '', company: '' },
                },
            );

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema },
                    slots: {
                        default: () => h(FormConversational),
                    },
                }),
            );
            await flush();

            const liveRegion = wrapper.get('[role="status"][aria-live="polite"]');
            expect(liveRegion.text()).toContain('Question 1 of 3: First name');

            // Required validation blocks advance
            await wrapper.get('[data-conversational-next]').trigger('click');
            await flush();
            expect(wrapper.find('[name="first_name"]').exists()).toBe(true);
            expect(wrapper.text()).toContain('First name is required.');

            // Enter during IME composition is ignored
            const input = wrapper.get('input[name="first_name"]');
            await input.setValue('Ada');
            await input.trigger('keydown', { key: 'Enter', isComposing: true });
            await flush();
            expect(wrapper.find('[name="first_name"]').exists()).toBe(true);

            // Regular Enter advances to textarea card
            await input.trigger('keydown', { key: 'Enter' });
            await flush();
            expect(wrapper.find('textarea[name="bio"]').exists()).toBe(true);
            expect(liveRegion.text()).toContain('Question 2 of 3: Bio');

            // Enter inside textarea does NOT advance
            const textarea = wrapper.get('textarea[name="bio"]');
            await textarea.trigger('keydown', { key: 'Enter' });
            await flush();
            expect(wrapper.find('textarea[name="bio"]').exists()).toBe(true);

            // Enter inside button, listbox, expanded combobox, and contenteditable does NOT advance
            const nextBtn = wrapper.get('[data-conversational-next]');
            await nextBtn.trigger('keydown', { key: 'Enter' });
            await flush();
            expect(wrapper.find('textarea[name="bio"]').exists()).toBe(true);

            const listboxHost = document.createElement('div');
            listboxHost.setAttribute('role', 'listbox');
            const expandedCombobox = document.createElement('input');
            expandedCombobox.setAttribute('role', 'combobox');
            expandedCombobox.setAttribute('aria-expanded', 'true');
            const editableDiv = document.createElement('div');
            editableDiv.setAttribute('contenteditable', 'true');
            const cardRoot = wrapper.get(`[data-slot="${DATA_SLOT.conversationalCard}"]`).element;
            cardRoot.append(listboxHost, expandedCombobox, editableDiv);
            listboxHost.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
            expandedCombobox.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
            editableDiv.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
            await flush();
            expect(wrapper.find('textarea[name="bio"]').exists()).toBe(true);
            listboxHost.remove();
            expandedCombobox.remove();
            editableDiv.remove();

            // Continue advances to final card with Submit button
            await nextBtn.trigger('click');
            await flush();
            expect(wrapper.find('input[name="company"]').exists()).toBe(true);
            expect(wrapper.find('[data-conversational-submit]').exists()).toBe(true);
        });

        it('reuses step branching and early-end state for step-based schemas', async () => {
            const schema = makeSchema(
                'conversational',
                [
                    makeContainer(
                        'step',
                        'qualify',
                        [makeField({ name: 'seats', label: 'Seats', component: 'number' })],
                        {
                            label: 'Qualify',
                            props: {
                                jumpRules: [
                                    {
                                        type: 'end_early',
                                        outcome: 'small_team',
                                        message: 'Thanks! Self-serve is best for small teams.',
                                        submitAction: null,
                                        when: { op: 'lt', field: 'seats', value: 5 },
                                    },
                                ],
                            },
                        },
                    ),
                    makeContainer(
                        'step',
                        'enterprise',
                        [makeField({ name: 'domain', label: 'Company domain' })],
                        { label: 'Enterprise' },
                    ),
                ],
                { initialValues: { seats: 2, domain: '' } },
            );

            const wrapper = track(
                mount(FormProvider, {
                    props: { schema },
                    slots: {
                        default: () => h(FormConversational),
                    },
                }),
            );
            await flush();

            await wrapper.get('[data-conversational-next]').trigger('click');
            await flush();

            const card = wrapper.get(`[data-slot="${DATA_SLOT.conversationalCard}"]`);
            expect(card.attributes('data-state')).toBe('early-end');
            expect(card.attributes('data-early-end-outcome')).toBe('small_team');
            expect(card.text()).toContain('Self-serve is best for small teams.');

            // Back clears earlyEnd and returns to triggering step
            await wrapper.get('[data-conversational-back]').trigger('click');
            await flush();
            expect(wrapper.get(`[data-slot="${DATA_SLOT.conversationalCard}"]`).attributes('data-state')).toBe('active');
            expect(wrapper.find('input[name="seats"]').exists()).toBe(true);
        });
    });

    describe('FormWizard earlyEnd & parity', () => {
        it('focuses early-end panel, uses persistent live region, keeps Next on last step with end_early rule, and hides step ActionButtons', async () => {
            const nextAction: ActionSchema = {
                type: 'next_step',
                name: 'next',
                label: 'Next step',
                loadingLabel: 'Validating...',
                variant: 'primary',
                icon: null,
                disabled: false,
                conditions: { visible: null, disabled: null },
                confirm: null,
                url: null,
                postSubmit: 'stay_and_rehydrate',
                preserveFields: [],
                reloadOnly: [],
            };
            const prevAction: ActionSchema = {
                type: 'previous_step',
                name: 'prev',
                label: 'Previous step',
                loadingLabel: 'Going back...',
                variant: 'outline',
                icon: null,
                disabled: false,
                conditions: { visible: null, disabled: null },
                confirm: null,
                url: null,
                postSubmit: 'stay_and_rehydrate',
                preserveFields: [],
                reloadOnly: [],
            };

            // Single (last declared) step with an end_early rule should still show Next
            const schema = makeSchema(
                'multi_step',
                [
                    makeContainer(
                        'step',
                        'only_step',
                        [makeField({ name: 'score', label: 'Score', component: 'number' })],
                        {
                            label: 'Qualify',
                            props: {
                                jumpRules: [
                                    {
                                        type: 'end_early',
                                        outcome: 'done',
                                        message: 'Completed early.',
                                        submitAction: null,
                                        when: { op: 'lt', field: 'score', value: 10 },
                                    },
                                ],
                            },
                        },
                    ),
                ],
                {
                    initialValues: { score: 3 },
                    actions: { position: 'footer', align: 'end', items: [] },
                },
            );

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema },
                    slots: {
                        default: () => [
                            h(FormWizard),
                            h(ActionButton, { action: prevAction }),
                            h(ActionButton, { action: nextAction }),
                        ],
                    },
                }),
            );
            await flush();

            const liveRegion = wrapper.get('[role="status"][aria-live="polite"]');
            expect(liveRegion.text()).toContain('Step 1 of 1: Qualify');
            expect(wrapper.find('[data-form-action="next_step"]').exists()).toBe(true);

            await wrapper.get('[data-form-action="next_step"]').trigger('click');
            await flush();

            const earlyEndPanel = wrapper.get('[data-state="early-end"]');
            expect(earlyEndPanel.attributes('role')).toBe('region');
            expect(document.activeElement).toBe(earlyEndPanel.element);
            expect(liveRegion.text()).toContain('Form ended early: Completed early.');
            expect(wrapper.find('[data-form-action="next"]').exists()).toBe(false);
            expect(wrapper.find('[data-form-action="prev"]').exists()).toBe(false);
        });
    });

    describe('FormSplitPreview', () => {
        it('applies static ratio classes, left/right ordering, sticky option, and falls back to FormView', async () => {
            const schema = makeSchema('single_page', [makeField({ name: 'title', label: 'Title' })], {
                initialValues: { title: 'Draft announcement' },
            });

            const fallbackWrapper = track(
                mount(FormProvider, {
                    props: { schema },
                    slots: {
                        default: () =>
                            h(
                                FormSplitPreview,
                                { ratio: '40/60', previewPosition: 'left', sticky: false },
                                {
                                    default: () => h('div', { class: 'editor-pane' }, 'Editor'),
                                },
                            ),
                    },
                }),
            );
            await flush();

            const root = fallbackWrapper.get(`[data-slot="${DATA_SLOT.splitPreview}"]`);
            expect(root.attributes('data-ratio')).toBe('40/60');
            expect(root.attributes('data-preview-position')).toBe('left');
            expect(root.find('aside').classes()).toContain('lg:order-1');
            expect(root.find('aside').classes()).not.toContain('lg:sticky');
            expect(root.find('[data-mode="view"]').exists()).toBe(true);

            const customWrapper = track(
                mount(FormProvider, {
                    props: { schema },
                    slots: {
                        default: () =>
                            h(
                                FormSplitPreview,
                                { ratio: '65/35', previewPosition: 'right', sticky: true },
                                {
                                    default: () => h('div', 'Form'),
                                    preview: ({ values }: { values: Record<string, unknown> }) =>
                                        h('div', { class: 'live-out' }, String(values.title ?? '')),
                                },
                            ),
                    },
                }),
            );
            await flush();
            expect(customWrapper.get('aside').classes()).toContain('lg:sticky');
            expect(customWrapper.get('.live-out').text()).toBe('Draft announcement');
        });
    });

    describe('FormFieldInline', () => {
        it('renders nothing for absent fields and static text without trigger for readonly/disabled/view mode', async () => {
            const schema = makeSchema(
                'single_page',
                [
                    makeField({ name: 'secret', label: 'Secret', readonly: true }),
                    makeField({ name: 'locked', label: 'Locked', disabled: true }),
                ],
                { initialValues: { secret: 'Readonly val', locked: 'Locked val' } },
            );

            const absentWrapper = track(
                mount(FormFieldInline, {
                    props: { schema, field: 'missing_field' },
                }),
            );
            expect(absentWrapper.find(`[data-slot="${DATA_SLOT.fieldInline}"]`).exists()).toBe(false);
            expect(absentWrapper.text().trim()).toBe('');

            const readonlyWrapper = track(
                mount(FormFieldInline, {
                    props: { schema, field: 'secret' },
                }),
            );
            expect(readonlyWrapper.find('[data-inline-trigger]').exists()).toBe(false);
            expect(readonlyWrapper.text()).toContain('Readonly val');

            const viewSchema = makeSchema('view', [makeField({ name: 'name', label: 'Name' })], {
                initialValues: { name: 'Static' },
            });
            const viewWrapper = track(
                mount(FormFieldInline, {
                    props: { schema: viewSchema, field: 'name' },
                }),
            );
            expect(viewWrapper.find('[data-inline-trigger]').exists()).toBe(false);
            expect(viewWrapper.text()).toContain('Static');
        });

        it('sends X-Form-Inline-Field + rotated token on save, announces Saved, handles 422/409 inline errors, and reverts on Escape', async () => {
            const fetchSpy = vi.fn<typeof fetch>();
            vi.stubGlobal('fetch', fetchSpy);

            const schema = makeSchema(
                'single_page',
                [
                    makeField({
                        name: 'title',
                        path: 'profile.title',
                        label: 'Job title',
                        required: true,
                    }),
                ],
                {
                    endpoint: { url: '/profile/inline', method: 'PATCH' },
                    initialValues: { profile: { title: 'Engineer' } },
                },
            );

            const wrapper = track(
                mount(FormFieldInline, {
                    attachTo: document.body,
                    props: { schema, field: 'profile.title' },
                }),
            );
            await flush();

            const trigger = wrapper.get('[data-inline-trigger]');
            await trigger.trigger('click');
            await flush();

            const popover = document.body.querySelector<HTMLElement>('[data-inline-popover]');
            expect(popover).not.toBeNull();
            const input = popover!.querySelector<HTMLInputElement>('input');
            expect(input?.value).toBe('Engineer');

            // Escape reverts without sending request
            input!.value = 'Temp value';
            input!.dispatchEvent(new Event('input', { bubbles: true }));
            await flush();
            input!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
            await flush();
            expect(document.body.querySelector('[data-inline-popover]')).toBeNull();
            expect(fetchSpy).not.toHaveBeenCalled();
            expect(wrapper.emitted('cancel')).toHaveLength(1);

            // Re-open and test 422 keeping popover open
            await trigger.trigger('click');
            await flush();
            const input2 = document.body.querySelector<HTMLInputElement>('[data-inline-popover] input');
            input2!.value = 'X';
            input2!.dispatchEvent(new Event('input', { bubbles: true }));
            await flush();

            fetchSpy.mockResolvedValueOnce(
                new Response(
                    JSON.stringify({
                        message: 'Validation failed.',
                        errors: { 'profile.title': ['Must be at least 3 characters.'] },
                    }),
                    { status: 422, headers: { 'Content-Type': 'application/json' } },
                ),
            );

            document.body.querySelector<HTMLButtonElement>('[data-inline-save]')?.click();
            await flush();
            expect(document.body.querySelector('[data-inline-popover]')).not.toBeNull();
            expect(document.body.querySelector('[data-inline-popover] [role="alert"]')?.textContent).toContain(
                'Must be at least 3 characters.',
            );
            expect(wrapper.emitted('error')?.[0]).toEqual([
                {
                    field: 'profile.title',
                    errors: ['Must be at least 3 characters.'],
                    status: 422,
                },
            ]);

            // 409 conflict also keeps popover open with inline error
            fetchSpy.mockResolvedValueOnce(
                new Response(
                    JSON.stringify({
                        error: 'conflict',
                        message: 'This record was modified elsewhere.',
                    }),
                    { status: 409, headers: { 'Content-Type': 'application/json' } },
                ),
            );
            document.body.querySelector<HTMLButtonElement>('[data-inline-save]')?.click();
            await flush();
            expect(document.body.querySelector('[data-inline-popover]')).not.toBeNull();
            expect(document.body.querySelector('[data-inline-popover] [role="alert"]')?.textContent).toContain(
                'This record was modified elsewhere.',
            );
            expect(wrapper.emitted('error')?.[1]).toEqual([
                {
                    field: 'profile.title',
                    errors: ['This record was modified elsewhere.'],
                    status: 409,
                },
            ]);

            // Successful save rotates contextToken and announces "Saved"
            input2?.setAttribute('value', 'Staff Engineer');
            if (input2) {
                input2.value = 'Staff Engineer';
                input2.dispatchEvent(new Event('input', { bubbles: true }));
            }
            await flush();

            fetchSpy.mockResolvedValueOnce(
                new Response(
                    JSON.stringify({ ok: true, contextToken: 'tok_rotated_2' }),
                    { status: 200, headers: { 'Content-Type': 'application/json' } },
                ),
            );

            document.body.querySelector<HTMLButtonElement>('[data-inline-save]')?.click();
            await flush();

            const lastCall = fetchSpy.mock.calls[2];
            const headers = new Headers(lastCall?.[1]?.headers);
            expect(headers.get('X-Form-Inline-Field')).toBe('profile.title');
            expect(headers.get('X-Form-Context-Token')).toBe('tok_initial');
            expect(JSON.parse(String(lastCall?.[1]?.body))).toEqual({
                contextToken: 'tok_initial',
                profile: { title: 'Staff Engineer' },
            });
            expect(wrapper.vm.contextToken).toBe('tok_rotated_2');
            expect(wrapper.get('[role="status"][aria-live="polite"]').text()).toBe('Saved');
            expect(wrapper.emitted('saved')?.[0]?.[0]).toMatchObject({
                field: 'profile.title',
                value: 'Staff Engineer',
            });
        });

        it('rejects cross-origin endpoint, locks fields under disabled/readonly/hidden ancestors, skips repeater templates, sends context token in inertia mode, and toggles inline aria-expanded', async () => {
            const fetchSpy = vi.fn<typeof fetch>();
            vi.stubGlobal('fetch', fetchSpy);

            const crossOriginSchema = makeSchema(
                'single_page',
                [makeField({ name: 'title', label: 'Title' })],
                { endpoint: { url: 'https://evil.example/save', method: 'PATCH' } },
            );
            const xOriginWrapper = track(
                mount(FormFieldInline, {
                    attachTo: document.body,
                    props: {
                        schema: crossOriginSchema,
                        field: 'title',
                        placement: 'inline',
                    },
                }),
            );
            await flush();

            const inlineTrigger = xOriginWrapper.get('[data-inline-trigger]');
            expect(inlineTrigger.attributes('aria-expanded')).toBe('false');
            await inlineTrigger.trigger('click');
            await flush();
            await xOriginWrapper.get('[data-inline-save]').trigger('click');
            await flush();
            expect(fetchSpy).not.toHaveBeenCalled();
            expect(xOriginWrapper.get('[role="alert"]').text()).toContain('Invalid endpoint URL');
            expect(xOriginWrapper.emitted('error')?.[0]?.[0]).toMatchObject({ field: 'title' });

            // Disabled ancestor container locks descendant field; repeater template is skipped
            const ancestorSchema = makeSchema(
                'single_page',
                [
                    makeContainer(
                        'section',
                        'locked_section',
                        [makeField({ name: 'nested_locked', label: 'Nested' })],
                        { disabled: true },
                    ),
                    makeContainer(
                        'repeater',
                        'items',
                        [makeField({ name: 'item_name', label: 'Item name' })],
                    ),
                ],
                { initialValues: { nested_locked: 'Locked value' } },
            );
            const lockedWrapper = track(
                mount(FormFieldInline, {
                    props: { schema: ancestorSchema, field: 'nested_locked' },
                }),
            );
            expect(lockedWrapper.find('[data-inline-trigger]').exists()).toBe(false);
            expect(lockedWrapper.text()).toContain('Locked value');

            const templateWrapper = track(
                mount(FormFieldInline, {
                    props: { schema: ancestorSchema, field: 'item_name' },
                }),
            );
            expect(templateWrapper.find(`[data-slot="${DATA_SLOT.fieldInline}"]`).exists()).toBe(false);

            // submitMode="inertia" includes X-Form-Context-Token header
            const visitSpy = vi.spyOn(router, 'visit').mockImplementation(() => {});
            const inertiaSchema = makeSchema(
                'single_page',
                [makeField({ name: 'city', label: 'City' })],
                {
                    contextToken: 'tok_inertia_ctx',
                    endpoint: { url: '/profile/city', method: 'PATCH' },
                    initialValues: { city: 'Vienna' },
                },
            );
            const inertiaWrapper = track(
                mount(FormFieldInline, {
                    attachTo: document.body,
                    props: {
                        schema: inertiaSchema,
                        field: 'city',
                        submitMode: 'inertia',
                        placement: 'inline',
                    },
                }),
            );
            await flush();
            await inertiaWrapper.get('[data-inline-trigger]').trigger('click');
            await flush();
            await inertiaWrapper.get('[data-inline-save]').trigger('click');
            await flush();

            expect(visitSpy).toHaveBeenCalledTimes(1);
            expect(visitSpy.mock.calls[0]?.[1]?.headers).toEqual({
                'X-Form-Builder': '1',
                'X-Form-Inline-Field': 'city',
                'X-Form-Context-Token': 'tok_inertia_ctx',
            });
        });
    });

    describe('FormOutlineSidebar', () => {
        it('hides when there are 0 visible sections', async () => {
            const schema = makeSchema('single_page', [
                makeField({ name: 'solo', label: 'Solo field' }),
            ]);
            const wrapper = track(
                mount(FormProvider, {
                    props: { schema },
                    slots: {
                        default: () => h(FormOutlineSidebar),
                    },
                }),
            );
            await flush();
            expect(wrapper.find(`[data-slot="${DATA_SLOT.outlineSidebar}"]`).exists()).toBe(false);
        });

        it('collects visible sections, displays status badges, requests reveal on click, and disconnects IntersectionObserver on unmount', async () => {
            const disconnectSpy = vi.fn();
            const observeSpy = vi.fn();

            class MockIntersectionObserver implements IntersectionObserver {
                readonly root: Element | Document | null = null;
                readonly rootMargin = '';
                readonly thresholds: readonly number[] = [];
                observe(target: Element): void {
                    observeSpy(target);
                }
                unobserve(): void {}
                disconnect(): void {
                    disconnectSpy();
                }
                takeRecords(): IntersectionObserverEntry[] {
                    return [];
                }
            }
            vi.stubGlobal('IntersectionObserver', MockIntersectionObserver);

            const sec1 = makeContainer(
                'section',
                'general',
                [makeField({ name: 'name', label: 'Name', required: true })],
                { label: 'General Info' },
            );
            const sec2 = makeContainer(
                'section',
                'billing',
                [makeField({ name: 'tax_id', label: 'Tax ID', required: true })],
                { label: 'Billing', props: { collapsible: true, collapsed: true } },
            );
            const rep = makeContainer(
                'repeater',
                'items',
                [
                    makeContainer('section', 'nested_in_repeater', [], {
                        label: 'Should be skipped',
                    }),
                ],
                { label: 'Items' },
            );

            const schema = makeSchema('single_page', [sec1, sec2, rep], {
                initialValues: { name: 'Acme', tax_id: '' },
            });

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema },
                    slots: {
                        default: () => [
                            h(FormOutlineSidebar, { position: 'left' }),
                            h(SectionLayout, { node: sec1 }),
                            h(SectionLayout, { node: sec2 }),
                        ],
                    },
                }),
            );
            await flush();

            const nav = wrapper.get(`[data-slot="${DATA_SLOT.outlineSidebar}"]`);
            expect(nav.attributes('data-position')).toBe('left');
            expect(nav.classes()).toContain('print:hidden');
            const links = nav.findAll('a[data-section-key]');
            expect(links).toHaveLength(2);
            expect(nav.text()).not.toContain('Should be skipped');
            expect(links[0]?.text()).toContain('Complete');

            // Dirty + error state on billing section
            const runtime = wrapper.vm.runtime;
            runtime.setValue('tax_id', '123');
            runtime.setErrors({ tax_id: ['Invalid tax ID'] });
            await flush();
            expect(links[1]?.text()).toContain('Unsaved changes');
            expect(links[1]?.text()).toContain('1');
            expect(links[1]?.text()).toContain('error');

            // Clicking Billing requests reveal and updates aria-current
            const revealSpy = vi.spyOn(runtime, 'requestRevealPath');
            await links[1]!.trigger('click');
            await flush();
            expect(revealSpy).toHaveBeenCalledWith('billing');
            expect(links[1]?.attributes('aria-current')).toBe('location');

            expect(observeSpy).toHaveBeenCalled();
            wrapper.unmount();
            expect(disconnectSpy).toHaveBeenCalled();
            wrappers.pop();
        });

        it('matches prefixed section anchor IDs between SectionLayout and FormOutlineSidebar', async () => {
            const prefixedSection = makeContainer(
                'section',
                'details',
                [makeField({ name: 'city', label: 'City' })],
                { path: 'billing.details', label: 'Billing Details' },
            );
            const schema = makeSchema('single_page', [prefixedSection]);

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema },
                    slots: {
                        default: () => [
                            h(FormOutlineSidebar),
                            h(SectionLayout, { node: prefixedSection }),
                        ],
                    },
                }),
            );
            await flush();

            const link = wrapper.get('a[data-section-key="billing.details"]');
            const sectionEl = wrapper.get(`[data-slot="${DATA_SLOT.section}"]`);
            expect(link.attributes('href')).toBe(`#${sectionEl.attributes('id')}`);
        });
    });
});

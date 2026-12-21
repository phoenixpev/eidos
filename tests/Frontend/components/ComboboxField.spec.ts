import { mount, type VueWrapper } from '@vue/test-utils';
import { nextTick } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ComboboxField from '@/components/fields/ComboboxField.vue';
import type { FieldSchema } from '@/types';

function makeComboboxField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'combobox',
        name: 'assignee',
        path: 'assignee',
        label: 'Assignee',
        placeholder: 'Search users...',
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
        props: { clearable: true },
        options: [],
        remote: {
            endpoint: '/_form-builder/tasks/fields/assignee/options',
            dependsOn: [],
            dependencyBehavior: 'clear_and_refetch',
            searchable: true,
            minChars: 0,
            debounceMs: 0,
            paginated: false,
            perPage: 20,
            optionTemplate: 'simple',
            waitingPlaceholder: null,
            hydratedSelected: [],
        },
        ...overrides,
    };
}

async function flush(): Promise<void> {
    await Promise.resolve();
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
    await nextTick();
}

describe('ComboboxField', () => {
    const wrappers: VueWrapper[] = [];

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
        vi.unstubAllGlobals();
    });

    it('sets ignore-filter=true in remote mode so server results are never filtered out client-side', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockResolvedValue(
            new Response(
                JSON.stringify({
                    // Label deliberately does NOT contain search term "zzz"
                    data: [{ value: 'u99', label: 'Alpha Server Match' }],
                    meta: { current_page: 1, per_page: 20, has_more: false, total: 1 },
                }),
                { status: 200, headers: { 'content-type': 'application/json' } },
            ),
        );
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = track(
            mount(ComboboxField, {
                attachTo: document.body,
                props: {
                    field: makeComboboxField(),
                    modelValue: null,
                    id: 'fb-tasks-assignee',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const root = wrapper.findComponent({ name: 'ComboboxRoot' });
        expect(root.props('ignoreFilter')).toBe(true);

        const input = wrapper.get('input#fb-tasks-assignee');
        await input.setValue('zzz');
        await vi.advanceTimersByTimeAsync(10);
        await flush();

        expect(fetchMock).toHaveBeenCalled();
        const lastCall = fetchMock.mock.calls[fetchMock.mock.calls.length - 1];
        expect(JSON.parse(String(lastCall?.[1]?.body))).toMatchObject({ search: 'zzz' });

        // Open combobox content if typing did not already open it
        if (!document.body.querySelector('[role="listbox"]')) {
            await wrapper.get('button[aria-label="Toggle options"]').trigger('click');
            await flush();
        }
        expect(document.body.textContent).toContain('Alpha Server Match');
    });

    it('shows remote empty state when server returns zero matches', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockResolvedValue(
            new Response(
                JSON.stringify({
                    data: [],
                    meta: { current_page: 1, per_page: 20, has_more: false, total: 0 },
                }),
                { status: 200, headers: { 'content-type': 'application/json' } },
            ),
        );
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = track(
            mount(ComboboxField, {
                attachTo: document.body,
                props: {
                    field: makeComboboxField(),
                    modelValue: null,
                    id: 'fb-tasks-empty',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        await wrapper.get('button[aria-label="Toggle options"]').trigger('click');
        await flush();

        expect(document.body.textContent).toContain('No options found');
    });

    it('keeps pinned selected chips visible across remote searches in multiple mode and allows removal', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockResolvedValue(
            new Response(
                JSON.stringify({
                    data: [{ value: 'u2', label: 'Bob Stone' }],
                    meta: { current_page: 1, per_page: 20, has_more: false, total: 1 },
                }),
                { status: 200, headers: { 'content-type': 'application/json' } },
            ),
        );
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = track(
            mount(ComboboxField, {
                attachTo: document.body,
                props: {
                    field: makeComboboxField({
                        props: { multiple: true, clearable: true },
                        remote: {
                            endpoint: '/_form-builder/tasks/fields/assignee/options',
                            dependsOn: [],
                            dependencyBehavior: 'clear_and_refetch',
                            searchable: true,
                            minChars: 0,
                            debounceMs: 0,
                            paginated: false,
                            perPage: 20,
                            optionTemplate: 'simple',
                            waitingPlaceholder: null,
                            hydratedSelected: [{ value: 'u1', label: 'Alice Ray' }],
                        },
                    }),
                    modelValue: ['u1'],
                    id: 'fb-tasks-multi',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const root = wrapper.findComponent({ name: 'ComboboxRoot' });
        expect(root.props('ignoreFilter')).toBe(true);
        expect(wrapper.text()).toContain('Alice Ray');

        await wrapper.get('input#fb-tasks-multi').setValue('bob');
        await vi.advanceTimersByTimeAsync(10);
        await flush();

        // Pinned chip remains intact after remote search returns only Bob
        expect(wrapper.text()).toContain('Alice Ray');

        // Removing chip emits filtered selection
        await wrapper.get('button[aria-label="Remove Alice Ray"]').trigger('click');
        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([[]]);
    });

    it('closes popup and calls preventDefault on Escape only while open', async () => {
        const wrapper = track(
            mount(ComboboxField, {
                attachTo: document.body,
                props: {
                    field: makeComboboxField({
                        remote: null,
                        options: [
                            { value: 'a', label: 'Alpha' },
                            { value: 'b', label: 'Beta' },
                        ],
                    }),
                    modelValue: null,
                    id: 'fb-tasks-escape',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const input = wrapper.get('input#fb-tasks-escape').element;

        // Open popup first
        await wrapper.get('button[aria-label="Toggle options"]').trigger('click');
        await flush();
        expect(document.body.querySelector('[role="listbox"]')).not.toBeNull();

        // Advance fake clock past mount timestamp so Vue's _vts <= invoker.attached guard does not drop the bubbled @keydown
        await vi.advanceTimersByTimeAsync(1);

        // First Escape closes the popup and calls preventDefault before bubbling to <form>
        const firstEscape = new KeyboardEvent('keydown', {
            key: 'Escape',
            bubbles: true,
            cancelable: true,
        });
        input.dispatchEvent(firstEscape);
        await flush();
        expect(firstEscape.defaultPrevented).toBe(true);
        expect(document.body.querySelector('[role="listbox"]')).toBeNull();

        // Second Escape while already closed leaves defaultPrevented false for <form>/FormModal
        const secondEscape = new KeyboardEvent('keydown', {
            key: 'Escape',
            bubbles: true,
            cancelable: true,
        });
        input.dispatchEvent(secondEscape);
        await flush();
        expect(secondEscape.defaultPrevented).toBe(false);
    });
});

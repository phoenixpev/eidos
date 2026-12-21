import { mount, type VueWrapper } from '@vue/test-utils';
import { nextTick } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import ComboboxField from '@/components/fields/ComboboxField.vue';
import FileUploadField from '@/components/fields/FileUploadField.vue';
import ImageUploadField from '@/components/fields/ImageUploadField.vue';
import MultiSelectField from '@/components/fields/MultiSelectField.vue';
import SelectField from '@/components/fields/SelectField.vue';
import TagInputField from '@/components/fields/TagInputField.vue';
import type { FieldSchema } from '@/types';

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        name: 'field',
        path: 'field',
        label: 'Field',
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

async function flush(): Promise<void> {
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
    await nextTick();
}

describe('Cycle 2 accessibility smoke checks', () => {
    const wrappers: VueWrapper[] = [];

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
        vi.unstubAllGlobals();
    });

    it('keeps TagInputField options at tabindex="-1" and places empty state and RemoteOptionsFooter outside role="listbox"', async () => {
        // Static suggestions: option tabindex + empty-state <p> outside listbox
        const staticWrapper = track(
            mount(TagInputField, {
                props: {
                    field: makeField({
                        component: 'tag-input',
                        name: 'tags',
                        path: 'tags',
                        label: 'Tags',
                        options: [
                            { value: 'vue', label: 'Vue' },
                            { value: 'ts', label: 'TypeScript' },
                        ],
                    }),
                    modelValue: [],
                    id: 'fb-tags-static',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const input = staticWrapper.get('input[data-slot="field-input"]');
        await input.trigger('focus');
        await flush();

        const listbox = staticWrapper.get('[role="listbox"]');
        const options = listbox.findAll('[role="option"]');
        expect(options).toHaveLength(2);
        for (const opt of options) {
            expect(opt.attributes('tabindex')).toBe('-1');
        }

        await input.setValue('zzzz-no-match');
        await flush();
        expect(listbox.text()).not.toContain('No matching suggestions.');
        const emptyParagraph = staticWrapper
            .findAll('p')
            .find((p) => p.text().includes('No matching suggestions.'));
        expect(emptyParagraph).toBeDefined();
        expect(listbox.element.contains(emptyParagraph!.element)).toBe(false);

        // Remote suggestions: RemoteOptionsFooter lives outside role="listbox"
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

        const remoteWrapper = track(
            mount(TagInputField, {
                props: {
                    field: makeField({
                        component: 'tag-input',
                        name: 'remote_tags',
                        path: 'remote_tags',
                        label: 'Remote Tags',
                        remote: {
                            endpoint: '/_form-builder/demo/fields/remote_tags/options',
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
                    }),
                    modelValue: [],
                    id: 'fb-tags-remote',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        await remoteWrapper.get('input[data-slot="field-input"]').trigger('focus');

        await vi.waitFor(
            () => {
                expect(remoteWrapper.text()).toContain('No options found.');
            },
            { timeout: 3000 },
        );

        const remoteListbox = remoteWrapper.get('[role="listbox"]');
        const liveStatus = remoteWrapper.find('[aria-live="polite"]');
        expect(liveStatus.exists()).toBe(true);
        expect(remoteListbox.element.contains(liveStatus.element)).toBe(false);
        expect(remoteListbox.text()).not.toContain('No options found.');
        expect(remoteWrapper.text()).toContain('No options found.');
    });

    it('exposes role="combobox" only on MultiSelectField search input in searchable mode and sets tabindex="-1" on options', async () => {
        const wrapper = track(
            mount(MultiSelectField, {
                attachTo: document.body,
                props: {
                    field: makeField({
                        component: 'multi-select',
                        name: 'roles',
                        path: 'roles',
                        label: 'Roles',
                        props: { searchable: true },
                        options: [
                            { value: 'admin', label: 'Admin' },
                            { value: 'editor', label: 'Editor' },
                        ],
                    }),
                    modelValue: [],
                    id: 'fb-roles-a11y',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const trigger = wrapper.get('#fb-roles-a11y');
        expect(trigger.attributes('role')).toBeUndefined();
        expect(trigger.attributes('aria-haspopup')).toBe('dialog');

        await trigger.trigger('click');
        await flush();

        expect(trigger.attributes('aria-expanded')).toBe('true');

        await vi.waitFor(
            () => {
                expect(document.body.querySelector('[role="combobox"]')).not.toBeNull();
            },
            { timeout: 3000 },
        );

        const comboboxes = document.body.querySelectorAll('[role="combobox"]');
        expect(comboboxes).toHaveLength(1);
        expect(comboboxes[0]?.tagName).toBe('INPUT');

        const options = Array.from(document.body.querySelectorAll('[role="option"]'));
        expect(options).toHaveLength(2);
        expect(options.every((opt) => opt.getAttribute('tabindex') === '-1')).toBe(true);
    });

    it('wires FileUploadField browse button aria-label, aria-describedby, data-slot="field-input", and keeps aria-live="polite" mounted at 0 pending uploads', () => {
        const wrapper = track(
            mount(FileUploadField, {
                props: {
                    field: makeField({
                        component: 'file',
                        name: 'document',
                        path: 'document',
                        label: 'Document',
                        hint: 'Upload a PDF',
                        props: {
                            accept: ['application/pdf'],
                            maxFileSize: 1024,
                        },
                    }),
                    modelValue: null,
                    id: 'fb-doc-a11y',
                    errors: ['Document is required.'],
                    disabled: false,
                    readonly: false,
                    required: true,
                    loading: false,
                },
            }),
        );

        const browseBtn = wrapper.get('button[data-slot="field-input"]');
        expect(browseBtn.attributes('aria-label')).toBe('Browse file for Document');
        expect(browseBtn.attributes('aria-describedby')).toBe(
            'fb-doc-a11y-hint fb-doc-a11y-error fb-doc-a11y-meta',
        );
        expect(browseBtn.attributes('aria-invalid')).toBe('true');

        const liveRegion = wrapper.find('[aria-live="polite"]');
        expect(liveRegion.exists()).toBe(true);
        expect(liveRegion.text()).toBe('');
    });

    it('places aria-required="true" on searchable SelectField combobox input and omits it from the trigger button', async () => {
        const wrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeField({
                        component: 'select',
                        name: 'country',
                        path: 'country',
                        label: 'Country',
                        required: true,
                        props: { searchable: true },
                        options: [
                            { value: 'us', label: 'United States' },
                            { value: 'ca', label: 'Canada' },
                        ],
                    }),
                    modelValue: null,
                    id: 'fb-country-required',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: true,
                    loading: false,
                },
            }),
        );

        const trigger = wrapper.get('button#fb-country-required');
        expect(trigger.element.hasAttribute('aria-required')).toBe(false);

        await trigger.trigger('click');
        await vi.waitFor(
            () => {
                expect(document.body.querySelector('[role="combobox"]')).not.toBeNull();
            },
            { timeout: 3000 },
        );

        expect(trigger.element.hasAttribute('aria-required')).toBe(false);

        const comboboxes = document.body.querySelectorAll('[role="combobox"]');
        expect(comboboxes).toHaveLength(1);
        expect(comboboxes[0]?.tagName).toBe('INPUT');
        expect(comboboxes[0]?.getAttribute('aria-required')).toBe('true');
    });

    it('places aria-required="true" on searchable MultiSelectField combobox input and omits it from the trigger button', async () => {
        const wrapper = track(
            mount(MultiSelectField, {
                attachTo: document.body,
                props: {
                    field: makeField({
                        component: 'multi-select',
                        name: 'roles',
                        path: 'roles',
                        label: 'Roles',
                        required: true,
                        props: { searchable: true },
                        options: [
                            { value: 'admin', label: 'Admin' },
                            { value: 'editor', label: 'Editor' },
                        ],
                    }),
                    modelValue: [],
                    id: 'fb-roles-required',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: true,
                    loading: false,
                },
            }),
        );

        const trigger = wrapper.get('button#fb-roles-required');
        expect(trigger.element.hasAttribute('aria-required')).toBe(false);

        await trigger.trigger('click');
        await vi.waitFor(
            () => {
                expect(document.body.querySelector('[role="combobox"]')).not.toBeNull();
            },
            { timeout: 3000 },
        );

        expect(trigger.element.hasAttribute('aria-required')).toBe(false);

        const comboboxes = document.body.querySelectorAll('[role="combobox"]');
        expect(comboboxes).toHaveLength(1);
        expect(comboboxes[0]?.tagName).toBe('INPUT');
        expect(comboboxes[0]?.getAttribute('aria-required')).toBe('true');
    });

    it('labels ImageUploadField avatar mode secondary button with "Upload photo for " when empty and "Change photo for " when populated', async () => {
        const wrapper = track(
            mount(ImageUploadField, {
                props: {
                    field: makeField({
                        component: 'image',
                        name: 'avatar',
                        path: 'avatar',
                        label: 'Profile avatar',
                        props: { avatarMode: true },
                    }),
                    modelValue: null,
                    id: 'fb-avatar-a11y',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const emptySecondaryBtn = wrapper
            .findAll('button')
            .find((btn) => btn.text() === 'Upload photo');
        expect(emptySecondaryBtn).toBeDefined();
        expect(emptySecondaryBtn!.attributes('aria-label')).toBe('Upload photo for Profile avatar');

        await wrapper.setProps({
            modelValue: {
                token: 'tmp_avatar',
                name: 'avatar.png',
                size: 2048,
                mime: 'image/png',
                previewUrl: 'https://example.com/avatar.png',
            },
        });
        await flush();

        const filledSecondaryBtn = wrapper
            .findAll('button')
            .find((btn) => btn.text() === 'Change photo');
        expect(filledSecondaryBtn).toBeDefined();
        expect(filledSecondaryBtn!.attributes('aria-label')).toBe('Change photo for Profile avatar');
    });

    it('closes TagInputField inline suggestions on container focusout to null or outside element while keeping them open for internal focus', async () => {
        const outsideButton = document.createElement('button');
        outsideButton.type = 'button';
        outsideButton.textContent = 'Outside';
        document.body.appendChild(outsideButton);

        const wrapper = track(
            mount(TagInputField, {
                attachTo: document.body,
                props: {
                    field: makeField({
                        component: 'tag-input',
                        name: 'tags',
                        path: 'tags',
                        label: 'Tags',
                        options: [
                            { value: 'vue', label: 'Vue' },
                            { value: 'ts', label: 'TypeScript' },
                        ],
                    }),
                    modelValue: [],
                    id: 'fb-tags-focusout',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const input = wrapper.get('input[data-slot="field-input"]');
        await input.trigger('focus');
        await flush();
        expect(wrapper.find('[role="listbox"]').exists()).toBe(true);
        expect(input.attributes('aria-expanded')).toBe('true');

        // Moving focus to another element inside the container keeps suggestions open
        const firstOption = wrapper.get('[role="option"]');
        firstOption.element.dispatchEvent(
            new FocusEvent('focusout', { bubbles: true, relatedTarget: input.element }),
        );
        await flush();
        expect(wrapper.find('[role="listbox"]').exists()).toBe(true);
        expect(input.attributes('aria-expanded')).toBe('true');

        // Tabbing/focusing out with relatedTarget: null closes suggestions
        firstOption.element.dispatchEvent(
            new FocusEvent('focusout', { bubbles: true, relatedTarget: null }),
        );
        await flush();
        expect(wrapper.find('[role="listbox"]').exists()).toBe(false);
        expect(input.attributes('aria-expanded')).toBe('false');

        // Re-open and move focus to an element outside the container
        await input.trigger('focus');
        await flush();
        expect(wrapper.find('[role="listbox"]').exists()).toBe(true);

        const reopenedOption = wrapper.get('[role="option"]');
        reopenedOption.element.dispatchEvent(
            new FocusEvent('focusout', { bubbles: true, relatedTarget: outsideButton }),
        );
        await flush();
        expect(wrapper.find('[role="listbox"]').exists()).toBe(false);
        expect(input.attributes('aria-expanded')).toBe('false');
    });

    it('applies fb-touch-target on clear and chip-remove buttons across SelectField, TagInputField, MultiSelectField, and ComboboxField and coarse end padding on ComboboxInput', () => {
        const staticSelect = track(
            mount(SelectField, {
                props: {
                    field: makeField({
                        component: 'select',
                        name: 'static_country',
                        path: 'static_country',
                        label: 'Country',
                        props: { clearable: true },
                        options: [{ value: 'us', label: 'United States' }],
                    }),
                    modelValue: 'us',
                    id: 'fb-touch-select-static',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );
        const staticClear = staticSelect.get('button[aria-label="Clear selection"]');
        expect(staticClear.classes()).toContain('fb-touch-target');
        expect(staticClear.classes()).not.toContain('size-6');

        const searchableSelect = track(
            mount(SelectField, {
                props: {
                    field: makeField({
                        component: 'select',
                        name: 'searchable_country',
                        path: 'searchable_country',
                        label: 'Country',
                        props: { clearable: true, searchable: true },
                        options: [{ value: 'us', label: 'United States' }],
                    }),
                    modelValue: 'us',
                    id: 'fb-touch-select-searchable',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );
        const searchableClear = searchableSelect.get('button[aria-label="Clear selection"]');
        expect(searchableClear.classes()).toContain('fb-touch-target');
        expect(searchableClear.classes()).not.toContain('size-6');

        const tagInput = track(
            mount(TagInputField, {
                props: {
                    field: makeField({
                        component: 'tag-input',
                        name: 'tags',
                        path: 'tags',
                        label: 'Tags',
                    }),
                    modelValue: ['alpha'],
                    id: 'fb-touch-tags',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );
        const tagRemove = tagInput.get('button[aria-label="Remove alpha"]');
        expect(tagRemove.classes()).toContain('fb-touch-target');
        expect(tagRemove.classes()).not.toContain('size-4');

        const multiSelect = track(
            mount(MultiSelectField, {
                props: {
                    field: makeField({
                        component: 'multi-select',
                        name: 'roles',
                        path: 'roles',
                        label: 'Roles',
                        options: [{ value: 'admin', label: 'Admin' }],
                    }),
                    modelValue: ['admin'],
                    id: 'fb-touch-multi',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );
        const multiRemove = multiSelect.get('button[aria-label="Remove Admin"]');
        expect(multiRemove.classes()).toContain('fb-touch-target');
        expect(multiRemove.classes()).not.toContain('size-4');

        const multiCombobox = track(
            mount(ComboboxField, {
                props: {
                    field: makeField({
                        component: 'combobox',
                        name: 'skills',
                        path: 'skills',
                        label: 'Skills',
                        props: { multiple: true, clearable: true },
                        options: [{ value: 'ts', label: 'TypeScript' }],
                    }),
                    modelValue: ['ts'],
                    id: 'fb-touch-combo-multi',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );
        const comboRemove = multiCombobox.get('button[aria-label="Remove TypeScript"]');
        expect(comboRemove.classes()).toContain('fb-touch-target');
        expect(comboRemove.classes()).not.toContain('size-4');
        expect(multiCombobox.get('button[aria-label="Clear selection"]').classes()).toContain(
            'fb-touch-target',
        );
        const multiComboInput = multiCombobox.get('input[data-slot="field-input"]');
        expect(multiComboInput.classes()).toContain('pe-16');
        expect(multiComboInput.classes()).toContain('[@media(pointer:coarse)]:pe-24');

        const singleCombobox = track(
            mount(ComboboxField, {
                props: {
                    field: makeField({
                        component: 'combobox',
                        name: 'owner',
                        path: 'owner',
                        label: 'Owner',
                        props: { clearable: true },
                        options: [{ value: 'alex', label: 'Alex' }],
                    }),
                    modelValue: 'alex',
                    id: 'fb-touch-combo-single',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );
        expect(singleCombobox.get('button[aria-label="Clear selection"]').classes()).toContain(
            'fb-touch-target',
        );
        const singleComboInput = singleCombobox.get('input[data-slot="field-input"]');
        expect(singleComboInput.classes()).toContain('pe-16');
        expect(singleComboInput.classes()).toContain('[@media(pointer:coarse)]:pe-24');
    });
});

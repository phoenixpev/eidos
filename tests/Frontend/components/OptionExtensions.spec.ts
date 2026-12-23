import { mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, ref } from 'vue';
import CheckboxGroupField from '@/components/fields/CheckboxGroupField.vue';
import MultiSelectField from '@/components/fields/MultiSelectField.vue';
import RadioGroupField from '@/components/fields/RadioGroupField.vue';
import SelectField from '@/components/fields/SelectField.vue';
import OptionTemplateRenderer, {
    DEFAULT_OTHER_SENTINEL,
    appendAllowOtherOption,
    applyExclusiveSelection,
    formatClearedAnnouncement,
    resolveAllowOtherConfig,
    resolveExclusiveOptions,
    sanitizeOptionColor,
} from '@/components/fields/shared/OptionTemplateRenderer.vue';
import { provideFormBuilderPlugin } from '@/composables/context';
import { EMPTY_SELECT_SENTINEL } from '@/registry/constants';
import { createRegistry } from '@/registry/createRegistry';
import type {
    FieldSchema,
    OptionItem,
    OptionTemplate,
    OtherOptionValue,
    RemoteOptionsConfig,
} from '@/types';

type ExtendedOptionItem = OptionItem & {
    icon?: string | null;
    color?: string | null;
};

const StarIcon = defineComponent({
    name: 'TestStarIcon',
    setup() {
        return () =>
            h(
                'svg',
                { 'data-testid': 'star-icon', viewBox: '0 0 24 24' },
                [h('path', { d: 'M12 2l3 7h7l-5.5 4.5L18 21l-6-4-6 4 1.5-7.5L2 9h7z' })],
            );
    },
});

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'select',
        name: 'choice',
        path: 'choice',
        label: 'Choice',
        placeholder: 'Choose an option',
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
        options: [
            { value: 'alpha', label: 'Alpha' },
            { value: 'beta', label: 'Beta' },
        ],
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

function mountOptionRenderer(
    option: ExtendedOptionItem,
    template: OptionTemplate = 'simple',
    iconResolver?: (name: string) => typeof StarIcon | null,
): VueWrapper {
    const registry = createRegistry({
        iconResolver: iconResolver ?? ((name) => (name === 'star' ? StarIcon : null)),
    });
    const Host = defineComponent({
        setup() {
            provideFormBuilderPlugin({ registry });
            return () => h(OptionTemplateRenderer, { option, template });
        },
    });
    return mount(Host);
}

describe('OptionTemplateRenderer icon and color extensions', () => {
    const wrappers: VueWrapper[] = [];

    function track(wrapper: VueWrapper): VueWrapper {
        wrappers.push(wrapper);
        return wrapper;
    }

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
    });

    it.each<string>([
        '#fff',
        '#f00a',
        '#10b981',
        '#10b98180',
        'rgb(16, 185, 129)',
        'rgba(16, 185, 129, 0.5)',
        'rgb(16 185 129 / 50%)',
        'hsl(160, 84%, 39%)',
        'hsla(160deg 84% 39% / 0.8)',
        'oklch(0.62 0.17 145)',
        'oklch(62% 0.17 145 / 80%)',
        'rebeccapurple',
        'var(--fb-primary)',
        'var(--fb-success-500)',
    ])('accepts safe CSS color value %s', (color) => {
        expect(sanitizeOptionColor(color)).toBe(color);
        const wrapper = track(
            mountOptionRenderer({ value: 'ok', label: 'Valid Color', color }),
        );
        const swatch = wrapper.get('[data-slot="option-color-swatch"]');
        expect(swatch.attributes('aria-hidden')).toBe('true');
        expect(wrapper.text()).toContain('Valid Color');
    });

    it.each<string>([
        'url(https://evil.example/track.svg)',
        'expression(alert(1))',
        'red; background: url(https://evil.example)',
        '#fff; position: fixed',
        'var(--other-token)',
        'var(--fb-primary, red)',
        'var(--fb-primary) url(x)',
        'javascript:alert(1)',
        'data:image/svg+xml;base64,abc',
        'calc(1 + 2)',
        'red/*comment*/',
        'red\ncolor:blue',
        '#12345',
        'not-a-color',
        'none',
        'inherit',
        'initial',
        'unset',
        '',
    ])('rejects unsafe or invalid CSS color value %s', (color) => {
        expect(sanitizeOptionColor(color)).toBeNull();
        const wrapper = track(
            mountOptionRenderer({ value: 'bad', label: 'Unsafe Color', color }),
        );
        expect(wrapper.find('[data-slot="option-color-swatch"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Unsafe Color');
    });

    it('resolves option.icon via registry with aria-hidden and omits unknown icons', () => {
        const withIcon = track(
            mountOptionRenderer({
                value: 'featured',
                label: 'Featured',
                icon: 'star',
                color: '#10b981',
            }),
        );
        const icon = withIcon.get('[data-slot="option-icon"]');
        expect(icon.attributes('aria-hidden')).toBe('true');
        expect(withIcon.find('[data-testid="star-icon"]').exists()).toBe(true);
        expect(withIcon.get('[data-slot="option-color-swatch"]').attributes('aria-hidden')).toBe('true');
        expect(withIcon.text()).toContain('Featured');

        const missing = track(
            mountOptionRenderer({
                value: 'plain',
                label: 'Plain',
                icon: 'does-not-exist',
            }),
        );
        expect(missing.find('[data-slot="option-icon"]').exists()).toBe(false);
        expect(missing.find('[data-slot="option-color-swatch"]').exists()).toBe(false);
        expect(missing.text()).toBe('Plain');
    });

    it.each<OptionTemplate>(['with_description', 'avatar_with_subtitle', 'badge_row'])(
        'renders decorative icon and color swatch paired with label in %s template',
        (template) => {
            const wrapper = track(
                mountOptionRenderer(
                    {
                        value: 'item',
                        label: 'Priority Item',
                        description: 'Needs review',
                        icon: 'star',
                        color: 'var(--fb-primary)',
                        meta: { badge: 'New', badgeVariant: 'primary' },
                    },
                    template,
                ),
            );
            expect(wrapper.get('[data-slot="option-color-swatch"]').attributes('aria-hidden')).toBe('true');
            expect(wrapper.get('[data-slot="option-icon"]').attributes('aria-hidden')).toBe('true');
            expect(wrapper.text()).toContain('Priority Item');
        },
    );

    it('renders danger badge variant with high-contrast foreground classes', () => {
        const wrapper = track(
            mountOptionRenderer(
                {
                    value: 'critical',
                    label: 'Critical',
                    meta: { badge: 'Blocked', badgeVariant: 'danger' },
                },
                'badge_row',
            ),
        );
        const badge = wrapper
            .findAll('span')
            .find((el) => el.text() === 'Blocked');
        expect(badge).toBeDefined();
        expect(badge?.classes()).toContain('bg-fb-danger/15');
        expect(badge?.classes()).toContain('text-fb-foreground');
        expect(badge?.classes()).toContain('border-fb-danger/35');
        expect(badge?.classes()).not.toContain('text-fb-danger');
    });
});

describe('option extension pure helpers', () => {
    it('resolves allowOther defaults and guards against EMPTY_SELECT_SENTINEL collision', () => {
        expect(resolveAllowOtherConfig({})).toBeNull();
        expect(resolveAllowOtherConfig({ allowOther: false })).toBeNull();
        expect(resolveAllowOtherConfig({ allowOther: true })).toEqual({
            sentinel: DEFAULT_OTHER_SENTINEL,
            label: 'Other',
            placeholder: 'Please specify...',
        });
        expect(
            resolveAllowOtherConfig({
                allowOther: {
                    sentinel: EMPTY_SELECT_SENTINEL,
                    label: 'Custom',
                    placeholder: 'Enter details',
                },
            }),
        ).toEqual({
            sentinel: DEFAULT_OTHER_SENTINEL,
            label: 'Custom',
            placeholder: 'Enter details',
        });

        const base: OptionItem[] = [{ value: 'a', label: 'A' }];
        expect(appendAllowOtherOption(base, null)).toBe(base);
        const alreadyPresent: OptionItem[] = [
            { value: 'a', label: 'A' },
            { value: DEFAULT_OTHER_SENTINEL, label: 'Existing Other' },
        ];
        expect(appendAllowOtherOption(alreadyPresent, resolveAllowOtherConfig({ allowOther: true }))).toBe(
            alreadyPresent,
        );
    });

    it('applies exclusiveOptions clearing in both directions and formats announcements', () => {
        const exclusive = resolveExclusiveOptions({ exclusiveOptions: ['none', ''] });
        expect(exclusive.has('none')).toBe(true);
        expect(exclusive.size).toBe(1);

        const initialValues: Array<string | number | OtherOptionValue> = [
            'a',
            { value: DEFAULT_OTHER_SENTINEL, other: 'custom' },
        ];
        const toExclusive = applyExclusiveSelection(initialValues, 'none', exclusive);
        expect(toExclusive).toEqual({
            next: ['none'],
            clearedValues: ['a', DEFAULT_OTHER_SENTINEL],
        });

        const toNonExclusive = applyExclusiveSelection(['none'], 'a', exclusive);
        expect(toNonExclusive).toEqual({
            next: ['a'],
            clearedValues: ['none'],
        });

        expect(formatClearedAnnouncement('None', ['Alpha', 'Beta'])).toBe(
            'None selected; cleared Alpha, Beta.',
        );
        expect(formatClearedAnnouncement('None', [])).toBe('');
    });

    it('prevents duplicate entries in applyExclusiveSelection with and without exclusive options', () => {
        const emptyExclusive = resolveExclusiveOptions({});
        expect(applyExclusiveSelection(['a', 'b'], 'a', emptyExclusive)).toEqual({
            next: ['b', 'a'],
            clearedValues: [],
        });

        const withOther: Array<string | number | OtherOptionValue> = [
            'a',
            { value: DEFAULT_OTHER_SENTINEL, other: 'old' },
        ];
        expect(
            applyExclusiveSelection(
                withOther,
                { value: DEFAULT_OTHER_SENTINEL, other: 'updated' },
                emptyExclusive,
            ),
        ).toEqual({
            next: ['a', { value: DEFAULT_OTHER_SENTINEL, other: 'updated' }],
            clearedValues: [],
        });

        const exclusive = resolveExclusiveOptions({ exclusiveOptions: ['none'] });
        expect(applyExclusiveSelection(['none'], 'none', exclusive)).toEqual({
            next: ['none'],
            clearedValues: [],
        });
        expect(applyExclusiveSelection(['a', 'b'], 'a', exclusive)).toEqual({
            next: ['b', 'a'],
            clearedValues: [],
        });
        expect(
            applyExclusiveSelection(
                withOther,
                { value: DEFAULT_OTHER_SENTINEL, other: 'updated' },
                exclusive,
            ),
        ).toEqual({
            next: ['a', { value: DEFAULT_OTHER_SENTINEL, other: 'updated' }],
            clearedValues: [],
        });
    });
});

describe('allowOther and exclusiveOptions across option fields', () => {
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

    it('supports SelectField allowOther show/hide/input in Reka select mode and stays inert when disabled', async () => {
        const disabledWrapper = track(
            mount(SelectField, {
                props: {
                    field: makeField({ component: 'select', props: {} }),
                    modelValue: 'alpha',
                    id: 'fb-select-default',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );
        expect(disabledWrapper.find('[data-slot="other-input"]').exists()).toBe(false);

        const wrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeField({
                        component: 'select',
                        props: { clearable: true, allowOther: true },
                    }),
                    modelValue: null,
                    id: 'fb-select-other',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const selectRoot = wrapper.findComponent({ name: 'SelectRoot' });
        selectRoot.vm.$emit('update:modelValue', DEFAULT_OTHER_SENTINEL);
        await flush();

        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([
            { value: DEFAULT_OTHER_SENTINEL, other: '' },
        ]);

        await wrapper.setProps({ modelValue: { value: DEFAULT_OTHER_SENTINEL, other: '' } });
        await flush();

        const label = wrapper.get('label[for="fb-select-other-other"]');
        expect(label.text()).toContain('Specify Other');
        const input = wrapper.get('input#fb-select-other-other[data-slot="other-input"]');
        await input.setValue('Bespoke value');
        expect(wrapper.emitted('update:modelValue')?.[1]).toEqual([
            { value: DEFAULT_OTHER_SENTINEL, other: 'Bespoke value' },
        ]);

        await wrapper.get('button[aria-label="Clear selection"]').trigger('click');
        await flush();
        expect(wrapper.emitted('update:modelValue')?.[2]).toEqual([null]);

        selectRoot.vm.$emit('update:modelValue', 'alpha');
        await flush();
        expect(wrapper.emitted('update:modelValue')?.[3]).toEqual(['alpha']);

        await wrapper.setProps({ modelValue: 'alpha' });
        await flush();
        expect(wrapper.find('[data-slot="other-input"]').exists()).toBe(false);
    });

    it('supports SelectField allowOther in native mode with custom sentinel and placeholder', async () => {
        const wrapper = track(
            mount(SelectField, {
                props: {
                    field: makeField({
                        component: 'select',
                        props: {
                            native: true,
                            allowOther: {
                                sentinel: 'custom_other',
                                label: 'Another reason',
                                placeholder: 'Explain reason',
                            },
                        },
                    }),
                    modelValue: { value: 'custom_other', other: 'Initial' },
                    id: 'fb-select-native-other',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const select = wrapper.get<HTMLSelectElement>('select#fb-select-native-other');
        expect(select.element.value).toBe('custom_other');
        const input = wrapper.get<HTMLInputElement>('input#fb-select-native-other-other');
        expect(input.attributes('placeholder')).toBe('Explain reason');
        expect(input.element.value).toBe('Initial');
        expect(wrapper.get('label[for="fb-select-native-other-other"]').text()).toContain(
            'Specify Another reason',
        );

        await select.setValue('beta');
        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['beta']);
    });

    it('supports RadioGroupField allowOther without duplicating existing sentinel option', async () => {
        const wrapper = track(
            mount(RadioGroupField, {
                attachTo: document.body,
                props: {
                    field: makeField({
                        component: 'radio-group',
                        name: 'reason',
                        path: 'reason',
                        label: 'Reason',
                        options: [
                            { value: 'price', label: 'Price' },
                            { value: DEFAULT_OTHER_SENTINEL, label: 'Something else' },
                        ],
                        props: { allowOther: true },
                    }),
                    modelValue: null,
                    id: 'fb-radio-other',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const radios = wrapper.findAll('button[role="radio"]');
        expect(radios).toHaveLength(2);
        expect(wrapper.find('[data-slot="other-input"]').exists()).toBe(false);

        await radios[1]?.trigger('click');
        await flush();
        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([
            { value: DEFAULT_OTHER_SENTINEL, other: '' },
        ]);

        await wrapper.setProps({ modelValue: { value: DEFAULT_OTHER_SENTINEL, other: '' } });
        await flush();

        const input = wrapper.get('input#fb-radio-other-other[data-slot="other-input"]');
        await input.setValue('Moved overseas');
        expect(wrapper.emitted('update:modelValue')?.[1]).toEqual([
            { value: DEFAULT_OTHER_SENTINEL, other: 'Moved overseas' },
        ]);

        await radios[0]?.trigger('click');
        await flush();
        expect(wrapper.emitted('update:modelValue')?.[2]).toEqual(['price']);
    });

    it('supports CheckboxGroupField allowOther and exclusiveOptions clearing both directions with polite announcement', async () => {
        const plainWrapper = track(
            mount(CheckboxGroupField, {
                props: {
                    field: makeField({
                        component: 'checkbox-group',
                        name: 'plain_tags',
                        path: 'plain_tags',
                        label: 'Plain Tags',
                    }),
                    modelValue: ['alpha'],
                    id: 'fb-cb-plain',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );
        expect(plainWrapper.find('[data-slot="other-input"]').exists()).toBe(false);
        expect(plainWrapper.find('[data-slot="exclusive-status"]').exists()).toBe(false);

        const wrapper = track(
            mount(CheckboxGroupField, {
                attachTo: document.body,
                props: {
                    field: makeField({
                        component: 'checkbox-group',
                        name: 'diet',
                        path: 'diet',
                        label: 'Dietary preferences',
                        options: [
                            { value: 'vegan', label: 'Vegan' },
                            { value: 'gluten_free', label: 'Gluten-free' },
                            { value: 'none', label: 'None' },
                        ],
                        props: {
                            allowOther: true,
                            exclusiveOptions: ['none'],
                            showSelectAll: true,
                        },
                    }),
                    modelValue: ['vegan'],
                    id: 'fb-cb-ext',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const liveRegion = wrapper.get(
            'span.sr-only[data-slot="exclusive-status"][role="status"][aria-live="polite"][aria-atomic="true"]',
        );
        expect(liveRegion.text()).toBe('');

        // Checking Other appends { value: '__other__', other: '' } while preserving existing scalars
        await wrapper.get('#fb-cb-ext-opt-__other__').trigger('click');
        await flush();
        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([
            ['vegan', { value: DEFAULT_OTHER_SENTINEL, other: '' }],
        ]);

        await wrapper.setProps({
            modelValue: ['vegan', { value: DEFAULT_OTHER_SENTINEL, other: '' }],
        });
        await flush();

        const otherInput = wrapper.get('input#fb-cb-ext-other[data-slot="other-input"]');
        await otherInput.setValue('Nut allergy');
        expect(wrapper.emitted('update:modelValue')?.[1]).toEqual([
            ['vegan', { value: DEFAULT_OTHER_SENTINEL, other: 'Nut allergy' }],
        ]);

        // Selecting exclusive option clears both scalar and Other entries and announces politely
        await wrapper.setProps({
            modelValue: ['vegan', { value: DEFAULT_OTHER_SENTINEL, other: 'Nut allergy' }],
        });
        await flush();
        await wrapper.get('#fb-cb-ext-opt-none').trigger('click');
        await flush();
        expect(wrapper.emitted('update:modelValue')?.[2]).toEqual([['none']]);
        expect(liveRegion.text()).toBe('None selected; cleared Vegan, Other.');

        // Selecting non-exclusive option clears exclusive option and announces politely
        await wrapper.setProps({ modelValue: ['none'] });
        await flush();
        expect(wrapper.find('[data-slot="other-input"]').exists()).toBe(false);

        await wrapper.get('#fb-cb-ext-opt-gluten_free').trigger('click');
        await flush();
        expect(wrapper.emitted('update:modelValue')?.[3]).toEqual([['gluten_free']]);
        expect(liveRegion.text()).toBe('Gluten-free selected; cleared None.');

        // Select all skips exclusive option and clears any selected exclusive option
        await wrapper.setProps({ modelValue: ['none'] });
        await flush();
        const selectAllBtn = wrapper
            .findAll('button')
            .find((btn) => btn.text() === 'Select all');
        expect(selectAllBtn).toBeDefined();
        await selectAllBtn?.trigger('click');
        await flush();
        expect(wrapper.emitted('update:modelValue')?.[4]).toEqual([
            ['vegan', 'gluten_free', { value: DEFAULT_OTHER_SENTINEL, other: '' }],
        ]);
        expect(liveRegion.text()).toBe('Cleared None.');
    });

    it('supports MultiSelectField allowOther, exclusiveOptions clearing both directions, polite status, and maxSelected bypass for exclusive option', async () => {
        const wrapper = track(
            mount(MultiSelectField, {
                attachTo: document.body,
                props: {
                    field: makeField({
                        component: 'multi-select',
                        name: 'topics',
                        path: 'topics',
                        label: 'Topics',
                        options: [
                            { value: 'a', label: 'Alpha' },
                            { value: 'b', label: 'Beta' },
                            { value: 'none', label: 'None' },
                        ],
                        props: {
                            allowOther: true,
                            exclusiveOptions: ['none'],
                            searchable: false,
                            maxSelected: 2,
                        },
                    }),
                    modelValue: ['a', 'b'],
                    id: 'fb-ms-ext',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const liveRegion = wrapper.get(
            'span.sr-only[data-slot="exclusive-status"][role="status"][aria-live="polite"][aria-atomic="true"]',
        );
        const otherStatus = wrapper.get(
            'span.sr-only[data-slot="other-status"][role="status"][aria-live="polite"][aria-atomic="true"]',
        );
        expect(liveRegion.text()).toBe('');
        expect(otherStatus.text()).toBe('');

        // Open popover; exclusive 'None' must remain enabled even though maxSelected=2 is full
        await wrapper.get('#fb-ms-ext').trigger('click');
        await vi.waitFor(
            () => {
                expect(document.body.querySelectorAll('[role="option"]').length).toBeGreaterThan(0);
            },
            { timeout: 3000 },
        );

        const options = Array.from(
            document.body.querySelectorAll<HTMLButtonElement>('[role="option"]'),
        );
        const noneOption = options.find((opt) => opt.textContent?.includes('None'));
        expect(noneOption).toBeDefined();
        expect(noneOption?.disabled).toBe(false);

        noneOption?.click();
        await flush();
        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([['none']]);
        expect(liveRegion.text()).toBe('None selected; cleared Alpha, Beta.');

        // Selecting Other clears exclusive 'None' and reveals labeled input outside popover
        await wrapper.setProps({ modelValue: ['none'] });
        await flush();
        const otherOption = Array.from(
            document.body.querySelectorAll<HTMLButtonElement>('[role="option"]'),
        ).find((opt) => opt.textContent?.includes('Other'));
        expect(otherOption).toBeDefined();
        otherOption?.click();
        await flush();
        expect(wrapper.emitted('update:modelValue')?.[1]).toEqual([
            [{ value: DEFAULT_OTHER_SENTINEL, other: '' }],
        ]);
        expect(liveRegion.text()).toBe('Other selected; cleared None.');

        await wrapper.setProps({
            modelValue: [{ value: DEFAULT_OTHER_SENTINEL, other: '' }],
        });
        await flush();
        expect(otherStatus.text()).toBe('Specify Other input is now available below.');

        const otherInput = wrapper.get('input#fb-ms-ext-other[data-slot="other-input"]');
        await otherInput.setValue('GraphQL');
        expect(wrapper.emitted('update:modelValue')?.[2]).toEqual([
            [{ value: DEFAULT_OTHER_SENTINEL, other: 'GraphQL' }],
        ]);

        // Chip label displays custom text and remove button clears the Other entry
        await wrapper.setProps({
            modelValue: [{ value: DEFAULT_OTHER_SENTINEL, other: 'GraphQL' }],
        });
        await flush();
        const removeBtn = wrapper.get('button[aria-label="Remove Other: GraphQL"]');
        await removeBtn.trigger('click');
        await flush();
        expect(wrapper.emitted('update:modelValue')?.[3]).toEqual([[]]);
    });

    function makeRemoteConfig(overrides: Partial<RemoteOptionsConfig> = {}): RemoteOptionsConfig {
        return {
            endpoint: '/_form-builder/demo/fields/choice/options',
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
            ...overrides,
        };
    }

    function stubRemoteOptionsFetch(data: OptionItem[]) {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(
            async () =>
                new Response(
                    JSON.stringify({
                        data,
                        meta: {
                            current_page: 1,
                            per_page: 20,
                            has_more: false,
                            total: data.length,
                        },
                    }),
                    {
                        status: 200,
                        headers: { 'Content-Type': 'application/json' },
                    },
                ),
        );
        vi.stubGlobal('fetch', fetchMock);
        return fetchMock;
    }

    it('renders allowOther at the bottom of remote SelectField and does not pin sentinel to index 0', async () => {
        stubRemoteOptionsFetch([
            { value: 'de', label: 'Germany' },
            { value: 'fr', label: 'France' },
        ]);

        const model = ref<string | number | OtherOptionValue | null>(null);
        const Host = defineComponent({
            setup() {
                return () =>
                    h(SelectField, {
                        field: makeField({
                            component: 'select',
                            props: { allowOther: true, clearable: true },
                            options: [],
                            remote: makeRemoteConfig({ searchable: false }),
                        }),
                        modelValue: model.value,
                        'onUpdate:modelValue': (val) => {
                            model.value = val;
                        },
                        id: 'fb-remote-select-other',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    });
            },
        });

        const wrapper = track(mount(Host, { attachTo: document.body }));

        await wrapper.get('#fb-remote-select-other').trigger('click');
        await vi.waitFor(
            () => {
                expect(document.body.querySelectorAll('[role="option"]').length).toBe(3);
            },
            { timeout: 3000 },
        );

        let opts = Array.from(
            document.body.querySelectorAll<HTMLButtonElement>('[role="option"]'),
        );
        expect(opts.map((o) => o.textContent?.trim())).toEqual(['Germany', 'France', 'Other']);

        opts[2]?.click();
        await flush();
        expect(model.value).toEqual({ value: DEFAULT_OTHER_SENTINEL, other: '' });

        // Re-open and confirm Other stays anchored at the bottom (never pinned to index 0)
        await wrapper.get('#fb-remote-select-other').trigger('click');
        await vi.waitFor(
            () => {
                expect(document.body.querySelectorAll('[role="option"]').length).toBe(3);
            },
            { timeout: 3000 },
        );

        opts = Array.from(
            document.body.querySelectorAll<HTMLButtonElement>('[role="option"]'),
        );
        expect(opts.map((o) => o.textContent?.trim())).toEqual(['Germany', 'France', 'Other']);
    });

    it('renders allowOther at the bottom of remote MultiSelectField and pins only non-sentinel options', async () => {
        stubRemoteOptionsFetch([
            { value: 'de', label: 'Germany' },
            { value: 'fr', label: 'France' },
        ]);

        const model = ref<Array<string | number | OtherOptionValue>>([]);
        const Host = defineComponent({
            setup() {
                return () =>
                    h(MultiSelectField, {
                        field: makeField({
                            component: 'multi-select',
                            props: { allowOther: true, searchable: false },
                            options: [],
                            remote: makeRemoteConfig({ searchable: false }),
                        }),
                        modelValue: model.value,
                        'onUpdate:modelValue': (val) => {
                            model.value = val;
                        },
                        id: 'fb-remote-ms-other',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    });
            },
        });

        const wrapper = track(mount(Host, { attachTo: document.body }));

        await wrapper.get('#fb-remote-ms-other').trigger('click');
        await vi.waitFor(
            () => {
                expect(document.body.querySelectorAll('[role="option"]').length).toBe(3);
            },
            { timeout: 3000 },
        );

        let opts = Array.from(
            document.body.querySelectorAll<HTMLButtonElement>('[role="option"]'),
        );
        expect(opts.map((o) => o.textContent?.trim())).toEqual(['Germany', 'France', 'Other']);

        // Selecting France pins France to index 0; selecting Other leaves Other at index 2
        opts[1]?.click();
        await flush();
        opts = Array.from(
            document.body.querySelectorAll<HTMLButtonElement>('[role="option"]'),
        );
        opts[2]?.click();
        await flush();

        expect(model.value).toEqual(['fr', { value: DEFAULT_OTHER_SENTINEL, other: '' }]);
        opts = Array.from(
            document.body.querySelectorAll<HTMLButtonElement>('[role="option"]'),
        );
        expect(opts.map((o) => o.textContent?.trim())).toEqual(['France', 'Germany', 'Other']);
    });

    it('keeps Other anchored at the bottom on remote RadioGroupField and CheckboxGroupField', async () => {
        stubRemoteOptionsFetch([
            { value: 'a', label: 'Alpha' },
            { value: 'b', label: 'Beta' },
        ]);

        const radioModel = ref<string | number | OtherOptionValue | null>(null);
        const radioHost = defineComponent({
            setup() {
                return () =>
                    h(RadioGroupField, {
                        field: makeField({
                            component: 'radio-group',
                            name: 'remote_radio',
                            path: 'remote_radio',
                            options: [],
                            props: { allowOther: true },
                            remote: makeRemoteConfig({ searchable: false }),
                        }),
                        modelValue: radioModel.value,
                        'onUpdate:modelValue': (val) => {
                            radioModel.value = val;
                        },
                        id: 'fb-remote-radio-other',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    });
            },
        });
        const radioWrapper = track(mount(radioHost, { attachTo: document.body }));
        await vi.waitFor(() => {
            expect(radioWrapper.findAll('button[role="radio"]').length).toBe(3);
        });
        await radioWrapper.findAll('button[role="radio"]')[2]?.trigger('click');
        await flush();
        expect(radioModel.value).toEqual({ value: DEFAULT_OTHER_SENTINEL, other: '' });
        expect(radioWrapper.findAll('label').slice(0, 3).map((l) => l.text().trim())).toEqual([
            'Alpha',
            'Beta',
            'Other',
        ]);

        const cbModel = ref<Array<string | number | OtherOptionValue>>([]);
        const cbHost = defineComponent({
            setup() {
                return () =>
                    h(CheckboxGroupField, {
                        field: makeField({
                            component: 'checkbox-group',
                            name: 'remote_cb',
                            path: 'remote_cb',
                            options: [],
                            props: { allowOther: true },
                            remote: makeRemoteConfig({ searchable: false }),
                        }),
                        modelValue: cbModel.value,
                        'onUpdate:modelValue': (val) => {
                            cbModel.value = val;
                        },
                        id: 'fb-remote-cb-other',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    });
            },
        });
        const cbWrapper = track(mount(cbHost, { attachTo: document.body }));
        await vi.waitFor(() => {
            expect(cbWrapper.findAll('button[role="checkbox"]').length).toBe(3);
        });
        await cbWrapper.findAll('button[role="checkbox"]')[1]?.trigger('click');
        await flush();
        await cbWrapper.findAll('button[role="checkbox"]')[2]?.trigger('click');
        await flush();
        expect(cbModel.value).toEqual(['b', { value: DEFAULT_OTHER_SENTINEL, other: '' }]);
        expect(cbWrapper.findAll('label').slice(0, 3).map((l) => l.text().trim())).toEqual([
            'Beta',
            'Alpha',
            'Other',
        ]);
    });

    it.each([
        'select',
        'multi-select',
        'radio-group',
        'checkbox-group',
    ] as const)(
        'keeps readonly other-input focusable while blocking mutations on %s',
        async (component) => {
            const singleValue: OtherOptionValue = {
                value: DEFAULT_OTHER_SENTINEL,
                other: 'Locked',
            };
            const baseProps = {
                id: `fb-ro-${component}`,
                errors: [] as string[],
                disabled: false,
                readonly: true,
                required: false,
                loading: false,
            };
            const wrapper = track(
                component === 'select'
                    ? mount(SelectField, {
                          attachTo: document.body,
                          props: {
                              ...baseProps,
                              field: makeField({ component, props: { allowOther: true } }),
                              modelValue: singleValue,
                          },
                      })
                    : component === 'radio-group'
                      ? mount(RadioGroupField, {
                            attachTo: document.body,
                            props: {
                                ...baseProps,
                                field: makeField({ component, props: { allowOther: true } }),
                                modelValue: singleValue,
                            },
                        })
                      : component === 'multi-select'
                        ? mount(MultiSelectField, {
                              attachTo: document.body,
                              props: {
                                  ...baseProps,
                                  field: makeField({ component, props: { allowOther: true } }),
                                  modelValue: [singleValue],
                              },
                          })
                        : mount(CheckboxGroupField, {
                              attachTo: document.body,
                              props: {
                                  ...baseProps,
                                  field: makeField({ component, props: { allowOther: true } }),
                                  modelValue: [singleValue],
                              },
                          }),
            );

            const input = wrapper.get<HTMLInputElement>('[data-slot="other-input"]');
            expect(input.element.disabled).toBe(false);
            expect(input.element.readOnly).toBe(true);

            input.element.focus();
            expect(document.activeElement).toBe(input.element);

            await input.setValue('Attempted edit');
            expect(wrapper.emitted('update:modelValue')).toBeUndefined();
        },
    );

    it('restores focus on MultiSelectField chip removal and Clear button', async () => {
        const model = ref<Array<string | number | OtherOptionValue>>(['a', 'b', 'c']);
        const Host = defineComponent({
            setup() {
                return () =>
                    h(MultiSelectField, {
                        field: makeField({
                            component: 'multi-select',
                            options: [
                                { value: 'a', label: 'Alpha' },
                                { value: 'b', label: 'Beta' },
                                { value: 'c', label: 'Gamma' },
                            ],
                            props: { searchable: false, clearable: true },
                        }),
                        modelValue: model.value,
                        'onUpdate:modelValue': (val) => {
                            model.value = val;
                        },
                        id: 'fb-ms-chip-focus',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    });
            },
        });
        const wrapper = track(mount(Host, { attachTo: document.body }));

        // Removing middle chip ('Beta', index 1) focuses 'Gamma' (new index 1)
        await wrapper.get('button[aria-label="Remove Beta"]').trigger('click');
        await flush();
        expect(document.activeElement?.getAttribute('aria-label')).toBe('Remove Gamma');

        // Removing trailing chip ('Gamma', index 1) focuses 'Alpha' (index 0)
        await wrapper.get('button[aria-label="Remove Gamma"]').trigger('click');
        await flush();
        expect(document.activeElement?.getAttribute('aria-label')).toBe('Remove Alpha');

        // Removing last remaining chip focuses trigger button
        await wrapper.get('button[aria-label="Remove Alpha"]').trigger('click');
        await flush();
        expect(document.activeElement).toBe(wrapper.get('#fb-ms-chip-focus').element);

        // Non-searchable Clear restores focus to the active option inside listbox
        model.value = ['a', 'b'];
        await flush();
        await wrapper.get('#fb-ms-chip-focus').trigger('click');
        await vi.waitFor(() => {
            expect(document.body.querySelectorAll('[role="option"]').length).toBe(3);
        });
        const clearBtn = Array.from(document.body.querySelectorAll<HTMLButtonElement>('button')).find(
            (btn) => btn.textContent?.trim() === 'Clear',
        );
        expect(clearBtn).toBeDefined();
        clearBtn?.click();
        await flush();
        expect(document.activeElement?.getAttribute('role')).toBe('option');

        // Searchable Clear restores focus to the search input
        const searchableModel = ref<Array<string | number | OtherOptionValue>>(['a']);
        const SearchHost = defineComponent({
            setup() {
                return () =>
                    h(MultiSelectField, {
                        field: makeField({
                            component: 'multi-select',
                            options: [
                                { value: 'a', label: 'Alpha' },
                                { value: 'b', label: 'Beta' },
                            ],
                            props: { searchable: true, clearable: true },
                        }),
                        modelValue: searchableModel.value,
                        'onUpdate:modelValue': (val) => {
                            searchableModel.value = val;
                        },
                        id: 'fb-ms-search-clear-focus',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    });
            },
        });
        const searchWrapper = track(mount(SearchHost, { attachTo: document.body }));
        await searchWrapper.get('#fb-ms-search-clear-focus').trigger('click');
        await vi.waitFor(() => {
            expect(document.body.querySelector('input[type="search"]')).not.toBeNull();
        });
        const searchClearBtn = Array.from(
            document.body.querySelectorAll<HTMLButtonElement>('button'),
        ).find((btn) => btn.textContent?.trim() === 'Clear');
        expect(searchClearBtn).toBeDefined();
        searchClearBtn?.click();
        await flush();
        expect(document.activeElement).toBe(document.body.querySelector('input[type="search"]'));
    });

    it('restores trigger focus when clearing SelectField', async () => {
        const wrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeField({
                        component: 'select',
                        props: { clearable: true },
                    }),
                    modelValue: 'alpha',
                    id: 'fb-select-clear-focus',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        await wrapper.get('button[aria-label="Clear selection"]').trigger('click');
        await flush();
        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([null]);
        expect(document.activeElement).toBe(wrapper.get('#fb-select-clear-focus').element);
    });

    it('hands off focus to other-input on close in SelectField and keeps native select focus with polite announcement', async () => {
        // Reka Select mode
        const selectModel = ref<string | number | OtherOptionValue | null>(null);
        const SelectHost = defineComponent({
            setup() {
                return () =>
                    h(SelectField, {
                        field: makeField({
                            component: 'select',
                            props: { allowOther: true },
                        }),
                        modelValue: selectModel.value,
                        'onUpdate:modelValue': (val) => {
                            selectModel.value = val;
                        },
                        id: 'fb-select-handoff',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    });
            },
        });
        const selectWrapper = track(mount(SelectHost, { attachTo: document.body }));
        selectWrapper
            .findComponent({ name: 'SelectRoot' })
            .vm.$emit('update:modelValue', DEFAULT_OTHER_SENTINEL);
        await flush();

        const selectCloseEvent = new Event('closeAutoFocus', { cancelable: true });
        selectWrapper
            .findComponent({ name: 'SelectContent' })
            .vm.$emit('closeAutoFocus', selectCloseEvent);
        await flush();
        expect(selectCloseEvent.defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(
            selectWrapper.get('input#fb-select-handoff-other').element,
        );

        // Popover mode (non-searchable)
        const popoverModel = ref<string | number | OtherOptionValue | null>(null);
        const PopoverHost = defineComponent({
            setup() {
                return () =>
                    h(SelectField, {
                        field: makeField({
                            component: 'select',
                            props: { allowOther: true, searchable: false },
                            options: [],
                            remote: makeRemoteConfig({ searchable: false }),
                        }),
                        modelValue: popoverModel.value,
                        'onUpdate:modelValue': (val) => {
                            popoverModel.value = val;
                        },
                        id: 'fb-popover-select-handoff',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    });
            },
        });
        stubRemoteOptionsFetch([{ value: 'de', label: 'Germany' }]);
        const popoverWrapper = track(mount(PopoverHost, { attachTo: document.body }));
        await popoverWrapper.get('#fb-popover-select-handoff').trigger('click');
        await vi.waitFor(() => {
            expect(document.body.querySelectorAll('[role="option"]').length).toBe(2);
        });
        const otherBtn = Array.from(
            document.body.querySelectorAll<HTMLButtonElement>('[role="option"]'),
        ).find((opt) => opt.textContent?.includes('Other'));
        otherBtn?.click();
        await flush();

        // Popover closes automatically on option select and Reka UI emits real closeAutoFocus
        await vi.waitFor(() => {
            expect(document.activeElement).toBe(
                popoverWrapper.get('input#fb-popover-select-handoff-other').element,
            );
        });

        // Native select keeps focus on <select> and announces politely
        const nativeModel = ref<string | number | OtherOptionValue | null>(null);
        const NativeHost = defineComponent({
            setup() {
                return () =>
                    h(SelectField, {
                        field: makeField({
                            component: 'select',
                            props: { native: true, allowOther: true },
                        }),
                        modelValue: nativeModel.value,
                        'onUpdate:modelValue': (val) => {
                            nativeModel.value = val;
                        },
                        id: 'fb-native-select-announce',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    });
            },
        });
        const nativeWrapper = track(mount(NativeHost, { attachTo: document.body }));
        const nativeSelect = nativeWrapper.get<HTMLSelectElement>('select#fb-native-select-announce');
        nativeSelect.element.focus();
        await nativeSelect.setValue(DEFAULT_OTHER_SENTINEL);
        await flush();

        expect(document.activeElement).toBe(nativeSelect.element);
        expect(
            nativeWrapper
                .get('span.sr-only[data-slot="other-status"][role="status"][aria-live="polite"]')
                .text(),
        ).toBe('Specify Other input is now available below.');
    });

    it('announces Other reveal politely and hands off focus on close in MultiSelectField without exclusiveOptions', async () => {
        const model = ref<Array<string | number | OtherOptionValue>>([]);
        const Host = defineComponent({
            setup() {
                return () =>
                    h(MultiSelectField, {
                        field: makeField({
                            component: 'multi-select',
                            options: [
                                { value: 'a', label: 'Alpha' },
                                { value: 'b', label: 'Beta' },
                            ],
                            props: { allowOther: true, searchable: false },
                        }),
                        modelValue: model.value,
                        'onUpdate:modelValue': (val) => {
                            model.value = val;
                        },
                        id: 'fb-ms-other-handoff',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    });
            },
        });
        const wrapper = track(mount(Host, { attachTo: document.body }));
        expect(wrapper.find('[data-slot="exclusive-status"]').exists()).toBe(false);
        const otherStatus = wrapper.get(
            'span.sr-only[data-slot="other-status"][role="status"][aria-live="polite"][aria-atomic="true"]',
        );

        await wrapper.get('#fb-ms-other-handoff').trigger('click');
        await vi.waitFor(() => {
            expect(document.body.querySelectorAll('[role="option"]').length).toBe(3);
        });

        const getOtherOption = () =>
            Array.from(document.body.querySelectorAll<HTMLButtonElement>('[role="option"]')).find(
                (opt) => opt.textContent?.includes('Other'),
            );
        getOtherOption()?.click();
        await flush();
        expect(otherStatus.text()).toBe('Specify Other input is now available below.');

        // Closing right after choosing Other with empty otherText focuses other-input
        const closeEvent = new Event('closeAutoFocus', { cancelable: true });
        wrapper.findComponent({ name: 'PopoverContent' }).vm.$emit('closeAutoFocus', closeEvent);
        await flush();
        expect(closeEvent.defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(
            wrapper.get('input#fb-ms-other-handoff-other').element,
        );

        // Selecting another option after Other does not hijack focus on close
        model.value = [];
        await flush();
        await wrapper.get('#fb-ms-other-handoff').trigger('click');
        await vi.waitFor(() => {
            expect(document.body.querySelectorAll('[role="option"]').length).toBe(3);
        });
        getOtherOption()?.click();
        await flush();
        const alphaOption = Array.from(
            document.body.querySelectorAll<HTMLButtonElement>('[role="option"]'),
        ).find((opt) => opt.textContent?.includes('Alpha'));
        alphaOption?.click();
        await flush();

        const secondCloseEvent = new Event('closeAutoFocus', { cancelable: true });
        wrapper
            .findComponent({ name: 'PopoverContent' })
            .vm.$emit('closeAutoFocus', secondCloseEvent);
        await flush();
        expect(secondCloseEvent.defaultPrevented).toBe(false);
    });
});

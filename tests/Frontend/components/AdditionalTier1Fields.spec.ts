import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive, ref, shallowRef } from 'vue';
import FormClientOnly from '@/components/core/FormClientOnly.vue';
import DurationField from '@/components/fields/DurationField.vue';
import MonthPickerField from '@/components/fields/MonthPickerField.vue';
import MorphToSelectField from '@/components/fields/MorphToSelectField.vue';
import TreeSelectField from '@/components/fields/TreeSelectField.vue';
import UnitNumberField from '@/components/fields/UnitNumberField.vue';
import YearPickerField from '@/components/fields/YearPickerField.vue';
import WeekPickerField from '@/components/fields/WeekPickerField.vue';
import { FORM_RUNTIME_KEY } from '@/composables/context';
import { useTreeOptions } from '@/composables/useTreeOptions';
import { useMorphToSelect } from '@/composables/useMorphToSelect';
import {
    buildCalendarWeeksForMonth,
    durationToSeconds,
    formatDurationDisplay,
    formatIsoDuration,
    getCurrentMonthString,
    getIsoWeekFromDate,
    isValidIsoWeek,
    normalizeDurationWire,
    parseIsoDuration,
} from '@/engine/calendarUnits';
import {
    convertUnitByKey,
    getRegistryDimensions,
    getUnitDefinition,
    parseLocaleDecimal,
    toCanonicalUnitValue,
    toPlainDotDecimal,
} from '@/engine/units';
import { CONTEXT_TOKEN_HEADER } from '@/engine/http';
import type {
    DurationUnit,
    MorphToValue,
    TreeOptionItem,
    UnitNumberWire,
} from '@/types/fields-additional';
import type { FieldSchema, FormBuilderRuntime, FormSchema } from '@/types';

const mountedWrappers: Array<{ unmount: () => void }> = [];

function trackWrapper<T extends { unmount: () => void }>(wrapper: T): T {
    mountedWrappers.push(wrapper);
    return wrapper;
}

afterEach(() => {
    while (mountedWrappers.length > 0) {
        mountedWrappers.pop()?.unmount();
    }
    document.body.innerHTML = '';
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

const InlinePortalStub = defineComponent({
    name: 'InlinePortalStub',
    setup(_props, { slots }) {
        return () => slots.default?.() ?? null;
    },
});

const portalStubs = {
    PopoverPortal: InlinePortalStub,
    SelectPortal: InlinePortalStub,
    ComboboxPortal: InlinePortalStub,
};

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

function makeMockRuntime(
    options: {
        mode?: FormSchema['mode'];
        contextToken?: string;
        values?: Record<string, unknown>;
    } = {},
): { runtime: FormBuilderRuntime; emitEvent: ReturnType<typeof vi.fn> } {
    const emitEvent = vi.fn();
    const values = reactive<Record<string, unknown>>(options.values ?? {});
    const schemaRef = ref<FormSchema>({
        id: 'test-form',
        version: 1,
        contextToken: options.contextToken ?? 'tok_test_e07',
        errorBag: 'test',
        mode: options.mode ?? 'single_page',
        endpoint: { url: '/submit', method: 'POST' },
        ui: {
            theme: 'default',
            density: 'comfortable',
            columns: 12,
            gap: 4,
            labelPosition: 'top',
            showProgress: false,
            dirtyGuard: false,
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
            debounceMs: 300,
        },
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 500,
            endpoint: null,
            ttlHours: 24,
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
    });

    const runtime = {
        schema: schemaRef,
        contextToken: shallowRef(options.contextToken ?? 'tok_test_e07'),
        values,
        getFieldState: (field: FieldSchema) => ({
            visible: true,
            disabled: field.disabled,
            readonly: field.readonly,
            required: field.required,
            fetchAllowed: true,
            label: field.label,
            placeholder: field.placeholder,
            hint: field.hint,
            tooltip: field.tooltip,
            prefix: field.prefix,
            suffix: field.suffix,
            icon: field.icon,
            options: field.options,
            wrapperClass: field.wrapperClass,
            inputClass: field.inputClass,
        }),
        getValue: (path: string) => values[path],
        setValue: (path: string, value: unknown) => {
            values[path] = value;
        },
        interpolate: (text: string) => text,
        getWarnings: () => [],
        getPositiveFeedback: () => null,
        getInfoFeedback: () => null,
        getActionableErrors: () => [],
        isTouchedByUser: () => false,
        emitEvent,
    } as unknown as FormBuilderRuntime;

    return { runtime, emitEvent };
}

function makeJsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'content-type': 'application/json' },
    });
}

describe('units engine', () => {
    it('loads all 8 canonical dimensions from resources/units/units.json', () => {
        expect([...getRegistryDimensions()].sort()).toEqual([
            'area',
            'data',
            'length',
            'mass',
            'speed',
            'temperature',
            'time',
            'volume',
        ]);
    });

    it('converts across dimensions including temperature offsets within 1e-9', () => {
        const len = convertUnitByKey(12, 'in', 'cm');
        expect(len.ok).toBe(true);
        if (len.ok) expect(len.value).toBeCloseTo(30.48, 9);

        const canonicalMm = toCanonicalUnitValue(
            '12',
            getUnitDefinition('in')!,
            getUnitDefinition('mm')!,
            0,
        );
        expect(canonicalMm.ok).toBe(true);
        if (canonicalMm.ok) expect(canonicalMm.value).toBe(305);

        const cToK = convertUnitByKey(0, 'C', 'K');
        expect(cToK.ok).toBe(true);
        if (cToK.ok) expect(cToK.value).toBeCloseTo(273.15, 9);

        const fToC = convertUnitByKey(32, 'F', 'C');
        expect(fToC.ok).toBe(true);
        if (fToC.ok) expect(fToC.value).toBeCloseTo(0, 9);

        const boiling = convertUnitByKey(100, 'C', 'F');
        expect(boiling.ok).toBe(true);
        if (boiling.ok) expect(boiling.value).toBeCloseTo(212, 9);

        const minus40 = convertUnitByKey(-40, 'C', 'F');
        expect(minus40.ok).toBe(true);
        if (minus40.ok) expect(minus40.value).toBeCloseTo(-40, 9);

        const mass = convertUnitByKey(1, 'lb', 'kg');
        expect(mass.ok).toBe(true);
        if (mass.ok) expect(mass.value).toBeCloseTo(0.45359237, 9);

        const speed = convertUnitByKey(36, 'km/h', 'm/s');
        expect(speed.ok).toBe(true);
        if (speed.ok) expect(speed.value).toBeCloseTo(10, 9);

        const data = convertUnitByKey(1, 'KiB', 'B');
        expect(data.ok).toBe(true);
        if (data.ok) expect(data.value).toBe(1024);

        const area = convertUnitByKey(1, 'ha', 'm2');
        expect(area.ok).toBe(true);
        if (area.ok) expect(area.value).toBe(10000);

        const vol = convertUnitByKey(1, 'l', 'ml');
        expect(vol.ok).toBe(true);
        if (vol.ok) expect(vol.value).toBe(1000);

        const time = convertUnitByKey(2, 'h', 's');
        expect(time.ok).toBe(true);
        if (time.ok) expect(time.value).toBe(7200);
    });

    it('rejects temperatures below absolute zero', () => {
        expect(convertUnitByKey(-1, 'K', 'C')).toEqual({
            ok: false,
            reason: 'below_absolute_zero',
        });
        expect(convertUnitByKey(-273.16, 'C', 'K')).toEqual({
            ok: false,
            reason: 'below_absolute_zero',
        });
        expect(convertUnitByKey(-273.15, 'C', 'K').ok).toBe(true);
    });

    it('parses locale decimals and formats plain dot-decimal strings without exponent', () => {
        expect(parseLocaleDecimal('30,48', 'de-DE')).toBe('30.48');
        expect(parseLocaleDecimal('1.234,56', 'de-DE')).toBe('1234.56');
        expect(parseLocaleDecimal('1.234', 'de-DE')).toBe('1234');
        expect(parseLocaleDecimal('12.5', 'de-DE')).toBe('12.5');
        expect(parseLocaleDecimal('1,234.56', 'en-GB')).toBe('1234.56');
        expect(parseLocaleDecimal('invalid', 'en-GB')).toBeNull();
        expect(toPlainDotDecimal(6.21371192e-7)).toBe('0.000000621371192');
        expect(toPlainDotDecimal(-0)).toBe('0');
    });
});

describe('calendarUnits engine', () => {
    it('validates ISO weeks including week-53 boundaries', () => {
        expect(isValidIsoWeek('2026-W53')).toBe(true);
        expect(isValidIsoWeek('2027-W53')).toBe(false);
        expect(getIsoWeekFromDate(2026, 12, 31).weekString).toBe('2026-W53');
        expect(getIsoWeekFromDate(2027, 1, 1).weekString).toBe('2026-W53');
    });

    it('parses, normalizes, and converts ISO durations', () => {
        expect(parseIsoDuration('P1DT2H30M')).toEqual({ days: 1, hours: 2, minutes: 30 });
        expect(formatIsoDuration({ hours: 1, minutes: 30 })).toBe('PT1H30M');
        expect(durationToSeconds({ hours: 1, minutes: 30 })).toBe(5400);
        expect(normalizeDurationWire({ minutes: 90 }, ['hours', 'minutes'])).toEqual({
            hours: 1,
            minutes: 30,
        });
        expect(formatDurationDisplay({ days: 1, hours: 2 }, { locale: 'en-GB' })).toMatch(
            /1 day.*2 hours/,
        );
    });

    it('preserves ISO week identities when firstDayOfWeek changes', () => {
        const rows = buildCalendarWeeksForMonth(2027, 2, 0);
        const jan31 = rows.flatMap((row) => row.days).find((day) => day.isoDate === '2027-01-31');
        const feb01 = rows.flatMap((row) => row.days).find((day) => day.isoDate === '2027-02-01');
        expect(jan31?.isoWeekString).toBe('2027-W04');
        expect(feb01?.isoWeekString).toBe('2027-W05');
    });
});

describe('FormClientOnly', () => {
    it('renders loading skeleton initially and mounts default slot onMounted', async () => {
        const wrapper = trackWrapper(
            mount(FormClientOnly, {
                props: { height: 120, loadingLabel: 'Loading map' },
                slots: {
                    default: () => h('div', { 'data-testid': 'interactive' }, 'Mounted'),
                },
            }),
        );
        await flushPromises();
        expect(wrapper.find('[data-testid="interactive"]').text()).toBe('Mounted');
        expect(wrapper.find('[data-state="loading"]').exists()).toBe(false);
    });
});

describe('TreeSelectField & useTreeOptions', () => {
    const staticOptions: TreeOptionItem[] = [
        {
            value: 'eu',
            label: 'Europe',
            children: [
                { value: 'uk', label: 'United Kingdom' },
                { value: 'fr', label: 'France' },
            ],
        },
    ];

    it('renders role="tree", aria-multiselectable, and aria-checked="mixed" for partial cascade', async () => {
        const { runtime } = makeMockRuntime();
        const wrapper = trackWrapper(
            mount(TreeSelectField, {
                props: {
                    field: makeField({
                        component: 'tree-select',
                        name: 'regions',
                        path: 'regions',
                        label: 'Regions',
                        options: staticOptions,
                        props: {
                            tree: {
                                multiple: true,
                                cascade: true,
                                selectable: 'any',
                                storeStrategy: 'leaves',
                                lazy: false,
                                expandToLevel: 1,
                                showPath: true,
                            },
                        },
                    }),
                    modelValue: ['uk'],
                    id: 'fb-test-regions',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
                global: {
                    provide: { [FORM_RUNTIME_KEY as symbol]: runtime },
                    stubs: portalStubs,
                },
            }),
        );

        await wrapper.get('button[role="combobox"]').trigger('click');
        await flushPromises();

        const treeRoot = wrapper.find('[role="tree"]');
        expect(treeRoot.exists()).toBe(true);
        expect(treeRoot.attributes('aria-multiselectable')).toBe('true');

        const nodes = wrapper.findAll('[data-slot="tree-node"]');
        expect(nodes[0]?.attributes('aria-checked')).toBe('mixed');
        expect(nodes[1]?.attributes('aria-checked')).toBe('true');
        expect(nodes[2]?.attributes('aria-checked')).toBe('false');
    });

    it('caches lazy children per parent + dependencyHash and clears cache on dependency change', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async (_url, init) => {
            const payload = JSON.parse(String(init?.body ?? '{}')) as {
                mode?: string;
                parent?: string | null;
            };
            const headers = new Headers(init?.headers);
            expect(headers.get(CONTEXT_TOKEN_HEADER)).toBe('tok_tree');

            if (payload.parent === null) {
                return makeJsonResponse({
                    data: [{ value: 'eu', label: 'Europe', hasChildren: true }],
                    meta: { current_page: 1, per_page: 20, has_more: false, total: 1 },
                });
            }
            return makeJsonResponse({
                data: [
                    { value: 'uk', label: 'United Kingdom', hasChildren: false },
                    { value: 'fr', label: 'France', hasChildren: false },
                ],
                meta: { current_page: 1, per_page: 20, has_more: false, total: 2 },
            });
        });
        vi.stubGlobal('fetch', fetchMock);

        const state = reactive<Record<string, unknown>>({ tenant: 'a' });
        let composable!: ReturnType<typeof useTreeOptions>;

        trackWrapper(
            mount(
                defineComponent({
                    setup() {
                        composable = useTreeOptions({
                            path: 'regions',
                            endpoint: '/forms/demo/fields/regions/options',
                            contextToken: 'tok_tree',
                            state,
                            dependsOn: ['tenant'],
                            lazy: true,
                            multiple: true,
                            cascade: true,
                            storeStrategy: 'ancestors',
                            currentValue: [],
                        });
                        return () => h('div');
                    },
                }),
            ),
        );

        await composable.loadRoots();
        await composable.expand('eu');
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(composable.announcement.value).toBe('Loading children of Europe');

        composable.collapse('eu');
        await composable.expand('eu');
        expect(fetchMock).toHaveBeenCalledTimes(2);

        state.tenant = 'b';
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(3);
    });

    it('marks branch checkboxes aria-disabled in leaf_only mode while staying expandable', async () => {
        const { runtime } = makeMockRuntime();
        const wrapper = trackWrapper(
            mount(TreeSelectField, {
                props: {
                    field: makeField({
                        component: 'tree-select',
                        name: 'leaf_regions',
                        path: 'leaf_regions',
                        label: 'Leaf regions',
                        options: staticOptions,
                        props: {
                            tree: {
                                multiple: true,
                                cascade: false,
                                selectable: 'leaf_only',
                                storeStrategy: 'all',
                                lazy: false,
                                expandToLevel: 0,
                                showPath: false,
                            },
                        },
                    }),
                    modelValue: [],
                    id: 'fb-test-leaf-regions',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
                global: {
                    provide: { [FORM_RUNTIME_KEY as symbol]: runtime },
                    stubs: portalStubs,
                },
            }),
        );

        await wrapper.get('button[role="combobox"]').trigger('click');
        await flushPromises();

        expect(wrapper.get('[data-slot="tree-checkbox"]').attributes('aria-disabled')).toBe('true');
        const europeNode = wrapper.get('[data-slot="tree-node"]');
        expect(europeNode.find('button').exists()).toBe(false);
        await europeNode.get('span[aria-hidden="true"]').trigger('click');
        await flushPromises();
        expect(wrapper.findAll('[data-slot="tree-node"]').length).toBe(3);
    });
});

describe('DurationField', () => {
    it('renders role="group" with numeric inputmode and normalizes on blur', async () => {
        const wrapper = trackWrapper(
            mount(DurationField, {
                props: {
                    field: makeField({
                        component: 'duration',
                        name: 'effort',
                        path: 'effort',
                        label: 'Estimated effort',
                        props: {
                            duration: {
                                units: ['hours', 'minutes'] as DurationUnit[],
                                storeAs: 'seconds',
                                min: null,
                                max: null,
                                steps: {},
                                normalizeOnBlur: true,
                            },
                        },
                    }),
                    modelValue: 'PT90M',
                    id: 'fb-test-effort',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        expect(wrapper.find('[role="group"]').exists()).toBe(true);
        const inputs = wrapper.findAll('input[type="number"]');
        expect(inputs).toHaveLength(2);
        expect(inputs[0]?.attributes('inputmode')).toBe('numeric');
        expect((inputs[0]?.element as HTMLInputElement).value).toBe('1');
        expect((inputs[1]?.element as HTMLInputElement).value).toBe('30');

        await inputs[0]!.setValue('0');
        await inputs[1]!.setValue('90');
        await inputs[1]!.trigger('blur');

        const emissions = wrapper.emitted('update:modelValue') ?? [];
        expect(emissions[emissions.length - 1]).toEqual([{ hours: 1, minutes: 30 }]);
    });
});

describe('MonthPickerField', () => {
    it('renders a 4x3 role="grid" with aria-disabled, aria-pressed, and aria-current', async () => {
        const currentMonth = getCurrentMonthString();
        const currentYear = Number(currentMonth.slice(0, 4));
        const selectedMonth = `${currentYear}-06`;
        const wrapper = trackWrapper(
            mount(MonthPickerField, {
                props: {
                    field: makeField({
                        component: 'month',
                        name: 'start_month',
                        path: 'start_month',
                        label: 'Start month',
                        props: {
                            month: {
                                min: `${currentYear}-03`,
                                max: `${currentYear}-10`,
                                native: false,
                            },
                        },
                    }),
                    modelValue: selectedMonth,
                    id: 'fb-test-start-month',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
                global: { stubs: portalStubs },
            }),
        );

        await wrapper.get('button[aria-haspopup="dialog"]').trigger('click');
        await flushPromises();

        expect(wrapper.findAll('[role="grid"] [role="row"]')).toHaveLength(4);
        expect(wrapper.get(`[data-month="${currentYear}-01"]`).attributes('aria-disabled')).toBe('true');
        expect(wrapper.get(`[data-month="${selectedMonth}"]`).attributes('aria-pressed')).toBe('true');
        expect(wrapper.get(`[data-month="${currentYear}-03"]`).attributes('aria-disabled')).toBeUndefined();
        expect(wrapper.get(`[data-month="${currentMonth}"]`).attributes('aria-current')).toBe('date');
    });

    it('supports native input[type="month"] mode', () => {
        const wrapper = trackWrapper(
            mount(MonthPickerField, {
                props: {
                    field: makeField({
                        component: 'month',
                        name: 'native_month',
                        path: 'native_month',
                        label: 'Native month',
                        props: { month: { min: '2026-01', max: '2026-12', native: true } },
                    }),
                    modelValue: '2026-05',
                    id: 'fb-test-native-month',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );
        expect(wrapper.find('input[type="month"]').exists()).toBe(true);
    });
});

describe('YearPickerField', () => {
    it('filters years by prefix in typeahead combobox', async () => {
        const wrapper = trackWrapper(
            mount(YearPickerField, {
                attachTo: document.body,
                props: {
                    field: makeField({
                        component: 'year',
                        name: 'graduation_year',
                        path: 'graduation_year',
                        label: 'Graduation year',
                        props: { year: { min: 1995, max: 2005, descending: false } },
                    }),
                    modelValue: null,
                    id: 'fb-test-grad-year',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const input = wrapper.get('input');
        await input.setValue('19');
        await flushPromises();
        if (!document.body.querySelector('[role="listbox"]')) {
            await wrapper.get('button[aria-label="Toggle years"]').trigger('click');
            await flushPromises();
        }

        const options = Array.from(document.body.querySelectorAll('[role="option"]'));
        expect(options.length).toBe(5);
        expect(options.map((o) => o.textContent?.trim())).toEqual([
            '1995',
            '1996',
            '1997',
            '1998',
            '1999',
        ]);
    });
});

describe('WeekPickerField', () => {
    it('selects true ISO week regardless of firstDayOfWeek and announces the date range', async () => {
        const wrapper = trackWrapper(
            mount(WeekPickerField, {
                props: {
                    field: makeField({
                        component: 'week',
                        name: 'rota_week',
                        path: 'rota_week',
                        label: 'Rota week',
                        props: {
                            locale: 'en-GB',
                            week: {
                                min: '2027-W01',
                                max: '2027-W52',
                                showDateRange: true,
                                firstDayOfWeek: 0,
                            },
                        },
                    }),
                    modelValue: '2027-W05',
                    id: 'fb-test-rota-week',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
                global: { stubs: portalStubs },
            }),
        );

        await wrapper.get('button[aria-haspopup="dialog"]').trigger('click');
        await flushPromises();

        // Under Sunday-first ordering, 2027-01-31 sits on the Feb 1 row yet belongs to ISO 2027-W04.
        await wrapper.get('button[data-date="2027-01-31"]').trigger('click');
        await flushPromises();

        const emissions = wrapper.emitted('update:modelValue') ?? [];
        expect(emissions[0]).toEqual(['2027-W04']);
        expect(wrapper.find('[aria-live="polite"]').text()).toContain('Week 4');
        expect(wrapper.find('[aria-live="polite"]').text()).toContain('January');
    });
});

describe('UnitNumberField', () => {
    it('converts display on unit switch without cumulative drift and announces politely', async () => {
        const model = ref<UnitNumberWire>({ value: '12', unit: 'in' });
        const wrapper = trackWrapper(
            mount(
                defineComponent({
                    setup() {
                        return () =>
                            h(UnitNumberField, {
                                field: makeField({
                                    component: 'unit-number',
                                    name: 'parcel_length',
                                    path: 'parcel_length',
                                    label: 'Parcel length',
                                    props: {
                                        unitNumber: {
                                            units: [
                                                getUnitDefinition('cm')!,
                                                getUnitDefinition('m')!,
                                                getUnitDefinition('in')!,
                                                getUnitDefinition('ft')!,
                                            ],
                                            storageUnit: getUnitDefinition('mm')!,
                                            displayUnit: 'in',
                                            displayUnitFrom: null,
                                            precision: { cm: 2, m: 2, in: 2, ft: 2 },
                                            storagePrecision: 0,
                                            min: null,
                                            max: null,
                                        },
                                    },
                                }),
                                modelValue: model.value,
                                'onUpdate:modelValue': (next: UnitNumberWire) => {
                                    model.value = next;
                                },
                                id: 'fb-test-parcel-length',
                                errors: [],
                                disabled: false,
                                readonly: false,
                                required: false,
                                loading: false,
                            });
                    },
                }),
                { attachTo: document.body },
            ),
        );

        const input = wrapper.get('input');
        expect((input.element as HTMLInputElement).value).toBe('12');

        const trigger = wrapper.get('[data-slot="unit-select-trigger"]');
        (trigger.element as HTMLElement).focus();
        await trigger.trigger('keydown', { key: 'Enter' });
        await flushPromises();
        const cmOption = Array.from(
            document.body.querySelectorAll<HTMLElement>('[role="option"]'),
        ).find((el) => el.textContent?.includes('cm'));
        expect(cmOption).toBeDefined();
        cmOption!.focus();
        cmOption!.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }),
        );
        await flushPromises();

        expect((input.element as HTMLInputElement).value).toBe('30.48');
        expect(wrapper.find('[aria-live="polite"]').text()).toContain('Converted to 30.48 centimetres');

        // Repeated toggle back to inches returns exact 12 with zero drift.
        (trigger.element as HTMLElement).focus();
        await trigger.trigger('keydown', { key: 'Enter' });
        await flushPromises();
        const inOption = Array.from(
            document.body.querySelectorAll<HTMLElement>('[role="option"]'),
        ).find((el) => el.textContent?.includes('inches'));
        expect(inOption).toBeDefined();
        inOption!.focus();
        inOption!.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }),
        );
        await flushPromises();
        expect((input.element as HTMLInputElement).value).toBe('12');
    });

    it('renders canonical value in title attribute in view mode', () => {
        const { runtime } = makeMockRuntime({ mode: 'view' });
        const wrapper = trackWrapper(
            mount(UnitNumberField, {
                props: {
                    field: makeField({
                        component: 'unit-number',
                        name: 'parcel_length',
                        path: 'parcel_length',
                        label: 'Parcel length',
                        props: {
                            unitNumber: {
                                units: [getUnitDefinition('cm')!, getUnitDefinition('in')!],
                                storageUnit: getUnitDefinition('mm')!,
                                displayUnit: 'cm',
                                displayUnitFrom: null,
                                precision: { cm: 2, in: 2 },
                                storagePrecision: 0,
                                min: null,
                                max: null,
                            },
                        },
                    }),
                    modelValue: 305,
                    id: 'fb-test-parcel-view',
                    errors: [],
                    disabled: false,
                    readonly: true,
                    required: false,
                    loading: false,
                },
                global: {
                    provide: { [FORM_RUNTIME_KEY as symbol]: runtime },
                    stubs: portalStubs,
                },
            }),
        );

        const view = wrapper.get('[data-slot="unit-number-view"]');
        expect(view.attributes('title')).toBe('305 mm');
        expect(view.text()).toContain('30.5 cm');
    });
});

describe('MorphToSelectField & useMorphToSelect', () => {
    it('aborts in-flight fetch, clears record, and sends type param + X-Form-Context-Token', async () => {
        let firstSignal: AbortSignal | undefined;
        const fetchMock = vi.fn<typeof fetch>().mockImplementation((_url, init) => {
            const headers = new Headers(init?.headers);
            expect(headers.get(CONTEXT_TOKEN_HEADER)).toBe('tok_morph');
            const body = JSON.parse(String(init?.body ?? '{}')) as { type?: string };
            if (body.type === 'post') {
                firstSignal = init?.signal ?? undefined;
                return new Promise<Response>(() => {});
            }
            return Promise.resolve(
                makeJsonResponse({
                    data: [{ value: 9, label: 'Intro Video' }],
                    meta: { current_page: 1, per_page: 20, has_more: false, total: 1 },
                }),
            );
        });
        vi.stubGlobal('fetch', fetchMock);

        const model = ref<MorphToValue | null>({ type: 'post', id: 12 });
        let morph!: ReturnType<typeof useMorphToSelect>;
        const onTypeChanged = vi.fn();

        trackWrapper(
            mount(
                defineComponent({
                    setup() {
                        morph = useMorphToSelect({
                            path: 'commentable',
                            types: [
                                { key: 'post', label: 'Post', searchable: true, minChars: 0 },
                                { key: 'video', label: 'Video', searchable: true, minChars: 0 },
                            ],
                            endpoint: '/forms/demo/fields/commentable/options',
                            contextToken: 'tok_morph',
                            modelValue: () => model.value,
                            onUpdateModelValue: (next) => {
                                model.value = next;
                            },
                            onTypeChanged,
                        });
                        return () => h('div');
                    },
                }),
            ),
        );

        const pendingPost = morph.fetchRecords();
        morph.selectType('video');
        await flushPromises();
        void pendingPost;

        expect(firstSignal?.aborted).toBe(true);
        expect(model.value).toBeNull();
        expect(onTypeChanged).toHaveBeenCalledWith('video');
        expect(morph.optionsWithPinned.value).toEqual([{ value: 9, label: 'Intro Video' }]);
    });

    it('renders fieldset/legend, disables record combobox until type chosen, and keeps focus on segmented-control type switch', async () => {
        const { runtime } = makeMockRuntime({ contextToken: 'tok_morph_ui' });
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>().mockResolvedValue(
                makeJsonResponse({
                    data: [{ value: 1, label: 'Hello World' }],
                    meta: { current_page: 1, per_page: 20, has_more: false, total: 1 },
                }),
            ),
        );

        const wrapper = trackWrapper(
            mount(MorphToSelectField, {
                attachTo: document.body,
                props: {
                    field: makeField({
                        component: 'morph-to-select',
                        name: 'commentable',
                        path: 'commentable',
                        label: 'Attach to',
                        props: {
                            morph: {
                                types: [
                                    { key: 'post', label: 'Post', searchable: true, minChars: 0 },
                                    { key: 'video', label: 'Video', searchable: true, minChars: 0 },
                                ],
                                typeSelectComponent: 'segmented-control',
                                endpoint: '/forms/demo/fields/commentable/options',
                                hydratedSelected: null,
                            },
                        },
                    }),
                    modelValue: null,
                    id: 'fb-test-commentable',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
                global: {
                    provide: { [FORM_RUNTIME_KEY as symbol]: runtime },
                    stubs: portalStubs,
                },
            }),
        );

        expect(wrapper.find('fieldset').exists()).toBe(true);
        expect(wrapper.get('legend').text()).toContain('Attach to');

        const recordInput = wrapper.get('[data-slot="morph-record-input"]');
        expect(recordInput.attributes('disabled')).toBeDefined();
        expect(recordInput.attributes('placeholder')).toBe('Select a type first');

        const postRadio = wrapper.findAll('[role="radio"]').find((el) => el.text().includes('Post'));
        expect(postRadio).toBeDefined();
        await postRadio!.trigger('click');
        await flushPromises();

        expect(recordInput.attributes('disabled')).toBeUndefined();
        expect(document.activeElement).not.toBe(recordInput.element);
    });
});

import { mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import {
    ColorPickerField,
    inputPluginComponents,
    KeyValueField,
    OtpInputField,
    RankingField,
    RatingField,
    SliderField,
} from '@/plugins/inputs';
import type { FieldSchema } from '@/types';

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        name: 'sample',
        path: 'sample',
        label: 'Sample Field',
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

function makeDragEvent(type: string, initialData = ''): Event {
    const store = new Map<string, string>();
    if (initialData !== '') {
        store.set('text/plain', initialData);
    }
    const event = new Event(type, { bubbles: true, cancelable: true });
    Object.defineProperty(event, 'dataTransfer', {
        value: {
            effectAllowed: 'none',
            dropEffect: 'none',
            setData: (format: string, value: string) => {
                store.set(format, value);
            },
            getData: (format: string) => store.get(format) ?? '',
        },
    });
    return event;
}

function makePasteEvent(
    text: string,
    allowedTypes: readonly string[] = ['text', 'text/plain'],
): Event {
    const event = new Event('paste', { bubbles: true, cancelable: true });
    Object.defineProperty(event, 'clipboardData', {
        value: {
            getData: (type: string) => (allowedTypes.includes(type) ? text : ''),
        },
    });
    return event;
}

async function flush(): Promise<void> {
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
    await nextTick();
}

describe('Tier 2 plugin inputs subpath', () => {
    const wrappers: VueWrapper[] = [];

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
    });

    it('exports all 6 Tier 2 input components and the inputPluginComponents registry map', () => {
        expect(inputPluginComponents).toEqual({
            slider: SliderField,
            rating: RatingField,
            color: ColorPickerField,
            otp: OtpInputField,
            'key-value': KeyValueField,
            ranking: RankingField,
        });
    });

    describe('SliderField', () => {
        it('renders a single accessible Reka UI slider with aria-valuetext and keyboard controls', async () => {
            const wrapper = track(
                mount(SliderField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'slider',
                            name: 'volume',
                            path: 'volume',
                            label: 'Volume',
                            hint: 'Adjust playback level',
                            props: {
                                min: 0,
                                max: 100,
                                step: 5,
                                showTooltip: true,
                                marks: { 0: 'Mute', 50: 'Balanced', 100: 'Max' },
                            },
                        }),
                        modelValue: 50,
                        id: 'fb-volume',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: true,
                        loading: false,
                    },
                }),
            );
            await flush();

            const thumb = wrapper.get('[role="slider"]');
            expect(thumb.attributes('id')).toBe('fb-volume');
            expect(thumb.attributes('aria-label')).toBe('Volume');
            expect(thumb.attributes('aria-valuemin')).toBe('0');
            expect(thumb.attributes('aria-valuemax')).toBe('100');
            expect(thumb.attributes('aria-valuenow')).toBe('50');
            expect(thumb.attributes('aria-valuetext')).toBe('50 (Balanced)');
            expect(thumb.attributes('aria-required')).toBeUndefined();
            expect(thumb.attributes('aria-describedby')).toBe('fb-volume-hint');
            expect(thumb.classes()).toContain('fb-touch-target');
            expect(wrapper.get('[data-slot="slider-tooltip"]').text()).toBe('50');
            expect(wrapper.text()).toContain('Mute');
            expect(wrapper.text()).toContain('Max');

            (thumb.element as HTMLElement).focus();
            await thumb.trigger('keydown', { key: 'ArrowRight' });
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([55]);

            await thumb.trigger('keydown', { key: 'ArrowLeft' });
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[1]).toEqual([45]);

            await thumb.trigger('keydown', { key: 'PageUp' });
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[2]).toEqual([100]);

            await thumb.trigger('keydown', { key: 'PageDown' });
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[3]).toEqual([0]);

            await thumb.trigger('keydown', { key: 'Home' });
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[4]).toEqual([0]);

            await thumb.trigger('keydown', { key: 'End' });
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[5]).toEqual([100]);
        });

        it('supports dual range thumbs, array marks, null fallback, and invalid state', async () => {
            const wrapper = track(
                mount(SliderField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'slider',
                            label: 'Price Range',
                            props: {
                                min: 10,
                                max: 90,
                                step: 10,
                                range: true,
                                marks: [
                                    { value: 10, label: 'Low' },
                                    { value: 50, label: 'Mid' },
                                    { value: 90, label: 'High' },
                                ],
                            },
                        }),
                        modelValue: [20, 70],
                        id: 'fb-price',
                        errors: ['Range is too wide.'],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );
            await flush();

            const thumbs = wrapper.findAll('[role="slider"]');
            expect(thumbs).toHaveLength(2);
            expect(thumbs[0]?.attributes('aria-label')).toBe('Price Range minimum');
            expect(thumbs[1]?.attributes('aria-label')).toBe('Price Range maximum');
            expect(thumbs[0]?.attributes('aria-invalid')).toBe('true');
            expect(thumbs[0]?.classes()).toContain('fb-touch-target');
            expect(thumbs[1]?.classes()).toContain('fb-touch-target');

            (thumbs[0]!.element as HTMLElement).focus();
            await thumbs[0]!.trigger('keydown', { key: 'ArrowRight' });
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([[30, 70]]);

            await wrapper.setProps({ modelValue: null });
            await flush();
            expect(wrapper.get('[data-slot="slider-value"]').text()).toBe('—');
            expect(thumbs[0]?.attributes('aria-valuetext')).toBe('Not set');
            expect(thumbs[0]?.attributes('aria-valuenow')).toBe('10');
        });

        it('enforces disabled and readonly guards without mutating modelValue', async () => {
            const readonlyWrapper = track(
                mount(SliderField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'slider',
                            label: 'Readonly Slider',
                            props: { min: 0, max: 100, step: 10 },
                        }),
                        modelValue: 40,
                        id: 'fb-slider-ro',
                        errors: [],
                        disabled: false,
                        readonly: true,
                        required: false,
                        loading: false,
                    },
                }),
            );
            await flush();

            const roThumb = readonlyWrapper.get('[role="slider"]');
            expect(roThumb.attributes('aria-readonly')).toBe('true');
            (roThumb.element as HTMLElement).focus();
            await roThumb.trigger('keydown', { key: 'ArrowRight' });
            await flush();
            expect(readonlyWrapper.emitted('update:modelValue')).toBeUndefined();

            const disabledWrapper = track(
                mount(SliderField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'slider',
                            label: 'Disabled Slider',
                        }),
                        modelValue: 40,
                        id: 'fb-slider-dis',
                        errors: [],
                        disabled: true,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );
            await flush();

            const disThumb = disabledWrapper.get('[role="slider"]');
            expect(disThumb.attributes('aria-disabled')).toBe('true');
            await disThumb.trigger('keydown', { key: 'ArrowRight' });
            await flush();
            expect(disabledWrapper.emitted('update:modelValue')).toBeUndefined();
        });

        it('falls back to "Value" aria-label for unnamed single slider and omits aria-required on range thumbs', async () => {
            const unnamedWrapper = track(
                mount(SliderField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'slider',
                            label: '   ',
                        }),
                        modelValue: 25,
                        id: 'fb-slider-unnamed',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: true,
                        loading: false,
                    },
                }),
            );
            await flush();

            const unnamedThumb = unnamedWrapper.get('[role="slider"]');
            expect(unnamedThumb.attributes('aria-label')).toBe('Value');
            expect(unnamedThumb.attributes('aria-required')).toBeUndefined();

            const rangeWrapper = track(
                mount(SliderField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'slider',
                            label: 'Budget',
                            props: { range: true, min: 0, max: 100 },
                        }),
                        modelValue: [10, 80],
                        id: 'fb-slider-range-req',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: true,
                        loading: false,
                    },
                }),
            );
            await flush();

            const thumbs = rangeWrapper.findAll('[role="slider"]');
            expect(thumbs).toHaveLength(2);
            expect(thumbs.every((t) => t.attributes('aria-required') === undefined)).toBe(true);
        });
    });

    describe('RatingField', () => {
        it('renders accessible radiogroup with inline SVGs, labels, half steps, and clear button', async () => {
            const wrapper = track(
                mount(RatingField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'rating',
                            label: 'Quality',
                            props: { max: 5, allowHalf: true, icon: 'star', clearable: true },
                        }),
                        modelValue: 3.5,
                        id: 'fb-rating',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: true,
                        loading: false,
                    },
                }),
            );

            const group = wrapper.get('[role="radiogroup"]');
            expect(group.attributes('aria-required')).toBe('true');
            expect(group.attributes('data-slot')).toBeUndefined();
            expect(wrapper.findAll('svg').length).toBeGreaterThan(0);

            const radios = wrapper.findAll('[role="radio"]');
            expect(radios).toHaveLength(10);
            expect(radios.every((r) => r.attributes('data-slot') === 'field-input')).toBe(true);
            expect(radios.every((r) => r.classes().includes('fb-touch-target'))).toBe(true);

            const selectedRadio = wrapper.get('[aria-label="3.5 of 5 stars"]');
            expect(selectedRadio.attributes('aria-checked')).toBe('true');
            expect(selectedRadio.attributes('tabindex')).toBe('0');

            // Clicking currently selected rating clears when clearable
            await selectedRadio.trigger('click');
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([null]);

            // Explicit Clear button emits null and returns focus to first step
            const clearBtn = wrapper.get('button[aria-label="Clear rating"]');
            expect(clearBtn.classes()).toContain('fb-touch-target');
            await clearBtn.trigger('click');
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[1]).toEqual([null]);
            expect(document.activeElement).toBe(radios[0]?.element);
        });

        it('supports keyboard ArrowLeft, ArrowRight, Home, End, and Backspace navigation', async () => {
            const wrapper = track(
                mount(RatingField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'rating',
                            label: 'Satisfaction',
                            props: { max: 5, allowHalf: false, icon: 'heart', clearable: true },
                        }),
                        modelValue: 3,
                        id: 'fb-rating-kb',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );

            const radios = wrapper.findAll('[role="radio"]');
            expect(wrapper.get('[role="radiogroup"]').attributes('data-slot')).toBeUndefined();
            expect(radios.every((r) => r.attributes('data-slot') === 'field-input')).toBe(true);
            expect(radios[2]?.attributes('aria-label')).toBe('3 of 5 hearts');
            expect(radios[2]?.attributes('aria-checked')).toBe('true');

            await radios[2]!.trigger('keydown', { key: 'ArrowRight' });
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([4]);
            expect(document.activeElement).toBe(radios[3]?.element);

            await radios[3]!.trigger('keydown', { key: 'ArrowLeft' });
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[1]).toEqual([3]);

            await radios[2]!.trigger('keydown', { key: 'Home' });
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[2]).toEqual([1]);

            await radios[0]!.trigger('keydown', { key: 'End' });
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[3]).toEqual([5]);

            await radios[4]!.trigger('keydown', { key: 'Backspace' });
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[4]).toEqual([null]);
        });

        it('respects clearable=false, circle icon, disabled, and readonly states', async () => {
            const wrapper = track(
                mount(RatingField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'rating',
                            label: 'Confidence',
                            props: { max: 3, icon: 'circle', clearable: false },
                        }),
                        modelValue: 2,
                        id: 'fb-rating-fixed',
                        errors: [],
                        disabled: false,
                        readonly: true,
                        required: false,
                        loading: false,
                    },
                }),
            );

            expect(wrapper.find('button[aria-label="Clear rating"]').exists()).toBe(false);
            expect(wrapper.get('[role="radiogroup"]').attributes('aria-readonly')).toBe('true');
            const radios = wrapper.findAll('[role="radio"]');
            expect(radios.every((r) => r.attributes('aria-readonly') === undefined)).toBe(true);
            expect(radios[0]?.attributes('aria-label')).toBe('1 of 3 circles');
            await radios[0]!.trigger('click');
            await radios[1]!.trigger('keydown', { key: 'ArrowRight' });
            await flush();
            expect(wrapper.emitted('update:modelValue')).toBeUndefined();

            await wrapper.setProps({ readonly: false, disabled: true });
            await flush();
            expect(radios.every((r) => r.attributes('disabled') !== undefined)).toBe(true);
        });

        it('reverses ArrowLeft and ArrowRight when computed direction is rtl', async () => {
            const wrapper = track(
                mount(RatingField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'rating',
                            label: 'التقييم',
                            props: { max: 5, allowHalf: false, icon: 'star', clearable: true },
                        }),
                        modelValue: 3,
                        id: 'fb-rating-rtl',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );

            const radios = wrapper.findAll('[role="radio"]');
            const styleSpy = vi.spyOn(window, 'getComputedStyle').mockReturnValue({
                direction: 'rtl',
            } as CSSStyleDeclaration);
            try {
                await radios[2]!.trigger('keydown', { key: 'ArrowLeft' });
                await flush();
                expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([4]);
                expect(document.activeElement).toBe(radios[3]?.element);

                await radios[3]!.trigger('keydown', { key: 'ArrowRight' });
                await flush();
                expect(wrapper.emitted('update:modelValue')?.[1]).toEqual([3]);
                expect(document.activeElement).toBe(radios[2]?.element);

                await radios[2]!.trigger('keydown', { key: 'ArrowUp' });
                await flush();
                expect(wrapper.emitted('update:modelValue')?.[2]).toEqual([4]);

                await radios[3]!.trigger('keydown', { key: 'ArrowDown' });
                await flush();
                expect(wrapper.emitted('update:modelValue')?.[3]).toEqual([3]);
            } finally {
                styleSpy.mockRestore();
            }
        });
    });

    describe('ColorPickerField', () => {
        it('renders native hex color input, text input, swatches with aria-pressed, and opacity slider', async () => {
            const wrapper = track(
                mount(ColorPickerField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'color',
                            label: 'Brand Color',
                            props: {
                                format: 'hex',
                                allowOpacity: true,
                                swatches: ['#3b82f6', '#ef4444', '#10b981'],
                            },
                        }),
                        modelValue: '#3b82f6',
                        id: 'fb-color',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );

            const nativeInput = wrapper.get('input[type="color"]');
            expect((nativeInput.element as HTMLInputElement).value).toBe('#3b82f6');
            expect(nativeInput.attributes('aria-label')).toBe('Choose color visually');

            const textInput = wrapper.get('input#fb-color');
            expect((textInput.element as HTMLInputElement).value).toBe('#3b82f6');

            const swatchButtons = wrapper.findAll('[role="group"][aria-label="Color swatches"] button');
            expect(swatchButtons).toHaveLength(3);
            expect(swatchButtons.every((btn) => btn.classes().includes('fb-touch-target'))).toBe(true);
            expect(swatchButtons[0]?.attributes('aria-pressed')).toBe('true');
            expect(swatchButtons[0]?.attributes('aria-label')).toBe('Select color #3b82f6');
            expect(swatchButtons[1]?.attributes('aria-pressed')).toBe('false');

            await swatchButtons[1]!.trigger('click');
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['#ef4444']);

            const opacitySlider = wrapper.get('input[data-slot="color-opacity-slider"]');
            expect(opacitySlider.attributes('aria-label')).toBeUndefined();
            expect(wrapper.get('label[for="fb-color-opacity"]').text()).toBe('Opacity');
            expect(opacitySlider.attributes('aria-valuetext')).toBe('100%');
            await opacitySlider.setValue('50');
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[1]).toEqual(['#3b82f680']);

            await wrapper.setProps({ modelValue: '#3b82f680' });
            await flush();
            expect(opacitySlider.attributes('aria-valuetext')).toBe('50%');

            await wrapper.get('button[aria-label="Clear color"]').trigger('click');
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[2]).toEqual([null]);
            expect(document.activeElement).toBe(textInput.element);
        });

        it('uses adaptive checkmark contrast on light and dark swatches and guards Clear focus on unmount', async () => {
            const wrapper = mount(ColorPickerField, {
                attachTo: document.body,
                props: {
                    field: makeField({
                        component: 'color',
                        label: 'Contrast Color',
                        props: {
                            format: 'hex',
                            swatches: ['#ffffff', '#000000'],
                        },
                    }),
                    modelValue: '#ffffff',
                    id: 'fb-color-contrast',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            });

            const lightCheck = wrapper.get('button[aria-label="Select color #ffffff"] svg');
            expect(lightCheck.classes()).toContain('text-neutral-900');
            expect(lightCheck.classes()).not.toContain('text-white');

            await wrapper.setProps({ modelValue: '#000000' });
            await flush();
            const darkCheck = wrapper.get('button[aria-label="Select color #000000"] svg');
            expect(darkCheck.classes()).toContain('text-white');
            expect(darkCheck.classes()).not.toContain('text-neutral-900');

            const clearBtn = wrapper.get('button[aria-label="Clear color"]').element as HTMLButtonElement;
            clearBtn.click();
            wrapper.unmount();
            await flush();
            expect(document.activeElement).toBe(document.body);
        });

        it('hides native color input for non-hex oklch when empty and formats native picks into rgb/hsl/oklch', async () => {
            const oklchWrapper = track(
                mount(ColorPickerField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'color',
                            label: 'Theme Token',
                            props: { format: 'oklch', allowOpacity: false },
                        }),
                        modelValue: null,
                        id: 'fb-color-oklch',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );

            expect(oklchWrapper.find('input[type="color"]').exists()).toBe(false);
            expect(oklchWrapper.find('[data-slot="color-preview"]').exists()).toBe(true);

            const textInput = oklchWrapper.get('input#fb-color-oklch');
            await textInput.setValue('oklch(0.6 0.2 260)');
            await flush();
            expect(oklchWrapper.emitted('update:modelValue')?.[0]).toEqual(['oklch(0.6 0.2 260)']);

            const rgbWrapper = track(
                mount(ColorPickerField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'color',
                            label: 'Surface RGB',
                            props: { format: 'rgb', allowOpacity: true },
                        }),
                        modelValue: 'rgba(255, 0, 0, 0.5)',
                        id: 'fb-color-rgb',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );

            const nativeRgb = rgbWrapper.get('input[type="color"]');
            expect((nativeRgb.element as HTMLInputElement).value).toBe('#ff0000');
            await nativeRgb.setValue('#00ff00');
            await flush();
            expect(rgbWrapper.emitted('update:modelValue')?.[0]).toEqual(['rgba(0, 255, 0, 0.5)']);

            const hslWrapper = track(
                mount(ColorPickerField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'color',
                            label: 'Accent HSL',
                            props: { format: 'hsl' },
                        }),
                        modelValue: '#0000ff',
                        id: 'fb-color-hsl',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );

            const nativeHsl = hslWrapper.get('input[type="color"]');
            await nativeHsl.setValue('#ff0000');
            await flush();
            expect(hslWrapper.emitted('update:modelValue')?.[0]).toEqual(['hsl(0, 100%, 50%)']);
        });
    });

    describe('OtpInputField', () => {
        it('renders accessible one-time-code inputs, auto-advances on input, and rejects non-numeric chars', async () => {
            const wrapper = track(
                mount(OtpInputField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'otp',
                            label: 'Verification Code',
                            props: { length: 6, alphanumeric: false, maskInput: false },
                        }),
                        modelValue: null,
                        id: 'fb-otp',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: true,
                        loading: false,
                    },
                }),
            );

            const inputs = wrapper.findAll('input');
            expect(inputs).toHaveLength(6);
            const group = inputs[0]?.element.parentElement;
            expect(group?.classList.contains('gap-1.5')).toBe(true);
            expect(group?.classList.contains('sm:gap-2')).toBe(true);
            expect(group?.classList.contains('gap-2')).toBe(false);
            inputs.forEach((input, idx) => {
                expect(input.attributes('autocomplete')).toBe('one-time-code');
                expect(input.attributes('inputmode')).toBe('numeric');
                expect(input.attributes('aria-label')).toBe(`Digit ${idx + 1} of 6`);
                expect(input.attributes('type')).toBe('text');
                expect(input.classes()).toContain('fb-touch-target');
                expect(input.classes()).toContain('w-9');
                expect(input.classes()).toContain('sm:w-10');
                expect(input.classes()).not.toContain('w-10');
            });

            await inputs[0]!.setValue('a');
            await flush();
            expect(wrapper.emitted('update:modelValue')).toBeUndefined();
            expect((inputs[0]!.element as HTMLInputElement).value).toBe('');

            await inputs[0]!.setValue('4');
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['4']);
            expect(document.activeElement).toBe(inputs[1]?.element);
        });

        it('distributes clipboard paste across digits, supports Backspace/Arrow navigation, masking, and alphanumeric mode', async () => {
            const wrapper = track(
                mount(OtpInputField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'otp',
                            label: 'Security Code',
                            props: { length: 6, alphanumeric: false, maskInput: true },
                        }),
                        modelValue: '12',
                        id: 'fb-otp-paste',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );

            const inputs = wrapper.findAll('input');
            expect(inputs[0]?.attributes('type')).toBe('password');

            // Paste with dashes/letters strips non-matching characters
            inputs[0]!.element.dispatchEvent(makePasteEvent('98-a7b6-54'));
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['987654']);
            expect(document.activeElement).toBe(inputs[5]?.element);

            // Arrow navigation
            await inputs[5]!.trigger('keydown', { key: 'ArrowLeft' });
            expect(document.activeElement).toBe(inputs[4]?.element);
            await inputs[4]!.trigger('keydown', { key: 'ArrowRight' });
            expect(document.activeElement).toBe(inputs[5]?.element);
            await inputs[5]!.trigger('keydown', { key: 'Home' });
            expect(document.activeElement).toBe(inputs[0]?.element);
            await inputs[0]!.trigger('keydown', { key: 'End' });
            expect(document.activeElement).toBe(inputs[5]?.element);

            // Backspace clears filled slot first, then moves backward when empty
            await inputs[5]!.trigger('keydown', { key: 'Backspace' });
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[1]).toEqual(['98765']);
            await inputs[5]!.trigger('keydown', { key: 'Backspace' });
            await flush();
            expect(document.activeElement).toBe(inputs[4]?.element);
            expect(wrapper.emitted('update:modelValue')?.[2]).toEqual(['9876']);

            const alphaWrapper = track(
                mount(OtpInputField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'otp',
                            label: 'Recovery Code',
                            props: { length: 20, alphanumeric: true },
                        }),
                        modelValue: null,
                        id: 'fb-otp-alpha',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );

            // Length clamped to max 12
            const alphaInputs = alphaWrapper.findAll('input');
            expect(alphaInputs).toHaveLength(12);
            expect(alphaInputs[0]?.attributes('inputmode')).toBe('text');
            alphaInputs[0]!.element.dispatchEvent(makePasteEvent('AB-12!cd'));
            await flush();
            expect(alphaWrapper.emitted('update:modelValue')?.[0]).toEqual(['AB12cd']);
        });

        it('replaces only the current filled slot when typing at caret index 0 or end', async () => {
            const wrapper = track(
                mount(OtpInputField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'otp',
                            label: 'One-Time Code',
                            props: { length: 6 },
                        }),
                        modelValue: '123456',
                        id: 'fb-otp-replace',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );

            const inputs = wrapper.findAll('input');

            // Caret at index 0 of filled slot 0: existing '1' is at clean[1]
            await inputs[0]!.setValue('91');
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['923456']);
            expect((inputs[0]!.element as HTMLInputElement).value).toBe('9');
            expect((inputs[1]!.element as HTMLInputElement).value).toBe('2');
            expect(document.activeElement).toBe(inputs[1]?.element);

            // Caret at end of filled slot 1: existing '2' is at clean[0]
            await wrapper.setProps({ modelValue: '923456' });
            await inputs[1]!.setValue('28');
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[1]).toEqual(['983456']);
            expect((inputs[1]!.element as HTMLInputElement).value).toBe('8');
            expect((inputs[2]!.element as HTMLInputElement).value).toBe('3');
            expect(document.activeElement).toBe(inputs[2]?.element);

            // Two unrelated digits still distribute across adjacent slots (autofill/paste)
            await wrapper.setProps({ modelValue: '983456' });
            await inputs[0]!.setValue('76');
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[2]).toEqual(['763456']);
        });

        it('reads clipboard text/plain when legacy text format is empty', async () => {
            const wrapper = track(
                mount(OtpInputField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'otp',
                            label: 'Verification Code',
                            props: { length: 6, alphanumeric: false, maskInput: false },
                        }),
                        modelValue: null,
                        id: 'fb-otp-plain-mime',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );

            const inputs = wrapper.findAll('input');
            const pasteEvt = makePasteEvent('482913', ['text/plain']);
            inputs[0]!.element.dispatchEvent(pasteEvt);
            await flush();

            expect(pasteEvt.defaultPrevented).toBe(true);
            expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['482913']);
            expect(inputs.map((input) => (input.element as HTMLInputElement).value)).toEqual([
                '4',
                '8',
                '2',
                '9',
                '1',
                '3',
            ]);
            expect(document.activeElement).toBe(inputs[5]?.element);
        });

        it('falls back to legacy clipboard text format when text/plain is empty', async () => {
            const wrapper = track(
                mount(OtpInputField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'otp',
                            label: 'Verification Code',
                            props: { length: 6, alphanumeric: false, maskInput: false },
                        }),
                        modelValue: null,
                        id: 'fb-otp-legacy-mime',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );

            const inputs = wrapper.findAll('input');
            const pasteEvt = makePasteEvent('987654', ['text']);
            inputs[0]!.element.dispatchEvent(pasteEvt);
            await flush();

            expect(pasteEvt.defaultPrevented).toBe(true);
            expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['987654']);
            expect(inputs.map((input) => (input.element as HTMLInputElement).value)).toEqual([
                '9',
                '8',
                '7',
                '6',
                '5',
                '4',
            ]);
            expect(document.activeElement).toBe(inputs[5]?.element);
        });
    });

    describe('KeyValueField', () => {
        it('renders empty state, adds/removes rows, respects maxRows, and focuses added key input', async () => {
            const wrapper = track(
                mount(KeyValueField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'key-value',
                            label: 'Headers',
                            props: {
                                keyLabel: 'Header Name',
                                valueLabel: 'Header Value',
                                addButtonLabel: 'Add header',
                                maxRows: 2,
                            },
                        }),
                        modelValue: [],
                        id: 'fb-headers',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );

            expect(wrapper.get('[data-slot="key-value-empty"]').text()).toContain(
                'No entries added yet.',
            );

            const addBtn = wrapper.get('button');
            expect(addBtn.classes()).toContain('fb-touch-target');
            expect(addBtn.text()).toContain('Add header');

            await addBtn.trigger('click');
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([[{ key: '', value: '' }]]);

            await wrapper.setProps({
                modelValue: [
                    { key: 'Accept', value: 'application/json' },
                    { key: 'X-Custom', value: '1' },
                ],
            });
            await flush();

            const updatedAddBtn = wrapper.findAll('button').find((b) => b.text().includes('Add header'));
            expect(updatedAddBtn?.attributes('disabled')).toBeDefined();

            const removeBtn = wrapper.get('button[aria-label="Remove row 1"]');
            expect(removeBtn.classes()).toContain('fb-touch-target');
            await removeBtn.trigger('click');
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[1]).toEqual([
                [{ key: 'X-Custom', value: '1' }],
            ]);
        });

        it('shows duplicate key warning when uniqueKeys is enabled and supports reorder buttons', async () => {
            const wrapper = track(
                mount(KeyValueField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'key-value',
                            label: 'Metadata',
                            props: {
                                reorderable: true,
                                uniqueKeys: true,
                            },
                        }),
                        modelValue: [
                            { key: 'env', value: 'prod' },
                            { key: 'env', value: 'staging' },
                        ],
                        id: 'fb-meta',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );

            const warnings = wrapper.findAll('[data-slot="key-value-duplicate-warning"]');
            expect(warnings).toHaveLength(2);
            expect(warnings[0]?.attributes('role')).toBeUndefined();
            expect(warnings[1]?.attributes('role')).toBeUndefined();
            expect(warnings[0]?.text()).toContain('Duplicate key "env"');
            expect(wrapper.get('input#fb-meta').attributes('aria-invalid')).toBe('true');

            const moveUpFirst = wrapper.get('button[aria-label="Move row 1 up"]');
            const moveDownSecond = wrapper.get('button[aria-label="Move row 2 down"]');
            expect(moveUpFirst.attributes('disabled')).toBeDefined();
            expect(moveDownSecond.attributes('disabled')).toBeDefined();

            const moveUpSecond = wrapper.get('button[aria-label="Move row 2 up"]');
            expect(moveUpSecond.classes()).toContain('fb-touch-target');
            await moveUpSecond.trigger('click');
            await flush();

            expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([
                [
                    { key: 'env', value: 'staging' },
                    { key: 'env', value: 'prod' },
                ],
            ]);
            expect(wrapper.get('[aria-live="polite"]').text()).toBe(
                'Moved row 2 to position 1 of 2.',
            );
        });

        it('announces duplicate keys via persistent polite status region and guards focus on unmount', async () => {
            const wrapper = mount(KeyValueField, {
                attachTo: document.body,
                props: {
                    field: makeField({
                        component: 'key-value',
                        label: 'Headers',
                        props: {
                            reorderable: true,
                            uniqueKeys: true,
                        },
                    }),
                    modelValue: [
                        { key: 'host', value: 'a' },
                        { key: 'port', value: '80' },
                    ],
                    id: 'fb-kv-live',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            });

            const liveRegion = wrapper.get('p.sr-only[role="status"][aria-live="polite"]');
            expect(liveRegion.text()).toBe('');

            await wrapper.setProps({
                modelValue: [
                    { key: 'host', value: 'a' },
                    { key: 'host', value: '80' },
                ],
            });
            await flush();
            expect(liveRegion.text()).toBe('Duplicate key "host". Keys must be unique.');
            expect(
                wrapper
                    .findAll('[data-slot="key-value-duplicate-warning"]')
                    .every((el) => el.attributes('role') === undefined),
            ).toBe(true);

            await wrapper.setProps({
                modelValue: [
                    { key: 'host', value: 'a' },
                    { key: 'port', value: '80' },
                ],
            });
            await flush();
            expect(liveRegion.text()).toBe('');

            const removeBtn = wrapper.get('button[aria-label="Remove row 1"]').element as HTMLButtonElement;
            removeBtn.click();
            wrapper.unmount();
            await flush();
            expect(document.activeElement).toBe(document.body);
        });
    });

    describe('RankingField', () => {
        it('supports keyboard Move Up/Move Down buttons with fb-touch-target and polite live announcements', async () => {
            const wrapper = track(
                mount(RankingField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'ranking',
                            label: 'Priorities',
                            options: [
                                { value: 'a', label: 'Item A' },
                                { value: 'b', label: 'Item B' },
                                { value: 'c', label: 'Item C' },
                            ],
                        }),
                        modelValue: ['a', 'b', 'c'],
                        id: 'fb-rank',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );

            const moveUpA = wrapper.get('button[aria-label="Move Item A up"]');
            const moveDownC = wrapper.get('button[aria-label="Move Item C down"]');
            expect(moveUpA.attributes('disabled')).toBeDefined();
            expect(moveDownC.attributes('disabled')).toBeDefined();

            const moveUpB = wrapper.get('button[aria-label="Move Item B up"]');
            expect(moveUpB.classes()).toContain('fb-touch-target');
            await moveUpB.trigger('click');
            await flush();

            expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([['b', 'a', 'c']]);
            expect(wrapper.get('[aria-live="polite"]').text()).toBe(
                'Moved Item B to position 1 of 3',
            );

            await wrapper.setProps({ modelValue: ['b', 'a', 'c'] });
            await flush();
            const moveDownB = wrapper.get('button[aria-label="Move Item B down"]');
            await moveDownB.trigger('click');
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[1]).toEqual([['a', 'b', 'c']]);
            expect(wrapper.get('[aria-live="polite"]').text()).toBe(
                'Moved Item B to position 2 of 3',
            );
        });

        it('reorders via HTML5 drag-and-drop and renders empty state when options are empty', async () => {
            const wrapper = track(
                mount(RankingField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'ranking',
                            label: 'Priorities',
                            options: [
                                { value: 1, label: 'First' },
                                { value: 2, label: 'Second' },
                                { value: 3, label: 'Third' },
                            ],
                        }),
                        modelValue: [],
                        id: 'fb-rank-dnd',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );

            const items = wrapper.findAll('[data-slot="ranking-item"]');
            expect(items).toHaveLength(3);
            expect(items[0]?.attributes('draggable')).toBe('true');

            items[2]!.element.dispatchEvent(makeDragEvent('dragstart', '2'));
            items[0]!.element.dispatchEvent(makeDragEvent('dragover'));
            items[0]!.element.dispatchEvent(makeDragEvent('drop', '2'));
            await flush();

            expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([[3, 1, 2]]);
            expect(wrapper.get('[aria-live="polite"]').text()).toBe(
                'Moved Third to position 1 of 3',
            );

            const emptyWrapper = track(
                mount(RankingField, {
                    props: {
                        field: makeField({ component: 'ranking', label: 'Empty', options: [] }),
                        modelValue: [],
                        id: 'fb-rank-empty',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );
            expect(emptyWrapper.get('[data-slot="ranking-empty"]').text()).toContain(
                'No items to rank.',
            );
        });

        it('omits prohibited aria-invalid and aria-required from role="list" and renders only li children', () => {
            const wrapper = track(
                mount(RankingField, {
                    props: {
                        field: makeField({
                            component: 'ranking',
                            label: 'Priorities',
                            options: [
                                { value: 'a', label: 'Item A' },
                                { value: 'b', label: 'Item B' },
                            ],
                        }),
                        modelValue: ['a', 'b'],
                        id: 'fb-rank-aria',
                        errors: ['Please order all items.'],
                        disabled: false,
                        readonly: false,
                        required: true,
                        loading: false,
                    },
                }),
            );

            const list = wrapper.get('ol[role="list"]');
            expect(list.attributes('aria-invalid')).toBeUndefined();
            expect(list.attributes('aria-required')).toBeUndefined();
            expect(list.element.children.length).toBe(2);
            expect(Array.from(list.element.children).every((child) => child.tagName === 'LI')).toBe(
                true,
            );
        });
    });
});

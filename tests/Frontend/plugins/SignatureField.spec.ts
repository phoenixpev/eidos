import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import {
    SignatureField,
    sanitizeSignatureSvg,
    type SignatureValue,
} from '@/plugins/signature';
import type { FieldSchema } from '@/types';

function makeSignatureField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'signature',
        name: 'signature',
        path: 'signature',
        label: 'Applicant Signature',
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

function makeMockCanvasContext(): CanvasRenderingContext2D {
    return {
        clearRect: vi.fn(),
        fillRect: vi.fn(),
        beginPath: vi.fn(),
        moveTo: vi.fn(),
        lineTo: vi.fn(),
        stroke: vi.fn(),
        fillText: vi.fn(),
        fillStyle: '',
        strokeStyle: '',
        lineWidth: 1,
        lineCap: 'round',
        lineJoin: 'round',
        font: '',
        textAlign: 'left',
        textBaseline: 'alphabetic',
    } as unknown as CanvasRenderingContext2D;
}

describe('SignatureField', () => {
    afterEach(() => {
        document.documentElement.classList.remove('dark', 'light');
        delete document.documentElement.dataset.theme;
        vi.restoreAllMocks();
    });

    it('draws strokes on canvas, emits PNG wire payload with consentText, and supports undo and clear', async () => {
        const ctx = makeMockCanvasContext();
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(ctx);
        vi.spyOn(HTMLCanvasElement.prototype, 'toDataURL').mockReturnValue(
            'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAAB',
        );

        const wrapper = mount(SignatureField, {
            attachTo: document.body,
            props: {
                field: makeSignatureField({
                    props: {
                        outputFormat: 'png',
                        width: 400,
                        height: 160,
                        consentText: 'I certify this electronic signature is legally binding.',
                    },
                }),
                modelValue: null,
                id: 'sig-png',
                errors: [],
                disabled: false,
                readonly: false,
                required: true,
                loading: false,
            },
        });

        expect(wrapper.find('[data-slot="signature-consent"]').text()).toContain(
            'legally binding',
        );

        const drawTab = wrapper.findAll('[role="tab"]')[0];
        const drawFieldInputs = wrapper.findAll('[data-slot="field-input"]');
        expect(drawFieldInputs).toHaveLength(1);
        expect(drawFieldInputs[0]?.element).toBe(drawTab?.element);

        const canvas = wrapper.find('[data-slot="signature-canvas"]');
        expect(canvas.attributes('role')).toBe('img');
        expect(canvas.attributes('aria-label')).toContain('Applicant Signature');
        expect(canvas.attributes('aria-required')).toBeUndefined();
        expect(canvas.attributes('aria-invalid')).toBeUndefined();

        canvas.element.dispatchEvent(
            new PointerEvent('pointerdown', { pointerId: 1, clientX: 20, clientY: 30 }),
        );
        canvas.element.dispatchEvent(
            new PointerEvent('pointermove', { pointerId: 1, clientX: 80, clientY: 60 }),
        );
        canvas.element.dispatchEvent(
            new PointerEvent('pointerup', { pointerId: 1, clientX: 80, clientY: 60 }),
        );
        await nextTick();

        const emissions = wrapper.emitted('update:modelValue') as Array<[SignatureValue | null]> | undefined;
        expect(emissions).toBeDefined();
        const firstPayload = emissions?.[0]?.[0];
        expect(firstPayload).not.toBeNull();
        expect(firstPayload?.format).toBe('png');
        expect(firstPayload?.dataUrl).toBe('data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAAB');
        expect(firstPayload?.strokesCount).toBe(1);
        expect(firstPayload?.consentText).toBe(
            'I certify this electronic signature is legally binding.',
        );
        expect(typeof firstPayload?.signedAt).toBe('string');

        const undoBtn = wrapper.findAll('button').find((b) => b.text() === 'Undo');
        const clearBtn = wrapper.findAll('button').find((b) => b.text() === 'Clear');
        expect(undoBtn?.classes()).toContain('fb-touch-target');
        expect(clearBtn?.classes()).toContain('fb-touch-target');

        await undoBtn?.trigger('click');
        await nextTick();
        await nextTick();
        expect(emissions?.[emissions.length - 1]?.[0]).toBeNull();
        expect(document.activeElement).toBe(drawTab?.element);

        // Draw again then clear
        canvas.element.dispatchEvent(
            new PointerEvent('pointerdown', { pointerId: 2, clientX: 10, clientY: 10 }),
        );
        canvas.element.dispatchEvent(
            new PointerEvent('pointerup', { pointerId: 2, clientX: 40, clientY: 20 }),
        );
        await nextTick();
        await clearBtn?.trigger('click');
        await nextTick();
        await nextTick();
        expect(emissions?.[emissions.length - 1]?.[0]).toBeNull();
        expect(document.activeElement).toBe(drawTab?.element);

        wrapper.unmount();
    });

    it('provides WCAG 2.2 SC 2.5.7 Type signature keyboard fallback tab outputting sanitized path-only SVG', async () => {
        const wrapper = mount(SignatureField, {
            props: {
                field: makeSignatureField({
                    props: {
                        outputFormat: 'svg',
                        penColor: '#0f172a',
                        backgroundColor: '#ffffff',
                        requireTypedName: true,
                    },
                }),
                modelValue: null,
                id: 'sig-svg',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });

        const tabs = wrapper.findAll('[role="tab"]');
        expect(tabs).toHaveLength(2);
        const drawTab = tabs[0];
        const typeTab = tabs[1];
        expect(drawTab?.attributes('aria-selected')).toBe('true');

        await drawTab?.trigger('keydown', { key: 'ArrowRight' });
        await nextTick();
        expect(typeTab?.attributes('aria-selected')).toBe('true');

        const typeFieldInputs = wrapper.findAll('[data-slot="field-input"]');
        expect(typeFieldInputs).toHaveLength(1);
        expect(typeFieldInputs[0]?.element.tagName).toBe('INPUT');
        const typedInput = wrapper.find('input[data-slot="field-input"]');
        expect(typedInput.exists()).toBe(true);
        const placeholderSpan = wrapper.find('[data-slot="signature-typed-preview"] span');
        expect(placeholderSpan.classes()).not.toContain('text-fb-muted');
        expect(placeholderSpan.attributes('style')).toMatch(/#4b5563|rgb\(75,\s*85,\s*99\)/i);
        await typedInput.setValue('Jane Doe');
        await nextTick();

        expect(wrapper.find('[data-slot="signature-typed-preview"]').text()).toContain('Jane Doe');

        const emissions = wrapper.emitted('update:modelValue') as Array<[SignatureValue | null]> | undefined;
        const payload = emissions?.[emissions.length - 1]?.[0];
        expect(payload?.format).toBe('svg');
        expect(payload?.strokesCount).toBe(0);
        expect(payload?.typedName).toBe('Jane Doe');
        expect(payload?.dataUrl.startsWith('data:image/svg+xml;base64,')).toBe(true);

        const base64 = (payload?.dataUrl ?? '').slice('data:image/svg+xml;base64,'.length);
        const decodedSvg = atob(base64);
        expect(decodedSvg).toContain('<path ');
        expect(decodedSvg).not.toContain('<script');
        expect(decodedSvg).not.toContain('<text');
        expect(sanitizeSignatureSvg(decodedSvg)).toBe(decodedSvg);

        // Switch back to Draw tab and verify requireTypedName field and persistent live region render
        await typeTab?.trigger('keydown', { key: 'ArrowLeft' });
        await nextTick();
        expect(drawTab?.attributes('aria-selected')).toBe('true');
        expect(wrapper.find('#sig-svg-signer-name').exists()).toBe(true);
        const liveRegion = wrapper.find('.sr-only[role="status"][aria-live="polite"]');
        expect(liveRegion.exists()).toBe(true);

        wrapper.unmount();
    });

    it('rejects unsafe preview URLs and re-sanitizes SVG previews while showing hydrated typedName preview on Draw tab', async () => {
        const unsafeWrapper = mount(SignatureField, {
            props: {
                field: makeSignatureField(),
                modelValue: {
                    format: 'svg',
                    dataUrl: 'javascript:alert(1)',
                    strokesCount: 1,
                    signedAt: '2026-01-01T00:00:00.000Z',
                },
                id: 'sig-unsafe',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });

        expect(unsafeWrapper.find('img').exists()).toBe(false);
        unsafeWrapper.unmount();

        // Script-only SVG data URL must be rejected completely
        const scriptOnlySvg = btoa('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        const scriptWrapper = mount(SignatureField, {
            props: {
                field: makeSignatureField(),
                modelValue: {
                    format: 'svg',
                    dataUrl: `data:image/svg+xml;base64,${scriptOnlySvg}`,
                    strokesCount: 1,
                    signedAt: '2026-01-01T00:00:00.000Z',
                },
                id: 'sig-script-svg',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        expect(scriptWrapper.find('img').exists()).toBe(false);
        scriptWrapper.unmount();

        // Mixed SVG preview is decoded, re-sanitized, and shown on Draw tab even when typedName is hydrated
        const mixedSvg = btoa(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 40" onload="evil()"><script>alert(1)</script><path d="M5 20 L80 20" stroke="#111827" /></svg>',
        );
        const hydratedWrapper = mount(SignatureField, {
            props: {
                field: makeSignatureField(),
                modelValue: {
                    format: 'svg',
                    dataUrl: `data:image/svg+xml;base64,${mixedSvg}`,
                    strokesCount: 1,
                    typedName: 'Alice Smith',
                    signedAt: '2026-01-01T00:00:00.000Z',
                },
                id: 'sig-hydrated',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });

        // Before post-mount tick, SVG preview is deferred for SSR hydration parity
        expect(hydratedWrapper.find('img').exists()).toBe(false);
        await nextTick();

        const img = hydratedWrapper.find('img');
        expect(img.exists()).toBe(true);
        const src = img.attributes('src') ?? '';
        expect(src.startsWith('data:image/svg+xml;base64,')).toBe(true);
        const decodedPreview = atob(src.slice('data:image/svg+xml;base64,'.length));
        expect(decodedPreview).toContain('<path d="M5 20 L80 20" stroke="#111827" />');
        expect(decodedPreview).not.toContain('<script');
        expect(decodedPreview).not.toContain('onload');

        // Switching to Type tab hides the Draw-tab saved preview
        const typeTab = hydratedWrapper.findAll('[role="tab"]')[1];
        await typeTab?.trigger('click');
        await nextTick();
        expect(hydratedWrapper.find('img').exists()).toBe(false);

        hydratedWrapper.unmount();
    });

    it('uses print-safe light export palette only when both explicit colors are absent, and preserves active pair when one color is explicit', async () => {
        document.documentElement.classList.add('dark');

        const makeRecorder = () => {
            const fills: string[] = [];
            const strokes: string[] = [];
            const textFills: string[] = [];
            const ctx = {
                clearRect: vi.fn(),
                fillRect: vi.fn(() => fills.push(String(ctx.fillStyle))),
                beginPath: vi.fn(),
                moveTo: vi.fn(),
                lineTo: vi.fn(),
                stroke: vi.fn(() => strokes.push(String(ctx.strokeStyle))),
                fillText: vi.fn(() => textFills.push(String(ctx.fillStyle))),
                fillStyle: '',
                strokeStyle: '',
                lineWidth: 1,
                lineCap: 'round',
                lineJoin: 'round',
                font: '',
                textAlign: 'left',
                textBaseline: 'alphabetic',
            } as unknown as CanvasRenderingContext2D;
            return { ctx, fills, strokes, textFills };
        };

        const onscreen = makeRecorder();
        const offscreen = makeRecorder();
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockImplementation(function (
            this: HTMLCanvasElement,
        ) {
            return this.dataset.slot === 'signature-canvas' ? onscreen.ctx : offscreen.ctx;
        });
        vi.spyOn(HTMLCanvasElement.prototype, 'toDataURL').mockReturnValue(
            'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAAB',
        );

        const drawOneStroke = async (wrapper: ReturnType<typeof mount>) => {
            const canvas = wrapper.find('[data-slot="signature-canvas"]');
            canvas.element.dispatchEvent(
                new PointerEvent('pointerdown', { pointerId: 1, clientX: 20, clientY: 30 }),
            );
            canvas.element.dispatchEvent(
                new PointerEvent('pointerup', { pointerId: 1, clientX: 80, clientY: 60 }),
            );
            await nextTick();
        };

        // 1. Both explicit colors absent in dark mode: onscreen is dark, draw PNG / typed PNG / SVG exports are print-safe light
        const bothAbsentPng = mount(SignatureField, {
            props: {
                field: makeSignatureField({ props: { outputFormat: 'png' } }),
                modelValue: null,
                id: 'sig-both-absent-png',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        await nextTick();
        expect(bothAbsentPng.find('[data-slot="signature-canvas"]').attributes('style')).toMatch(
            /#0f172a|rgb\(15,\s*23,\s*42\)/i,
        );
        offscreen.fills.length = 0;
        offscreen.strokes.length = 0;
        await drawOneStroke(bothAbsentPng);
        expect(offscreen.fills.at(-1)).toBe('#ffffff');
        expect(offscreen.strokes.at(-1)).toBe('#111827');

        offscreen.fills.length = 0;
        offscreen.textFills.length = 0;
        await bothAbsentPng.findAll('[role="tab"]')[1]?.trigger('click');
        await bothAbsentPng.find('input[data-slot="field-input"]').setValue('Ada');
        await nextTick();
        expect(offscreen.fills.at(-1)).toBe('#ffffff');
        expect(offscreen.textFills.at(-1)).toBe('#111827');
        bothAbsentPng.unmount();

        const bothAbsentSvg = mount(SignatureField, {
            props: {
                field: makeSignatureField({ props: { outputFormat: 'svg' } }),
                modelValue: null,
                id: 'sig-both-absent-svg',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        await nextTick();
        await drawOneStroke(bothAbsentSvg);
        const bothAbsentSvgEmissions = bothAbsentSvg.emitted('update:modelValue') as Array<[SignatureValue | null]>;
        const bothAbsentSvgDecoded = atob(
            (bothAbsentSvgEmissions.at(-1)?.[0]?.dataUrl ?? '').slice('data:image/svg+xml;base64,'.length),
        );
        expect(bothAbsentSvgDecoded).toContain('fill="#ffffff"');
        expect(bothAbsentSvgDecoded).toContain('stroke="#111827"');
        bothAbsentSvg.unmount();

        // 2. Only backgroundColor explicit in dark mode: active pair (#0f172a / #f8fafc) used across PNG, typed PNG, SVG
        const onlyBgPng = mount(SignatureField, {
            props: {
                field: makeSignatureField({ props: { outputFormat: 'png', backgroundColor: '#1e293b' } }),
                modelValue: null,
                id: 'sig-only-bg-png',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        await nextTick();
        onscreen.fills.length = 0;
        onscreen.strokes.length = 0;
        offscreen.fills.length = 0;
        await drawOneStroke(onlyBgPng);
        expect(offscreen.fills).toHaveLength(0);
        expect(onscreen.fills.at(-1)).toBe('#1e293b');
        expect(onscreen.strokes.at(-1)).toBe('#f8fafc');

        offscreen.fills.length = 0;
        offscreen.textFills.length = 0;
        await onlyBgPng.findAll('[role="tab"]')[1]?.trigger('click');
        await onlyBgPng.find('input[data-slot="field-input"]').setValue('Ada');
        await nextTick();
        expect(offscreen.fills.at(-1)).toBe('#1e293b');
        expect(offscreen.textFills.at(-1)).toBe('#f8fafc');
        onlyBgPng.unmount();

        const onlyBgSvg = mount(SignatureField, {
            props: {
                field: makeSignatureField({ props: { outputFormat: 'svg', backgroundColor: '#1e293b' } }),
                modelValue: null,
                id: 'sig-only-bg-svg',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        await nextTick();
        await drawOneStroke(onlyBgSvg);
        const onlyBgSvgDecoded = atob(
            ((onlyBgSvg.emitted('update:modelValue') as Array<[SignatureValue | null]>).at(-1)?.[0]?.dataUrl ?? '').slice(
                'data:image/svg+xml;base64,'.length,
            ),
        );
        expect(onlyBgSvgDecoded).toContain('fill="#1e293b"');
        expect(onlyBgSvgDecoded).toContain('stroke="#f8fafc"');
        onlyBgSvg.unmount();

        // 3. Only penColor explicit in dark mode: active pair (#0f172a / #f8fafc) used across PNG, typed PNG, SVG
        const onlyPenPng = mount(SignatureField, {
            props: {
                field: makeSignatureField({ props: { outputFormat: 'png', penColor: '#e2e8f0' } }),
                modelValue: null,
                id: 'sig-only-pen-png',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        await nextTick();
        onscreen.fills.length = 0;
        onscreen.strokes.length = 0;
        offscreen.fills.length = 0;
        await drawOneStroke(onlyPenPng);
        expect(offscreen.fills).toHaveLength(0);
        expect(onscreen.fills.at(-1)).toBe('#0f172a');
        expect(onscreen.strokes.at(-1)).toBe('#e2e8f0');

        offscreen.fills.length = 0;
        offscreen.textFills.length = 0;
        await onlyPenPng.findAll('[role="tab"]')[1]?.trigger('click');
        await onlyPenPng.find('input[data-slot="field-input"]').setValue('Ada');
        await nextTick();
        expect(offscreen.fills.at(-1)).toBe('#0f172a');
        expect(offscreen.textFills.at(-1)).toBe('#e2e8f0');
        onlyPenPng.unmount();

        const onlyPenSvg = mount(SignatureField, {
            props: {
                field: makeSignatureField({ props: { outputFormat: 'svg', penColor: '#e2e8f0' } }),
                modelValue: null,
                id: 'sig-only-pen-svg',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        await nextTick();
        await drawOneStroke(onlyPenSvg);
        const onlyPenSvgDecoded = atob(
            ((onlyPenSvg.emitted('update:modelValue') as Array<[SignatureValue | null]>).at(-1)?.[0]?.dataUrl ?? '').slice(
                'data:image/svg+xml;base64,'.length,
            ),
        );
        expect(onlyPenSvgDecoded).toContain('fill="#0f172a"');
        expect(onlyPenSvgDecoded).toContain('stroke="#e2e8f0"');
        onlyPenSvg.unmount();
    });

    it('redraws canvas when clicking Draw tab and post-flush when colors or dimensions change', async () => {
        const ctx = makeMockCanvasContext();
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(ctx);
        const clearRectSpy = ctx.clearRect as unknown as ReturnType<typeof vi.fn>;

        const wrapper = mount(SignatureField, {
            props: {
                field: makeSignatureField({
                    props: { penColor: '#111827', backgroundColor: '#ffffff', width: 400, height: 160 },
                }),
                modelValue: null,
                id: 'sig-redraw',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        await nextTick();
        clearRectSpy.mockClear();

        const [drawTab, typeTab] = wrapper.findAll('[role="tab"]');
        await typeTab?.trigger('click');
        await nextTick();
        expect(typeTab?.attributes('aria-selected')).toBe('true');

        await drawTab?.trigger('click');
        await nextTick();
        expect(drawTab?.attributes('aria-selected')).toBe('true');
        expect(clearRectSpy).toHaveBeenCalledTimes(1);

        clearRectSpy.mockClear();
        await wrapper.setProps({
            field: makeSignatureField({
                props: { penColor: '#0f172a', backgroundColor: '#f8fafc', width: 520, height: 200 },
            }),
        });
        await nextTick();
        expect(clearRectSpy).toHaveBeenCalledTimes(1);
        expect(wrapper.find('[data-slot="signature-canvas"]').attributes('width')).toBe('520');
        expect(wrapper.find('[data-slot="signature-canvas"]').attributes('height')).toBe('200');
        expect(clearRectSpy).toHaveBeenLastCalledWith(0, 0, 520, 200);

        wrapper.unmount();
    });
});

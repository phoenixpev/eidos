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
        vi.restoreAllMocks();
    });

    it('draws strokes on canvas, emits PNG wire payload with consentText, and supports undo and clear', async () => {
        const ctx = makeMockCanvasContext();
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(ctx);
        vi.spyOn(HTMLCanvasElement.prototype, 'toDataURL').mockReturnValue(
            'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAAB',
        );

        const wrapper = mount(SignatureField, {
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

        const canvas = wrapper.find('[data-slot="signature-canvas"]');
        expect(canvas.attributes('role')).toBe('img');
        expect(canvas.attributes('aria-label')).toContain('Applicant Signature');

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
        expect(emissions?.[emissions.length - 1]?.[0]).toBeNull();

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
        expect(emissions?.[emissions.length - 1]?.[0]).toBeNull();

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

        const typedInput = wrapper.find('[data-slot="signature-typed-input"]');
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

        // Switch back to Draw tab and verify requireTypedName field renders
        await typeTab?.trigger('keydown', { key: 'ArrowLeft' });
        await nextTick();
        expect(drawTab?.attributes('aria-selected')).toBe('true');
        expect(wrapper.find('#sig-svg-signer-name').exists()).toBe(true);

        wrapper.unmount();
    });

    it('rejects unsafe preview URLs in incoming modelValue', () => {
        const wrapper = mount(SignatureField, {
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

        expect(wrapper.find('img').exists()).toBe(false);
        wrapper.unmount();
    });
});

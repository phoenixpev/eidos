import { describe, expect, it } from 'vitest';
import {
    AmbiguousFormError,
    FieldNotFillableError,
    FieldNotFoundError,
    FormSelectors,
    OptionNotFoundError,
    RepeaterLimitError,
    StrayFormRequestError,
    actionSelector,
    escapeCssAttrValue,
    fieldSelector,
    flattenFillData,
    formSelector,
    isFillDateRange,
    isFillFile,
    isFillOptionRef,
    optionValueSelector,
    repeaterItemSelector,
    repeaterSelector,
    stepSelector,
} from '@eidos/laravel-forms/testing';
import { createFakeFormHttp, defineTestSchema } from '@eidos/laravel-forms/testing/vitest';

describe('@eidos/laravel-forms testing helpers', () => {
    it('builds escaped CSS selectors and clamps repeater indices', () => {
        expect(escapeCssAttrValue('a"b\\c')).toBe('a\\"b\\\\c');
        expect(formSelector()).toBe(FormSelectors.formRoot);
        expect(formSelector('order"1')).toBe('[data-form-id="order\\"1"]');
        expect(fieldSelector('customer.name')).toBe('[data-form-field="customer.name"]');
        expect(repeaterSelector('items')).toBe('[data-form-repeater="items"]');
        expect(repeaterItemSelector(-3)).toBe('[data-form-repeater-item="0"]');
        expect(repeaterItemSelector(2.9)).toBe('[data-form-repeater-item="2"]');
        expect(optionValueSelector('tier-a')).toBe('[data-form-option-value="tier-a"]');
        expect(stepSelector('review')).toBe('[data-form-step="review"]');
        expect(actionSelector('ai-suggest')).toBe('[data-form-action="ai-suggest"]');
    });

    it('detects leaf fill types and flattens nested FillData without prototype pollution', () => {
        const optionRef = { $label: 'Enterprise' };
        const file = { name: 'doc.pdf', mimeType: 'application/pdf', buffer: new Uint8Array([1, 2]) };
        const range = { start: '2026-01-01', end: '2026-01-31' };

        expect(isFillOptionRef(optionRef)).toBe(true);
        expect(isFillOptionRef({ other: 'x' })).toBe(false);
        expect(isFillFile(file)).toBe(true);
        expect(isFillDateRange(range)).toBe(true);

        const raw: Record<string, unknown> = {
            customer: { name: 'Ada', tier: optionRef },
            dates: range,
            upload: file,
            tags: ['a', 'b'],
        };
        Object.defineProperty(raw, '__proto__', { value: { polluted: true }, enumerable: true });

        const flat = flattenFillData(raw as Parameters<typeof flattenFillData>[0]);
        expect(Array.from(flat.entries())).toEqual([
            ['customer.name', 'Ada'],
            ['customer.tier', optionRef],
            ['dates', range],
            ['upload', file],
            ['tags', ['a', 'b']],
        ]);
        expect(flat.has('__proto__')).toBe(false);
    });

    it('exposes descriptive testing error classes', () => {
        expect(new FieldNotFoundError('email', 'step_1').message).toContain('email');
        expect(new OptionNotFoundError('country', 'ZZ').message).toContain('ZZ');
        expect(new FieldNotFillableError('heading', 'heading').component).toBe('heading');
        expect(new AmbiguousFormError(['a', 'b']).formIds).toEqual(['a', 'b']);
        expect(new RepeaterLimitError('items', 5, 3).maxItems).toBe(3);
    });

    it('throws StrayFormRequestError on unmocked requests and supports mocked routes/options/validation', async () => {
        const http = createFakeFormHttp();

        await expect(http.dispatch('lookup', { field: 'zip', body: {} })).rejects.toThrow(
            StrayFormRequestError,
        );
        await expect(
            http.fetch('/_fake/options/country', { method: 'POST', body: JSON.stringify({}) }),
        ).rejects.toThrow(StrayFormRequestError);
        await expect(http.fetch('https://example.com/unexpected')).rejects.toThrow(
            StrayFormRequestError,
        );

        http.options('country', ({ search }) =>
            [{ value: 'US', label: 'United States' }].filter((item) =>
                item.label.toLowerCase().includes(search.toLowerCase()),
            ),
        );
        const optionsRes = await http.fetch('/_fake/options/country', {
            method: 'POST',
            body: JSON.stringify({ search: 'united' }),
        });
        expect(optionsRes.status).toBe(200);
        expect(await optionsRes.json()).toEqual({
            data: [{ value: 'US', label: 'United States' }],
            meta: { current_page: 1, per_page: 1, has_more: false, total: 1 },
        });

        http.validationErrors({ email: ['Invalid email address.'] });
        const invalidRes = await http.fetch('/_fake/validate', {
            method: 'POST',
            body: JSON.stringify({ email: 'bad' }),
        });
        expect(invalidRes.status).toBe(422);
        expect(await invalidRes.json()).toEqual({
            status: 422,
            errors: { email: ['Invalid email address.'] },
        });

        http.on('submit', () => ({ ok: true, reference: 'REF-1' }));
        const submitRes = await http.fetch('/_fake/submit', {
            method: 'POST',
            body: JSON.stringify({ email: 'ada@example.com' }),
        });
        expect(await submitRes.json()).toEqual({ ok: true, reference: 'REF-1' });

        http.preventStrayRequests(false);
        const relaxedRes = await http.fetch('https://example.com/allowed-when-relaxed');
        expect(relaxedRes.status).toBe(200);
        expect(await relaxedRes.json()).toEqual({ ok: true });

        expect(http.calls.length).toBe(5);
        expect(defineTestSchema({ schema: [] }).endpoint.url).toBe('/_fake/submit');
    });
});

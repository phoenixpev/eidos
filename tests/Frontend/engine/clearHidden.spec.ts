import { describe, expect, it } from 'vitest';
import {
    applyClearHiddenToSnapshot,
    collectHiddenFieldsToClear,
    getClearedValue,
} from '@/engine/clearHidden';
import type { ContainerSchema, DisplaySchema, FieldSchema, SchemaNode } from '@/types';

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
        columnSpan: null,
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

function makeContainer(overrides: Partial<ContainerSchema> = {}): ContainerSchema {
    return {
        nodeType: 'container',
        component: 'section',
        name: 'section',
        path: 'section',
        label: 'Section',
        description: null,
        icon: null,
        columnSpan: null,
        columnStart: null,
        disabled: false,
        readonly: false,
        conditions: {
            visible: null,
            disabled: null,
            readonly: null,
        },
        props: {},
        children: [],
        ...overrides,
    };
}

function makeDisplay(overrides: Partial<DisplaySchema> = {}): DisplaySchema {
    return {
        nodeType: 'display',
        component: 'alert',
        name: 'notice',
        path: 'notice',
        columnSpan: null,
        conditions: { visible: null },
        overrides: [],
        props: { variant: 'info', body: 'Hello' },
        ...overrides,
    };
}

describe('getClearedValue', () => {
    it('returns [] for multi-value components and null for single scalar fields', () => {
        expect(getClearedValue(makeField({ component: 'multi-select' }))).toEqual([]);
        expect(getClearedValue(makeField({ component: 'checkbox-group' }))).toEqual([]);
        expect(getClearedValue(makeField({ component: 'tag-input' }))).toEqual([]);
        expect(getClearedValue(makeField({ component: 'text' }))).toBeNull();
        expect(getClearedValue(makeField({ component: 'select' }))).toBeNull();
    });

    it('returns null for single file/image uploads and [] for multiple file/image uploads', () => {
        expect(getClearedValue(makeField({ component: 'file', props: { multiple: false } }))).toBeNull();
        expect(getClearedValue(makeField({ component: 'file', props: {} }))).toBeNull();
        expect(getClearedValue(makeField({ component: 'file', props: { multiple: true } }))).toEqual([]);

        expect(getClearedValue(makeField({ component: 'image', props: { multiple: false } }))).toBeNull();
        expect(getClearedValue(makeField({ component: 'image', props: {} }))).toBeNull();
        expect(getClearedValue(makeField({ component: 'image', props: { multiple: true } }))).toEqual([]);
    });
});

describe('collectHiddenFieldsToClear policies', () => {
    const schema: SchemaNode[] = [
        makeDisplay(),
        makeField({
            name: 'toggle',
            path: 'toggle',
            component: 'toggle',
        }),
        makeField({
            name: 'on_hidden_field',
            path: 'on_hidden_field',
            clearWhenHidden: 'on_hidden',
            conditions: {
                visible: { op: 'is_true', field: 'toggle' },
                disabled: null,
                readonly: null,
                required: null,
                fetch: null,
            },
        }),
        makeField({
            name: 'on_hidden_container_field',
            path: 'on_hidden_container_field',
            clearWhenHidden: 'on_hidden_container',
            conditions: {
                visible: { op: 'is_true', field: 'toggle' },
                disabled: null,
                readonly: null,
                required: null,
                fetch: null,
            },
        }),
        makeField({
            name: 'on_submit_field',
            path: 'on_submit_field',
            clearWhenHidden: 'on_submit',
            component: 'multi-select',
            conditions: {
                visible: { op: 'is_true', field: 'toggle' },
                disabled: null,
                readonly: null,
                required: null,
                fetch: null,
            },
        }),
        makeField({
            name: 'never_field',
            path: 'never_field',
            clearWhenHidden: 'never',
            conditions: {
                visible: { op: 'is_true', field: 'toggle' },
                disabled: null,
                readonly: null,
                required: null,
                fetch: null,
            },
        }),
        makeContainer({
            name: 'details',
            path: 'details',
            conditions: {
                visible: { op: 'is_true', field: 'show_details' },
                disabled: null,
                readonly: null,
            },
            children: [
                makeField({
                    name: 'inside_container',
                    path: 'inside_container',
                    clearWhenHidden: 'on_hidden_container',
                }),
                makeField({
                    name: 'inside_never',
                    path: 'inside_never',
                    clearWhenHidden: 'never',
                }),
                makeField({
                    name: 'avatar',
                    path: 'avatar',
                    component: 'image',
                    clearWhenHidden: 'on_hidden',
                    props: { multiple: false },
                }),
                makeField({
                    name: 'gallery',
                    path: 'gallery',
                    component: 'image',
                    clearWhenHidden: 'on_hidden',
                    props: { multiple: true },
                }),
            ],
        }),
    ];

    it('clears only on_hidden and children of hidden containers during live phase', () => {
        const entries = collectHiddenFieldsToClear(
            schema,
            { toggle: false, show_details: false },
            { formDefault: 'on_submit', phase: 'live' },
        );

        expect(entries).toEqual([
            { path: 'on_hidden_field', clearedValue: null },
            { path: 'inside_container', clearedValue: null },
            { path: 'avatar', clearedValue: null },
            { path: 'gallery', clearedValue: [] },
        ]);
    });

    it('clears on_hidden, on_hidden_container, and on_submit during submit phase while preserving never', () => {
        const entries = collectHiddenFieldsToClear(
            schema,
            { toggle: false, show_details: false },
            { formDefault: 'on_submit', phase: 'submit' },
        );

        expect(entries).toEqual([
            { path: 'on_hidden_field', clearedValue: null },
            { path: 'on_hidden_container_field', clearedValue: null },
            { path: 'on_submit_field', clearedValue: [] },
            { path: 'inside_container', clearedValue: null },
            { path: 'avatar', clearedValue: null },
            { path: 'gallery', clearedValue: [] },
        ]);
    });

    it('clears nothing when all fields and containers are visible', () => {
        const entries = collectHiddenFieldsToClear(
            schema,
            { toggle: true, show_details: true },
            { formDefault: 'on_hidden', phase: 'submit' },
        );

        expect(entries).toEqual([]);
    });

    it('falls back to formDefault when field clearWhenHidden is null', () => {
        const node = makeField({
            name: 'vat',
            path: 'vat',
            clearWhenHidden: null,
            conditions: {
                visible: { op: 'is_true', field: 'is_business' },
                disabled: null,
                readonly: null,
                required: null,
                fetch: null,
            },
        });

        expect(
            collectHiddenFieldsToClear([node], { is_business: false }, { formDefault: 'on_hidden', phase: 'live' }),
        ).toEqual([{ path: 'vat', clearedValue: null }]);
        expect(
            collectHiddenFieldsToClear([node], { is_business: false }, { formDefault: 'on_submit', phase: 'live' }),
        ).toEqual([]);
        expect(
            collectHiddenFieldsToClear([node], { is_business: false }, { formDefault: 'never', phase: 'submit' }),
        ).toEqual([]);
    });

    it('supports relative $. and ../ conditions inside repeater rows', () => {
        const repeaterSchema: SchemaNode[] = [
            makeContainer({
                component: 'repeater',
                name: 'items',
                path: 'items',
                conditions: {
                    visible: { op: 'is_true', field: 'include_items' },
                    disabled: null,
                    readonly: null,
                },
                children: [
                    makeField({
                        name: 'discount_code',
                        path: '$.discount_code',
                        clearWhenHidden: 'on_hidden',
                        conditions: {
                            visible: {
                                and: [
                                    { op: 'is_true', field: '$.apply_discount' },
                                    { op: 'equals', field: '../currency', value: 'USD' },
                                ],
                            },
                            disabled: null,
                            readonly: null,
                            required: null,
                            fetch: null,
                        },
                    }),
                ],
            }),
        ];

        const entries = collectHiddenFieldsToClear(
            repeaterSchema,
            {
                include_items: true,
                currency: 'USD',
                items: [
                    { apply_discount: true, discount_code: 'SAVE10' },
                    { apply_discount: false, discount_code: 'STALE' },
                ],
            },
            { formDefault: 'on_submit', phase: 'live' },
        );

        expect(entries).toEqual([{ path: 'items.1.discount_code', clearedValue: null }]);

        const hiddenRepeater = collectHiddenFieldsToClear(
            repeaterSchema,
            {
                include_items: false,
                currency: 'USD',
                items: [{ apply_discount: true, discount_code: 'SAVE10' }],
            },
            { formDefault: 'on_submit', phase: 'submit' },
        );
        expect(hiddenRepeater).toEqual([{ path: 'items', clearedValue: [] }]);
    });

    it('applyClearHiddenToSnapshot clones state without mutating the original input', () => {
        const original: Record<string, unknown> = {
            toggle: false,
            show_details: false,
            on_hidden_field: 'secret-1',
            on_submit_field: ['a', 'b'],
            never_field: 'keep-me',
            avatar: { token: 'tmp_1', name: 'a.png', size: 10, mime: 'image/png' },
            gallery: [{ token: 'tmp_2', name: 'b.png', size: 20, mime: 'image/png' }],
            inside_container: 'gone',
            inside_never: 'stays',
        };

        const snapshot = applyClearHiddenToSnapshot(schema, original, 'on_submit');

        expect(snapshot.on_hidden_field).toBeNull();
        expect(snapshot.on_submit_field).toEqual([]);
        expect(snapshot.never_field).toBe('keep-me');
        expect(snapshot.avatar).toBeNull();
        expect(snapshot.gallery).toEqual([]);
        expect(snapshot.inside_container).toBeNull();
        expect(snapshot.inside_never).toBe('stays');

        // Original object remains untouched so on_submit never wipes in-memory inputs
        expect(original.on_hidden_field).toBe('secret-1');
        expect(original.on_submit_field).toEqual(['a', 'b']);
        expect(original.gallery).toHaveLength(1);
    });
});

describe('applyClearHiddenToSnapshot cascade clearing', () => {
    it('cascades reverse-declared 3-group prefixed conditions to clear both b.tier and c.vat', () => {
        const cascadeSchema: SchemaNode[] = [
            makeContainer({
                component: 'group',
                name: 'group_c',
                path: 'c',
                children: [
                    makeField({
                        name: 'vat',
                        path: 'c.vat',
                        clearWhenHidden: 'on_submit',
                        conditions: {
                            visible: { op: 'equals', field: 'b.tier', value: 'enterprise' },
                            disabled: null,
                            readonly: null,
                            required: null,
                            fetch: null,
                        },
                    }),
                    makeField({
                        name: 'country',
                        path: 'c.country',
                        clearWhenHidden: 'on_submit',
                    }),
                ],
            }),
            makeContainer({
                component: 'group',
                name: 'group_b',
                path: 'b',
                conditions: {
                    visible: { op: 'equals', field: 'a.mode', value: 'business' },
                    disabled: null,
                    readonly: null,
                },
                children: [
                    makeField({
                        name: 'tier',
                        path: 'b.tier',
                        clearWhenHidden: 'on_submit',
                    }),
                ],
            }),
            makeContainer({
                component: 'group',
                name: 'group_a',
                path: 'a',
                children: [
                    makeField({
                        name: 'mode',
                        path: 'a.mode',
                    }),
                ],
            }),
        ];

        const hiddenState: Record<string, unknown> = {
            a: { mode: 'personal' },
            b: { tier: 'enterprise' },
            c: { vat: 'GB123', country: 'GB' },
        };

        const snapshot = applyClearHiddenToSnapshot(cascadeSchema, hiddenState, 'on_submit');

        expect(snapshot).toEqual({
            a: { mode: 'personal' },
            b: { tier: null },
            c: { vat: null, country: 'GB' },
        });
        expect(hiddenState).toEqual({
            a: { mode: 'personal' },
            b: { tier: 'enterprise' },
            c: { vat: 'GB123', country: 'GB' },
        });

        const visibleState: Record<string, unknown> = {
            a: { mode: 'business' },
            b: { tier: 'enterprise' },
            c: { vat: 'GB123', country: 'GB' },
        };
        expect(applyClearHiddenToSnapshot(cascadeSchema, visibleState, 'on_submit')).toEqual(
            visibleState,
        );
    });

    it('terminates cleanly on cyclic cross-group visibility conditions', () => {
        const cyclicSchema: SchemaNode[] = [
            makeContainer({
                component: 'group',
                name: 'group_a',
                path: 'a',
                children: [
                    makeField({
                        name: 'x',
                        path: 'a.x',
                        clearWhenHidden: 'on_submit',
                        conditions: {
                            visible: { op: 'empty', field: 'b.y' },
                            disabled: null,
                            readonly: null,
                            required: null,
                            fetch: null,
                        },
                    }),
                ],
            }),
            makeContainer({
                component: 'group',
                name: 'group_b',
                path: 'b',
                children: [
                    makeField({
                        name: 'y',
                        path: 'b.y',
                        clearWhenHidden: 'on_submit',
                        conditions: {
                            visible: { op: 'empty', field: 'a.x' },
                            disabled: null,
                            readonly: null,
                            required: null,
                            fetch: null,
                        },
                    }),
                ],
            }),
        ];

        const bothFilled: Record<string, unknown> = {
            a: { x: 'alpha' },
            b: { y: 'beta' },
        };
        expect(applyClearHiddenToSnapshot(cyclicSchema, bothFilled, 'on_submit')).toEqual({
            a: { x: null },
            b: { y: null },
        });
        expect(bothFilled).toEqual({
            a: { x: 'alpha' },
            b: { y: 'beta' },
        });

        const oneEmpty: Record<string, unknown> = {
            a: { x: 'alpha' },
            b: { y: '' },
        };
        expect(applyClearHiddenToSnapshot(cyclicSchema, oneEmpty, 'on_submit')).toEqual({
            a: { x: 'alpha' },
            b: { y: null },
        });
    });

    it('exits without materializing spurious absent null keys when fields are already cleared', () => {
        const alreadyClearedSchema: SchemaNode[] = [
            makeField({ name: 'show', path: 'show', component: 'toggle' }),
            makeField({
                name: 'cleared_text',
                path: 'cleared_text',
                clearWhenHidden: 'on_submit',
                conditions: {
                    visible: { op: 'is_true', field: 'show' },
                    disabled: null,
                    readonly: null,
                    required: null,
                    fetch: null,
                },
            }),
            makeField({
                name: 'cleared_tags',
                path: 'cleared_tags',
                component: 'multi-select',
                clearWhenHidden: 'on_submit',
                conditions: {
                    visible: { op: 'is_true', field: 'show' },
                    disabled: null,
                    readonly: null,
                    required: null,
                    fetch: null,
                },
            }),
            makeField({
                name: 'absent_text',
                path: 'absent_text',
                clearWhenHidden: 'on_submit',
                conditions: {
                    visible: { op: 'is_true', field: 'show' },
                    disabled: null,
                    readonly: null,
                    required: null,
                    fetch: null,
                },
            }),
            makeContainer({
                component: 'group',
                name: 'absent_group',
                path: 'absent_group',
                conditions: {
                    visible: { op: 'is_true', field: 'show' },
                    disabled: null,
                    readonly: null,
                },
                children: [
                    makeField({
                        name: 'note',
                        path: 'absent_group.note',
                        clearWhenHidden: 'on_submit',
                    }),
                ],
            }),
        ];

        const state: Record<string, unknown> = {
            show: false,
            cleared_text: null,
            cleared_tags: [],
        };

        const snapshot = applyClearHiddenToSnapshot(alreadyClearedSchema, state, 'on_submit');

        expect(snapshot).toEqual({
            show: false,
            cleared_text: null,
            cleared_tags: [],
        });
        expect('absent_text' in snapshot).toBe(false);
        expect('absent_group' in snapshot).toBe(false);
        expect(Object.keys(snapshot)).toEqual(['show', 'cleared_text', 'cleared_tags']);
    });
});

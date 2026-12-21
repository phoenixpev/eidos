import { describe, expect, it } from 'vitest';
import {
    REDACTED_MASK,
    collectRedactedPaths,
    isEncryptedEnvelope,
    isPathRedacted,
    redactValues,
    type FormSchemaWithDev,
} from '@/engine/redact';
import type { ContainerSchema, FieldSchema } from '@/types';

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

function makeSchema(overrides: Partial<FormSchemaWithDev> = {}): FormSchemaWithDev {
    return {
        id: 'test-form',
        version: 1,
        contextToken: 'tok_secret_value',
        errorBag: 'default',
        mode: 'single_page',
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
            endpoint: '/precog',
            debounceMs: 300,
        },
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 1000,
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
        ...overrides,
    };
}

describe('REDACTED_MASK', () => {
    it('matches PHP Redactor::MASK byte-for-byte', () => {
        expect(REDACTED_MASK).toBe('[REDACTED]');
    });
});

describe('isEncryptedEnvelope', () => {
    it('matches only exact { __fb_enc: string } envelopes', () => {
        expect(isEncryptedEnvelope({ __fb_enc: 'eyJpdiI6IjEyMyJ9' })).toBe(true);
        expect(isEncryptedEnvelope({ __fb_enc: '' })).toBe(true);

        expect(isEncryptedEnvelope('plain')).toBe(false);
        expect(isEncryptedEnvelope(null)).toBe(false);
        expect(isEncryptedEnvelope(['__fb_enc'])).toBe(false);
        expect(isEncryptedEnvelope({ __fb_enc: 123 })).toBe(false);
        expect(isEncryptedEnvelope({ __fb_enc: 'abc', extra: 'value' })).toBe(false);
    });
});

describe('collectRedactedPaths', () => {
    it('merges server dev.redactedPaths with recursive password fields and wildcard repeaters', () => {
        const schema = makeSchema({
            dev: {
                inspectorEnabled: true,
                redactedPaths: ['api_secret', 'items.*.token', 'password', '__proto__.bad', '  '],
                fakeDataEndpoint: '/_form-builder/test-form/dev/fake-data',
            },
            schema: [
                makeField({ name: 'password', path: 'password', component: 'password' }),
                makeField({ name: 'title', path: 'title', component: 'text' }),
                makeContainer({
                    component: 'group',
                    name: 'security',
                    path: 'security',
                    children: [
                        makeField({
                            name: 'pin',
                            path: 'security.pin',
                            component: 'password',
                        }),
                    ],
                }),
                makeContainer({
                    component: 'repeater',
                    name: 'items',
                    path: 'items',
                    children: [
                        makeField({
                            name: 'secret',
                            path: '$.secret',
                            component: 'password',
                        }),
                    ],
                }),
                makeContainer({
                    component: 'table_repeater',
                    name: 'credentials',
                    path: 'credentials',
                    children: [
                        makeField({
                            name: 'passcode',
                            path: 'credentials.passcode',
                            component: 'password',
                        }),
                    ],
                }),
                makeContainer({
                    component: 'block_builder',
                    name: 'blocks',
                    path: 'blocks',
                    props: {
                        typeKey: 'type',
                        dataKey: 'data',
                        blocks: [
                            {
                                type: 'webhook',
                                label: 'Webhook',
                                description: null,
                                icon: null,
                                maxInstances: null,
                                conditions: { visible: null },
                                children: [
                                    makeField({
                                        name: 'signing_key',
                                        path: '$.signing_key',
                                        component: 'password',
                                    }),
                                ],
                            },
                        ],
                    },
                    children: [],
                }),
            ],
        });

        expect(collectRedactedPaths(schema)).toEqual([
            'api_secret',
            'items.*.token',
            'password',
            'security.pin',
            'items.*.secret',
            'credentials.*.passcode',
            'blocks.*.data.signing_key',
        ]);
    });

    it('works cleanly when schema.dev is omitted', () => {
        const schema = makeSchema({
            schema: [makeField({ name: 'pw', path: 'pw', component: 'password' })],
        });

        expect(collectRedactedPaths(schema)).toEqual(['pw']);
    });

    it('collects fields marked with props.sensitive === true across top-level, repeaters, and block_builder', () => {
        const schema = makeSchema({
            schema: [
                makeField({
                    name: 'api_key',
                    path: 'api_key',
                    component: 'text',
                    props: { sensitive: true },
                }),
                makeField({
                    name: 'public_note',
                    path: 'public_note',
                    component: 'text',
                    props: { sensitive: false },
                }),
                makeContainer({
                    component: 'repeater',
                    name: 'tokens',
                    path: 'tokens',
                    children: [
                        makeField({
                            name: 'value',
                            path: '$.value',
                            component: 'text',
                            props: { sensitive: true },
                        }),
                    ],
                }),
                makeContainer({
                    component: 'block_builder',
                    name: 'blocks',
                    path: 'blocks',
                    props: {
                        typeKey: 'type',
                        dataKey: 'data',
                        blocks: [
                            {
                                type: 'auth',
                                label: 'Auth',
                                description: null,
                                icon: null,
                                maxInstances: null,
                                conditions: { visible: null },
                                children: [
                                    makeField({
                                        name: 'bearer',
                                        path: '$.bearer',
                                        component: 'text',
                                        props: { sensitive: true },
                                    }),
                                ],
                            },
                        ],
                    },
                    children: [],
                }),
            ],
        });

        expect(collectRedactedPaths(schema)).toEqual([
            'api_key',
            'tokens.*.value',
            'blocks.*.data.bearer',
        ]);
    });
});

describe('isPathRedacted', () => {
    it('supports exact paths, * wildcards, and nested descendants without prefix collisions', () => {
        const patterns = ['password', 'api_secret', 'items.*.secret', 'credentials'];

        expect(isPathRedacted('password', patterns)).toBe(true);
        expect(isPathRedacted('password_confirmation', patterns)).toBe(false);
        expect(isPathRedacted('api_secret', patterns)).toBe(true);
        expect(isPathRedacted('items.0.secret', patterns)).toBe(true);
        expect(isPathRedacted('items.12.secret', patterns)).toBe(true);
        expect(isPathRedacted('items.0.title', patterns)).toBe(false);
        expect(isPathRedacted('credentials.key', patterns)).toBe(true);
        expect(isPathRedacted('title', patterns)).toBe(false);
        expect(isPathRedacted('', patterns)).toBe(false);
        expect(isPathRedacted('password', [])).toBe(false);
    });
});

describe('redactValues', () => {
    it('masks exact paths, wildcard repeater paths, and { __fb_enc } envelopes without mutating input', () => {
        const createdAt = new Date('2026-06-15T12:00:00.000Z');
        const original = {
            title: 'Public title',
            password: 'super-secret-password',
            password_confirmation: 'confirm-value',
            api_secret: 'sk_live_123456',
            recovery_note: { __fb_enc: 'eyJpdiI6ImFiYyIsInZhbHVlIjoieHl6In0=' },
            created_at: createdAt,
            items: [
                { name: 'Row 1', secret: 'row-1-secret' },
                { name: 'Row 2' },
                { name: 'Row 3', note: { __fb_enc: 'cipher-row-3' } },
            ],
        };

        const redacted = redactValues(original, ['password', 'api_secret', 'items.*.secret']);

        expect(redacted).toEqual({
            title: 'Public title',
            password: '[REDACTED]',
            password_confirmation: 'confirm-value',
            api_secret: '[REDACTED]',
            recovery_note: '[REDACTED]',
            created_at: new Date('2026-06-15T12:00:00.000Z'),
            items: [
                { name: 'Row 1', secret: '[REDACTED]' },
                { name: 'Row 2' },
                { name: 'Row 3', note: '[REDACTED]' },
            ],
        });

        // Absent key on sibling repeater row must not be materialized.
        expect('secret' in (redacted.items[1] ?? {})).toBe(false);

        // Original object and nested arrays remain unmutated.
        expect(original.password).toBe('super-secret-password');
        expect(original.api_secret).toBe('sk_live_123456');
        expect(original.recovery_note).toEqual({ __fb_enc: 'eyJpdiI6ImFiYyIsInZhbHVlIjoieHl6In0=' });
        expect(original.items[0]?.secret).toBe('row-1-secret');
        expect(redacted.created_at).not.toBe(createdAt);
    });

    it('masks { __fb_enc } envelopes even when redactedPaths is empty', () => {
        const result = redactValues(
            { ok: true, secret: { __fb_enc: 'ciphertext' } },
            [],
        );

        expect(result).toEqual({ ok: true, secret: '[REDACTED]' });
    });

    it('handles circular references without throwing', () => {
        const node: Record<string, unknown> = { title: 'loop', password: 'pw' };
        node.self = node;

        const result = redactValues(node, ['password']);

        expect(result.title).toBe('loop');
        expect(result.password).toBe('[REDACTED]');
        expect(result.self).toBe('[Circular]');
    });

    it('returns primitives directly', () => {
        expect(redactValues('hello', ['password'])).toBe('hello');
        expect(redactValues(42, ['password'])).toBe(42);
        expect(redactValues(null, ['password'])).toBeNull();
        expect(redactValues(undefined, ['password'])).toBeUndefined();
    });
});

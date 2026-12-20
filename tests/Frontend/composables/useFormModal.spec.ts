import { mount } from '@vue/test-utils';
import { defineComponent, h } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    useFormModal,
    type UseFormModalOptions,
    type UseFormModalReturn,
} from '@/composables/useFormModal';
import type { FormSchema } from '@/types';

function makeSchema(): FormSchema {
    return {
        id: 'modal-schema-form',
        version: 1,
        contextToken: 'tok_loaded',
        errorBag: 'modal-schema-form',
        mode: 'modal',
        endpoint: { url: '/items', method: 'POST' },
        ui: {
            theme: 'default',
            density: 'comfortable',
            columns: 12,
            gap: 4,
            labelPosition: 'top',
            showProgress: true,
            dirtyGuard: true,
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
            debounceMs: 350,
        },
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 1500,
            endpoint: null,
            ttlHours: 72,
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
    };
}

function readHeader(headers: HeadersInit | undefined, name: string): string | undefined {
    if (!headers) {
        return undefined;
    }
    if (headers instanceof Headers) {
        return headers.get(name) ?? undefined;
    }
    if (Array.isArray(headers)) {
        const lower = name.toLowerCase();
        const found = headers.find(([k]) => k.toLowerCase() === lower);
        return found?.[1];
    }
    const lower = name.toLowerCase();
    for (const [k, v] of Object.entries(headers)) {
        if (k.toLowerCase() === lower) {
            return v;
        }
    }
    return undefined;
}

function mountFormModal(options: UseFormModalOptions = {}): {
    modal: UseFormModalReturn;
    unmount: () => void;
} {
    let controller!: UseFormModalReturn;
    const Host = defineComponent({
        setup() {
            controller = useFormModal(options);
            return () => h('div');
        },
    });
    const wrapper = mount(Host);
    return {
        modal: controller,
        unmount: () => wrapper.unmount(),
    };
}

describe('useFormModal', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('sends lazy schema context token solely via X-Form-Context-Token header and never appends ?token= to URL', async () => {
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(
                new Response(JSON.stringify({ message: 'Temporary error' }), {
                    status: 500,
                    headers: { 'content-type': 'application/json' },
                }),
            )
            .mockResolvedValueOnce(
                new Response(JSON.stringify(makeSchema()), {
                    status: 200,
                    headers: { 'content-type': 'application/json' },
                }),
            );
        vi.stubGlobal('fetch', fetchMock);

        const { modal, unmount } = mountFormModal({
            lazy: {
                url: '/_form-builder/modal-schema-form/schema?mode=edit',
                token: 'secret_schema_token_123',
            },
        });

        await modal.open();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const firstCall = fetchMock.mock.calls[0];
        expect(firstCall).toBeDefined();
        expect(String(firstCall?.[0])).toBe('/_form-builder/modal-schema-form/schema?mode=edit');
        expect(String(firstCall?.[0])).not.toContain('token=');
        expect(readHeader(firstCall?.[1]?.headers, 'X-Form-Context-Token')).toBe(
            'secret_schema_token_123',
        );

        await modal.retry();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        const retryCall = fetchMock.mock.calls[1];
        expect(retryCall).toBeDefined();
        expect(String(retryCall?.[0])).toBe('/_form-builder/modal-schema-form/schema?mode=edit');
        expect(String(retryCall?.[0])).not.toContain('token=');
        expect(readHeader(retryCall?.[1]?.headers, 'X-Form-Context-Token')).toBe(
            'secret_schema_token_123',
        );
        expect(modal.schema.value?.id).toBe('modal-schema-form');
        unmount();
    });
});

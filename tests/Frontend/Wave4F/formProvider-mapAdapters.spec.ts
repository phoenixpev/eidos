import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import FormProvider, { createMergedRegistry } from '@/components/core/FormProvider.vue';
import { useFormBuilderRegistry } from '@/composables/context';
import { createFormBuilder } from '@/plugin';
import { resolveMapAdapterFromRegistry } from '@/plugins/location/mapAdapters';
import { createRegistry } from '@/registry/createRegistry';
import type { FormBuilderRegistry, FormSchema, MapAdapter, MapAdapterInstance } from '@/types';

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue');
    return {
        usePage: () => vue.reactive({ props: { flash: {} } }),
        router: { reload: vi.fn() },
        Link: vue.defineComponent({
            props: { href: { type: String, default: '#' } },
            setup(props, { slots }) {
                return () => vue.h('a', { href: props.href }, slots.default?.());
            },
        }),
        useForm: (initial: Record<string, unknown>) => ({
            ...initial,
            errors: {},
            processing: false,
            validating: false,
            transform() {
                return this;
            },
            withPrecognition() {
                return this;
            },
            withAllErrors() {
                return this;
            },
            setValidationTimeout() {
                return this;
            },
            clearErrors() {},
            validate() {},
            post() {},
            submit() {},
            reset() {},
        }),
    };
});

function makeAdapter(name: string): MapAdapter {
    const instance: MapAdapterInstance = {
        setView: () => undefined,
        getCenter: () => [0, 0],
        setMarker: () => undefined,
        onMoveEnd: () => () => undefined,
        onMarkerDragEnd: () => () => undefined,
        destroy: () => undefined,
    };
    return {
        name,
        mount: async () => instance,
    };
}

function makeMinimalSchema(): FormSchema {
    return {
        id: 'map-adapter-test',
        version: 1,
        contextToken: 'tok_map',
        errorBag: 'map-adapter-test',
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
            endpoint: '',
            debounceMs: 150,
        },
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 1500,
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
        actions: {
            position: 'footer',
            align: 'end',
            items: [],
        },
    };
}

describe('FormProvider mapAdapters propagation', () => {
    it('merges custom mapAdapters in createMergedRegistry without mutating parent', () => {
        const parentAdapter = makeAdapter('leaflet');
        const overrideAdapter = makeAdapter('leaflet');
        const customAdapter = makeAdapter('custom-tiles');

        const parent = createRegistry({
            mapAdapters: { leaflet: parentAdapter },
        });
        const merged = createMergedRegistry(parent, {
            mapAdapters: {
                leaflet: overrideAdapter,
                'custom-tiles': customAdapter,
            },
        });

        expect(merged).not.toBe(parent);
        expect(merged.resolveMapAdapter('leaflet')).toBe(overrideAdapter);
        expect(merged.resolveMapAdapter('custom-tiles')).toBe(customAdapter);
        expect(parent.resolveMapAdapter('leaflet')).toBe(parentAdapter);
        expect(parent.resolveMapAdapter('custom-tiles')).toBeNull();
    });

    it('returns the parent registry instance when no overrides are supplied', () => {
        const parent = createRegistry({
            mapAdapters: { leaflet: makeAdapter('leaflet') },
        });
        const merged = createMergedRegistry(parent, {});

        expect(merged).toBe(parent);
    });

    it('propagates FormProvider mapAdapters prop to descendant consumers', () => {
        const parentLeaflet = makeAdapter('leaflet');
        const customProviderAdapter = makeAdapter('mapbox-custom');
        let capturedRegistry: FormBuilderRegistry | null = null;

        const Consumer = defineComponent({
            name: 'MapAdapterConsumer',
            setup() {
                capturedRegistry = useFormBuilderRegistry();
                return () => h('div', { 'data-slot': 'consumer' });
            },
        });

        const wrapper = mount(FormProvider, {
            props: {
                schema: makeMinimalSchema(),
                mapAdapters: {
                    'mapbox-custom': customProviderAdapter,
                },
            },
            slots: {
                default: () => h(Consumer),
            },
            global: {
                plugins: [
                    createFormBuilder({
                        mapAdapters: { leaflet: parentLeaflet },
                    }),
                ],
            },
        });

        expect(capturedRegistry).not.toBeNull();
        expect(resolveMapAdapterFromRegistry(capturedRegistry, 'mapbox-custom')).toBe(
            customProviderAdapter,
        );
        expect(resolveMapAdapterFromRegistry(capturedRegistry, 'leaflet')).toBe(parentLeaflet);
        expect(resolveMapAdapterFromRegistry(capturedRegistry, 'missing-adapter')).toBeNull();

        wrapper.unmount();
    });
});

import type { Component } from 'vue';
import FormLocationPicker from './location/FormLocationPicker.vue';
import {
    LeafletMapAdapter,
    MapLibreMapAdapter,
    getMapAdapter,
    registerMapAdapter,
    resolveMapAdapterFromRegistry,
} from './location/mapAdapters';
import {
    useLocationPicker,
    type LocationPickerStatus,
    type UseLocationPickerOptions,
    type UseLocationPickerReturn,
} from './location/useLocationPicker';

export const locationPluginComponents = {
    location: FormLocationPicker,
} satisfies Record<string, Component>;

export {
    FormLocationPicker,
    LeafletMapAdapter,
    MapLibreMapAdapter,
    getMapAdapter,
    registerMapAdapter,
    resolveMapAdapterFromRegistry,
    useLocationPicker,
};
export type {
    LocationPickerStatus,
    UseLocationPickerOptions,
    UseLocationPickerReturn,
};

import type { Component } from 'vue';
import FormAddressSearch from './address/FormAddressSearch.vue';
import {
    generateAddressSessionToken,
    useAddressLookup,
    type UseAddressLookupOptions,
    type UseAddressLookupReturn,
} from './address/useAddressLookup';

export const addressPluginComponents = {
    'address-search': FormAddressSearch,
} satisfies Record<string, Component>;

export { FormAddressSearch, generateAddressSessionToken, useAddressLookup };
export type { UseAddressLookupOptions, UseAddressLookupReturn };

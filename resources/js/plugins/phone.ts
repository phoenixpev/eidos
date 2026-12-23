import type { Component } from 'vue';
import FormPhoneInput from './phone/FormPhoneInput.vue';
import {
    usePhoneInput,
    type UsePhoneInputOptions,
    type UsePhoneInputReturn,
} from './phone/usePhoneInput';
import type { CountryPhoneMetadata, LocalizedCountryOption } from './phone/phoneMetadata';

export const phonePluginComponents = {
    phone: FormPhoneInput,
} satisfies Record<string, Component>;

export { FormPhoneInput, usePhoneInput };
export type {
    CountryPhoneMetadata,
    LocalizedCountryOption,
    UsePhoneInputOptions,
    UsePhoneInputReturn,
};

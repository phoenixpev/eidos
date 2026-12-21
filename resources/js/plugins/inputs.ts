import type { Component } from 'vue';
import ColorPickerField from './fields/ColorPickerField.vue';
import KeyValueField from './fields/KeyValueField.vue';
import OtpInputField from './fields/OtpInputField.vue';
import RankingField from './fields/RankingField.vue';
import RatingField from './fields/RatingField.vue';
import SliderField from './fields/SliderField.vue';

export {
    ColorPickerField,
    KeyValueField,
    OtpInputField,
    RankingField,
    RatingField,
    SliderField,
};

export const inputPluginComponents = {
    slider: SliderField,
    rating: RatingField,
    color: ColorPickerField,
    otp: OtpInputField,
    'key-value': KeyValueField,
    ranking: RankingField,
} satisfies Record<string, Component>;

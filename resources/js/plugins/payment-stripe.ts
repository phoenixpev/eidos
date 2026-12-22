import type { Component } from 'vue';
import FormPaymentField from './payment/FormPaymentField.vue';
import {
    formatMinorAmount,
    usePaymentField,
    type PaymentSubmitInterceptor,
    type RegisterSubmitInterceptorFn,
    type StripeLoadFn,
    type UsePaymentFieldOptions,
    type UsePaymentFieldReturn,
} from './payment/usePaymentField';

export const paymentPluginComponents = {
    payment: FormPaymentField,
} satisfies Record<string, Component>;

export { FormPaymentField, formatMinorAmount, usePaymentField };
export type {
    PaymentSubmitInterceptor,
    RegisterSubmitInterceptorFn,
    StripeLoadFn,
    UsePaymentFieldOptions,
    UsePaymentFieldReturn,
};

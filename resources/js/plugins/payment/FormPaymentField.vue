<script lang="ts">
import type { PaymentFieldValue } from '../../types/fields-additional';
import type { FieldComponentProps } from '../../types/schema';
import type {
    RegisterSubmitInterceptorFn,
    StripeLoadFn,
} from './usePaymentField';

export interface PaymentFieldComponentProps extends FieldComponentProps<PaymentFieldValue> {
    loadStripeFn?: StripeLoadFn;
    fetchImpl?: typeof fetch;
    getBotClearance?: () => Promise<string | null | undefined>;
    validateBeforePayment?: () => Promise<boolean>;
    registerSubmitInterceptor?: RegisterSubmitInterceptorFn;
}
</script>

<script setup lang="ts">
import { computed, onBeforeUnmount, useTemplateRef, watch } from 'vue';
import FormClientOnly from '../../components/core/FormClientOnly.vue';
import FieldWrapper from '../../components/fields/shared/FieldWrapper.vue';
import { useOptionalFormRuntime } from '../../composables/context';
import type { PaymentConfig } from '../../types/fields-additional';
import type { FieldSchema } from '../../types/schema';
import { usePaymentField } from './usePaymentField';

const props = defineProps<PaymentFieldComponentProps>();

const emit = defineEmits<{
    'update:modelValue': [value: PaymentFieldValue];
    'confirm-return-submit': [paymentId: string];
}>();

const runtime = useOptionalFormRuntime();

function readPaymentConfig(field: FieldSchema): PaymentConfig {
    const raw =
        (field.props.payment as Partial<PaymentConfig> | undefined) ??
        (field as FieldSchema & { payment?: Partial<PaymentConfig> }).payment;
    return {
        gateway: typeof raw?.gateway === 'string' ? raw.gateway : 'stripe',
        client: raw?.client ?? { publishableKey: '' },
        currency: typeof raw?.currency === 'string' ? raw.currency : 'gbp',
        amount: raw?.amount ?? {
            formula: null,
            dependencies: [],
            quoted: false,
            exponent: 2,
        },
        quoteEndpoint: typeof raw?.quoteEndpoint === 'string' ? raw.quoteEndpoint : '',
        intentEndpoint: typeof raw?.intentEndpoint === 'string' ? raw.intentEndpoint : '',
        returnUrl: typeof raw?.returnUrl === 'string' ? raw.returnUrl : null,
        allowRedirects: raw?.allowRedirects === true,
        captureLater: raw?.captureLater === true,
        lockAmountInputs: raw?.lockAmountInputs !== false,
    };
}

const config = computed<PaymentConfig>(() => readPaymentConfig(props.field));
const mountRef = useTemplateRef<HTMLElement>('paymentMountEl');

const payment = usePaymentField({
    fieldPath: props.field.path,
    config: () => config.value,
    modelValue: () => props.modelValue,
    loadStripeFn: props.loadStripeFn,
    fetchImpl: props.fetchImpl,
    getBotClearance: props.getBotClearance,
    validateBeforePayment: props.validateBeforePayment,
    registerSubmitInterceptor: props.registerSubmitInterceptor,
    onUpdateModelValue: (next) => {
        emit('update:modelValue', next);
    },
});

watch(
    mountRef,
    (el) => {
        void payment.mountElement(el);
    },
    { flush: 'post' },
);

onBeforeUnmount(() => {
    void payment.mountElement(null);
});

function handleConfirmReturnSubmit(): void {
    const id = payment.returnPaymentId.value;
    if (!id) {
        return;
    }
    emit('confirm-return-submit', id);
    if (runtime) {
        void runtime.submit();
    }
}

defineExpose({
    status: payment.status,
    payButtonLabel: payment.payButtonLabel,
    isSubmitDisabled: payment.isSubmitDisabled,
    prepare: payment.prepare,
    focusElement: payment.focusElement,
    refreshQuote: payment.refreshQuote,
});
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :disabled="disabled"
        :readonly="readonly"
        :required="required"
        :loading="loading || payment.status.value === 'loading'"
        :use-fieldset="true"
    >
        <template #default="{ describedBy }">
            <div
                :id="id"
                :data-state="payment.status.value"
                :aria-describedby="describedBy"
                data-slot="payment-field"
                class="w-full space-y-3"
            >
                <!-- Amount display line -->
                <p
                    v-if="payment.formattedAmount.value && payment.status.value !== 'not_required'"
                    aria-live="polite"
                    data-slot="payment-amount"
                    class="text-fb-foreground text-sm font-semibold tabular-nums"
                >
                    Total: {{ payment.formattedAmount.value }}
                </p>

                <!-- Explicit confirmation banner on ?fb_payment= redirect return (NO silent auto-submit) -->
                <div
                    v-if="payment.returnPaymentId.value"
                    role="status"
                    data-slot="payment-return-banner"
                    class="border-fb-success bg-fb-success/10 text-fb-foreground flex flex-wrap items-center justify-between gap-3 rounded-[var(--radius-fb-card)] border p-3 text-sm"
                >
                    <span>Payment received. Finish submitting your form.</span>
                    <button
                        type="button"
                        :disabled="payment.isSubmitDisabled.value"
                        data-slot="payment-return-submit"
                        class="fb-touch-target bg-fb-primary text-fb-primary-foreground focus-visible:ring-fb-ring rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                        @click="handleConfirmReturnSubmit"
                    >
                        Submit
                    </button>
                </div>

                <!-- Not required state -->
                <p
                    v-else-if="payment.status.value === 'not_required'"
                    data-slot="payment-not-required"
                    class="text-fb-muted text-sm"
                >
                    No payment is required for this submission.
                </p>

                <!-- Payment Element mount inside SSR-safe FormClientOnly -->
                <FormClientOnly
                    v-else
                    :height="120"
                    loading-label="Loading payment form..."
                >
                    <div
                        ref="paymentMountEl"
                        data-slot="payment-element-mount"
                        class="border-fb-border bg-fb-surface min-h-[120px] rounded-[var(--radius-fb-input)] border p-3"
                    />
                </FormClientOnly>

                <!-- Locked amount inputs hint after payment succeeds -->
                <p
                    v-if="payment.status.value === 'succeeded' && config.lockAmountInputs"
                    data-slot="payment-locked-hint"
                    class="text-fb-muted text-xs"
                >
                    Locked after payment
                </p>

                <!-- Error region -->
                <p
                    v-if="payment.error.value"
                    role="alert"
                    data-slot="payment-error"
                    class="text-fb-danger text-xs"
                >
                    {{ payment.error.value }}
                </p>

                <!-- Polite status live region -->
                <span
                    class="sr-only"
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                    data-slot="payment-announcement"
                >
                    {{ payment.announcement.value }}
                </span>
            </div>
        </template>
    </FieldWrapper>
</template>

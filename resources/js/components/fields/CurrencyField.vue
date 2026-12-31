<script setup lang="ts">
import { computed, shallowRef, watch } from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import type { FieldComponentProps } from '../../types';
import FieldWrapper from './shared/FieldWrapper.vue';

const props = defineProps<FieldComponentProps<number | string | null>>();
const runtime = useOptionalFormRuntime();
const isNativeOff = computed(() => runtime?.schema.value.validation?.validationMode === 'off');
const nativeRequired = computed<boolean | undefined>(() =>
    isNativeOff.value ? undefined : (props.nativeAttrs?.required ?? props.required),
);

const emit = defineEmits<{
    'update:modelValue': [value: number | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const focused = shallowRef(false);
const draft = shallowRef('');

const currency = computed(() =>
    typeof props.field.props.currency === 'string' && props.field.props.currency.length > 0
        ? props.field.props.currency.toUpperCase()
        : 'USD',
);

const locale = computed(() =>
    typeof props.field.props.locale === 'string' && props.field.props.locale.length > 0
        ? props.field.props.locale
        : 'en-US',
);

const storeInMinorUnits = computed(() => props.field.props.storeInMinorUnits === true);

const precision = computed<number>(() => {
    const raw = props.field.props.precision;
    if (typeof raw === 'number' && Number.isInteger(raw) && raw >= 0) {
        return raw;
    }
    try {
        const opts = new Intl.NumberFormat(locale.value, {
            style: 'currency',
            currency: currency.value,
        }).resolvedOptions();
        return opts.maximumFractionDigits ?? 2;
    } catch {
        return 2;
    }
});

const factor = computed(() => Math.pow(10, precision.value));

const currencySymbol = computed(() => {
    try {
        const parts = new Intl.NumberFormat(locale.value, {
            style: 'currency',
            currency: currency.value,
        }).formatToParts(0);
        return parts.find((part) => part.type === 'currency')?.value ?? currency.value;
    } catch {
        return currency.value;
    }
});

const effectivePrefix = computed(() => props.field.prefix ?? currencySymbol.value);

const majorValue = computed<number | null>(() => {
    if (props.modelValue === null || props.modelValue === undefined || props.modelValue === '') {
        return null;
    }
    const parsed = Number(props.modelValue);
    if (!Number.isFinite(parsed)) {
        return null;
    }
    return storeInMinorUnits.value ? parsed / factor.value : parsed;
});

function formatMajor(value: number | null): string {
    if (value === null) {
        return '';
    }
    return value.toFixed(precision.value);
}

watch(
    majorValue,
    (next) => {
        if (!focused.value) {
            draft.value = formatMajor(next);
        }
    },
    { immediate: true },
);

const minAttr = computed<number | undefined>(() => {
    const raw = props.field.props.min;
    if (typeof raw !== 'number' || !Number.isFinite(raw)) {
        return undefined;
    }
    return storeInMinorUnits.value ? raw / factor.value : raw;
});

const maxAttr = computed<number | undefined>(() => {
    const raw = props.field.props.max;
    if (typeof raw !== 'number' || !Number.isFinite(raw)) {
        return undefined;
    }
    return storeInMinorUnits.value ? raw / factor.value : raw;
});

const stepAttr = computed<string>(() => {
    const raw = props.field.props.step;
    if (typeof raw === 'number' && Number.isFinite(raw) && raw > 0) {
        return String(storeInMinorUnits.value ? raw / factor.value : raw);
    }
    return precision.value === 0 ? '1' : String(1 / factor.value);
});

function parseToStored(rawText: string): number | null {
    const cleaned = rawText.replace(/,/g, '').trim();
    if (cleaned === '') {
        return null;
    }
    const parsed = Number(cleaned);
    if (!Number.isFinite(parsed)) {
        return null;
    }
    if (storeInMinorUnits.value) {
        return Math.round(parsed * factor.value);
    }
    return Number(parsed.toFixed(precision.value));
}

function handleInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    draft.value = target.value;
    if (target.value.trim() === '') {
        emit('update:modelValue', null);
        return;
    }
    const stored = parseToStored(target.value);
    if (stored !== null) {
        emit('update:modelValue', stored);
    }
}

function handleFocus(event: FocusEvent): void {
    focused.value = true;
    draft.value = majorValue.value === null ? '' : String(majorValue.value);
    emit('focus', event);
}

function handleBlur(event: FocusEvent): void {
    focused.value = false;
    const stored = parseToStored(draft.value);
    emit('update:modelValue', stored);
    draft.value =
        stored === null
            ? ''
            : formatMajor(storeInMinorUnits.value ? stored / factor.value : stored);
    emit('blur', event);
}
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :warnings="warnings"
        :positive="positiveMessage"
        :info="infoMessage"
        :actionable-errors="actionableErrors"
        :disabled="disabled"
        :readonly="readonly"
        :required="required"
        :loading="loading"
        :prefix="effectivePrefix"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <input
                :id="id"
                :name="field.path"
                type="number"
                :value="draft"
                :min="props.nativeAttrs?.min ?? minAttr"
                :max="props.nativeAttrs?.max ?? maxAttr"
                :step="props.nativeAttrs?.step ?? stepAttr"
                :placeholder="field.placeholder ?? undefined"
                :disabled="disabled"
                :readonly="readonly"
                :required="nativeRequired"
                :autocomplete="props.nativeAttrs?.autocomplete"
                :enterkeyhint="props.nativeAttrs?.enterkeyhint"
                :inputmode="props.nativeAttrs?.inputmode ?? (precision === 0 ? 'numeric' : 'decimal')"
                :aria-describedby="describedBy"
                :aria-invalid="invalid"
                :aria-required="ariaRequired"
                data-slot="field-input"
                :class="cn(inputClasses, 'tabular-nums')"
                @input="handleInput"
                @focus="handleFocus"
                @blur="handleBlur"
            />
        </template>
        <template v-if="$slots.label" #label="slotProps">
            <slot name="label" v-bind="slotProps" />
        </template>
        <template v-if="$slots.error" #error="slotProps">
            <slot name="error" v-bind="slotProps" />
        </template>
    </FieldWrapper>
</template>

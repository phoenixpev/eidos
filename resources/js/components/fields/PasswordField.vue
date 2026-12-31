<script setup lang="ts">
import { computed, shallowRef } from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import type { FieldComponentProps } from '../../types';
import FieldWrapper from './shared/FieldWrapper.vue';

const props = defineProps<FieldComponentProps<string | null>>();
const runtime = useOptionalFormRuntime();
const isNativeOff = computed(() => runtime?.schema.value.validation?.validationMode === 'off');
const nativeRequired = computed<boolean | undefined>(() =>
    isNativeOff.value ? undefined : (props.nativeAttrs?.required ?? props.required),
);

const emit = defineEmits<{
    'update:modelValue': [value: string | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const revealed = shallowRef(false);

const autocomplete = computed(() =>
    typeof props.field.props.autocomplete === 'string'
        ? props.field.props.autocomplete
        : 'current-password',
);

const revealable = computed(() => props.field.props.revealable !== false);
const showStrengthMeter = computed(() => props.field.props.showStrengthMeter === true);
const maxLength = computed<number | null>(() => {
    const raw = props.field.props.maxLength ?? props.field.props.maxlength;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : null;
});

const rawValue = computed(() => props.modelValue ?? '');

interface StrengthInfo {
    score: number;
    label: string;
    barClass: string;
}

const EMPTY_STRENGTH: StrengthInfo = {
    score: 0,
    label: 'Empty',
    barClass: 'bg-fb-border',
};

const STRENGTH_LEVELS: readonly StrengthInfo[] = [
    EMPTY_STRENGTH,
    { score: 1, label: 'Weak', barClass: 'bg-fb-danger' },
    { score: 2, label: 'Fair', barClass: 'bg-fb-warning' },
    { score: 3, label: 'Good', barClass: 'bg-fb-primary' },
    { score: 4, label: 'Strong', barClass: 'bg-fb-success' },
];

const strength = computed<StrengthInfo>(() => {
    const value = rawValue.value;
    if (!value) {
        return EMPTY_STRENGTH;
    }
    let score = 0;
    if (value.length >= 8) score += 1;
    if (/[a-z]/.test(value) && /[A-Z]/.test(value)) score += 1;
    if (/\d/.test(value)) score += 1;
    if (/[^A-Za-z0-9]/.test(value) || value.length >= 14) score += 1;
    return STRENGTH_LEVELS[Math.min(4, Math.max(1, score))] ?? EMPTY_STRENGTH;
});

function handleInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    emit('update:modelValue', target.value);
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
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <div class="space-y-2">
                <div class="relative flex items-center">
                    <input
                        :id="id"
                        :name="field.path"
                        :type="revealable && revealed ? 'text' : 'password'"
                        :value="rawValue"
                        :placeholder="field.placeholder ?? undefined"
                        :disabled="disabled"
                        :readonly="readonly"
                        :required="nativeRequired"
                        :autocomplete="props.nativeAttrs?.autocomplete ?? autocomplete"
                        :inputmode="props.nativeAttrs?.inputmode"
                        :enterkeyhint="props.nativeAttrs?.enterkeyhint"
                        :spellcheck="props.nativeAttrs?.spellcheck"
                        :maxlength="props.nativeAttrs?.maxlength ?? maxLength ?? undefined"
                        :minlength="props.nativeAttrs?.minlength"
                        :pattern="props.nativeAttrs?.pattern"
                        :aria-describedby="describedBy"
                        :aria-invalid="invalid"
                        :aria-required="ariaRequired"
                        data-slot="field-input"
                        :class="cn(inputClasses, revealable && 'pe-11')"
                        @input="handleInput"
                        @blur="emit('blur', $event)"
                        @focus="emit('focus', $event)"
                    />

                    <button
                        v-if="revealable"
                        type="button"
                        :disabled="disabled"
                        :aria-label="revealed ? 'Hide password' : 'Show password'"
                        :aria-pressed="revealed"
                        class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring absolute end-1 inline-flex items-center justify-center rounded-[var(--radius-fb-input)] p-1.5 disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2"
                        @click="revealed = !revealed"
                    >
                        <svg
                            v-if="revealed"
                            aria-hidden="true"
                            class="size-4"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        >
                            <path d="M9.88 9.88a3 3 0 1 0 4.24 4.24" />
                            <path d="M10.73 5.08A10.43 10.43 0 0 1 12 5c7 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68" />
                            <path d="M6.61 6.61A13.526 13.526 0 0 0 2 12s3 7 10 7a9.74 9.74 0 0 0 5.39-1.61" />
                            <line x1="2" x2="22" y1="2" y2="22" />
                        </svg>
                        <svg
                            v-else
                            aria-hidden="true"
                            class="size-4"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        >
                            <path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z" />
                            <circle cx="12" cy="12" r="3" />
                        </svg>
                    </button>
                </div>

                <div
                    v-if="showStrengthMeter && rawValue.length > 0"
                    class="space-y-1"
                    aria-live="polite"
                >
                    <div class="grid grid-cols-4 gap-1" aria-hidden="true">
                        <span
                            v-for="segment in 4"
                            :key="segment"
                            :class="
                                cn(
                                    'h-1 rounded-full transition-colors motion-safe:duration-150',
                                    segment <= strength.score ? strength.barClass : 'bg-fb-border',
                                )
                            "
                        />
                    </div>
                    <p class="text-fb-muted text-start text-xs">
                        Password strength: <span class="text-fb-foreground font-medium">{{ strength.label }}</span>
                    </p>
                </div>
            </div>
        </template>
        <template v-if="$slots.label" #label="slotProps">
            <slot name="label" v-bind="slotProps" />
        </template>
        <template v-if="$slots.error" #error="slotProps">
            <slot name="error" v-bind="slotProps" />
        </template>
    </FieldWrapper>
</template>

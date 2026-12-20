<script setup lang="ts">
import { computed } from 'vue';
import type { DateRangeValue, FieldComponentProps } from '../../types';
import FieldWrapper from './shared/FieldWrapper.vue';

interface DatePreset {
    label: string;
    start: string;
    end: string;
}

const props = defineProps<FieldComponentProps<DateRangeValue | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: DateRangeValue | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

function normalizeDateValue(raw: unknown): string {
    if (typeof raw !== 'string' || raw.length === 0) {
        return '';
    }
    const trimmed = raw.trim();
    return /^\d{4}-\d{2}-\d{2}/.test(trimmed) ? trimmed.slice(0, 10) : trimmed;
}

const minBound = computed(() => {
    const val = normalizeDateValue(props.field.props.minDate ?? props.field.props.min);
    return val || undefined;
});
const maxBound = computed(() => {
    const val = normalizeDateValue(props.field.props.maxDate ?? props.field.props.max);
    return val || undefined;
});
const clearable = computed(() => props.field.props.clearable !== false);

const startValue = computed(() => normalizeDateValue(props.modelValue?.start));
const endValue = computed(() => normalizeDateValue(props.modelValue?.end));

const startMax = computed(() => endValue.value || maxBound.value);
const endMin = computed(() => startValue.value || minBound.value);

function formatIsoDate(date: Date): string {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

const presets = computed<DatePreset[]>(() => {
    const raw = props.field.props.presets;
    if (Array.isArray(raw)) {
        const list: DatePreset[] = [];
        for (const item of raw) {
            if (typeof item === 'object' && item !== null) {
                const rec = item as Record<string, unknown>;
                if (
                    typeof rec.label === 'string' &&
                    typeof rec.start === 'string' &&
                    typeof rec.end === 'string'
                ) {
                    list.push({ label: rec.label, start: rec.start, end: rec.end });
                }
            }
        }
        return list;
    }
    if (raw === true) {
        const today = new Date();
        const last7 = new Date(today);
        last7.setDate(today.getDate() - 6);
        const last30 = new Date(today);
        last30.setDate(today.getDate() - 29);
        const monthStart = new Date(today.getFullYear(), today.getMonth(), 1);
        const todayStr = formatIsoDate(today);
        return [
            { label: 'Last 7 days', start: formatIsoDate(last7), end: todayStr },
            { label: 'Last 30 days', start: formatIsoDate(last30), end: todayStr },
            { label: 'This month', start: formatIsoDate(monthStart), end: todayStr },
        ];
    }
    return [];
});

function updateRange(nextStart: string, nextEnd: string): void {
    if (!nextStart && !nextEnd) {
        emit('update:modelValue', null);
        return;
    }
    emit('update:modelValue', { start: nextStart, end: nextEnd });
}

function handleStartInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    updateRange(target.value, endValue.value);
}

function handleEndInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    updateRange(startValue.value, target.value);
}

function applyPreset(preset: DatePreset): void {
    if (props.disabled || props.readonly) {
        return;
    }
    emit('update:modelValue', { start: preset.start, end: preset.end });
}
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :disabled="disabled"
        :readonly="readonly"
        :required="required"
        :loading="loading"
        :use-fieldset="true"
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <div class="space-y-2">
                <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                    <div class="space-y-1">
                        <label
                            :for="`${id}-start`"
                            class="text-fb-muted block text-start text-xs font-medium"
                        >
                            Start date
                        </label>
                        <input
                            :id="`${id}-start`"
                            :name="`${field.path}.start`"
                            type="date"
                            :value="startValue"
                            :min="minBound"
                            :max="startMax"
                            :disabled="disabled"
                            :readonly="readonly"
                            :required="required"
                            :aria-describedby="describedBy"
                            :aria-invalid="invalid"
                            :aria-required="ariaRequired"
                            data-slot="field-input"
                            :class="inputClasses"
                            @input="handleStartInput"
                            @blur="emit('blur', $event)"
                            @focus="emit('focus', $event)"
                        />
                    </div>

                    <div class="space-y-1">
                        <label
                            :for="`${id}-end`"
                            class="text-fb-muted block text-start text-xs font-medium"
                        >
                            End date
                        </label>
                        <input
                            :id="`${id}-end`"
                            :name="`${field.path}.end`"
                            type="date"
                            :value="endValue"
                            :min="endMin"
                            :max="maxBound"
                            :disabled="disabled"
                            :readonly="readonly"
                            :required="required"
                            :aria-describedby="describedBy"
                            :aria-invalid="invalid"
                            :aria-required="ariaRequired"
                            data-slot="field-input"
                            :class="inputClasses"
                            @input="handleEndInput"
                            @blur="emit('blur', $event)"
                            @focus="emit('focus', $event)"
                        />
                    </div>
                </div>

                <div
                    v-if="presets.length > 0 || (clearable && (startValue || endValue) && !disabled && !readonly)"
                    class="flex flex-wrap items-center gap-1.5"
                >
                    <button
                        v-for="preset in presets"
                        :key="preset.label"
                        type="button"
                        :disabled="disabled || readonly"
                        class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex items-center rounded-[var(--radius-fb-input)] border px-2.5 py-1 text-xs font-medium disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2"
                        @click="applyPreset(preset)"
                    >
                        {{ preset.label }}
                    </button>

                    <button
                        v-if="clearable && (startValue || endValue) && !disabled && !readonly"
                        type="button"
                        class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring ms-auto inline-flex items-center rounded-[var(--radius-fb-input)] px-2 py-1 text-xs font-medium focus-visible:outline-none focus-visible:ring-2"
                        @click="emit('update:modelValue', null)"
                    >
                        Clear
                    </button>
                </div>
            </div>
        </template>
    </FieldWrapper>
</template>

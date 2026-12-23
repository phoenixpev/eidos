<script setup lang="ts">
import { computed, reactive, watch } from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import {
    DURATION_UNITS,
    MAX_DURATION_UNIT_VALUE,
    formatDurationDisplay,
    hydrateDurationWire,
    normalizeDurationWire,
} from '../../engine/calendarUnits';
import { cn } from '../../engine/cn';
import type {
    DurationConfig,
    DurationUnit,
    DurationWire,
} from '../../types/fields-additional';
import type { FieldComponentProps, FieldSchema } from '../../types/schema';
import FieldWrapper from './shared/FieldWrapper.vue';

type DurationModelValue = DurationWire | string | number | null;

const props = defineProps<FieldComponentProps<DurationModelValue>>();

const emit = defineEmits<{
    'update:modelValue': [value: DurationWire | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();

const UNIT_LABELS: Record<DurationUnit, string> = {
    years: 'Years',
    months: 'Months',
    weeks: 'Weeks',
    days: 'Days',
    hours: 'Hours',
    minutes: 'Minutes',
    seconds: 'Seconds',
};

function readDurationConfig(field: FieldSchema): DurationConfig {
    const raw =
        (field.props.duration as Partial<DurationConfig> | undefined) ??
        ((field as FieldSchema & { duration?: Partial<DurationConfig> }).duration);
    const rawUnits = raw?.units ?? (field.props.units as DurationUnit[] | undefined);
    const validUnits = Array.isArray(rawUnits)
        ? rawUnits.filter((u): u is DurationUnit => DURATION_UNITS.includes(u))
        : (['hours', 'minutes'] as DurationUnit[]);
    const rawStoreAs = raw?.storeAs ?? field.props.storeAs;
    const rawMin = raw?.min ?? field.props.min;
    const rawMax = raw?.max ?? field.props.max;
    const rawSteps = raw?.steps ?? field.props.steps;
    return {
        units: validUnits.length > 0 ? validUnits : ['hours', 'minutes'],
        storeAs: rawStoreAs === 'iso8601' ? 'iso8601' : 'seconds',
        min: typeof rawMin === 'number' || typeof rawMin === 'string' ? rawMin : null,
        max: typeof rawMax === 'number' || typeof rawMax === 'string' ? rawMax : null,
        steps:
            rawSteps && typeof rawSteps === 'object' && !Array.isArray(rawSteps)
                ? (rawSteps as DurationConfig['steps'])
                : {},
        normalizeOnBlur: raw?.normalizeOnBlur ?? field.props.normalizeOnBlur === true,
    };
}

const config = computed<DurationConfig>(() => readDurationConfig(props.field));
const isViewMode = computed(() => runtime?.schema.value.mode === 'view');
const isControlDisabled = computed(() => props.disabled || props.readonly);
const labelId = computed(() => `${props.id}-label`);

const draft = reactive<Record<DurationUnit, string>>({
    years: '',
    months: '',
    weeks: '',
    days: '',
    hours: '',
    minutes: '',
    seconds: '',
});

function syncFromModel(value: DurationModelValue): void {
    const hydrated = hydrateDurationWire(value, config.value.units);
    for (const unit of DURATION_UNITS) {
        const num = hydrated[unit];
        draft[unit] = typeof num === 'number' && num >= 0 ? String(num) : '';
    }
}

watch(
    () => [props.modelValue, config.value.units.join(',')] as const,
    ([nextValue]) => {
        syncFromModel(nextValue);
    },
    { immediate: true, deep: true },
);

function buildWireFromDraft(): DurationWire | null {
    const wire: DurationWire = {};
    let hasValue = false;
    for (const unit of config.value.units) {
        const raw = draft[unit].trim();
        if (raw === '') {
            continue;
        }
        const parsed = Number(raw);
        if (Number.isInteger(parsed) && parsed >= 0 && parsed <= MAX_DURATION_UNIT_VALUE) {
            wire[unit] = parsed;
            hasValue = true;
        }
    }
    return hasValue ? wire : null;
}

function handleUnitInput(unit: DurationUnit, event: Event): void {
    const target = event.target as HTMLInputElement;
    draft[unit] = target.value;
    emit('update:modelValue', buildWireFromDraft());
}

function handleUnitBlur(event: FocusEvent): void {
    if (config.value.normalizeOnBlur && !isControlDisabled.value) {
        const current = buildWireFromDraft();
        if (current) {
            const normalized = normalizeDurationWire(current, config.value.units);
            for (const unit of config.value.units) {
                const val = normalized[unit];
                draft[unit] = typeof val === 'number' && val > 0 ? String(val) : '';
            }
            emit('update:modelValue', Object.keys(normalized).length > 0 ? normalized : null);
        }
    }
    emit('blur', event);
}

function stepFor(unit: DurationUnit): number {
    const raw = config.value.steps[unit];
    return typeof raw === 'number' && Number.isFinite(raw) && raw > 0 ? raw : 1;
}

function unitInputId(unit: DurationUnit): string {
    return `${props.id}-${unit}`;
}

const viewDisplay = computed<string>(() => {
    if (props.modelValue === null || props.modelValue === undefined || props.modelValue === '') {
        return props.field.emptyDisplay ?? '—';
    }
    return formatDurationDisplay(props.modelValue, {
        units: config.value.units,
    });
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
        :loading="loading"
        :use-fieldset="true"
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <div v-if="isViewMode" class="text-fb-foreground text-sm" data-slot="duration-view">
                {{ viewDisplay }}
            </div>

            <div
                v-else
                role="group"
                :aria-labelledby="labelId"
                :aria-describedby="describedBy"
                :aria-invalid="invalid"
                :aria-required="ariaRequired"
                data-slot="duration-group"
                class="flex flex-wrap items-end gap-2"
            >
                <div
                    v-for="unit in config.units"
                    :key="unit"
                    class="flex min-w-20 flex-1 flex-col gap-1"
                >
                    <label
                        :for="unitInputId(unit)"
                        class="text-fb-muted text-xs font-medium"
                    >
                        {{ UNIT_LABELS[unit] }}
                    </label>
                    <input
                        :id="unitInputId(unit)"
                        :name="`${field.path}[${unit}]`"
                        type="number"
                        inputmode="numeric"
                        :min="0"
                        :max="MAX_DURATION_UNIT_VALUE"
                        :step="stepFor(unit)"
                        :value="draft[unit]"
                        :aria-label="UNIT_LABELS[unit]"
                        :disabled="disabled"
                        :readonly="readonly"
                        :aria-invalid="invalid"
                        data-slot="field-input"
                        :class="cn(inputClasses, 'tabular-nums')"
                        @input="handleUnitInput(unit, $event)"
                        @blur="handleUnitBlur"
                        @focus="emit('focus', $event)"
                    />
                </div>
            </div>
        </template>
    </FieldWrapper>
</template>

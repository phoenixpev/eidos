<script setup lang="ts">
import {
    SelectContent,
    SelectIcon,
    SelectItem,
    SelectItemIndicator,
    SelectItemText,
    SelectPortal,
    SelectRoot,
    SelectTrigger,
    SelectValue,
} from 'reka-ui';
import { computed, inject, type InjectionKey } from 'vue';
import { useOptionalFormRuntime, useRepeaterRow } from '../../composables/context';
import { useUnitNumber } from '../../composables/useUnitNumber';
import { cn } from '../../engine/cn';
import { getByPath } from '../../engine/path';
import { getUnitDefinition, getUnitsForDimension } from '../../engine/units';
import type {
    UnitDefinition,
    UnitNumberConfig,
    UnitNumberWire,
} from '../../types/fields-additional';
import type { FieldComponentProps, FieldSchema } from '../../types/schema';
import FieldWrapper from './shared/FieldWrapper.vue';

const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

type UnitNumberModelValue = UnitNumberWire | number | string | null;

const props = defineProps<FieldComponentProps<UnitNumberModelValue>>();

const emit = defineEmits<{
    'update:modelValue': [value: UnitNumberWire];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const rowScope = useRepeaterRow();
const modalDepth = inject(FORM_MODAL_DEPTH_KEY, 0);

function readUnitConfig(field: FieldSchema): UnitNumberConfig {
    const raw =
        (field.props.unitNumber as Partial<UnitNumberConfig> | undefined) ??
        ((field as FieldSchema & { unitNumber?: Partial<UnitNumberConfig> }).unitNumber);
    const dimension = typeof field.props.dimension === 'string' ? field.props.dimension : 'length';
    const units: UnitDefinition[] =
        Array.isArray(raw?.units) && raw.units.length > 0
            ? raw.units
            : [...getUnitsForDimension(dimension)];
    const fallbackStorage: UnitDefinition = units[0] ??
        getUnitDefinition('m') ?? {
            key: 'm',
            dimension: 'length',
            factor: 1,
            offset: 0,
            symbol: 'm',
            label: 'metres',
        };
    const storageUnit: UnitDefinition = raw?.storageUnit ?? fallbackStorage;
    const displayUnit =
        typeof raw?.displayUnit === 'string' && raw.displayUnit.length > 0
            ? raw.displayUnit
            : (units[0]?.key ?? storageUnit.key);
    return {
        units,
        storageUnit,
        displayUnit,
        displayUnitFrom: raw?.displayUnitFrom ?? null,
        precision: raw?.precision ?? {},
        storagePrecision:
            typeof raw?.storagePrecision === 'number' && Number.isInteger(raw.storagePrecision)
                ? raw.storagePrecision
                : 2,
        min: typeof raw?.min === 'number' && Number.isFinite(raw.min) ? raw.min : null,
        max: typeof raw?.max === 'number' && Number.isFinite(raw.max) ? raw.max : null,
        rememberUnit: raw?.rememberUnit ?? field.props.rememberUnit === true,
    };
}

const config = computed<UnitNumberConfig>(() => readUnitConfig(props.field));
const isViewMode = computed(() => runtime?.schema.value.mode === 'view');
const isControlDisabled = computed(() => props.disabled || props.readonly);
const labelId = computed(() => `${props.id}-label`);
const unitSelectId = computed(() => `${props.id}-unit`);

const resolvedDisplayUnitFrom = computed<string | null>(() => {
    const spec = config.value.displayUnitFrom;
    if (!spec || !runtime) {
        return null;
    }
    const sourceVal = getByPath(runtime.values, spec.path, rowScope.value);
    if (sourceVal === null || sourceVal === undefined) {
        return null;
    }
    const mapped = spec.map[String(sourceVal)];
    return typeof mapped === 'string' && mapped.length > 0 ? mapped : null;
});

const unitNumber = useUnitNumber({
    units: () => config.value.units,
    storageUnit: () => config.value.storageUnit,
    displayUnit: () => config.value.displayUnit,
    displayUnitFromValue: () => resolvedDisplayUnitFrom.value,
    precision: () => config.value.precision,
    storagePrecision: () => config.value.storagePrecision,
    min: () => config.value.min,
    max: () => config.value.max,
    locale: () => {
        const raw = props.field.props.locale;
        return typeof raw === 'string' && raw.length > 0 ? raw : undefined;
    },
    modelValue: () => props.modelValue,
    onUpdateModelValue: (next) => {
        emit('update:modelValue', next);
    },
});

function handleNumericInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    unitNumber.setRawInput(target.value);
}

function handleUnitChange(nextUnit: unknown): void {
    if (typeof nextUnit === 'string' && nextUnit.length > 0) {
        unitNumber.setUnit(nextUnit);
    }
}

const viewDisplayText = computed<string>(() => {
    if (unitNumber.displayText.value === '') {
        return props.field.emptyDisplay ?? '—';
    }
    return `${unitNumber.displayText.value} ${unitNumber.unitDef.value.symbol}`;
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
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <!-- View mode -->
            <span
                v-if="isViewMode"
                :title="unitNumber.canonicalTitle.value"
                data-slot="unit-number-view"
                class="text-fb-foreground text-sm tabular-nums"
            >
                {{ viewDisplayText }}
            </span>

            <!-- Interactive mode -->
            <div v-else class="w-full space-y-1">
                <div
                    role="group"
                    :aria-labelledby="labelId"
                    data-slot="unit-number-group"
                    class="flex items-stretch gap-2"
                >
                    <input
                        :id="id"
                        :name="`${field.path}[value]`"
                        type="text"
                        inputmode="decimal"
                        :value="unitNumber.displayText.value"
                        :placeholder="field.placeholder ?? undefined"
                        :disabled="disabled"
                        :readonly="readonly"
                        :required="required"
                        :aria-describedby="describedBy"
                        :aria-invalid="invalid ?? (unitNumber.belowAbsoluteZero.value ? 'true' : undefined)"
                        :aria-required="ariaRequired"
                        data-slot="field-input"
                        :class="cn(inputClasses, 'min-w-0 flex-1 tabular-nums')"
                        @input="handleNumericInput"
                        @blur="emit('blur', $event)"
                        @focus="emit('focus', $event)"
                    />

                    <label :for="unitSelectId" class="sr-only">Unit</label>
                    <SelectRoot
                        :model-value="unitNumber.unit.value"
                        :disabled="isControlDisabled"
                        :name="`${field.path}[unit]`"
                        @update:model-value="handleUnitChange"
                    >
                        <SelectTrigger
                            :id="unitSelectId"
                            aria-label="Unit"
                            data-slot="unit-select-trigger"
                            class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex min-w-24 shrink-0 items-center justify-between gap-1.5 rounded-[var(--radius-fb-input)] border px-3 text-sm font-medium disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                        >
                            <SelectValue>
                                {{ unitNumber.unitDef.value.symbol }}
                            </SelectValue>
                            <SelectIcon aria-hidden="true">
                                <svg class="text-fb-muted size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="m6 9 6 6 6-6" />
                                </svg>
                            </SelectIcon>
                        </SelectTrigger>

                        <SelectPortal>
                            <SelectContent
                                position="popper"
                                :side-offset="4"
                                class="border-fb-border bg-fb-surface text-fb-foreground max-h-64 min-w-36 overflow-hidden rounded-[var(--radius-fb-card)] border p-1 shadow-md"
                                :style="{ zIndex: 48 + Math.max(0, modalDepth - 1) * 10 }"
                            >
                                <SelectItem
                                    v-for="item in config.units"
                                    :key="item.key"
                                    :value="item.key"
                                    :text-value="`${item.symbol} ${item.label}`"
                                    class="fb-touch-target data-[highlighted]:bg-fb-surface-muted data-[state=checked]:text-fb-primary relative flex cursor-pointer items-center justify-between gap-2 rounded-[var(--radius-fb-input)] py-1.5 ps-2.5 pe-8 text-sm outline-none select-none"
                                >
                                    <SelectItemText>
                                        <span class="font-medium">{{ item.symbol }}</span>
                                        <span class="text-fb-muted ms-1.5 text-xs">{{ item.label }}</span>
                                    </SelectItemText>
                                    <SelectItemIndicator
                                        aria-hidden="true"
                                        class="text-fb-primary absolute end-2 inline-flex items-center"
                                    >
                                        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M20 6 9 17l-5-5" />
                                        </svg>
                                    </SelectItemIndicator>
                                </SelectItem>
                            </SelectContent>
                        </SelectPortal>
                    </SelectRoot>
                </div>

                <p
                    v-if="unitNumber.boundHint.value && errors.length === 0"
                    data-state="warning"
                    class="text-fb-warning text-xs"
                >
                    {{ unitNumber.boundHint.value }}
                </p>

                <span class="sr-only" aria-live="polite" aria-atomic="true">
                    {{ unitNumber.announcement.value }}
                </span>
            </div>
        </template>
    </FieldWrapper>
</template>

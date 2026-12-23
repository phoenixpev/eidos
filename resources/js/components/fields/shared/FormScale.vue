<script setup lang="ts">
import { RadioGroupIndicator, RadioGroupItem, RadioGroupRoot } from 'reka-ui';
import { computed } from 'vue';
import { cn } from '../../../engine/cn';
import type { ChoiceOptionValue, ReportingMeta, ScaleStackBreakpoint } from '../../../types/choice';
import type { OptionItem } from '../../../types/schema';

const props = withDefaults(
    defineProps<{
        modelValue: ChoiceOptionValue | null;
        options: readonly OptionItem[];
        name: string;
        id: string;
        disabled?: boolean;
        readonly?: boolean;
        required?: boolean;
        invalid?: boolean;
        describedBy?: string | undefined;
        stackOn?: ScaleStackBreakpoint;
        showMidpointLabel?: boolean;
        colorize?: boolean;
        reporting?: ReportingMeta | null;
        notApplicableValue?: ChoiceOptionValue | null;
        groupLabel?: string | undefined;
    }>(),
    {
        disabled: false,
        readonly: false,
        required: false,
        invalid: false,
        describedBy: undefined,
        stackOn: 'sm',
        showMidpointLabel: false,
        colorize: false,
        reporting: null,
        notApplicableValue: 'n/a',
        groupLabel: undefined,
    },
);

const emit = defineEmits<{
    'update:modelValue': [value: ChoiceOptionValue | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const isControlDisabled = computed<boolean>(() => props.disabled || props.readonly);

const naOption = computed<OptionItem | null>(() => {
    if (props.notApplicableValue === null || props.notApplicableValue === undefined) {
        return null;
    }
    const target = String(props.notApplicableValue);
    return props.options.find((opt) => String(opt.value) === target) ?? null;
});

const scaleOptions = computed<readonly OptionItem[]>(() => {
    if (!naOption.value) {
        return props.options;
    }
    const target = String(naOption.value.value);
    return props.options.filter((opt) => String(opt.value) !== target);
});

const isNpsKind = computed<boolean>(() => props.reporting?.kind === 'nps');

const isNumericScale = computed<boolean>(() => {
    if (isNpsKind.value) {
        return true;
    }
    const items = scaleOptions.value;
    if (items.length < 3) {
        return false;
    }
    let matchesValueCount = 0;
    for (let i = 1; i < items.length - 1; i += 1) {
        const opt = items[i];
        if (opt && String(opt.value) === opt.label.trim()) {
            matchesValueCount += 1;
        }
    }
    return matchesValueCount >= items.length - 2;
});

function readOptionTextLabel(option: OptionItem): string | null {
    const metaEndpoint = option.meta?.endpointLabel;
    if (typeof metaEndpoint === 'string' && metaEndpoint.trim().length > 0) {
        return metaEndpoint.trim();
    }
    const labelTrimmed = option.label.trim();
    if (labelTrimmed.length > 0 && labelTrimmed !== String(option.value)) {
        return labelTrimmed;
    }
    if (typeof option.description === 'string' && option.description.trim().length > 0) {
        return option.description.trim();
    }
    return null;
}

const firstOption = computed<OptionItem | null>(() => scaleOptions.value[0] ?? null);
const lastOption = computed<OptionItem | null>(() => {
    const items = scaleOptions.value;
    return items.length > 1 ? (items[items.length - 1] ?? null) : null;
});

const midpointIndex = computed<number | null>(() => {
    const count = scaleOptions.value.length;
    if (!props.showMidpointLabel || count < 3 || count % 2 === 0) {
        return null;
    }
    return Math.floor(count / 2);
});

const midpointOption = computed<OptionItem | null>(() => {
    const idx = midpointIndex.value;
    if (idx === null) {
        return null;
    }
    return scaleOptions.value[idx] ?? null;
});

const startEndpointLabel = computed<string | null>(() =>
    firstOption.value ? readOptionTextLabel(firstOption.value) : null,
);
const midEndpointLabel = computed<string | null>(() =>
    midpointOption.value ? readOptionTextLabel(midpointOption.value) : null,
);
const endEndpointLabel = computed<string | null>(() =>
    lastOption.value ? readOptionTextLabel(lastOption.value) : null,
);

const hasEndpointRow = computed<boolean>(() =>
    Boolean(startEndpointLabel.value || midEndpointLabel.value || endEndpointLabel.value),
);

function getNpsCategory(value: ChoiceOptionValue): 'detractor' | 'passive' | 'promoter' | null {
    if (!isNpsKind.value) {
        return null;
    }
    const numeric = typeof value === 'number' ? value : Number(value);
    if (!Number.isFinite(numeric)) {
        return null;
    }
    const categories = props.reporting?.categories;
    if (categories) {
        const det = categories.detractor;
        const pas = categories.passive;
        const pro = categories.promoter;
        if (det && numeric >= det[0] && numeric <= det[1]) {
            return 'detractor';
        }
        if (pas && numeric >= pas[0] && numeric <= pas[1]) {
            return 'passive';
        }
        if (pro && numeric >= pro[0] && numeric <= pro[1]) {
            return 'promoter';
        }
    }
    if (numeric >= 0 && numeric <= 6) {
        return 'detractor';
    }
    if (numeric >= 7 && numeric <= 8) {
        return 'passive';
    }
    if (numeric >= 9 && numeric <= 10) {
        return 'promoter';
    }
    return null;
}

function getCategoryLabel(value: ChoiceOptionValue): string | null {
    if (!props.colorize) {
        return null;
    }
    const cat = getNpsCategory(value);
    if (cat === 'detractor') {
        return 'Detractor';
    }
    if (cat === 'passive') {
        return 'Passive';
    }
    if (cat === 'promoter') {
        return 'Promoter';
    }
    return null;
}

function optionAccessibleName(option: OptionItem, index: number): string {
    const count = scaleOptions.value.length;
    const isEndpoint = index === 0 || index === count - 1;
    const isMidpoint = midpointIndex.value !== null && index === midpointIndex.value;
    const category = props.colorize ? getCategoryLabel(option.value) : null;

    let base: string;
    if (isNumericScale.value) {
        if (isEndpoint || isMidpoint) {
            const text = readOptionTextLabel(option);
            base = text ? `${option.value}, ${text}` : String(option.value);
        } else {
            base = String(option.value);
        }
    } else {
        base = option.label;
    }

    return category ? `${base}, ${category}` : base;
}

const categoryBandLegend = computed<string | null>(() => {
    if (!props.colorize || !isNpsKind.value) {
        return null;
    }
    const categories = props.reporting?.categories;
    const det = categories?.detractor ?? [0, 6];
    const pas = categories?.passive ?? [7, 8];
    const pro = categories?.promoter ?? [9, 10];
    return `${det[0]}–${det[1]} Detractor · ${pas[0]}–${pas[1]} Passive · ${pro[0]}–${pro[1]} Promoter`;
});

function optionDomId(value: ChoiceOptionValue, index: number): string {
    const slug = String(value).replace(/[^a-zA-Z0-9_-]+/g, '-');
    return `${props.id}-scale-${slug || index}`;
}

function isSelected(value: ChoiceOptionValue): boolean {
    if (props.modelValue === null || props.modelValue === undefined) {
        return false;
    }
    return String(props.modelValue) === String(value);
}

function getColorizeClasses(value: ChoiceOptionValue, selected: boolean): string {
    if (!props.colorize) {
        return '';
    }
    const cat = getNpsCategory(value);
    if (cat === 'detractor') {
        return selected
            ? 'border-fb-danger bg-fb-danger/15 text-fb-foreground'
            : 'border-fb-danger/50 bg-fb-danger/5 text-fb-foreground';
    }
    if (cat === 'passive') {
        return selected
            ? 'border-fb-warning bg-fb-warning/20 text-fb-foreground'
            : 'border-fb-warning/55 bg-fb-warning/5 text-fb-foreground';
    }
    if (cat === 'promoter') {
        return selected
            ? 'border-fb-success bg-fb-success/15 text-fb-foreground'
            : 'border-fb-success/50 bg-fb-success/5 text-fb-foreground';
    }
    return '';
}

function getCategoryAccentClass(value: ChoiceOptionValue): string {
    const cat = getNpsCategory(value);
    if (cat === 'detractor') {
        return 'bg-fb-danger';
    }
    if (cat === 'passive') {
        return 'bg-fb-warning';
    }
    if (cat === 'promoter') {
        return 'bg-fb-success';
    }
    return 'bg-transparent';
}

const valueLookup = computed<Map<string, ChoiceOptionValue>>(() => {
    const map = new Map<string, ChoiceOptionValue>();
    for (const opt of props.options) {
        map.set(String(opt.value), opt.value);
    }
    return map;
});

const radioModelValue = computed<string | undefined>(() => {
    if (props.modelValue === null || props.modelValue === undefined) {
        return undefined;
    }
    return String(props.modelValue);
});

const scaleGridClasses = computed<string>(() => {
    if (isNpsKind.value) {
        if (props.stackOn === 'md') {
            return 'grid grid-cols-6 gap-1.5 md:grid-cols-none md:grid-flow-col md:auto-cols-fr';
        }
        if (props.stackOn === 'sm') {
            return 'grid grid-cols-6 gap-1.5 sm:grid-cols-none sm:grid-flow-col sm:auto-cols-fr';
        }
        return 'grid grid-flow-col auto-cols-fr gap-1.5';
    }
    if (props.stackOn === 'md') {
        return 'flex flex-col gap-2 md:grid md:grid-flow-col md:auto-cols-fr md:gap-1.5';
    }
    if (props.stackOn === 'sm') {
        return 'flex flex-col gap-2 sm:grid sm:grid-flow-col sm:auto-cols-fr sm:gap-1.5';
    }
    return 'grid grid-flow-col auto-cols-fr gap-1.5';
});

const wrapperLayoutClasses = computed<string>(() => {
    if (props.stackOn === 'md') {
        return 'flex flex-col gap-3 md:flex-row md:items-start';
    }
    if (props.stackOn === 'sm') {
        return 'flex flex-col gap-3 sm:flex-row sm:items-start';
    }
    return 'flex flex-row items-start gap-3';
});

const naDividerClasses = computed<string>(() => {
    if (props.stackOn === 'md') {
        return 'border-t border-fb-border-subtle pt-2 md:border-s md:border-t-0 md:ps-3 md:pt-0';
    }
    if (props.stackOn === 'sm') {
        return 'border-t border-fb-border-subtle pt-2 sm:border-s sm:border-t-0 sm:ps-3 sm:pt-0';
    }
    return 'border-s border-fb-border-subtle ps-3';
});

const endpointRowClasses = computed<string>(() => {
    if (isNpsKind.value) {
        return 'flex items-start justify-between gap-2 text-xs text-fb-muted';
    }
    if (props.stackOn === 'md') {
        return 'hidden md:flex md:items-start md:justify-between md:gap-2 text-xs text-fb-muted';
    }
    if (props.stackOn === 'sm') {
        return 'hidden sm:flex sm:items-start sm:justify-between sm:gap-2 text-xs text-fb-muted';
    }
    return 'flex items-start justify-between gap-2 text-xs text-fb-muted';
});

const stackedLabelClasses = computed<string>(() => {
    if (isNumericScale.value) {
        return 'sr-only';
    }
    if (props.stackOn === 'md') {
        return 'text-sm text-fb-foreground md:sr-only';
    }
    if (props.stackOn === 'sm') {
        return 'text-sm text-fb-foreground sm:sr-only';
    }
    return 'sr-only';
});

const nonNumericItemAlignClasses = computed<string>(() => {
    if (isNumericScale.value) {
        return 'flex-col justify-center text-center';
    }
    if (props.stackOn === 'md') {
        return 'justify-start md:flex-col md:justify-center md:text-center';
    }
    if (props.stackOn === 'sm') {
        return 'justify-start sm:flex-col sm:justify-center sm:text-center';
    }
    return 'flex-col justify-center text-center';
});

const desktopScalePointLabelClasses = computed<string>(() => {
    if (isNumericScale.value) {
        return 'text-sm font-semibold tabular-nums';
    }
    if (props.stackOn === 'md') {
        return 'hidden text-xs font-medium md:block';
    }
    if (props.stackOn === 'sm') {
        return 'hidden text-xs font-medium sm:block';
    }
    return 'text-xs font-medium';
});

function handleUpdate(raw: unknown): void {
    if (raw === null || raw === undefined) {
        emit('update:modelValue', null);
        return;
    }
    const key = String(raw);
    const resolved = valueLookup.value.get(key) ?? key;
    emit('update:modelValue', resolved);
}
</script>

<template>
    <RadioGroupRoot
        :model-value="radioModelValue"
        :name="props.name"
        orientation="horizontal"
        :disabled="isControlDisabled"
        :required="props.required"
        :aria-label="props.groupLabel"
        :aria-describedby="props.describedBy"
        :aria-invalid="props.invalid || undefined"
        :aria-required="props.required || undefined"
        data-slot="scale"
        :data-scale-stack="props.stackOn ?? 'none'"
        :class="wrapperLayoutClasses"
        @update:model-value="handleUpdate"
    >
        <div class="min-w-0 flex-1 space-y-2">
            <div :class="scaleGridClasses">
                <RadioGroupItem
                    v-for="(opt, idx) in scaleOptions"
                    :id="optionDomId(opt.value, idx)"
                    :key="`${typeof opt.value}:${String(opt.value)}`"
                    :value="String(opt.value)"
                    :disabled="isControlDisabled || opt.disabled"
                    :aria-label="optionAccessibleName(opt, idx)"
                    data-slot="scale-item"
                    :data-state="isSelected(opt.value) ? 'checked' : 'unchecked'"
                    :data-form-option="String(opt.value)"
                    :class="
                        cn(
                            'fb-touch-target relative flex min-h-11 min-w-11 cursor-pointer items-center justify-center gap-2 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2 py-2 text-start text-fb-foreground transition-colors motion-safe:duration-150',
                            'hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-1',
                            isSelected(opt.value) &&
                                !props.colorize &&
                                'border-fb-primary bg-fb-primary/10 ring-1 ring-fb-primary',
                            getColorizeClasses(opt.value, isSelected(opt.value)),
                            nonNumericItemAlignClasses,
                            props.invalid && 'border-fb-danger',
                            (isControlDisabled || opt.disabled) && 'cursor-not-allowed opacity-60',
                        )
                    "
                    @blur="emit('blur', $event)"
                    @focus="emit('focus', $event)"
                >
                    <span
                        class="border-fb-border bg-fb-surface inline-flex size-4 shrink-0 items-center justify-center rounded-full border"
                        :class="isSelected(opt.value) && 'border-fb-primary'"
                        aria-hidden="true"
                    >
                        <RadioGroupIndicator class="bg-fb-primary block size-2 rounded-full" />
                    </span>

                    <span :class="desktopScalePointLabelClasses" aria-hidden="true">
                        {{ opt.value }}
                    </span>

                    <span :class="stackedLabelClasses" aria-hidden="true">
                        {{ opt.label }}
                    </span>

                    <span
                        v-if="props.colorize && getNpsCategory(opt.value)"
                        aria-hidden="true"
                        :class="
                            cn(
                                'h-1 w-full rounded-full',
                                getCategoryAccentClass(opt.value),
                            )
                        "
                    />
                </RadioGroupItem>
            </div>

            <div v-if="hasEndpointRow" :class="endpointRowClasses" aria-hidden="true">
                <span data-slot="scale-endpoint-label" class="text-start">
                    {{ startEndpointLabel ?? '' }}
                </span>
                <span
                    v-if="props.showMidpointLabel && midEndpointLabel"
                    data-slot="scale-endpoint-label"
                    class="text-center"
                >
                    {{ midEndpointLabel }}
                </span>
                <span data-slot="scale-endpoint-label" class="text-end">
                    {{ endEndpointLabel ?? '' }}
                </span>
            </div>

            <p
                v-if="categoryBandLegend"
                data-slot="scale-category-legend"
                class="text-fb-muted text-xs"
            >
                {{ categoryBandLegend }}
            </p>
        </div>

        <div v-if="naOption" :class="cn('shrink-0', naDividerClasses)">
            <RadioGroupItem
                :id="optionDomId(naOption.value, scaleOptions.length)"
                :value="String(naOption.value)"
                :disabled="isControlDisabled || naOption.disabled"
                :aria-label="naOption.label"
                data-slot="scale-item"
                :data-state="isSelected(naOption.value) ? 'checked' : 'unchecked'"
                :data-form-option="String(naOption.value)"
                :class="
                    cn(
                        'fb-touch-target inline-flex min-h-11 min-w-11 cursor-pointer items-center justify-center gap-2 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-xs font-medium text-fb-foreground transition-colors motion-safe:duration-150',
                        'hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-1',
                        isSelected(naOption.value) &&
                            'border-fb-primary bg-fb-primary/10 ring-1 ring-fb-primary',
                        (isControlDisabled || naOption.disabled) && 'cursor-not-allowed opacity-60',
                    )
                "
                @blur="emit('blur', $event)"
                @focus="emit('focus', $event)"
            >
                <span
                    class="border-fb-border bg-fb-surface inline-flex size-4 shrink-0 items-center justify-center rounded-full border"
                    :class="isSelected(naOption.value) && 'border-fb-primary'"
                    aria-hidden="true"
                >
                    <RadioGroupIndicator class="bg-fb-primary block size-2 rounded-full" />
                </span>
                <span>{{ naOption.label }}</span>
            </RadioGroupItem>
        </div>
    </RadioGroupRoot>
</template>

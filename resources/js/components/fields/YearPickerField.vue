<script setup lang="ts">
import {
    ComboboxAnchor,
    ComboboxCancel,
    ComboboxContent,
    ComboboxEmpty,
    ComboboxInput,
    ComboboxItem,
    ComboboxItemIndicator,
    ComboboxPortal,
    ComboboxRoot,
    ComboboxTrigger,
    ComboboxViewport,
} from 'reka-ui';
import {
    computed,
    inject,
    shallowRef,
    useTemplateRef,
    type ComponentPublicInstance,
    type CSSProperties,
    type InjectionKey,
} from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { useVirtualOptions, type VirtualItemSlice } from '../../composables/useVirtualOptions';
import { buildYearOptions, filterYearOptions } from '../../engine/calendarUnits';
import { cn } from '../../engine/cn';
import type { YearConfig } from '../../types/fields-additional';
import type { FieldComponentProps, FieldSchema } from '../../types/schema';
import FieldWrapper from './shared/FieldWrapper.vue';

const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');
const VIRTUALIZE_THRESHOLD = 200;

const props = defineProps<FieldComponentProps<number | string | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: number | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const modalDepth = inject(FORM_MODAL_DEPTH_KEY, 0);

function readYearConfig(field: FieldSchema): YearConfig {
    const nowYear = new Date().getFullYear();
    const raw =
        (field.props.year as Partial<YearConfig> | undefined) ??
        ((field as FieldSchema & { year?: Partial<YearConfig> }).year);
    const min =
        typeof raw?.min === 'number' && Number.isInteger(raw.min)
            ? raw.min
            : typeof field.props.minYear === 'number' && Number.isInteger(field.props.minYear)
              ? field.props.minYear
              : typeof field.props.min === 'number' && Number.isInteger(field.props.min)
                ? field.props.min
                : nowYear - 100;
    const max =
        typeof raw?.max === 'number' && Number.isInteger(raw.max)
            ? raw.max
            : typeof field.props.maxYear === 'number' && Number.isInteger(field.props.maxYear)
              ? field.props.maxYear
              : typeof field.props.max === 'number' && Number.isInteger(field.props.max)
                ? field.props.max
                : nowYear + 10;
    return {
        min,
        max,
        descending: raw?.descending ?? field.props.descending === true,
    };
}

const config = computed<YearConfig>(() => readYearConfig(props.field));
const isViewMode = computed(() => runtime?.schema.value.mode === 'view');
const isControlDisabled = computed(() => props.disabled || props.readonly);
const isClearable = computed(() => props.field.props.clearable !== false);

const open = shallowRef(false);
const searchText = shallowRef('');
const viewportRef = useTemplateRef<ComponentPublicInstance | HTMLElement>('viewportEl');
const viewportElement = computed<HTMLElement | null>(() => {
    const target = viewportRef.value;
    if (!target) {
        return null;
    }
    if (target instanceof HTMLElement) {
        return target;
    }
    return '$el' in target && target.$el instanceof HTMLElement ? target.$el : null;
});

const allYears = computed<number[]>(() =>
    buildYearOptions(config.value.min, config.value.max, config.value.descending),
);

const filteredYears = computed<number[]>(() =>
    filterYearOptions(allYears.value, searchText.value),
);

const numericValue = computed<number | undefined>(() => {
    if (props.modelValue === null || props.modelValue === undefined || props.modelValue === '') {
        return undefined;
    }
    const parsed = Number(props.modelValue);
    return Number.isInteger(parsed) ? parsed : undefined;
});

const virtual = useVirtualOptions({
    count: () => filteredYears.value.length,
    scrollElement: () => viewportElement.value,
    enabled: () =>
        open.value &&
        viewportElement.value !== null &&
        filteredYears.value.length > VIRTUALIZE_THRESHOLD,
    estimateSize: () => 36,
});

const virtualYearRows = computed<Array<{ vItem: VirtualItemSlice; year: number }>>(() => {
    if (!virtual.isVirtualized.value) {
        return [];
    }
    const years = filteredYears.value;
    const rows: Array<{ vItem: VirtualItemSlice; year: number }> = [];
    for (const vItem of virtual.virtualItems.value) {
        const year = years[vItem.index];
        if (year !== undefined) {
            rows.push({ vItem, year });
        }
    }
    return rows;
});

function virtualItemStyle(start: number): CSSProperties {
    return {
        position: 'absolute',
        top: '0px',
        insetInlineStart: '0px',
        width: '100%',
        transform: `translateY(${start}px)`,
    };
}

function formatDisplay(val: unknown): string {
    if (val === null || val === undefined || val === '') {
        return '';
    }
    return String(val);
}

function handleModelUpdate(raw: unknown): void {
    if (raw === null || raw === undefined || raw === '') {
        emit('update:modelValue', null);
        return;
    }
    const parsed = Number(raw);
    if (Number.isInteger(parsed)) {
        emit('update:modelValue', parsed);
        searchText.value = '';
    }
}

function handleClear(): void {
    searchText.value = '';
    emit('update:modelValue', null);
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
    >
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <div v-if="isViewMode" class="text-fb-foreground text-sm tabular-nums" data-slot="year-view">
                {{ numericValue !== undefined ? String(numericValue) : (field.emptyDisplay ?? '—') }}
            </div>

            <ComboboxRoot
                v-else
                v-model:open="open"
                :model-value="numericValue"
                :ignore-filter="true"
                :disabled="isControlDisabled"
                :name="field.path"
                :reset-search-term-on-blur="true"
                @update:model-value="handleModelUpdate"
            >
                <ComboboxAnchor class="relative flex w-full items-center">
                    <ComboboxInput
                        :id="id"
                        v-model="searchText"
                        :display-value="formatDisplay"
                        :placeholder="field.placeholder ?? 'Select year'"
                        :disabled="isControlDisabled"
                        inputmode="numeric"
                        :aria-describedby="describedBy"
                        :aria-invalid="invalid"
                        :aria-required="ariaRequired"
                        data-slot="field-input"
                        :class="
                            cn(
                                inputClasses,
                                'tabular-nums',
                                isClearable
                                    ? 'pe-16 [@media(pointer:coarse)]:pe-24'
                                    : 'pe-9 [@media(pointer:coarse)]:pe-14',
                            )
                        "
                        @blur="emit('blur', $event)"
                        @focus="emit('focus', $event)"
                    />
                    <div class="absolute end-1 flex items-center gap-0.5">
                        <ComboboxCancel
                            v-if="isClearable && !isControlDisabled && (numericValue !== undefined || searchText.length > 0)"
                            type="button"
                            aria-label="Clear year"
                            class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-full p-1 focus-visible:outline-none focus-visible:ring-2"
                            @click="handleClear"
                        >
                            <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                                <path d="M18 6 6 18" />
                                <path d="m6 6 12 12" />
                            </svg>
                        </ComboboxCancel>
                        <ComboboxTrigger
                            type="button"
                            aria-label="Toggle years"
                            class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-full p-1 focus-visible:outline-none focus-visible:ring-2"
                        >
                            <svg aria-hidden="true" class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m6 9 6 6 6-6" />
                            </svg>
                        </ComboboxTrigger>
                    </div>
                </ComboboxAnchor>

                <ComboboxPortal>
                    <ComboboxContent
                        position="popper"
                        :side-offset="4"
                        class="border-fb-border bg-fb-surface text-fb-foreground max-h-72 w-[var(--reka-combobox-trigger-width)] min-w-36 overflow-hidden rounded-[var(--radius-fb-card)] border shadow-md"
                        :style="{ zIndex: 48 + Math.max(0, modalDepth - 1) * 10 }"
                    >
                        <ComboboxViewport ref="viewportEl" class="max-h-60 overflow-y-auto p-1">
                            <ComboboxEmpty class="text-fb-muted px-3 py-2.5 text-center text-xs">
                                No matching years.
                            </ComboboxEmpty>

                            <div
                                v-if="virtual.isVirtualized.value"
                                class="relative w-full"
                                :style="{ height: `${virtual.totalSize.value}px` }"
                            >
                                <ComboboxItem
                                    v-for="row in virtualYearRows"
                                    :key="row.year"
                                    :value="row.year"
                                    :text-value="String(row.year)"
                                    :style="virtualItemStyle(row.vItem.start)"
                                    class="fb-touch-target data-[highlighted]:bg-fb-surface-muted data-[state=checked]:text-fb-primary relative flex cursor-pointer items-center rounded-[var(--radius-fb-input)] py-1.5 ps-2.5 pe-8 text-sm tabular-nums outline-none select-none"
                                >
                                    <span>{{ row.year }}</span>
                                    <ComboboxItemIndicator
                                        aria-hidden="true"
                                        class="text-fb-primary absolute end-2 inline-flex items-center"
                                    >
                                        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M20 6 9 17l-5-5" />
                                        </svg>
                                    </ComboboxItemIndicator>
                                </ComboboxItem>
                            </div>

                            <template v-else>
                                <ComboboxItem
                                    v-for="year in filteredYears"
                                    :key="year"
                                    :value="year"
                                    :text-value="String(year)"
                                    class="fb-touch-target data-[highlighted]:bg-fb-surface-muted data-[state=checked]:text-fb-primary relative flex cursor-pointer items-center rounded-[var(--radius-fb-input)] py-1.5 ps-2.5 pe-8 text-sm tabular-nums outline-none select-none"
                                >
                                    <span>{{ year }}</span>
                                    <ComboboxItemIndicator
                                        aria-hidden="true"
                                        class="text-fb-primary absolute end-2 inline-flex items-center"
                                    >
                                        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M20 6 9 17l-5-5" />
                                        </svg>
                                    </ComboboxItemIndicator>
                                </ComboboxItem>
                            </template>
                        </ComboboxViewport>
                    </ComboboxContent>
                </ComboboxPortal>
            </ComboboxRoot>
        </template>
    </FieldWrapper>
</template>

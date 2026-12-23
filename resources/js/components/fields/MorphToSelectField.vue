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
    RadioGroupItem,
    RadioGroupRoot,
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
import {
    computed,
    inject,
    nextTick,
    shallowRef,
    useTemplateRef,
    watch,
    type ComponentPublicInstance,
    type InjectionKey,
} from 'vue';
import { useOptionalFormRuntime, useRepeaterRow } from '../../composables/context';
import { useMorphToSelect } from '../../composables/useMorphToSelect';
import { cn } from '../../engine/cn';
import type {
    MorphToSelectConfig,
    MorphToValue,
    MorphTypeOption,
} from '../../types/fields-additional';
import type { FieldComponentProps, FieldSchema } from '../../types/schema';
import FieldWrapper from './shared/FieldWrapper.vue';
import RemoteOptionsFooter from './shared/RemoteOptionsFooter.vue';

const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

const props = defineProps<FieldComponentProps<MorphToValue | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: MorphToValue | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const rowScope = useRepeaterRow();
const modalDepth = inject(FORM_MODAL_DEPTH_KEY, 0);

const recordContainerRef = useTemplateRef<HTMLElement>('recordContainerEl');
const typeSelectTriggerRef = useTemplateRef<ComponentPublicInstance | HTMLElement>('typeSelectTriggerEl');
const recordOpen = shallowRef(false);
const recordSearch = shallowRef('');
let movedFocusToRecord = false;

function readMorphConfig(field: FieldSchema): MorphToSelectConfig {
    const raw =
        (field.props.morph as Partial<MorphToSelectConfig> | undefined) ??
        ((field as FieldSchema & { morph?: Partial<MorphToSelectConfig> }).morph);
    const types: MorphTypeOption[] = Array.isArray(raw?.types) ? raw.types : [];
    const typeSelectComponent =
        raw?.typeSelectComponent === 'segmented-control' ||
        raw?.typeSelectComponent === 'radio-group'
            ? raw.typeSelectComponent
            : 'select';
    const endpoint =
        typeof raw?.endpoint === 'string' && raw.endpoint.length > 0
            ? raw.endpoint
            : (field.remote?.endpoint ?? '');
    return {
        types,
        typeSelectComponent,
        endpoint,
        hydratedSelected: raw?.hydratedSelected ?? null,
    };
}

const config = computed<MorphToSelectConfig>(() => readMorphConfig(props.field));
const isViewMode = computed(() => runtime?.schema.value.mode === 'view');
const isControlDisabled = computed(() => props.disabled || props.readonly);

const effectiveFieldState = computed(() =>
    runtime ? runtime.getFieldState(props.field, rowScope.value) : null,
);

const typeSelectId = computed(() => `${props.id}-type`);
const recordInputId = computed(() => `${props.id}-record`);

const morph = useMorphToSelect({
    path: () => props.field.path,
    types: () => config.value.types,
    endpoint: () => config.value.endpoint,
    contextToken: () => runtime?.contextToken.value ?? '',
    visible: () => effectiveFieldState.value?.visible ?? true,
    hydratedSelected: () => config.value.hydratedSelected,
    modelValue: () => props.modelValue,
    onUpdateModelValue: (next) => {
        emit('update:modelValue', next);
    },
    onTypeChanged: (nextType) => {
        recordSearch.value = '';
        if (nextType !== null && config.value.typeSelectComponent === 'select') {
            movedFocusToRecord = true;
            void nextTick(() => {
                const input = recordContainerRef.value?.querySelector<HTMLInputElement>('input');
                input?.focus();
            });
        }
    },
    onLoaded: (payload) => {
        runtime?.emitEvent('remote-loaded', {
            path: payload.path,
            count: payload.count,
            page: payload.page,
            hasMore: payload.hasMore,
        });
    },
});

function handleSelectCloseAutoFocus(): void {
    if (movedFocusToRecord) {
        movedFocusToRecord = false;
        return;
    }
    const target = typeSelectTriggerRef.value;
    if (target instanceof HTMLElement) {
        target.focus();
    } else if (target && '$el' in target && target.$el instanceof HTMLElement) {
        target.$el.focus();
    }
}

watch(recordOpen, (isOpen) => {
    if (!isOpen) {
        return;
    }
    const cfg = morph.activeTypeConfig.value;
    if (cfg && cfg.minChars === 0 && !morph.hasLoaded.value && !morph.loading.value) {
        void morph.fetchRecords({ targetPage: 1 });
    }
});

const recordLabel = computed<string>(() => morph.activeTypeConfig.value?.label ?? 'Record');
const isRecordDisabled = computed(
    () => isControlDisabled.value || morph.activeType.value === null,
);
const recordPlaceholder = computed<string>(() =>
    morph.activeType.value === null
        ? 'Select a type first'
        : `Select ${recordLabel.value.toLowerCase()}`,
);

const selectedRecordValue = computed<string | number | undefined>(() => {
    if (!props.modelValue || props.modelValue.type !== morph.activeType.value) {
        return undefined;
    }
    return props.modelValue.id;
});

function formatRecordDisplay(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '';
    }
    if (
        morph.selectedOption.value &&
        String(morph.selectedOption.value.value) === String(value)
    ) {
        return morph.selectedOption.value.label;
    }
    const found = morph.optionsWithPinned.value.find(
        (item) => String(item.value) === String(value),
    );
    return found ? found.label : String(value);
}

function handleTypeChange(next: unknown): void {
    if (isControlDisabled.value) {
        return;
    }
    const value = typeof next === 'string' && next.length > 0 ? next : null;
    morph.selectType(value);
}

function handleRecordSelect(next: unknown): void {
    if (isRecordDisabled.value) {
        return;
    }
    if (typeof next === 'string' || typeof next === 'number') {
        morph.selectRecord(next);
        recordSearch.value = '';
        return;
    }
    morph.selectRecord(null);
}

function handleRecordSearchInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    morph.setSearch(target.value);
}

function handleClearRecord(): void {
    recordSearch.value = '';
    morph.selectRecord(null);
}

const viewDisplayText = computed<string>(() => {
    if (!props.modelValue) {
        return props.field.emptyDisplay ?? '—';
    }
    const typeLabel =
        config.value.types.find((t) => t.key === props.modelValue?.type)?.label ??
        props.modelValue.type;
    const itemLabel =
        morph.selectedOption.value?.label ?? String(props.modelValue.id);
    return `${typeLabel}: ${itemLabel}`;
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
            <!-- View mode -->
            <div v-if="isViewMode" class="text-fb-foreground text-sm" data-slot="morph-view">
                <span v-if="morph.isUnavailableType.value" data-state="invalid" class="text-fb-danger">
                    Unavailable option
                </span>
                <span v-else>{{ viewDisplayText }}</span>
            </div>

            <!-- Interactive mode -->
            <div v-else class="flex flex-col gap-3 sm:flex-row sm:items-end">
                <!-- Unavailable hydrated type indicator -->
                <div
                    v-if="morph.isUnavailableType.value"
                    data-state="invalid"
                    class="border-fb-danger/40 bg-fb-danger/10 text-fb-danger w-full rounded-[var(--radius-fb-input)] border px-3 py-2 text-sm"
                >
                    Unavailable option
                    <button
                        v-if="!isControlDisabled"
                        type="button"
                        class="fb-touch-target focus-visible:ring-fb-ring ms-2 inline-flex items-center rounded-sm underline focus-visible:outline-none focus-visible:ring-2"
                        @click="handleTypeChange(null)"
                    >
                        Change
                    </button>
                </div>

                <!-- Type selector (hidden when only a single type is configured) -->
                <div
                    v-if="!morph.isSingleType.value"
                    :class="
                        cn(
                            'flex flex-col gap-1',
                            config.typeSelectComponent === 'select' ? 'sm:w-44' : 'w-full sm:w-auto',
                        )
                    "
                >
                    <label
                        v-if="config.typeSelectComponent === 'select'"
                        :for="typeSelectId"
                        class="text-fb-muted text-xs font-medium"
                    >
                        Type
                    </label>
                    <span v-else :id="`${typeSelectId}-label`" class="text-fb-muted text-xs font-medium">
                        Type
                    </span>

                    <!-- Select type control -->
                    <SelectRoot
                        v-if="config.typeSelectComponent === 'select'"
                        :model-value="morph.activeType.value ?? undefined"
                        :disabled="isControlDisabled"
                        :name="`${field.path}[type]`"
                        @update:model-value="handleTypeChange"
                    >
                        <SelectTrigger
                            :id="typeSelectId"
                            ref="typeSelectTriggerEl"
                            aria-label="Type"
                            data-slot="morph-type-select"
                            :class="
                                cn(
                                    'fb-touch-target border-fb-border bg-fb-surface text-fb-foreground focus-visible:ring-fb-ring flex min-h-10 w-full items-center justify-between gap-2 rounded-[var(--radius-fb-input)] border px-3 text-sm disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2',
                                    invalid && 'border-fb-danger',
                                )
                            "
                        >
                            <SelectValue placeholder="Select type" />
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
                                @close-auto-focus.prevent="handleSelectCloseAutoFocus"
                            >
                                <SelectItem
                                    v-for="typeOpt in morph.types.value"
                                    :key="typeOpt.key"
                                    :value="typeOpt.key"
                                    :text-value="typeOpt.label"
                                    class="fb-touch-target data-[highlighted]:bg-fb-surface-muted data-[state=checked]:text-fb-primary relative flex cursor-pointer items-center rounded-[var(--radius-fb-input)] py-1.5 ps-2.5 pe-8 text-sm outline-none select-none"
                                >
                                    <SelectItemText>{{ typeOpt.label }}</SelectItemText>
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

                    <!-- Segmented control / Radio group type control -->
                    <RadioGroupRoot
                        v-else
                        :model-value="morph.activeType.value ?? undefined"
                        :name="`${field.path}[type]`"
                        :orientation="config.typeSelectComponent === 'segmented-control' ? 'horizontal' : 'vertical'"
                        :disabled="isControlDisabled"
                        :aria-labelledby="`${typeSelectId}-label`"
                        data-slot="morph-type-select"
                        :class="
                            config.typeSelectComponent === 'segmented-control'
                                ? 'border-fb-border bg-fb-surface-muted inline-flex flex-wrap gap-1 rounded-[var(--radius-fb-input)] border p-1'
                                : 'flex flex-col gap-1.5'
                        "
                        @update:model-value="handleTypeChange"
                    >
                        <RadioGroupItem
                            v-for="typeOpt in morph.types.value"
                            :key="typeOpt.key"
                            :value="typeOpt.key"
                            :class="
                                config.typeSelectComponent === 'segmented-control'
                                    ? 'fb-touch-target text-fb-muted data-[state=checked]:bg-fb-surface data-[state=checked]:text-fb-foreground focus-visible:ring-fb-ring inline-flex cursor-pointer items-center justify-center rounded-[calc(var(--radius-fb-input)-2px)] px-3 py-1.5 text-sm font-medium data-[state=checked]:shadow-xs focus-visible:outline-none focus-visible:ring-2'
                                    : 'fb-touch-target text-fb-foreground hover:bg-fb-surface-muted data-[state=checked]:border-fb-primary data-[state=checked]:bg-fb-primary/5 focus-visible:ring-fb-ring border-fb-border inline-flex cursor-pointer items-center gap-2 rounded-[var(--radius-fb-input)] border px-3 py-1.5 text-sm focus-visible:outline-none focus-visible:ring-2'
                            "
                        >
                            <span>{{ typeOpt.label }}</span>
                        </RadioGroupItem>
                    </RadioGroupRoot>
                </div>

                <!-- Record combobox -->
                <div ref="recordContainerEl" class="flex min-w-0 flex-1 flex-col gap-1">
                    <label :for="recordInputId" class="text-fb-muted text-xs font-medium">
                        {{ recordLabel }}
                    </label>

                    <ComboboxRoot
                        v-model:open="recordOpen"
                        :model-value="selectedRecordValue"
                        :ignore-filter="true"
                        :disabled="isRecordDisabled"
                        :name="`${field.path}[id]`"
                        :reset-search-term-on-blur="true"
                        @update:model-value="handleRecordSelect"
                    >
                        <ComboboxAnchor class="relative flex w-full items-center">
                            <ComboboxInput
                                :id="recordInputId"
                                v-model="recordSearch"
                                :display-value="formatRecordDisplay"
                                :placeholder="recordPlaceholder"
                                :disabled="isRecordDisabled"
                                :aria-describedby="describedBy"
                                :aria-invalid="invalid"
                                :aria-required="ariaRequired"
                                data-slot="morph-record-input"
                                :class="
                                    cn(
                                        inputClasses,
                                        'pe-16 [@media(pointer:coarse)]:pe-24',
                                        isRecordDisabled && 'cursor-not-allowed opacity-60',
                                    )
                                "
                                @input="handleRecordSearchInput"
                                @blur="emit('blur', $event)"
                                @focus="emit('focus', $event)"
                            />
                            <div class="absolute end-1 flex items-center gap-0.5">
                                <ComboboxCancel
                                    v-if="!isRecordDisabled && (selectedRecordValue !== undefined || recordSearch.length > 0)"
                                    type="button"
                                    aria-label="Clear record"
                                    class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-full p-1 focus-visible:outline-none focus-visible:ring-2"
                                    @click="handleClearRecord"
                                >
                                    <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                                        <path d="M18 6 6 18" />
                                        <path d="m6 6 12 12" />
                                    </svg>
                                </ComboboxCancel>
                                <ComboboxTrigger
                                    type="button"
                                    :disabled="isRecordDisabled"
                                    aria-label="Toggle records"
                                    class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-full p-1 disabled:cursor-not-allowed focus-visible:outline-none focus-visible:ring-2"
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
                                class="border-fb-border bg-fb-surface text-fb-foreground max-h-72 w-[var(--reka-combobox-trigger-width)] min-w-56 overflow-hidden rounded-[var(--radius-fb-card)] border shadow-md"
                                :style="{ zIndex: 48 + Math.max(0, modalDepth - 1) * 10 }"
                            >
                                <ComboboxViewport class="max-h-60 overflow-y-auto p-1">
                                    <ComboboxEmpty
                                        v-if="morph.hasLoaded.value && !morph.loading.value && !morph.error.value"
                                        class="text-fb-muted px-3 py-2.5 text-center text-xs"
                                    >
                                        No options found.
                                    </ComboboxEmpty>

                                    <ComboboxItem
                                        v-for="opt in morph.optionsWithPinned.value"
                                        :key="`${typeof opt.value}:${String(opt.value)}`"
                                        :value="opt.value"
                                        :disabled="opt.disabled"
                                        :text-value="opt.label"
                                        class="fb-touch-target data-[highlighted]:bg-fb-surface-muted data-[state=checked]:text-fb-primary relative flex cursor-pointer items-center gap-2 rounded-[var(--radius-fb-input)] py-1.5 ps-2.5 pe-8 text-sm outline-none select-none data-[disabled]:pointer-events-none data-[disabled]:opacity-50"
                                    >
                                        <span class="min-w-0 flex-1 truncate">{{ opt.label }}</span>
                                        <ComboboxItemIndicator
                                            aria-hidden="true"
                                            class="text-fb-primary absolute end-2 inline-flex items-center"
                                        >
                                            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M20 6 9 17l-5-5" />
                                            </svg>
                                        </ComboboxItemIndicator>
                                    </ComboboxItem>

                                    <RemoteOptionsFooter
                                        :loading="morph.loading.value"
                                        :loading-more="morph.loadingMore.value"
                                        :error="morph.error.value"
                                        :has-more="morph.hasMore.value"
                                        :empty="morph.optionsWithPinned.value.length === 0"
                                        :count="morph.optionsWithPinned.value.length"
                                        :is-waiting="morph.activeType.value === null"
                                        waiting-placeholder="Select a type first"
                                        :has-loaded="morph.hasLoaded.value"
                                        @retry="morph.retry"
                                        @load-more="morph.loadMore"
                                    />
                                </ComboboxViewport>
                            </ComboboxContent>
                        </ComboboxPortal>
                    </ComboboxRoot>
                </div>
            </div>
        </template>
    </FieldWrapper>
</template>

<script setup lang="ts">
import {
    ComboboxAnchor,
    ComboboxCancel,
    ComboboxContent,
    ComboboxEmpty,
    ComboboxGroup,
    ComboboxInput,
    ComboboxItem,
    ComboboxItemIndicator,
    ComboboxLabel,
    ComboboxPortal,
    ComboboxRoot,
    ComboboxTrigger,
    ComboboxViewport,
} from 'reka-ui';
import { computed, inject, nextTick, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import { useOptionalFormRuntime, useRepeaterRow } from '../../composables/context';
import { useRemoteOptions } from '../../composables/useRemoteOptions';
import { cn } from '../../engine/cn';
import { isSafeKey, resolveFieldModelPath } from '../../engine/path';
import type {
    CreateOptionFormConfig,
    FieldComponentProps,
    OptionItem,
    PostSubmitBehavior,
} from '../../types';
import FormModal, {
    FORM_MODAL_DEPTH_KEY,
    MAX_MODAL_NESTING_DEPTH,
} from '../core/FormModal.vue';
import FieldWrapper from './shared/FieldWrapper.vue';
import OptionTemplateRenderer from './shared/OptionTemplateRenderer.vue';
import RemoteOptionsFooter from './shared/RemoteOptionsFooter.vue';

type ComboboxValue = string | number | Array<string | number> | null;

const props = defineProps<FieldComponentProps<ComboboxValue>>();

const emit = defineEmits<{
    'update:modelValue': [value: ComboboxValue];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const rowScope = useRepeaterRow();
const modalDepth = inject(FORM_MODAL_DEPTH_KEY, 0);

const open = shallowRef(false);
const searchText = shallowRef('');
const localCreatedOptions = ref<OptionItem[]>([]);
const createModalOpen = shallowRef(false);
const createPrefillValue = shallowRef('');
const createStatusMessage = shallowRef<string | null>(null);
let isUnmounted = false;

onBeforeUnmount(() => {
    isUnmounted = true;
});

function mergeUniqueOptions(primary: OptionItem[], secondary: OptionItem[]): OptionItem[] {
    const seen = new Set<string>();
    const merged: OptionItem[] = [];
    for (const opt of primary) {
        const key = `${typeof opt.value}:${String(opt.value)}`;
        if (!seen.has(key)) {
            seen.add(key);
            merged.push(opt);
        }
    }
    for (const opt of secondary) {
        const key = `${typeof opt.value}:${String(opt.value)}`;
        if (!seen.has(key)) {
            seen.add(key);
            merged.push(opt);
        }
    }
    return merged;
}

const isRemote = computed(() => props.field.remote !== null);
const isMultiple = computed(() => props.field.props.multiple === true);
const isClearable = computed(() => props.field.props.clearable !== false);
const optionTemplate = computed(() => props.field.remote?.optionTemplate ?? 'simple');
const maxSelected = computed<number | null>(() => {
    const raw = props.field.props.maxItems ?? props.field.props.maxSelected ?? props.field.props.max;
    return typeof raw === 'number' && Number.isFinite(raw) && raw > 0 ? raw : null;
});
const createConfig = computed<CreateOptionFormConfig | null>(
    () => props.field.createOptionForm ?? null,
);
const createButtonLabel = computed(() => createConfig.value?.buttonLabel || '+ Create new');
const showCreatePlusIcon = computed(() => !createButtonLabel.value.trimStart().startsWith('+'));

const effectiveFieldState = computed(() =>
    runtime ? runtime.getFieldState(props.field, rowScope.value) : null,
);

const remote = useRemoteOptions({
    path: () => props.field.path,
    remote: () => props.field.remote,
    contextToken: () => runtime?.contextToken.value ?? '',
    state: () => runtime?.values ?? {},
    rowScope: () => rowScope.value,
    visible: () => effectiveFieldState.value?.visible ?? true,
    fetchAllowed: () => effectiveFieldState.value?.fetchAllowed ?? true,
    currentValue: () => props.modelValue,
    onClearValue: () => {
        emit('update:modelValue', isMultiple.value ? [] : null);
    },
    onFilterValues: (validValues) => {
        if (isMultiple.value) {
            emit('update:modelValue', validValues);
        }
    },
    onLoaded: (payload) => {
        runtime?.emitEvent('remote-loaded', payload);
    },
});

const sourceOptions = computed<OptionItem[]>(() =>
    isRemote.value
        ? remote.optionsWithPinned.value
        : mergeUniqueOptions(
              localCreatedOptions.value,
              effectiveFieldState.value?.options ?? props.field.options,
          ),
);

interface GroupedOptions {
    label: string | null;
    items: OptionItem[];
}

const groupedOptions = computed<GroupedOptions[]>(() => {
    const groups: GroupedOptions[] = [];
    const byLabel = new Map<string, OptionItem[]>();
    const ungrouped: OptionItem[] = [];

    for (const opt of sourceOptions.value) {
        if (opt.group) {
            let bucket = byLabel.get(opt.group);
            if (!bucket) {
                bucket = [];
                byLabel.set(opt.group, bucket);
                groups.push({ label: opt.group, items: bucket });
            }
            bucket.push(opt);
        } else {
            ungrouped.push(opt);
        }
    }

    if (ungrouped.length > 0) {
        return [{ label: null, items: ungrouped }, ...groups];
    }
    return groups;
});

const optionByKey = computed(() => {
    const map = new Map<string, OptionItem>();
    for (const opt of sourceOptions.value) {
        map.set(`${typeof opt.value}:${String(opt.value)}`, opt);
    }
    for (const opt of remote.selectedOptions.value) {
        map.set(`${typeof opt.value}:${String(opt.value)}`, opt);
    }
    return map;
});

const labelByStringValue = computed(() => {
    const map = new Map<string, string>();
    for (const opt of sourceOptions.value) {
        map.set(String(opt.value), opt.label);
    }
    for (const opt of remote.selectedOptions.value) {
        map.set(String(opt.value), opt.label);
    }
    return map;
});

const selectedMultipleValues = computed<Array<string | number>>(() =>
    Array.isArray(props.modelValue) ? props.modelValue : [],
);

const pinnedSelectedItems = computed<OptionItem[]>(() =>
    selectedMultipleValues.value.map((val) => {
        const key = `${typeof val}:${String(val)}`;
        return optionByKey.value.get(key) ?? { value: val, label: String(val) };
    }),
);

const isControlDisabled = computed(
    () => props.disabled || props.readonly || remote.isWaiting.value,
);
const canCreateOption = computed<boolean>(
    () =>
        createConfig.value !== null &&
        !isControlDisabled.value &&
        modalDepth < MAX_MODAL_NESTING_DEPTH,
);

const createModalInitialValues = computed<Record<string, unknown> | undefined>(() => {
    const cfg = createConfig.value;
    const query = createPrefillValue.value;
    if (
        !cfg?.prefillField ||
        query === '' ||
        cfg.prefillField.split('.').some((segment) => !isSafeKey(segment))
    ) {
        return undefined;
    }
    return { [cfg.prefillField]: query };
});

function restoreTriggerFocus(): void {
    void nextTick(() => {
        if (isUnmounted || typeof document === 'undefined') {
            return;
        }
        document.getElementById(props.id)?.focus();
    });
}

function openCreateModal(): void {
    if (!canCreateOption.value) {
        return;
    }
    createPrefillValue.value = searchText.value.trim();
    createModalOpen.value = true;
    open.value = false;
}

function closeCreateModal(): void {
    if (!createModalOpen.value) {
        return;
    }
    createModalOpen.value = false;
    createPrefillValue.value = '';
    restoreTriggerFocus();
}

function handleCreateModalOpenChange(nextOpen: boolean): void {
    if (!nextOpen) {
        closeCreateModal();
    }
}

function applyCreatedOption(option: OptionItem): void {
    if (isRemote.value) {
        remote.injectOption(option);
    } else {
        localCreatedOptions.value = mergeUniqueOptions([option], localCreatedOptions.value);
    }

    if (isMultiple.value) {
        if (selectedMultipleValues.value.includes(option.value)) {
            createStatusMessage.value = null;
        } else if (
            maxSelected.value !== null &&
            selectedMultipleValues.value.length >= maxSelected.value
        ) {
            createStatusMessage.value = `Created "${option.label}", but the maximum of ${maxSelected.value} selected options has been reached.`;
        } else {
            createStatusMessage.value = null;
            handleModelUpdate([...selectedMultipleValues.value, option.value]);
        }
    } else {
        createStatusMessage.value = null;
        handleModelUpdate(option.value);
    }

    searchText.value = '';
    if (isRemote.value && remote.search.value !== '') {
        remote.setSearch('');
    }

    runtime?.emitEvent('option-created', {
        path: resolveFieldModelPath(props.field.path, rowScope.value),
        option,
    });
}

function handleCreateSubmitSuccess(payload: {
    formId: string;
    postSubmit: PostSubmitBehavior;
    createdOption?: OptionItem | null;
}): void {
    const option = payload.createdOption;
    if (
        option &&
        (typeof option.value === 'string' || typeof option.value === 'number') &&
        typeof option.label === 'string'
    ) {
        applyCreatedOption(option);
    }
    closeCreateModal();
}

const effectivePlaceholder = computed(() => {
    if (remote.isWaiting.value) {
        return remote.waitingPlaceholder.value ?? 'Select a parent option first';
    }
    return props.field.placeholder ?? 'Search and select...';
});

function formatDisplayValue(raw: unknown): string {
    if (raw === null || raw === undefined || raw === '') {
        return '';
    }
    if (typeof raw === 'string' || typeof raw === 'number') {
        return labelByStringValue.value.get(String(raw)) ?? String(raw);
    }
    return '';
}

function isOptionSelected(value: string | number): boolean {
    if (isMultiple.value) {
        return selectedMultipleValues.value.includes(value);
    }
    return props.modelValue === value;
}

function handleModelUpdate(raw: unknown): void {
    if (isMultiple.value) {
        const nextList = Array.isArray(raw)
            ? raw.filter((v): v is string | number => typeof v === 'string' || typeof v === 'number')
            : [];
        emit('update:modelValue', nextList);
        if (isRemote.value) {
            const pinned: OptionItem[] = [];
            for (const val of nextList) {
                const found = optionByKey.value.get(`${typeof val}:${String(val)}`);
                if (found) {
                    pinned.push(found);
                }
            }
            remote.pinSelected(pinned);
        }
        return;
    }

    const nextSingle =
        typeof raw === 'string' || typeof raw === 'number' ? raw : null;
    emit('update:modelValue', nextSingle);
    if (isRemote.value) {
        const matched =
            nextSingle !== null
                ? optionByKey.value.get(`${typeof nextSingle}:${String(nextSingle)}`)
                : undefined;
        remote.pinSelected(matched ? [matched] : []);
    }
}

function removeChip(val: string | number): void {
    if (!isMultiple.value || isControlDisabled.value) {
        return;
    }
    createStatusMessage.value = null;
    const next = selectedMultipleValues.value.filter((item) => item !== val);
    handleModelUpdate(next);
}

function handleClear(): void {
    createStatusMessage.value = null;
    searchText.value = '';
    handleModelUpdate(isMultiple.value ? [] : null);
    if (isRemote.value) {
        remote.setSearch('');
    }
}

function handleSearchInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    searchText.value = target.value;
    if (isRemote.value) {
        remote.setSearch(target.value);
    }
}

function handleEscapeKeydown(event: KeyboardEvent): void {
    if (!open.value || event.isComposing || event.keyCode === 229) {
        return;
    }
    if (event.key === 'Escape' || event.key === 'Esc') {
        open.value = false;
        event.preventDefault();
    }
}

watch(open, (isOpen) => {
    if (isOpen && isRemote.value && !remote.isWaiting.value && !remote.hasLoaded.value) {
        void remote.fetchOptions({ targetPage: 1 });
    }
});

watch(
    () => props.modelValue,
    (next) => {
        if (isRemote.value) {
            remote.syncSelectedFromValues(next);
        }
    },
);

const singleModelValue = computed<string | number | undefined>(() => {
    if (isMultiple.value || props.modelValue === null || props.modelValue === undefined || Array.isArray(props.modelValue)) {
        return undefined;
    }
    return props.modelValue;
});
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :disabled="isControlDisabled"
        :readonly="readonly"
        :required="required"
        :loading="loading || remote.loading.value"
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <div class="space-y-2" @keydown="handleEscapeKeydown">
                <div
                    v-if="isMultiple && pinnedSelectedItems.length > 0"
                    class="flex flex-wrap gap-1.5"
                >
                    <span
                        v-for="item in pinnedSelectedItems"
                        :key="`${typeof item.value}:${String(item.value)}`"
                        class="border-fb-border bg-fb-surface-muted text-fb-foreground inline-flex max-w-full items-center gap-1 rounded-[var(--radius-fb-input)] border ps-2 pe-1 py-0.5 text-xs font-medium"
                    >
                        <span class="truncate">{{ item.label }}</span>
                        <button
                            v-if="!isControlDisabled"
                            type="button"
                            :aria-label="`Remove ${item.label}`"
                            class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex shrink-0 items-center justify-center rounded-sm focus-visible:outline-none focus-visible:ring-2"
                            @click="removeChip(item.value)"
                        >
                            <svg
                                aria-hidden="true"
                                class="size-3"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >
                                <path d="M18 6 6 18" />
                                <path d="m6 6 12 12" />
                            </svg>
                        </button>
                    </span>
                </div>

                <!-- Multiple mode: omit displayValue (Reka UI v2 does not support displayValue with multiple) -->
                <ComboboxRoot
                    v-if="isMultiple"
                    v-model:open="open"
                    :model-value="selectedMultipleValues"
                    :multiple="true"
                    :ignore-filter="isRemote"
                    :disabled="isControlDisabled"
                    :name="field.path"
                    :reset-search-term-on-blur="true"
                    @update:model-value="handleModelUpdate"
                >
                    <ComboboxAnchor class="relative flex w-full items-center">
                        <ComboboxInput
                            :id="id"
                            v-model="searchText"
                            :placeholder="effectivePlaceholder"
                            :disabled="isControlDisabled"
                            :aria-describedby="describedBy"
                            :aria-invalid="invalid"
                            :aria-required="ariaRequired"
                            data-slot="field-input"
                            :class="cn(inputClasses, isClearable ? 'pe-16 [@media(pointer:coarse)]:pe-24' : 'pe-9 [@media(pointer:coarse)]:pe-14')"
                            @input="handleSearchInput"
                            @blur="emit('blur', $event)"
                            @focus="emit('focus', $event)"
                        />
                        <div class="absolute end-1 flex items-center gap-0.5">
                            <ComboboxCancel
                                v-if="isClearable && !isControlDisabled && (selectedMultipleValues.length > 0 || searchText.length > 0)"
                                type="button"
                                aria-label="Clear selection"
                                class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-full p-1 focus-visible:outline-none focus-visible:ring-2"
                                @click="handleClear"
                            >
                                <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M18 6 6 18" />
                                    <path d="m6 6 12 12" />
                                </svg>
                            </ComboboxCancel>
                            <ComboboxTrigger
                                type="button"
                                aria-label="Toggle options"
                                class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-full p-1 focus-visible:outline-none focus-visible:ring-2"
                            >
                                <svg v-if="loading || remote.loading.value" aria-hidden="true" class="size-4 motion-safe:animate-spin" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                                    <path d="M21 12a9 9 0 1 1-6.219-8.56" />
                                </svg>
                                <svg v-else aria-hidden="true" class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="m6 9 6 6 6-6" />
                                </svg>
                            </ComboboxTrigger>
                        </div>
                    </ComboboxAnchor>

                    <ComboboxPortal>
                        <ComboboxContent
                            position="popper"
                            :side-offset="4"
                            class="border-fb-border bg-fb-surface text-fb-foreground z-50 max-h-80 w-[var(--reka-combobox-trigger-width)] min-w-56 overflow-hidden rounded-[var(--radius-fb-card)] border shadow-md"
                        >
                            <ComboboxViewport class="max-h-60 overflow-y-auto p-1">
                                <ComboboxEmpty
                                    v-if="!isRemote"
                                    class="text-fb-muted px-3 py-2.5 text-center text-xs"
                                >
                                    No options found.
                                </ComboboxEmpty>

                                <ComboboxGroup
                                    v-for="(group, groupIdx) in groupedOptions"
                                    :key="group.label ?? `group-${groupIdx}`"
                                >
                                    <ComboboxLabel
                                        v-if="group.label"
                                        class="text-fb-muted px-2.5 py-1.5 text-xs font-semibold"
                                    >
                                        {{ group.label }}
                                    </ComboboxLabel>

                                    <ComboboxItem
                                        v-for="opt in group.items"
                                        :key="`${typeof opt.value}:${String(opt.value)}`"
                                        :value="opt.value"
                                        :disabled="opt.disabled"
                                        :text-value="opt.label"
                                        class="fb-touch-target data-[highlighted]:bg-fb-surface-muted data-[state=checked]:text-fb-primary relative flex cursor-pointer items-center gap-2 rounded-[var(--radius-fb-input)] py-1.5 ps-2.5 pe-8 text-sm outline-none select-none data-[disabled]:pointer-events-none data-[disabled]:opacity-50"
                                    >
                                        <span class="min-w-0 flex-1">
                                            <slot name="option" :option="opt" :selected="isOptionSelected(opt.value)">
                                                <OptionTemplateRenderer :option="opt" :template="optionTemplate" :selected="isOptionSelected(opt.value)" />
                                            </slot>
                                        </span>
                                        <ComboboxItemIndicator aria-hidden="true" class="text-fb-primary absolute end-2 inline-flex items-center">
                                            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M20 6 9 17l-5-5" />
                                            </svg>
                                        </ComboboxItemIndicator>
                                    </ComboboxItem>
                                </ComboboxGroup>

                                <RemoteOptionsFooter
                                    v-if="isRemote"
                                    :loading="remote.loading.value"
                                    :loading-more="remote.loadingMore.value"
                                    :error="remote.error.value"
                                    :has-more="remote.hasMore.value"
                                    :empty="sourceOptions.length === 0"
                                    :count="sourceOptions.length"
                                    :is-waiting="remote.isWaiting.value"
                                    :waiting-placeholder="remote.waitingPlaceholder.value"
                                    :has-loaded="remote.hasLoaded.value"
                                    @retry="remote.retry"
                                    @load-more="remote.loadMore"
                                />
                            </ComboboxViewport>

                            <div
                                v-if="canCreateOption && createConfig"
                                class="border-fb-border border-t p-1.5"
                            >
                                <button
                                    type="button"
                                    data-slot="create-option-button"
                                    class="fb-touch-target text-fb-primary hover:bg-fb-surface-muted focus-visible:ring-fb-ring flex w-full items-center gap-1.5 rounded-[var(--radius-fb-input)] px-2.5 py-1.5 text-start text-xs font-medium focus-visible:outline-none focus-visible:ring-2"
                                    @click="openCreateModal"
                                >
                                    <svg
                                        v-if="showCreatePlusIcon"
                                        aria-hidden="true"
                                        class="size-3.5 shrink-0"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        stroke-width="2"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                    >
                                        <path d="M12 5v14" />
                                        <path d="M5 12h14" />
                                    </svg>
                                    <span>{{ createButtonLabel }}</span>
                                </button>
                            </div>
                        </ComboboxContent>
                    </ComboboxPortal>
                </ComboboxRoot>

                <!-- Single-select mode -->
                <ComboboxRoot
                    v-else
                    v-model:open="open"
                    :model-value="singleModelValue"
                    :ignore-filter="isRemote"
                    :disabled="isControlDisabled"
                    :name="field.path"
                    :reset-search-term-on-blur="true"
                    @update:model-value="handleModelUpdate"
                >
                    <ComboboxAnchor class="relative flex w-full items-center">
                        <ComboboxInput
                            :id="id"
                            v-model="searchText"
                            :display-value="formatDisplayValue"
                            :placeholder="effectivePlaceholder"
                            :disabled="isControlDisabled"
                            :aria-describedby="describedBy"
                            :aria-invalid="invalid"
                            :aria-required="ariaRequired"
                            data-slot="field-input"
                            :class="cn(inputClasses, isClearable ? 'pe-16 [@media(pointer:coarse)]:pe-24' : 'pe-9 [@media(pointer:coarse)]:pe-14')"
                            @input="handleSearchInput"
                            @blur="emit('blur', $event)"
                            @focus="emit('focus', $event)"
                        />
                        <div class="absolute end-1 flex items-center gap-0.5">
                            <ComboboxCancel
                                v-if="isClearable && !isControlDisabled && (singleModelValue !== undefined || searchText.length > 0)"
                                type="button"
                                aria-label="Clear selection"
                                class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-full p-1 focus-visible:outline-none focus-visible:ring-2"
                                @click="handleClear"
                            >
                                <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M18 6 6 18" />
                                    <path d="m6 6 12 12" />
                                </svg>
                            </ComboboxCancel>
                            <ComboboxTrigger
                                type="button"
                                aria-label="Toggle options"
                                class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-full p-1 focus-visible:outline-none focus-visible:ring-2"
                            >
                                <svg v-if="loading || remote.loading.value" aria-hidden="true" class="size-4 motion-safe:animate-spin" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                                    <path d="M21 12a9 9 0 1 1-6.219-8.56" />
                                </svg>
                                <svg v-else aria-hidden="true" class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="m6 9 6 6 6-6" />
                                </svg>
                            </ComboboxTrigger>
                        </div>
                    </ComboboxAnchor>

                    <ComboboxPortal>
                        <ComboboxContent
                            position="popper"
                            :side-offset="4"
                            class="border-fb-border bg-fb-surface text-fb-foreground z-50 max-h-80 w-[var(--reka-combobox-trigger-width)] min-w-56 overflow-hidden rounded-[var(--radius-fb-card)] border shadow-md"
                        >
                            <ComboboxViewport class="max-h-60 overflow-y-auto p-1">
                                <ComboboxEmpty
                                    v-if="!isRemote"
                                    class="text-fb-muted px-3 py-2.5 text-center text-xs"
                                >
                                    No options found.
                                </ComboboxEmpty>

                                <ComboboxGroup
                                    v-for="(group, groupIdx) in groupedOptions"
                                    :key="group.label ?? `group-${groupIdx}`"
                                >
                                    <ComboboxLabel
                                        v-if="group.label"
                                        class="text-fb-muted px-2.5 py-1.5 text-xs font-semibold"
                                    >
                                        {{ group.label }}
                                    </ComboboxLabel>

                                    <ComboboxItem
                                        v-for="opt in group.items"
                                        :key="`${typeof opt.value}:${String(opt.value)}`"
                                        :value="opt.value"
                                        :disabled="opt.disabled"
                                        :text-value="opt.label"
                                        class="fb-touch-target data-[highlighted]:bg-fb-surface-muted data-[state=checked]:text-fb-primary relative flex cursor-pointer items-center gap-2 rounded-[var(--radius-fb-input)] py-1.5 ps-2.5 pe-8 text-sm outline-none select-none data-[disabled]:pointer-events-none data-[disabled]:opacity-50"
                                    >
                                        <span class="min-w-0 flex-1">
                                            <slot name="option" :option="opt" :selected="isOptionSelected(opt.value)">
                                                <OptionTemplateRenderer :option="opt" :template="optionTemplate" :selected="isOptionSelected(opt.value)" />
                                            </slot>
                                        </span>
                                        <ComboboxItemIndicator aria-hidden="true" class="text-fb-primary absolute end-2 inline-flex items-center">
                                            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M20 6 9 17l-5-5" />
                                            </svg>
                                        </ComboboxItemIndicator>
                                    </ComboboxItem>
                                </ComboboxGroup>

                                <RemoteOptionsFooter
                                    v-if="isRemote"
                                    :loading="remote.loading.value"
                                    :loading-more="remote.loadingMore.value"
                                    :error="remote.error.value"
                                    :has-more="remote.hasMore.value"
                                    :empty="sourceOptions.length === 0"
                                    :count="sourceOptions.length"
                                    :is-waiting="remote.isWaiting.value"
                                    :waiting-placeholder="remote.waitingPlaceholder.value"
                                    :has-loaded="remote.hasLoaded.value"
                                    @retry="remote.retry"
                                    @load-more="remote.loadMore"
                                />
                            </ComboboxViewport>

                            <div
                                v-if="canCreateOption && createConfig"
                                class="border-fb-border border-t p-1.5"
                            >
                                <button
                                    type="button"
                                    data-slot="create-option-button"
                                    class="fb-touch-target text-fb-primary hover:bg-fb-surface-muted focus-visible:ring-fb-ring flex w-full items-center gap-1.5 rounded-[var(--radius-fb-input)] px-2.5 py-1.5 text-start text-xs font-medium focus-visible:outline-none focus-visible:ring-2"
                                    @click="openCreateModal"
                                >
                                    <svg
                                        v-if="showCreatePlusIcon"
                                        aria-hidden="true"
                                        class="size-3.5 shrink-0"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        stroke-width="2"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                    >
                                        <path d="M12 5v14" />
                                        <path d="M5 12h14" />
                                    </svg>
                                    <span>{{ createButtonLabel }}</span>
                                </button>
                            </div>
                        </ComboboxContent>
                    </ComboboxPortal>
                </ComboboxRoot>

                <p
                    v-if="createStatusMessage"
                    role="status"
                    aria-live="polite"
                    class="text-fb-muted text-start text-xs"
                >
                    {{ createStatusMessage }}
                </p>
            </div>

            <FormModal
                v-if="canCreateOption && createConfig && createModalOpen"
                :open="createModalOpen"
                :lazy="{ url: createConfig.endpoint, token: createConfig.schemaToken }"
                :title="createConfig.modalTitle"
                :size="createConfig.modalSize"
                :mode="createConfig.modalMode"
                submit-mode="json"
                :initial-value-overrides="createModalInitialValues"
                @update:open="handleCreateModalOpenChange"
                @submit-success="handleCreateSubmitSuccess"
            />
        </template>
    </FieldWrapper>
</template>

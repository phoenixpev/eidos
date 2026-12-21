<script setup lang="ts">
import { PopoverContent, PopoverPortal, PopoverRoot, PopoverTrigger } from 'reka-ui';
import { computed, inject, nextTick, onBeforeUnmount, ref, shallowRef, useTemplateRef, watch } from 'vue';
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

type MultiValue = Array<string | number>;

const props = defineProps<FieldComponentProps<MultiValue | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: MultiValue];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const rowScope = useRepeaterRow();
const modalDepth = inject(FORM_MODAL_DEPTH_KEY, 0);

const open = shallowRef(false);
const localSearch = shallowRef('');
const activeIndex = shallowRef(0);
const localCreatedOptions = ref<OptionItem[]>([]);
const createModalOpen = shallowRef(false);
const createPrefillValue = shallowRef('');
const createStatusMessage = shallowRef<string | null>(null);
const searchInputRef = useTemplateRef<HTMLInputElement>('searchInput');
const triggerRef = useTemplateRef<HTMLButtonElement>('triggerEl');
let focusRafId: number | null = null;
let isUnmounted = false;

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

function cancelFocusRaf(): void {
    if (focusRafId !== null && typeof cancelAnimationFrame === 'function') {
        cancelAnimationFrame(focusRafId);
        focusRafId = null;
    }
}

onBeforeUnmount(() => {
    isUnmounted = true;
    cancelFocusRaf();
});

const isRemote = computed(() => props.field.remote !== null);
const isSearchable = computed(() =>
    isRemote.value
        ? props.field.remote?.searchable !== false
        : props.field.props.searchable !== false,
);
const isClearable = computed(() => props.field.props.clearable !== false);
const optionTemplate = computed(() => props.field.remote?.optionTemplate ?? 'simple');
const createConfig = computed<CreateOptionFormConfig | null>(
    () => props.field.createOptionForm ?? null,
);
const createButtonLabel = computed(() => createConfig.value?.buttonLabel || '+ Create new');
const showCreatePlusIcon = computed(() => !createButtonLabel.value.trimStart().startsWith('+'));

const maxSelected = computed<number | null>(() => {
    const raw = props.field.props.maxItems ?? props.field.props.maxSelected ?? props.field.props.max;
    return typeof raw === 'number' && Number.isFinite(raw) && raw > 0 ? raw : null;
});

const effectiveFieldState = computed(() =>
    runtime ? runtime.getFieldState(props.field, rowScope.value) : null,
);

const selectedValues = computed<MultiValue>(() =>
    Array.isArray(props.modelValue) ? props.modelValue : [],
);

const remote = useRemoteOptions({
    path: () => props.field.path,
    remote: () => props.field.remote,
    contextToken: () => runtime?.contextToken.value ?? '',
    state: () => runtime?.values ?? {},
    rowScope: () => rowScope.value,
    visible: () => effectiveFieldState.value?.visible ?? true,
    fetchAllowed: () => effectiveFieldState.value?.fetchAllowed ?? true,
    currentValue: () => selectedValues.value,
    onClearValue: () => {
        emit('update:modelValue', []);
    },
    onFilterValues: (validValues) => {
        emit('update:modelValue', validValues);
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

const visibleOptions = computed<OptionItem[]>(() => {
    if (isRemote.value) {
        return remote.optionsWithPinned.value;
    }
    const term = localSearch.value.trim().toLowerCase();
    if (!term || !isSearchable.value) {
        return sourceOptions.value;
    }
    return sourceOptions.value.filter(
        (opt) =>
            opt.label.toLowerCase().includes(term) ||
            (opt.description?.toLowerCase().includes(term) ?? false),
    );
});

const optionMap = computed(() => {
    const map = new Map<string, OptionItem>();
    for (const opt of sourceOptions.value) {
        map.set(`${typeof opt.value}:${String(opt.value)}`, opt);
    }
    for (const opt of remote.selectedOptions.value) {
        map.set(`${typeof opt.value}:${String(opt.value)}`, opt);
    }
    return map;
});

const pinnedSelectedItems = computed<OptionItem[]>(() =>
    selectedValues.value.map((val) => {
        const key = `${typeof val}:${String(val)}`;
        return (
            optionMap.value.get(key) ?? {
                value: val,
                label: String(val),
            }
        );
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
        if (isUnmounted) {
            return;
        }
        triggerRef.value?.focus();
    });
}

function openCreateModal(): void {
    if (!canCreateOption.value) {
        return;
    }
    createPrefillValue.value = localSearch.value.trim();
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

    if (selectedValues.value.includes(option.value)) {
        createStatusMessage.value = null;
    } else if (
        maxSelected.value !== null &&
        selectedValues.value.length >= maxSelected.value
    ) {
        createStatusMessage.value = `Created "${option.label}", but the maximum of ${maxSelected.value} selected options has been reached.`;
    } else {
        createStatusMessage.value = null;
        commitSelection([...selectedValues.value, option.value]);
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
    return props.field.placeholder ?? 'Select options';
});

function isSelected(value: string | number): boolean {
    return selectedValues.value.includes(value);
}

function isOptionBlocked(opt: OptionItem): boolean {
    if (opt.disabled) {
        return true;
    }
    if (maxSelected.value !== null && !isSelected(opt.value)) {
        return selectedValues.value.length >= maxSelected.value;
    }
    return false;
}

function commitSelection(nextValues: MultiValue): void {
    emit('update:modelValue', nextValues);
    if (isRemote.value) {
        const pinned: OptionItem[] = [];
        for (const val of nextValues) {
            const found = optionMap.value.get(`${typeof val}:${String(val)}`);
            if (found) {
                pinned.push(found);
            }
        }
        remote.pinSelected(pinned);
    }
}

function toggleOption(opt: OptionItem): void {
    if (isControlDisabled.value || isOptionBlocked(opt)) {
        return;
    }
    const exists = isSelected(opt.value);
    const next = exists
        ? selectedValues.value.filter((v) => v !== opt.value)
        : [...selectedValues.value, opt.value];
    commitSelection(next);
}

function removeValue(value: string | number): void {
    if (isControlDisabled.value) {
        return;
    }
    createStatusMessage.value = null;
    commitSelection(selectedValues.value.filter((v) => v !== value));
}

function clearAll(): void {
    if (isControlDisabled.value) {
        return;
    }
    createStatusMessage.value = null;
    commitSelection([]);
}

function handleSearchInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    localSearch.value = target.value;
    activeIndex.value = 0;
    if (isRemote.value) {
        remote.setSearch(target.value);
    }
}

function scrollActiveOptionIntoView(): void {
    void nextTick(() => {
        if (typeof document === 'undefined') {
            return;
        }
        const el = document.getElementById(optionId(activeIndex.value));
        if (el && typeof el.scrollIntoView === 'function') {
            el.scrollIntoView({ block: 'nearest' });
        }
    });
}

function handleSearchKeydown(event: KeyboardEvent): void {
    const count = visibleOptions.value.length;
    if (count === 0) {
        return;
    }
    if (event.key === 'ArrowDown') {
        event.preventDefault();
        activeIndex.value = (activeIndex.value + 1) % count;
        scrollActiveOptionIntoView();
    } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        activeIndex.value = (activeIndex.value - 1 + count) % count;
        scrollActiveOptionIntoView();
    } else if (event.key === 'Enter') {
        event.preventDefault();
        const opt = visibleOptions.value[activeIndex.value];
        if (opt) {
            toggleOption(opt);
        }
    }
}

function findFirstEnabledIndex(): number {
    const idx = visibleOptions.value.findIndex((opt) => !isOptionBlocked(opt));
    return idx >= 0 ? idx : 0;
}

function findLastEnabledIndex(): number {
    for (let i = visibleOptions.value.length - 1; i >= 0; i -= 1) {
        const opt = visibleOptions.value[i];
        if (opt && !isOptionBlocked(opt)) {
            return i;
        }
    }
    return Math.max(0, visibleOptions.value.length - 1);
}

function stepEnabledIndex(start: number, delta: 1 | -1): number {
    const count = visibleOptions.value.length;
    if (count === 0) {
        return 0;
    }
    for (let step = 1; step <= count; step += 1) {
        const candidate = (start + delta * step + count) % count;
        const opt = visibleOptions.value[candidate];
        if (opt && !isOptionBlocked(opt)) {
            return candidate;
        }
    }
    return Math.min(Math.max(start, 0), count - 1);
}

function focusActiveOption(): void {
    void nextTick(() => {
        if (typeof document === 'undefined' || visibleOptions.value.length === 0) {
            return;
        }
        const idx = Math.min(Math.max(activeIndex.value, 0), visibleOptions.value.length - 1);
        const el = document.getElementById(optionId(idx));
        el?.focus();
        if (el && typeof el.scrollIntoView === 'function') {
            el.scrollIntoView({ block: 'nearest' });
        }
    });
}

function handleListboxKeydown(event: KeyboardEvent): void {
    if (isSearchable.value) {
        return;
    }
    const count = visibleOptions.value.length;
    if (count === 0) {
        return;
    }
    if (event.key === 'ArrowDown') {
        event.preventDefault();
        activeIndex.value = stepEnabledIndex(activeIndex.value, 1);
        focusActiveOption();
    } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        activeIndex.value = stepEnabledIndex(activeIndex.value, -1);
        focusActiveOption();
    } else if (event.key === 'Home') {
        event.preventDefault();
        activeIndex.value = findFirstEnabledIndex();
        focusActiveOption();
    } else if (event.key === 'End') {
        event.preventDefault();
        activeIndex.value = findLastEnabledIndex();
        focusActiveOption();
    } else if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        const opt = visibleOptions.value[activeIndex.value];
        if (opt) {
            toggleOption(opt);
        }
    }
}

watch(
    () => visibleOptions.value.length,
    (count) => {
        if (count === 0) {
            activeIndex.value = 0;
        } else if (activeIndex.value >= count) {
            activeIndex.value = count - 1;
        }
    },
);

watch(open, (isOpen) => {
    cancelFocusRaf();
    if (isOpen) {
        activeIndex.value = findFirstEnabledIndex();
        if (isRemote.value && !remote.isWaiting.value && !remote.hasLoaded.value) {
            void remote.fetchOptions({ targetPage: 1 });
        }
        if (typeof requestAnimationFrame === 'function') {
            focusRafId = requestAnimationFrame(() => {
                focusRafId = null;
                if (isSearchable.value) {
                    searchInputRef.value?.focus();
                } else {
                    focusActiveOption();
                }
            });
        } else if (isSearchable.value) {
            void nextTick(() => searchInputRef.value?.focus());
        } else {
            focusActiveOption();
        }
    } else {
        localSearch.value = '';
        if (isRemote.value && remote.search.value !== '') {
            remote.setSearch('');
        }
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

const listboxId = computed(() => `${props.id}-listbox`);

function optionId(index: number): string {
    return `${listboxId.value}-opt-${index}`;
}

const activeOptionId = computed<string | undefined>(() => {
    if (!open.value || visibleOptions.value.length === 0) {
        return undefined;
    }
    const idx = Math.min(Math.max(activeIndex.value, 0), visibleOptions.value.length - 1);
    return optionId(idx);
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
            <div class="space-y-2">
                <div
                    v-if="pinnedSelectedItems.length > 0"
                    class="flex flex-wrap gap-1.5"
                    aria-label="Selected options"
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
                            @click="removeValue(item.value)"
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

                <PopoverRoot v-model:open="open">
                    <PopoverTrigger as-child>
                        <button
                            :id="id"
                            ref="triggerEl"
                            type="button"
                            :role="isSearchable ? undefined : 'combobox'"
                            :disabled="isControlDisabled"
                            :aria-expanded="open"
                            :aria-controls="open ? listboxId : undefined"
                            :aria-haspopup="isSearchable ? 'dialog' : 'listbox'"
                            :aria-describedby="describedBy"
                            :aria-invalid="invalid"
                            :aria-required="isSearchable ? undefined : ariaRequired"
                            data-slot="field-input"
                            :class="
                                cn(
                                    inputClasses,
                                    'fb-touch-target relative flex min-h-10 w-full cursor-pointer items-center justify-between gap-2 text-start',
                                    isControlDisabled && 'cursor-not-allowed',
                                )
                            "
                            @keydown.down.prevent="!isControlDisabled && (open = true)"
                            @blur="emit('blur', $event)"
                            @focus="emit('focus', $event)"
                        >
                            <span
                                :class="
                                    cn(
                                        'min-w-0 flex-1 truncate text-sm',
                                        pinnedSelectedItems.length === 0 && 'text-fb-muted',
                                    )
                                "
                            >
                                {{
                                    pinnedSelectedItems.length === 0
                                        ? effectivePlaceholder
                                        : pinnedSelectedItems.length === 1
                                          ? (pinnedSelectedItems[0]?.label ?? effectivePlaceholder)
                                          : `${pinnedSelectedItems.length} selected`
                                }}
                            </span>

                            <span
                                aria-hidden="true"
                                class="text-fb-muted pointer-events-none flex shrink-0 items-center"
                            >
                                <svg
                                    v-if="loading || remote.loading.value"
                                    class="size-4 motion-safe:animate-spin"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                >
                                    <path d="M21 12a9 9 0 1 1-6.219-8.56" />
                                </svg>
                                <svg
                                    v-else
                                    class="size-4"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                >
                                    <path d="m6 9 6 6 6-6" />
                                </svg>
                            </span>
                        </button>
                    </PopoverTrigger>

                    <PopoverPortal>
                        <PopoverContent
                            align="start"
                            :side-offset="4"
                            class="border-fb-border bg-fb-surface text-fb-foreground w-[var(--reka-popover-trigger-width)] min-w-56 overflow-hidden rounded-[var(--radius-fb-card)] border shadow-md"
                            :style="{ zIndex: 48 + Math.max(0, modalDepth - 1) * 10 }"
                        >
                            <div
                                v-if="isSearchable || (isClearable && selectedValues.length > 0)"
                                class="border-fb-border flex items-center gap-2 border-b p-2"
                            >
                                <input
                                    v-if="isSearchable"
                                    ref="searchInput"
                                    type="search"
                                    role="combobox"
                                    aria-autocomplete="list"
                                    :aria-expanded="open"
                                    :aria-controls="listboxId"
                                    :aria-activedescendant="activeOptionId"
                                    :aria-required="ariaRequired"
                                    :value="localSearch"
                                    placeholder="Search options..."
                                    aria-label="Search options"
                                    class="border-fb-border bg-fb-surface text-fb-foreground placeholder:text-fb-muted focus-visible:ring-fb-ring min-w-0 flex-1 rounded-[var(--radius-fb-input)] border px-2.5 py-1.5 text-sm focus-visible:outline-none focus-visible:ring-2"
                                    @input="handleSearchInput"
                                    @keydown="handleSearchKeydown"
                                />
                                <button
                                    v-if="isClearable && selectedValues.length > 0"
                                    type="button"
                                    class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring shrink-0 rounded-[var(--radius-fb-input)] px-2 py-1 text-xs font-medium focus-visible:outline-none focus-visible:ring-2"
                                    @click="clearAll"
                                >
                                    Clear
                                </button>
                            </div>

                            <div
                                :id="listboxId"
                                role="listbox"
                                aria-multiselectable="true"
                                :aria-label="field.label"
                                class="max-h-60 overflow-y-auto p-1"
                                @keydown="handleListboxKeydown"
                            >
                                <button
                                    v-for="(opt, idx) in visibleOptions"
                                    :id="optionId(idx)"
                                    :key="`${typeof opt.value}:${String(opt.value)}`"
                                    type="button"
                                    role="option"
                                    :tabindex="isSearchable ? -1 : idx === activeIndex ? 0 : -1"
                                    :aria-selected="isSelected(opt.value)"
                                    :disabled="isOptionBlocked(opt)"
                                    :class="
                                        cn(
                                            'fb-touch-target flex w-full items-center gap-2.5 rounded-[var(--radius-fb-input)] px-2.5 py-1.5 text-start text-sm transition-colors motion-safe:duration-100 disabled:cursor-not-allowed disabled:opacity-50',
                                            idx === activeIndex && 'bg-fb-surface-muted',
                                            isSelected(opt.value) && 'text-fb-primary',
                                            'hover:bg-fb-surface-muted focus-visible:ring-fb-ring focus-visible:outline-none focus-visible:ring-2',
                                        )
                                    "
                                    @mouseenter="activeIndex = idx"
                                    @mousedown="isSearchable && $event.preventDefault()"
                                    @click="toggleOption(opt)"
                                >
                                    <span
                                        aria-hidden="true"
                                        :class="
                                            cn(
                                                'flex size-4 shrink-0 items-center justify-center rounded-[4px] border',
                                                isSelected(opt.value)
                                                    ? 'border-fb-primary bg-fb-primary text-fb-primary-foreground'
                                                    : 'border-fb-border bg-fb-surface',
                                            )
                                        "
                                    >
                                        <svg
                                            v-if="isSelected(opt.value)"
                                            class="size-3"
                                            viewBox="0 0 24 24"
                                            fill="none"
                                            stroke="currentColor"
                                            stroke-width="3"
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                        >
                                            <path d="M20 6 9 17l-5-5" />
                                        </svg>
                                    </span>

                                    <span class="min-w-0 flex-1">
                                        <slot
                                            name="option"
                                            :option="opt"
                                            :selected="isSelected(opt.value)"
                                        >
                                            <OptionTemplateRenderer
                                                :option="opt"
                                                :template="optionTemplate"
                                                :selected="isSelected(opt.value)"
                                            />
                                        </slot>
                                    </span>
                                </button>
                            </div>

                            <RemoteOptionsFooter
                                v-if="isRemote"
                                :loading="remote.loading.value"
                                :loading-more="remote.loadingMore.value"
                                :error="remote.error.value"
                                :has-more="remote.hasMore.value"
                                :empty="visibleOptions.length === 0"
                                :count="visibleOptions.length"
                                :is-waiting="remote.isWaiting.value"
                                :waiting-placeholder="remote.waitingPlaceholder.value"
                                :has-loaded="remote.hasLoaded.value"
                                @retry="remote.retry"
                                @load-more="remote.loadMore"
                            />
                            <p
                                v-else-if="visibleOptions.length === 0"
                                class="text-fb-muted px-3 py-2.5 text-center text-xs"
                            >
                                No options found.
                            </p>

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
                        </PopoverContent>
                    </PopoverPortal>
                </PopoverRoot>

                <p
                    v-if="maxSelected !== null"
                    class="text-fb-muted text-end text-xs tabular-nums"
                >
                    {{ selectedValues.length }} / {{ maxSelected }} selected
                </p>

                <span v-if="canCreateOption" class="sr-only" aria-live="polite">
                    {{ createStatusMessage ?? '' }}
                </span>

                <p
                    v-if="createStatusMessage"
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

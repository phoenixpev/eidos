<script setup lang="ts">
import { CheckboxIndicator, CheckboxRoot } from 'reka-ui';
import { computed, onMounted, shallowRef, watch } from 'vue';
import { useOptionalFormRuntime, useRepeaterRow } from '../../composables/context';
import { useChoice } from '../../composables/useChoice';
import { useRemoteOptions } from '../../composables/useRemoteOptions';
import { cn } from '../../engine/cn';
import { resolveFieldModelPath } from '../../engine/path';
import type {
    ChoiceOtherSpec,
    FieldComponentProps,
    OptionCapacity,
    OptionItem,
    OtherOptionValue,
} from '../../types';
import FormCapacityBadge from '../core/FormCapacityBadge.vue';
import FormQuizFeedback from '../core/FormQuizFeedback.vue';
import FieldWrapper from './shared/FieldWrapper.vue';
import OptionTemplateRenderer, {
    appendAllowOtherOption,
    applyExclusiveSelection,
    findOtherEntry,
    formatClearedAnnouncement,
    getMultiEntryValue,
    readMultiOtherText,
    resolveAllowOtherConfig,
    resolveExclusiveOptions,
} from './shared/OptionTemplateRenderer.vue';
import RemoteOptionsFooter from './shared/RemoteOptionsFooter.vue';

type MultiValueItem = string | number | OtherOptionValue;
type MultiValue = MultiValueItem[];

const props = defineProps<FieldComponentProps<MultiValue | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: MultiValue];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const rowScope = useRepeaterRow();

const localSearch = shallowRef('');
const exclusiveAnnouncement = shallowRef('');

const isRemote = computed(() => props.field.remote !== null);
const isSearchable = computed(() =>
    isRemote.value
        ? props.field.remote?.searchable !== false
        : props.field.props.searchable === true,
);
const showSelectAll = computed(() => props.field.props.showSelectAll === true);
const optionTemplate = computed(() => props.field.remote?.optionTemplate ?? 'simple');
const layout = computed(() =>
    props.field.props.layout === 'cards' ? 'cards' : 'list',
);
const orientation = computed(() => {
    const raw = props.field.props.orientation ?? props.field.props.direction;
    return raw === 'horizontal' ? 'horizontal' : 'vertical';
});

const COLUMN_GRID_CLASSES: Record<number, string> = {
    1: 'grid grid-cols-1 gap-2',
    2: 'grid grid-cols-1 gap-2 sm:grid-cols-2',
    3: 'grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3',
    4: 'grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4',
};

const gridClass = computed(() => {
    const rawCols = props.field.props.columns;
    if (typeof rawCols === 'number' && rawCols in COLUMN_GRID_CLASSES) {
        return COLUMN_GRID_CLASSES[rawCols];
    }
    return orientation.value === 'horizontal'
        ? 'flex flex-wrap gap-x-5 gap-y-2'
        : 'flex flex-col gap-2';
});

const effectiveFieldState = computed(() =>
    runtime ? runtime.getFieldState(props.field, rowScope.value) : null,
);

const fieldModelPath = computed<string>(() =>
    resolveFieldModelPath(props.field.path, rowScope.value),
);
const capacityController = computed(
    () => runtime?.getFieldCapacity?.(fieldModelPath.value) ?? runtime?.getFieldCapacity?.(props.field.path) ?? null,
);
const capacityWhenFull = computed<'disable' | 'waitlist' | 'hide' | null>(
    () => props.field.capacity?.whenFull ?? null,
);
const quizController = computed(() => runtime?.quiz ?? null);
const quizResult = computed(() => {
    const quiz = quizController.value;
    if (!quiz) {
        return null;
    }
    return quiz.results.value[fieldModelPath.value] ?? quiz.results.value[props.field.path] ?? null;
});
const isQuizLocked = computed<boolean>(() => quizResult.value !== null);

const companionOtherSpec = computed<ChoiceOtherSpec | null>(
    () => props.field.other ?? null,
);
const allowOtherConfig = computed(() =>
    companionOtherSpec.value ? null : resolveAllowOtherConfig(props.field.props),
);
const exclusiveOptions = computed<ReadonlySet<string>>(() => {
    const merged = new Set<string>(resolveExclusiveOptions(props.field.props));
    if (Array.isArray(props.field.exclusive)) {
        for (const item of props.field.exclusive) {
            merged.add(String(item));
        }
    }
    for (const opt of props.field.options) {
        if (opt.exclusive) {
            merged.add(String(opt.value));
        }
    }
    return merged;
});

const selectedValues = computed<MultiValue>(() =>
    Array.isArray(props.modelValue) ? props.modelValue : [],
);
const selectedScalarValues = computed<Array<string | number>>(() =>
    selectedValues.value.map(getMultiEntryValue),
);
const choice = useChoice(props.field.path, {
    fieldPath: () => fieldModelPath.value,
    field: () => props.field,
    value: () => selectedScalarValues.value,
    exclusive: () => Array.from(exclusiveOptions.value),
    multiple: true,
    onUpdateValue: (next) => {
        emit('update:modelValue', next as MultiValue);
    },
    onExclusiveCleared: (payload) => {
        runtime?.emitEvent?.('exclusive-cleared', {
            path: fieldModelPath.value,
            selected: payload.selected,
            cleared: payload.cleared,
        });
    },
});
const isOtherSelected = computed<boolean>(() => {
    if (companionOtherSpec.value) {
        return choice.isOtherSelected.value;
    }
    return (
        allowOtherConfig.value !== null &&
        selectedScalarValues.value.includes(allowOtherConfig.value.sentinel)
    );
});
const otherText = computed<string>(() => {
    if (companionOtherSpec.value) {
        return choice.otherText.value;
    }
    return allowOtherConfig.value
        ? readMultiOtherText(selectedValues.value, allowOtherConfig.value.sentinel)
        : '';
});
const otherInputId = computed(() => `${props.id}-other`);
const activeOtherLabel = computed<string>(() =>
    companionOtherSpec.value
        ? companionOtherSpec.value.inputLabel
        : `Specify ${allowOtherConfig.value?.label ?? 'Other'}`,
);
const activeOtherPlaceholder = computed<string | undefined>(() =>
    companionOtherSpec.value
        ? (companionOtherSpec.value.placeholder ?? undefined)
        : allowOtherConfig.value?.placeholder,
);
const activeOtherMaxLength = computed<number | undefined>(() =>
    companionOtherSpec.value?.maxLength,
);

const remote = useRemoteOptions({
    path: () => props.field.path,
    remote: () => props.field.remote,
    contextToken: () => runtime?.contextToken.value ?? '',
    state: () => runtime?.values ?? {},
    rowScope: () => rowScope.value,
    visible: () => effectiveFieldState.value?.visible ?? true,
    fetchAllowed: () => effectiveFieldState.value?.fetchAllowed ?? true,
    currentValue: () => selectedScalarValues.value,
    onClearValue: () => {
        exclusiveAnnouncement.value = '';
        emit('update:modelValue', []);
    },
    onFilterValues: (validValues) => {
        const sentinel = allowOtherConfig.value?.sentinel;
        const existingOther = sentinel
            ? findOtherEntry(selectedValues.value, sentinel)
            : null;
        if (existingOther === null) {
            emit('update:modelValue', validValues);
            return;
        }
        const withoutSentinel = validValues.filter((val) => val !== sentinel);
        emit('update:modelValue', [...withoutSentinel, existingOther]);
    },
    onLoaded: (payload) => {
        runtime?.emitEvent('remote-loaded', payload);
    },
});

onMounted(() => {
    if (
        isRemote.value &&
        (effectiveFieldState.value?.visible ?? true) &&
        (effectiveFieldState.value?.fetchAllowed ?? true) &&
        !remote.hasLoaded.value
    ) {
        void remote.fetchOptions({ targetPage: 1 });
    }
});

const sourceOptions = computed<OptionItem[]>(() => {
    const base = isRemote.value
        ? remote.optionsWithPinned.value
        : (effectiveFieldState.value?.options ?? props.field.options);
    let withOther = appendAllowOtherOption(base, allowOtherConfig.value);
    if (
        companionOtherSpec.value &&
        !withOther.some((opt) => String(opt.value) === String(companionOtherSpec.value?.value))
    ) {
        withOther = [
            ...withOther,
            {
                value: companionOtherSpec.value.value,
                label: companionOtherSpec.value.label,
                isOther: true,
            },
        ];
    }
    if (capacityWhenFull.value === 'hide') {
        return withOther.filter((opt) => {
            if (isSelected(opt.value)) {
                return true;
            }
            const cap =
                capacityController.value?.getOptionCapacity(opt.value) ??
                props.field.capacity?.options?.[String(opt.value)] ??
                props.field.capacity?.snapshots?.[String(opt.value)] ??
                opt.capacity ??
                null;
            return cap?.state !== 'full';
        });
    }
    return withOther;
});

function getOptionCapacity(value: string | number): OptionCapacity | null {
    const ctrl = capacityController.value;
    if (ctrl) {
        return ctrl.getOptionCapacity(value);
    }
    const key = String(value);
    const spec = props.field.capacity;
    if (spec) {
        const fromOpts = spec.options?.[key];
        if (fromOpts) {
            return fromOpts;
        }
        const fromSnaps = spec.snapshots?.[key];
        if (fromSnaps) {
            return fromSnaps;
        }
    }
    return sourceOptions.value.find((opt) => String(opt.value) === key)?.capacity ?? null;
}

function isOptionCapacityDisabled(opt: OptionItem): boolean {
    if (opt.disabled) {
        return true;
    }
    const cap = getOptionCapacity(opt.value);
    return capacityWhenFull.value === 'disable' && cap?.state === 'full';
}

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

const visibleOptions = computed<OptionItem[]>(() => {
    if (isRemote.value) {
        // Pinned selected items stay at the front via remote.optionsWithPinned
        // Ensure any currently selected value without a hydrated option still stays visible
        const base = sourceOptions.value;
        const existingKeys = new Set(
            base.map((opt) => `${typeof opt.value}:${String(opt.value)}`),
        );
        const fallbacks: OptionItem[] = [];
        for (const val of selectedScalarValues.value) {
            const key = `${typeof val}:${String(val)}`;
            if (!existingKeys.has(key)) {
                existingKeys.add(key);
                fallbacks.push({ value: val, label: String(val) });
            }
        }
        return fallbacks.length > 0 ? [...fallbacks, ...base] : base;
    }

    const term = localSearch.value.trim().toLowerCase();
    if (!term || !isSearchable.value) {
        return sourceOptions.value;
    }
    return sourceOptions.value.filter(
        (opt) =>
            isSelected(opt.value) ||
            opt.label.toLowerCase().includes(term) ||
            (opt.description?.toLowerCase().includes(term) ?? false),
    );
});

const isControlDisabled = computed(
    () => props.disabled || props.readonly || remote.isWaiting.value || isQuizLocked.value,
);

const selectableVisibleOptions = computed<OptionItem[]>(() =>
    visibleOptions.value.filter((opt) => !isOptionCapacityDisabled(opt)),
);

const selectAllCandidates = computed<OptionItem[]>(() =>
    selectableVisibleOptions.value.filter(
        (opt) => !exclusiveOptions.value.has(String(opt.value)),
    ),
);

const allVisibleSelected = computed<boolean>(() => {
    const selectable = selectAllCandidates.value;
    return selectable.length > 0 && selectable.every((opt) => isSelected(opt.value));
});

function announceCleared(
    selectedLabel: string | null,
    clearedValues: Array<string | number>,
): void {
    const labels = clearedValues.map((val) => {
        const found = optionMap.value.get(`${typeof val}:${String(val)}`);
        return found ? found.label : String(val);
    });
    exclusiveAnnouncement.value = formatClearedAnnouncement(selectedLabel, labels);
}

function pinRemoteSelection(next: MultiValue): void {
    if (!isRemote.value) {
        return;
    }
    const otherSentinel = allowOtherConfig.value?.sentinel;
    const pinned: OptionItem[] = [];
    for (const entry of next) {
        const scalar = getMultiEntryValue(entry);
        if (otherSentinel !== undefined && scalar === otherSentinel) {
            continue;
        }
        const found = optionMap.value.get(`${typeof scalar}:${String(scalar)}`);
        if (found) {
            pinned.push(found);
        }
    }
    remote.pinSelected(pinned);
}

function toggleSelectAll(): void {
    if (isControlDisabled.value) {
        return;
    }
    const selectable = selectAllCandidates.value;
    if (selectable.length === 0) {
        return;
    }
    let next: MultiValue;
    if (allVisibleSelected.value) {
        const removeKeys = new Set(
            selectable.map((opt) => `${typeof opt.value}:${String(opt.value)}`),
        );
        next = selectedValues.value.filter((entry) => {
            const val = getMultiEntryValue(entry);
            return !removeKeys.has(`${typeof val}:${String(val)}`);
        });
        exclusiveAnnouncement.value = '';
    } else {
        const clearedValues: Array<string | number> = [];
        const base: MultiValue = [];
        for (const entry of selectedValues.value) {
            const val = getMultiEntryValue(entry);
            if (exclusiveOptions.value.has(String(val))) {
                clearedValues.push(val);
            } else {
                base.push(entry);
            }
        }
        const existingKeys = new Set(
            base.map((entry) => {
                const val = getMultiEntryValue(entry);
                return `${typeof val}:${String(val)}`;
            }),
        );
        const toAdd: MultiValue = selectable
            .filter((opt) => !existingKeys.has(`${typeof opt.value}:${String(opt.value)}`))
            .map((opt): MultiValueItem =>
                allowOtherConfig.value && opt.value === allowOtherConfig.value.sentinel
                    ? { value: allowOtherConfig.value.sentinel, other: '' }
                    : opt.value,
            );
        next = [...base, ...toAdd];
        announceCleared(null, clearedValues);
    }
    emit('update:modelValue', next);
    pinRemoteSelection(next);
}

function isSelected(value: string | number): boolean {
    return selectedScalarValues.value.includes(value);
}

function optionDomId(value: string | number, index: number): string {
    const slug = String(value).replace(/[^a-zA-Z0-9_-]+/g, '-');
    return `${props.id}-opt-${slug || index}`;
}

function toggleOption(opt: OptionItem, checkedState: unknown): void {
    if (isControlDisabled.value || isOptionCapacityDisabled(opt)) {
        return;
    }
    if (companionOtherSpec.value) {
        const shouldCheck = checkedState === true;
        const exists = isSelected(opt.value);
        if (shouldCheck !== exists) {
            choice.toggle(opt.value);
            if (isRemote.value) {
                pinRemoteSelection(
                    shouldCheck
                        ? [...selectedValues.value, opt.value]
                        : selectedValues.value.filter((entry) => getMultiEntryValue(entry) !== opt.value),
                );
            }
        }
        return;
    }
    const shouldCheck = checkedState === true;
    const exists = isSelected(opt.value);
    let next: MultiValue;
    if (shouldCheck && !exists) {
        const addedEntry: MultiValueItem =
            allowOtherConfig.value && opt.value === allowOtherConfig.value.sentinel
                ? { value: allowOtherConfig.value.sentinel, other: '' }
                : opt.value;
        const result = applyExclusiveSelection(
            selectedValues.value,
            addedEntry,
            exclusiveOptions.value,
        );
        next = result.next;
        announceCleared(opt.label, result.clearedValues);
        if (result.clearedValues.length > 0) {
            runtime?.emitEvent?.('exclusive-cleared', {
                path: fieldModelPath.value,
                selected: opt.value,
                cleared: result.clearedValues,
            });
        }
    } else if (!shouldCheck && exists) {
        next = selectedValues.value.filter(
            (entry) => getMultiEntryValue(entry) !== opt.value,
        );
        exclusiveAnnouncement.value = '';
    } else {
        return;
    }

    emit('update:modelValue', next);
    pinRemoteSelection(next);
}

function handleOtherTextInput(event: Event): void {
    if (isControlDisabled.value) {
        return;
    }
    const target = event.target as HTMLInputElement;
    if (companionOtherSpec.value) {
        choice.setOtherText(target.value);
        return;
    }
    const cfg = allowOtherConfig.value;
    if (!cfg) {
        return;
    }
    const nextEntry: OtherOptionValue = {
        value: cfg.sentinel,
        other: target.value,
    };
    const idx = selectedValues.value.findIndex(
        (entry) => getMultiEntryValue(entry) === cfg.sentinel,
    );
    const next: MultiValue =
        idx >= 0
            ? selectedValues.value.map((entry, i) => (i === idx ? nextEntry : entry))
            : [...selectedValues.value, nextEntry];
    emit('update:modelValue', next);
}

function handleSearchInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    localSearch.value = target.value;
    if (isRemote.value) {
        remote.setSearch(target.value);
    }
}

watch(selectedScalarValues, (next) => {
    if (isRemote.value) {
        const otherSentinel = allowOtherConfig.value?.sentinel;
        remote.syncSelectedFromValues(
            otherSentinel !== undefined
                ? next.filter((val) => val !== otherSentinel)
                : next,
        );
    }
});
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
        :disabled="isControlDisabled"
        :readonly="readonly"
        :required="required"
        :loading="loading || remote.loading.value"
        :use-fieldset="true"
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired }">
            <div
                role="group"
                :aria-describedby="describedBy"
                :aria-invalid="invalid"
                :aria-required="ariaRequired"
                class="space-y-2.5"
            >
                <div
                    v-if="(isSearchable || (showSelectAll && selectAllCandidates.length > 0)) && !remote.isWaiting.value"
                    class="flex items-center gap-2"
                >
                    <input
                        v-if="isSearchable"
                        type="search"
                        :value="localSearch"
                        placeholder="Filter options..."
                        :aria-label="`Filter ${field.label}`"
                        :disabled="isControlDisabled"
                        class="border-fb-border bg-fb-surface text-fb-foreground placeholder:text-fb-muted focus-visible:ring-fb-ring min-w-0 flex-1 rounded-[var(--radius-fb-input)] border px-3 py-1.5 text-sm disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                        @input="handleSearchInput"
                    />
                    <button
                        v-if="showSelectAll && selectAllCandidates.length > 0"
                        type="button"
                        :disabled="isControlDisabled"
                        class="fb-touch-target text-fb-primary hover:underline focus-visible:ring-fb-ring ms-auto shrink-0 rounded-sm px-1 text-xs font-medium disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                        @click="toggleSelectAll"
                    >
                        {{ allVisibleSelected ? 'Clear all' : 'Select all' }}
                    </button>
                </div>

                <div :class="gridClass">
                    <label
                        v-for="(opt, idx) in visibleOptions"
                        :key="`${typeof opt.value}:${String(opt.value)}`"
                        :for="optionDomId(opt.value, idx)"
                        :class="
                            cn(
                                'fb-touch-target flex cursor-pointer items-start gap-2.5 text-start transition-colors motion-safe:duration-150',
                                layout === 'cards' &&
                                    'border-fb-border bg-fb-surface hover:bg-fb-surface-muted/60 rounded-[var(--radius-fb-card)] border p-3',
                                layout === 'cards' &&
                                    isSelected(opt.value) &&
                                    'border-fb-primary bg-fb-primary/5',
                                (isControlDisabled || isOptionCapacityDisabled(opt)) &&
                                    'cursor-not-allowed opacity-60',
                            )
                        "
                    >
                        <CheckboxRoot
                            :id="optionDomId(opt.value, idx)"
                            :name="`${field.path}[]`"
                            :model-value="isSelected(opt.value)"
                            :disabled="isControlDisabled || isOptionCapacityDisabled(opt)"
                            data-slot="field-input"
                            :class="
                                cn(
                                    'border-fb-border bg-fb-surface data-[state=checked]:border-fb-primary data-[state=checked]:bg-fb-primary data-[state=checked]:text-fb-primary-foreground focus-visible:ring-fb-ring mt-0.5 inline-flex size-4 shrink-0 items-center justify-center rounded-[4px] border transition-colors motion-safe:duration-150 focus-visible:outline-none focus-visible:ring-2',
                                    invalid && 'border-fb-danger',
                                )
                            "
                            @update:model-value="toggleOption(opt, $event)"
                            @blur="emit('blur', $event)"
                            @focus="emit('focus', $event)"
                        >
                            <CheckboxIndicator class="flex items-center justify-center">
                                <svg
                                    aria-hidden="true"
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
                            </CheckboxIndicator>
                        </CheckboxRoot>

                        <span class="flex min-w-0 flex-1 flex-wrap items-center justify-between gap-2">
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
                            <FormCapacityBadge
                                v-if="getOptionCapacity(opt.value)"
                                :capacity="getOptionCapacity(opt.value)!"
                                :compact="true"
                            />
                        </span>
                    </label>
                </div>

                <div
                    v-if="(companionOtherSpec || allowOtherConfig) && isOtherSelected"
                    class="space-y-1"
                >
                    <label
                        :for="otherInputId"
                        class="text-fb-foreground block text-start text-xs font-medium"
                    >
                        {{ activeOtherLabel }}
                    </label>
                    <input
                        :id="otherInputId"
                        type="text"
                        data-slot="other-input"
                        :value="otherText"
                        :placeholder="activeOtherPlaceholder"
                        :maxlength="activeOtherMaxLength"
                        :disabled="disabled || remote.isWaiting.value || isQuizLocked"
                        :readonly="readonly"
                        :aria-describedby="describedBy"
                        :aria-invalid="invalid"
                        :class="
                            cn(
                                'border-fb-border bg-fb-surface text-fb-foreground placeholder:text-fb-muted focus-visible:ring-fb-ring w-full rounded-[var(--radius-fb-input)] border px-3 py-1.5 text-sm transition-colors motion-safe:duration-150 focus-visible:outline-none focus-visible:ring-2 disabled:cursor-not-allowed disabled:opacity-60',
                                invalid && 'border-fb-danger focus-visible:ring-fb-danger',
                                readonly && 'bg-fb-surface-muted/60',
                            )
                        "
                        @input="handleOtherTextInput"
                        @blur="emit('blur', $event)"
                        @focus="emit('focus', $event)"
                    />
                </div>

                <p
                    v-if="capacityController?.warningMessage.value"
                    data-slot="capacity-warning"
                    role="alert"
                    class="text-fb-warning text-start text-xs font-medium"
                >
                    {{ capacityController.warningMessage.value }}
                </p>

                <span
                    v-if="props.field.capacity || capacityController"
                    data-slot="capacity-hold-status"
                    class="sr-only"
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                >
                    {{ capacityController?.holdAnnouncement.value ?? '' }}
                </span>

                <span
                    v-if="exclusiveOptions.size > 0 || companionOtherSpec"
                    data-slot="exclusive-status"
                    class="sr-only"
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                >
                    {{ companionOtherSpec ? choice.liveAnnouncement.value || exclusiveAnnouncement : exclusiveAnnouncement }}
                </span>

                <FormQuizFeedback
                    v-if="quizResult"
                    :result="quizResult"
                    :max-points="props.field.quiz?.points ?? null"
                    :show-points="quizController?.spec.value?.showPoints ?? true"
                />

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
                    class="text-fb-muted text-start text-xs"
                >
                    No options found.
                </p>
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

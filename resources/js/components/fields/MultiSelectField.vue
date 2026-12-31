<script setup lang="ts">
import { PopoverContent, PopoverPortal, PopoverRoot, PopoverTrigger } from 'reka-ui';
import {
    computed,
    inject,
    nextTick,
    onBeforeUnmount,
    ref,
    shallowRef,
    useTemplateRef,
    watch,
    type CSSProperties,
} from 'vue';
import { useOptionalFormRuntime, useRepeaterRow } from '../../composables/context';
import { useChoice } from '../../composables/useChoice';
import { useRemoteOptions } from '../../composables/useRemoteOptions';
import {
    DEFAULT_VIRTUAL_ESTIMATE_SIZE,
    DEFAULT_VIRTUAL_THRESHOLD,
    useVirtualOptions,
    type VirtualItemSlice,
} from '../../composables/useVirtualOptions';
import { cn } from '../../engine/cn';
import { isSafeKey, resolveFieldModelPath } from '../../engine/path';
import type {
    ChoiceOtherSpec,
    CreateOptionFormConfig,
    FieldComponentProps,
    OptionCapacity,
    OptionItem,
    OtherOptionValue,
    PostSubmitBehavior,
} from '../../types';
import FormCapacityBadge from '../core/FormCapacityBadge.vue';
import FormModal, {
    FORM_MODAL_DEPTH_KEY,
    MAX_MODAL_NESTING_DEPTH,
} from '../core/FormModal.vue';
import FormQuizFeedback from '../core/FormQuizFeedback.vue';
import FieldWrapper from './shared/FieldWrapper.vue';
import OptionTemplateRenderer, {
    appendAllowOtherOption,
    applyExclusiveSelection,
    findOtherEntry,
    formatClearedAnnouncement,
    getMultiEntryValue,
    isOtherValueObject,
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
const modalDepth = inject(FORM_MODAL_DEPTH_KEY, 0);

const open = shallowRef(false);
const localSearch = shallowRef('');
const activeIndex = shallowRef(0);
const localCreatedOptions = ref<OptionItem[]>([]);
const createModalOpen = shallowRef(false);
const createPrefillValue = shallowRef('');
const createStatusMessage = shallowRef<string | null>(null);
const exclusiveAnnouncement = shallowRef('');
const otherRevealAnnouncement = shallowRef('');
const searchInputRef = useTemplateRef<HTMLInputElement>('searchInput');
const triggerRef = useTemplateRef<HTMLButtonElement>('triggerEl');
const listboxRef = useTemplateRef<HTMLElement>('listboxEl');
const chipsContainerRef = useTemplateRef<HTMLElement>('chipsContainerEl');
const otherInputRef = useTemplateRef<HTMLInputElement>('otherInputEl');
let focusOtherOnClose = false;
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
        commitSelection(next as MultiValue);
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

const sourceOptions = computed<OptionItem[]>(() => {
    const base = isRemote.value
        ? remote.optionsWithPinned.value
        : mergeUniqueOptions(
              localCreatedOptions.value,
              effectiveFieldState.value?.options ?? props.field.options,
          );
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

const visibleOptions = computed<OptionItem[]>(() => {
    if (isRemote.value) {
        return sourceOptions.value;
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

type FlatMultiSelectRow =
    | { kind: 'group'; key: string; label: string; groupIdx: number }
    | { kind: 'option'; key: string; option: OptionItem; index: number };

const indexedGroupedOptions = computed(() => {
    const groups: Array<{ label: string | null; items: OptionItem[] }> = [];
    const byLabel = new Map<string, OptionItem[]>();
    const ungrouped: OptionItem[] = [];

    for (const opt of visibleOptions.value) {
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

    const orderedGroups =
        ungrouped.length > 0 ? [{ label: null, items: ungrouped }, ...groups] : groups;

    let cursor = 0;
    return orderedGroups.map((group) => ({
        label: group.label,
        items: group.items.map((option) => ({
            option,
            index: cursor++,
        })),
    }));
});

const orderedOptions = computed<OptionItem[]>(() =>
    indexedGroupedOptions.value.flatMap((group) => group.items.map((entry) => entry.option)),
);

const flatVirtualData = computed<{
    rows: FlatMultiSelectRow[];
    optionRowIndices: number[];
}>(() => {
    const rows: FlatMultiSelectRow[] = [];
    const optionRowIndices: number[] = [];

    indexedGroupedOptions.value.forEach((group, groupIdx) => {
        if (group.label) {
            rows.push({
                kind: 'group',
                key: `group-${groupIdx}-${group.label}`,
                label: group.label,
                groupIdx,
            });
        }
        for (const entry of group.items) {
            optionRowIndices[entry.index] = rows.length;
            rows.push({
                kind: 'option',
                key: `opt-${entry.index}-${typeof entry.option.value}:${String(entry.option.value)}`,
                option: entry.option,
                index: entry.index,
            });
        }
    });

    return { rows, optionRowIndices };
});

const flatVirtualRows = computed<FlatMultiSelectRow[]>(() => flatVirtualData.value.rows);
const optionRowIndices = computed<number[]>(() => flatVirtualData.value.optionRowIndices);

const estimatedOptionHeight = computed<number>(() => {
    switch (optionTemplate.value) {
        case 'with_description':
            return 60;
        case 'avatar_with_subtitle':
        case 'badge_row':
            return 52;
        default:
            return DEFAULT_VIRTUAL_ESTIMATE_SIZE;
    }
});

const virtual = useVirtualOptions({
    count: () => flatVirtualRows.value.length,
    scrollElement: () => listboxRef.value,
    enabled: () =>
        open.value &&
        listboxRef.value !== null &&
        visibleOptions.value.length > DEFAULT_VIRTUAL_THRESHOLD,
    estimateSize: (index) =>
        flatVirtualRows.value[index]?.kind === 'group' ? 28 : estimatedOptionHeight.value,
});

const navOptions = computed<OptionItem[]>(() =>
    virtual.isVirtualized.value ? orderedOptions.value : visibleOptions.value,
);

const renderedVirtualRows = computed<
    Array<{ vItem: VirtualItemSlice; row: FlatMultiSelectRow }>
>(() => {
    if (!virtual.isVirtualized.value) {
        return [];
    }
    const rows = flatVirtualRows.value;
    const out: Array<{ vItem: VirtualItemSlice; row: FlatMultiSelectRow }> = [];
    for (const vItem of virtual.virtualItems.value) {
        const row = rows[vItem.index];
        if (row) {
            out.push({ vItem, row });
        }
    }
    return out;
});

function virtualRowStyle(start: number): CSSProperties {
    return {
        position: 'absolute',
        top: '0px',
        insetInlineStart: '0px',
        width: '100%',
        transform: `translateY(${start}px)`,
    };
}

function scrollVirtualOption(optionIdx: number): void {
    if (!virtual.isVirtualized.value) {
        return;
    }
    const rowIdx = optionRowIndices.value[optionIdx];
    if (rowIdx !== undefined) {
        virtual.scrollToIndex(rowIdx, 'auto');
    }
}

watch([flatVirtualRows, optionTemplate], () => {
    if (virtual.isVirtualized.value) {
        virtual.measure();
    }
});

watch(
    () => virtual.isVirtualized.value,
    (isVirt) => {
        if (!isVirt) {
            return;
        }
        void nextTick(() => {
            if (isUnmounted) {
                return;
            }
            virtual.measure();
            if (!open.value || isSearchable.value || typeof document === 'undefined') {
                return;
            }
            const activeEl = document.activeElement;
            const focusIsInsideOrLost =
                !activeEl ||
                activeEl === document.body ||
                activeEl === triggerRef.value ||
                (listboxRef.value?.contains(activeEl) ?? false);
            if (focusIsInsideOrLost) {
                focusActiveOption();
            }
        });
    },
);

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
    selectedValues.value.map((entry) => {
        const scalar = getMultiEntryValue(entry);
        const key = `${typeof scalar}:${String(scalar)}`;
        const found = optionMap.value.get(key) ?? {
            value: scalar,
            label: String(scalar),
        };
        if (
            allowOtherConfig.value &&
            scalar === allowOtherConfig.value.sentinel &&
            isOtherValueObject(entry) &&
            entry.other.trim().length > 0
        ) {
            return {
                ...found,
                label: `${found.label}: ${entry.other.trim()}`,
            };
        }
        return found;
    }),
);

const isControlDisabled = computed(
    () => props.disabled || props.readonly || remote.isWaiting.value || isQuizLocked.value,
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

function applyCreatedOption(option: OptionItem): void {
    if (isRemote.value) {
        remote.injectOption(option);
    } else {
        localCreatedOptions.value = mergeUniqueOptions([option], localCreatedOptions.value);
    }

    if (isSelected(option.value)) {
        createStatusMessage.value = null;
    } else if (
        maxSelected.value !== null &&
        !exclusiveOptions.value.has(String(option.value)) &&
        selectedValues.value.filter(
            (entry) => !exclusiveOptions.value.has(String(getMultiEntryValue(entry))),
        ).length >= maxSelected.value
    ) {
        createStatusMessage.value = `Created "${option.label}", but the maximum of ${maxSelected.value} selected options has been reached.`;
    } else {
        createStatusMessage.value = null;
        const addedEntry: MultiValueItem =
            allowOtherConfig.value && option.value === allowOtherConfig.value.sentinel
                ? { value: allowOtherConfig.value.sentinel, other: '' }
                : option.value;
        const result = applyExclusiveSelection(
            selectedValues.value,
            addedEntry,
            exclusiveOptions.value,
        );
        announceCleared(option.label, result.clearedValues);
        commitSelection(result.next);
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
    return selectedScalarValues.value.includes(value);
}

function isOptionBlocked(opt: OptionItem): boolean {
    if (opt.disabled) {
        return true;
    }
    const cap = getOptionCapacity(opt.value);
    if (capacityWhenFull.value === 'disable' && cap?.state === 'full') {
        return true;
    }
    if (maxSelected.value !== null && !isSelected(opt.value)) {
        if (exclusiveOptions.value.has(String(opt.value))) {
            return false;
        }
        const effectiveCount = selectedValues.value.filter(
            (entry) => !exclusiveOptions.value.has(String(getMultiEntryValue(entry))),
        ).length;
        return effectiveCount >= maxSelected.value;
    }
    return false;
}

function commitSelection(nextValues: MultiValue): void {
    emit('update:modelValue', nextValues);
    if (isRemote.value) {
        const otherSentinel = allowOtherConfig.value?.sentinel;
        const pinned: OptionItem[] = [];
        for (const entry of nextValues) {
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
}

function toggleOption(opt: OptionItem): void {
    if (isControlDisabled.value || isOptionBlocked(opt)) {
        return;
    }
    if (companionOtherSpec.value) {
        focusOtherOnClose = false;
        choice.toggle(opt.value);
        return;
    }
    const isOther =
        allowOtherConfig.value !== null && opt.value === allowOtherConfig.value.sentinel;
    const exists = isSelected(opt.value);
    if (exists) {
        if (isOther) {
            focusOtherOnClose = false;
        }
        exclusiveAnnouncement.value = '';
        commitSelection(
            selectedValues.value.filter((entry) => getMultiEntryValue(entry) !== opt.value),
        );
        return;
    }
    focusOtherOnClose = isOther;
    const addedEntry: MultiValueItem =
        isOther && allowOtherConfig.value
            ? { value: allowOtherConfig.value.sentinel, other: '' }
            : opt.value;
    const result = applyExclusiveSelection(
        selectedValues.value,
        addedEntry,
        exclusiveOptions.value,
    );
    announceCleared(opt.label, result.clearedValues);
    if (result.clearedValues.length > 0) {
        runtime?.emitEvent?.('exclusive-cleared', {
            path: fieldModelPath.value,
            selected: opt.value,
            cleared: result.clearedValues,
        });
    }
    commitSelection(result.next);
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

function removeValue(value: string | number): void {
    if (isControlDisabled.value) {
        return;
    }
    if (allowOtherConfig.value && value === allowOtherConfig.value.sentinel) {
        focusOtherOnClose = false;
    }
    const removedIndex = selectedValues.value.findIndex(
        (entry) => getMultiEntryValue(entry) === value,
    );
    const nextValues = selectedValues.value.filter(
        (entry) => getMultiEntryValue(entry) !== value,
    );
    const nextLength = nextValues.length;
    createStatusMessage.value = null;
    exclusiveAnnouncement.value = '';
    commitSelection(nextValues);
    void nextTick(() => {
        if (isUnmounted) {
            return;
        }
        if (nextLength === 0) {
            triggerRef.value?.focus();
            return;
        }
        const buttons =
            chipsContainerRef.value?.querySelectorAll<HTMLButtonElement>('button') ?? [];
        const target =
            buttons[Math.min(removedIndex >= 0 ? removedIndex : 0, buttons.length - 1)];
        if (target) {
            target.focus();
        } else {
            triggerRef.value?.focus();
        }
    });
}

function clearAll(): void {
    if (isControlDisabled.value) {
        return;
    }
    focusOtherOnClose = false;
    createStatusMessage.value = null;
    exclusiveAnnouncement.value = '';
    commitSelection([]);
    void nextTick(() => {
        if (isUnmounted) {
            return;
        }
        if (isSearchable.value) {
            searchInputRef.value?.focus();
        } else {
            focusActiveOption();
        }
    });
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
    scrollVirtualOption(activeIndex.value);
    void nextTick(() => {
        if (virtual.isVirtualized.value || typeof document === 'undefined') {
            return;
        }
        const el = document.getElementById(optionId(activeIndex.value));
        if (el && typeof el.scrollIntoView === 'function') {
            el.scrollIntoView({ block: 'nearest' });
        }
    });
}

function handleSearchKeydown(event: KeyboardEvent): void {
    const count = navOptions.value.length;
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
        const opt = navOptions.value[activeIndex.value];
        if (opt) {
            toggleOption(opt);
        }
    }
}

function findFirstEnabledIndex(): number {
    const idx = navOptions.value.findIndex((opt) => !isOptionBlocked(opt));
    return idx >= 0 ? idx : 0;
}

function findLastEnabledIndex(): number {
    for (let i = navOptions.value.length - 1; i >= 0; i -= 1) {
        const opt = navOptions.value[i];
        if (opt && !isOptionBlocked(opt)) {
            return i;
        }
    }
    return Math.max(0, navOptions.value.length - 1);
}

function stepEnabledIndex(start: number, delta: 1 | -1): number {
    const count = navOptions.value.length;
    if (count === 0) {
        return 0;
    }
    for (let step = 1; step <= count; step += 1) {
        const candidate = (start + delta * step + count) % count;
        const opt = navOptions.value[candidate];
        if (opt && !isOptionBlocked(opt)) {
            return candidate;
        }
    }
    return Math.min(Math.max(start, 0), count - 1);
}

function focusActiveOption(): void {
    const targetIdx =
        navOptions.value.length > 0
            ? Math.min(Math.max(activeIndex.value, 0), navOptions.value.length - 1)
            : 0;
    scrollVirtualOption(targetIdx);
    void nextTick(() => {
        if (
            isUnmounted ||
            !open.value ||
            typeof document === 'undefined' ||
            navOptions.value.length === 0
        ) {
            return;
        }
        const idx = Math.min(Math.max(activeIndex.value, 0), navOptions.value.length - 1);
        const el = document.getElementById(optionId(idx));
        if (el) {
            el.focus();
            if (!virtual.isVirtualized.value && typeof el.scrollIntoView === 'function') {
                el.scrollIntoView({ block: 'nearest' });
            }
            return;
        }
        if (
            virtual.isVirtualized.value &&
            open.value &&
            typeof requestAnimationFrame === 'function'
        ) {
            cancelFocusRaf();
            focusRafId = requestAnimationFrame(() => {
                focusRafId = null;
                if (isUnmounted || !open.value || navOptions.value.length === 0) {
                    return;
                }
                const retryIdx = Math.min(
                    Math.max(activeIndex.value, 0),
                    navOptions.value.length - 1,
                );
                document.getElementById(optionId(retryIdx))?.focus();
            });
        }
    });
}

function handleListboxKeydown(event: KeyboardEvent): void {
    if (isSearchable.value) {
        return;
    }
    const count = navOptions.value.length;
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
        const opt = navOptions.value[activeIndex.value];
        if (opt) {
            toggleOption(opt);
        }
    }
}

watch(
    () => navOptions.value.length,
    (count) => {
        if (count === 0) {
            activeIndex.value = 0;
        } else if (activeIndex.value >= count) {
            activeIndex.value = count - 1;
        }
    },
);

function handlePopoverCloseAutoFocus(event: Event): void {
    const shouldFocusOther =
        focusOtherOnClose &&
        isOtherSelected.value &&
        otherText.value.trim().length === 0;
    focusOtherOnClose = false;
    if (!shouldFocusOther) {
        return;
    }
    event.preventDefault();
    void nextTick(() => {
        if (isUnmounted || !isOtherSelected.value) {
            return;
        }
        otherInputRef.value?.focus();
    });
}

watch(open, (isOpen) => {
    cancelFocusRaf();
    if (isOpen) {
        focusOtherOnClose = false;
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

watch(isOtherSelected, (selected, wasSelected) => {
    if (!allowOtherConfig.value) {
        otherRevealAnnouncement.value = '';
        return;
    }
    if (selected && !wasSelected) {
        otherRevealAnnouncement.value = `Specify ${allowOtherConfig.value.label} input is now available below.`;
    } else if (!selected) {
        otherRevealAnnouncement.value = '';
    }
});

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

const listboxId = computed(() => `${props.id}-listbox`);

function optionId(index: number): string {
    return `${listboxId.value}-opt-${index}`;
}

const activeOptionId = computed<string | undefined>(() => {
    if (!open.value || navOptions.value.length === 0) {
        return undefined;
    }
    const idx = Math.min(Math.max(activeIndex.value, 0), navOptions.value.length - 1);
    return optionId(idx);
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
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <div class="space-y-2">
                <div
                    v-if="pinnedSelectedItems.length > 0"
                    ref="chipsContainerEl"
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
                            @close-auto-focus="handlePopoverCloseAutoFocus"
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
                                ref="listboxEl"
                                role="listbox"
                                aria-multiselectable="true"
                                :aria-label="field.label"
                                class="max-h-60 overflow-y-auto p-1"
                                @keydown="handleListboxKeydown"
                            >
                                <div
                                    v-if="virtual.isVirtualized.value"
                                    :style="{
                                        height: `${virtual.totalSize.value}px`,
                                        position: 'relative',
                                        width: '100%',
                                    }"
                                >
                                    <template
                                        v-for="entry in renderedVirtualRows"
                                        :key="entry.row.key"
                                    >
                                        <div
                                            v-if="entry.row.kind === 'group'"
                                            :data-index="entry.vItem.index"
                                            role="presentation"
                                            class="text-fb-muted truncate px-2.5 py-1.5 text-xs font-semibold"
                                            :style="virtualRowStyle(entry.vItem.start)"
                                        >
                                            {{ entry.row.label }}
                                        </div>

                                        <button
                                            v-else
                                            :id="optionId(entry.row.index)"
                                            :data-index="entry.vItem.index"
                                            type="button"
                                            role="option"
                                            :aria-setsize="orderedOptions.length"
                                            :aria-posinset="entry.row.index + 1"
                                            :tabindex="isSearchable ? -1 : entry.row.index === activeIndex ? 0 : -1"
                                            :aria-selected="isSelected(entry.row.option.value)"
                                            :disabled="isOptionBlocked(entry.row.option)"
                                            :style="virtualRowStyle(entry.vItem.start)"
                                            :class="
                                                cn(
                                                    'fb-touch-target flex w-full items-center gap-2.5 rounded-[var(--radius-fb-input)] px-2.5 py-1.5 text-start text-sm transition-colors motion-safe:duration-100 disabled:cursor-not-allowed disabled:opacity-50',
                                                    entry.row.index === activeIndex && 'bg-fb-surface-muted',
                                                    isSelected(entry.row.option.value) && 'text-fb-primary',
                                                    'hover:bg-fb-surface-muted focus-visible:ring-fb-ring focus-visible:outline-none focus-visible:ring-2',
                                                )
                                            "
                                            @mouseenter="activeIndex = entry.row.index"
                                            @mousedown="isSearchable && $event.preventDefault()"
                                            @click="toggleOption(entry.row.option)"
                                        >
                                            <span
                                                aria-hidden="true"
                                                :class="
                                                    cn(
                                                        'flex size-4 shrink-0 items-center justify-center rounded-[4px] border',
                                                        isSelected(entry.row.option.value)
                                                            ? 'border-fb-primary bg-fb-primary text-fb-primary-foreground'
                                                            : 'border-fb-border bg-fb-surface',
                                                    )
                                                "
                                            >
                                                <svg
                                                    v-if="isSelected(entry.row.option.value)"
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
                                                    :option="entry.row.option"
                                                    :selected="isSelected(entry.row.option.value)"
                                                >
                                                    <OptionTemplateRenderer
                                                        :option="entry.row.option"
                                                        :template="optionTemplate"
                                                        :selected="isSelected(entry.row.option.value)"
                                                    />
                                                </slot>
                                            </span>
                                            <FormCapacityBadge
                                                v-if="getOptionCapacity(entry.row.option.value)"
                                                :capacity="getOptionCapacity(entry.row.option.value)!"
                                                :compact="true"
                                            />
                                        </button>
                                    </template>
                                </div>

                                <button
                                    v-for="(opt, idx) in visibleOptions"
                                    v-else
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
                                    <FormCapacityBadge
                                        v-if="getOptionCapacity(opt.value)"
                                        :capacity="getOptionCapacity(opt.value)!"
                                        :compact="true"
                                    />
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
                        ref="otherInputEl"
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

                <span
                    v-if="allowOtherConfig"
                    data-slot="other-status"
                    class="sr-only"
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                >
                    {{ otherRevealAnnouncement }}
                </span>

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
        <template v-if="$slots.label" #label="slotProps">
            <slot name="label" v-bind="slotProps" />
        </template>
        <template v-if="$slots.error" #error="slotProps">
            <slot name="error" v-bind="slotProps" />
        </template>
    </FieldWrapper>
</template>

<script setup lang="ts">
import {
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
    SelectContent,
    SelectGroup,
    SelectIcon,
    SelectItem,
    SelectItemIndicator,
    SelectItemText,
    SelectLabel,
    SelectPortal,
    SelectRoot,
    SelectTrigger,
    SelectValue,
    SelectViewport,
} from 'reka-ui';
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
import { DENSITY_CLASSES, THEME_PRESET_CLASSES } from '../../engine/theme';
import { EMPTY_SELECT_SENTINEL } from '../../registry/constants';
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
    extractSingleOtherText,
    extractSingleScalar,
    resolveAllowOtherConfig,
} from './shared/OptionTemplateRenderer.vue';
import RemoteOptionsFooter from './shared/RemoteOptionsFooter.vue';

type SelectModelValue = string | number | OtherOptionValue | null;

const props = defineProps<FieldComponentProps<SelectModelValue>>();

const emit = defineEmits<{
    'update:modelValue': [value: SelectModelValue];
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
const searchInputRef = useTemplateRef<HTMLInputElement>('searchInput');
const triggerRef = useTemplateRef<HTMLButtonElement>('triggerEl');
const listboxRef = useTemplateRef<HTMLElement>('listboxEl');
const footerContainerRef = useTemplateRef<HTMLElement>('footerContainerEl');
const createButtonContainerRef = useTemplateRef<HTMLElement>('createButtonContainerEl');
const otherInputRef = useTemplateRef<HTMLInputElement>('otherInputEl');
const otherRevealAnnouncement = shallowRef('');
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
const isNative = computed(() => !isRemote.value && props.field.props.native === true);
const isSearchable = computed(() =>
    isRemote.value
        ? props.field.remote?.searchable !== false
        : props.field.props.searchable === true,
);
const isClearable = computed(() => props.field.props.clearable === true);
const optionTemplate = computed(() => props.field.remote?.optionTemplate ?? 'simple');
const createConfig = computed<CreateOptionFormConfig | null>(
    () => props.field.createOptionForm ?? null,
);
const createButtonLabel = computed(() => createConfig.value?.buttonLabel || '+ Create new');
const showCreatePlusIcon = computed(() => !createButtonLabel.value.trimStart().startsWith('+'));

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
const selectedScalarValue = computed<string | number | null>(() =>
    extractSingleScalar(props.modelValue),
);
const choice = useChoice(props.field.path, {
    fieldPath: () => fieldModelPath.value,
    field: () => props.field,
    value: () => selectedScalarValue.value,
    multiple: false,
    onUpdateValue: (next) => {
        emit('update:modelValue', next as SelectModelValue);
    },
});
const isOtherSelected = computed<boolean>(() => {
    if (companionOtherSpec.value) {
        return choice.isOtherSelected.value;
    }
    return (
        allowOtherConfig.value !== null &&
        selectedScalarValue.value === allowOtherConfig.value.sentinel
    );
});
const otherText = computed<string>(() => {
    if (companionOtherSpec.value) {
        return choice.otherText.value;
    }
    return allowOtherConfig.value
        ? extractSingleOtherText(props.modelValue, allowOtherConfig.value.sentinel)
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

function isOptionSelected(value: string | number): boolean {
    return selectedScalarValue.value === value;
}

const remote = useRemoteOptions({
    path: () => props.field.path,
    remote: () => props.field.remote,
    contextToken: () => runtime?.contextToken.value ?? '',
    state: () => runtime?.values ?? {},
    rowScope: () => rowScope.value,
    visible: () => effectiveFieldState.value?.visible ?? true,
    fetchAllowed: () => effectiveFieldState.value?.fetchAllowed ?? true,
    currentValue: () => selectedScalarValue.value,
    onClearValue: () => {
        emit('update:modelValue', null);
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
            if (isOptionSelected(opt.value)) {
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

const allOptions = computed<OptionItem[]>(() => {
    if (isRemote.value) {
        return sourceOptions.value;
    }
    const base = sourceOptions.value;
    const term = localSearch.value.trim().toLowerCase();
    if (!term || !isSearchable.value) {
        return base;
    }
    return base.filter(
        (opt) =>
            opt.label.toLowerCase().includes(term) ||
            (opt.description?.toLowerCase().includes(term) ?? false),
    );
});

const hasExplicitEmptyOption = computed(() =>
    sourceOptions.value.some((opt) => opt.value === ''),
);

interface GroupedOptions {
    label: string | null;
    items: OptionItem[];
}

const groupedOptions = computed<GroupedOptions[]>(() => {
    const groups: GroupedOptions[] = [];
    const byLabel = new Map<string, OptionItem[]>();
    const ungrouped: OptionItem[] = [];

    for (const opt of allOptions.value) {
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

function toItemValue(raw: string | number): string {
    return raw === '' ? EMPTY_SELECT_SENTINEL : String(raw);
}

const valueByItemKey = computed(() => {
    const map = new Map<string, string | number>();
    for (const opt of sourceOptions.value) {
        map.set(toItemValue(opt.value), opt.value);
    }
    return map;
});

const selectModelValue = computed<string | undefined>(() => {
    const val = selectedScalarValue.value;
    if (val === null || val === undefined) {
        return undefined;
    }
    if (val === '') {
        return hasExplicitEmptyOption.value ? EMPTY_SELECT_SENTINEL : undefined;
    }
    return String(val);
});

const isControlDisabled = computed(
    () => props.disabled || props.readonly || remote.isWaiting.value || isQuizLocked.value,
);
const canCreateOption = computed<boolean>(
    () =>
        createConfig.value !== null &&
        !isControlDisabled.value &&
        modalDepth < MAX_MODAL_NESTING_DEPTH,
);
const usePopover = computed(
    () =>
        isSearchable.value ||
        isRemote.value ||
        canCreateOption.value ||
        (!isNative.value && sourceOptions.value.length > DEFAULT_VIRTUAL_THRESHOLD),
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
        if (triggerRef.value) {
            triggerRef.value.focus();
            return;
        }
        if (typeof document !== 'undefined') {
            document.getElementById(props.id)?.focus();
        }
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
        remote.pinSelected(
            allowOtherConfig.value && option.value === allowOtherConfig.value.sentinel
                ? []
                : [option],
        );
    } else {
        localCreatedOptions.value = mergeUniqueOptions([option], localCreatedOptions.value);
    }
    emit('update:modelValue', option.value);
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

const themePreset = computed(() => runtime?.schema.value.ui.theme ?? 'default');
const density = computed(() => runtime?.schema.value.ui.density ?? 'comfortable');
const selectShellClasses = computed(() =>
    cn(
        'flex w-full min-w-0 items-center transition-colors motion-safe:duration-150',
        THEME_PRESET_CLASSES[themePreset.value].fieldInput,
        themePreset.value === 'minimal'
            ? 'focus-within:border-fb-primary focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-fb-ring'
            : 'focus-within:ring-2 focus-within:ring-fb-ring',
        props.errors.length > 0 && 'border-fb-danger focus-within:ring-fb-danger',
        isControlDisabled.value && 'cursor-not-allowed opacity-60',
        props.readonly && 'bg-fb-surface-muted/60',
    ),
);

const effectivePlaceholder = computed(() => {
    if (remote.isWaiting.value) {
        return remote.waitingPlaceholder.value ?? 'Select a parent option first';
    }
    return props.field.placeholder ?? 'Select an option';
});

const selectedOption = computed<OptionItem | null>(() => {
    const val = selectedScalarValue.value;
    if (val === null || val === undefined) {
        return null;
    }
    return sourceOptions.value.find((opt) => opt.value === val) ?? null;
});

const canClear = computed(
    () =>
        isClearable.value &&
        !isControlDisabled.value &&
        selectedScalarValue.value !== null &&
        selectedScalarValue.value !== undefined &&
        (selectedScalarValue.value !== '' || hasExplicitEmptyOption.value),
);

function mapFromSelectValue(raw: unknown): string | number | null {
    if (raw === null || raw === undefined || raw === EMPTY_SELECT_SENTINEL) {
        return raw === EMPTY_SELECT_SENTINEL && hasExplicitEmptyOption.value ? '' : null;
    }
    if (typeof raw === 'string' || typeof raw === 'number') {
        const key = raw === '' ? EMPTY_SELECT_SENTINEL : String(raw);
        if (key === EMPTY_SELECT_SENTINEL) {
            return hasExplicitEmptyOption.value ? '' : null;
        }
        return valueByItemKey.value.get(key) ?? raw;
    }
    return null;
}

function emitSelectedScalar(mapped: string | number | null): void {
    if (mapped === null) {
        focusOtherOnClose = false;
        emit('update:modelValue', null);
        if (isRemote.value) {
            remote.pinSelected([]);
        }
        return;
    }
    if (companionOtherSpec.value) {
        focusOtherOnClose = false;
        choice.select(mapped);
        if (isRemote.value) {
            const isCompanionOther =
                String(mapped) === String(companionOtherSpec.value.value);
            const matched = isCompanionOther
                ? undefined
                : sourceOptions.value.find((opt) => opt.value === mapped);
            remote.pinSelected(matched ? [matched] : []);
        }
        return;
    }
    const isOther =
        allowOtherConfig.value !== null && mapped === allowOtherConfig.value.sentinel;
    focusOtherOnClose = isOther && !isNative.value;
    if (isOther && allowOtherConfig.value) {
        emit('update:modelValue', {
            value: allowOtherConfig.value.sentinel,
            other: otherText.value,
        });
    } else {
        emit('update:modelValue', mapped);
    }
    if (isRemote.value) {
        const matched = isOther
            ? undefined
            : sourceOptions.value.find((opt) => opt.value === mapped);
        remote.pinSelected(matched ? [matched] : []);
    }
}

function handleSelectUpdate(raw: unknown): void {
    emitSelectedScalar(mapFromSelectValue(raw));
}

function handleNativeChange(event: Event): void {
    const target = event.target as HTMLSelectElement;
    const raw = target.value;
    if (raw === '') {
        emitSelectedScalar(hasExplicitEmptyOption.value ? '' : null);
        return;
    }
    const matched = sourceOptions.value.find((opt) => String(opt.value) === raw);
    emitSelectedScalar(matched ? matched.value : raw);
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
    emit('update:modelValue', {
        value: cfg.sentinel,
        other: target.value,
    });
}

function handleClear(): void {
    emit('update:modelValue', null);
    if (isRemote.value) {
        remote.pinSelected([]);
    }
    restoreTriggerFocus();
}

interface IndexedOptionEntry {
    option: OptionItem;
    index: number;
}

interface IndexedGroupedOptions {
    label: string | null;
    items: IndexedOptionEntry[];
}

const indexedGroupedOptions = computed<IndexedGroupedOptions[]>(() => {
    let cursor = 0;
    return groupedOptions.value.map((group) => ({
        label: group.label,
        items: group.items.map((option) => ({
            option,
            index: cursor++,
        })),
    }));
});

const flatDisplayOptions = computed<OptionItem[]>(() =>
    indexedGroupedOptions.value.flatMap((group) => group.items.map((entry) => entry.option)),
);

type FlatSelectRow =
    | { kind: 'group'; key: string; label: string; groupIdx: number }
    | { kind: 'option'; key: string; option: OptionItem; index: number };

const flatVirtualData = computed<{
    rows: FlatSelectRow[];
    optionRowIndices: number[];
}>(() => {
    const rows: FlatSelectRow[] = [];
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
                key: `opt-${entry.index}-${toItemValue(entry.option.value)}`,
                option: entry.option,
                index: entry.index,
            });
        }
    });

    return { rows, optionRowIndices };
});

const flatVirtualRows = computed<FlatSelectRow[]>(() => flatVirtualData.value.rows);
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
        flatDisplayOptions.value.length > DEFAULT_VIRTUAL_THRESHOLD,
    estimateSize: (index) =>
        flatVirtualRows.value[index]?.kind === 'group' ? 28 : estimatedOptionHeight.value,
});

const renderedVirtualRows = computed<Array<{ vItem: VirtualItemSlice; row: FlatSelectRow }>>(
    () => {
        if (!virtual.isVirtualized.value) {
            return [];
        }
        const rows = flatVirtualRows.value;
        const out: Array<{ vItem: VirtualItemSlice; row: FlatSelectRow }> = [];
        for (const vItem of virtual.virtualItems.value) {
            const row = rows[vItem.index];
            if (row) {
                out.push({ vItem, row });
            }
        }
        return out;
    },
);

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

watch(
    [flatVirtualRows, optionTemplate],
    () => {
        if (virtual.isVirtualized.value) {
            virtual.measure();
        }
    },
);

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
            if (
                (activeEl && footerContainerRef.value?.contains(activeEl)) ||
                (activeEl && createButtonContainerRef.value?.contains(activeEl))
            ) {
                return;
            }
            const focusIsInsideOrLost =
                !activeEl ||
                activeEl === document.body ||
                activeEl === triggerRef.value ||
                (listboxRef.value?.contains(activeEl) ?? false) ||
                (listboxRef.value?.parentElement?.contains(activeEl) ?? false);
            if (focusIsInsideOrLost) {
                focusActiveOption();
            }
        });
    },
);

const listboxId = computed(() => `${props.id}-listbox`);

function optionId(index: number): string {
    return `${listboxId.value}-opt-${index}`;
}

function groupLabelId(index: number): string {
    return `${listboxId.value}-group-${index}`;
}

const activeOptionId = computed<string | undefined>(() => {
    if (!open.value || !isSearchable.value || flatDisplayOptions.value.length === 0) {
        return undefined;
    }
    const idx = Math.min(Math.max(activeIndex.value, 0), flatDisplayOptions.value.length - 1);
    const opt = flatDisplayOptions.value[idx];
    return opt && !isOptionCapacityDisabled(opt) ? optionId(idx) : undefined;
});

function findFirstEnabledIndexFrom(startIndex: number): number {
    for (let i = Math.max(0, startIndex); i < flatDisplayOptions.value.length; i += 1) {
        const opt = flatDisplayOptions.value[i];
        if (opt && !isOptionCapacityDisabled(opt)) {
            return i;
        }
    }
    return -1;
}

function findFirstEnabledIndex(): number {
    const idx = findFirstEnabledIndexFrom(0);
    return idx >= 0 ? idx : 0;
}

function findLastEnabledIndex(): number {
    for (let i = flatDisplayOptions.value.length - 1; i >= 0; i -= 1) {
        const opt = flatDisplayOptions.value[i];
        if (opt && !isOptionCapacityDisabled(opt)) {
            return i;
        }
    }
    return Math.max(0, flatDisplayOptions.value.length - 1);
}

function findPreferredIndex(): number {
    const selectedIdx = flatDisplayOptions.value.findIndex(
        (opt) =>
            selectedScalarValue.value !== null &&
            selectedScalarValue.value !== undefined &&
            opt.value === selectedScalarValue.value &&
            !isOptionCapacityDisabled(opt),
    );
    return selectedIdx >= 0 ? selectedIdx : findFirstEnabledIndex();
}

function stepEnabledIndex(start: number, delta: 1 | -1): number {
    const count = flatDisplayOptions.value.length;
    if (count === 0) {
        return 0;
    }
    for (let step = 1; step <= count; step += 1) {
        const candidate = (start + delta * step + count) % count;
        const opt = flatDisplayOptions.value[candidate];
        if (opt && !isOptionCapacityDisabled(opt)) {
            return candidate;
        }
    }
    return Math.min(Math.max(start, 0), count - 1);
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

function focusActiveOption(): void {
    const targetIdx =
        flatDisplayOptions.value.length > 0
            ? Math.min(Math.max(activeIndex.value, 0), flatDisplayOptions.value.length - 1)
            : 0;
    scrollVirtualOption(targetIdx);
    void nextTick(() => {
        if (
            isUnmounted ||
            !open.value ||
            typeof document === 'undefined' ||
            flatDisplayOptions.value.length === 0
        ) {
            return;
        }
        const idx = Math.min(Math.max(activeIndex.value, 0), flatDisplayOptions.value.length - 1);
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
                if (isUnmounted || !open.value || flatDisplayOptions.value.length === 0) {
                    return;
                }
                const retryIdx = Math.min(
                    Math.max(activeIndex.value, 0),
                    flatDisplayOptions.value.length - 1,
                );
                document.getElementById(optionId(retryIdx))?.focus();
            });
        }
    });
}

function focusFooterButton(): void {
    void nextTick(() => {
        if (isUnmounted) {
            return;
        }
        const btn = footerContainerRef.value?.querySelector<HTMLButtonElement>(
            'button:not([disabled])',
        );
        btn?.focus();
    });
}

function focusCreateButton(): void {
    void nextTick(() => {
        if (isUnmounted) {
            return;
        }
        const btn = createButtonContainerRef.value?.querySelector<HTMLButtonElement>(
            'button[data-slot="create-option-button"]:not([disabled])',
        );
        btn?.focus();
    });
}

function selectPopoverOption(opt: OptionItem): void {
    if (isControlDisabled.value || isOptionCapacityDisabled(opt)) {
        return;
    }
    handleSelectUpdate(toItemValue(opt.value));
    open.value = false;
    if (!isSearchable.value && !focusOtherOnClose) {
        void nextTick(() => {
            if (isUnmounted) {
                return;
            }
            const activeEl = typeof document !== 'undefined' ? document.activeElement : null;
            if (!activeEl || activeEl === document.body) {
                triggerRef.value?.focus();
            }
        });
    }
}

function handleSearchInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    localSearch.value = target.value;
    activeIndex.value = 0;
    if (isRemote.value) {
        remote.setSearch(target.value);
    } else {
        void nextTick(() => {
            activeIndex.value = findFirstEnabledIndex();
        });
    }
}

function handleSearchKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        return;
    }
    const count = flatDisplayOptions.value.length;
    if (event.key === 'ArrowDown') {
        event.preventDefault();
        if (count > 0) {
            activeIndex.value = stepEnabledIndex(
                activeIndex.value < count ? activeIndex.value : -1,
                1,
            );
            scrollActiveOptionIntoView();
        }
        return;
    }
    if (event.key === 'ArrowUp') {
        event.preventDefault();
        if (count > 0) {
            activeIndex.value = stepEnabledIndex(activeIndex.value, -1);
            scrollActiveOptionIntoView();
        }
        return;
    }
    if (event.key === 'Enter') {
        event.preventDefault();
        const opt = flatDisplayOptions.value[activeIndex.value];
        if (opt && !isOptionCapacityDisabled(opt)) {
            selectPopoverOption(opt);
        }
        return;
    }
    event.stopPropagation();
}

function handleListboxKeydown(event: KeyboardEvent): void {
    if (isSearchable.value) {
        return;
    }
    const count = flatDisplayOptions.value.length;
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
        const opt = flatDisplayOptions.value[activeIndex.value];
        if (opt && !isOptionCapacityDisabled(opt)) {
            selectPopoverOption(opt);
        }
    }
}

function handlePopoverOpenAutoFocus(event: Event): void {
    if (isSearchable.value) {
        return;
    }
    event.preventDefault();
    if (flatDisplayOptions.value.length > 0) {
        activeIndex.value = findPreferredIndex();
        focusActiveOption();
    } else if (remote.error.value) {
        focusFooterButton();
    } else if (canCreateOption.value) {
        focusCreateButton();
    }
}

function handleCloseAutoFocus(event: Event): void {
    if (!focusOtherOnClose) {
        return;
    }
    focusOtherOnClose = false;
    event.preventDefault();
    void nextTick(() => {
        if (isUnmounted || !isOtherSelected.value) {
            return;
        }
        otherInputRef.value?.focus();
    });
}

async function handleLoadMore(): Promise<void> {
    if (isSearchable.value) {
        await remote.loadMore();
        return;
    }
    const hadMore = remote.hasMore.value;
    const prevCount = flatDisplayOptions.value.length;
    await remote.loadMore();
    if (!hadMore || isUnmounted) {
        return;
    }
    await nextTick();
    if (isUnmounted || !open.value || isSearchable.value) {
        return;
    }
    const activeEl = typeof document !== 'undefined' ? document.activeElement : null;
    const focusIsInsideOrLost =
        !activeEl ||
        activeEl === document.body ||
        (footerContainerRef.value?.contains(activeEl) ?? false);
    if (!focusIsInsideOrLost) {
        return;
    }
    if (remote.error.value) {
        focusFooterButton();
    } else if (!remote.hasMore.value && flatDisplayOptions.value.length > 0) {
        const firstNewEnabled = findFirstEnabledIndexFrom(prevCount);
        activeIndex.value = firstNewEnabled >= 0 ? firstNewEnabled : findLastEnabledIndex();
        focusActiveOption();
    }
}

watch(flatDisplayOptions, (list) => {
    if (list.length === 0) {
        activeIndex.value = 0;
        return;
    }
    const current = list[activeIndex.value];
    if (!current || isOptionCapacityDisabled(current)) {
        activeIndex.value = findFirstEnabledIndex();
    }
});

watch(
    () => remote.loading.value,
    (isLoading, wasLoading) => {
        if (isUnmounted || !wasLoading || isLoading || !open.value || isSearchable.value) {
            return;
        }
        void nextTick(() => {
            if (isUnmounted || !open.value || isSearchable.value) {
                return;
            }
            const activeEl = typeof document !== 'undefined' ? document.activeElement : null;
            if (activeEl && footerContainerRef.value?.contains(activeEl)) {
                return;
            }
            const focusIsInsideOrLost =
                !activeEl ||
                activeEl === document.body ||
                activeEl === triggerRef.value ||
                (listboxRef.value?.parentElement?.contains(activeEl) ?? false);
            if (!focusIsInsideOrLost) {
                return;
            }
            if (remote.error.value && flatDisplayOptions.value.length === 0) {
                focusFooterButton();
            } else if (flatDisplayOptions.value.length > 0) {
                activeIndex.value = findPreferredIndex();
                focusActiveOption();
            } else if (canCreateOption.value) {
                focusCreateButton();
            }
        });
    },
);

watch(open, (isOpen) => {
    cancelFocusRaf();
    if (isOpen) {
        focusOtherOnClose = false;
        if (isRemote.value && !remote.isWaiting.value && !remote.hasLoaded.value) {
            void remote.fetchOptions({ targetPage: 1 });
        }
        if (usePopover.value) {
            activeIndex.value = findPreferredIndex();
            const focusInitialTarget = (): void => {
                if (isUnmounted || !open.value) {
                    return;
                }
                if (isSearchable.value) {
                    searchInputRef.value?.focus();
                } else if (flatDisplayOptions.value.length > 0) {
                    focusActiveOption();
                } else if (remote.error.value) {
                    focusFooterButton();
                } else if (canCreateOption.value) {
                    focusCreateButton();
                }
            };
            if (typeof requestAnimationFrame === 'function') {
                focusRafId = requestAnimationFrame(() => {
                    focusRafId = null;
                    focusInitialTarget();
                });
            } else {
                void nextTick(focusInitialTarget);
            }
        }
    } else {
        localSearch.value = '';
        if (isRemote.value && remote.search.value !== '') {
            remote.setSearch('');
        }
    }
});

watch(isOtherSelected, (selected, wasSelected) => {
    if (!allowOtherConfig.value || !isNative.value) {
        otherRevealAnnouncement.value = '';
        return;
    }
    if (selected && !wasSelected) {
        otherRevealAnnouncement.value = `Specify ${allowOtherConfig.value.label} input is now available below.`;
    } else if (!selected) {
        otherRevealAnnouncement.value = '';
    }
});

watch(selectedScalarValue, (next) => {
    if (isRemote.value) {
        remote.syncSelectedFromValues(
            allowOtherConfig.value && next === allowOtherConfig.value.sentinel ? null : next,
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
        :hide-chrome="!isNative"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses, inChrome, hasWarning }">
            <div v-if="isNative" class="space-y-1.5">
                <select
                    :id="id"
                    :name="field.path"
                    :value="selectedScalarValue === null || selectedScalarValue === undefined ? '' : String(selectedScalarValue)"
                    :disabled="isControlDisabled"
                    :required="required"
                    :aria-describedby="describedBy"
                    :aria-invalid="invalid"
                    :aria-required="ariaRequired"
                    data-slot="field-input"
                    :class="
                        inChrome
                            ? inputClasses
                            : cn(
                                  inputClasses,
                                  'focus-visible:outline-solid focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:ring-0',
                                  invalid
                                      ? 'focus-visible:outline-fb-danger'
                                      : hasWarning
                                        ? 'focus-visible:outline-fb-warning'
                                        : 'focus-visible:outline-fb-ring',
                                  field.inputClass,
                              )
                    "
                    @change="handleNativeChange"
                    @blur="emit('blur', $event)"
                    @focus="emit('focus', $event)"
                >
                    <option value="" disabled>{{ effectivePlaceholder }}</option>
                    <option
                        v-for="opt in sourceOptions"
                        :key="toItemValue(opt.value)"
                        :value="String(opt.value)"
                        :disabled="isOptionCapacityDisabled(opt)"
                    >
                        {{ opt.label }}
                    </option>
                </select>
                <button
                    v-if="canCreateOption && createConfig"
                    type="button"
                    data-slot="create-option-button"
                    class="fb-touch-target text-fb-primary hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] px-2.5 py-1.5 text-start text-xs font-medium focus-visible:outline-none focus-visible:ring-2"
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
            </div>

            <div v-else-if="usePopover" :class="selectShellClasses">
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
                            :aria-invalid="isSearchable ? undefined : invalid"
                            :aria-required="isSearchable ? undefined : ariaRequired"
                            data-slot="field-input"
                            :class="
                                cn(
                                    'fb-touch-target flex min-w-0 flex-1 cursor-pointer items-center justify-between gap-1.5 bg-transparent text-fb-foreground outline-none text-start',
                                    DENSITY_CLASSES[density].textSize,
                                    DENSITY_CLASSES[density].inputPadding,
                                    canClear && 'pe-1',
                                    isControlDisabled && 'cursor-not-allowed',
                                    field.inputClass,
                                )
                            "
                            @keydown.down.prevent="!isControlDisabled && (open = true)"
                            @blur="emit('blur', $event)"
                            @focus="emit('focus', $event)"
                        >
                            <span class="min-w-0 flex-1 truncate">
                                <slot
                                    v-if="selectedOption"
                                    name="option"
                                    :option="selectedOption"
                                    :selected="true"
                                >
                                    <OptionTemplateRenderer
                                        :option="selectedOption"
                                        :template="optionTemplate"
                                        :selected="true"
                                        :compact="true"
                                    />
                                </slot>
                                <span v-else class="text-fb-muted">{{ effectivePlaceholder }}</span>
                            </span>
                            <span aria-hidden="true" class="text-fb-muted shrink-0">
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
                            @open-auto-focus="handlePopoverOpenAutoFocus"
                            @close-auto-focus="handleCloseAutoFocus"
                        >
                            <div v-if="isSearchable" class="border-fb-border border-b p-2">
                                <input
                                    ref="searchInput"
                                    type="search"
                                    role="combobox"
                                    aria-autocomplete="list"
                                    :aria-expanded="open"
                                    :aria-controls="listboxId"
                                    :aria-activedescendant="activeOptionId"
                                    :aria-invalid="invalid"
                                    :aria-required="ariaRequired"
                                    :value="localSearch"
                                    placeholder="Search options..."
                                    aria-label="Search options"
                                    class="border-fb-border bg-fb-surface text-fb-foreground placeholder:text-fb-muted focus-visible:ring-fb-ring w-full rounded-[var(--radius-fb-input)] border px-2.5 py-1.5 text-sm focus-visible:outline-none focus-visible:ring-2"
                                    @input="handleSearchInput"
                                    @keydown="handleSearchKeydown"
                                />
                            </div>

                            <div
                                :id="listboxId"
                                ref="listboxEl"
                                role="listbox"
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
                                            :id="groupLabelId(entry.row.groupIdx)"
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
                                            :aria-setsize="flatDisplayOptions.length"
                                            :aria-posinset="entry.row.index + 1"
                                            :tabindex="isSearchable ? -1 : entry.row.index === activeIndex ? 0 : -1"
                                            :aria-selected="isOptionSelected(entry.row.option.value)"
                                            :disabled="isOptionCapacityDisabled(entry.row.option)"
                                            :style="virtualRowStyle(entry.vItem.start)"
                                            :class="
                                                cn(
                                                    'fb-touch-target hover:bg-fb-surface-muted focus-visible:ring-fb-ring flex w-full cursor-pointer items-center gap-2 rounded-[var(--radius-fb-input)] py-1.5 ps-2.5 pe-8 text-start text-sm outline-none select-none disabled:pointer-events-none disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2',
                                                    entry.row.index === activeIndex && 'bg-fb-surface-muted',
                                                    isOptionSelected(entry.row.option.value) && 'text-fb-primary',
                                                )
                                            "
                                            @mouseenter="!isOptionCapacityDisabled(entry.row.option) && (activeIndex = entry.row.index)"
                                            @mousedown="isSearchable && $event.preventDefault()"
                                            @click="selectPopoverOption(entry.row.option)"
                                        >
                                            <span class="min-w-0 flex-1">
                                                <slot
                                                    name="option"
                                                    :option="entry.row.option"
                                                    :selected="isOptionSelected(entry.row.option.value)"
                                                >
                                                    <OptionTemplateRenderer
                                                        :option="entry.row.option"
                                                        :template="optionTemplate"
                                                        :selected="isOptionSelected(entry.row.option.value)"
                                                    />
                                                </slot>
                                            </span>
                                            <FormCapacityBadge
                                                v-if="getOptionCapacity(entry.row.option.value)"
                                                :capacity="getOptionCapacity(entry.row.option.value)!"
                                                :compact="true"
                                            />
                                            <span
                                                v-if="isOptionSelected(entry.row.option.value)"
                                                aria-hidden="true"
                                                class="text-fb-primary absolute end-2 inline-flex items-center"
                                            >
                                                <svg
                                                    class="size-4"
                                                    viewBox="0 0 24 24"
                                                    fill="none"
                                                    stroke="currentColor"
                                                    stroke-width="2"
                                                    stroke-linecap="round"
                                                    stroke-linejoin="round"
                                                >
                                                    <path d="M20 6 9 17l-5-5" />
                                                </svg>
                                            </span>
                                        </button>
                                    </template>
                                </div>

                                <template
                                    v-for="(group, groupIdx) in indexedGroupedOptions"
                                    v-else
                                    :key="group.label ?? `group-${groupIdx}`"
                                >
                                    <div
                                        v-if="group.label"
                                        role="group"
                                        :aria-labelledby="groupLabelId(groupIdx)"
                                    >
                                        <div
                                            :id="groupLabelId(groupIdx)"
                                            class="text-fb-muted px-2.5 py-1.5 text-xs font-semibold"
                                        >
                                            {{ group.label }}
                                        </div>

                                        <button
                                            v-for="entry in group.items"
                                            :id="optionId(entry.index)"
                                            :key="toItemValue(entry.option.value)"
                                            type="button"
                                            role="option"
                                            :tabindex="isSearchable ? -1 : entry.index === activeIndex ? 0 : -1"
                                            :aria-selected="isOptionSelected(entry.option.value)"
                                            :disabled="isOptionCapacityDisabled(entry.option)"
                                            :class="
                                                cn(
                                                    'fb-touch-target hover:bg-fb-surface-muted focus-visible:ring-fb-ring relative flex w-full cursor-pointer items-center gap-2 rounded-[var(--radius-fb-input)] py-1.5 ps-2.5 pe-8 text-start text-sm outline-none select-none disabled:pointer-events-none disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2',
                                                    entry.index === activeIndex && 'bg-fb-surface-muted',
                                                    isOptionSelected(entry.option.value) && 'text-fb-primary',
                                                )
                                            "
                                            @mouseenter="!isOptionCapacityDisabled(entry.option) && (activeIndex = entry.index)"
                                            @mousedown="isSearchable && $event.preventDefault()"
                                            @click="selectPopoverOption(entry.option)"
                                        >
                                            <span class="min-w-0 flex-1">
                                                <slot
                                                    name="option"
                                                    :option="entry.option"
                                                    :selected="isOptionSelected(entry.option.value)"
                                                >
                                                    <OptionTemplateRenderer
                                                        :option="entry.option"
                                                        :template="optionTemplate"
                                                        :selected="isOptionSelected(entry.option.value)"
                                                    />
                                                </slot>
                                            </span>
                                            <FormCapacityBadge
                                                v-if="getOptionCapacity(entry.option.value)"
                                                :capacity="getOptionCapacity(entry.option.value)!"
                                                :compact="true"
                                            />
                                            <span
                                                v-if="isOptionSelected(entry.option.value)"
                                                aria-hidden="true"
                                                class="text-fb-primary absolute end-2 inline-flex items-center"
                                            >
                                                <svg
                                                    class="size-4"
                                                    viewBox="0 0 24 24"
                                                    fill="none"
                                                    stroke="currentColor"
                                                    stroke-width="2"
                                                    stroke-linecap="round"
                                                    stroke-linejoin="round"
                                                >
                                                    <path d="M20 6 9 17l-5-5" />
                                                </svg>
                                            </span>
                                        </button>
                                    </div>

                                    <template v-else>
                                        <button
                                            v-for="entry in group.items"
                                            :id="optionId(entry.index)"
                                            :key="toItemValue(entry.option.value)"
                                            type="button"
                                            role="option"
                                            :tabindex="isSearchable ? -1 : entry.index === activeIndex ? 0 : -1"
                                            :aria-selected="isOptionSelected(entry.option.value)"
                                            :disabled="isOptionCapacityDisabled(entry.option)"
                                            :class="
                                                cn(
                                                    'fb-touch-target hover:bg-fb-surface-muted focus-visible:ring-fb-ring relative flex w-full cursor-pointer items-center gap-2 rounded-[var(--radius-fb-input)] py-1.5 ps-2.5 pe-8 text-start text-sm outline-none select-none disabled:pointer-events-none disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2',
                                                    entry.index === activeIndex && 'bg-fb-surface-muted',
                                                    isOptionSelected(entry.option.value) && 'text-fb-primary',
                                                )
                                            "
                                            @mouseenter="!isOptionCapacityDisabled(entry.option) && (activeIndex = entry.index)"
                                            @mousedown="isSearchable && $event.preventDefault()"
                                            @click="selectPopoverOption(entry.option)"
                                        >
                                            <span class="min-w-0 flex-1">
                                                <slot
                                                    name="option"
                                                    :option="entry.option"
                                                    :selected="isOptionSelected(entry.option.value)"
                                                >
                                                    <OptionTemplateRenderer
                                                        :option="entry.option"
                                                        :template="optionTemplate"
                                                        :selected="isOptionSelected(entry.option.value)"
                                                    />
                                                </slot>
                                            </span>
                                            <FormCapacityBadge
                                                v-if="getOptionCapacity(entry.option.value)"
                                                :capacity="getOptionCapacity(entry.option.value)!"
                                                :compact="true"
                                            />
                                            <span
                                                v-if="isOptionSelected(entry.option.value)"
                                                aria-hidden="true"
                                                class="text-fb-primary absolute end-2 inline-flex items-center"
                                            >
                                                <svg
                                                    class="size-4"
                                                    viewBox="0 0 24 24"
                                                    fill="none"
                                                    stroke="currentColor"
                                                    stroke-width="2"
                                                    stroke-linecap="round"
                                                    stroke-linejoin="round"
                                                >
                                                    <path d="M20 6 9 17l-5-5" />
                                                </svg>
                                            </span>
                                        </button>
                                    </template>
                                </template>
                            </div>

                            <div v-if="isRemote" ref="footerContainerEl">
                                <RemoteOptionsFooter
                                    :loading="remote.loading.value"
                                    :loading-more="remote.loadingMore.value"
                                    :error="remote.error.value"
                                    :has-more="remote.hasMore.value"
                                    :empty="flatDisplayOptions.length === 0"
                                    :count="flatDisplayOptions.length"
                                    :is-waiting="remote.isWaiting.value"
                                    :waiting-placeholder="remote.waitingPlaceholder.value"
                                    :has-loaded="remote.hasLoaded.value"
                                    @retry="remote.retry"
                                    @load-more="handleLoadMore"
                                />
                            </div>
                            <p
                                v-else-if="flatDisplayOptions.length === 0"
                                class="text-fb-muted px-3 py-2.5 text-center text-xs"
                            >
                                No options found.
                            </p>

                            <div
                                v-if="canCreateOption && createConfig"
                                ref="createButtonContainerEl"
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

                <button
                    v-if="canClear"
                    type="button"
                    class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring me-1 inline-flex shrink-0 items-center justify-center rounded-full focus-visible:outline-none focus-visible:ring-2"
                    aria-label="Clear selection"
                    @click.stop="handleClear"
                >
                    <svg
                        aria-hidden="true"
                        class="size-3.5"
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
            </div>

            <div v-else :class="selectShellClasses">
                <SelectRoot
                    v-model:open="open"
                    :model-value="selectModelValue"
                    :name="field.path"
                    :disabled="isControlDisabled"
                    :required="required"
                    @update:model-value="handleSelectUpdate"
                >
                    <SelectTrigger
                        :id="id"
                        :aria-describedby="describedBy"
                        :aria-invalid="invalid"
                        :aria-required="ariaRequired"
                        data-slot="field-input"
                        :class="
                            cn(
                                'fb-touch-target flex min-w-0 flex-1 items-center justify-between gap-1.5 bg-transparent text-fb-foreground outline-none text-start',
                                DENSITY_CLASSES[density].textSize,
                                DENSITY_CLASSES[density].inputPadding,
                                canClear && 'pe-1',
                                isControlDisabled && 'cursor-not-allowed',
                                field.inputClass,
                            )
                        "
                        @blur="emit('blur', $event)"
                        @focus="emit('focus', $event)"
                    >
                        <SelectValue :placeholder="effectivePlaceholder" class="min-w-0 flex-1 truncate">
                            <template v-if="selectedOption">
                                <slot
                                    name="option"
                                    :option="selectedOption"
                                    :selected="true"
                                >
                                    <OptionTemplateRenderer
                                        :option="selectedOption"
                                        :template="optionTemplate"
                                        :selected="true"
                                        :compact="true"
                                    />
                                </slot>
                            </template>
                            <span v-else class="text-fb-muted">{{ effectivePlaceholder }}</span>
                        </SelectValue>
                        <SelectIcon aria-hidden="true" class="text-fb-muted shrink-0">
                            <svg
                                v-if="loading"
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
                        </SelectIcon>
                    </SelectTrigger>

                    <SelectPortal>
                        <SelectContent
                            position="popper"
                            :side-offset="4"
                            class="border-fb-border bg-fb-surface text-fb-foreground max-h-80 min-w-[var(--reka-select-trigger-width)] overflow-hidden rounded-[var(--radius-fb-card)] border shadow-md"
                            :style="{ zIndex: 48 + Math.max(0, modalDepth - 1) * 10 }"
                            @close-auto-focus="handleCloseAutoFocus"
                        >
                            <SelectViewport class="max-h-60 overflow-y-auto p-1">
                                <SelectGroup
                                    v-for="(group, groupIdx) in groupedOptions"
                                    :key="group.label ?? `group-${groupIdx}`"
                                >
                                    <SelectLabel
                                        v-if="group.label"
                                        class="text-fb-muted px-2.5 py-1.5 text-xs font-semibold"
                                    >
                                        {{ group.label }}
                                    </SelectLabel>

                                        <SelectItem
                                        v-for="opt in group.items"
                                        :key="toItemValue(opt.value)"
                                        :value="toItemValue(opt.value)"
                                        :disabled="isOptionCapacityDisabled(opt)"
                                        :text-value="opt.label"
                                        class="fb-touch-target data-[highlighted]:bg-fb-surface-muted data-[state=checked]:text-fb-primary relative flex cursor-pointer items-center gap-2 rounded-[var(--radius-fb-input)] py-1.5 ps-2.5 pe-8 text-sm outline-none select-none data-[disabled]:pointer-events-none data-[disabled]:opacity-50"
                                    >
                                        <SelectItemText class="min-w-0 flex-1">
                                            <slot
                                                name="option"
                                                :option="opt"
                                                :selected="isOptionSelected(opt.value)"
                                            >
                                                <OptionTemplateRenderer
                                                    :option="opt"
                                                    :template="optionTemplate"
                                                    :selected="isOptionSelected(opt.value)"
                                                />
                                            </slot>
                                        </SelectItemText>
                                        <FormCapacityBadge
                                            v-if="getOptionCapacity(opt.value)"
                                            :capacity="getOptionCapacity(opt.value)!"
                                            :compact="true"
                                        />
                                        <SelectItemIndicator
                                            aria-hidden="true"
                                            class="text-fb-primary absolute end-2 inline-flex items-center"
                                        >
                                            <svg
                                                class="size-4"
                                                viewBox="0 0 24 24"
                                                fill="none"
                                                stroke="currentColor"
                                                stroke-width="2"
                                                stroke-linecap="round"
                                                stroke-linejoin="round"
                                            >
                                                <path d="M20 6 9 17l-5-5" />
                                            </svg>
                                        </SelectItemIndicator>
                                    </SelectItem>
                                </SelectGroup>
                            </SelectViewport>

                            <p
                                v-if="allOptions.length === 0"
                                class="text-fb-muted px-3 py-2.5 text-center text-xs"
                            >
                                No options found.
                            </p>
                        </SelectContent>
                    </SelectPortal>
                </SelectRoot>

                <button
                    v-if="canClear"
                    type="button"
                    class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring me-1 inline-flex shrink-0 items-center justify-center rounded-full focus-visible:outline-none focus-visible:ring-2"
                    aria-label="Clear selection"
                    @click.stop="handleClear"
                >
                    <svg
                        aria-hidden="true"
                        class="size-3.5"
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
            </div>

            <div
                v-if="(companionOtherSpec || allowOtherConfig) && isOtherSelected"
                class="mt-2 space-y-1"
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
                class="text-fb-warning mt-2 text-start text-xs font-medium"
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
                v-if="companionOtherSpec"
                data-slot="choice-status"
                class="sr-only"
                role="status"
                aria-live="polite"
                aria-atomic="true"
            >
                {{ choice.liveAnnouncement.value }}
            </span>

            <FormQuizFeedback
                v-if="quizResult"
                class="mt-2"
                :result="quizResult"
                :max-points="props.field.quiz?.points ?? null"
                :show-points="quizController?.spec.value?.showPoints ?? true"
            />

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

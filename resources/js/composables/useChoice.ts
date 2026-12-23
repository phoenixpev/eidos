import {
    computed,
    readonly,
    shallowRef,
    toValue,
    watch,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { isPlainObject } from '../engine/path';
import type {
    ChoiceOptionValue,
    ChoiceOtherSpec,
    ExclusiveClearedEventPayload,
} from '../types/choice';
import type { FieldSchema, OptionItem, SchemaNode } from '../types/schema';
import { useOptionalFormRuntime } from './context';

export interface UseChoiceOptions {
    fieldPath?: MaybeRefOrGetter<string | null | undefined>;
    field?: MaybeRefOrGetter<FieldSchema | null | undefined>;
    value?: MaybeRefOrGetter<unknown>;
    otherText?: MaybeRefOrGetter<string | null | undefined>;
    other?: MaybeRefOrGetter<ChoiceOtherSpec | null | undefined>;
    exclusive?: MaybeRefOrGetter<readonly ChoiceOptionValue[] | undefined>;
    options?: MaybeRefOrGetter<readonly OptionItem[] | undefined>;
    multiple?: MaybeRefOrGetter<boolean | undefined>;
    onUpdateValue?: (next: unknown) => void;
    onUpdateOtherText?: (next: string | null) => void;
    onExclusiveCleared?: (payload: ExclusiveClearedEventPayload) => void;
    onOtherInputAdded?: (path: string) => void;
}

export interface UseChoiceReturn {
    otherSpec: ComputedRef<ChoiceOtherSpec | null>;
    exclusive: ComputedRef<readonly ChoiceOptionValue[]>;
    isOtherSelected: ComputedRef<boolean>;
    otherText: ComputedRef<string>;
    effectiveOtherText: ComputedRef<string | null>;
    clearedByExclusive: Readonly<Ref<readonly ChoiceOptionValue[]>>;
    liveAnnouncement: Readonly<Ref<string>>;
    isExclusive: (value: ChoiceOptionValue) => boolean;
    isSelected: (value: ChoiceOptionValue) => boolean;
    select: (value: ChoiceOptionValue) => void;
    toggle: (value: ChoiceOptionValue) => void;
    selectAll: (candidateValues?: readonly ChoiceOptionValue[]) => void;
    setOtherText: (text: string) => void;
    clearAnnouncement: () => void;
}

const MULTI_VALUE_CHOICE_COMPONENTS = new Set<string>(['checkbox-group', 'multi-select']);

function choiceValuesEqual(a: unknown, b: ChoiceOptionValue): boolean {
    if (a === b) {
        return true;
    }
    if (
        (typeof a === 'string' || typeof a === 'number') &&
        (typeof b === 'string' || typeof b === 'number')
    ) {
        if (typeof a === 'number' && !Number.isFinite(a)) {
            return false;
        }
        if (typeof b === 'number' && !Number.isFinite(b)) {
            return false;
        }
        return String(a) === String(b);
    }
    return false;
}

function isChoiceOptionValue(value: unknown): value is ChoiceOptionValue {
    return (typeof value === 'string' && value.length > 0) || (typeof value === 'number' && Number.isFinite(value));
}

function parseChoiceOtherSpec(raw: unknown): ChoiceOtherSpec | null {
    if (!isPlainObject(raw)) {
        return null;
    }
    const rawValue = raw.value;
    const rawPath = raw.path;
    if (!isChoiceOptionValue(rawValue) || typeof rawPath !== 'string' || rawPath.trim().length === 0) {
        return null;
    }
    const label = typeof raw.label === 'string' && raw.label.trim().length > 0 ? raw.label.trim() : 'Other';
    const inputLabel =
        typeof raw.inputLabel === 'string' && raw.inputLabel.trim().length > 0
            ? raw.inputLabel.trim()
            : 'Please specify';
    const placeholder = typeof raw.placeholder === 'string' ? raw.placeholder : null;
    const maxLength =
        typeof raw.maxLength === 'number' && Number.isFinite(raw.maxLength) && raw.maxLength > 0
            ? Math.floor(raw.maxLength)
            : 255;
    const required = raw.required !== false;

    return {
        value: rawValue,
        label,
        path: rawPath.trim(),
        inputLabel,
        placeholder,
        maxLength,
        required,
    };
}

function findFieldByPath(nodes: readonly SchemaNode[], targetPath: string): FieldSchema | null {
    for (const node of nodes) {
        if (node.nodeType === 'field' && node.path === targetPath) {
            return node;
        }
        if (node.nodeType === 'container') {
            const match = findFieldByPath(node.children, targetPath);
            if (match) {
                return match;
            }
        }
    }
    return null;
}

function normalizeMultiValue(raw: unknown): ChoiceOptionValue[] {
    if (!Array.isArray(raw)) {
        return [];
    }
    const out: ChoiceOptionValue[] = [];
    for (const item of raw) {
        if (typeof item === 'string' || (typeof item === 'number' && Number.isFinite(item))) {
            out.push(item);
        }
    }
    return out;
}

function formatExclusiveClearedMessage(selectedLabel: string, clearedCount: number): string {
    const noun = clearedCount === 1 ? 'other choice' : 'other choices';
    return `${selectedLabel} selected. ${clearedCount} ${noun} cleared.`;
}

export function resolveCompanionOtherPath(fieldPath: string, otherPath: string): string {
    const trimmed = otherPath.trim();
    if (trimmed.length === 0) {
        return '';
    }
    if (trimmed.startsWith('$.')) {
        const rel = trimmed.slice(2);
        const lastDot = fieldPath.lastIndexOf('.');
        return lastDot > 0 ? `${fieldPath.slice(0, lastDot)}.${rel}` : rel;
    }
    const lastDot = fieldPath.lastIndexOf('.');
    if (lastDot <= 0) {
        return trimmed;
    }
    const parentPrefix = fieldPath.slice(0, lastDot);
    if (trimmed === parentPrefix || trimmed.startsWith(`${parentPrefix}.`)) {
        return trimmed;
    }
    if (!trimmed.includes('.')) {
        return `${parentPrefix}.${trimmed}`;
    }
    // Remap repeater template paths like `items.role_other` when fieldPath is `items.0.role`.
    const parentLastDot = parentPrefix.lastIndexOf('.');
    if (parentLastDot > 0) {
        const grandParent = parentPrefix.slice(0, parentLastDot);
        if (trimmed.startsWith(`${grandParent}.`)) {
            const tail = trimmed.slice(grandParent.length + 1);
            if (!/^\d+\./.test(tail)) {
                return `${parentPrefix}.${tail}`;
            }
        }
    }
    return trimmed;
}

export function useChoice(fieldPath: string, options: UseChoiceOptions = {}): UseChoiceReturn {
    const runtime = useOptionalFormRuntime();
    const activeFieldPath = computed<string>(() => {
        const explicit = options.fieldPath !== undefined ? toValue(options.fieldPath) : null;
        return typeof explicit === 'string' && explicit.length > 0 ? explicit : fieldPath;
    });

    const clearedByExclusive = shallowRef<readonly ChoiceOptionValue[]>([]);
    const liveAnnouncement = shallowRef('');
    const otherDraft = shallowRef('');

    const resolvedField = computed<FieldSchema | null>(() => {
        if (options.field !== undefined) {
            return toValue(options.field) ?? null;
        }
        if (!runtime) {
            return null;
        }
        return findFieldByPath(runtime.schema.value.schema, fieldPath);
    });

    const isMultiple = computed<boolean>(() => {
        if (options.multiple !== undefined) {
            const explicit = toValue(options.multiple);
            if (explicit !== undefined) {
                return explicit;
            }
        }
        const component = resolvedField.value?.component ?? '';
        return MULTI_VALUE_CHOICE_COMPONENTS.has(component);
    });

    const otherSpec = computed<ChoiceOtherSpec | null>(() => {
        let parsed: ChoiceOtherSpec | null;
        if (options.other !== undefined) {
            parsed = toValue(options.other) ?? null;
        } else {
            const field = resolvedField.value;
            if (!field) {
                return null;
            }
            const topLevel: unknown = Reflect.get(field, 'other');
            parsed = parseChoiceOtherSpec(topLevel ?? field.props.other);
        }
        if (!parsed) {
            return null;
        }
        const resolvedPath = resolveCompanionOtherPath(activeFieldPath.value, parsed.path);
        return resolvedPath === parsed.path ? parsed : { ...parsed, path: resolvedPath };
    });

    const exclusive = computed<readonly ChoiceOptionValue[]>(() => {
        const rawList =
            options.exclusive !== undefined
                ? toValue(options.exclusive)
                : (() => {
                      const field = resolvedField.value;
                      if (!field) {
                          return undefined;
                      }
                      const topLevel: unknown = Reflect.get(field, 'exclusive');
                      if (Array.isArray(topLevel)) {
                          return topLevel;
                      }
                      return Array.isArray(field.props.exclusiveOptions)
                          ? field.props.exclusiveOptions
                          : undefined;
                  })();

        if (!rawList) {
            return [];
        }
        const out: ChoiceOptionValue[] = [];
        const seen = new Set<string>();
        for (const item of rawList) {
            if (!isChoiceOptionValue(item)) {
                continue;
            }
            const key = String(item);
            if (!seen.has(key)) {
                seen.add(key);
                out.push(item);
            }
        }
        return out;
    });

    const optionItems = computed<readonly OptionItem[]>(() => {
        if (options.options !== undefined) {
            return toValue(options.options) ?? [];
        }
        return resolvedField.value?.options ?? [];
    });

    const rawValue = computed<unknown>(() => {
        if (options.value !== undefined) {
            return toValue(options.value);
        }
        return runtime ? runtime.getValue(activeFieldPath.value) : isMultiple.value ? [] : null;
    });

    const externalOtherText = computed<string | null>(() => {
        if (options.otherText !== undefined) {
            const val = toValue(options.otherText);
            return typeof val === 'string' ? val : null;
        }
        const spec = otherSpec.value;
        if (!spec || !runtime) {
            return null;
        }
        const val = runtime.getValue(spec.path);
        return typeof val === 'string' ? val : null;
    });

    watch(
        externalOtherText,
        (next) => {
            if (typeof next === 'string') {
                otherDraft.value = next;
            }
        },
        { immediate: true },
    );

    function isExclusive(value: ChoiceOptionValue): boolean {
        return exclusive.value.some((item) => choiceValuesEqual(item, value));
    }

    function isOtherValue(value: ChoiceOptionValue): boolean {
        const spec = otherSpec.value;
        return spec !== null && choiceValuesEqual(value, spec.value);
    }

    function resolveLabel(value: ChoiceOptionValue): string {
        const spec = otherSpec.value;
        if (spec && choiceValuesEqual(value, spec.value)) {
            return spec.label;
        }
        const matched = optionItems.value.find((opt) => choiceValuesEqual(opt.value, value));
        return matched ? matched.label : String(value);
    }

    function writeValue(next: unknown): void {
        if (options.onUpdateValue) {
            options.onUpdateValue(next);
            return;
        }
        if (runtime) {
            runtime.setValue(activeFieldPath.value, next, resolvedField.value ?? undefined, {
                source: 'user',
            });
        }
    }

    function writeOtherCompanion(next: string | null): void {
        const spec = otherSpec.value;
        if (!spec) {
            return;
        }
        if (options.onUpdateOtherText) {
            options.onUpdateOtherText(next);
            return;
        }
        if (runtime) {
            runtime.setValue(spec.path, next, undefined, { source: 'user' });
        }
    }

    function isSelected(value: ChoiceOptionValue): boolean {
        const current = rawValue.value;
        if (isMultiple.value) {
            return Array.isArray(current) && current.some((entry) => choiceValuesEqual(entry, value));
        }
        return choiceValuesEqual(current, value);
    }

    const isOtherSelected = computed<boolean>(() => {
        const spec = otherSpec.value;
        return spec !== null && isSelected(spec.value);
    });

    const otherText = computed<string>(() => otherDraft.value);

    const effectiveOtherText = computed<string | null>(() => {
        if (!isOtherSelected.value) {
            return null;
        }
        const draft = otherDraft.value;
        return draft.trim().length > 0 ? draft : null;
    });

    function clearAnnouncement(): void {
        liveAnnouncement.value = '';
    }

    function emitCleared(selected: ChoiceOptionValue, cleared: ChoiceOptionValue[]): void {
        clearedByExclusive.value = cleared;
        if (cleared.length === 0) {
            return;
        }
        const payload: ExclusiveClearedEventPayload = {
            path: activeFieldPath.value,
            selected,
            cleared,
        };
        options.onExclusiveCleared?.(payload);
    }

    function select(value: ChoiceOptionValue): void {
        const spec = otherSpec.value;
        const wasOtherSelected = isOtherSelected.value;
        const selectingOther = isOtherValue(value);

        if (!isMultiple.value) {
            clearedByExclusive.value = [];
            writeValue(value);
            if (selectingOther) {
                writeOtherCompanion(otherDraft.value.trim().length > 0 ? otherDraft.value : null);
                if (!wasOtherSelected) {
                    liveAnnouncement.value = 'Please specify field added.';
                    options.onOtherInputAdded?.(activeFieldPath.value);
                }
            } else if (wasOtherSelected) {
                // Keep typed draft in memory; effective companion value becomes null until re-selected.
                writeOtherCompanion(null);
            }
            return;
        }

        const current = normalizeMultiValue(rawValue.value);
        const alreadySelected = current.some((entry) => choiceValuesEqual(entry, value));

        if (isExclusive(value)) {
            const cleared = current.filter((entry) => !choiceValuesEqual(entry, value));
            writeValue([value]);
            if (wasOtherSelected && !selectingOther) {
                writeOtherCompanion(null);
            }
            emitCleared(value, cleared);
            if (cleared.length > 0) {
                liveAnnouncement.value = formatExclusiveClearedMessage(
                    resolveLabel(value),
                    cleared.length,
                );
            }
            return;
        }

        const clearedExclusives = current.filter((entry) => isExclusive(entry));
        const kept = current.filter((entry) => !isExclusive(entry));
        const next = alreadySelected ? kept : [...kept, value];

        writeValue(next);
        if (selectingOther) {
            writeOtherCompanion(otherDraft.value.trim().length > 0 ? otherDraft.value : null);
        }

        if (clearedExclusives.length > 0) {
            emitCleared(value, clearedExclusives);
            const clearMsg = formatExclusiveClearedMessage(
                resolveLabel(value),
                clearedExclusives.length,
            );
            if (selectingOther && !wasOtherSelected) {
                liveAnnouncement.value = `${clearMsg} Please specify field added.`;
                options.onOtherInputAdded?.(activeFieldPath.value);
            } else {
                liveAnnouncement.value = clearMsg;
            }
            return;
        }

        clearedByExclusive.value = [];
        if (selectingOther && !wasOtherSelected) {
            liveAnnouncement.value = 'Please specify field added.';
            options.onOtherInputAdded?.(activeFieldPath.value);
        }
    }

    function toggle(value: ChoiceOptionValue): void {
        if (!isMultiple.value) {
            if (!isSelected(value)) {
                select(value);
            }
            return;
        }

        const current = normalizeMultiValue(rawValue.value);
        if (current.some((entry) => choiceValuesEqual(entry, value))) {
            clearedByExclusive.value = [];
            const next = current.filter((entry) => !choiceValuesEqual(entry, value));
            writeValue(next);
            if (isOtherValue(value)) {
                // Retain draft in memory while clearing the companion effective value.
                writeOtherCompanion(null);
            }
            return;
        }

        select(value);
    }

    function selectAll(candidateValues?: readonly ChoiceOptionValue[]): void {
        if (!isMultiple.value) {
            return;
        }
        const source: readonly ChoiceOptionValue[] =
            candidateValues ??
            optionItems.value.filter((opt) => !opt.disabled).map((opt) => opt.value);

        const next: ChoiceOptionValue[] = [];
        const seen = new Set<string>();
        for (const val of source) {
            if (isExclusive(val) || isOtherValue(val)) {
                continue;
            }
            const key = String(val);
            if (!seen.has(key)) {
                seen.add(key);
                next.push(val);
            }
        }

        const current = normalizeMultiValue(rawValue.value);
        const cleared = current.filter((entry) => isExclusive(entry));
        writeValue(next);
        if (cleared.length > 0) {
            const firstSelected = next[0];
            if (firstSelected !== undefined) {
                emitCleared(firstSelected, cleared);
                liveAnnouncement.value = formatExclusiveClearedMessage(
                    resolveLabel(firstSelected),
                    cleared.length,
                );
            }
        } else {
            clearedByExclusive.value = [];
        }
    }

    function setOtherText(text: string): void {
        const spec = otherSpec.value;
        otherDraft.value = text;
        if (!spec) {
            return;
        }
        const hasContent = text.trim().length > 0;
        if (hasContent && !isOtherSelected.value) {
            // Typing implies selecting the Other option without moving focus.
            select(spec.value);
            return;
        }
        if (isOtherSelected.value) {
            writeOtherCompanion(hasContent ? text : null);
        }
    }

    return {
        otherSpec,
        exclusive,
        isOtherSelected,
        otherText,
        effectiveOtherText,
        clearedByExclusive: readonly(clearedByExclusive),
        liveAnnouncement: readonly(liveAnnouncement),
        isExclusive,
        isSelected,
        select,
        toggle,
        selectAll,
        setOtherText,
        clearAnnouncement,
    };
}

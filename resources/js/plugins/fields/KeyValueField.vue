<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import FieldWrapper from '../../components/fields/shared/FieldWrapper.vue';
import { cn } from '../../engine/cn';
import type { FieldComponentProps } from '../../types';

export interface KeyValueRow {
    key: string;
    value: string;
}

const props = defineProps<FieldComponentProps<KeyValueRow[] | null | undefined>>();

const emit = defineEmits<{
    'update:modelValue': [value: KeyValueRow[]];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

let nextRowId = 1;
const rowIds = ref<number[]>([]);
const liveAnnouncement = shallowRef('');
const keyInputRefs = new Map<number, HTMLInputElement>();
const moveUpRefs = new Map<number, HTMLButtonElement>();
const moveDownRefs = new Map<number, HTMLButtonElement>();
const addButtonRef = ref<HTMLButtonElement | null>(null);

let isUnmounted = false;

onBeforeUnmount(() => {
    isUnmounted = true;
    keyInputRefs.clear();
    moveUpRefs.clear();
    moveDownRefs.clear();
});

const keyLabel = computed<string>(() => {
    const raw = props.field.props.keyLabel;
    return typeof raw === 'string' && raw.trim().length > 0 ? raw : 'Key';
});

const valueLabel = computed<string>(() => {
    const raw = props.field.props.valueLabel;
    return typeof raw === 'string' && raw.trim().length > 0 ? raw : 'Value';
});

const addButtonLabel = computed<string>(() => {
    const raw = props.field.props.addButtonLabel;
    return typeof raw === 'string' && raw.trim().length > 0 ? raw : 'Add row';
});

const reorderable = computed(() => props.field.props.reorderable === true);
const uniqueKeys = computed(() => props.field.props.uniqueKeys === true);

const maxRows = computed<number | null>(() => {
    const raw = props.field.props.maxRows;
    return typeof raw === 'number' && Number.isFinite(raw) && raw >= 0 ? Math.floor(raw) : null;
});

const rows = computed<KeyValueRow[]>(() => {
    if (!Array.isArray(props.modelValue)) {
        return [];
    }
    return props.modelValue.map((row) => ({
        key: typeof row?.key === 'string' ? row.key : '',
        value: typeof row?.value === 'string' ? row.value : '',
    }));
});

watch(
    () => rows.value.length,
    (len) => {
        const nextIds = rowIds.value.slice(0, len);
        while (nextIds.length < len) {
            nextIds.push(nextRowId);
            nextRowId += 1;
        }
        rowIds.value = nextIds;
    },
    { immediate: true },
);

const isAtMaxRows = computed<boolean>(
    () => maxRows.value !== null && rows.value.length >= maxRows.value,
);

const duplicateCounts = computed<Map<string, number>>(() => {
    const counts = new Map<string, number>();
    if (!uniqueKeys.value) {
        return counts;
    }
    for (const row of rows.value) {
        const trimmed = row.key.trim();
        if (trimmed === '') {
            continue;
        }
        counts.set(trimmed, (counts.get(trimmed) ?? 0) + 1);
    }
    return counts;
});

const duplicateKeys = computed<string[]>(() => {
    if (!uniqueKeys.value) {
        return [];
    }
    const duplicates: string[] = [];
    for (const [key, count] of duplicateCounts.value) {
        if (count > 1) {
            duplicates.push(key);
        }
    }
    return duplicates.sort();
});

const duplicateSummary = computed<string>(() => {
    const keys = duplicateKeys.value;
    if (keys.length === 0) {
        return '';
    }
    return keys.map((key) => `Duplicate key "${key}". Keys must be unique.`).join(' ');
});

watch(duplicateSummary, (next, prev) => {
    if (next && next !== prev) {
        liveAnnouncement.value = next;
    } else if (!next && prev && liveAnnouncement.value === prev) {
        liveAnnouncement.value = '';
    }
});

function getDuplicateKeyWarning(index: number): string | null {
    if (!uniqueKeys.value) {
        return null;
    }
    const row = rows.value[index];
    if (!row) {
        return null;
    }
    const trimmed = row.key.trim();
    if (trimmed === '') {
        return null;
    }
    return (duplicateCounts.value.get(trimmed) ?? 0) > 1
        ? `Duplicate key "${trimmed}". Keys must be unique.`
        : null;
}

function getRowKey(index: number): number {
    return rowIds.value[index] ?? index;
}

function setKeyInputRef(index: number, el: unknown): void {
    if (el instanceof HTMLInputElement) {
        keyInputRefs.set(index, el);
    } else {
        keyInputRefs.delete(index);
    }
}

function setMoveUpRef(index: number, el: unknown): void {
    if (el instanceof HTMLButtonElement) {
        moveUpRefs.set(index, el);
    } else {
        moveUpRefs.delete(index);
    }
}

function setMoveDownRef(index: number, el: unknown): void {
    if (el instanceof HTMLButtonElement) {
        moveDownRefs.set(index, el);
    } else {
        moveDownRefs.delete(index);
    }
}

function updateRow(index: number, fieldName: 'key' | 'value', nextText: string): void {
    if (props.disabled || props.readonly) {
        return;
    }
    const nextRows = rows.value.map((row, idx) =>
        idx === index ? { ...row, [fieldName]: nextText } : { ...row },
    );
    emit('update:modelValue', nextRows);
}

async function addRow(): Promise<void> {
    if (props.disabled || props.readonly || isAtMaxRows.value) {
        return;
    }
    const nextRows = [...rows.value.map((r) => ({ ...r })), { key: '', value: '' }];
    rowIds.value = [...rowIds.value, nextRowId];
    nextRowId += 1;
    emit('update:modelValue', nextRows);
    liveAnnouncement.value = `Added row ${nextRows.length}.`;
    await nextTick();
    if (isUnmounted) {
        return;
    }
    keyInputRefs.get(nextRows.length - 1)?.focus();
}

async function removeRow(index: number): Promise<void> {
    if (props.disabled || props.readonly) {
        return;
    }
    const nextRows = rows.value.filter((_, idx) => idx !== index).map((r) => ({ ...r }));
    const nextIds = rowIds.value.filter((_, idx) => idx !== index);
    rowIds.value = nextIds;
    emit('update:modelValue', nextRows);
    liveAnnouncement.value = `Removed row ${index + 1}.`;
    await nextTick();
    if (isUnmounted) {
        return;
    }
    if (nextRows.length === 0) {
        addButtonRef.value?.focus();
    } else {
        const focusTarget = Math.min(index, nextRows.length - 1);
        keyInputRefs.get(focusTarget)?.focus();
    }
}

async function moveRow(fromIndex: number, toIndex: number, preferredDirection: 'up' | 'down'): Promise<void> {
    if (
        props.disabled ||
        props.readonly ||
        !reorderable.value ||
        fromIndex === toIndex ||
        toIndex < 0 ||
        toIndex >= rows.value.length
    ) {
        return;
    }
    const nextRows = rows.value.map((r) => ({ ...r }));
    const [movedRow] = nextRows.splice(fromIndex, 1);
    if (!movedRow) {
        return;
    }
    nextRows.splice(toIndex, 0, movedRow);

    const nextIds = [...rowIds.value];
    const [movedId] = nextIds.splice(fromIndex, 1);
    if (movedId !== undefined) {
        nextIds.splice(toIndex, 0, movedId);
        rowIds.value = nextIds;
    }

    emit('update:modelValue', nextRows);
    liveAnnouncement.value = `Moved row ${fromIndex + 1} to position ${toIndex + 1} of ${nextRows.length}.`;
    await nextTick();
    if (isUnmounted) {
        return;
    }

    const preferredBtn =
        preferredDirection === 'up' ? moveUpRefs.get(toIndex) : moveDownRefs.get(toIndex);
    const fallbackBtn =
        preferredDirection === 'up' ? moveDownRefs.get(toIndex) : moveUpRefs.get(toIndex);
    if (preferredBtn && !preferredBtn.disabled) {
        preferredBtn.focus();
    } else if (fallbackBtn && !fallbackBtn.disabled) {
        fallbackBtn.focus();
    } else {
        keyInputRefs.get(toIndex)?.focus();
    }
}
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
        :disabled="disabled"
        :readonly="readonly"
        :required="required"
        :loading="loading"
        :use-fieldset="true"
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <div class="space-y-2.5">
                <p
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                    class="sr-only"
                >
                    {{ liveAnnouncement }}
                </p>

                <div
                    v-if="rows.length === 0"
                    data-slot="key-value-empty"
                    class="border-fb-border-subtle text-fb-muted rounded-[var(--radius-fb-input)] border border-dashed px-3 py-4 text-center text-sm"
                >
                    No entries added yet.
                </div>

                <div
                    v-else
                    class="space-y-2"
                >
                    <div
                        aria-hidden="true"
                        class="text-fb-muted hidden gap-2 text-xs font-medium sm:grid sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]"
                    >
                        <span class="text-start">{{ keyLabel }}</span>
                        <span class="text-start">{{ valueLabel }}</span>
                        <span :class="reorderable ? 'w-24' : 'w-9'" />
                    </div>

                    <div
                        v-for="(row, index) in rows"
                        :key="getRowKey(index)"
                        data-slot="key-value-row"
                        class="space-y-1"
                    >
                        <div class="grid grid-cols-1 items-center gap-2 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]">
                            <input
                                :ref="(el) => setKeyInputRef(index, el)"
                                :id="index === 0 ? id : `${id}-key-${index}`"
                                type="text"
                                :value="row.key"
                                :placeholder="keyLabel"
                                :disabled="disabled"
                                :readonly="readonly"
                                :required="required"
                                :aria-label="`${keyLabel} ${index + 1}`"
                                :aria-describedby="
                                    getDuplicateKeyWarning(index)
                                        ? [describedBy, `${id}-dup-${index}`].filter(Boolean).join(' ')
                                        : describedBy
                                "
                                :aria-invalid="getDuplicateKeyWarning(index) ? 'true' : invalid"
                                :aria-required="ariaRequired"
                                data-slot="field-input"
                                :class="
                                    cn(
                                        inputClasses,
                                        getDuplicateKeyWarning(index) &&
                                            'border-fb-warning focus-visible:ring-fb-warning',
                                    )
                                "
                                @input="updateRow(index, 'key', ($event.target as HTMLInputElement).value)"
                                @focus="emit('focus', $event)"
                                @blur="emit('blur', $event)"
                            />

                            <input
                                :id="`${id}-value-${index}`"
                                type="text"
                                :value="row.value"
                                :placeholder="valueLabel"
                                :disabled="disabled"
                                :readonly="readonly"
                                :aria-label="`${valueLabel} ${index + 1}`"
                                :aria-describedby="describedBy"
                                :aria-invalid="invalid"
                                :class="inputClasses"
                                @input="updateRow(index, 'value', ($event.target as HTMLInputElement).value)"
                                @focus="emit('focus', $event)"
                                @blur="emit('blur', $event)"
                            />

                            <div class="flex items-center justify-end gap-1">
                                <button
                                    v-if="reorderable"
                                    :ref="(el) => setMoveUpRef(index, el)"
                                    type="button"
                                    :disabled="disabled || readonly || index === 0"
                                    :aria-label="`Move row ${index + 1} up`"
                                    class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex size-8 items-center justify-center rounded-[var(--radius-fb-input)] border disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2"
                                    @click="moveRow(index, index - 1, 'up')"
                                >
                                    <svg
                                        aria-hidden="true"
                                        class="size-4"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        stroke-width="2"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                    >
                                        <path d="m18 15-6-6-6 6" />
                                    </svg>
                                </button>

                                <button
                                    v-if="reorderable"
                                    :ref="(el) => setMoveDownRef(index, el)"
                                    type="button"
                                    :disabled="disabled || readonly || index === rows.length - 1"
                                    :aria-label="`Move row ${index + 1} down`"
                                    class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex size-8 items-center justify-center rounded-[var(--radius-fb-input)] border disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2"
                                    @click="moveRow(index, index + 1, 'down')"
                                >
                                    <svg
                                        aria-hidden="true"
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
                                </button>

                                <button
                                    type="button"
                                    :disabled="disabled || readonly"
                                    :aria-label="`Remove row ${index + 1}`"
                                    class="fb-touch-target border-fb-border bg-fb-surface text-fb-danger hover:bg-fb-danger/10 focus-visible:ring-fb-danger inline-flex size-8 items-center justify-center rounded-[var(--radius-fb-input)] border disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2"
                                    @click="removeRow(index)"
                                >
                                    <svg
                                        aria-hidden="true"
                                        class="size-4"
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
                        </div>

                        <p
                            v-if="getDuplicateKeyWarning(index)"
                            :id="`${id}-dup-${index}`"
                            data-slot="key-value-duplicate-warning"
                            class="text-fb-warning flex items-center gap-1.5 text-start text-xs font-medium"
                        >
                            <svg
                                aria-hidden="true"
                                class="size-3.5 shrink-0"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >
                                <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z" />
                                <path d="M12 9v4" />
                                <path d="M12 17h.01" />
                            </svg>
                            <span>{{ getDuplicateKeyWarning(index) }}</span>
                        </p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-2">
                    <button
                        ref="addButtonRef"
                        type="button"
                        :disabled="disabled || readonly || isAtMaxRows"
                        class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] border px-3 py-1.5 text-xs font-medium disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2"
                        @click="addRow"
                    >
                        <svg
                            aria-hidden="true"
                            class="size-3.5"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                        >
                            <path d="M12 5v14" />
                            <path d="M5 12h14" />
                        </svg>
                        <span>{{ addButtonLabel }}</span>
                    </button>

                    <span
                        v-if="maxRows !== null"
                        class="text-fb-muted text-xs tabular-nums"
                    >
                        {{ rows.length }} / {{ maxRows }}
                    </span>
                </div>
            </div>
        </template>
    </FieldWrapper>
</template>

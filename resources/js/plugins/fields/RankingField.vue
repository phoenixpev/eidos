<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, shallowRef } from 'vue';
import FieldWrapper from '../../components/fields/shared/FieldWrapper.vue';
import { cn } from '../../engine/cn';
import type { FieldComponentProps, OptionItem } from '../../types';

const props = defineProps<FieldComponentProps<Array<string | number> | null | undefined>>();

const emit = defineEmits<{
    'update:modelValue': [value: Array<string | number>];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const dragSourceIndex = shallowRef<number | null>(null);
const dragOverIndex = shallowRef<number | null>(null);
const liveAnnouncement = shallowRef('');
const moveUpRefs = new Map<string, HTMLButtonElement>();
const moveDownRefs = new Map<string, HTMLButtonElement>();

onBeforeUnmount(() => {
    moveUpRefs.clear();
    moveDownRefs.clear();
    resetDragState();
});

const orderedOptions = computed<OptionItem[]>(() => {
    const byValue = new Map<string, OptionItem>();
    for (const option of props.field.options) {
        byValue.set(String(option.value), option);
    }

    const result: OptionItem[] = [];
    const seen = new Set<string>();

    if (Array.isArray(props.modelValue)) {
        for (const item of props.modelValue) {
            const key = String(item);
            if (seen.has(key)) {
                continue;
            }
            const option = byValue.get(key);
            if (option) {
                result.push(option);
                seen.add(key);
            }
        }
    }

    for (const option of props.field.options) {
        const key = String(option.value);
        if (!seen.has(key)) {
            result.push(option);
            seen.add(key);
        }
    }

    return result;
});

function setMoveUpRef(key: string, el: unknown): void {
    if (el instanceof HTMLButtonElement) {
        moveUpRefs.set(key, el);
    } else {
        moveUpRefs.delete(key);
    }
}

function setMoveDownRef(key: string, el: unknown): void {
    if (el instanceof HTMLButtonElement) {
        moveDownRefs.set(key, el);
    } else {
        moveDownRefs.delete(key);
    }
}

function resetDragState(): void {
    dragSourceIndex.value = null;
    dragOverIndex.value = null;
}

function moveItem(fromIndex: number, toIndex: number): { movedKey: string | null } {
    const list = orderedOptions.value;
    if (
        props.disabled ||
        props.readonly ||
        fromIndex === toIndex ||
        fromIndex < 0 ||
        toIndex < 0 ||
        fromIndex >= list.length ||
        toIndex >= list.length
    ) {
        return { movedKey: null };
    }

    const nextValues = list.map((opt) => opt.value);
    const [movedValue] = nextValues.splice(fromIndex, 1);
    const movedOption = list[fromIndex];
    if (movedValue === undefined || !movedOption) {
        return { movedKey: null };
    }
    nextValues.splice(toIndex, 0, movedValue);

    emit('update:modelValue', nextValues);
    liveAnnouncement.value = `Moved ${movedOption.label} to position ${toIndex + 1} of ${list.length}`;
    return { movedKey: String(movedOption.value) };
}

async function moveByButton(
    index: number,
    delta: -1 | 1,
    preferredDirection: 'up' | 'down',
): Promise<void> {
    const { movedKey } = moveItem(index, index + delta);
    if (movedKey === null) {
        return;
    }
    await nextTick();
    const preferredBtn =
        preferredDirection === 'up' ? moveUpRefs.get(movedKey) : moveDownRefs.get(movedKey);
    const fallbackBtn =
        preferredDirection === 'up' ? moveDownRefs.get(movedKey) : moveUpRefs.get(movedKey);
    if (preferredBtn && !preferredBtn.disabled) {
        preferredBtn.focus();
    } else if (fallbackBtn && !fallbackBtn.disabled) {
        fallbackBtn.focus();
    }
}

function handleDragStart(index: number, event: DragEvent): void {
    if (props.disabled || props.readonly) {
        event.preventDefault();
        return;
    }
    dragSourceIndex.value = index;
    if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', String(index));
    }
}

function handleDragOver(index: number, event: DragEvent): void {
    if (props.disabled || props.readonly) {
        return;
    }
    event.preventDefault();
    if (event.dataTransfer) {
        event.dataTransfer.dropEffect = 'move';
    }
    dragOverIndex.value = index;
}

function handleDragLeave(index: number, event: DragEvent): void {
    const related = event.relatedTarget as Node | null;
    const current = event.currentTarget as HTMLElement | null;
    if (related && current?.contains(related)) {
        return;
    }
    if (dragOverIndex.value === index) {
        dragOverIndex.value = null;
    }
}

function handleDrop(targetIndex: number, event: DragEvent): void {
    event.preventDefault();
    if (props.disabled || props.readonly) {
        resetDragState();
        return;
    }
    let sourceIndex = dragSourceIndex.value;
    if (sourceIndex === null && event.dataTransfer) {
        const parsed = Number.parseInt(event.dataTransfer.getData('text/plain'), 10);
        if (Number.isInteger(parsed)) {
            sourceIndex = parsed;
        }
    }
    resetDragState();
    if (sourceIndex !== null) {
        moveItem(sourceIndex, targetIndex);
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
        <template #default="{ describedBy, invalid, required: ariaRequired }">
            <div class="space-y-2">
                <p
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                    class="sr-only"
                >
                    {{ liveAnnouncement }}
                </p>

                <div
                    v-if="orderedOptions.length === 0"
                    data-slot="ranking-empty"
                    class="border-fb-border-subtle text-fb-muted rounded-[var(--radius-fb-input)] border border-dashed px-3 py-4 text-center text-sm"
                >
                    No items to rank.
                </div>

                <ol
                    v-else
                    :id="id"
                    role="list"
                    :aria-describedby="describedBy"
                    :aria-invalid="invalid"
                    :aria-required="ariaRequired"
                    data-slot="field-input"
                    class="space-y-2"
                >
                    <li
                        v-for="(option, index) in orderedOptions"
                        :key="`${typeof option.value}:${String(option.value)}`"
                        :draggable="!disabled && !readonly"
                        data-slot="ranking-item"
                        :class="
                            cn(
                                'border-fb-border bg-fb-surface flex items-center gap-3 rounded-[var(--radius-fb-input)] border px-3 py-2 text-start transition-colors motion-safe:duration-150',
                                !disabled && !readonly && 'cursor-grab active:cursor-grabbing',
                                dragSourceIndex === index && 'opacity-60',
                                dragOverIndex === index &&
                                    dragSourceIndex !== index &&
                                    'border-fb-primary bg-fb-primary/5',
                                invalid && 'border-fb-danger',
                                disabled && 'cursor-not-allowed opacity-60',
                                readonly && !disabled && 'bg-fb-surface-muted/60',
                            )
                        "
                        @dragstart="handleDragStart(index, $event)"
                        @dragover="handleDragOver(index, $event)"
                        @dragleave="handleDragLeave(index, $event)"
                        @drop="handleDrop(index, $event)"
                        @dragend="resetDragState"
                    >
                        <svg
                            aria-hidden="true"
                            class="text-fb-muted size-4 shrink-0"
                            viewBox="0 0 24 24"
                            fill="currentColor"
                        >
                            <circle cx="9" cy="6" r="1.5" />
                            <circle cx="15" cy="6" r="1.5" />
                            <circle cx="9" cy="12" r="1.5" />
                            <circle cx="15" cy="12" r="1.5" />
                            <circle cx="9" cy="18" r="1.5" />
                            <circle cx="15" cy="18" r="1.5" />
                        </svg>

                        <span
                            aria-hidden="true"
                            class="bg-fb-surface-muted text-fb-foreground inline-flex size-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold tabular-nums"
                        >
                            {{ index + 1 }}
                        </span>

                        <div class="min-w-0 flex-1">
                            <div class="text-fb-foreground text-sm font-medium">
                                {{ option.label }}
                            </div>
                            <p
                                v-if="option.description"
                                class="text-fb-muted text-xs"
                            >
                                {{ option.description }}
                            </p>
                        </div>

                        <div class="flex shrink-0 items-center gap-1">
                            <button
                                :ref="(el) => setMoveUpRef(String(option.value), el)"
                                type="button"
                                :disabled="disabled || readonly || index === 0"
                                :aria-label="`Move ${option.label} up`"
                                class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex size-8 items-center justify-center rounded-[var(--radius-fb-input)] border disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2"
                                @click="moveByButton(index, -1, 'up')"
                                @focus="emit('focus', $event)"
                                @blur="emit('blur', $event)"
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
                                :ref="(el) => setMoveDownRef(String(option.value), el)"
                                type="button"
                                :disabled="disabled || readonly || index === orderedOptions.length - 1"
                                :aria-label="`Move ${option.label} down`"
                                class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex size-8 items-center justify-center rounded-[var(--radius-fb-input)] border disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2"
                                @click="moveByButton(index, 1, 'down')"
                                @focus="emit('focus', $event)"
                                @blur="emit('blur', $event)"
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
                        </div>
                    </li>
                </ol>
            </div>
        </template>
    </FieldWrapper>
</template>

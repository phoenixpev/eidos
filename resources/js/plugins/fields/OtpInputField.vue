<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import FieldWrapper from '../../components/fields/shared/FieldWrapper.vue';
import { cn } from '../../engine/cn';
import type { FieldComponentProps } from '../../types';

const props = defineProps<FieldComponentProps<string | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: string | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const otpLength = computed<number>(() => {
    const raw = props.field.props.length;
    if (typeof raw !== 'number' || !Number.isFinite(raw)) {
        return 6;
    }
    return Math.min(12, Math.max(4, Math.round(raw)));
});

const alphanumeric = computed(() => props.field.props.alphanumeric === true);
const maskInput = computed(() => props.field.props.maskInput === true);

const inputRefs = new Map<number, HTMLInputElement>();
const slots = ref<string[]>([]);

onBeforeUnmount(() => {
    inputRefs.clear();
});

function sanitizeChars(raw: string): string {
    return alphanumeric.value
        ? raw.replace(/[^A-Za-z0-9]/g, '')
        : raw.replace(/[^0-9]/g, '');
}

function buildSlots(raw: string | null | undefined, len: number): string[] {
    const clean = sanitizeChars(raw ?? '').slice(0, len);
    const next: string[] = [];
    for (let i = 0; i < len; i += 1) {
        next.push(clean[i] ?? '');
    }
    return next;
}

watch(
    [() => props.modelValue, otpLength],
    ([nextValue, nextLength]) => {
        const currentJoined = slots.value.slice(0, nextLength).join('');
        const normalizedProp = sanitizeChars(nextValue ?? '').slice(0, nextLength);
        if (slots.value.length !== nextLength || currentJoined !== normalizedProp) {
            slots.value = buildSlots(nextValue, nextLength);
        }
    },
    { immediate: true },
);

const slotIndices = computed<number[]>(() => {
    const indices: number[] = [];
    for (let i = 0; i < otpLength.value; i += 1) {
        indices.push(i);
    }
    return indices;
});

function setInputRef(index: number, el: unknown): void {
    if (el instanceof HTMLInputElement) {
        inputRefs.set(index, el);
    } else {
        inputRefs.delete(index);
    }
}

function focusIndex(index: number): void {
    const bounded = Math.min(otpLength.value - 1, Math.max(0, index));
    inputRefs.get(bounded)?.focus();
}

function commitSlots(next: string[]): void {
    const normalized = next.slice(0, otpLength.value);
    slots.value = normalized;
    const joined = normalized.join('');
    emit('update:modelValue', joined.length === 0 ? null : joined);
}

function distributeChars(startIndex: number, raw: string): void {
    const clean = sanitizeChars(raw);
    if (clean.length === 0) {
        return;
    }
    const baseStart = clean.length >= otpLength.value ? 0 : startIndex;
    const next = [...slots.value];
    while (next.length < otpLength.value) {
        next.push('');
    }
    let writeIdx = baseStart;
    for (let i = 0; i < clean.length && writeIdx < otpLength.value; i += 1) {
        next[writeIdx] = clean[i] ?? '';
        writeIdx += 1;
    }
    commitSlots(next);
    const focusTarget = writeIdx >= otpLength.value ? otpLength.value - 1 : writeIdx;
    focusIndex(focusTarget);
}

function handleInput(index: number, event: Event): void {
    const target = event.target as HTMLInputElement;
    if (props.disabled || props.readonly) {
        target.value = slots.value[index] ?? '';
        return;
    }
    const raw = target.value;
    if (raw === '') {
        const next = [...slots.value];
        next[index] = '';
        commitSlots(next);
        return;
    }

    const clean = sanitizeChars(raw);
    if (clean.length === 0) {
        target.value = slots.value[index] ?? '';
        return;
    }

    if (clean.length > 1) {
        // Handle SMS autofill / multi-character input / replacing an already-filled slot
        const existing = slots.value[index] ?? '';
        if (
            clean.length === 2 &&
            existing !== '' &&
            (clean[0] === existing || clean[1] === existing)
        ) {
            const singleChar = (clean[0] === existing ? clean[1] : clean[0]) ?? '';
            const next = [...slots.value];
            next[index] = singleChar;
            target.value = singleChar;
            commitSlots(next);
            if (index < otpLength.value - 1) {
                focusIndex(index + 1);
            }
            return;
        }
        distributeChars(index, clean);
        const updatedSlot = slots.value[index] ?? '';
        if (target.value !== updatedSlot) {
            target.value = updatedSlot;
        }
        return;
    }

    const nextChar = clean[0] ?? '';
    const next = [...slots.value];
    next[index] = nextChar;
    target.value = nextChar;
    commitSlots(next);
    if (index < otpLength.value - 1) {
        focusIndex(index + 1);
    }
}

function handlePaste(index: number, event: ClipboardEvent): void {
    if (props.disabled || props.readonly) {
        event.preventDefault();
        return;
    }
    const pasted = event.clipboardData?.getData('text/plain') || event.clipboardData?.getData('text') || '';
    if (!pasted) {
        return;
    }
    event.preventDefault();
    distributeChars(index, pasted);
}

function handleKeyDown(index: number, event: KeyboardEvent): void {
    if (event.key === 'ArrowLeft') {
        event.preventDefault();
        focusIndex(index - 1);
        return;
    }
    if (event.key === 'ArrowRight') {
        event.preventDefault();
        focusIndex(index + 1);
        return;
    }
    if (event.key === 'Home') {
        event.preventDefault();
        focusIndex(0);
        return;
    }
    if (event.key === 'End') {
        event.preventDefault();
        focusIndex(otpLength.value - 1);
        return;
    }

    if (props.disabled || props.readonly) {
        return;
    }

    if (event.key === 'Backspace') {
        event.preventDefault();
        const next = [...slots.value];
        const current = next[index] ?? '';
        if (current !== '') {
            next[index] = '';
            commitSlots(next);
            return;
        }
        if (index > 0) {
            next[index - 1] = '';
            commitSlots(next);
            focusIndex(index - 1);
        }
        return;
    }

    if (event.key === 'Delete') {
        event.preventDefault();
        const next = [...slots.value];
        next[index] = '';
        commitSlots(next);
    }
}

function handleGroupFocusOut(event: FocusEvent): void {
    const nextFocused = event.relatedTarget as Node | null;
    const currentTarget = event.currentTarget as HTMLElement | null;
    if (nextFocused && currentTarget?.contains(nextFocused)) {
        return;
    }
    emit('blur', event);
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
            <div
                dir="ltr"
                class="flex flex-wrap items-center gap-1.5 sm:gap-2"
                @focusout="handleGroupFocusOut"
            >
                <input
                    v-for="idx in slotIndices"
                    :key="idx"
                    :ref="(el) => setInputRef(idx, el)"
                    :id="idx === 0 ? id : `${id}-digit-${idx + 1}`"
                    :type="maskInput ? 'password' : 'text'"
                    :value="slots[idx] ?? ''"
                    :inputmode="alphanumeric ? 'text' : 'numeric'"
                    autocomplete="one-time-code"
                    :pattern="alphanumeric ? '[A-Za-z0-9]' : '[0-9]'"
                    :disabled="disabled"
                    :readonly="readonly"
                    :required="required && idx === 0"
                    :aria-label="`Digit ${idx + 1} of ${otpLength}`"
                    :aria-describedby="describedBy"
                    :aria-invalid="invalid"
                    :aria-required="ariaRequired"
                    data-slot="field-input"
                    :class="
                        cn(
                            'fb-touch-target border-fb-border bg-fb-surface text-fb-foreground focus-visible:border-fb-primary focus-visible:ring-fb-ring h-11 w-9 rounded-[var(--radius-fb-input)] border text-center font-mono text-lg font-semibold tabular-nums transition-colors motion-safe:duration-150 focus-visible:outline-none focus-visible:ring-2 sm:w-10',
                            invalid && 'border-fb-danger focus-visible:ring-fb-danger',
                            disabled && 'cursor-not-allowed opacity-60',
                            readonly && !disabled && 'bg-fb-surface-muted/60',
                        )
                    "
                    @input="handleInput(idx, $event)"
                    @paste="handlePaste(idx, $event)"
                    @keydown="handleKeyDown(idx, $event)"
                    @focus="emit('focus', $event)"
                />
            </div>
        </template>
    </FieldWrapper>
</template>

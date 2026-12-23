<script setup lang="ts">
import {
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogRoot,
    DialogTitle,
    RadioGroupIndicator,
    RadioGroupItem,
    RadioGroupRoot,
} from 'reka-ui';
import { computed, nextTick, useId, useTemplateRef } from 'vue';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import type { ConflictChoice, ConflictField, ConflictPayload } from '../../types/ux';

const {
    open,
    conflict,
    choices,
    editedValues,
    conflictFields,
    autoMergedFields,
    unresolved,
    subjectDeleted = false,
    canCreateNew = false,
    submitAttempted = false,
    submitting = false,
    error = null,
    teleportTo = undefined,
} = defineProps<{
    open: boolean;
    conflict: ConflictPayload | null;
    choices: Readonly<Record<string, ConflictChoice>>;
    editedValues: Readonly<Record<string, unknown>>;
    conflictFields: readonly ConflictField[];
    autoMergedFields: readonly ConflictField[];
    unresolved: readonly ConflictField[];
    subjectDeleted?: boolean;
    canCreateNew?: boolean;
    submitAttempted?: boolean;
    submitting?: boolean;
    error?: string | null;
    teleportTo?: string | HTMLElement;
}>();

const emit = defineEmits<{
    choose: [path: string, choice: ConflictChoice];
    edit: [path: string, value: string];
    apply: [];
    close: [];
    discard: [];
    'create-new': [];
}>();

const errorSummaryRef = useTemplateRef<HTMLElement>('errorSummaryEl');
const errorTitleId = useId();

const showUnresolvedSummary = computed<boolean>(
    () => submitAttempted && unresolved.length > 0,
);

function formatValue(value: unknown, masked = false, isTheirs = false): string {
    if (masked && isTheirs) {
        return 'Changed (hidden)';
    }
    if (masked) {
        return '••••';
    }
    if (value === null || value === undefined || value === '') {
        return '—';
    }
    if (typeof value === 'boolean') {
        return value ? 'Yes' : 'No';
    }
    if (Array.isArray(value)) {
        return `${value.length} ${value.length === 1 ? 'item' : 'items'}`;
    }
    if (typeof value === 'object') {
        try {
            return JSON.stringify(value);
        } catch {
            return '[Object]';
        }
    }
    return String(value);
}

function handleChoice(path: string, raw: unknown): void {
    if (raw === 'mine' || raw === 'theirs' || raw === 'edit') {
        emit('choose', path, raw);
    }
}

function handleEditInput(path: string, event: Event): void {
    const target = event.target as HTMLInputElement;
    emit('edit', path, target.value);
}

function editInputValue(field: ConflictField): string {
    const current = field.path in editedValues ? editedValues[field.path] : field.mine;
    return current === null || current === undefined ? '' : String(current);
}

function rowAnchorId(path: string): string {
    return `conflict-row-${path.replace(/[^a-zA-Z0-9_-]/g, '-')}`;
}

async function handleApply(): Promise<void> {
    if (submitting) {
        return;
    }
    emit('apply');
    if (unresolved.length > 0) {
        await nextTick();
        errorSummaryRef.value?.focus();
    }
}

function handleSummaryLinkClick(event: MouseEvent, path: string): void {
    event.preventDefault();
    const row = document.getElementById(rowAnchorId(path));
    const target = row?.querySelector<HTMLElement>('[role="radio"], input, button');
    target?.focus();
}
</script>

<template>
    <DialogRoot :open="open" @update:open="(v) => { if (!v && !submitting) emit('close'); }">
        <DialogPortal :to="teleportTo">
            <DialogOverlay class="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px]" />
            <DialogContent
                data-slot="conflict-resolver"
                class="fixed start-1/2 top-1/2 z-50 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-2xl -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-5 text-start text-fb-foreground shadow-xl focus:outline-none sm:p-6 rtl:translate-x-1/2"
                @escape-key-down="(event) => { if (submitting) event.preventDefault(); }"
                @pointer-down-outside="(event) => { if (submitting) event.preventDefault(); }"
            >
                <div class="space-y-4">
                    <div class="space-y-1">
                        <DialogTitle class="text-base font-semibold text-fb-foreground">
                            {{ subjectDeleted ? 'Record no longer exists' : 'Resolve conflicting changes' }}
                        </DialogTitle>
                        <DialogDescription class="text-sm text-fb-muted">
                            <template v-if="subjectDeleted">
                                This record was deleted by someone else while you were editing it.
                            </template>
                            <template v-else-if="conflict">
                                Updated
                                <span v-if="conflict.theirs.updatedBy">
                                    by {{ conflict.theirs.updatedBy.name }}
                                </span>
                                at {{ conflict.theirs.updatedAt }}. Choose which version to keep for each conflict.
                            </template>
                        </DialogDescription>
                    </div>

                    <p
                        v-if="error"
                        role="alert"
                        class="rounded-[var(--radius-fb-input)] border border-fb-danger bg-fb-danger/10 px-3 py-2 text-sm text-fb-foreground"
                    >
                        {{ error }}
                    </p>

                    <div
                        v-if="subjectDeleted"
                        class="flex flex-wrap justify-end gap-2 pt-2"
                    >
                        <button
                            type="button"
                            :class="
                                cn(
                                    'fb-touch-target inline-flex items-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2',
                                    ACTION_VARIANT_CLASSES.outline,
                                )
                            "
                            @click="emit('discard')"
                        >
                            Discard changes
                        </button>
                        <button
                            v-if="canCreateNew"
                            type="button"
                            :class="
                                cn(
                                    'fb-touch-target inline-flex items-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2',
                                    ACTION_VARIANT_CLASSES.primary,
                                )
                            "
                            @click="emit('create-new')"
                        >
                            Save as new
                        </button>
                    </div>

                    <template v-else>
                        <div
                            v-if="showUnresolvedSummary"
                            ref="errorSummaryEl"
                            tabindex="-1"
                            role="alert"
                            :aria-labelledby="errorTitleId"
                            class="rounded-[var(--radius-fb-input)] border-2 border-fb-danger bg-fb-danger/5 p-3 text-sm focus:outline-none focus:ring-2 focus:ring-fb-danger"
                        >
                            <p :id="errorTitleId" class="font-semibold text-fb-foreground">
                                Resolve all conflicts before resubmitting
                            </p>
                            <ul class="mt-1 list-disc space-y-0.5 ps-5">
                                <li v-for="field in unresolved" :key="field.path">
                                    <a
                                        :href="`#${rowAnchorId(field.path)}`"
                                        class="text-fb-danger underline underline-offset-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-danger"
                                        @click="handleSummaryLinkClick($event, field.path)"
                                    >
                                        {{ field.label }}
                                    </a>
                                </li>
                            </ul>
                        </div>

                        <div
                            v-for="field in conflictFields"
                            :id="rowAnchorId(field.path)"
                            :key="field.path"
                            :data-conflict-row="field.path"
                            class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border p-4"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <h3 class="text-sm font-semibold text-fb-foreground">
                                    {{ field.label }}
                                </h3>
                                <span
                                    v-if="!choices[field.path]"
                                    class="rounded-full border border-fb-danger/60 bg-fb-danger/10 px-2 py-0.5 text-xs font-medium text-fb-foreground"
                                >
                                    Needs choice
                                </span>
                            </div>

                            <div class="grid grid-cols-1 gap-2 text-xs sm:grid-cols-3">
                                <div class="rounded-[var(--radius-fb-input)] bg-fb-surface-muted/50 p-2">
                                    <p class="font-medium text-fb-muted">Base</p>
                                    <p class="mt-0.5 break-words text-fb-foreground">
                                        {{ formatValue(field.base, field.masked, false) }}
                                    </p>
                                </div>
                                <div class="rounded-[var(--radius-fb-input)] bg-fb-surface-muted/50 p-2">
                                    <p class="font-medium text-fb-muted">Yours</p>
                                    <p class="mt-0.5 break-words text-fb-foreground">
                                        {{ formatValue(field.mine, field.masked, false) }}
                                    </p>
                                </div>
                                <div class="rounded-[var(--radius-fb-input)] bg-fb-surface-muted/50 p-2">
                                    <p class="font-medium text-fb-muted">Theirs</p>
                                    <p class="mt-0.5 break-words text-fb-foreground">
                                        {{ formatValue(field.theirs, field.masked, true) }}
                                    </p>
                                </div>
                            </div>

                            <RadioGroupRoot
                                :model-value="choices[field.path]"
                                orientation="horizontal"
                                :aria-label="`Choose value for ${field.label}`"
                                class="flex flex-wrap gap-3"
                                @update:model-value="(val) => handleChoice(field.path, val)"
                            >
                                <label class="fb-touch-target inline-flex cursor-pointer items-center gap-2 text-sm">
                                    <RadioGroupItem
                                        value="mine"
                                        class="inline-flex size-4 items-center justify-center rounded-full border border-fb-border bg-fb-surface focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring data-[state=checked]:border-fb-primary"
                                    >
                                        <RadioGroupIndicator class="block size-2 rounded-full bg-fb-primary" />
                                    </RadioGroupItem>
                                    <span>Keep mine</span>
                                </label>

                                <label class="fb-touch-target inline-flex cursor-pointer items-center gap-2 text-sm">
                                    <RadioGroupItem
                                        value="theirs"
                                        class="inline-flex size-4 items-center justify-center rounded-full border border-fb-border bg-fb-surface focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring data-[state=checked]:border-fb-primary"
                                    >
                                        <RadioGroupIndicator class="block size-2 rounded-full bg-fb-primary" />
                                    </RadioGroupItem>
                                    <span>Keep theirs</span>
                                </label>

                                <label
                                    v-if="field.editable && !field.masked"
                                    class="fb-touch-target inline-flex cursor-pointer items-center gap-2 text-sm"
                                >
                                    <RadioGroupItem
                                        value="edit"
                                        class="inline-flex size-4 items-center justify-center rounded-full border border-fb-border bg-fb-surface focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring data-[state=checked]:border-fb-primary"
                                    >
                                        <RadioGroupIndicator class="block size-2 rounded-full bg-fb-primary" />
                                    </RadioGroupItem>
                                    <span>Edit</span>
                                </label>
                            </RadioGroupRoot>

                            <div v-if="choices[field.path] === 'edit' && field.editable && !field.masked">
                                <label :for="`${rowAnchorId(field.path)}-edit`" class="sr-only">
                                    Edited value for {{ field.label }}
                                </label>
                                <input
                                    :id="`${rowAnchorId(field.path)}-edit`"
                                    type="text"
                                    :value="editInputValue(field)"
                                    class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-sm text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                    @input="handleEditInput(field.path, $event)"
                                />
                            </div>
                        </div>

                        <details
                            v-if="autoMergedFields.length > 0"
                            class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/40 p-3 text-sm"
                        >
                            <summary class="cursor-pointer font-medium text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring">
                                Merged automatically ({{ autoMergedFields.length }})
                            </summary>
                            <ul class="mt-2 divide-y divide-fb-border-subtle text-xs">
                                <li
                                    v-for="field in autoMergedFields"
                                    :key="field.path"
                                    class="flex flex-wrap items-center justify-between gap-2 py-2"
                                >
                                    <div>
                                        <span class="font-medium text-fb-foreground">{{ field.label }}</span>
                                        <span class="ms-2 text-fb-muted">
                                            ({{ choices[field.path] === 'theirs' ? 'using theirs' : 'keeping yours' }})
                                        </span>
                                    </div>
                                    <button
                                        type="button"
                                        :aria-label="`Override ${field.label} to use ${choices[field.path] === 'theirs' ? 'mine' : 'theirs'}`"
                                        class="fb-touch-target inline-flex items-center text-fb-primary underline underline-offset-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                        @click="emit('choose', field.path, choices[field.path] === 'theirs' ? 'mine' : 'theirs')"
                                    >
                                        Override
                                    </button>
                                </li>
                            </ul>
                        </details>

                        <div class="flex flex-wrap justify-end gap-2 pt-2">
                            <button
                                type="button"
                                :disabled="submitting"
                                :class="
                                    cn(
                                        'fb-touch-target inline-flex items-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2',
                                        ACTION_VARIANT_CLASSES.outline,
                                    )
                                "
                                @click="emit('close')"
                            >
                                Cancel
                            </button>
                            <!-- Stays intentionally enabled so clicking reveals unresolved rows. -->
                            <button
                                type="button"
                                :disabled="submitting"
                                :aria-busy="submitting ? 'true' : undefined"
                                :class="
                                    cn(
                                        'fb-touch-target inline-flex items-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2',
                                        ACTION_VARIANT_CLASSES.primary,
                                        submitting && 'cursor-not-allowed opacity-70',
                                    )
                                "
                                @click="handleApply"
                            >
                                {{ submitting ? 'Resubmitting…' : 'Apply and resubmit' }}
                            </button>
                        </div>
                    </template>
                </div>
            </DialogContent>
        </DialogPortal>
    </DialogRoot>
</template>

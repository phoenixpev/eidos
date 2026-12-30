<script setup lang="ts">
import {
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogRoot,
    DialogTitle,
} from 'reka-ui';
import { ref, shallowRef, useId, watch } from 'vue';
import type {
    ExportFormat,
    ExportRepeaterStrategy,
    ExportRequestOptions,
    InboxColumn,
} from '../../types/submissions';

const props = withDefaults(
    defineProps<{
        open: boolean;
        columns: InboxColumn[];
        canExportSensitive?: boolean;
        submitting?: boolean;
    }>(),
    {
        canExportSensitive: false,
        submitting: false,
    },
);

const emit = defineEmits<{
    'update:open': [value: boolean];
    export: [options: ExportRequestOptions];
}>();

const idBase = useId();
const format = shallowRef<ExportFormat>('csv');
const repeaterStrategy = shallowRef<ExportRepeaterStrategy>('json');
const selectedColumns = ref<string[]>(props.columns.map((col) => col.path));
const includeRedacted = shallowRef(false);
const includeEncrypted = shallowRef(false);
const includeFileUrls = shallowRef(false);
let lastTriggerEl: HTMLElement | null = null;

watch(
    () => props.open,
    (nextOpen, prevOpen) => {
        if (nextOpen && !prevOpen) {
            if (typeof document !== 'undefined' && document.activeElement instanceof HTMLElement) {
                lastTriggerEl = document.activeElement;
            }
            selectedColumns.value = props.columns.map((col) => col.path);
            includeRedacted.value = false;
            includeEncrypted.value = false;
            includeFileUrls.value = false;
        }
    },
);

function handleCloseAutoFocus(event: Event): void {
    if (lastTriggerEl && lastTriggerEl.isConnected) {
        event.preventDefault();
        lastTriggerEl.focus();
    }
    lastTriggerEl = null;
}

function toggleColumn(path: string, checked: boolean): void {
    if (checked) {
        if (!selectedColumns.value.includes(path)) {
            selectedColumns.value = [...selectedColumns.value, path];
        }
    } else {
        selectedColumns.value = selectedColumns.value.filter((item) => item !== path);
    }
}

function handleSubmit(): void {
    if (props.submitting) {
        return;
    }
    const payload: ExportRequestOptions = {
        format: format.value,
        repeaterStrategy: repeaterStrategy.value,
        columns: [...selectedColumns.value],
    };
    if (props.canExportSensitive) {
        payload.includeRedacted = includeRedacted.value;
        payload.includeEncrypted = includeEncrypted.value;
        payload.includeFileUrls = includeFileUrls.value;
    }
    emit('export', payload);
}
</script>

<template>
    <DialogRoot :open="props.open" @update:open="emit('update:open', $event)">
        <DialogPortal>
            <DialogOverlay class="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px]" />
            <DialogContent
                data-slot="export-dialog"
                class="fixed start-1/2 top-1/2 z-50 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-lg -translate-x-1/2 -translate-y-1/2 overflow-y-auto rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-fb-foreground shadow-xl focus:outline-none rtl:translate-x-1/2"
                @close-auto-focus="handleCloseAutoFocus"
            >
                <div class="flex items-start justify-between gap-3">
                    <div class="space-y-1">
                        <DialogTitle class="text-base font-semibold text-fb-foreground">
                            Export submissions
                        </DialogTitle>
                        <DialogDescription class="text-sm text-fb-muted">
                            Choose format, columns, and repeater layout for your export.
                        </DialogDescription>
                    </div>
                    <DialogClose as-child>
                        <button
                            type="button"
                            aria-label="Close export dialog"
                            class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] p-1.5 text-fb-muted fb-touch-target hover:bg-fb-surface-muted hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        >
                            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <path d="M18 6 6 18M6 6l12 12" stroke-linecap="round" />
                            </svg>
                        </button>
                    </DialogClose>
                </div>

                <form class="mt-5 space-y-5" @submit.prevent="handleSubmit">
                    <fieldset class="space-y-2">
                        <legend class="text-sm font-medium text-fb-foreground">Format</legend>
                        <div class="flex gap-4">
                            <label :for="`${idBase}-csv`" class="inline-flex items-center gap-2 text-sm fb-touch-target">
                                <input :id="`${idBase}-csv`" v-model="format" type="radio" value="csv" class="size-4 text-fb-primary focus-visible:ring-fb-ring" />
                                <span>CSV</span>
                            </label>
                            <label :for="`${idBase}-xlsx`" class="inline-flex items-center gap-2 text-sm fb-touch-target">
                                <input :id="`${idBase}-xlsx`" v-model="format" type="radio" value="xlsx" class="size-4 text-fb-primary focus-visible:ring-fb-ring" />
                                <span>Excel (.xlsx)</span>
                            </label>
                        </div>
                    </fieldset>

                    <div class="space-y-1.5">
                        <label :for="`${idBase}-repeater`" class="block text-sm font-medium text-fb-foreground">
                            Repeater strategy
                        </label>
                        <select
                            :id="`${idBase}-repeater`"
                            v-model="repeaterStrategy"
                            class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm text-fb-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-fb-ring"
                        >
                            <option value="json">JSON column (default)</option>
                            <option value="columns">Separate columns (max 50)</option>
                            <option value="rows">Separate rows per item</option>
                        </select>
                    </div>

                    <fieldset v-if="props.columns.length > 0" class="space-y-2">
                        <legend class="text-sm font-medium text-fb-foreground">Columns</legend>
                        <div class="grid max-h-48 grid-cols-1 gap-1.5 overflow-y-auto rounded-[var(--radius-fb-input)] border border-fb-border-subtle p-3 sm:grid-cols-2">
                            <label
                                v-for="col in props.columns"
                                :key="col.path"
                                class="inline-flex items-center gap-2 text-sm text-fb-foreground fb-touch-target"
                            >
                                <input
                                    type="checkbox"
                                    :checked="selectedColumns.includes(col.path)"
                                    class="size-4 rounded-[4px] border border-fb-border text-fb-primary focus-visible:ring-fb-ring"
                                    @change="toggleColumn(col.path, ($event.target as HTMLInputElement).checked)"
                                />
                                <span class="truncate">{{ col.label }}</span>
                            </label>
                        </div>
                    </fieldset>

                    <fieldset
                        v-if="props.canExportSensitive"
                        class="space-y-2 rounded-[var(--radius-fb-input)] border border-fb-warning/40 bg-fb-warning/5 p-3"
                    >
                        <legend class="px-1 text-sm font-medium text-fb-foreground">
                            Sensitive data options
                        </legend>
                        <label :for="`${idBase}-redacted`" class="flex items-center gap-2 text-sm fb-touch-target">
                            <input :id="`${idBase}-redacted`" v-model="includeRedacted" type="checkbox" class="size-4 rounded-[4px] border border-fb-border text-fb-primary" />
                            <span>Include redacted fields</span>
                        </label>
                        <label :for="`${idBase}-encrypted`" class="flex items-center gap-2 text-sm fb-touch-target">
                            <input :id="`${idBase}-encrypted`" v-model="includeEncrypted" type="checkbox" class="size-4 rounded-[4px] border border-fb-border text-fb-primary" />
                            <span>Include decrypted sensitive fields</span>
                        </label>
                        <label :for="`${idBase}-files`" class="flex items-center gap-2 text-sm fb-touch-target">
                            <input :id="`${idBase}-files`" v-model="includeFileUrls" type="checkbox" class="size-4 rounded-[4px] border border-fb-border text-fb-primary" />
                            <span>Include temporary signed file URLs</span>
                        </label>
                    </fieldset>

                    <div class="flex flex-wrap items-center justify-end gap-2 pt-2">
                        <DialogClose as-child>
                            <button
                                type="button"
                                class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-4 py-2 text-sm font-medium text-fb-foreground fb-touch-target hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            >
                                Cancel
                            </button>
                        </DialogClose>
                        <button
                            type="submit"
                            :disabled="props.submitting"
                            class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] bg-fb-primary px-4 py-2 text-sm font-medium text-fb-primary-foreground fb-touch-target hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2 disabled:opacity-50"
                        >
                            {{ props.submitting ? 'Preparing…' : 'Start export' }}
                        </button>
                    </div>
                </form>
            </DialogContent>
        </DialogPortal>
    </DialogRoot>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, ref, shallowRef, useTemplateRef } from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import { formFetch, isAbortError } from '../../engine/http';
import type { FieldComponentProps, UploadedFilePayload } from '../../types';
import FieldWrapper from './shared/FieldWrapper.vue';

type UploadModelValue = UploadedFilePayload | UploadedFilePayload[] | null;

interface PendingUpload {
    id: string;
    name: string;
    size: number;
    controller: AbortController;
}

const props = defineProps<FieldComponentProps<UploadModelValue>>();

const emit = defineEmits<{
    'update:modelValue': [value: UploadModelValue];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const fileInputRef = useTemplateRef<HTMLInputElement>('fileInput');

const isDragging = shallowRef(false);
const uploadError = shallowRef<string | null>(null);
const pendingUploads = ref<PendingUpload[]>([]);
let pendingCounter = 0;
let singleUploadSeq = 0;
let activeSingleUploadController: AbortController | null = null;

onBeforeUnmount(() => {
    activeSingleUploadController = null;
    for (const item of pendingUploads.value) {
        item.controller.abort();
    }
    pendingUploads.value = [];
});

const isMultiple = computed(() => props.field.props.multiple === true);
const accept = computed(() => {
    const raw = props.field.props.accept;
    if (Array.isArray(raw)) {
        return raw.filter((item): item is string => typeof item === 'string').join(',');
    }
    return typeof raw === 'string' && raw.length > 0 ? raw : undefined;
});

const maxFiles = computed<number | null>(() => {
    const raw = props.field.props.maxFiles;
    return typeof raw === 'number' && Number.isFinite(raw) && raw > 0 ? raw : null;
});

const maxSizeBytes = computed<number | null>(() => {
    const bytes = props.field.props.maxSizeBytes;
    if (typeof bytes === 'number' && Number.isFinite(bytes) && bytes > 0) {
        return bytes;
    }
    const kb =
        props.field.props.maxFileSize ??
        props.field.props.maxSizeKb ??
        props.field.props.maxSize;
    if (typeof kb === 'number' && Number.isFinite(kb) && kb > 0) {
        return kb * 1024;
    }
    return null;
});

const uploadFieldPath = computed<string>(() =>
    typeof props.field.props?.uploadFieldPath === 'string' &&
    props.field.props.uploadFieldPath !== ''
        ? props.field.props.uploadFieldPath
        : props.field.path,
);

const uploadEndpoint = computed<string>(() => {
    const explicit = props.field.props.uploadEndpoint ?? props.field.props.endpoint;
    if (typeof explicit === 'string' && explicit.trim().length > 0) {
        return explicit.trim();
    }
    const validationEndpoint = runtime?.schema.value.validation.endpoint;
    if (typeof validationEndpoint === 'string' && validationEndpoint.endsWith('/validate')) {
        return `${validationEndpoint.slice(0, -'/validate'.length)}/uploads/temp`;
    }
    if (runtime?.schema.value.id) {
        return `/_form-builder/${encodeURIComponent(runtime.schema.value.id)}/uploads/temp`;
    }
    return '';
});

const items = computed<UploadedFilePayload[]>(() => {
    if (Array.isArray(props.modelValue)) {
        return props.modelValue;
    }
    if (props.modelValue && typeof props.modelValue === 'object') {
        return [props.modelValue];
    }
    return [];
});

const isBusy = computed(() => props.loading || pendingUploads.value.length > 0);
const isControlDisabled = computed(() => props.disabled || props.readonly);

function formatBytes(bytes: number): string {
    if (!Number.isFinite(bytes) || bytes <= 0) {
        return '0 B';
    }
    const units = ['B', 'KB', 'MB', 'GB'];
    let value = bytes;
    let unitIndex = 0;
    while (value >= 1024 && unitIndex < units.length - 1) {
        value /= 1024;
        unitIndex += 1;
    }
    return `${value < 10 && unitIndex > 0 ? value.toFixed(1) : Math.round(value)} ${units[unitIndex] ?? 'B'}`;
}

function commitList(next: UploadedFilePayload[]): void {
    if (isMultiple.value) {
        emit('update:modelValue', next);
    } else {
        emit('update:modelValue', next[0] ?? null);
    }
}

function openFilePicker(): void {
    if (isControlDisabled.value) {
        return;
    }
    fileInputRef.value?.click();
}

function validateFileClientSide(file: File): string | null {
    if (maxSizeBytes.value !== null && file.size > maxSizeBytes.value) {
        return `"${file.name}" exceeds the maximum size of ${formatBytes(maxSizeBytes.value)}.`;
    }
    return null;
}

async function uploadSingleFile(
    file: File,
    onControllerCreated?: (controller: AbortController) => void,
): Promise<UploadedFilePayload | null> {
    if (!uploadEndpoint.value) {
        uploadError.value = 'Upload endpoint is not configured.';
        return null;
    }

    const clientError = validateFileClientSide(file);
    if (clientError) {
        uploadError.value = clientError;
        return null;
    }

    const controller = new AbortController();
    onControllerCreated?.(controller);
    const pendingId = `upload-${++pendingCounter}`;
    pendingUploads.value = [
        ...pendingUploads.value,
        { id: pendingId, name: file.name, size: file.size, controller },
    ];

    try {
        const formData = new FormData();
        formData.append('file', file);
        formData.append('field', uploadFieldPath.value);
        const token = runtime?.contextToken.value;
        if (token) {
            formData.append('contextToken', token);
        }

        const result = await formFetch<UploadedFilePayload>(uploadEndpoint.value, {
            method: 'POST',
            contextToken: token,
            body: formData,
            signal: controller.signal,
        });

        return result;
    } catch (err) {
        if (isAbortError(err)) {
            return null;
        }
        uploadError.value =
            err instanceof Error ? err.message : `Failed to upload "${file.name}".`;
        return null;
    } finally {
        if (activeSingleUploadController === controller) {
            activeSingleUploadController = null;
        }
        pendingUploads.value = pendingUploads.value.filter((item) => item.id !== pendingId);
    }
}

async function processFiles(fileList: FileList | File[]): Promise<void> {
    if (isControlDisabled.value) {
        return;
    }
    const incoming = Array.from(fileList);
    if (incoming.length === 0) {
        return;
    }

    uploadError.value = null;

    if (!isMultiple.value) {
        const firstFile = incoming[0];
        if (!firstFile) {
            return;
        }
        activeSingleUploadController?.abort();
        const seq = ++singleUploadSeq;
        const result = await uploadSingleFile(firstFile, (controller) => {
            activeSingleUploadController = controller;
        });
        if (seq !== singleUploadSeq || !result) {
            return;
        }
        const previous = items.value[0];
        commitList([result]);
        if (previous?.token && uploadEndpoint.value) {
            void deleteTempUploadBestEffort(previous.token);
        }
        return;
    }

    let selected: File[];
    if (maxFiles.value !== null) {
        const remaining = maxFiles.value - items.value.length - pendingUploads.value.length;
        if (remaining <= 0) {
            uploadError.value = `Maximum of ${maxFiles.value} files reached.`;
            return;
        }
        selected = incoming.slice(0, remaining);
        if (incoming.length > remaining) {
            uploadError.value = `Only ${remaining} additional file(s) allowed.`;
        }
    } else {
        selected = incoming;
    }

    const uploaded: UploadedFilePayload[] = [];
    for (const file of selected) {
        const res = await uploadSingleFile(file);
        if (res) {
            uploaded.push(res);
        }
    }

    if (uploaded.length === 0) {
        return;
    }

    commitList([...items.value, ...uploaded]);
}

async function deleteTempUploadBestEffort(token: string): Promise<void> {
    if (!uploadEndpoint.value || !token.startsWith('tmp_')) {
        return;
    }
    try {
        await formFetch(`${uploadEndpoint.value}/${encodeURIComponent(token)}`, {
            method: 'DELETE',
            contextToken: runtime?.contextToken.value,
        });
    } catch {
        // Best-effort cleanup; expired temp uploads are pruned server-side.
    }
}

function handleFileInputChange(event: Event): void {
    const target = event.target as HTMLInputElement;
    if (target.files) {
        void processFiles(target.files);
    }
    target.value = '';
}

function handleDragOver(event: DragEvent): void {
    if (isControlDisabled.value) {
        return;
    }
    event.preventDefault();
    isDragging.value = true;
}

function handleDragLeave(event: DragEvent): void {
    const target = event.currentTarget as HTMLElement | null;
    const related = event.relatedTarget as Node | null;
    if (!target || !related || !target.contains(related)) {
        isDragging.value = false;
    }
}

function handleDrop(event: DragEvent): void {
    event.preventDefault();
    isDragging.value = false;
    if (isControlDisabled.value) {
        return;
    }
    if (event.dataTransfer?.files?.length) {
        void processFiles(event.dataTransfer.files);
    }
}

function handlePaste(event: ClipboardEvent): void {
    if (isControlDisabled.value) {
        return;
    }
    const files = event.clipboardData?.files;
    if (files && files.length > 0) {
        event.preventDefault();
        void processFiles(files);
    }
}

function removeItem(index: number): void {
    if (isControlDisabled.value) {
        return;
    }
    const target = items.value[index];
    if (!target) {
        return;
    }
    const next = items.value.filter((_, idx) => idx !== index);
    commitList(next);
    void deleteTempUploadBestEffort(target.token);
}

function moveItem(index: number, delta: -1 | 1): void {
    if (!isMultiple.value || isControlDisabled.value) {
        return;
    }
    const targetIndex = index + delta;
    if (targetIndex < 0 || targetIndex >= items.value.length) {
        return;
    }
    const next = [...items.value];
    const current = next[index];
    const swap = next[targetIndex];
    if (!current || !swap) {
        return;
    }
    next[index] = swap;
    next[targetIndex] = current;
    commitList(next);
}

const formattedAccept = computed(() => {
    if (!accept.value) {
        return '';
    }
    return accept.value
        .split(',')
        .map((part) => part.trim())
        .filter((part) => part.length > 0)
        .join(', ');
});

const pendingAnnouncement = computed(() => {
    const count = pendingUploads.value.length;
    if (count === 0) {
        return '';
    }
    return count === 1
        ? `Uploading ${pendingUploads.value[0]?.name ?? 'file'}...`
        : `Uploading ${count} files...`;
});

const helperMetaId = computed(() => `${props.id}-meta`);

const helperMeta = computed(() => {
    const parts: string[] = [];
    if (formattedAccept.value) {
        parts.push(`Accepted: ${formattedAccept.value}`);
    }
    if (maxSizeBytes.value !== null) {
        parts.push(`Max size: ${formatBytes(maxSizeBytes.value)}`);
    }
    if (isMultiple.value && maxFiles.value !== null) {
        parts.push(`Up to ${maxFiles.value} files`);
    }
    return parts.join(' • ');
});

function mergeDescribedBy(base: string | undefined): string | undefined {
    const ids = [base, helperMeta.value ? helperMetaId.value : undefined].filter(
        (item): item is string => Boolean(item),
    );
    return ids.length > 0 ? ids.join(' ') : undefined;
}
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :disabled="disabled"
        :readonly="readonly"
        :required="required"
        :loading="isBusy"
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired }">
            <div class="space-y-2.5">
                <div
                    :class="
                        cn(
                            'border-fb-border bg-fb-surface-muted/30 flex flex-col items-center justify-center gap-2 rounded-[var(--radius-fb-card)] border-2 border-dashed px-4 py-6 text-center transition-colors motion-safe:duration-150',
                            isDragging && 'border-fb-primary bg-fb-primary/5',
                            invalid && 'border-fb-danger',
                            isControlDisabled && 'cursor-not-allowed opacity-60',
                            'focus-within:ring-fb-ring focus-within:ring-2',
                        )
                    "
                    @dragenter.prevent="handleDragOver"
                    @dragover="handleDragOver"
                    @dragleave="handleDragLeave"
                    @drop="handleDrop"
                    @paste="handlePaste"
                >
                    <input
                        :id="id"
                        ref="fileInput"
                        type="file"
                        tabindex="-1"
                        class="sr-only"
                        :name="field.path"
                        :accept="accept"
                        :multiple="isMultiple"
                        :disabled="isControlDisabled"
                        :required="required && items.length === 0"
                        :aria-describedby="mergeDescribedBy(describedBy)"
                        :aria-invalid="invalid"
                        :aria-required="ariaRequired"
                        @change="handleFileInputChange"
                    />

                    <span class="sr-only" aria-live="polite">
                        {{ pendingAnnouncement }}
                    </span>

                    <svg
                        aria-hidden="true"
                        class="text-fb-muted size-6"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="1.75"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    >
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
                        <polyline points="17 8 12 3 7 8" />
                        <line x1="12" x2="12" y1="3" y2="15" />
                    </svg>

                    <div class="space-y-1">
                        <p class="text-fb-foreground text-sm">
                            Drop {{ isMultiple ? 'files' : 'a file' }} here, paste, or
                            <button
                                type="button"
                                :disabled="isControlDisabled"
                                :aria-label="
                                    isMultiple
                                        ? `Browse files for ${field.label}`
                                        : `Browse file for ${field.label}`
                                "
                                :aria-describedby="mergeDescribedBy(describedBy)"
                                :aria-invalid="invalid"
                                data-slot="field-input"
                                class="fb-touch-target text-fb-primary focus-visible:ring-fb-ring rounded-sm font-medium underline-offset-4 hover:underline disabled:cursor-not-allowed focus-visible:outline-none focus-visible:ring-2"
                                @click="openFilePicker"
                                @blur="emit('blur', $event)"
                                @focus="emit('focus', $event)"
                            >
                                browse
                            </button>
                        </p>
                        <p v-if="helperMeta" :id="helperMetaId" class="text-fb-muted text-xs">
                            {{ helperMeta }}
                        </p>
                    </div>
                </div>

                <div
                    v-if="uploadError"
                    role="alert"
                    class="border-fb-danger/30 bg-fb-danger/5 text-fb-danger rounded-[var(--radius-fb-input)] border px-3 py-2 text-start text-xs"
                >
                    {{ uploadError }}
                </div>

                <ul v-if="pendingUploads.length > 0" class="space-y-1.5">
                    <li
                        v-for="pending in pendingUploads"
                        :key="pending.id"
                        class="border-fb-border bg-fb-surface-muted/40 flex items-center gap-2.5 rounded-[var(--radius-fb-input)] border px-3 py-2 text-sm"
                    >
                        <svg
                            aria-hidden="true"
                            class="text-fb-primary size-4 shrink-0 motion-safe:animate-spin"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                        >
                            <path d="M21 12a9 9 0 1 1-6.219-8.56" />
                        </svg>
                        <span class="min-w-0 flex-1 truncate text-start">{{ pending.name }}</span>
                        <span class="text-fb-muted shrink-0 text-xs tabular-nums">
                            Uploading ({{ formatBytes(pending.size) }})
                        </span>
                    </li>
                </ul>

                <ul v-if="items.length > 0" class="space-y-1.5">
                    <li
                        v-for="(item, idx) in items"
                        :key="item.token"
                        class="border-fb-border bg-fb-surface flex items-center gap-2.5 rounded-[var(--radius-fb-input)] border px-3 py-2 text-sm"
                    >
                        <svg
                            aria-hidden="true"
                            class="text-fb-muted size-4 shrink-0"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        >
                            <path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z" />
                            <polyline points="14 2 14 8 20 8" />
                        </svg>

                        <div class="min-w-0 flex-1 text-start">
                            <p class="text-fb-foreground truncate font-medium">{{ item.name }}</p>
                            <p class="text-fb-muted text-xs tabular-nums">
                                {{ formatBytes(item.size) }}
                            </p>
                        </div>

                        <div v-if="!isControlDisabled" class="flex shrink-0 items-center gap-1">
                            <button
                                v-if="isMultiple && items.length > 1"
                                type="button"
                                :disabled="idx === 0"
                                :aria-label="`Move ${item.name} up`"
                                class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-[var(--radius-fb-input)] p-1 disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2"
                                @click="moveItem(idx, -1)"
                            >
                                <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="m18 15-6-6-6 6" />
                                </svg>
                            </button>
                            <button
                                v-if="isMultiple && items.length > 1"
                                type="button"
                                :disabled="idx === items.length - 1"
                                :aria-label="`Move ${item.name} down`"
                                class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-[var(--radius-fb-input)] p-1 disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2"
                                @click="moveItem(idx, 1)"
                            >
                                <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="m6 9 6 6 6-6" />
                                </svg>
                            </button>
                            <button
                                type="button"
                                :aria-label="`Remove ${item.name}`"
                                class="fb-touch-target text-fb-muted hover:text-fb-danger focus-visible:ring-fb-danger inline-flex items-center justify-center rounded-[var(--radius-fb-input)] p-1 focus-visible:outline-none focus-visible:ring-2"
                                @click="removeItem(idx)"
                            >
                                <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M3 6h18" />
                                    <path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6" />
                                    <path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2" />
                                </svg>
                            </button>
                        </div>
                    </li>
                </ul>
            </div>
        </template>
    </FieldWrapper>
</template>

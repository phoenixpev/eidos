<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, useTemplateRef } from 'vue';
import { useFormBuilderRegistry, useOptionalFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import { formFetch, isAbortError } from '../../engine/http';
import type { FieldComponentProps, UploadedFilePayload } from '../../types';
import FieldWrapper from './shared/FieldWrapper.vue';

type UploadModelValue = UploadedFilePayload | UploadedFilePayload[] | null;

interface PendingImage {
    id: string;
    name: string;
    size: number;
    previewObjectUrl: string;
    controller: AbortController;
}

const ALLOWED_PREVIEW_MIMES = new Set([
    'image/png',
    'image/jpeg',
    'image/webp',
    'image/gif',
    'image/avif',
]);

const SAFE_PREVIEW_URL_RE = /^(?:https?:\/\/|\/(?![/\\])|blob:|data:image\/(?:png|jpeg|webp|gif|avif);base64,)/i;
const DEFAULT_ASPECT_RATIO_TOLERANCE = 0.02;

function normalizeMime(mime: string): string {
    return mime.split(';', 1)[0]?.trim().toLowerCase() ?? '';
}

const props = defineProps<FieldComponentProps<UploadModelValue>>();

const emit = defineEmits<{
    'update:modelValue': [value: UploadModelValue];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const registry = useFormBuilderRegistry();
const fileInputRef = useTemplateRef<HTMLInputElement>('fileInput');

const cropModalComponent = computed(() => registry.resolveComponent('image-crop-modal') ?? null);
const cropModalOpen = shallowRef(false);
const pendingCropFile = shallowRef<File | null>(null);

const isDragging = shallowRef(false);
const uploadError = shallowRef<string | null>(null);
const pendingUploads = ref<PendingImage[]>([]);
let pendingCounter = 0;
let singleUploadSeq = 0;
let multiUploadSeq = 0;
let isUnmounted = false;
let activeSingleUploadController: AbortController | null = null;
let activeProbeCleanup: (() => void) | null = null;
let pendingCropResolve: ((file: File | null) => void) | null = null;

function settlePendingCrop(result: File | null): void {
    const resolve = pendingCropResolve;
    pendingCropResolve = null;
    cropModalOpen.value = false;
    pendingCropFile.value = null;
    resolve?.(result);
}

function cancelPendingCrop(): void {
    settlePendingCrop(null);
}

function requestCrop(file: File): Promise<File | null> {
    cancelPendingCrop();
    return new Promise<File | null>((resolve) => {
        pendingCropResolve = resolve;
        pendingCropFile.value = file;
        cropModalOpen.value = true;
    });
}

function handleCropConfirm(croppedFile: File): void {
    settlePendingCrop(croppedFile);
}

function handleCropCancel(): void {
    settlePendingCrop(null);
}

function handleCropOpenChange(nextOpen: boolean): void {
    if (!nextOpen) {
        settlePendingCrop(null);
    }
}

onBeforeUnmount(() => {
    isUnmounted = true;
    singleUploadSeq += 1;
    multiUploadSeq += 1;
    activeProbeCleanup?.();
    activeProbeCleanup = null;
    cancelPendingCrop();
    activeSingleUploadController = null;
    for (const item of pendingUploads.value) {
        item.controller.abort();
        if (item.previewObjectUrl) {
            URL.revokeObjectURL(item.previewObjectUrl);
        }
    }
    pendingUploads.value = [];
});

const isMultiple = computed(() => props.field.props.multiple === true);
const avatarMode = computed(() => !isMultiple.value && props.field.props.avatarMode === true);
const targetAspectRatio = computed<number | null>(() => {
    const raw = props.field.props.aspectRatio;
    return typeof raw === 'number' && Number.isFinite(raw) && raw > 0 ? raw : null;
});
const aspectRatioLabel = computed<string | null>(() => {
    const raw = props.field.props.aspectRatioLabel;
    return typeof raw === 'string' && raw.trim().length > 0 ? raw.trim() : null;
});
const aspectRatioTolerance = computed<number>(() => {
    const raw = props.field.props.aspectRatioTolerance;
    return typeof raw === 'number' && Number.isFinite(raw) && raw >= 0
        ? raw
        : DEFAULT_ASPECT_RATIO_TOLERANCE;
});
const cropperEnabled = computed<boolean>(() => props.field.props.cropper === true);
const shouldUseCropper = computed<boolean>(
    () => cropperEnabled.value && cropModalComponent.value !== null,
);
const accept = computed(() => {
    const raw = props.field.props.accept;
    if (Array.isArray(raw)) {
        return raw.filter((item): item is string => typeof item === 'string').join(',');
    }
    return typeof raw === 'string' && raw.length > 0 ? raw : 'image/*';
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

const minDimensionsLabel = computed<string | null>(() => {
    const raw = props.field.props.minDimensions;
    if (raw && typeof raw === 'object') {
        const rec = raw as Record<string, unknown>;
        const w = typeof rec.width === 'number' ? rec.width : null;
        const h = typeof rec.height === 'number' ? rec.height : null;
        if (w !== null && h !== null) {
            return `Min ${w}×${h}px`;
        }
        if (w !== null) {
            return `Min width ${w}px`;
        }
        if (h !== null) {
            return `Min height ${h}px`;
        }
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

function safePreviewUrl(item: UploadedFilePayload): string | null {
    if (!ALLOWED_PREVIEW_MIMES.has(normalizeMime(item.mime))) {
        return null;
    }
    const candidate = item.previewUrl?.trim();
    if (!candidate || candidate.includes('\\') || !SAFE_PREVIEW_URL_RE.test(candidate)) {
        return null;
    }
    return candidate;
}

const avatarPreviewUrl = computed<string | null>(() => {
    const first = items.value[0];
    return first ? safePreviewUrl(first) : null;
});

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

async function uploadSingleFile(
    file: File,
    onControllerCreated?: (controller: AbortController) => void,
): Promise<UploadedFilePayload | null> {
    if (!uploadEndpoint.value) {
        uploadError.value = 'Upload endpoint is not configured.';
        return null;
    }
    if (maxSizeBytes.value !== null && file.size > maxSizeBytes.value) {
        uploadError.value = `"${file.name}" exceeds the maximum size of ${formatBytes(maxSizeBytes.value)}.`;
        return null;
    }

    const controller = new AbortController();
    onControllerCreated?.(controller);
    const pendingId = `image-${++pendingCounter}`;
    const previewObjectUrl = ALLOWED_PREVIEW_MIMES.has(normalizeMime(file.type))
        ? URL.createObjectURL(file)
        : '';

    pendingUploads.value = [
        ...pendingUploads.value,
        { id: pendingId, name: file.name, size: file.size, previewObjectUrl, controller },
    ];

    try {
        const formData = new FormData();
        formData.append('file', file);
        formData.append('field', uploadFieldPath.value);
        const token = runtime?.contextToken.value;
        if (token) {
            formData.append('contextToken', token);
        }

        return await formFetch<UploadedFilePayload>(uploadEndpoint.value, {
            method: 'POST',
            contextToken: token,
            body: formData,
            signal: controller.signal,
        });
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
        if (previewObjectUrl) {
            URL.revokeObjectURL(previewObjectUrl);
        }
        pendingUploads.value = pendingUploads.value.filter((item) => item.id !== pendingId);
    }
}

function needsCropForAspectRatio(
    file: File,
    targetRatio: number,
    tolerance: number,
): Promise<boolean> {
    if (
        isUnmounted ||
        !ALLOWED_PREVIEW_MIMES.has(normalizeMime(file.type)) ||
        typeof URL === 'undefined' ||
        typeof URL.createObjectURL !== 'function' ||
        typeof Image === 'undefined'
    ) {
        return Promise.resolve(false);
    }

    let objectUrl: string;
    try {
        objectUrl = URL.createObjectURL(file);
    } catch {
        return Promise.resolve(false);
    }

    return new Promise<boolean>((resolve) => {
        const img = new Image();
        let settled = false;

        const finish = (needsCrop: boolean): void => {
            if (settled) {
                return;
            }
            settled = true;
            img.onload = null;
            img.onerror = null;
            if (activeProbeCleanup === cleanup) {
                activeProbeCleanup = null;
            }
            URL.revokeObjectURL(objectUrl);
            resolve(needsCrop);
        };

        const cleanup = (): void => finish(false);
        activeProbeCleanup = cleanup;

        img.onload = () => {
            if (img.naturalWidth <= 0 || img.naturalHeight <= 0) {
                finish(false);
                return;
            }
            const naturalRatio = img.naturalWidth / img.naturalHeight;
            const relativeDiff = Math.abs(naturalRatio - targetRatio) / targetRatio;
            finish(relativeDiff > tolerance);
        };

        img.onerror = () => finish(false);
        img.src = objectUrl;
    });
}

async function resolveFileForUpload(file: File, isStale: () => boolean): Promise<File | null> {
    if (!shouldUseCropper.value) {
        return file;
    }

    if (targetAspectRatio.value === null) {
        if (!ALLOWED_PREVIEW_MIMES.has(normalizeMime(file.type))) {
            return file;
        }
        const cropped = await requestCrop(file);
        if (isStale() || !cropped) {
            return null;
        }
        return cropped;
    }

    const needsCrop = await needsCropForAspectRatio(
        file,
        targetAspectRatio.value,
        aspectRatioTolerance.value,
    );
    if (isStale()) {
        return null;
    }
    if (!needsCrop) {
        return file;
    }

    const cropped = await requestCrop(file);
    if (isStale() || !cropped) {
        return null;
    }
    return cropped;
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
        activeProbeCleanup?.();
        activeProbeCleanup = null;
        cancelPendingCrop();
        const seq = ++singleUploadSeq;
        const isStale = (): boolean => isUnmounted || seq !== singleUploadSeq;
        const fileToUpload = await resolveFileForUpload(firstFile, isStale);
        if (!fileToUpload || isStale()) {
            return;
        }
        const result = await uploadSingleFile(fileToUpload, (controller) => {
            activeSingleUploadController = controller;
        });
        if (!result) {
            return;
        }
        if (isUnmounted || isStale()) {
            void deleteTempUploadBestEffort(result.token);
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
            uploadError.value = `Maximum of ${maxFiles.value} images reached.`;
            return;
        }
        selected = incoming.slice(0, remaining);
        if (incoming.length > remaining) {
            uploadError.value = `Only ${remaining} additional image(s) allowed.`;
        }
    } else {
        selected = incoming;
    }

    activeProbeCleanup?.();
    activeProbeCleanup = null;
    cancelPendingCrop();
    const seq = ++multiUploadSeq;
    const isStale = (): boolean => isUnmounted || seq !== multiUploadSeq;
    for (const file of selected) {
        if (isStale()) {
            return;
        }
        if (maxFiles.value !== null && items.value.length >= maxFiles.value) {
            uploadError.value = `Maximum of ${maxFiles.value} images reached.`;
            return;
        }
        const fileToUpload = await resolveFileForUpload(file, isStale);
        if (isStale()) {
            return;
        }
        if (!fileToUpload) {
            continue;
        }
        const res = await uploadSingleFile(fileToUpload);
        if (!res) {
            continue;
        }
        if (isUnmounted || isStale()) {
            void deleteTempUploadBestEffort(res.token);
            return;
        }
        if (maxFiles.value !== null && items.value.length >= maxFiles.value) {
            void deleteTempUploadBestEffort(res.token);
            uploadError.value = `Maximum of ${maxFiles.value} images reached.`;
            return;
        }
        commitList([...items.value, res]);
        await nextTick();
    }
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
    commitList(items.value.filter((_, idx) => idx !== index));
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

const pendingAnnouncement = computed(() => {
    const count = pendingUploads.value.length;
    if (count === 0) {
        return '';
    }
    return count === 1
        ? `Uploading ${pendingUploads.value[0]?.name ?? 'image'}...`
        : `Uploading ${count} images...`;
});

const helperMetaId = computed(() => `${props.id}-meta`);

const helperMeta = computed(() => {
    const parts: string[] = [];
    if (minDimensionsLabel.value) {
        parts.push(minDimensionsLabel.value);
    }
    if (maxSizeBytes.value !== null) {
        parts.push(`Max ${formatBytes(maxSizeBytes.value)}`);
    }
    if (isMultiple.value && maxFiles.value !== null) {
        parts.push(`Up to ${maxFiles.value} images`);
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
            <div class="space-y-3">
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

                <!-- Avatar mode -->
                <div
                    v-if="avatarMode"
                    :class="
                        cn(
                            'flex items-center gap-4',
                            isControlDisabled && 'opacity-60',
                        )
                    "
                    @dragenter.prevent="handleDragOver"
                    @dragover="handleDragOver"
                    @dragleave="handleDragLeave"
                    @drop="handleDrop"
                    @paste="handlePaste"
                >
                    <button
                        type="button"
                        :disabled="isControlDisabled"
                        :aria-label="
                            items.length > 0
                                ? `Replace ${field.label}`
                                : `Upload ${field.label}`
                        "
                        :aria-describedby="mergeDescribedBy(describedBy)"
                        :aria-invalid="invalid"
                        data-slot="field-input"
                        :class="
                            cn(
                                'border-fb-border bg-fb-surface-muted focus-visible:ring-fb-ring relative flex size-20 shrink-0 items-center justify-center overflow-hidden rounded-full border-2 border-dashed transition-colors motion-safe:duration-150 disabled:cursor-not-allowed focus-visible:outline-none focus-visible:ring-2',
                                isDragging && 'border-fb-primary bg-fb-primary/5',
                                invalid && 'border-fb-danger',
                            )
                        "
                        @click="openFilePicker"
                        @blur="emit('blur', $event)"
                        @focus="emit('focus', $event)"
                    >
                        <img
                            v-if="avatarPreviewUrl && items[0]"
                            :src="avatarPreviewUrl"
                            alt=""
                            class="size-full object-cover"
                        />
                        <svg
                            v-else-if="isBusy"
                            aria-hidden="true"
                            class="text-fb-primary size-6 motion-safe:animate-spin"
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
                            aria-hidden="true"
                            class="text-fb-muted size-7"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.75"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        >
                            <rect width="18" height="18" x="3" y="3" rx="2" ry="2" />
                            <circle cx="9" cy="9" r="2" />
                            <path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21" />
                        </svg>
                    </button>

                    <div class="space-y-1.5 text-start">
                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                :disabled="isControlDisabled"
                                :aria-label="
                                    items.length > 0
                                        ? `Change photo for ${field.label}`
                                        : `Upload photo for ${field.label}`
                                "
                                :aria-describedby="mergeDescribedBy(describedBy)"
                                :aria-invalid="invalid"
                                class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex items-center rounded-[var(--radius-fb-input)] border px-3 py-1.5 text-xs font-medium disabled:cursor-not-allowed focus-visible:outline-none focus-visible:ring-2"
                                @click="openFilePicker"
                                @blur="emit('blur', $event)"
                                @focus="emit('focus', $event)"
                            >
                                {{ items.length > 0 ? 'Change photo' : 'Upload photo' }}
                            </button>
                            <button
                                v-if="items.length > 0 && !isControlDisabled"
                                type="button"
                                class="fb-touch-target text-fb-danger hover:bg-fb-danger/10 focus-visible:ring-fb-danger inline-flex items-center rounded-[var(--radius-fb-input)] px-2.5 py-1.5 text-xs font-medium focus-visible:outline-none focus-visible:ring-2"
                                @click="removeItem(0)"
                            >
                                Remove
                            </button>
                        </div>
                        <p v-if="helperMeta" :id="helperMetaId" class="text-fb-muted text-xs">
                            {{ helperMeta }}
                        </p>
                    </div>
                </div>

                <!-- Standard dropzone + thumbnail grid -->
                <template v-else>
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
                            <rect width="18" height="18" x="3" y="3" rx="2" ry="2" />
                            <circle cx="9" cy="9" r="2" />
                            <path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21" />
                        </svg>

                        <div class="space-y-1">
                            <p class="text-fb-foreground text-sm">
                                Drop {{ isMultiple ? 'images' : 'an image' }} here, paste, or
                                <button
                                    type="button"
                                    :disabled="isControlDisabled"
                                    :aria-label="
                                        isMultiple
                                            ? `Browse images for ${field.label}`
                                            : `Browse image for ${field.label}`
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
                        v-if="pendingUploads.length > 0 || items.length > 0"
                        class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4"
                    >
                        <div
                            v-for="pending in pendingUploads"
                            :key="pending.id"
                            class="border-fb-border bg-fb-surface-muted/40 overflow-hidden rounded-[var(--radius-fb-card)] border"
                        >
                            <div class="bg-fb-surface-muted relative aspect-square flex items-center justify-center">
                                <img
                                    v-if="pending.previewObjectUrl"
                                    :src="pending.previewObjectUrl"
                                    :alt="pending.name"
                                    class="size-full object-cover opacity-50"
                                />
                                <svg
                                    aria-hidden="true"
                                    class="text-fb-primary absolute size-6 motion-safe:animate-spin"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                >
                                    <path d="M21 12a9 9 0 1 1-6.219-8.56" />
                                </svg>
                            </div>
                            <p class="text-fb-muted truncate px-2 py-1.5 text-xs">
                                Uploading {{ pending.name }}
                            </p>
                        </div>

                        <div
                            v-for="(item, idx) in items"
                            :key="item.token"
                            class="border-fb-border bg-fb-surface flex flex-col overflow-hidden rounded-[var(--radius-fb-card)] border"
                        >
                            <div class="bg-fb-surface-muted relative aspect-square flex items-center justify-center">
                                <img
                                    v-if="safePreviewUrl(item)"
                                    :src="safePreviewUrl(item) ?? ''"
                                    :alt="item.name"
                                    class="size-full object-cover"
                                    loading="lazy"
                                />
                                <span
                                    v-else
                                    class="text-fb-muted px-2 text-center text-xs"
                                >
                                    No preview
                                </span>
                            </div>

                            <div class="flex flex-col gap-1 p-2 text-start">
                                <p class="text-fb-foreground truncate text-xs font-medium">
                                    {{ item.name }}
                                </p>
                                <p class="text-fb-muted text-[11px] tabular-nums">
                                    {{ formatBytes(item.size) }}
                                    <span v-if="item.width && item.height">
                                        ({{ item.width }}×{{ item.height }})
                                    </span>
                                </p>
                                <div v-if="!isControlDisabled" class="flex items-center justify-between gap-1 pt-0.5">
                                    <div v-if="isMultiple && items.length > 1" class="flex items-center gap-0.5">
                                        <button
                                            type="button"
                                            :disabled="idx === 0"
                                            :aria-label="`Move ${item.name} earlier`"
                                            class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-sm p-1 disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2"
                                            @click="moveItem(idx, -1)"
                                        >
                                            <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="m15 18-6-6 6-6" />
                                            </svg>
                                        </button>
                                        <button
                                            type="button"
                                            :disabled="idx === items.length - 1"
                                            :aria-label="`Move ${item.name} later`"
                                            class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-sm p-1 disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2"
                                            @click="moveItem(idx, 1)"
                                        >
                                            <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="m9 18 6-6-6-6" />
                                            </svg>
                                        </button>
                                    </div>
                                    <button
                                        type="button"
                                        :aria-label="`Remove ${item.name}`"
                                        class="fb-touch-target text-fb-muted hover:text-fb-danger focus-visible:ring-fb-danger ms-auto inline-flex items-center justify-center rounded-sm p-1 focus-visible:outline-none focus-visible:ring-2"
                                        @click="removeItem(idx)"
                                    >
                                        <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M3 6h18" />
                                            <path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6" />
                                            <path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2" />
                                        </svg>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </template>

                <div
                    v-if="uploadError"
                    role="alert"
                    class="border-fb-danger/30 bg-fb-danger/5 text-fb-danger rounded-[var(--radius-fb-input)] border px-3 py-2 text-start text-xs"
                >
                    {{ uploadError }}
                </div>

                <component
                    :is="cropModalComponent"
                    v-if="cropModalComponent"
                    :open="cropModalOpen"
                    :file="pendingCropFile"
                    :aspect-ratio="targetAspectRatio"
                    :aspect-ratio-label="aspectRatioLabel"
                    :aspect-ratio-tolerance="aspectRatioTolerance"
                    @update:open="handleCropOpenChange"
                    @crop="handleCropConfirm"
                    @cancel="handleCropCancel"
                />
            </div>
        </template>
    </FieldWrapper>
</template>

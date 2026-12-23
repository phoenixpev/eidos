<script lang="ts">
import type { FieldSchema } from '../../types/schema';
import type { CameraCaptureConfig } from './useMediaCapture';

export interface CameraCaptureComponentProps {
    field?: FieldSchema;
    id?: string;
    errors?: string[];
    readonly?: boolean;
    required?: boolean;
    loading?: boolean;
    fieldPath?: string;
    label?: string;
    capture?: CameraCaptureConfig;
    active?: boolean;
    disabled?: boolean;
    maxFileSize?: number;
    accept?: readonly string[];
    modelValue?: string | string[] | null;
    uploadFile?: (file: File) => Promise<string | null>;
}
</script>

<script setup lang="ts">
import {
    computed,
    defineComponent,
    h,
    nextTick,
    onBeforeUnmount,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
} from 'vue';
import FormClientOnly from '../../components/core/FormClientOnly.vue';
import FieldWrapper from '../../components/fields/shared/FieldWrapper.vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import { formFetch, isAbortError } from '../../engine/http';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import {
    useMediaCapture,
    type CaptureState,
} from './useMediaCapture';
import { buildCaptureFilename } from './useMediaRecorder';

const FOCUSABLE_INTERACTIVE_STATES = new Set<CaptureState>([
    'idle',
    'explaining',
    'ready',
    'recording',
    'captured',
    'denied',
    'unavailable',
    'fallback',
]);

const props = withDefaults(defineProps<CameraCaptureComponentProps>(), {
    field: undefined,
    id: undefined,
    errors: () => [],
    readonly: false,
    required: false,
    loading: false,
    fieldPath: undefined,
    label: undefined,
    capture: undefined,
    active: true,
    disabled: false,
    maxFileSize: undefined,
    accept: undefined,
    modelValue: null,
    uploadFile: undefined,
});

const emit = defineEmits<{
    'update:modelValue': [value: string | string[] | null];
    capture: [file: File];
    'capture-state': [payload: { field: string; state: CaptureState }];
    'capture-error': [payload: { field: string; name: string }];
}>();

const runtime = useOptionalFormRuntime();
const generatedId = useId();
const fallbackInputId = useId();
const galleryInputId = useId();
const captureRootRef = useTemplateRef<HTMLElement>('captureRootEl');
const videoRef = useTemplateRef<HTMLVideoElement>('videoEl');
const fallbackInputRef = useTemplateRef<HTMLInputElement>('fallbackInputEl');
const galleryInputRef = useTemplateRef<HTMLInputElement>('galleryInputEl');

const effectiveId = computed<string>(() => props.id || generatedId);
const effectiveFieldPath = computed<string>(() => {
    if (typeof props.fieldPath === 'string' && props.fieldPath.length > 0) {
        return props.fieldPath;
    }
    const fromProps = props.field?.props.uploadFieldPath;
    if (typeof fromProps === 'string' && fromProps.length > 0) {
        return fromProps;
    }
    return props.field?.path ?? '';
});
const effectiveLabel = computed<string>(() => props.label ?? props.field?.label ?? 'Camera');
const effectiveDisabled = computed<boolean>(() => props.disabled || props.readonly);
const effectiveCapture = computed<CameraCaptureConfig>(() => {
    if (props.capture) {
        return props.capture;
    }
    const raw = props.field?.props.capture;
    return raw && typeof raw === 'object' && !Array.isArray(raw)
        ? (raw as CameraCaptureConfig)
        : {};
});
const effectiveAccept = computed<readonly string[]>(() => {
    if (props.accept && props.accept.length > 0) {
        return props.accept;
    }
    const raw = props.field?.props.accept;
    if (Array.isArray(raw)) {
        return raw.filter((item): item is string => typeof item === 'string' && item.trim().length > 0);
    }
    if (typeof raw === 'string' && raw.trim().length > 0) {
        return raw.split(',').map((item) => item.trim()).filter(Boolean);
    }
    return [];
});
const effectiveMaxFileSize = computed<number | undefined>(() => {
    if (props.maxFileSize !== undefined) {
        return props.maxFileSize;
    }
    const bytes = props.field?.props.maxSizeBytes;
    if (typeof bytes === 'number' && Number.isFinite(bytes) && bytes > 0) {
        return bytes;
    }
    const kb =
        props.field?.props.maxFileSize ??
        props.field?.props.maxSizeKb ??
        props.field?.props.maxSize;
    if (typeof kb === 'number' && Number.isFinite(kb) && kb > 0) {
        return kb * 1024;
    }
    return undefined;
});
const uploadEndpoint = computed<string>(() => {
    const explicit = props.field?.props.uploadEndpoint ?? props.field?.props.endpoint;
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

const OptionalFieldWrapper = defineComponent({
    name: 'OptionalFieldWrapper',
    setup(_wrapperProps, { slots }) {
        return () =>
            props.field
                ? h(
                      FieldWrapper,
                      {
                          field: props.field,
                          id: effectiveId.value,
                          errors: props.errors,
                          disabled: props.disabled,
                          readonly: props.readonly,
                          required: props.required,
                          loading: props.loading,
                          useFieldset: true,
                      },
                      {
                          default: (slotProps: { describedBy: string | undefined }) =>
                              slots.default?.(slotProps),
                      },
                  )
                : slots.default?.({ describedBy: undefined });
    },
});

const capturedBlob = shallowRef<Blob | null>(null);
const capturedMime = shallowRef<string>('image/jpeg');
const previewUrl = shallowRef<string | null>(null);
const actionError = shallowRef<string | null>(null);
const localAnnouncement = shallowRef<string>('');
const shotsCount = shallowRef<number>(0);

let isUnmounted = false;
let uploadAbortController: AbortController | null = null;

const outputFormat = computed<string>(() => {
    const raw = effectiveCapture.value.outputFormat;
    if (raw === 'image/webp' || raw === 'image/png' || raw === 'image/jpeg') {
        return raw;
    }
    return 'image/jpeg';
});

const quality = computed<number>(() => {
    const raw = effectiveCapture.value.quality;
    return typeof raw === 'number' && Number.isFinite(raw) && raw > 0 && raw <= 1 ? raw : 0.9;
});

const maxShots = computed<number>(() =>
    typeof effectiveCapture.value.maxShots === 'number' && effectiveCapture.value.maxShots > 1
        ? Math.floor(effectiveCapture.value.maxShots)
        : 1,
);

const isMultiple = computed<boolean>(() => maxShots.value > 1);

const allowFileFallback = computed<boolean>(() => effectiveCapture.value.allowFileFallback !== false);

const allowGalleryUpload = computed<boolean>(() => effectiveCapture.value.allowGalleryUpload === true);

const fallbackAccept = computed<string>(() => {
    if (effectiveAccept.value.length > 0) {
        return effectiveAccept.value.join(',');
    }
    return 'image/*';
});

const liveAnnouncement = computed<string>(
    () => localAnnouncement.value || media.announcement.value,
);

const media = useMediaCapture({
    kind: 'camera',
    facingMode: effectiveCapture.value.facingMode ?? 'environment',
    idealResolution: effectiveCapture.value.idealResolution ?? null,
    includeAudio: false,
    allowFileFallback: allowFileFallback.value,
    active: () => props.active && !effectiveDisabled.value,
    onStateChange: (nextState) => {
        emit('capture-state', { field: effectiveFieldPath.value, state: nextState });
        runtime?.emitEvent?.('capture-state', {
            path: effectiveFieldPath.value,
            state: nextState,
        });
    },
    onError: (errorName) => {
        emit('capture-error', { field: effectiveFieldPath.value, name: errorName });
        runtime?.emitEvent?.('capture-error', {
            path: effectiveFieldPath.value,
            error: errorName,
            code: errorName,
        });
    },
});

const shouldMirrorPreview = computed<boolean>(() => {
    if (effectiveCapture.value.mirrorPreview !== undefined && effectiveCapture.value.mirrorPreview !== null) {
        return effectiveCapture.value.mirrorPreview;
    }
    return media.activeFacingMode.value === 'user';
});

const showFallbackInput = computed<boolean>(
    () =>
        allowFileFallback.value &&
        (media.state.value === 'fallback' ||
            media.state.value === 'denied' ||
            media.state.value === 'unavailable'),
);

const canCaptureMore = computed<boolean>(() => shotsCount.value < maxShots.value);

watch(
    () => media.state.value,
    (next, prev) => {
        if (prev === undefined || !FOCUSABLE_INTERACTIVE_STATES.has(next)) {
            return;
        }
        void nextTick(() => {
            if (isUnmounted || !captureRootRef.value) {
                return;
            }
            const activeEl = typeof document !== 'undefined' ? document.activeElement : null;
            if (
                activeEl &&
                activeEl !== document.body &&
                !captureRootRef.value.contains(activeEl)
            ) {
                return;
            }
            const target =
                next === 'fallback'
                    ? captureRootRef.value.querySelector<HTMLElement>(
                          'input[type="file"]:not([hidden]):not([disabled]), button:not([disabled])',
                      )
                    : captureRootRef.value.querySelector<HTMLElement>(
                          '[data-state-primary]:not([disabled]), button:not([disabled]), input[type="file"]:not([hidden]):not([disabled])',
                      );
            target?.focus();
        });
    },
);

watch(
    [() => media.stream.value, videoRef],
    ([nextStream, el]) => {
        if (!el) {
            return;
        }
        if (el.srcObject !== nextStream) {
            el.srcObject = nextStream;
        }
    },
    { flush: 'post' },
);

watch(
    effectiveDisabled,
    (disabled) => {
        if (disabled) {
            media.stop();
        }
    },
);

function revokePreviewUrl(): void {
    if (previewUrl.value !== null && typeof URL !== 'undefined' && typeof URL.revokeObjectURL === 'function') {
        URL.revokeObjectURL(previewUrl.value);
    }
    previewUrl.value = null;
}

function setCapturedBlob(blob: Blob, mime: string): void {
    revokePreviewUrl();
    capturedBlob.value = blob;
    capturedMime.value = mime;
    if (typeof URL !== 'undefined' && typeof URL.createObjectURL === 'function') {
        previewUrl.value = URL.createObjectURL(blob);
    }
}

async function handleStartClick(): Promise<void> {
    if (effectiveDisabled.value || !canCaptureMore.value) {
        return;
    }
    actionError.value = null;
    localAnnouncement.value = '';
    await media.startFlow();
}

async function handleContinuePermission(): Promise<void> {
    if (effectiveDisabled.value) {
        return;
    }
    actionError.value = null;
    await media.requestPermission();
}

async function handleSwitchCamera(): Promise<void> {
    if (effectiveDisabled.value) {
        return;
    }
    actionError.value = null;
    await media.switchCamera();
}

function captureViaCanvas(el: HTMLVideoElement): Promise<Blob | null> {
    const width = el.videoWidth > 0 ? el.videoWidth : 1280;
    const height = el.videoHeight > 0 ? el.videoHeight : 720;
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const ctx = canvas.getContext('2d');
    if (!ctx) {
        canvas.width = 0;
        canvas.height = 0;
        return Promise.resolve(null);
    }
    ctx.drawImage(el, 0, 0, width, height);
    return new Promise<Blob | null>((resolve) => {
        if (typeof canvas.toBlob !== 'function') {
            canvas.width = 0;
            canvas.height = 0;
            resolve(null);
            return;
        }
        canvas.toBlob(
            (blob) => {
                canvas.width = 0;
                canvas.height = 0;
                resolve(blob);
            },
            outputFormat.value,
            quality.value,
        );
    });
}

async function capturePhoto(): Promise<void> {
    if (effectiveDisabled.value || media.state.value !== 'ready' || !media.stream.value) {
        return;
    }
    actionError.value = null;
    const videoEl = videoRef.value;
    let blob: Blob | null = null;

    const videoTrack = media.stream.value.getVideoTracks()[0];
    const imageCaptureCtor = (
        globalThis as {
            ImageCapture?: new (track: MediaStreamTrack) => {
                takePhoto?: () => Promise<Blob>;
            };
        }
    ).ImageCapture;

    if (videoTrack && typeof imageCaptureCtor === 'function') {
        try {
            const ic = new imageCaptureCtor(videoTrack);
            if (typeof ic.takePhoto === 'function') {
                blob = await ic.takePhoto();
            }
        } catch {
            blob = null;
        }
    }

    if (blob === null && videoEl !== null) {
        blob = await captureViaCanvas(videoEl);
    }

    if (blob === null) {
        actionError.value = 'Unable to capture a photo. Please try again or upload a file.';
        localAnnouncement.value = actionError.value;
        return;
    }

    if (
        effectiveMaxFileSize.value !== undefined &&
        effectiveMaxFileSize.value > 0 &&
        blob.size > effectiveMaxFileSize.value
    ) {
        actionError.value = 'Captured photo exceeds the maximum allowed file size.';
        localAnnouncement.value = actionError.value;
        return;
    }

    setCapturedBlob(blob, blob.type || outputFormat.value);
    media.stop({ nextState: 'captured' });
    localAnnouncement.value = 'Photo captured. Review it or retake.';
}

async function handleRetake(): Promise<void> {
    revokePreviewUrl();
    capturedBlob.value = null;
    actionError.value = null;
    await media.requestPermission();
}

async function uploadCapturedFile(file: File): Promise<string | null> {
    if (props.uploadFile) {
        return await props.uploadFile(file);
    }
    const endpoint = uploadEndpoint.value;
    if (!endpoint) {
        return null;
    }
    uploadAbortController?.abort();
    const controller = new AbortController();
    uploadAbortController = controller;
    try {
        const contextToken = runtime?.contextToken.value ?? '';
        const formData = new FormData();
        formData.append('file', file);
        formData.append('field', effectiveFieldPath.value);
        if (contextToken) {
            formData.append('contextToken', contextToken);
        }
        const bot = runtime?.botDetection;
        const needsBotClearance =
            bot?.enabled.value === true && bot.endpointMode('uploads') === 'clearance';
        const botClearance = needsBotClearance
            ? runtime?.getBotClearance
                ? await runtime.getBotClearance('uploads')
                : bot
                  ? await bot.getClearance()
                  : null
            : runtime?.getBotClearance && !bot
              ? await runtime.getBotClearance('uploads')
              : null;
        const res = await formFetch<{ token?: string }>(endpoint, {
            method: 'POST',
            contextToken: contextToken || undefined,
            botClearance,
            body: formData,
            signal: controller.signal,
        });
        return typeof res?.token === 'string' && res.token.length > 0 ? res.token : null;
    } finally {
        if (uploadAbortController === controller) {
            uploadAbortController = null;
        }
    }
}

async function submitSelectedFile(file: File): Promise<void> {
    if (
        effectiveMaxFileSize.value !== undefined &&
        effectiveMaxFileSize.value > 0 &&
        file.size > effectiveMaxFileSize.value
    ) {
        actionError.value = 'Selected file exceeds the maximum allowed file size.';
        localAnnouncement.value = actionError.value;
        return;
    }

    actionError.value = null;
    media.setState('uploading');
    localAnnouncement.value = 'Uploading photo…';
    emit('capture', file);

    if (!props.uploadFile && !uploadEndpoint.value) {
        shotsCount.value += 1;
        revokePreviewUrl();
        capturedBlob.value = null;
        media.stop({ nextState: 'idle' });
        localAnnouncement.value = 'Photo ready.';
        return;
    }

    try {
        const token = await uploadCapturedFile(file);
        if (isUnmounted) {
            return;
        }
        if (token) {
            if (isMultiple.value) {
                const current = Array.isArray(props.modelValue)
                    ? props.modelValue
                    : typeof props.modelValue === 'string' && props.modelValue.length > 0
                      ? [props.modelValue]
                      : [];
                emit('update:modelValue', [...current, token]);
            } else {
                emit('update:modelValue', token);
            }
            shotsCount.value += 1;
        }
        revokePreviewUrl();
        capturedBlob.value = null;
        media.stop({ nextState: 'idle' });
        localAnnouncement.value = 'Photo uploaded.';
    } catch (err) {
        if (isUnmounted || isAbortError(err)) {
            return;
        }
        actionError.value =
            err instanceof Error && err.message.trim().length > 0
                ? err.message
                : 'Failed to upload photo. Please try again.';
        media.setState(capturedBlob.value ? 'captured' : 'fallback');
        localAnnouncement.value = actionError.value;
    }
}

async function handleUseCaptured(): Promise<void> {
    const blob = capturedBlob.value;
    if (!blob || effectiveDisabled.value) {
        return;
    }
    const filename = buildCaptureFilename(effectiveFieldPath.value, capturedMime.value);
    const file = new File([blob], filename, { type: capturedMime.value });
    await submitSelectedFile(file);
}

async function handleFileInputChange(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement | null;
    const selected = input?.files?.[0];
    if (!selected) {
        return;
    }
    if (input) {
        input.value = '';
    }
    await submitSelectedFile(selected);
}

function triggerFallbackPicker(): void {
    fallbackInputRef.value?.click();
}

function triggerGalleryPicker(): void {
    galleryInputRef.value?.click();
}

onBeforeUnmount(() => {
    isUnmounted = true;
    uploadAbortController?.abort();
    uploadAbortController = null;
    revokePreviewUrl();
    media.dispose();
});
</script>

<template>
    <OptionalFieldWrapper>
        <template #default="{ describedBy }">
            <FormClientOnly :loading-label="`Loading ${effectiveLabel} capture…`">
                <div
                    ref="captureRootEl"
                    data-slot="camera-capture"
                    :data-state="media.state.value"
                    :aria-describedby="describedBy"
                    class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-4 text-fb-foreground"
                >
                    <div
                        v-if="!props.field || isMultiple"
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <p v-if="!props.field" class="text-sm font-medium text-fb-foreground">
                            {{ effectiveLabel }}
                        </p>
                        <span
                            v-if="isMultiple"
                            class="rounded-[var(--radius-fb-input)] bg-fb-surface-muted px-2 py-0.5 text-xs text-fb-muted tabular-nums"
                        >
                            {{ shotsCount }} / {{ maxShots }}
                        </span>
                    </div>

            <div class="sr-only" role="status" aria-live="polite" aria-atomic="true">
                {{ liveAnnouncement }}
            </div>

            <div
                v-if="media.errorMessage.value"
                role="alert"
                class="rounded-[var(--radius-fb-input)] border border-fb-warning/40 bg-fb-warning/10 px-3 py-2 text-sm text-fb-foreground"
            >
                {{ media.errorMessage.value }}
            </div>

            <div
                v-if="actionError"
                role="alert"
                class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/10 px-3 py-2 text-sm text-fb-danger"
            >
                {{ actionError }}
            </div>

            <div v-if="media.state.value === 'idle'" class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    data-state-primary
                    :disabled="effectiveDisabled || !canCaptureMore"
                    :class="
                        cn(
                            'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50',
                            ACTION_VARIANT_CLASSES.primary,
                        )
                    "
                    @click="handleStartClick"
                >
                    Start camera
                </button>
                <button
                    v-if="allowGalleryUpload || allowFileFallback"
                    type="button"
                    :disabled="effectiveDisabled || !canCaptureMore"
                    :class="
                        cn(
                            'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50',
                            ACTION_VARIANT_CLASSES.outline,
                        )
                    "
                    @click="allowGalleryUpload ? triggerGalleryPicker() : triggerFallbackPicker()"
                >
                    {{ allowGalleryUpload ? 'Choose from device' : 'Upload a file instead' }}
                </button>
            </div>

            <div
                v-else-if="media.state.value === 'explaining'"
                class="space-y-3 rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted p-4"
            >
                <p class="text-sm text-fb-foreground">
                    We'll ask to use your camera to take a photo. Nothing is captured until you press Take photo.
                </p>
                <div class="flex flex-wrap gap-2">
                    <button
                        type="button"
                        data-state-primary
                        :disabled="effectiveDisabled"
                        :class="
                            cn(
                                'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                                ACTION_VARIANT_CLASSES.primary,
                            )
                        "
                        @click="handleContinuePermission"
                    >
                        Continue
                    </button>
                    <button
                        v-if="allowFileFallback"
                        type="button"
                        :class="
                            cn(
                                'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                                ACTION_VARIANT_CLASSES.outline,
                            )
                        "
                        @click="media.useFallback('manual')"
                    >
                        Upload a file instead
                    </button>
                </div>
            </div>

            <div
                v-else-if="media.state.value === 'requesting'"
                role="status"
                class="flex items-center gap-2 rounded-[var(--radius-fb-input)] bg-fb-surface-muted p-4 text-sm text-fb-muted"
            >
                <span>Requesting camera access…</span>
            </div>

            <div v-else-if="media.state.value === 'ready'" class="space-y-3">
                <div class="overflow-hidden rounded-[var(--radius-fb-input)] bg-black">
                    <video
                        ref="videoEl"
                        autoplay
                        playsinline
                        muted
                        aria-label="Camera preview"
                        :class="
                            cn(
                                'block max-h-96 w-full object-contain',
                                shouldMirrorPreview && '-scale-x-100',
                            )
                        "
                    />
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        data-state-primary
                        :disabled="effectiveDisabled"
                        :class="
                            cn(
                                'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                                ACTION_VARIANT_CLASSES.primary,
                            )
                        "
                        @click="capturePhoto"
                    >
                        Take photo
                    </button>
                    <button
                        v-if="effectiveCapture.allowSwitchCamera"
                        type="button"
                        :disabled="effectiveDisabled"
                        :class="
                            cn(
                                'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-3 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                                ACTION_VARIANT_CLASSES.outline,
                            )
                        "
                        @click="handleSwitchCamera"
                    >
                        Switch camera
                    </button>
                    <button
                        type="button"
                        :class="
                            cn(
                                'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-3 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                                ACTION_VARIANT_CLASSES.ghost,
                            )
                        "
                        @click="media.stop()"
                    >
                        Cancel
                    </button>
                </div>
            </div>

            <div v-else-if="media.state.value === 'captured'" class="space-y-3">
                <img
                    v-if="previewUrl"
                    :src="previewUrl"
                    alt="Captured photo preview"
                    class="max-h-96 w-full rounded-[var(--radius-fb-input)] border border-fb-border-subtle object-contain"
                />
                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        data-state-primary
                        :disabled="effectiveDisabled"
                        :class="
                            cn(
                                'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                                ACTION_VARIANT_CLASSES.primary,
                            )
                        "
                        @click="handleUseCaptured"
                    >
                        Use this
                    </button>
                    <button
                        type="button"
                        :disabled="effectiveDisabled"
                        :class="
                            cn(
                                'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                                ACTION_VARIANT_CLASSES.outline,
                            )
                        "
                        @click="handleRetake"
                    >
                        Retake
                    </button>
                </div>
            </div>

            <div
                v-else-if="media.state.value === 'uploading'"
                role="status"
                class="flex items-center gap-2 rounded-[var(--radius-fb-input)] bg-fb-surface-muted p-4 text-sm text-fb-muted"
            >
                <span>Uploading photo…</span>
            </div>

            <div v-if="showFallbackInput" class="space-y-2">
                <label
                    :for="fallbackInputId"
                    class="block text-sm font-medium text-fb-foreground"
                >
                    Upload photo from device
                </label>
                <input
                    :id="fallbackInputId"
                    ref="fallbackInputEl"
                    type="file"
                    :accept="fallbackAccept"
                    :capture="media.activeFacingMode.value"
                    :disabled="effectiveDisabled || !canCaptureMore"
                    class="block w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    @change="handleFileInputChange"
                />
                <button
                    v-if="media.error.value === 'NotReadableError'"
                    type="button"
                    :class="
                        cn(
                            'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-3 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                            ACTION_VARIANT_CLASSES.outline,
                        )
                    "
                    @click="handleContinuePermission"
                >
                    Retry camera
                </button>
            </div>

            <input
                v-else-if="allowFileFallback"
                :id="fallbackInputId"
                ref="fallbackInputEl"
                type="file"
                :accept="fallbackAccept"
                :capture="media.activeFacingMode.value"
                :disabled="effectiveDisabled || !canCaptureMore"
                hidden
                aria-hidden="true"
                @change="handleFileInputChange"
            />

            <input
                v-if="allowGalleryUpload"
                :id="galleryInputId"
                ref="galleryInputEl"
                type="file"
                :accept="fallbackAccept"
                :disabled="effectiveDisabled || !canCaptureMore"
                hidden
                aria-hidden="true"
                @change="handleFileInputChange"
            />

            <p
                v-if="effectiveCapture.transcriptPath"
                class="text-xs text-fb-muted"
            >
                Provide a description in the linked transcript field if needed.
            </p>
                </div>
            </FormClientOnly>
        </template>
    </OptionalFieldWrapper>
</template>

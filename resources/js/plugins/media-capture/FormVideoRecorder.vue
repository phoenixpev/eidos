<script lang="ts">
import type { FieldSchema } from '../../types/schema';
import type { VideoRecorderConfig } from './useMediaCapture';

export interface VideoRecorderComponentProps {
    field?: FieldSchema;
    id?: string;
    errors?: string[];
    readonly?: boolean;
    required?: boolean;
    loading?: boolean;
    fieldPath?: string;
    label?: string;
    capture?: VideoRecorderConfig;
    active?: boolean;
    disabled?: boolean;
    maxFileSize?: number;
    accept?: readonly string[];
    modelValue?: string | null;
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
import {
    buildCaptureFilename,
    formatMediaDuration,
    useMediaRecorder,
} from './useMediaRecorder';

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

const props = withDefaults(defineProps<VideoRecorderComponentProps>(), {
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
    'update:modelValue': [value: string | null];
    capture: [file: File];
    'capture-state': [payload: { field: string; state: CaptureState }];
    'capture-error': [payload: { field: string; name: string }];
}>();

const runtime = useOptionalFormRuntime();
const generatedId = useId();
const fallbackInputId = useId();
const captureRootRef = useTemplateRef<HTMLElement>('captureRootEl');
const videoRef = useTemplateRef<HTMLVideoElement>('videoEl');
const fallbackInputRef = useTemplateRef<HTMLInputElement>('fallbackInputEl');
const previewUrl = shallowRef<string | null>(null);
const actionError = shallowRef<string | null>(null);
const localAnnouncement = shallowRef<string>('');
const pendingPartialAnnouncement = shallowRef<boolean>(false);

let isUnmounted = false;
let uploadAbortController: AbortController | null = null;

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
const effectiveLabel = computed<string>(() => props.label ?? props.field?.label ?? 'Video recording');
const effectiveDisabled = computed<boolean>(() => props.disabled || props.readonly);
const effectiveCapture = computed<VideoRecorderConfig>(() => {
    if (props.capture) {
        return props.capture;
    }
    const raw = props.field?.props.capture;
    return raw && typeof raw === 'object' && !Array.isArray(raw)
        ? (raw as VideoRecorderConfig)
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

const allowFileFallback = computed<boolean>(() => effectiveCapture.value.allowFileFallback !== false);
const allowPause = computed<boolean>(() => effectiveCapture.value.allowPause !== false);
const includeAudio = computed<boolean>(() => effectiveCapture.value.audio !== false);
const maxDuration = computed<number | undefined>(() => effectiveCapture.value.maxDuration);
const minDuration = computed<number>(() =>
    typeof effectiveCapture.value.minDuration === 'number' && effectiveCapture.value.minDuration > 0
        ? effectiveCapture.value.minDuration
        : 0,
);

const fallbackAccept = computed<string>(() => {
    if (effectiveAccept.value.length > 0) {
        return effectiveAccept.value.join(',');
    }
    return 'video/*';
});

const recorder = useMediaRecorder(() => media.stream.value, {
    mimeTypes: effectiveCapture.value.preferredMimeTypes,
    maxDuration: effectiveCapture.value.maxDuration,
    minDuration: effectiveCapture.value.minDuration,
    bitsPerSecond: effectiveCapture.value.bitsPerSecond ?? undefined,
    maxFileSize: effectiveMaxFileSize.value ?? null,
    acceptedMimes: effectiveAccept.value.length > 0 ? effectiveAccept.value : undefined,
    onWarning: (message) => {
        localAnnouncement.value = message;
    },
    onStopped: (nextBlob) => {
        setPreviewBlob(nextBlob);
        media.stop({ nextState: 'captured' });
        if (pendingPartialAnnouncement.value) {
            pendingPartialAnnouncement.value = false;
            localAnnouncement.value = 'Recording stopped while the page was hidden. Partial recording kept for review.';
        } else {
            localAnnouncement.value = 'Recording complete. Review or re-record.';
        }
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

const media = useMediaCapture({
    kind: 'video',
    facingMode: effectiveCapture.value.facingMode ?? 'environment',
    idealResolution: effectiveCapture.value.idealResolution ?? null,
    includeAudio: includeAudio.value,
    allowFileFallback: allowFileFallback.value,
    active: () => props.active && !effectiveDisabled.value,
    isRecording: () =>
        recorder.state.value === 'recording' || recorder.state.value === 'paused',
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
    onTrackEnded: () => {
        if (recorder.state.value === 'recording' || recorder.state.value === 'paused') {
            recorder.stop();
        }
    },
    onHiddenWhileRecording: () => {
        pendingPartialAnnouncement.value = true;
        recorder.stop();
    },
});

const liveAnnouncement = computed<string>(
    () => localAnnouncement.value || recorder.announcement.value || media.announcement.value,
);

const elapsedFormatted = computed<string>(() => formatMediaDuration(recorder.elapsed.value));
const remainingFormatted = computed<string | null>(() =>
    recorder.remaining.value !== null ? formatMediaDuration(recorder.remaining.value) : null,
);

const showFallbackInput = computed<boolean>(
    () =>
        allowFileFallback.value &&
        (media.state.value === 'fallback' ||
            media.state.value === 'denied' ||
            media.state.value === 'unavailable'),
);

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
            recorder.stop();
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

function setPreviewBlob(blob: Blob): void {
    revokePreviewUrl();
    if (typeof URL !== 'undefined' && typeof URL.createObjectURL === 'function') {
        previewUrl.value = URL.createObjectURL(blob);
    }
}

async function handleStartFlow(): Promise<void> {
    if (effectiveDisabled.value) {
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

function handleStartRecording(): void {
    if (effectiveDisabled.value || !media.stream.value) {
        return;
    }
    actionError.value = null;
    const started = recorder.start(media.stream.value);
    if (started) {
        media.setState('recording');
        localAnnouncement.value = 'Recording started.';
    }
}

function handlePauseToggle(): void {
    if (recorder.state.value === 'recording') {
        recorder.pause();
        media.setState('paused');
    } else if (recorder.state.value === 'paused') {
        recorder.resume();
        media.setState('recording');
    }
}

function handleStopRecording(): void {
    recorder.stop();
}

async function handleReRecord(): Promise<void> {
    revokePreviewUrl();
    recorder.discard();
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
        actionError.value = 'Selected video file exceeds the maximum allowed size.';
        localAnnouncement.value = actionError.value;
        return;
    }

    actionError.value = null;
    media.setState('uploading');
    localAnnouncement.value = 'Uploading video recording…';
    emit('capture', file);

    if (!props.uploadFile && !uploadEndpoint.value) {
        revokePreviewUrl();
        recorder.discard();
        media.stop({ nextState: 'idle' });
        localAnnouncement.value = 'Video recording ready.';
        return;
    }

    try {
        const token = await uploadCapturedFile(file);
        if (isUnmounted) {
            return;
        }
        if (token) {
            emit('update:modelValue', token);
        }
        revokePreviewUrl();
        recorder.discard();
        media.stop({ nextState: 'idle' });
        localAnnouncement.value = 'Video recording uploaded.';
    } catch (err) {
        if (isUnmounted || isAbortError(err)) {
            return;
        }
        actionError.value =
            err instanceof Error && err.message.trim().length > 0
                ? err.message
                : 'Failed to upload video recording. Please try again.';
        media.setState(recorder.blob.value ? 'captured' : 'fallback');
        localAnnouncement.value = actionError.value;
    }
}

async function handleUseRecording(): Promise<void> {
    const blob = recorder.blob.value;
    if (!blob || effectiveDisabled.value) {
        return;
    }
    if (recorder.belowMinDuration.value) {
        actionError.value = `Recording must be at least ${minDuration.value} second${minDuration.value === 1 ? '' : 's'}.`;
        localAnnouncement.value = actionError.value;
        return;
    }
    const filename = buildCaptureFilename(effectiveFieldPath.value, recorder.mimeType.value || blob.type);
    const file = new File([blob], filename, {
        type: recorder.mimeType.value || blob.type || 'video/webm',
    });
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

onBeforeUnmount(() => {
    isUnmounted = true;
    uploadAbortController?.abort();
    uploadAbortController = null;
    revokePreviewUrl();
    recorder.dispose();
    media.dispose();
});
</script>

<template>
    <OptionalFieldWrapper>
        <template #default="{ describedBy }">
            <FormClientOnly :loading-label="`Loading ${effectiveLabel} recorder…`">
                <div
                    ref="captureRootEl"
                    data-slot="video-recorder"
                    :data-state="media.state.value"
                    :aria-describedby="describedBy"
                    class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-4 text-fb-foreground"
                >
                    <div
                        v-if="!props.field || media.state.value === 'recording' || media.state.value === 'paused'"
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <p v-if="!props.field" class="text-sm font-medium text-fb-foreground">
                            {{ effectiveLabel }}
                        </p>
                        <span
                            v-if="media.state.value === 'recording' || media.state.value === 'paused'"
                            role="timer"
                            aria-live="off"
                            class="rounded-[var(--radius-fb-input)] bg-fb-surface-muted px-2 py-0.5 text-xs font-medium text-fb-foreground tabular-nums"
                        >
                            <span>{{ media.state.value === 'paused' ? 'Paused' : 'Recording' }}: {{ elapsedFormatted }}</span>
                            <span v-if="remainingFormatted !== null"> / {{ remainingFormatted }} left</span>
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
                v-if="actionError || recorder.error.value"
                role="alert"
                class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/10 px-3 py-2 text-sm text-fb-danger"
            >
                {{ actionError || recorder.error.value }}
            </div>

            <div v-if="media.state.value === 'idle'" class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    data-state-primary
                    :disabled="effectiveDisabled"
                    :class="
                        cn(
                            'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50',
                            ACTION_VARIANT_CLASSES.primary,
                        )
                    "
                    @click="handleStartFlow"
                >
                    Start camera
                </button>
                <button
                    v-if="allowFileFallback"
                    type="button"
                    :disabled="effectiveDisabled"
                    :class="
                        cn(
                            'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50',
                            ACTION_VARIANT_CLASSES.outline,
                        )
                    "
                    @click="triggerFallbackPicker"
                >
                    Upload a file instead
                </button>
            </div>

            <div
                v-else-if="media.state.value === 'explaining'"
                class="space-y-3 rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted p-4"
            >
                <p class="text-sm text-fb-foreground">
                    We'll ask to use your camera{{ includeAudio ? ' and microphone' : '' }} to record a video. Nothing is recorded until you press Start recording.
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
                class="rounded-[var(--radius-fb-input)] bg-fb-surface-muted p-4 text-sm text-fb-muted"
            >
                Requesting camera access…
            </div>

            <div
                v-else-if="
                    media.state.value === 'ready' ||
                    media.state.value === 'recording' ||
                    media.state.value === 'paused'
                "
                class="space-y-3"
            >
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
                                media.activeFacingMode.value === 'user' && '-scale-x-100',
                            )
                        "
                    />
                </div>

                <div v-if="media.state.value === 'ready'" class="flex flex-wrap items-center gap-2">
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
                        @click="handleStartRecording"
                    >
                        Start recording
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

                <div v-else class="flex flex-wrap items-center gap-2">
                    <button
                        v-if="allowPause"
                        type="button"
                        :aria-pressed="media.state.value === 'paused'"
                        :class="
                            cn(
                                'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                                ACTION_VARIANT_CLASSES.outline,
                            )
                        "
                        @click="handlePauseToggle"
                    >
                        {{ media.state.value === 'paused' ? 'Resume recording' : 'Pause recording' }}
                    </button>
                    <button
                        type="button"
                        data-state-primary
                        :class="
                            cn(
                                'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                                ACTION_VARIANT_CLASSES.destructive,
                            )
                        "
                        @click="handleStopRecording"
                    >
                        Stop recording
                    </button>
                </div>
            </div>

            <div v-else-if="media.state.value === 'captured'" class="space-y-3">
                <video
                    v-if="previewUrl"
                    controls
                    playsinline
                    aria-label="Recorded video preview"
                    :src="previewUrl"
                    class="max-h-96 w-full rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-black"
                />
                <p
                    v-if="recorder.belowMinDuration.value"
                    role="alert"
                    class="text-xs text-fb-danger"
                >
                    Recording must be at least {{ minDuration }} second{{ minDuration === 1 ? '' : 's' }}.
                </p>
                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        data-state-primary
                        :disabled="effectiveDisabled || recorder.belowMinDuration.value"
                        :class="
                            cn(
                                'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50',
                                ACTION_VARIANT_CLASSES.primary,
                            )
                        "
                        @click="handleUseRecording"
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
                        @click="handleReRecord"
                    >
                        Re-record
                    </button>
                </div>
            </div>

            <div
                v-else-if="media.state.value === 'uploading'"
                role="status"
                class="rounded-[var(--radius-fb-input)] bg-fb-surface-muted p-4 text-sm text-fb-muted"
            >
                Uploading video recording…
            </div>

            <div v-if="showFallbackInput" class="space-y-2">
                <label
                    :for="fallbackInputId"
                    class="block text-sm font-medium text-fb-foreground"
                >
                    Upload video file
                </label>
                <input
                    :id="fallbackInputId"
                    ref="fallbackInputEl"
                    type="file"
                    :accept="fallbackAccept"
                    :capture="media.activeFacingMode.value"
                    :disabled="effectiveDisabled"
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
                :disabled="effectiveDisabled"
                hidden
                aria-hidden="true"
                @change="handleFileInputChange"
            />

            <p v-if="maxDuration !== undefined" class="text-xs text-fb-muted">
                Maximum duration: {{ formatMediaDuration(maxDuration) }}
            </p>
            <p
                v-if="effectiveCapture.transcriptPath"
                class="text-xs text-fb-muted"
            >
                Describe or transcribe this recording in the linked transcript field.
            </p>
                </div>
            </FormClientOnly>
        </template>
    </OptionalFieldWrapper>
</template>

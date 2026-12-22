<script setup lang="ts">
import {
    computed,
    onBeforeUnmount,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
} from 'vue';
import FormClientOnly from '../../components/core/FormClientOnly.vue';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import {
    useMediaCapture,
    type AudioRecorderConfig,
    type CaptureState,
} from './useMediaCapture';
import {
    buildCaptureFilename,
    formatMediaDuration,
    useMediaRecorder,
} from './useMediaRecorder';

const props = withDefaults(
    defineProps<{
        fieldPath: string;
        label?: string;
        capture?: AudioRecorderConfig;
        active?: boolean;
        disabled?: boolean;
        maxFileSize?: number;
        accept?: readonly string[];
        modelValue?: string | null;
        uploadFile?: (file: File) => Promise<string | null>;
    }>(),
    {
        label: 'Audio recording',
        capture: () => ({}),
        active: true,
        disabled: false,
        maxFileSize: undefined,
        accept: undefined,
        modelValue: null,
        uploadFile: undefined,
    },
);

const emit = defineEmits<{
    'update:modelValue': [value: string | null];
    capture: [file: File];
    'capture-state': [payload: { field: string; state: CaptureState }];
    'capture-error': [payload: { field: string; name: string }];
}>();

const fallbackInputId = useId();
const fallbackInputRef = useTemplateRef<HTMLInputElement>('fallbackInputEl');
const previewUrl = shallowRef<string | null>(null);
const actionError = shallowRef<string | null>(null);
const localAnnouncement = shallowRef<string>('');
const pendingPartialAnnouncement = shallowRef<boolean>(false);

const allowFileFallback = computed<boolean>(() => props.capture.allowFileFallback !== false);
const allowPause = computed<boolean>(() => props.capture.allowPause !== false);
const maxDuration = computed<number | undefined>(() => props.capture.maxDuration);
const minDuration = computed<number>(() =>
    typeof props.capture.minDuration === 'number' && props.capture.minDuration > 0
        ? props.capture.minDuration
        : 0,
);

const fallbackAccept = computed<string>(() => {
    if (props.accept && props.accept.length > 0) {
        return props.accept.join(',');
    }
    return 'audio/*';
});

const recorder = useMediaRecorder(() => media.stream.value, {
    mimeTypes: props.capture.preferredMimeTypes,
    maxDuration: props.capture.maxDuration,
    minDuration: props.capture.minDuration,
    bitsPerSecond: props.capture.bitsPerSecond ?? undefined,
    maxFileSize: props.maxFileSize ?? null,
    acceptedMimes: props.accept,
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
        emit('capture-error', { field: props.fieldPath, name: errorName });
    },
});

const media = useMediaCapture({
    kind: 'audio',
    includeAudio: true,
    constraints: props.capture.constraints,
    allowFileFallback: allowFileFallback.value,
    active: () => props.active && !props.disabled,
    isRecording: () =>
        recorder.state.value === 'recording' || recorder.state.value === 'paused',
    onStateChange: (nextState) => {
        emit('capture-state', { field: props.fieldPath, state: nextState });
    },
    onError: (errorName) => {
        emit('capture-error', { field: props.fieldPath, name: errorName });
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
    () => props.disabled,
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
    if (props.disabled) {
        return;
    }
    actionError.value = null;
    localAnnouncement.value = '';
    await media.startFlow();
}

async function handleContinuePermission(): Promise<void> {
    if (props.disabled) {
        return;
    }
    actionError.value = null;
    await media.requestPermission();
}

function handleStartRecording(): void {
    if (props.disabled || !media.stream.value) {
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

async function submitSelectedFile(file: File): Promise<void> {
    if (
        props.maxFileSize !== undefined &&
        props.maxFileSize > 0 &&
        file.size > props.maxFileSize
    ) {
        actionError.value = 'Selected audio file exceeds the maximum allowed size.';
        localAnnouncement.value = actionError.value;
        return;
    }

    actionError.value = null;
    media.setState('uploading');
    localAnnouncement.value = 'Uploading audio recording…';
    emit('capture', file);

    if (!props.uploadFile) {
        revokePreviewUrl();
        recorder.discard();
        media.stop({ nextState: 'idle' });
        localAnnouncement.value = 'Audio recording ready.';
        return;
    }

    try {
        const token = await props.uploadFile(file);
        if (token) {
            emit('update:modelValue', token);
        }
        revokePreviewUrl();
        recorder.discard();
        media.stop({ nextState: 'idle' });
        localAnnouncement.value = 'Audio recording uploaded.';
    } catch (err) {
        actionError.value =
            err instanceof Error && err.message.trim().length > 0
                ? err.message
                : 'Failed to upload audio recording. Please try again.';
        media.setState(recorder.blob.value ? 'captured' : 'fallback');
        localAnnouncement.value = actionError.value;
    }
}

async function handleUseRecording(): Promise<void> {
    const blob = recorder.blob.value;
    if (!blob || props.disabled) {
        return;
    }
    if (recorder.belowMinDuration.value) {
        actionError.value = `Recording must be at least ${minDuration.value} second${minDuration.value === 1 ? '' : 's'}.`;
        localAnnouncement.value = actionError.value;
        return;
    }
    const filename = buildCaptureFilename(props.fieldPath, recorder.mimeType.value || blob.type);
    const file = new File([blob], filename, {
        type: recorder.mimeType.value || blob.type || 'audio/webm',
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
    revokePreviewUrl();
    recorder.dispose();
    media.dispose();
});
</script>

<template>
    <FormClientOnly :loading-label="`Loading ${props.label} recorder…`">
        <div
            data-slot="audio-recorder"
            :data-state="media.state.value"
            class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-4 text-fb-foreground"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-sm font-medium text-fb-foreground">
                    {{ props.label }}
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
                    :disabled="props.disabled"
                    :class="
                        cn(
                            'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50',
                            ACTION_VARIANT_CLASSES.primary,
                        )
                    "
                    @click="handleStartFlow"
                >
                    Enable microphone
                </button>
                <button
                    v-if="allowFileFallback"
                    type="button"
                    :disabled="props.disabled"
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
                    We'll ask to use your microphone to record audio. Nothing is recorded until you press Start recording.
                </p>
                <div class="flex flex-wrap gap-2">
                    <button
                        type="button"
                        :disabled="props.disabled"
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
                Requesting microphone access…
            </div>

            <div v-else-if="media.state.value === 'ready'" class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    :disabled="props.disabled"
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

            <div
                v-else-if="media.state.value === 'recording' || media.state.value === 'paused'"
                class="flex flex-wrap items-center gap-2"
            >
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

            <div v-else-if="media.state.value === 'captured'" class="space-y-3">
                <audio
                    v-if="previewUrl"
                    controls
                    :src="previewUrl"
                    class="w-full"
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
                        :disabled="props.disabled || recorder.belowMinDuration.value"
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
                        :disabled="props.disabled"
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
                Uploading audio recording…
            </div>

            <div v-if="showFallbackInput" class="space-y-2">
                <label
                    :for="fallbackInputId"
                    class="block text-sm font-medium text-fb-foreground"
                >
                    Upload audio file
                </label>
                <input
                    :id="fallbackInputId"
                    ref="fallbackInputEl"
                    type="file"
                    :accept="fallbackAccept"
                    capture
                    :disabled="props.disabled"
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
                    Retry microphone
                </button>
            </div>

            <input
                v-else-if="allowFileFallback"
                :id="fallbackInputId"
                ref="fallbackInputEl"
                type="file"
                :accept="fallbackAccept"
                capture
                :disabled="props.disabled"
                class="sr-only"
                tabindex="-1"
                @change="handleFileInputChange"
            />

            <p v-if="maxDuration !== undefined" class="text-xs text-fb-muted">
                Maximum duration: {{ formatMediaDuration(maxDuration) }}
            </p>
            <p
                v-if="props.capture.transcriptPath"
                class="text-xs text-fb-muted"
            >
                Describe or transcribe this recording in the linked transcript field.
            </p>
        </div>
    </FormClientOnly>
</template>

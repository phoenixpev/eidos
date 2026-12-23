import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';

export type RecorderState = 'idle' | 'recording' | 'paused' | 'stopped';

export interface UseMediaRecorderOptions {
    mimeTypes?: readonly string[];
    maxDuration?: number;
    minDuration?: number;
    bitsPerSecond?: number | null;
    maxFileSize?: number | null;
    timesliceMs?: number;
    acceptedMimes?: readonly string[];
    now?: () => number;
    onWarning?: (message: string) => void;
    onMaxDuration?: () => void;
    onMaxFileSize?: () => void;
    onStopped?: (blob: Blob, mimeType: string, durationSeconds: number) => void;
    onError?: (errorName: string) => void;
}

export interface UseMediaRecorderReturn {
    state: Readonly<Ref<RecorderState>>;
    elapsed: Readonly<Ref<number>>;
    remaining: ComputedRef<number | null>;
    blob: Readonly<Ref<Blob | null>>;
    mimeType: Readonly<Ref<string>>;
    totalBytes: Readonly<Ref<number>>;
    belowMinDuration: ComputedRef<boolean>;
    error: Readonly<Ref<string | null>>;
    announcement: Readonly<Ref<string>>;
    start: (overrideStream?: MediaStream | null) => boolean;
    pause: () => void;
    resume: () => void;
    stop: () => void;
    discard: () => void;
    dispose: () => void;
}

export const TEN_SECONDS_WARNING_MESSAGE = '10 seconds left';
export const FILE_SIZE_LIMIT_FRACTION = 0.95;
const DEFAULT_TIMESLICE_MS = 1000;
const TICK_INTERVAL_MS = 250;

/**
 * Selects the first MIME type supported by `MediaRecorder.isTypeSupported()`.
 * Returns empty string if none match so the browser picks its default container.
 */
export function selectSupportedMimeType(candidates: readonly string[] = []): string {
    if (
        typeof MediaRecorder === 'undefined' ||
        typeof MediaRecorder.isTypeSupported !== 'function'
    ) {
        return '';
    }
    for (const candidate of candidates) {
        const trimmed = candidate.trim();
        if (trimmed.length === 0) {
            continue;
        }
        try {
            if (MediaRecorder.isTypeSupported(trimmed)) {
                return trimmed;
            }
        } catch {
            // Skip invalid MIME strings.
        }
    }
    return '';
}

export function formatMediaDuration(totalSeconds: number): string {
    const safe = Math.max(0, Math.floor(Number.isFinite(totalSeconds) ? totalSeconds : 0));
    const minutes = Math.floor(safe / 60);
    const seconds = safe % 60;
    return `${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;
}

export function resolveMediaExtension(mimeType: string): string {
    const base = (mimeType.split(';', 1)[0] ?? '').trim().toLowerCase();
    switch (base) {
        case 'image/jpeg':
        case 'image/jpg':
            return 'jpg';
        case 'image/webp':
            return 'webp';
        case 'image/png':
            return 'png';
        case 'audio/mpeg':
            return 'mp3';
        case 'audio/ogg':
            return 'ogg';
        case 'audio/wav':
        case 'audio/x-wav':
            return 'wav';
        case 'audio/mp4':
        case 'video/mp4':
            return 'mp4';
        case 'video/quicktime':
            return 'mov';
        case 'audio/webm':
        case 'video/webm':
            return 'webm';
        default:
            return base.startsWith('image/') ? 'png' : 'webm';
    }
}

export function buildCaptureFilename(
    fieldPath: string,
    mimeType: string,
    now: Date = new Date(),
): string {
    const safeField = fieldPath
        .trim()
        .replace(/[^A-Za-z0-9._-]+/g, '-')
        .replace(/^-+|-+$/g, '') || 'media';
    const isoBasic = now
        .toISOString()
        .replace(/[-:]/g, '')
        .replace(/\.\d{3}Z$/, 'Z');
    const ext = resolveMediaExtension(mimeType);
    return `capture-${safeField}-${isoBasic}.${ext}`;
}

function matchesAcceptedMime(mimeType: string, accepted: readonly string[] | undefined): boolean {
    if (!accepted || accepted.length === 0) {
        return true;
    }
    const base = (mimeType.split(';', 1)[0] ?? '').trim().toLowerCase();
    if (base.length === 0) {
        return true;
    }
    return accepted.some((entry) => {
        const normalized = entry.trim().toLowerCase();
        if (normalized.endsWith('/*')) {
            return base.startsWith(normalized.slice(0, -1));
        }
        return normalized === base;
    });
}

/**
 * Wraps `MediaRecorder` with ordered MIME negotiation, exact `maxDuration` auto-stop,
 * 10-second polite warning announcement, `minDuration` gating, and 95% `maxFileSize` cutoff.
 */
export function useMediaRecorder(
    streamSource: MaybeRefOrGetter<MediaStream | null>,
    options: UseMediaRecorderOptions = {},
): UseMediaRecorderReturn {
    const getNow = options.now ?? Date.now;
    const timesliceMs =
        options.timesliceMs !== undefined && options.timesliceMs > 0
            ? options.timesliceMs
            : DEFAULT_TIMESLICE_MS;
    const maxDuration =
        typeof options.maxDuration === 'number' &&
        Number.isFinite(options.maxDuration) &&
        options.maxDuration > 0
            ? options.maxDuration
            : null;
    const minDuration =
        typeof options.minDuration === 'number' &&
        Number.isFinite(options.minDuration) &&
        options.minDuration > 0
            ? options.minDuration
            : 0;
    const maxFileSize =
        typeof options.maxFileSize === 'number' &&
        Number.isFinite(options.maxFileSize) &&
        options.maxFileSize > 0
            ? Math.floor(options.maxFileSize * FILE_SIZE_LIMIT_FRACTION)
            : null;

    const state = shallowRef<RecorderState>('idle');
    const elapsed = shallowRef<number>(0);
    const blob = shallowRef<Blob | null>(null);
    const mimeType = shallowRef<string>('');
    const totalBytes = shallowRef<number>(0);
    const error = shallowRef<string | null>(null);
    const announcement = shallowRef<string>('');

    const remaining = computed<number | null>(() => {
        if (maxDuration === null) {
            return null;
        }
        return Math.max(0, maxDuration - elapsed.value);
    });

    const belowMinDuration = computed<boolean>(
        () => minDuration > 0 && elapsed.value < minDuration,
    );

    let recorder: MediaRecorder | null = null;
    let chunks: Blob[] = [];
    let tickTimerId: ReturnType<typeof setInterval> | null = null;
    let maxDurationTimerId: ReturnType<typeof setTimeout> | null = null;
    let segmentStartedAtMs = 0;
    let accumulatedMs = 0;
    let warnedTenSeconds = false;
    let stoppingForLimit = false;
    let disposed = false;

    function announce(message: string): void {
        if (!disposed) {
            announcement.value = message;
            options.onWarning?.(message);
        }
    }

    function clearTimers(): void {
        if (tickTimerId !== null) {
            clearInterval(tickTimerId);
            tickTimerId = null;
        }
        if (maxDurationTimerId !== null) {
            clearTimeout(maxDurationTimerId);
            maxDurationTimerId = null;
        }
    }

    function currentElapsedMs(): number {
        if (state.value === 'recording') {
            return accumulatedMs + Math.max(0, getNow() - segmentStartedAtMs);
        }
        return accumulatedMs;
    }

    function updateElapsed(): void {
        const ms = currentElapsedMs();
        const seconds = maxDuration !== null ? Math.min(maxDuration, ms / 1000) : ms / 1000;
        elapsed.value = seconds;

        if (
            maxDuration !== null &&
            maxDuration > 10 &&
            !warnedTenSeconds &&
            maxDuration - seconds <= 10
        ) {
            warnedTenSeconds = true;
            announce(TEN_SECONDS_WARNING_MESSAGE);
        }
    }

    function armTimers(): void {
        clearTimers();
        tickTimerId = setInterval(() => {
            if (disposed || state.value !== 'recording') {
                return;
            }
            updateElapsed();
        }, TICK_INTERVAL_MS);

        if (maxDuration !== null) {
            const remainingMs = Math.max(0, Math.round(maxDuration * 1000 - currentElapsedMs()));
            maxDurationTimerId = setTimeout(() => {
                maxDurationTimerId = null;
                if (disposed || (state.value !== 'recording' && state.value !== 'paused')) {
                    return;
                }
                elapsed.value = maxDuration;
                stoppingForLimit = true;
                options.onMaxDuration?.();
                announce('Maximum recording duration reached.');
                stop();
            }, remainingMs);
        }
    }

    function detachRecorderHandlers(instance: MediaRecorder): void {
        instance.ondataavailable = null;
        instance.onstop = null;
        instance.onerror = null;
    }

    function stop(): void {
        clearTimers();
        if (recorder === null) {
            return;
        }
        if (state.value === 'recording') {
            accumulatedMs += Math.max(0, getNow() - segmentStartedAtMs);
            if (!stoppingForLimit) {
                elapsed.value =
                    maxDuration !== null
                        ? Math.min(maxDuration, accumulatedMs / 1000)
                        : accumulatedMs / 1000;
            }
        }
        if (recorder.state !== 'inactive') {
            try {
                recorder.stop();
            } catch {
                const instance = recorder;
                recorder = null;
                detachRecorderHandlers(instance);
                state.value = 'stopped';
            }
        }
    }

    function start(overrideStream?: MediaStream | null): boolean {
        if (disposed) {
            return false;
        }
        const activeStream = overrideStream !== undefined ? overrideStream : toValue(streamSource);
        if (!activeStream) {
            error.value = 'No media stream available.';
            return false;
        }
        if (typeof MediaRecorder === 'undefined') {
            error.value = 'Media recording is not supported in this browser.';
            options.onError?.('NotSupportedError');
            return false;
        }

        if (recorder !== null) {
            detachRecorderHandlers(recorder);
            if (recorder.state !== 'inactive') {
                try {
                    recorder.stop();
                } catch {
                    // Ignore previous recorder shutdown errors.
                }
            }
            recorder = null;
        }

        chunks = [];
        totalBytes.value = 0;
        blob.value = null;
        error.value = null;
        accumulatedMs = 0;
        elapsed.value = 0;
        warnedTenSeconds = false;
        stoppingForLimit = false;

        const chosenMime = selectSupportedMimeType(options.mimeTypes);
        const recorderOpts: MediaRecorderOptions = {};
        if (chosenMime.length > 0) {
            recorderOpts.mimeType = chosenMime;
        }
        if (
            typeof options.bitsPerSecond === 'number' &&
            Number.isFinite(options.bitsPerSecond) &&
            options.bitsPerSecond > 0
        ) {
            recorderOpts.bitsPerSecond = options.bitsPerSecond;
        }

        let instance: MediaRecorder;
        try {
            instance =
                Object.keys(recorderOpts).length > 0
                    ? new MediaRecorder(activeStream, recorderOpts)
                    : new MediaRecorder(activeStream);
        } catch (err) {
            const name = err instanceof Error && err.name ? err.name : 'NotSupportedError';
            error.value = 'Unable to start media recording.';
            options.onError?.(name);
            return false;
        }

        const resolvedMime = instance.mimeType || chosenMime || '';
        mimeType.value = resolvedMime;

        if (resolvedMime.length > 0 && !matchesAcceptedMime(resolvedMime, options.acceptedMimes)) {
            error.value = 'This browser records in a format that is not accepted for this field.';
            options.onError?.('NotSupportedError');
            return false;
        }

        instance.ondataavailable = (event: BlobEvent) => {
            if (disposed || !event.data || event.data.size === 0) {
                return;
            }
            chunks.push(event.data);
            totalBytes.value += event.data.size;

            if (maxFileSize !== null && totalBytes.value >= maxFileSize && !stoppingForLimit) {
                stoppingForLimit = true;
                options.onMaxFileSize?.();
                announce('Recording stopped because it reached the file size limit.');
                stop();
            }
        };

        instance.onerror = (event: Event) => {
            if (disposed) {
                return;
            }
            clearTimers();
            const errName =
                'error' in event &&
                typeof event.error === 'object' &&
                event.error !== null &&
                'name' in event.error &&
                typeof event.error.name === 'string'
                    ? event.error.name
                    : 'RecordingError';
            error.value = 'An error occurred while recording.';
            options.onError?.(errName);
        };

        instance.onstop = () => {
            clearTimers();
            detachRecorderHandlers(instance);
            if (recorder === instance) {
                recorder = null;
            }
            if (disposed) {
                return;
            }
            const finalMime = instance.mimeType || mimeType.value || 'application/octet-stream';
            mimeType.value = finalMime;
            const recordedBlob = new Blob(chunks, { type: finalMime });
            blob.value = recordedBlob;
            state.value = 'stopped';
            options.onStopped?.(recordedBlob, finalMime, elapsed.value);
        };

        recorder = instance;
        segmentStartedAtMs = getNow();
        state.value = 'recording';

        try {
            instance.start(timesliceMs);
        } catch (err) {
            clearTimers();
            detachRecorderHandlers(instance);
            recorder = null;
            state.value = 'idle';
            const name = err instanceof Error && err.name ? err.name : 'RecordingError';
            error.value = 'Unable to start media recording.';
            options.onError?.(name);
            return false;
        }

        armTimers();
        return true;
    }

    function pause(): void {
        if (disposed || recorder === null || state.value !== 'recording') {
            return;
        }
        clearTimers();
        accumulatedMs += Math.max(0, getNow() - segmentStartedAtMs);
        updateElapsed();
        try {
            recorder.pause();
        } catch {
            return;
        }
        state.value = 'paused';
        announce('Recording paused.');
    }

    function resume(): void {
        if (disposed || recorder === null || state.value !== 'paused') {
            return;
        }
        try {
            recorder.resume();
        } catch {
            return;
        }
        segmentStartedAtMs = getNow();
        state.value = 'recording';
        armTimers();
        announce('Recording resumed.');
    }

    function discard(): void {
        clearTimers();
        if (recorder !== null) {
            const instance = recorder;
            recorder = null;
            detachRecorderHandlers(instance);
            if (instance.state !== 'inactive') {
                try {
                    instance.stop();
                } catch {
                    // Ignore stop failures while discarding.
                }
            }
        }
        chunks = [];
        blob.value = null;
        totalBytes.value = 0;
        elapsed.value = 0;
        accumulatedMs = 0;
        warnedTenSeconds = false;
        stoppingForLimit = false;
        error.value = null;
        state.value = 'idle';
    }

    function dispose(): void {
        if (disposed) {
            return;
        }
        disposed = true;
        clearTimers();
        if (recorder !== null) {
            const instance = recorder;
            recorder = null;
            detachRecorderHandlers(instance);
            if (instance.state !== 'inactive') {
                try {
                    instance.stop();
                } catch {
                    // Ignore stop failures during disposal.
                }
            }
        }
        chunks = [];
    }

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        state: readonly(state),
        elapsed: readonly(elapsed),
        remaining,
        // Use computed() instead of readonly() so native Blob is never wrapped in a Proxy.
        blob: computed(() => blob.value),
        mimeType: readonly(mimeType),
        totalBytes: readonly(totalBytes),
        belowMinDuration,
        error: readonly(error),
        announcement: readonly(announcement),
        start,
        pause,
        resume,
        stop,
        discard,
        dispose,
    };
}

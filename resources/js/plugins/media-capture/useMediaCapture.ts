import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    watch,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';

export type CaptureKind = 'camera' | 'audio' | 'video';

export type CaptureState =
    | 'idle'
    | 'explaining'
    | 'requesting'
    | 'ready'
    | 'recording'
    | 'paused'
    | 'captured'
    | 'uploading'
    | 'denied'
    | 'unavailable'
    | 'fallback';

export type CaptureFallbackReason = 'denied' | 'unavailable' | 'unsupported' | 'manual' | null;

export interface CaptureDeviceOption {
    deviceId: string;
    label: string;
}

export interface CameraCaptureConfig {
    facingMode?: 'user' | 'environment';
    allowSwitchCamera?: boolean;
    idealResolution?: [number, number] | null;
    outputFormat?: 'image/jpeg' | 'image/webp' | 'image/png' | string;
    quality?: number;
    maxShots?: number;
    allowGalleryUpload?: boolean;
    mirrorPreview?: boolean | null;
    allowFileFallback?: boolean;
    transcriptPath?: string | null;
}

export interface AudioRecorderConfig {
    maxDuration?: number;
    minDuration?: number;
    preferredMimeTypes?: readonly string[];
    bitsPerSecond?: number | null;
    constraints?: MediaTrackConstraints;
    allowPause?: boolean;
    allowFileFallback?: boolean;
    transcriptPath?: string | null;
}

export interface VideoRecorderConfig {
    facingMode?: 'user' | 'environment';
    allowSwitchCamera?: boolean;
    idealResolution?: [number, number] | null;
    maxDuration?: number;
    minDuration?: number;
    preferredMimeTypes?: readonly string[];
    bitsPerSecond?: number | null;
    audio?: boolean;
    allowPause?: boolean;
    allowFileFallback?: boolean;
    transcriptPath?: string | null;
}

export interface UseMediaCaptureOptions {
    kind: CaptureKind;
    facingMode?: 'user' | 'environment';
    idealResolution?: [number, number] | null;
    includeAudio?: boolean;
    constraints?: MediaTrackConstraints;
    allowFileFallback?: boolean;
    active?: MaybeRefOrGetter<boolean>;
    isRecording?: MaybeRefOrGetter<boolean>;
    onStateChange?: (state: CaptureState) => void;
    onError?: (errorName: string) => void;
    onTrackEnded?: () => void;
    onHiddenWhileRecording?: () => void;
}

export interface UseMediaCaptureReturn {
    state: Readonly<Ref<CaptureState>>;
    stream: Readonly<Ref<MediaStream | null>>;
    devices: Readonly<Ref<readonly CaptureDeviceOption[]>>;
    activeFacingMode: Readonly<Ref<'user' | 'environment'>>;
    activeDeviceId: Readonly<Ref<string | null>>;
    error: Readonly<Ref<string | null>>;
    errorMessage: Readonly<Ref<string | null>>;
    fallbackReason: Readonly<Ref<CaptureFallbackReason>>;
    announcement: Readonly<Ref<string>>;
    startFlow: () => Promise<void>;
    requestPermission: () => Promise<MediaStream | null>;
    switchCamera: () => Promise<MediaStream | null>;
    setState: (next: CaptureState) => void;
    useFallback: (reason?: CaptureFallbackReason) => void;
    stop: (options?: { nextState?: CaptureState }) => void;
    reset: () => void;
    dispose: () => void;
}

function getErrorName(err: unknown): string {
    if (
        (typeof DOMException !== 'undefined' && err instanceof DOMException) ||
        err instanceof Error
    ) {
        return err.name || 'Error';
    }
    if (typeof err === 'object' && err !== null && 'name' in err && typeof err.name === 'string') {
        return err.name;
    }
    return 'UnknownError';
}

function isMediaDevicesAvailable(): boolean {
    if (typeof window !== 'undefined' && window.isSecureContext === false) {
        return false;
    }
    return (
        typeof navigator !== 'undefined' &&
        typeof navigator.mediaDevices !== 'undefined' &&
        typeof navigator.mediaDevices.getUserMedia === 'function'
    );
}

function buildPermissionNames(kind: CaptureKind, includeAudio: boolean): PermissionName[] {
    if (kind === 'audio') {
        return ['microphone' as PermissionName];
    }
    if (kind === 'video' && includeAudio) {
        return ['camera' as PermissionName, 'microphone' as PermissionName];
    }
    return ['camera' as PermissionName];
}

function mapGuidanceMessage(errorName: string, kind: CaptureKind): string {
    const noun = kind === 'audio' ? 'microphone' : 'camera';
    const capitalized = kind === 'audio' ? 'Microphone' : 'Camera';
    switch (errorName) {
        case 'NotAllowedError':
        case 'PermissionDeniedError':
            return `${capitalized} access was blocked. Allow ${noun} access in your browser settings, or upload a file instead.`;
        case 'NotFoundError':
        case 'DevicesNotFoundError':
            return `No ${noun} found on this device. You can upload a file instead.`;
        case 'NotReadableError':
        case 'TrackStartError':
            return `${capitalized} is in use by another app. Close the other app and try again.`;
        case 'InsecureContext':
        case 'NotSupportedError':
            return `Direct ${noun} capture is unavailable in this browser. You can upload a file instead.`;
        default:
            return `Unable to start the ${noun}. You can retry or upload a file instead.`;
    }
}

function buildConstraints(
    kind: CaptureKind,
    facingMode: 'user' | 'environment',
    idealResolution: [number, number] | null | undefined,
    includeAudio: boolean,
    customConstraints: MediaTrackConstraints | undefined,
    deviceId: string | null,
    relaxed: boolean,
): MediaStreamConstraints {
    if (kind === 'audio') {
        return {
            audio: relaxed ? true : (customConstraints ? { ...customConstraints } : true),
            video: false,
        };
    }

    let videoConstraint: boolean | MediaTrackConstraints;
    if (relaxed) {
        videoConstraint = true;
    } else {
        const video: MediaTrackConstraints = {};
        if (deviceId) {
            video.deviceId = { exact: deviceId };
        } else {
            video.facingMode = { ideal: facingMode };
        }
        if (idealResolution && idealResolution[0] > 0 && idealResolution[1] > 0) {
            video.width = { ideal: idealResolution[0] };
            video.height = { ideal: idealResolution[1] };
        }
        videoConstraint = video;
    }

    return {
        video: videoConstraint,
        audio:
            kind === 'video' && includeAudio
                ? (relaxed ? true : (customConstraints ? { ...customConstraints } : true))
                : false,
    };
}

/**
 * Manages browser MediaDevices capture lifecycle, explainer/permission state machine,
 * OverconstrainedError fallback retry, camera switching, and guaranteed MediaStreamTrack cleanup.
 */
export function useMediaCapture(options: UseMediaCaptureOptions): UseMediaCaptureReturn {
    const allowFallback = options.allowFileFallback !== false;
    const includeAudio = options.kind === 'audio' ? true : options.includeAudio === true;

    const state = shallowRef<CaptureState>('idle');
    const stream = shallowRef<MediaStream | null>(null);
    const devices = shallowRef<readonly CaptureDeviceOption[]>([]);
    const activeFacingMode = shallowRef<'user' | 'environment'>(
        options.facingMode ?? 'environment',
    );
    const activeDeviceId = shallowRef<string | null>(null);
    const error = shallowRef<string | null>(null);
    const errorMessage = shallowRef<string | null>(null);
    const fallbackReason = shallowRef<CaptureFallbackReason>(null);
    const announcement = shallowRef<string>('');

    let disposed = false;
    let requestSeq = 0;
    let trackCleanupFns: Array<() => void> = [];
    let visibilityAttached = false;

    function setState(next: CaptureState): void {
        if (disposed || state.value === next) {
            return;
        }
        state.value = next;
        options.onStateChange?.(next);
    }

    function announce(message: string): void {
        if (!disposed) {
            announcement.value = message;
        }
    }

    function releaseTracks(): void {
        for (const cleanup of trackCleanupFns) {
            cleanup();
        }
        trackCleanupFns = [];

        const current = stream.value;
        stream.value = null;
        if (current !== null) {
            for (const track of current.getTracks()) {
                try {
                    track.stop();
                } catch {
                    // Ignore track stop failures during teardown.
                }
            }
        }
    }

    function stopStreamTracks(target: MediaStream): void {
        for (const track of target.getTracks()) {
            try {
                track.stop();
            } catch {
                // Ignore track stop failures.
            }
        }
    }

    function handleVisibilityChange(): void {
        if (disposed || typeof document === 'undefined') {
            return;
        }
        if (document.visibilityState !== 'hidden') {
            return;
        }
        if (stream.value === null) {
            return;
        }

        const recordingNow =
            options.isRecording !== undefined
                ? toValue(options.isRecording)
                : state.value === 'recording' || state.value === 'paused';

        if (recordingNow) {
            options.onHiddenWhileRecording?.();
        }

        releaseTracks();
        if (!recordingNow && (state.value === 'ready' || state.value === 'requesting')) {
            setState('idle');
            announce('Capture paused because the page was hidden.');
        }
    }

    function attachVisibilityListener(): void {
        if (visibilityAttached || typeof document === 'undefined') {
            return;
        }
        document.addEventListener('visibilitychange', handleVisibilityChange);
        visibilityAttached = true;
    }

    function detachVisibilityListener(): void {
        if (!visibilityAttached || typeof document === 'undefined') {
            return;
        }
        document.removeEventListener('visibilitychange', handleVisibilityChange);
        visibilityAttached = false;
    }

    function attachTrackEndedListeners(nextStream: MediaStream): void {
        for (const track of nextStream.getTracks()) {
            const onEnded = (): void => {
                if (disposed || stream.value !== nextStream) {
                    return;
                }
                releaseTracks();
                options.onTrackEnded?.();
                announce('Media device disconnected.');
            };
            if (typeof track.addEventListener === 'function') {
                track.addEventListener('ended', onEnded, { once: true });
                trackCleanupFns.push(() => {
                    track.removeEventListener('ended', onEnded);
                });
            }
        }
    }

    async function refreshDevices(): Promise<void> {
        if (
            options.kind === 'audio' ||
            typeof navigator === 'undefined' ||
            typeof navigator.mediaDevices?.enumerateDevices !== 'function'
        ) {
            return;
        }
        try {
            const list = await navigator.mediaDevices.enumerateDevices();
            if (disposed) {
                return;
            }
            const videoInputs = list
                .filter((device) => device.kind === 'videoinput')
                .map((device, idx) => ({
                    deviceId: device.deviceId,
                    label: device.label || `Camera ${idx + 1}`,
                }));
            devices.value = videoInputs;
        } catch {
            // Device enumeration is progressive enhancement only.
        }
    }

    function useFallback(reason: CaptureFallbackReason = 'manual'): void {
        releaseTracks();
        fallbackReason.value = reason;
        setState('fallback');
    }

    function handleCaptureError(err: unknown): void {
        const name = getErrorName(err);
        error.value = name;
        errorMessage.value = mapGuidanceMessage(name, options.kind);
        options.onError?.(name);

        if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
            fallbackReason.value = 'denied';
            setState('denied');
            announce(errorMessage.value);
            if (allowFallback) {
                setState('fallback');
            }
            return;
        }

        if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
            fallbackReason.value = 'unavailable';
            setState('unavailable');
            announce(errorMessage.value);
            if (allowFallback) {
                setState('fallback');
            }
            return;
        }

        if (name === 'NotReadableError' || name === 'TrackStartError') {
            fallbackReason.value = 'unavailable';
            setState('unavailable');
            announce(errorMessage.value);
            return;
        }

        fallbackReason.value = 'unsupported';
        setState('unavailable');
        announce(errorMessage.value);
        if (allowFallback) {
            setState('fallback');
        }
    }

    async function requestPermission(deviceIdOverride?: string | null): Promise<MediaStream | null> {
        if (disposed) {
            return null;
        }
        if (!isMediaDevicesAvailable()) {
            const unsupportedName =
                typeof window !== 'undefined' && window.isSecureContext === false
                    ? 'InsecureContext'
                    : 'NotSupportedError';
            error.value = unsupportedName;
            errorMessage.value = mapGuidanceMessage(unsupportedName, options.kind);
            options.onError?.(unsupportedName);
            fallbackReason.value = 'unsupported';
            setState('unavailable');
            if (allowFallback) {
                setState('fallback');
            }
            return null;
        }

        const seq = ++requestSeq;
        error.value = null;
        errorMessage.value = null;
        fallbackReason.value = null;
        releaseTracks();
        setState('requesting');
        attachVisibilityListener();

        const targetDeviceId =
            deviceIdOverride !== undefined ? deviceIdOverride : activeDeviceId.value;

        let acquired: MediaStream;
        try {
            const constraints = buildConstraints(
                options.kind,
                activeFacingMode.value,
                options.idealResolution,
                includeAudio,
                options.constraints,
                targetDeviceId,
                false,
            );
            acquired = await navigator.mediaDevices.getUserMedia(constraints);
        } catch (err) {
            const errName = getErrorName(err);
            if (errName === 'OverconstrainedError' || errName === 'ConstraintNotSatisfiedError') {
                try {
                    const relaxedConstraints = buildConstraints(
                        options.kind,
                        activeFacingMode.value,
                        options.idealResolution,
                        includeAudio,
                        options.constraints,
                        null,
                        true,
                    );
                    acquired = await navigator.mediaDevices.getUserMedia(relaxedConstraints);
                } catch (retryErr) {
                    if (seq !== requestSeq || disposed) {
                        return null;
                    }
                    handleCaptureError(retryErr);
                    return null;
                }
            } else {
                if (seq !== requestSeq || disposed) {
                    return null;
                }
                handleCaptureError(err);
                return null;
            }
        }

        // Prevent leaked hardware tracks if unmounted or stopped while awaiting permission.
        if (seq !== requestSeq || disposed) {
            stopStreamTracks(acquired);
            return null;
        }

        stream.value = acquired;
        attachTrackEndedListeners(acquired);
        await refreshDevices();
        setState('ready');
        announce(
            options.kind === 'audio' ? 'Microphone ready.' : 'Camera ready.',
        );
        return acquired;
    }

    async function startFlow(): Promise<void> {
        if (disposed) {
            return;
        }
        if (!isMediaDevicesAvailable()) {
            await requestPermission();
            return;
        }

        if (
            typeof navigator !== 'undefined' &&
            typeof navigator.permissions?.query === 'function'
        ) {
            try {
                const names = buildPermissionNames(options.kind, includeAudio);
                const statuses = await Promise.all(
                    names.map((name) => navigator.permissions.query({ name })),
                );
                if (disposed) {
                    return;
                }
                if (statuses.every((entry) => entry.state === 'granted')) {
                    await requestPermission();
                    return;
                }
                if (statuses.some((entry) => entry.state === 'denied')) {
                    const deniedName = 'NotAllowedError';
                    error.value = deniedName;
                    errorMessage.value = mapGuidanceMessage(deniedName, options.kind);
                    options.onError?.(deniedName);
                    fallbackReason.value = 'denied';
                    setState('denied');
                    announce(errorMessage.value);
                    if (allowFallback) {
                        setState('fallback');
                    }
                    return;
                }
            } catch {
                // Permission query is not universally supported; show explainer card.
            }
        }

        setState('explaining');
    }

    async function switchCamera(): Promise<MediaStream | null> {
        if (options.kind === 'audio' || disposed) {
            return null;
        }

        if (devices.value.length === 0) {
            await refreshDevices();
        }

        const list = devices.value;
        if (list.length > 1) {
            const currentIdx = list.findIndex((d) => d.deviceId === activeDeviceId.value);
            const nextDevice = list[(currentIdx + 1) % list.length];
            if (nextDevice) {
                activeDeviceId.value = nextDevice.deviceId;
                return await requestPermission(nextDevice.deviceId);
            }
        }

        activeDeviceId.value = null;
        activeFacingMode.value =
            activeFacingMode.value === 'environment' ? 'user' : 'environment';
        return await requestPermission(null);
    }

    function stop(stopOptions?: { nextState?: CaptureState }): void {
        requestSeq += 1;
        releaseTracks();
        if (stopOptions?.nextState !== undefined) {
            setState(stopOptions.nextState);
        } else if (state.value === 'ready' || state.value === 'requesting') {
            setState('idle');
        }
    }

    function reset(): void {
        requestSeq += 1;
        releaseTracks();
        error.value = null;
        errorMessage.value = null;
        fallbackReason.value = null;
        announcement.value = '';
        setState('idle');
    }

    function dispose(): void {
        if (disposed) {
            return;
        }
        disposed = true;
        requestSeq += 1;
        releaseTracks();
        detachVisibilityListener();
    }

    if (options.active !== undefined) {
        watch(
            () => toValue(options.active),
            (isActive) => {
                if (!isActive) {
                    if (state.value === 'recording' || state.value === 'paused') {
                        options.onHiddenWhileRecording?.();
                    }
                    stop();
                }
            },
        );
    }

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        state: readonly(state),
        // Use computed() instead of readonly() so native MediaStream is never wrapped in a Proxy.
        stream: computed(() => stream.value),
        devices: computed(() => devices.value),
        activeFacingMode: readonly(activeFacingMode),
        activeDeviceId: readonly(activeDeviceId),
        error: readonly(error),
        errorMessage: readonly(errorMessage),
        fallbackReason: readonly(fallbackReason),
        announcement: readonly(announcement),
        startFlow,
        requestPermission,
        switchCamera,
        setState,
        useFallback,
        stop,
        reset,
        dispose,
    };
}

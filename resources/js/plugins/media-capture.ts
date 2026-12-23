import FormAudioRecorder from './media-capture/FormAudioRecorder.vue';
import FormCameraCapture from './media-capture/FormCameraCapture.vue';
import FormVideoRecorder from './media-capture/FormVideoRecorder.vue';
import {
    useMediaCapture,
    type AudioRecorderConfig,
    type CameraCaptureConfig,
    type CaptureDeviceOption,
    type CaptureFallbackReason,
    type CaptureKind,
    type CaptureState,
    type UseMediaCaptureOptions,
    type UseMediaCaptureReturn,
    type VideoRecorderConfig,
} from './media-capture/useMediaCapture';
import {
    FILE_SIZE_LIMIT_FRACTION,
    TEN_SECONDS_WARNING_MESSAGE,
    buildCaptureFilename,
    formatMediaDuration,
    resolveMediaExtension,
    selectSupportedMimeType,
    useMediaRecorder,
    type RecorderState,
    type UseMediaRecorderOptions,
    type UseMediaRecorderReturn,
} from './media-capture/useMediaRecorder';

export const mediaCapturePluginComponents = {
    'camera-capture': FormCameraCapture,
    'audio-recorder': FormAudioRecorder,
    'video-recorder': FormVideoRecorder,
} as const;

export {
    FormCameraCapture,
    FormAudioRecorder,
    FormVideoRecorder,
    useMediaCapture,
    useMediaRecorder,
    buildCaptureFilename,
    formatMediaDuration,
    resolveMediaExtension,
    selectSupportedMimeType,
    TEN_SECONDS_WARNING_MESSAGE,
    FILE_SIZE_LIMIT_FRACTION,
};

export type {
    AudioRecorderConfig,
    CameraCaptureConfig,
    CaptureDeviceOption,
    CaptureFallbackReason,
    CaptureKind,
    CaptureState,
    RecorderState,
    UseMediaCaptureOptions,
    UseMediaCaptureReturn,
    UseMediaRecorderOptions,
    UseMediaRecorderReturn,
    VideoRecorderConfig,
};

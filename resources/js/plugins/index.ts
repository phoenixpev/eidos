import type { Component } from 'vue';
import { addressPluginComponents } from './address';
import { annotatorPluginComponents } from './annotator';
import { codeEditorPluginComponents } from './code-editor';
import { inputPluginComponents } from './inputs';
import { locationPluginComponents } from './location';
import { MarkdownEditorField } from './markdown';
import { matrixPluginComponents } from './matrix';
import { mediaCapturePluginComponents } from './media-capture';
import { paymentPluginComponents } from './payment-stripe';
import { phonePluginComponents } from './phone';
import { recurrencePluginComponents } from './recurrence';
import { RichTextField } from './rich-text';
import { SignatureField } from './signature';

export {
    ColorPickerField,
    KeyValueField,
    OtpInputField,
    RankingField,
    RatingField,
    SliderField,
    inputPluginComponents,
} from './inputs';

export {
    MatrixField,
    computeMatrixSummary,
    formatMatrixSummary,
    matrixPluginComponents,
    type MatrixColumnSchema,
    type MatrixColumnType,
    type MatrixRowDef,
    type MatrixSummaryType,
} from './matrix';

export {
    ImageCropModal,
    CROP_MIN_ZOOM,
    CROP_MAX_ZOOM,
    CROP_ZOOM_STEP,
    DEFAULT_CROP_ASPECT_TOLERANCE,
    MAX_EXPORT_DIMENSION,
    MAX_EXPORT_PIXELS,
    computeCropRect,
    clampExportDimensions,
    getRotatedDimensions,
    clampCropPan,
    resolveCropOutputType,
    buildCroppedFilename,
    cropperPluginComponents,
    type ImageCropModalProps,
    type CropGeometryInput,
    type CropRect,
    type CropOutputMime,
} from './cropper';

export {
    RichTextField,
    MASTER_ALLOWED_TAGS,
    escapeHtml,
    sanitizeHtml,
    sanitizeImageUrl,
    sanitizeLinkUrl,
    sanitizeSignatureSvg,
    type RichTextMentionConfig,
} from './rich-text';

export { MarkdownEditorField, renderSafeMarkdown } from './markdown';

export {
    SignatureField,
    type SignatureFormat,
    type SignatureValue,
} from './signature';

export {
    FormPhoneInput,
    usePhoneInput,
    phonePluginComponents,
    type CountryPhoneMetadata,
    type LocalizedCountryOption,
    type UsePhoneInputOptions,
    type UsePhoneInputReturn,
} from './phone';

export {
    FormAddressSearch,
    generateAddressSessionToken,
    useAddressLookup,
    addressPluginComponents,
    type UseAddressLookupOptions,
    type UseAddressLookupReturn,
} from './address';

export {
    FormLocationPicker,
    LeafletMapAdapter,
    MapLibreMapAdapter,
    getMapAdapter,
    registerMapAdapter,
    resolveMapAdapterFromRegistry,
    useLocationPicker,
    locationPluginComponents,
    type LocationPickerStatus,
    type UseLocationPickerOptions,
    type UseLocationPickerReturn,
} from './location';

export {
    FormPaymentField,
    formatMinorAmount,
    usePaymentField,
    paymentPluginComponents,
    type PaymentSubmitInterceptor,
    type RegisterSubmitInterceptorFn,
    type StripeInstanceLike,
    type StripeLoadFn,
    type UsePaymentFieldOptions,
    type UsePaymentFieldReturn,
} from './payment-stripe';

export {
    FormCodeEditor,
    getUtf8ByteLength,
    lintJsonSource,
    useCodeEditor,
    codeEditorPluginComponents,
    type CodeMirrorBundle,
    type CodeMirrorEditorViewLike,
    type CodeMirrorLoader,
    type UseCodeEditorOptions,
    type UseCodeEditorReturn,
} from './code-editor';

export {
    FormRecurrenceField,
    expandOccurrences,
    localEndOfDayToUtcUntil,
    parseICalendar,
    parseRrule,
    serializeRrule,
    summarizeRecurrence,
    toICalendar,
    useRecurrence,
    validateRecurrenceRule,
    recurrencePluginComponents,
    type ExpandedOccurrence,
    type ParsedRrule,
    type RecurrenceBuilderState,
    type RecurrenceEndMode,
    type RecurrenceMonthlyMode,
    type SummarizeRecurrenceOptions,
    type UseRecurrenceOptions,
    type UseRecurrenceReturn,
    type WeekdayCode,
} from './recurrence';

export {
    useResumableUpload,
    createTusClient,
    createS3MultipartClient,
    createUploadIndexedDbStore,
    computeFileFingerprint,
    computeChunkChecksumHeader,
    encodeTusMetadata,
    parseTusOffset,
    buildUploadStoreKey,
    TUS_RESUMABLE_VERSION,
    TUS_OFFSET_CONTENT_TYPE,
    UPLOAD_INDEXED_DB_NAME,
    UPLOAD_INDEXED_DB_STORE,
    resumablePluginHelpers,
    type PendingResumeBanner,
    type ResumableConfig,
    type ResumableProgress,
    type ResumableProtocol,
    type ResumableSessionRecord,
    type TempUploadMeta,
    type TempUploadResponse,
    type S3BeginParams,
    type S3BeginResponse,
    type S3CompleteResponse,
    type S3MultipartClient,
    type S3MultipartClientOptions,
    type S3PresignPartRequest,
    type S3PresignedPart,
    type S3SessionStatusResponse,
    type S3UploadedPart,
    type S3UploadPartsOptions,
    type TusChecksumAlgorithm,
    type TusClient,
    type TusClientOptions,
    type TusCreateOptions,
    type TusCreateResult,
    type TusHeadResult,
    type TusPatchOptions,
    type TusPatchResult,
    type TusResultResponse,
    type UploadIndexedDbRecord,
    type UploadIndexedDbStore,
    type UploadIndexedDbStoreOptions,
    type UseResumableUploadOptions,
    type UseResumableUploadReturn,
} from './resumable';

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
    mediaCapturePluginComponents,
    type AudioRecorderConfig,
    type CameraCaptureConfig,
    type CaptureDeviceOption,
    type CaptureFallbackReason,
    type CaptureKind,
    type CaptureState,
    type RecorderState,
    type UseMediaCaptureOptions,
    type UseMediaCaptureReturn,
    type UseMediaRecorderOptions,
    type UseMediaRecorderReturn,
    type VideoRecorderConfig,
} from './media-capture';

export {
    FormImageAnnotator,
    useImageAnnotator,
    ANNOTATION_COLOR_LABELS,
    ANNOTATION_TOOL_LABELS,
    DEFAULT_ANNOTATION_COLORS,
    DEFAULT_ANNOTATION_TOOLS,
    DEFAULT_MAX_SHAPES,
    DEFAULT_NUDGE_FRACTION,
    DEFAULT_RESIZE_FACTOR,
    HARD_MAX_SHAPES,
    MAX_HISTORY_SIZE,
    MAX_PEN_POINTS,
    MAX_PREVIEW_SIDE,
    MAX_TEXT_LENGTH,
    clampShapeToBounds,
    cloneAnnotationLayer,
    cloneShape,
    countAnnotationsLabel,
    describeAnnotationShape,
    getColorLabel,
    scaleShape,
    translateShape,
    annotatorPluginComponents,
    type AnnotatableSchema,
    type AnnotatedImageWire,
    type AnnotationLayer,
    type AnnotationShape,
    type AnnotationTool,
    type ImageAnnotationMeta,
    type NudgeDirection,
    type ResizeAction,
    type UseImageAnnotatorOptions,
    type UseImageAnnotatorReturn,
} from './annotator';

export const pluginFieldComponents = {
    ...inputPluginComponents,
    ...matrixPluginComponents,
    ...phonePluginComponents,
    ...addressPluginComponents,
    ...locationPluginComponents,
    ...paymentPluginComponents,
    ...codeEditorPluginComponents,
    ...recurrencePluginComponents,
    ...mediaCapturePluginComponents,
    ...annotatorPluginComponents,
    'rich-text': RichTextField,
    markdown: MarkdownEditorField,
    signature: SignatureField,
} satisfies Record<string, Component>;

export function createPluginFields(): Record<string, Component> {
    return { ...pluginFieldComponents };
}

import ImageCropModal, {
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
    type ImageCropModalProps,
    type CropGeometryInput,
    type CropRect,
    type CropOutputMime,
} from './cropper/ImageCropModal.vue';

export const cropperPluginComponents = {
    'image-crop-modal': ImageCropModal,
} as const;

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
};
export type {
    ImageCropModalProps,
    CropGeometryInput,
    CropRect,
    CropOutputMime,
};

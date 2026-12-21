import type { Component } from 'vue';
import { inputPluginComponents } from './inputs';
import { MarkdownEditorField } from './markdown';
import { matrixPluginComponents } from './matrix';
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

export const pluginFieldComponents = {
    ...inputPluginComponents,
    ...matrixPluginComponents,
    'rich-text': RichTextField,
    markdown: MarkdownEditorField,
    signature: SignatureField,
} satisfies Record<string, Component>;

export function createPluginFields(): Record<string, Component> {
    return { ...pluginFieldComponents };
}

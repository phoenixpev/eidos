export interface RichTextMentionConfig {
    endpoint: string;
    trigger?: string;
    minChars?: number;
    debounceMs?: number;
}

export { default as RichTextField } from './fields/RichTextField.vue';
export {
    MASTER_ALLOWED_TAGS,
    escapeHtml,
    sanitizeHtml,
    sanitizeImageUrl,
    sanitizeLinkUrl,
    sanitizeSignatureSvg,
} from './shared/sanitizeHtml';

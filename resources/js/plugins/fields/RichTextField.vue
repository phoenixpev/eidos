<script setup lang="ts">
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    shallowRef,
    useTemplateRef,
    watch,
} from 'vue';
import FieldWrapper from '../../components/fields/shared/FieldWrapper.vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import { formFetch, isAbortError } from '../../engine/http';
import { sanitizeSameOriginUrl } from '../../engine/urlSafety';
import type { FieldComponentProps, OptionItem, RemoteOptionsResponse } from '../../types';
import type { RichTextMentionConfig } from '../rich-text';
import {
    MASTER_ALLOWED_TAGS,
    sanitizeHtml,
    sanitizeImageUrl,
    sanitizeLinkUrl,
} from '../shared/sanitizeHtml';

type FormatKey =
    | 'bold'
    | 'italic'
    | 'underline'
    | 'strike'
    | 'heading'
    | 'ul'
    | 'ol'
    | 'blockquote'
    | 'code'
    | 'link'
    | 'image';

interface ToolbarButtonDef {
    key: FormatKey;
    label: string;
    shortLabel: string;
}

const TOOLBAR_DEFS: Record<FormatKey, ToolbarButtonDef> = {
    bold: { key: 'bold', label: 'Bold', shortLabel: 'B' },
    italic: { key: 'italic', label: 'Italic', shortLabel: 'I' },
    underline: { key: 'underline', label: 'Underline', shortLabel: 'U' },
    strike: { key: 'strike', label: 'Strikethrough', shortLabel: 'S' },
    heading: { key: 'heading', label: 'Heading', shortLabel: 'H2' },
    ul: { key: 'ul', label: 'Bullet list', shortLabel: '•' },
    ol: { key: 'ol', label: 'Numbered list', shortLabel: '1.' },
    blockquote: { key: 'blockquote', label: 'Blockquote', shortLabel: '“' },
    code: { key: 'code', label: 'Inline code', shortLabel: '</>' },
    link: { key: 'link', label: 'Insert link', shortLabel: 'Link' },
    image: { key: 'image', label: 'Insert image', shortLabel: 'Img' },
};

const INLINE_FORMAT_TAGS: Partial<Record<FormatKey, readonly string[]>> = {
    bold: ['strong', 'b'],
    italic: ['em', 'i'],
    underline: ['u'],
    strike: ['s'],
    code: ['code'],
};

const BLOCK_FORMAT_TAGS: Partial<Record<FormatKey, readonly string[]>> = {
    heading: ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'],
    blockquote: ['blockquote'],
    ul: ['ul'],
    ol: ['ol'],
};

const DEFAULT_TOOLBAR: readonly FormatKey[] = [
    'bold',
    'italic',
    'underline',
    'strike',
    'heading',
    'ul',
    'ol',
    'blockquote',
    'code',
    'link',
];

const MAX_DIMENSION = 4096;
const MAX_PASTED_HTML_LENGTH = 1_000_000;
const IMAGE_STEP_PX = 16;

const props = defineProps<FieldComponentProps<string | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: string | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const editorRef = useTemplateRef<HTMLDivElement>('editorEl');

const labelId = computed(() => `${props.id}-label`);
const mentionListboxId = computed(() => `${props.id}-mentions-listbox`);
const linkInputId = computed(() => `${props.id}-link-url`);
const imageUrlInputId = computed(() => `${props.id}-image-url`);
const imageAltInputId = computed(() => `${props.id}-image-alt`);
const imageWidthRangeId = computed(() => `${props.id}-image-width`);

const allowImages = computed(() => props.field.props.allowImages !== false);

const effectiveAllowedTags = computed<readonly string[]>(() => {
    const raw = props.field.props.allowedTags;
    const base = Array.isArray(raw)
        ? raw.filter((tag): tag is string => typeof tag === 'string')
        : Array.from(MASTER_ALLOWED_TAGS);
    return allowImages.value
        ? base
        : base.filter((tag) => tag.trim().toLowerCase() !== 'img');
});

const minImageWidth = computed<number>(() => {
    const raw = props.field.props.minImageWidth;
    const value = typeof raw === 'number' && Number.isFinite(raw) ? Math.round(raw) : 120;
    return Math.min(MAX_DIMENSION, Math.max(1, value));
});

const maxImageWidth = computed<number>(() => {
    const raw = props.field.props.maxImageWidth;
    const value = typeof raw === 'number' && Number.isFinite(raw) ? Math.round(raw) : 1200;
    return Math.min(MAX_DIMENSION, Math.max(minImageWidth.value, value));
});

const toolbarButtons = computed<ToolbarButtonDef[]>(() => {
    const rawToolbar = props.field.props.toolbar;
    const keys: FormatKey[] = Array.isArray(rawToolbar)
        ? rawToolbar.filter(
              (item): item is FormatKey =>
                  typeof item === 'string' && Object.prototype.hasOwnProperty.call(TOOLBAR_DEFS, item),
          )
        : allowImages.value
          ? [...DEFAULT_TOOLBAR, 'image']
          : [...DEFAULT_TOOLBAR];

    return keys
        .filter((key) => key !== 'image' || allowImages.value)
        .map((key) => TOOLBAR_DEFS[key]);
});

const mentionConfig = computed<RichTextMentionConfig | null>(() => {
    const raw = props.field.props.mentions;
    if (!raw || typeof raw !== 'object') {
        return null;
    }
    const candidate = raw as Partial<RichTextMentionConfig>;
    if (typeof candidate.endpoint !== 'string' || candidate.endpoint.trim().length === 0) {
        return null;
    }
    return {
        endpoint: candidate.endpoint,
        trigger:
            typeof candidate.trigger === 'string' && candidate.trigger.length > 0
                ? candidate.trigger
                : '@',
        minChars:
            typeof candidate.minChars === 'number' && Number.isFinite(candidate.minChars)
                ? Math.max(0, Math.floor(candidate.minChars))
                : 1,
        debounceMs:
            typeof candidate.debounceMs === 'number' && Number.isFinite(candidate.debounceMs)
                ? Math.max(0, Math.floor(candidate.debounceMs))
                : 200,
    };
});

const isEditable = computed(() => !props.disabled && !props.readonly);

const activeFormats = ref<Set<FormatKey>>(new Set());
const linkPanelOpen = shallowRef(false);
const linkUrlInput = shallowRef('');
const linkError = shallowRef<string | null>(null);

const imagePanelOpen = shallowRef(false);
const imageUrlInput = shallowRef('');
const imageAltInput = shallowRef('');
const imageError = shallowRef<string | null>(null);

const selectedImageEl = shallowRef<HTMLImageElement | null>(null);
const selectedImageWidth = shallowRef<number>(320);
const selectedImageHeight = shallowRef<number | null>(null);
const selectedImageRatio = shallowRef<number | null>(null);

const mentionsOpen = shallowRef(false);
const mentionLoading = shallowRef(false);
const mentionError = shallowRef<string | null>(null);
const mentionItems = ref<OptionItem[]>([]);
const activeMentionIndex = shallowRef(0);
const activeMentionQuery = shallowRef('');

const activeMentionId = computed<string | undefined>(() => {
    if (!mentionsOpen.value || mentionItems.value.length === 0) {
        return undefined;
    }
    return `${mentionListboxId.value}-opt-${activeMentionIndex.value}`;
});

const imageSizeLabel = computed(() =>
    selectedImageHeight.value !== null
        ? `${selectedImageWidth.value} × ${selectedImageHeight.value} px`
        : `${selectedImageWidth.value} px`,
);

let savedSelectionRange: Range | null = null;
let mentionAbort: AbortController | null = null;
let mentionTimer: ReturnType<typeof setTimeout> | null = null;
let mentionRequestSeq = 0;
let mentionTriggerState: { textNode: Text; startOffset: number; endOffset: number } | null = null;
let lastEmittedValue: string | null | undefined = undefined;
let isUnmounted = false;

function clampImageWidth(value: number): number {
    if (!Number.isFinite(value)) {
        return minImageWidth.value;
    }
    return Math.min(maxImageWidth.value, Math.max(minImageWidth.value, Math.round(value)));
}

function clampImageDimension(value: number): number {
    if (!Number.isFinite(value)) {
        return 1;
    }
    return Math.min(MAX_DIMENSION, Math.max(1, Math.round(value)));
}

function normalizeEmittedValue(cleanHtml: string): string | null {
    return cleanHtml.trim().length === 0 ? null : cleanHtml;
}

function emitNormalized(cleanHtml: string): void {
    const normalized = normalizeEmittedValue(cleanHtml);
    lastEmittedValue = normalized;
    emit('update:modelValue', normalized);
}

function writeSanitizedDom(
    el: HTMLElement,
    rawHtml: string | null | undefined,
    options: { scrubIfUnsafe?: boolean } = {},
): string {
    const clean = sanitizeHtml(rawHtml ?? '', effectiveAllowedTags.value);
    const selectedIdx =
        selectedImageEl.value && el.contains(selectedImageEl.value)
            ? Array.from(el.querySelectorAll('img')).indexOf(selectedImageEl.value)
            : -1;

    if (options.scrubIfUnsafe) {
        const comparableRaw = el.innerHTML.replace(/ data-selected="true"/g, '');
        if (comparableRaw === clean) {
            return clean;
        }
    } else {
        const currentClean = sanitizeHtml(el.innerHTML, effectiveAllowedTags.value);
        if (currentClean === clean) {
            return clean;
        }
    }

    if (typeof DOMParser === 'undefined') {
        el.textContent = clean;
        return clean;
    }

    const parsed = new DOMParser().parseFromString(clean, 'text/html');
    const nodes: Node[] = [];
    for (let i = 0; i < parsed.body.childNodes.length; i += 1) {
        const child = parsed.body.childNodes[i];
        if (child) {
            nodes.push(document.importNode(child, true));
        }
    }
    el.replaceChildren(...nodes);

    if (selectedIdx >= 0) {
        const restored = el.querySelectorAll('img')[selectedIdx] ?? null;
        if (restored) {
            selectedImageEl.value = restored;
            restored.setAttribute('data-selected', 'true');
        } else {
            clearSelectedImage();
        }
    }

    return clean;
}

function scrubAndEmitContent(): void {
    const el = editorRef.value;
    if (!el) {
        return;
    }
    const clean = writeSanitizedDom(el, el.innerHTML, { scrubIfUnsafe: true });
    emitNormalized(clean);
}

function scrubUnsafeAndEmit(): void {
    const el = editorRef.value;
    if (!el) {
        return;
    }
    const comparableRaw = el.innerHTML.replace(/ data-selected="true"/g, '');
    const clean = writeSanitizedDom(el, el.innerHTML, { scrubIfUnsafe: true });
    if (comparableRaw !== clean) {
        emitNormalized(clean);
    }
}

function emitCurrentContent(): void {
    const el = editorRef.value;
    if (!el) {
        return;
    }
    const clean = sanitizeHtml(el.innerHTML, effectiveAllowedTags.value);
    emitNormalized(clean);
}

function getEditorSelectionRange(): Range | null {
    const el = editorRef.value;
    if (!el || typeof window === 'undefined') {
        return null;
    }
    const selection = window.getSelection();
    if (!selection || selection.rangeCount === 0) {
        return null;
    }
    const range = selection.getRangeAt(0);
    if (!el.contains(range.commonAncestorContainer)) {
        return null;
    }
    return range;
}

function saveCurrentSelection(): void {
    const range = getEditorSelectionRange();
    if (range) {
        savedSelectionRange = range.cloneRange();
    }
}

function restoreSavedSelection(): Range | null {
    const el = editorRef.value;
    if (!el || !savedSelectionRange || typeof window === 'undefined') {
        return null;
    }
    if (!el.contains(savedSelectionRange.commonAncestorContainer)) {
        return null;
    }
    const selection = window.getSelection();
    if (!selection) {
        return null;
    }
    selection.removeAllRanges();
    selection.addRange(savedSelectionRange);
    return savedSelectionRange;
}

function findAncestorTag(node: Node | null, tags: readonly string[]): HTMLElement | null {
    const el = editorRef.value;
    if (!el) {
        return null;
    }
    let current: Node | null = node;
    while (current && current !== el) {
        if (current.nodeType === 1) {
            const htmlEl = current as HTMLElement;
            if (tags.includes(htmlEl.tagName.toLowerCase())) {
                return htmlEl;
            }
        }
        current = current.parentNode;
    }
    return null;
}

function findImageAtRange(range: Range): HTMLImageElement | null {
    const el = editorRef.value;
    if (!el || !allowImages.value || !isEditable.value) {
        return null;
    }
    const ancestor = range.commonAncestorContainer;
    if (ancestor.nodeType === 1 && (ancestor as Element).tagName.toLowerCase() === 'img') {
        return el.contains(ancestor) ? (ancestor as HTMLImageElement) : null;
    }
    const container = range.startContainer;
    if (container.nodeType === 1) {
        const children = container.childNodes;
        const atOffset = children[range.startOffset];
        if (
            atOffset &&
            atOffset.nodeType === 1 &&
            (atOffset as Element).tagName.toLowerCase() === 'img'
        ) {
            return el.contains(atOffset) ? (atOffset as HTMLImageElement) : null;
        }
        if (range.collapsed && range.startOffset > 0) {
            const beforeOffset = children[range.startOffset - 1];
            if (
                beforeOffset &&
                beforeOffset.nodeType === 1 &&
                (beforeOffset as Element).tagName.toLowerCase() === 'img'
            ) {
                return el.contains(beforeOffset) ? (beforeOffset as HTMLImageElement) : null;
            }
        }
    } else if (container.nodeType === 3 && range.collapsed) {
        const textLen = container.nodeValue?.length ?? 0;
        if (
            range.startOffset === textLen &&
            container.nextSibling &&
            container.nextSibling.nodeType === 1 &&
            (container.nextSibling as Element).tagName.toLowerCase() === 'img'
        ) {
            return el.contains(container.nextSibling)
                ? (container.nextSibling as HTMLImageElement)
                : null;
        }
        if (
            range.startOffset === 0 &&
            container.previousSibling &&
            container.previousSibling.nodeType === 1 &&
            (container.previousSibling as Element).tagName.toLowerCase() === 'img'
        ) {
            return el.contains(container.previousSibling)
                ? (container.previousSibling as HTMLImageElement)
                : null;
        }
    }
    return null;
}

function syncActiveFormatsFromSelection(): void {
    const range = getEditorSelectionRange();
    if (!range) {
        return;
    }
    const next = new Set<FormatKey>();
    for (const [key, tags] of Object.entries(INLINE_FORMAT_TAGS) as Array<
        [FormatKey, readonly string[]]
    >) {
        if (findAncestorTag(range.startContainer, tags)) {
            next.add(key);
        }
    }
    for (const [key, tags] of Object.entries(BLOCK_FORMAT_TAGS) as Array<
        [FormatKey, readonly string[]]
    >) {
        if (findAncestorTag(range.startContainer, tags)) {
            next.add(key);
        }
    }
    if (findAncestorTag(range.startContainer, ['a'])) {
        next.add('link');
    }
    activeFormats.value = next;

    const adjacentImg = findImageAtRange(range);
    if (adjacentImg) {
        if (selectedImageEl.value !== adjacentImg) {
            selectImageElement(adjacentImg);
        }
    } else if (selectedImageEl.value) {
        clearSelectedImage();
    }
}

function unwrapElement(target: HTMLElement): void {
    const parent = target.parentNode;
    if (!parent) {
        return;
    }
    while (target.firstChild) {
        parent.insertBefore(target.firstChild, target);
    }
    parent.removeChild(target);
}

function toggleFormat(key: FormatKey): void {
    if (!isEditable.value) {
        return;
    }
    if (key === 'link') {
        if (linkPanelOpen.value) {
            closeLinkPanel(true);
            return;
        }
        saveCurrentSelection();
        imagePanelOpen.value = false;
        linkError.value = null;
        linkPanelOpen.value = true;
        void nextTick(() => {
            if (isUnmounted || !linkPanelOpen.value) {
                return;
            }
            document.getElementById(linkInputId.value)?.focus();
        });
        return;
    }
    if (key === 'image') {
        if (!allowImages.value) {
            return;
        }
        if (imagePanelOpen.value) {
            closeImagePanel(true);
            return;
        }
        saveCurrentSelection();
        linkPanelOpen.value = false;
        imageError.value = null;
        imagePanelOpen.value = true;
        void nextTick(() => {
            if (isUnmounted || !imagePanelOpen.value) {
                return;
            }
            document.getElementById(imageUrlInputId.value)?.focus();
        });
        return;
    }

    const el = editorRef.value;
    if (!el) {
        return;
    }

    const updatedFormats = new Set(activeFormats.value);
    const wasActive = updatedFormats.has(key);
    const inlineTags = INLINE_FORMAT_TAGS[key];
    const blockTags = BLOCK_FORMAT_TAGS[key];
    const range = getEditorSelectionRange();

    if (inlineTags) {
        const primaryTag = inlineTags[0];
        if (range && primaryTag) {
            const existing = findAncestorTag(range.commonAncestorContainer, inlineTags);
            if (existing) {
                unwrapElement(existing);
                updatedFormats.delete(key);
            } else if (!range.collapsed) {
                const wrapper = document.createElement(primaryTag);
                wrapper.appendChild(range.extractContents());
                range.insertNode(wrapper);
                const nextRange = document.createRange();
                nextRange.selectNodeContents(wrapper);
                const selection = window.getSelection();
                selection?.removeAllRanges();
                selection?.addRange(nextRange);
                updatedFormats.add(key);
            } else if (wasActive) {
                updatedFormats.delete(key);
            } else {
                updatedFormats.add(key);
            }
        } else if (wasActive) {
            updatedFormats.delete(key);
        } else {
            updatedFormats.add(key);
        }
    } else if (blockTags) {
        if (key === 'ul' || key === 'ol') {
            const listTag = key;
            const existingList = range ? findAncestorTag(range.startContainer, [listTag]) : null;
            if (existingList) {
                const items = Array.from(existingList.querySelectorAll('li'));
                const parent = existingList.parentNode;
                if (parent) {
                    for (const li of items) {
                        const p = document.createElement('p');
                        while (li.firstChild) {
                            p.appendChild(li.firstChild);
                        }
                        parent.insertBefore(p, existingList);
                    }
                    parent.removeChild(existingList);
                }
                updatedFormats.delete(key);
            } else {
                const list = document.createElement(listTag);
                const li = document.createElement('li');
                if (range && !range.collapsed) {
                    li.appendChild(range.extractContents());
                    list.appendChild(li);
                    range.insertNode(list);
                } else {
                    li.textContent = 'List item';
                    list.appendChild(li);
                    if (range) {
                        range.insertNode(list);
                    } else {
                        el.appendChild(list);
                    }
                }
                updatedFormats.add(key);
            }
        } else {
            const targetTag = key === 'heading' ? 'h2' : 'blockquote';
            const existingBlock = range ? findAncestorTag(range.startContainer, blockTags) : null;
            if (existingBlock) {
                unwrapElement(existingBlock);
                updatedFormats.delete(key);
            } else {
                const block = document.createElement(targetTag);
                if (range && !range.collapsed) {
                    block.appendChild(range.extractContents());
                    range.insertNode(block);
                } else {
                    block.textContent = key === 'heading' ? 'Heading' : 'Quote';
                    if (range) {
                        range.insertNode(block);
                    } else {
                        el.appendChild(block);
                    }
                }
                updatedFormats.add(key);
            }
        }
    }

    activeFormats.value = updatedFormats;
    emitCurrentContent();
}

function closeLinkPanel(returnFocus = true, options: { skipScrub?: boolean } = {}): void {
    savedSelectionRange = null;
    linkPanelOpen.value = false;
    linkError.value = null;
    linkUrlInput.value = '';
    if (!options.skipScrub) {
        scrubUnsafeAndEmit();
    }
    if (returnFocus) {
        editorRef.value?.focus();
    }
}

function insertLink(): void {
    if (!isEditable.value) {
        return;
    }
    const safeHref = sanitizeLinkUrl(linkUrlInput.value);
    if (safeHref === null) {
        linkError.value = 'Enter a valid http://, https://, or mailto: URL.';
        return;
    }

    const el = editorRef.value;
    if (!el) {
        return;
    }

    const anchor = document.createElement('a');
    anchor.setAttribute('href', safeHref);
    anchor.setAttribute('target', '_blank');
    anchor.setAttribute('rel', 'noopener noreferrer');

    const range = restoreSavedSelection();
    if (range) {
        if (!range.collapsed) {
            anchor.appendChild(range.extractContents());
        } else {
            anchor.textContent = safeHref;
        }
        range.insertNode(anchor);
    } else {
        anchor.textContent = safeHref;
        el.appendChild(anchor);
    }

    const nextFormats = new Set(activeFormats.value);
    nextFormats.add('link');
    activeFormats.value = nextFormats;

    closeLinkPanel(true, { skipScrub: true });
    scrubAndEmitContent();
}

function closeImagePanel(returnFocus = true, options: { skipScrub?: boolean } = {}): void {
    savedSelectionRange = null;
    imagePanelOpen.value = false;
    imageError.value = null;
    imageUrlInput.value = '';
    imageAltInput.value = '';
    if (!options.skipScrub) {
        scrubUnsafeAndEmit();
    }
    if (returnFocus) {
        editorRef.value?.focus();
    }
}

function selectImageElement(img: HTMLImageElement): void {
    if (selectedImageEl.value && selectedImageEl.value !== img) {
        selectedImageEl.value.removeAttribute('data-selected');
    }
    selectedImageEl.value = img;
    img.setAttribute('data-selected', 'true');

    const attrWidth = Number(img.getAttribute('width'));
    const attrHeight = Number(img.getAttribute('height'));
    const natWidth = img.naturalWidth;
    const natHeight = img.naturalHeight;

    let ratio: number | null = null;
    if (natWidth > 0 && natHeight > 0) {
        ratio = natHeight / natWidth;
    } else if (
        Number.isFinite(attrWidth) &&
        attrWidth > 0 &&
        Number.isFinite(attrHeight) &&
        attrHeight > 0
    ) {
        ratio = attrHeight / attrWidth;
    }
    selectedImageRatio.value = ratio;

    const initialWidth =
        Number.isFinite(attrWidth) && attrWidth > 0
            ? clampImageWidth(attrWidth)
            : natWidth > 0
              ? clampImageWidth(natWidth)
              : clampImageWidth(320);

    selectedImageWidth.value = initialWidth;
    selectedImageHeight.value =
        ratio !== null
            ? clampImageDimension(initialWidth * ratio)
            : Number.isFinite(attrHeight) && attrHeight > 0
              ? clampImageDimension(attrHeight)
              : null;
}

function clearSelectedImage(): void {
    if (selectedImageEl.value) {
        selectedImageEl.value.removeAttribute('data-selected');
    }
    selectedImageEl.value = null;
    selectedImageRatio.value = null;
    selectedImageHeight.value = null;
}

function insertImage(): void {
    if (!isEditable.value || !allowImages.value) {
        return;
    }
    const safeSrc = sanitizeImageUrl(imageUrlInput.value);
    if (safeSrc === null) {
        imageError.value =
            'Enter a valid http(s)://, relative /, or base64 PNG/JPEG/WEBP/GIF image URL.';
        return;
    }

    const el = editorRef.value;
    if (!el) {
        return;
    }

    const img = document.createElement('img');
    img.setAttribute('src', safeSrc);
    const cleanedAlt = imageAltInput.value.replace(/[\x00-\x1F\x7F]/g, '').trim();
    img.setAttribute('alt', cleanedAlt);
    img.setAttribute('width', String(clampImageWidth(320)));

    const range = restoreSavedSelection();
    if (range) {
        range.collapse(false);
        range.insertNode(img);
    } else {
        el.appendChild(img);
    }

    closeImagePanel(true, { skipScrub: true });
    selectImageElement(img);
    scrubAndEmitContent();
}

function applyImageWidth(nextRawWidth: number): void {
    const img = selectedImageEl.value;
    const el = editorRef.value;
    if (!img || !el || !el.contains(img) || !isEditable.value) {
        clearSelectedImage();
        return;
    }

    const nextWidth = clampImageWidth(nextRawWidth);
    img.setAttribute('width', String(nextWidth));
    selectedImageWidth.value = nextWidth;

    const ratio =
        img.naturalWidth > 0 && img.naturalHeight > 0
            ? img.naturalHeight / img.naturalWidth
            : selectedImageRatio.value;

    if (ratio !== null && Number.isFinite(ratio) && ratio > 0) {
        selectedImageRatio.value = ratio;
        const nextHeight = clampImageDimension(nextWidth * ratio);
        img.setAttribute('height', String(nextHeight));
        selectedImageHeight.value = nextHeight;
    }

    emitCurrentContent();
}

function handleResizeSliderInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    applyImageWidth(Number(target.value));
}

function removeSelectedImage(): void {
    const img = selectedImageEl.value;
    if (!img || !isEditable.value) {
        return;
    }
    img.remove();
    clearSelectedImage();
    emitCurrentContent();
    editorRef.value?.focus();
}

function clearMentionTimer(): void {
    if (mentionTimer !== null) {
        clearTimeout(mentionTimer);
        mentionTimer = null;
    }
}

function abortMentionRequest(): void {
    if (mentionAbort) {
        mentionAbort.abort();
        mentionAbort = null;
    }
}

function closeMentions(): void {
    mentionRequestSeq += 1;
    clearMentionTimer();
    abortMentionRequest();
    mentionsOpen.value = false;
    mentionLoading.value = false;
    mentionError.value = null;
    mentionItems.value = [];
    activeMentionIndex.value = 0;
    activeMentionQuery.value = '';
    mentionTriggerState = null;
}

function detectMentionTrigger(): {
    textNode: Text;
    startOffset: number;
    endOffset: number;
    query: string;
} | null {
    const config = mentionConfig.value;
    if (!config || !isEditable.value) {
        return null;
    }
    const range = getEditorSelectionRange();
    if (!range || !range.collapsed) {
        return null;
    }
    if (range.startContainer.nodeType !== 3) {
        return null;
    }
    const textNode = range.startContainer as Text;
    const textBefore = (textNode.nodeValue ?? '').slice(0, range.startOffset);
    const trigger = config.trigger ?? '@';
    const triggerIndex = textBefore.lastIndexOf(trigger);
    if (triggerIndex === -1) {
        return null;
    }
    const charBefore = triggerIndex > 0 ? textBefore[triggerIndex - 1] ?? '' : '';
    if (charBefore !== '' && !/\s/.test(charBefore)) {
        return null;
    }
    const query = textBefore.slice(triggerIndex + trigger.length);
    if (/\s/.test(query)) {
        return null;
    }
    const minChars = config.minChars ?? 1;
    if (query.length < minChars) {
        return null;
    }
    return {
        textNode,
        startOffset: triggerIndex,
        endOffset: range.startOffset,
        query,
    };
}

async function fetchMentions(query: string): Promise<void> {
    const config = mentionConfig.value;
    if (!config || isUnmounted) {
        return;
    }

    const safeEndpoint = sanitizeSameOriginUrl(config.endpoint);
    if (safeEndpoint === null) {
        mentionsOpen.value = true;
        mentionLoading.value = false;
        mentionItems.value = [];
        mentionError.value = 'Mentions endpoint must be a valid same-origin URL.';
        return;
    }

    abortMentionRequest();
    const controller = new AbortController();
    mentionAbort = controller;
    const seq = ++mentionRequestSeq;

    mentionsOpen.value = true;
    mentionLoading.value = true;
    mentionError.value = null;

    try {
        const contextToken = runtime?.contextToken.value ?? '';
        const response = await formFetch<RemoteOptionsResponse>(safeEndpoint, {
            method: 'POST',
            contextToken,
            signal: controller.signal,
            body: {
                contextToken,
                search: query,
                page: 1,
                perPage: 10,
                dependencies: {},
                selected: [],
            },
        });

        if (isUnmounted || seq !== mentionRequestSeq) {
            return;
        }

        const list = Array.isArray(response?.data) ? response.data : [];
        mentionItems.value = list;
        activeMentionIndex.value = 0;
        mentionError.value = null;
    } catch (err) {
        if (isUnmounted || seq !== mentionRequestSeq || isAbortError(err)) {
            return;
        }
        mentionItems.value = [];
        mentionError.value = err instanceof Error ? err.message : 'Unable to load mentions.';
    } finally {
        if (!isUnmounted && seq === mentionRequestSeq) {
            mentionLoading.value = false;
            if (mentionAbort === controller) {
                mentionAbort = null;
            }
        }
    }
}

function evaluateMentions(): void {
    const detected = detectMentionTrigger();
    if (!detected) {
        if (mentionsOpen.value || mentionTimer !== null || mentionAbort !== null) {
            closeMentions();
        }
        return;
    }

    mentionTriggerState = {
        textNode: detected.textNode,
        startOffset: detected.startOffset,
        endOffset: detected.endOffset,
    };
    activeMentionQuery.value = detected.query;

    clearMentionTimer();
    const delay = mentionConfig.value?.debounceMs ?? 200;
    if (delay === 0) {
        void fetchMentions(detected.query);
    } else {
        mentionTimer = setTimeout(() => {
            mentionTimer = null;
            void fetchMentions(detected.query);
        }, delay);
    }
}

function insertMention(option: OptionItem): void {
    const el = editorRef.value;
    const config = mentionConfig.value;
    if (!el || !config || !isEditable.value) {
        return;
    }

    const trigger = config.trigger ?? '@';
    const chip = document.createElement('span');
    chip.setAttribute('class', 'fb-mention');
    chip.setAttribute('data-mention-id', String(option.value));
    chip.setAttribute('data-mention-label', option.label);
    chip.textContent = `${trigger}${option.label}`;

    const trailingSpace = document.createTextNode(' ');
    const state = mentionTriggerState;

    if (state && el.contains(state.textNode)) {
        const range = document.createRange();
        const maxLen = (state.textNode.nodeValue ?? '').length;
        range.setStart(state.textNode, Math.min(state.startOffset, maxLen));
        range.setEnd(state.textNode, Math.min(state.endOffset, maxLen));
        range.deleteContents();
        range.insertNode(trailingSpace);
        range.insertNode(chip);

        const selection = typeof window !== 'undefined' ? window.getSelection() : null;
        if (selection) {
            const caretRange = document.createRange();
            caretRange.setStartAfter(trailingSpace);
            caretRange.collapse(true);
            selection.removeAllRanges();
            selection.addRange(caretRange);
        }
    } else {
        el.appendChild(chip);
        el.appendChild(trailingSpace);
    }

    closeMentions();
    emitCurrentContent();
}

function handleToolbarMouseDown(event: MouseEvent): void {
    event.preventDefault();
}

function handleEditorInput(): void {
    if (!isEditable.value) {
        return;
    }
    const el = editorRef.value;
    if (selectedImageEl.value && !el?.contains(selectedImageEl.value)) {
        clearSelectedImage();
    }
    if (el) {
        const clean = sanitizeHtml(el.innerHTML, effectiveAllowedTags.value);
        emitNormalized(clean);
    }
    evaluateMentions();
}

function handleEditorPaste(event: ClipboardEvent): void {
    if (!isEditable.value) {
        return;
    }
    event.preventDefault();
    const el = editorRef.value;
    if (!el) {
        return;
    }

    const rawHtmlData = event.clipboardData?.getData('text/html') ?? '';
    const htmlData =
        rawHtmlData.length > MAX_PASTED_HTML_LENGTH
            ? rawHtmlData.slice(0, MAX_PASTED_HTML_LENGTH)
            : rawHtmlData;
    const plainData = event.clipboardData?.getData('text/plain') ?? '';

    const fragment = document.createDocumentFragment();
    if (htmlData.length > 0 && typeof DOMParser !== 'undefined') {
        const clean = sanitizeHtml(htmlData, effectiveAllowedTags.value);
        const parsed = new DOMParser().parseFromString(clean, 'text/html');
        for (let i = 0; i < parsed.body.childNodes.length; i += 1) {
            const child = parsed.body.childNodes[i];
            if (child) {
                fragment.appendChild(document.importNode(child, true));
            }
        }
    } else if (plainData.length > 0) {
        const lines = plainData.split(/\r\n|\r|\n/);
        lines.forEach((line, index) => {
            if (index > 0) {
                fragment.appendChild(document.createElement('br'));
            }
            fragment.appendChild(document.createTextNode(line));
        });
    }

    const range = getEditorSelectionRange();
    if (range) {
        range.deleteContents();
        range.insertNode(fragment);
        range.collapse(false);
    } else {
        el.appendChild(fragment);
    }

    emitCurrentContent();
    evaluateMentions();
}

function handleEditorKeydown(event: KeyboardEvent): void {
    if (mentionsOpen.value) {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            if (mentionItems.value.length > 0) {
                activeMentionIndex.value =
                    (activeMentionIndex.value + 1) % mentionItems.value.length;
            }
            return;
        }
        if (event.key === 'ArrowUp') {
            event.preventDefault();
            if (mentionItems.value.length > 0) {
                activeMentionIndex.value =
                    (activeMentionIndex.value - 1 + mentionItems.value.length) %
                    mentionItems.value.length;
            }
            return;
        }
        if (event.key === 'Enter' && mentionItems.value.length > 0) {
            const active = mentionItems.value[activeMentionIndex.value];
            if (active) {
                event.preventDefault();
                insertMention(active);
                return;
            }
        }
        if (event.key === 'Escape') {
            event.preventDefault();
            closeMentions();
            return;
        }
    }
}

function handleEditorClick(event: MouseEvent): void {
    const target = event.target as HTMLElement | null;
    if (
        allowImages.value &&
        target &&
        target.tagName.toLowerCase() === 'img' &&
        editorRef.value?.contains(target)
    ) {
        selectImageElement(target as HTMLImageElement);
        return;
    }
    clearSelectedImage();
    syncActiveFormatsFromSelection();
}

function handleEditorFocus(event: FocusEvent): void {
    syncActiveFormatsFromSelection();
    emit('focus', event);
}

function handleEditorBlur(event: FocusEvent): void {
    closeMentions();
    const el = editorRef.value;
    if (el && !linkPanelOpen.value && !imagePanelOpen.value) {
        const clean = writeSanitizedDom(el, el.innerHTML, { scrubIfUnsafe: true });
        emitNormalized(clean);
    }
    emit('blur', event);
}

function handleSelectionChange(): void {
    syncActiveFormatsFromSelection();
}

watch(
    () => props.modelValue,
    (nextValue) => {
        const normalizedNext = nextValue ?? null;
        if (lastEmittedValue !== undefined && normalizedNext === lastEmittedValue) {
            return;
        }
        lastEmittedValue = normalizedNext;
        const el = editorRef.value;
        if (!el) {
            return;
        }
        writeSanitizedDom(el, nextValue);
        if (selectedImageEl.value && !el.contains(selectedImageEl.value)) {
            clearSelectedImage();
        }
    },
);

onMounted(() => {
    const el = editorRef.value;
    if (el) {
        const initialClean = writeSanitizedDom(el, props.modelValue);
        lastEmittedValue = normalizeEmittedValue(initialClean);
    }
    if (typeof document !== 'undefined') {
        document.addEventListener('selectionchange', handleSelectionChange);
    }
});

onBeforeUnmount(() => {
    isUnmounted = true;
    closeMentions();
    clearSelectedImage();
    if (typeof document !== 'undefined') {
        document.removeEventListener('selectionchange', handleSelectionChange);
    }
});
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :warnings="warnings"
        :positive="positiveMessage"
        :info="infoMessage"
        :actionable-errors="actionableErrors"
        :disabled="disabled"
        :readonly="readonly"
        :required="required"
        :loading="loading"
        :hide-chrome="true"
    >
        <template #label="{ label, required: isRequired }">
            <span
                :id="labelId"
                :class="
                    cn(
                        'text-fb-foreground inline-flex items-center gap-1.5 text-sm font-medium',
                        disabled && 'opacity-60',
                    )
                "
            >
                <span>{{ label }}</span>
                <span v-if="isRequired" aria-hidden="true" class="text-fb-danger font-semibold">*</span>
            </span>
        </template>

        <template #default="{ describedBy, invalid, required: ariaRequired }">
            <div class="relative flex flex-col gap-2">
                <div
                    :class="
                        cn(
                            'overflow-hidden rounded-[var(--radius-fb-input)] border transition-colors focus-within:ring-2 focus-within:ring-fb-ring',
                            invalid
                                ? 'border-fb-danger focus-within:ring-fb-danger'
                                : disabled
                                  ? 'border-fb-border-subtle'
                                  : 'border-fb-border',
                            disabled && 'cursor-not-allowed',
                            disabled || readonly ? 'bg-fb-surface-muted/60' : 'bg-fb-surface',
                        )
                    "
                >
                    <!-- Formatting Toolbar -->
                    <div
                        role="toolbar"
                        aria-label="Rich text formatting"
                        class="border-fb-border-subtle bg-fb-surface-muted/40 flex flex-wrap items-center gap-1 border-b px-2 py-1.5"
                    >
                        <button
                            v-for="btn in toolbarButtons"
                            :key="btn.key"
                            type="button"
                            class="fb-touch-target text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex items-center justify-center rounded px-2 py-1 text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 disabled:cursor-not-allowed disabled:opacity-50"
                            :class="[
                                (btn.key === 'link'
                                    ? linkPanelOpen || activeFormats.has('link')
                                    : btn.key === 'image'
                                      ? imagePanelOpen
                                      : activeFormats.has(btn.key)) &&
                                    'bg-fb-primary text-fb-primary-foreground hover:bg-fb-primary',
                            ]"
                            :aria-label="btn.label"
                            :title="btn.label"
                            :aria-pressed="
                                btn.key === 'link' || btn.key === 'image'
                                    ? undefined
                                    : activeFormats.has(btn.key)
                            "
                            :aria-expanded="
                                btn.key === 'link'
                                    ? linkPanelOpen
                                    : btn.key === 'image'
                                      ? imagePanelOpen
                                      : undefined
                            "
                            :disabled="!isEditable"
                            :data-toolbar-action="btn.key"
                            @mousedown="handleToolbarMouseDown"
                            @click="toggleFormat(btn.key)"
                        >
                            {{ btn.shortLabel }}
                        </button>
                    </div>

                    <!-- Inline Link Panel -->
                    <div
                        v-if="linkPanelOpen"
                        class="border-fb-border-subtle bg-fb-surface-muted/30 flex flex-col gap-2 border-b p-2.5 sm:flex-row sm:items-end"
                        @keydown.esc.prevent="closeLinkPanel(true)"
                    >
                        <div class="flex min-w-0 flex-1 flex-col gap-1">
                            <label :for="linkInputId" class="text-fb-foreground text-xs font-medium">
                                Link URL (http, https, or mailto)
                            </label>
                            <input
                                :id="linkInputId"
                                v-model="linkUrlInput"
                                type="url"
                                placeholder="https://example.com"
                                class="border-fb-border bg-fb-surface text-fb-foreground rounded-[var(--radius-fb-input)] border px-2.5 py-1.5 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                @keydown.enter.prevent="insertLink"
                            />
                            <p v-if="linkError" role="alert" class="text-fb-danger text-xs">
                                {{ linkError }}
                            </p>
                        </div>
                        <div class="flex items-center gap-1.5">
                            <button
                                type="button"
                                class="fb-touch-target bg-fb-primary text-fb-primary-foreground rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                @click="insertLink"
                            >
                                Apply
                            </button>
                            <button
                                type="button"
                                class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground rounded-[var(--radius-fb-input)] border px-3 py-1.5 text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                @click="closeLinkPanel(true)"
                            >
                                Cancel
                            </button>
                        </div>
                    </div>

                    <!-- Inline Image Panel -->
                    <div
                        v-if="imagePanelOpen && allowImages"
                        class="border-fb-border-subtle bg-fb-surface-muted/30 flex flex-col gap-2 border-b p-2.5"
                        @keydown.esc.prevent="closeImagePanel(true)"
                    >
                        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                            <div class="flex flex-col gap-1">
                                <label :for="imageUrlInputId" class="text-fb-foreground text-xs font-medium">
                                    Image URL
                                </label>
                                <input
                                    :id="imageUrlInputId"
                                    v-model="imageUrlInput"
                                    type="url"
                                    placeholder="https://example.com/photo.png"
                                    class="border-fb-border bg-fb-surface text-fb-foreground rounded-[var(--radius-fb-input)] border px-2.5 py-1.5 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                    @keydown.enter.prevent="insertImage"
                                />
                            </div>
                            <div class="flex flex-col gap-1">
                                <label :for="imageAltInputId" class="text-fb-foreground text-xs font-medium">
                                    Alt text
                                </label>
                                <input
                                    :id="imageAltInputId"
                                    v-model="imageAltInput"
                                    type="text"
                                    placeholder="Describe the image"
                                    class="border-fb-border bg-fb-surface text-fb-foreground rounded-[var(--radius-fb-input)] border px-2.5 py-1.5 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                    @keydown.enter.prevent="insertImage"
                                />
                            </div>
                        </div>
                        <p v-if="imageError" role="alert" class="text-fb-danger text-xs">
                            {{ imageError }}
                        </p>
                        <div class="flex items-center gap-1.5">
                            <button
                                type="button"
                                class="fb-touch-target bg-fb-primary text-fb-primary-foreground rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                @click="insertImage"
                            >
                                Insert image
                            </button>
                            <button
                                type="button"
                                class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground rounded-[var(--radius-fb-input)] border px-3 py-1.5 text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                @click="closeImagePanel(true)"
                            >
                                Cancel
                            </button>
                        </div>
                    </div>

                    <!-- ContentEditable Surface -->
                    <div
                        :id="id"
                        ref="editorEl"
                        :role="mentionConfig && mentionsOpen ? 'combobox' : 'textbox'"
                        :aria-multiline="mentionConfig && mentionsOpen ? undefined : 'true'"
                        :aria-haspopup="mentionConfig && mentionsOpen ? 'listbox' : undefined"
                        :aria-autocomplete="mentionConfig && mentionsOpen ? 'list' : undefined"
                        :aria-labelledby="labelId"
                        :aria-describedby="describedBy"
                        :aria-invalid="invalid"
                        :aria-required="ariaRequired"
                        :aria-readonly="readonly ? 'true' : undefined"
                        :aria-disabled="disabled ? 'true' : undefined"
                        :aria-activedescendant="mentionConfig && mentionsOpen ? activeMentionId : undefined"
                        :aria-controls="
                            mentionConfig && mentionsOpen && mentionItems.length > 0
                                ? mentionListboxId
                                : undefined
                        "
                        :aria-expanded="mentionConfig && mentionsOpen ? 'true' : undefined"
                        :contenteditable="isEditable"
                        :data-placeholder="field.placeholder ?? undefined"
                        data-slot="field-input"
                        class="fb-richtext-editor text-fb-foreground min-h-[8rem] w-full px-3 py-2 text-sm focus:outline-none"
                        @input="handleEditorInput"
                        @paste="handleEditorPaste"
                        @keydown="handleEditorKeydown"
                        @click="handleEditorClick"
                        @keyup="syncActiveFormatsFromSelection"
                        @focus="handleEditorFocus"
                        @blur="handleEditorBlur"
                    />

                    <!-- Aspect-Ratio-Preserving Image Resize Controls -->
                    <div
                        v-if="selectedImageEl && isEditable"
                        data-slot="richtext-image-resize"
                        class="border-fb-border-subtle bg-fb-surface-muted/40 flex flex-wrap items-center gap-2 border-t px-3 py-2"
                    >
                        <span class="text-fb-foreground text-xs font-medium">Image width</span>
                        <button
                            type="button"
                            class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted inline-flex items-center justify-center rounded border px-2 py-1 text-xs font-semibold focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            aria-label="Decrease image width"
                            :disabled="selectedImageWidth <= minImageWidth"
                            @click="applyImageWidth(selectedImageWidth - IMAGE_STEP_PX)"
                        >
                            −
                        </button>
                        <input
                            :id="imageWidthRangeId"
                            type="range"
                            :min="minImageWidth"
                            :max="maxImageWidth"
                            :value="selectedImageWidth"
                            :aria-valuetext="imageSizeLabel"
                            aria-label="Image width"
                            class="accent-fb-primary min-w-[8rem] flex-1"
                            @input="handleResizeSliderInput"
                        />
                        <button
                            type="button"
                            class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted inline-flex items-center justify-center rounded border px-2 py-1 text-xs font-semibold focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            aria-label="Increase image width"
                            :disabled="selectedImageWidth >= maxImageWidth"
                            @click="applyImageWidth(selectedImageWidth + IMAGE_STEP_PX)"
                        >
                            +
                        </button>
                        <span class="text-fb-muted text-xs tabular-nums">
                            {{ imageSizeLabel }}
                        </span>
                        <button
                            type="button"
                            class="fb-touch-target text-fb-danger hover:bg-fb-surface-muted ms-auto rounded px-2 py-1 text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-danger"
                            aria-label="Remove selected image"
                            @click="removeSelectedImage"
                        >
                            Remove
                        </button>
                    </div>
                </div>

                <!-- @Mentions Popup Listbox -->
                <div
                    v-if="mentionsOpen && mentionConfig"
                    data-slot="richtext-mentions-popup"
                    class="border-fb-border bg-fb-surface z-30 max-h-56 overflow-y-auto rounded-[var(--radius-fb-input)] border p-1 shadow-md"
                >
                    <p
                        v-if="mentionLoading"
                        role="status"
                        class="text-fb-muted px-2.5 py-2 text-xs"
                    >
                        Loading suggestions…
                    </p>
                    <p
                        v-else-if="mentionError"
                        role="alert"
                        class="text-fb-danger px-2.5 py-2 text-xs"
                    >
                        {{ mentionError }}
                    </p>
                    <p
                        v-else-if="mentionItems.length === 0"
                        class="text-fb-muted px-2.5 py-2 text-xs"
                    >
                        No matches for "{{ activeMentionQuery }}".
                    </p>
                    <ul
                        v-else
                        :id="mentionListboxId"
                        role="listbox"
                        aria-label="Mention suggestions"
                        class="space-y-0.5"
                    >
                        <li
                            v-for="(option, index) in mentionItems"
                            :id="`${mentionListboxId}-opt-${index}`"
                            :key="`${typeof option.value}:${String(option.value)}`"
                            role="option"
                            :aria-selected="index === activeMentionIndex ? 'true' : 'false'"
                            class="fb-touch-target cursor-pointer rounded px-2.5 py-1.5 text-sm"
                            :class="[
                                index === activeMentionIndex
                                    ? 'bg-fb-primary text-fb-primary-foreground'
                                    : 'text-fb-foreground hover:bg-fb-surface-muted',
                            ]"
                            @mousedown.prevent="insertMention(option)"
                            @mouseenter="activeMentionIndex = index"
                        >
                            <span class="font-medium">{{ option.label }}</span>
                            <span
                                v-if="option.description"
                                class="ms-2 text-xs opacity-80"
                            >
                                {{ option.description }}
                            </span>
                        </li>
                    </ul>
                </div>
            </div>
        </template>
    </FieldWrapper>
</template>

<style scoped>
.fb-richtext-editor:empty::before {
    content: attr(data-placeholder);
    color: var(--color-fb-muted);
    pointer-events: none;
}

.fb-richtext-editor :deep(a) {
    color: var(--color-fb-primary);
    text-decoration: underline;
}

.fb-richtext-editor :deep(blockquote) {
    border-inline-start: 3px solid var(--color-fb-border);
    color: var(--color-fb-muted);
    margin: 0.5rem 0;
    padding-inline-start: 0.75rem;
}

.fb-richtext-editor :deep(ul) {
    list-style-type: disc;
    padding-inline-start: 1.25rem;
}

.fb-richtext-editor :deep(ol) {
    list-style-type: decimal;
    padding-inline-start: 1.25rem;
}

.fb-richtext-editor :deep(code) {
    background-color: var(--color-fb-surface-muted);
    border-radius: 0.25rem;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    padding: 0.1rem 0.3rem;
}

.fb-richtext-editor :deep(.fb-mention) {
    background-color: var(--color-fb-surface-muted);
    border: 1px solid var(--color-fb-border-subtle);
    border-radius: 0.25rem;
    color: var(--color-fb-primary);
    display: inline-block;
    font-weight: 500;
    padding: 0 0.3rem;
}

.fb-richtext-editor :deep(img[data-selected='true']) {
    outline: 2px solid var(--color-fb-ring);
    outline-offset: 2px;
}
</style>

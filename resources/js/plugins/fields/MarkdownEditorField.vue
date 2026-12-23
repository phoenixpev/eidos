<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, shallowRef, useTemplateRef } from 'vue';
import FieldWrapper from '../../components/fields/shared/FieldWrapper.vue';
import { cn } from '../../engine/cn';
import type { FieldComponentProps } from '../../types';
import { renderSafeMarkdown } from '../shared/markdownParser';

type MarkdownAction =
    | 'bold'
    | 'italic'
    | 'strike'
    | 'heading'
    | 'ul'
    | 'ol'
    | 'blockquote'
    | 'code'
    | 'codeblock'
    | 'link'
    | 'image'
    | 'hr';

interface ToolbarDef {
    key: MarkdownAction;
    label: string;
    shortLabel: string;
}

const TOOLBAR_DEFS: Record<MarkdownAction, ToolbarDef> = {
    bold: { key: 'bold', label: 'Bold', shortLabel: 'B' },
    italic: { key: 'italic', label: 'Italic', shortLabel: 'I' },
    strike: { key: 'strike', label: 'Strikethrough', shortLabel: 'S' },
    heading: { key: 'heading', label: 'Heading', shortLabel: 'H2' },
    ul: { key: 'ul', label: 'Bullet list', shortLabel: '•' },
    ol: { key: 'ol', label: 'Numbered list', shortLabel: '1.' },
    blockquote: { key: 'blockquote', label: 'Blockquote', shortLabel: '“' },
    code: { key: 'code', label: 'Inline code', shortLabel: '</>' },
    codeblock: { key: 'codeblock', label: 'Code block', shortLabel: '```' },
    link: { key: 'link', label: 'Insert link', shortLabel: 'Link' },
    image: { key: 'image', label: 'Insert image', shortLabel: 'Img' },
    hr: { key: 'hr', label: 'Horizontal rule', shortLabel: '—' },
};

const DEFAULT_TOOLBAR: readonly MarkdownAction[] = [
    'bold',
    'italic',
    'strike',
    'heading',
    'ul',
    'ol',
    'blockquote',
    'code',
    'codeblock',
    'link',
    'image',
    'hr',
];

const props = defineProps<FieldComponentProps<string | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: string | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const textareaRef = useTemplateRef<HTMLTextAreaElement>('textareaEl');
const writeTabRef = useTemplateRef<HTMLButtonElement>('writeTabEl');
const previewTabRef = useTemplateRef<HTMLButtonElement>('previewTabEl');

const activeTab = shallowRef<'write' | 'preview'>('write');
const isMounted = shallowRef(false);
let isUnmounted = false;

onMounted(() => {
    isMounted.value = true;
});

onBeforeUnmount(() => {
    isUnmounted = true;
});

const previewMode = computed<'tab' | 'split'>(() =>
    props.field.props.previewMode === 'split' ? 'split' : 'tab',
);

const allowHtml = computed(() => props.field.props.allowHtml === true);

const rows = computed(() => {
    const raw = props.field.props.rows;
    return typeof raw === 'number' && Number.isFinite(raw) && raw > 0 ? Math.round(raw) : 6;
});

const maxLength = computed<number | null>(() => {
    const raw = props.field.props.maxLength ?? props.field.props.maxlength;
    return typeof raw === 'number' && Number.isFinite(raw) && raw > 0 ? Math.floor(raw) : null;
});

const toolbarButtons = computed<ToolbarDef[]>(() => {
    const raw = props.field.props.toolbar;
    const keys: MarkdownAction[] = Array.isArray(raw)
        ? raw.filter(
              (item): item is MarkdownAction =>
                  typeof item === 'string' && Object.prototype.hasOwnProperty.call(TOOLBAR_DEFS, item),
          )
        : [...DEFAULT_TOOLBAR];
    return keys.map((key) => TOOLBAR_DEFS[key]);
});

const textValue = computed(() =>
    props.modelValue === null || props.modelValue === undefined ? '' : String(props.modelValue),
);

const renderedPreview = computed(() =>
    isMounted.value ? renderSafeMarkdown(textValue.value, allowHtml.value) : '',
);

const isEditable = computed(() => !props.disabled && !props.readonly);
const writeTabId = computed(() => `${props.id}-tab-write`);
const previewTabId = computed(() => `${props.id}-tab-preview`);
const writePanelId = computed(() => `${props.id}-panel-write`);
const previewPanelId = computed(() => `${props.id}-panel-preview`);

function handleInput(event: Event): void {
    const target = event.target as HTMLTextAreaElement;
    emit('update:modelValue', target.value);
}

function buildSnippet(
    action: MarkdownAction,
    selectedText: string,
): { replacement: string; selectStartOffset: number; selectEndOffset: number } {
    switch (action) {
        case 'bold': {
            const inner = selectedText || 'bold text';
            return { replacement: `**${inner}**`, selectStartOffset: 2, selectEndOffset: 2 + inner.length };
        }
        case 'italic': {
            const inner = selectedText || 'italic text';
            return { replacement: `*${inner}*`, selectStartOffset: 1, selectEndOffset: 1 + inner.length };
        }
        case 'strike': {
            const inner = selectedText || 'strikethrough';
            return { replacement: `~~${inner}~~`, selectStartOffset: 2, selectEndOffset: 2 + inner.length };
        }
        case 'heading': {
            const inner = selectedText || 'Heading';
            return { replacement: `## ${inner}`, selectStartOffset: 3, selectEndOffset: 3 + inner.length };
        }
        case 'ul': {
            const inner = selectedText || 'List item';
            return { replacement: `- ${inner}`, selectStartOffset: 2, selectEndOffset: 2 + inner.length };
        }
        case 'ol': {
            const inner = selectedText || 'List item';
            return { replacement: `1. ${inner}`, selectStartOffset: 3, selectEndOffset: 3 + inner.length };
        }
        case 'blockquote': {
            const inner = selectedText || 'Quote';
            return { replacement: `> ${inner}`, selectStartOffset: 2, selectEndOffset: 2 + inner.length };
        }
        case 'code': {
            const inner = selectedText || 'code';
            return { replacement: `\`${inner}\``, selectStartOffset: 1, selectEndOffset: 1 + inner.length };
        }
        case 'codeblock': {
            const inner = selectedText || 'code';
            const replacement = `\`\`\`\n${inner}\n\`\`\``;
            return { replacement, selectStartOffset: 4, selectEndOffset: 4 + inner.length };
        }
        case 'link': {
            const inner = selectedText || 'link text';
            return {
                replacement: `[${inner}](https://example.com)`,
                selectStartOffset: 1,
                selectEndOffset: 1 + inner.length,
            };
        }
        case 'image': {
            const inner = selectedText || 'alt text';
            return {
                replacement: `![${inner}](https://example.com/image.png)`,
                selectStartOffset: 2,
                selectEndOffset: 2 + inner.length,
            };
        }
        case 'hr': {
            const replacement = '\n---\n';
            return { replacement, selectStartOffset: replacement.length, selectEndOffset: replacement.length };
        }
    }
}

function insertSnippet(action: MarkdownAction): void {
    if (!isEditable.value) {
        return;
    }

    if (previewMode.value === 'tab' && activeTab.value === 'preview') {
        activeTab.value = 'write';
    }

    const current = textValue.value;
    const el = textareaRef.value;
    const start = el ? (el.selectionStart ?? current.length) : current.length;
    const end = el ? (el.selectionEnd ?? start) : start;
    const selectedText = current.slice(start, end);

    const { replacement, selectStartOffset, selectEndOffset } = buildSnippet(action, selectedText);
    let nextValue = `${current.slice(0, start)}${replacement}${current.slice(end)}`;
    if (maxLength.value !== null && nextValue.length > maxLength.value) {
        nextValue = nextValue.slice(0, maxLength.value);
    }

    emit('update:modelValue', nextValue);

    void nextTick(() => {
        if (isUnmounted) {
            return;
        }
        const nextEl = textareaRef.value;
        if (!nextEl) {
            return;
        }
        nextEl.focus();
        const selStart = Math.min(start + selectStartOffset, nextValue.length);
        const selEnd = Math.min(start + selectEndOffset, nextValue.length);
        nextEl.setSelectionRange(selStart, selEnd);
    });
}

function switchTab(next: 'write' | 'preview'): void {
    activeTab.value = next;
    void nextTick(() => {
        if (isUnmounted) {
            return;
        }
        if (next === 'write') {
            writeTabRef.value?.focus();
        } else {
            previewTabRef.value?.focus();
        }
    });
}

function handleTabKeydown(event: KeyboardEvent): void {
    if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
        event.preventDefault();
        switchTab(activeTab.value === 'write' ? 'preview' : 'write');
    } else if (event.key === 'Home') {
        event.preventDefault();
        switchTab('write');
    } else if (event.key === 'End') {
        event.preventDefault();
        switchTab('preview');
    }
}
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
        :character-count="textValue.length"
        :max-length="maxLength"
        :show-character-count="maxLength !== null"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired }">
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
                <!-- Header: Tabs (when tab mode) + Formatting Toolbar -->
                <div
                    class="border-fb-border-subtle bg-fb-surface-muted/40 flex flex-wrap items-center justify-between gap-2 border-b px-2 py-1.5"
                >
                    <div
                        v-if="previewMode === 'tab'"
                        role="tablist"
                        aria-label="Markdown editor mode"
                        class="inline-flex items-center gap-1"
                        @keydown="handleTabKeydown"
                    >
                        <button
                            :id="writeTabId"
                            ref="writeTabEl"
                            type="button"
                            role="tab"
                            :aria-selected="activeTab === 'write' ? 'true' : 'false'"
                            :aria-controls="writePanelId"
                            :tabindex="activeTab === 'write' ? 0 : -1"
                            class="fb-touch-target rounded px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            :class="[
                                activeTab === 'write'
                                    ? 'bg-fb-primary text-fb-primary-foreground'
                                    : 'text-fb-foreground hover:bg-fb-surface-muted',
                            ]"
                            @click="activeTab = 'write'"
                        >
                            Write
                        </button>
                        <button
                            :id="previewTabId"
                            ref="previewTabEl"
                            type="button"
                            role="tab"
                            :aria-selected="activeTab === 'preview' ? 'true' : 'false'"
                            :aria-controls="previewPanelId"
                            :tabindex="activeTab === 'preview' ? 0 : -1"
                            class="fb-touch-target rounded px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            :class="[
                                activeTab === 'preview'
                                    ? 'bg-fb-primary text-fb-primary-foreground'
                                    : 'text-fb-foreground hover:bg-fb-surface-muted',
                            ]"
                            @click="activeTab = 'preview'"
                        >
                            Preview
                        </button>
                    </div>

                    <div
                        role="toolbar"
                        aria-label="Markdown formatting"
                        class="flex flex-wrap items-center gap-1"
                    >
                        <button
                            v-for="btn in toolbarButtons"
                            :key="btn.key"
                            type="button"
                            class="fb-touch-target text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex items-center justify-center rounded px-2 py-1 text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 disabled:cursor-not-allowed disabled:opacity-50"
                            :aria-label="btn.label"
                            :title="btn.label"
                            :disabled="!isEditable"
                            :data-toolbar-action="btn.key"
                            @click="insertSnippet(btn.key)"
                        >
                            {{ btn.shortLabel }}
                        </button>
                    </div>
                </div>

                <!-- Split Mode -->
                <div
                    v-if="previewMode === 'split'"
                    class="grid grid-cols-1 divide-y divide-fb-border-subtle md:grid-cols-2 md:divide-x md:divide-y-0"
                    data-slot="markdown-split-container"
                >
                    <textarea
                        :id="id"
                        ref="textareaEl"
                        :name="field.path"
                        :value="textValue"
                        :rows="rows"
                        :placeholder="field.placeholder ?? undefined"
                        :disabled="disabled"
                        :readonly="readonly"
                        :required="required"
                        :maxlength="maxLength ?? undefined"
                        :aria-describedby="describedBy"
                        :aria-invalid="invalid"
                        :aria-required="ariaRequired"
                        data-slot="field-input"
                        class="text-fb-foreground placeholder:text-fb-muted w-full resize-y bg-transparent px-3 py-2 font-mono text-sm focus:outline-none disabled:cursor-not-allowed"
                        @input="handleInput"
                        @blur="emit('blur', $event)"
                        @focus="emit('focus', $event)"
                    />
                    <div
                        role="region"
                        aria-label="Markdown preview"
                        data-slot="markdown-preview"
                        class="fb-markdown-preview text-fb-foreground min-h-[8rem] px-3 py-2 text-sm"
                    >
                        <p v-if="!isMounted && textValue.trim()" class="text-fb-muted italic">
                            Loading preview…
                        </p>
                        <p v-else-if="!renderedPreview" class="text-fb-muted italic">
                            Nothing to preview yet.
                        </p>
                        <!-- Always sanitized through renderSafeMarkdown() -> sanitizeHtml() -->
                        <!-- eslint-disable-next-line vue/no-v-html -->
                        <div v-else v-html="renderedPreview" />
                    </div>
                </div>

                <!-- Tab Mode -->
                <template v-else>
                    <div
                        v-show="activeTab === 'write'"
                        :id="writePanelId"
                        role="tabpanel"
                        :aria-labelledby="writeTabId"
                    >
                        <textarea
                            :id="id"
                            ref="textareaEl"
                            :name="field.path"
                            :value="textValue"
                            :rows="rows"
                            :placeholder="field.placeholder ?? undefined"
                            :disabled="disabled"
                            :readonly="readonly"
                            :required="required"
                            :maxlength="maxLength ?? undefined"
                            :aria-describedby="describedBy"
                            :aria-invalid="invalid"
                            :aria-required="ariaRequired"
                            data-slot="field-input"
                            :class="
                                cn(
                                    'text-fb-foreground placeholder:text-fb-muted w-full resize-y bg-transparent px-3 py-2 font-mono text-sm focus:outline-none',
                                    disabled && 'cursor-not-allowed',
                                )
                            "
                            @input="handleInput"
                            @blur="emit('blur', $event)"
                            @focus="emit('focus', $event)"
                        />
                    </div>
                    <div
                        v-show="activeTab === 'preview'"
                        :id="previewPanelId"
                        role="tabpanel"
                        :aria-labelledby="previewTabId"
                        data-slot="markdown-preview"
                        class="fb-markdown-preview text-fb-foreground min-h-[8rem] px-3 py-2 text-sm"
                    >
                        <p v-if="!isMounted && textValue.trim()" class="text-fb-muted italic">
                            Loading preview…
                        </p>
                        <p v-else-if="!renderedPreview" class="text-fb-muted italic">
                            Nothing to preview yet.
                        </p>
                        <!-- Always sanitized through renderSafeMarkdown() -> sanitizeHtml() -->
                        <!-- eslint-disable-next-line vue/no-v-html -->
                        <div v-else v-html="renderedPreview" />
                    </div>
                </template>
            </div>
        </template>
    </FieldWrapper>
</template>

<style scoped>
.fb-markdown-preview :deep(h1) {
    font-size: 1.5rem;
    font-weight: 700;
    margin-bottom: 0.5rem;
}

.fb-markdown-preview :deep(h2) {
    font-size: 1.25rem;
    font-weight: 600;
    margin-bottom: 0.4rem;
}

.fb-markdown-preview :deep(h3),
.fb-markdown-preview :deep(h4),
.fb-markdown-preview :deep(h5),
.fb-markdown-preview :deep(h6) {
    font-weight: 600;
    margin-bottom: 0.35rem;
}

.fb-markdown-preview :deep(p) {
    margin-bottom: 0.5rem;
}

.fb-markdown-preview :deep(a) {
    color: var(--color-fb-primary);
    text-decoration: underline;
}

.fb-markdown-preview :deep(blockquote) {
    border-inline-start: 3px solid var(--color-fb-border);
    color: var(--color-fb-muted);
    margin: 0.5rem 0;
    padding-inline-start: 0.75rem;
}

.fb-markdown-preview :deep(ul) {
    list-style-type: disc;
    margin-bottom: 0.5rem;
    padding-inline-start: 1.25rem;
}

.fb-markdown-preview :deep(ol) {
    list-style-type: decimal;
    margin-bottom: 0.5rem;
    padding-inline-start: 1.25rem;
}

.fb-markdown-preview :deep(code) {
    background-color: var(--color-fb-surface-muted);
    border-radius: 0.25rem;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    padding: 0.1rem 0.3rem;
}

.fb-markdown-preview :deep(pre) {
    background-color: var(--color-fb-surface-muted);
    border-radius: var(--radius-fb-input);
    margin-bottom: 0.5rem;
    overflow-x: auto;
    padding: 0.75rem;
}

.fb-markdown-preview :deep(pre code) {
    background-color: transparent;
    padding: 0;
}

.fb-markdown-preview :deep(hr) {
    border: 0;
    border-top: 1px solid var(--color-fb-border-subtle);
    margin: 0.75rem 0;
}
</style>

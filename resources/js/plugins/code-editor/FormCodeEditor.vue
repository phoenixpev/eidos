<script lang="ts">
import type { FieldComponentProps } from '../../types/schema';
import type { CodeMirrorLoader } from './useCodeEditor';

export type CodeModelValue = string | Record<string, unknown> | unknown[] | null;

export interface CodeEditorComponentProps extends FieldComponentProps<CodeModelValue> {
    loadCodeMirror?: CodeMirrorLoader;
}
</script>

<script setup lang="ts">
import {
    computed,
    onBeforeUnmount,
    onMounted,
    onUpdated,
    shallowRef,
    useTemplateRef,
    watch,
    watchPostEffect,
} from 'vue';
import FieldWrapper from '../../components/fields/shared/FieldWrapper.vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import type { CodeEditorConfig } from '../../types/fields-additional';
import type { FieldSchema } from '../../types/schema';
import { useCodeEditor } from './useCodeEditor';

const props = defineProps<CodeEditorComponentProps>();

const emit = defineEmits<{
    'update:modelValue': [value: string];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();

function readCodeConfig(field: FieldSchema): CodeEditorConfig {
    const raw =
        (field.props.code as Partial<CodeEditorConfig> | undefined) ??
        (field as FieldSchema & { code?: Partial<CodeEditorConfig> }).code;
    return {
        language: typeof raw?.language === 'string' ? raw.language : 'plaintext',
        lineNumbers: raw?.lineNumbers === true,
        minLines: typeof raw?.minLines === 'number' && raw.minLines >= 1 ? raw.minLines : 6,
        maxLines: typeof raw?.maxLines === 'number' && raw.maxLines >= 1 ? raw.maxLines : 24,
        tabSize: typeof raw?.tabSize === 'number' && raw.tabSize >= 1 ? raw.tabSize : 2,
        indentWithTab: raw?.indentWithTab === true,
        maxBytes: typeof raw?.maxBytes === 'number' && raw.maxBytes > 0 ? raw.maxBytes : 65_536,
        storeDecoded: raw?.storeDecoded === true,
    };
}

function serializeIncomingValue(val: CodeModelValue): string {
    if (val === null || val === undefined) {
        return '';
    }
    if (typeof val === 'string') {
        return val;
    }
    try {
        return JSON.stringify(val, null, 2);
    } catch {
        return '';
    }
}

const config = computed<CodeEditorConfig>(() => readCodeConfig(props.field));
const isViewMode = computed(() => runtime?.schema.value.mode === 'view');
const labelId = computed(() => `${props.id}-label`);
const escapeHintId = computed(() => `${props.id}-escape-hint`);
const diagnosticsId = computed(() => `${props.id}-diagnostics`);
const hasMountedOnce = shallowRef(false);
const localText = shallowRef(serializeIncomingValue(props.modelValue));
const codeEditorRootRef = useTemplateRef<HTMLElement>('codeEditorRootEl');
const editorHostRef = useTemplateRef<HTMLElement>('editorHostEl');

function buildCodeDescribedBy(wrapperDesc: string | undefined): string | undefined {
    const ids: string[] = [];
    if (wrapperDesc) {
        ids.push(wrapperDesc);
    }
    if (config.value.indentWithTab) {
        ids.push(escapeHintId.value);
    }
    if (editor.displayedDiagnostics.value.length > 0) {
        ids.push(diagnosticsId.value);
    }
    return ids.length > 0 ? ids.join(' ') : undefined;
}

const editor = useCodeEditor({
    fieldPath: props.field.path,
    language: () => config.value.language,
    lineNumbers: () => config.value.lineNumbers,
    tabSize: () => config.value.tabSize,
    indentWithTab: () => config.value.indentWithTab,
    maxBytes: () => config.value.maxBytes,
    jsonMaxDepth: () => {
        const raw = props.field.props.jsonMaxDepth;
        return typeof raw === 'number' && raw > 0 ? raw : 32;
    },
    readonly: () => props.readonly,
    disabled: () => props.disabled,
    ariaLabelledBy: () => labelId.value,
    ariaDescribedBy: () =>
        buildCodeDescribedBy(
            codeEditorRootRef.value?.getAttribute('data-wrapper-described-by') ?? undefined,
        ),
    ariaInvalid: () => props.errors.length > 0,
    ariaRequired: () => props.required,
    loadCodeMirror: props.loadCodeMirror,
    onChange: (next) => {
        localText.value = next;
        emit('update:modelValue', next);
    },
    onBlur: () => {
        const evt =
            typeof FocusEvent !== 'undefined'
                ? new FocusEvent('blur')
                : (new Event('blur') as FocusEvent);
        emit('blur', evt);
    },
});

const minHeightStyle = computed(() => ({
    minHeight: `${config.value.minLines * 1.5}rem`,
    maxHeight: `${config.value.maxLines * 1.5}rem`,
}));

const dataState = computed<string>(() => {
    if (!hasMountedOnce.value) {
        return 'loading';
    }
    if (editor.languageWarning.value) {
        return 'warning';
    }
    return 'ready';
});

const hasErrorDiagnostic = computed<boolean>(() =>
    editor.displayedDiagnostics.value.some((d) => d.severity === 'error'),
);

function syncCodeMirrorAria(): void {
    if (!editor.isEnhanced.value) {
        return;
    }
    const fallbackEl = editorHostRef.value?.querySelector<HTMLElement>('.cm-content') ?? null;
    editor.syncAriaAttributes(fallbackEl);
}

watchPostEffect(() => {
    void editor.view.value;
    void editor.isEnhanced.value;
    void props.errors.length;
    void props.required;
    void props.warnings;
    void props.field.hint;
    void config.value.indentWithTab;
    void editor.displayedDiagnostics.value;
    syncCodeMirrorAria();
});

onUpdated(() => {
    syncCodeMirrorAria();
});

watch(
    () => props.modelValue,
    (next) => {
        const serialized = serializeIncomingValue(next);
        if (serialized !== localText.value) {
            localText.value = serialized;
            editor.syncExternalValue(serialized);
        }
    },
);

onMounted(() => {
    hasMountedOnce.value = true;
    if (!isViewMode.value && editorHostRef.value) {
        void editor.mount(editorHostRef.value, localText.value);
    }
});

onBeforeUnmount(() => {
    editor.destroy();
});

function handleTextareaInput(event: Event): void {
    const target = event.target as HTMLTextAreaElement;
    editor.handlePlainInput(target.value);
    if (!editor.byteError.value) {
        localText.value = target.value;
    } else {
        target.value = localText.value;
    }
}

function handleTextareaPaste(event: ClipboardEvent): void {
    const target = event.target as HTMLTextAreaElement;
    editor.handlePlainPaste(
        event,
        target.value,
        target.selectionStart ?? target.value.length,
        target.selectionEnd ?? target.value.length,
    );
}

function handleTextareaBlur(event: FocusEvent): void {
    editor.flushPendingChange();
    editor.lintValue(localText.value);
    emit('blur', event);
}

defineExpose({
    focus: editor.focus,
    lintDiagnostics: editor.lintDiagnostics,
    isEnhanced: editor.isEnhanced,
});
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :disabled="disabled"
        :readonly="readonly"
        :required="required"
        :loading="loading"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <!-- View mode: strictly escaped text inside pre/code, never v-html -->
            <pre
                v-if="isViewMode"
                data-slot="code-editor-view"
                class="border-fb-border-subtle bg-fb-surface-muted text-fb-foreground overflow-x-auto rounded-[var(--radius-fb-input)] border p-3 font-mono text-xs"
            ><code>{{ localText || (field.emptyDisplay ?? '—') }}</code></pre>

            <div
                v-else
                ref="codeEditorRootEl"
                class="w-full space-y-1.5"
                data-slot="code-editor"
                :data-state="dataState"
                :data-wrapper-described-by="describedBy"
            >
                <!-- CodeMirror mount container (populated when peer installed or injected) -->
                <div
                    v-show="editor.isEnhanced.value"
                    ref="editorHostEl"
                    data-slot="code-editor-cm-host"
                    :style="minHeightStyle"
                    class="border-fb-border bg-fb-surface focus-within:ring-fb-ring overflow-auto rounded-[var(--radius-fb-input)] border text-sm focus-within:ring-2"
                />

                <!-- SSR-safe and zero-dep textarea fallback -->
                <textarea
                    v-if="!editor.isEnhanced.value"
                    :id="id"
                    :name="field.path"
                    :value="localText"
                    :rows="config.minLines"
                    :readonly="!hasMountedOnce || readonly"
                    :disabled="disabled"
                    :required="required"
                    :placeholder="field.placeholder ?? undefined"
                    :data-state="dataState"
                    :aria-describedby="
                        [describedBy, config.indentWithTab ? escapeHintId : null, editor.displayedDiagnostics.value.length > 0 ? diagnosticsId : null]
                            .filter(Boolean)
                            .join(' ') || undefined
                    "
                    :aria-invalid="invalid"
                    :aria-required="ariaRequired"
                    spellcheck="false"
                    data-slot="field-input"
                    :style="minHeightStyle"
                    :class="cn(inputClasses, 'w-full overflow-auto font-mono text-xs leading-relaxed')"
                    @input="handleTextareaInput"
                    @paste="handleTextareaPaste"
                    @blur="handleTextareaBlur"
                    @focus="emit('focus', $event)"
                />

                <!-- Escape hint only when indentWithTab is explicitly enabled (SC 2.1.2) -->
                <p
                    v-if="editor.escapeHint.value"
                    :id="escapeHintId"
                    data-slot="code-editor-escape-hint"
                    class="text-fb-muted text-xs"
                >
                    {{ editor.escapeHint.value }}
                </p>

                <!-- Language fallback warning -->
                <p
                    v-if="editor.languageWarning.value"
                    data-state="warning"
                    data-slot="code-editor-language-warning"
                    class="text-fb-warning text-xs"
                >
                    {{ editor.languageWarning.value }}
                </p>

                <!-- UTF-8 byte limit error -->
                <p
                    v-if="editor.byteError.value"
                    role="alert"
                    data-slot="code-editor-byte-error"
                    class="text-fb-danger text-xs"
                >
                    {{ editor.byteError.value }}
                </p>

                <!-- Mirrored lint diagnostics (first 3 messages for SR users) -->
                <div
                    v-if="editor.displayedDiagnostics.value.length > 0"
                    :id="diagnosticsId"
                    role="status"
                    aria-live="polite"
                    data-slot="code-editor-diagnostics"
                    :class="
                        cn(
                            'space-y-0.5 text-xs',
                            hasErrorDiagnostic ? 'text-fb-danger' : 'text-fb-warning',
                        )
                    "
                >
                    <p
                        v-for="(diag, idx) in editor.displayedDiagnostics.value"
                        :key="`${diag.from}-${idx}`"
                        data-slot="code-editor-diagnostic-item"
                    >
                        {{ diag.message }}
                    </p>
                </div>

                <p class="text-fb-muted text-end text-[11px] tabular-nums" data-slot="code-editor-bytes">
                    {{ editor.byteLength.value }} / {{ config.maxBytes }} bytes
                </p>
            </div>
        </template>
    </FieldWrapper>
</template>

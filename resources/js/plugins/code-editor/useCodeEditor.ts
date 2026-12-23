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
import type { CodeLintDiagnostic, CodeLanguage } from '../../types/fields-additional';

export interface CodeMirrorEditorStateLike {
    doc: {
        toString: () => string;
        length: number;
    };
}

export interface CodeMirrorViewUpdateLike {
    docChanged: boolean;
    state: CodeMirrorEditorStateLike;
}

export interface CodeMirrorEditorViewLike {
    state: CodeMirrorEditorStateLike;
    contentDOM?: HTMLElement;
    focus: () => void;
    destroy: () => void;
    dispatch: (spec: Record<string, unknown>) => void;
}

export interface CodeMirrorBundle {
    EditorState: {
        create: (config: { doc: string; extensions?: unknown[] }) => CodeMirrorEditorStateLike;
        tabSize?: { of: (size: number) => unknown };
        readOnly?: { of: (value: boolean) => unknown };
    };
    EditorView: {
        new (config: {
            state: CodeMirrorEditorStateLike;
            parent: HTMLElement;
        }): CodeMirrorEditorViewLike;
        lineWrapping?: unknown;
        editable?: { of: (value: boolean) => unknown };
        contentAttributes?: { of: (attrs: Record<string, string>) => unknown };
        updateListener?: {
            of: (listener: (update: CodeMirrorViewUpdateLike) => void) => unknown;
        };
        domEventHandlers?: (handlers: Record<string, (event: Event, view: CodeMirrorEditorViewLike) => boolean | void>) => unknown;
        theme?: (spec: Record<string, Record<string, string>>) => unknown;
    };
    lineNumbers?: () => unknown;
    history?: () => unknown;
    drawSelection?: () => unknown;
    highlightActiveLine?: () => unknown;
    keymap?: { of: (bindings: readonly unknown[]) => unknown };
    defaultKeymap?: readonly unknown[];
    historyKeymap?: readonly unknown[];
    indentWithTab?: unknown;
    indentOnInput?: () => unknown;
    bracketMatching?: () => unknown;
    linter?: (source: (view: CodeMirrorEditorViewLike) => readonly CodeLintDiagnostic[]) => unknown;
    lintGutter?: () => unknown;
    loadLanguage?: (lang: CodeLanguage) => Promise<unknown | null>;
}

export type CodeMirrorLoader = () => Promise<CodeMirrorBundle | null>;

export interface UseCodeEditorOptions {
    fieldPath?: string;
    language?: MaybeRefOrGetter<CodeLanguage | undefined>;
    lineNumbers?: MaybeRefOrGetter<boolean | undefined>;
    tabSize?: MaybeRefOrGetter<number | undefined>;
    indentWithTab?: MaybeRefOrGetter<boolean | undefined>;
    maxBytes?: MaybeRefOrGetter<number | undefined>;
    jsonMaxDepth?: MaybeRefOrGetter<number | undefined>;
    readonly?: MaybeRefOrGetter<boolean | undefined>;
    disabled?: MaybeRefOrGetter<boolean | undefined>;
    ariaLabelledBy?: MaybeRefOrGetter<string | undefined>;
    ariaDescribedBy?: MaybeRefOrGetter<string | undefined>;
    ariaInvalid?: MaybeRefOrGetter<boolean | undefined>;
    ariaRequired?: MaybeRefOrGetter<boolean | undefined>;
    loadCodeMirror?: CodeMirrorLoader;
    onChange?: (value: string) => void;
    onBlur?: () => void;
}

export interface UseCodeEditorReturn {
    view: ComputedRef<CodeMirrorEditorViewLike | null>;
    language: ComputedRef<CodeLanguage>;
    isEnhanced: Readonly<Ref<boolean>>;
    usingPlainFallback: Readonly<Ref<boolean>>;
    languageWarning: Readonly<Ref<string | null>>;
    lintDiagnostics: Readonly<Ref<readonly CodeLintDiagnostic[]>>;
    displayedDiagnostics: ComputedRef<readonly CodeLintDiagnostic[]>;
    byteLength: Readonly<Ref<number>>;
    byteError: Readonly<Ref<string | null>>;
    escapeHint: ComputedRef<string | null>;
    focus: () => void;
    mount: (el: HTMLElement | null, initialDoc: string) => Promise<boolean>;
    syncExternalValue: (nextDoc: string) => void;
    handlePlainInput: (nextDoc: string) => void;
    handlePlainPaste: (event: ClipboardEvent, currentValue: string, selectionStart: number, selectionEnd: number) => boolean;
    flushPendingChange: () => void;
    syncAriaAttributes: (fallbackContentEl?: HTMLElement | null) => void;
    lintValue: (source: string) => readonly CodeLintDiagnostic[];
    destroy: () => void;
}

const LANGUAGE_PACKAGE_MAP: Readonly<Partial<Record<CodeLanguage, { pkg: string; fn: string }>>> = {
    json: { pkg: '@codemirror/lang-json', fn: 'json' },
    sql: { pkg: '@codemirror/lang-sql', fn: 'sql' },
    yaml: { pkg: '@codemirror/lang-yaml', fn: 'yaml' },
    javascript: { pkg: '@codemirror/lang-javascript', fn: 'javascript' },
    html: { pkg: '@codemirror/lang-html', fn: 'html' },
    css: { pkg: '@codemirror/lang-css', fn: 'css' },
    markdown: { pkg: '@codemirror/lang-markdown', fn: 'markdown' },
    php: { pkg: '@codemirror/lang-php', fn: 'php' },
    python: { pkg: '@codemirror/lang-python', fn: 'python' },
    xml: { pkg: '@codemirror/lang-xml', fn: 'xml' },
};

const utf8Encoder = typeof TextEncoder !== 'undefined' ? new TextEncoder() : null;

export function getUtf8ByteLength(value: string): number {
    if (utf8Encoder) {
        return utf8Encoder.encode(value).byteLength;
    }
    return value.length;
}

function measureJsonDepth(value: unknown, current = 1): number {
    if (value === null || typeof value !== 'object') {
        return current;
    }
    if (Array.isArray(value)) {
        let max = current;
        for (const item of value) {
            const d = measureJsonDepth(item, current + 1);
            if (d > max) {
                max = d;
            }
        }
        return max;
    }
    let max = current;
    for (const v of Object.values(value as Record<string, unknown>)) {
        const d = measureJsonDepth(v, current + 1);
        if (d > max) {
            max = d;
        }
    }
    return max;
}

export function lintJsonSource(source: string, maxDepth = 32): CodeLintDiagnostic[] {
    const trimmed = source.trim();
    if (trimmed === '') {
        return [];
    }
    try {
        const parsed: unknown = JSON.parse(source);
        const depth = measureJsonDepth(parsed);
        if (depth > maxDepth) {
            return [
                {
                    from: 0,
                    to: Math.min(source.length, 1),
                    severity: 'error',
                    message: `JSON nesting depth (${depth}) exceeds maximum of ${maxDepth}.`,
                },
            ];
        }
        return [];
    } catch (err: unknown) {
        const rawMessage = err instanceof Error ? err.message : 'Invalid JSON syntax.';
        const posMatch = /position\s+(\d+)/i.exec(rawMessage);
        const parsedPos = posMatch?.[1] !== undefined ? Number(posMatch[1]) : 0;
        const from = Number.isFinite(parsedPos)
            ? Math.max(0, Math.min(source.length, parsedPos))
            : 0;
        return [
            {
                from,
                to: Math.min(source.length, from + 1),
                severity: 'error',
                message: rawMessage,
            },
        ];
    }
}

async function importOptional<T extends object>(specifier: string): Promise<T | null> {
    try {
        const loaded: unknown = await import(/* @vite-ignore */ specifier);
        return typeof loaded === 'object' && loaded !== null ? (loaded as T) : null;
    } catch {
        return null;
    }
}

async function defaultLoadLanguage(language: CodeLanguage): Promise<unknown | null> {
    if (language === 'plaintext' || !Object.hasOwn(LANGUAGE_PACKAGE_MAP, language)) {
        return null;
    }
    const spec = LANGUAGE_PACKAGE_MAP[language];
    if (!spec) {
        return null;
    }
    const mod = await importOptional<Record<string, unknown>>(spec.pkg);
    const factory = mod?.[spec.fn];
    if (typeof factory !== 'function') {
        return null;
    }
    return (factory as () => unknown)();
}

async function defaultLoadCodeMirror(): Promise<CodeMirrorBundle | null> {
    const [stateMod, viewMod, commandsMod, langMod, lintMod] = await Promise.all([
        importOptional<Record<string, unknown>>('@codemirror/state'),
        importOptional<Record<string, unknown>>('@codemirror/view'),
        importOptional<Record<string, unknown>>('@codemirror/commands'),
        importOptional<Record<string, unknown>>('@codemirror/language'),
        importOptional<Record<string, unknown>>('@codemirror/lint'),
    ]);

    const EditorState = stateMod?.EditorState as CodeMirrorBundle['EditorState'] | undefined;
    const EditorView = viewMod?.EditorView as CodeMirrorBundle['EditorView'] | undefined;
    if (!EditorState || !EditorView) {
        return null;
    }

    return {
        EditorState,
        EditorView,
        lineNumbers:
            typeof viewMod?.lineNumbers === 'function'
                ? (viewMod.lineNumbers as () => unknown)
                : undefined,
        history:
            typeof commandsMod?.history === 'function'
                ? (commandsMod.history as () => unknown)
                : undefined,
        drawSelection:
            typeof viewMod?.drawSelection === 'function'
                ? (viewMod.drawSelection as () => unknown)
                : undefined,
        highlightActiveLine:
            typeof viewMod?.highlightActiveLine === 'function'
                ? (viewMod.highlightActiveLine as () => unknown)
                : undefined,
        keymap: viewMod?.keymap as CodeMirrorBundle['keymap'] | undefined,
        defaultKeymap: Array.isArray(commandsMod?.defaultKeymap)
            ? (commandsMod.defaultKeymap as readonly unknown[])
            : undefined,
        historyKeymap: Array.isArray(commandsMod?.historyKeymap)
            ? (commandsMod.historyKeymap as readonly unknown[])
            : undefined,
        indentWithTab: commandsMod?.indentWithTab,
        indentOnInput:
            typeof langMod?.indentOnInput === 'function'
                ? (langMod.indentOnInput as () => unknown)
                : undefined,
        bracketMatching:
            typeof langMod?.bracketMatching === 'function'
                ? (langMod.bracketMatching as () => unknown)
                : undefined,
        linter:
            typeof lintMod?.linter === 'function'
                ? (lintMod.linter as CodeMirrorBundle['linter'])
                : undefined,
        lintGutter:
            typeof lintMod?.lintGutter === 'function'
                ? (lintMod.lintGutter as () => unknown)
                : undefined,
        loadLanguage: defaultLoadLanguage,
    };
}

export function useCodeEditor(
    fieldPathOrOptions: string | UseCodeEditorOptions,
    extraOptions?: Omit<UseCodeEditorOptions, 'fieldPath'>,
): UseCodeEditorReturn {
    const options: UseCodeEditorOptions =
        typeof fieldPathOrOptions === 'string'
            ? { fieldPath: fieldPathOrOptions, ...(extraOptions ?? {}) }
            : fieldPathOrOptions;

    const view = shallowRef<CodeMirrorEditorViewLike | null>(null);
    const isEnhanced = shallowRef(false);
    const usingPlainFallback = shallowRef(false);
    const languageWarning = shallowRef<string | null>(null);
    const lintDiagnostics = shallowRef<CodeLintDiagnostic[]>([]);
    const byteLength = shallowRef(0);
    const byteError = shallowRef<string | null>(null);

    let debounceTimer: ReturnType<typeof setTimeout> | null = null;
    let lintDebounceTimer: ReturnType<typeof setTimeout> | null = null;
    let pendingDoc: string | null = null;
    let lastKnownDoc = '';
    let mountSeq = 0;
    let disposed = false;

    const language = computed<CodeLanguage>(() => toValue(options.language) ?? 'plaintext');
    const resolvedMaxBytes = computed<number>(() => {
        const raw = toValue(options.maxBytes);
        return typeof raw === 'number' && raw > 0 ? Math.floor(raw) : 65_536;
    });
    const resolvedJsonMaxDepth = computed<number>(() => {
        const raw = toValue(options.jsonMaxDepth);
        return typeof raw === 'number' && raw > 0 ? Math.floor(raw) : 32;
    });
    const displayedDiagnostics = computed<readonly CodeLintDiagnostic[]>(() =>
        lintDiagnostics.value.slice(0, 3),
    );
    const escapeHint = computed<string | null>(() =>
        toValue(options.indentWithTab) === true
            ? 'Press Escape, then Tab, to move out of the editor.'
            : null,
    );

    function clearDebounce(): void {
        if (debounceTimer !== null) {
            clearTimeout(debounceTimer);
            debounceTimer = null;
        }
    }

    function clearLintDebounce(): void {
        if (lintDebounceTimer !== null) {
            clearTimeout(lintDebounceTimer);
            lintDebounceTimer = null;
        }
    }

    function scheduleLint(source: string): void {
        clearLintDebounce();
        lintDebounceTimer = setTimeout(() => {
            lintDebounceTimer = null;
            if (!disposed) {
                lintValue(source);
            }
        }, 200);
    }

    function flushPendingChange(): void {
        clearDebounce();
        if (pendingDoc !== null) {
            const toEmit = pendingDoc;
            pendingDoc = null;
            options.onChange?.(toEmit);
        }
    }

    function scheduleChange(nextDoc: string): void {
        pendingDoc = nextDoc;
        clearDebounce();
        debounceTimer = setTimeout(() => {
            debounceTimer = null;
            flushPendingChange();
        }, 200);
    }

    function lintValue(source: string): readonly CodeLintDiagnostic[] {
        clearLintDebounce();
        if (language.value !== 'json') {
            lintDiagnostics.value = [];
            return [];
        }
        const diagnostics = lintJsonSource(source, resolvedJsonMaxDepth.value);
        lintDiagnostics.value = diagnostics;
        return diagnostics;
    }

    function syncAriaAttributes(fallbackContentEl?: HTMLElement | null): void {
        const contentEl = view.value?.contentDOM ?? fallbackContentEl;
        if (!contentEl) {
            return;
        }
        const invalidVal = toValue(options.ariaInvalid) ? 'true' : 'false';
        if (contentEl.getAttribute('aria-invalid') !== invalidVal) {
            contentEl.setAttribute('aria-invalid', invalidVal);
        }
        const requiredVal = toValue(options.ariaRequired) ? 'true' : 'false';
        if (contentEl.getAttribute('aria-required') !== requiredVal) {
            contentEl.setAttribute('aria-required', requiredVal);
        }
        const labelledBy = toValue(options.ariaLabelledBy);
        if (labelledBy) {
            if (contentEl.getAttribute('aria-labelledby') !== labelledBy) {
                contentEl.setAttribute('aria-labelledby', labelledBy);
            }
        } else if (contentEl.hasAttribute('aria-labelledby')) {
            contentEl.removeAttribute('aria-labelledby');
        }
        const describedBy = toValue(options.ariaDescribedBy);
        if (describedBy) {
            if (contentEl.getAttribute('aria-describedby') !== describedBy) {
                contentEl.setAttribute('aria-describedby', describedBy);
            }
        } else if (contentEl.hasAttribute('aria-describedby')) {
            contentEl.removeAttribute('aria-describedby');
        }
    }

    function checkByteLimit(nextDoc: string): boolean {
        const bytes = getUtf8ByteLength(nextDoc);
        if (bytes > resolvedMaxBytes.value) {
            byteError.value = `Maximum size of ${resolvedMaxBytes.value} bytes exceeded. Paste rejected.`;
            return false;
        }
        byteError.value = null;
        byteLength.value = bytes;
        return true;
    }

    function handlePlainInput(nextDoc: string): void {
        if (!checkByteLimit(nextDoc)) {
            return;
        }
        lastKnownDoc = nextDoc;
        scheduleLint(nextDoc);
        scheduleChange(nextDoc);
    }

    function handlePlainPaste(
        event: ClipboardEvent,
        currentValue: string,
        selectionStart: number,
        selectionEnd: number,
    ): boolean {
        const pasted =
            event.clipboardData?.getData('text/plain') ??
            event.clipboardData?.getData('text') ??
            '';
        const candidate = `${currentValue.slice(0, selectionStart)}${pasted}${currentValue.slice(selectionEnd)}`;
        if (getUtf8ByteLength(candidate) > resolvedMaxBytes.value) {
            event.preventDefault();
            byteError.value = `Maximum size of ${resolvedMaxBytes.value} bytes exceeded. Paste rejected.`;
            return false;
        }
        byteError.value = null;
        return true;
    }

    function focus(): void {
        view.value?.focus();
    }

    function destroy(): void {
        mountSeq += 1;
        clearLintDebounce();
        flushPendingChange();
        if (view.value) {
            view.value.destroy();
            view.value = null;
        }
        isEnhanced.value = false;
    }

    async function mount(el: HTMLElement | null, initialDoc: string): Promise<boolean> {
        destroy();
        const seq = ++mountSeq;
        lastKnownDoc = initialDoc;
        byteLength.value = getUtf8ByteLength(initialDoc);
        lintValue(initialDoc);

        if (!el) {
            return false;
        }

        const loader = options.loadCodeMirror ?? defaultLoadCodeMirror;
        const bundle = await loader();
        if (disposed || seq !== mountSeq) {
            return false;
        }
        if (!bundle) {
            usingPlainFallback.value = true;
            return false;
        }

        const extensions: unknown[] = [];

        if (language.value !== 'plaintext') {
            if (bundle.loadLanguage) {
                try {
                    const langExt = await bundle.loadLanguage(language.value);
                    if (disposed || seq !== mountSeq) {
                        return false;
                    }
                    if (langExt) {
                        extensions.push(langExt);
                        languageWarning.value = null;
                    } else {
                        usingPlainFallback.value = true;
                        languageWarning.value = `Syntax highlighting for ${language.value} is unavailable; using plain text.`;
                    }
                } catch {
                    if (disposed || seq !== mountSeq) {
                        return false;
                    }
                    usingPlainFallback.value = true;
                    languageWarning.value = `Syntax highlighting for ${language.value} could not load; using plain text.`;
                }
            }
        }

        if (toValue(options.lineNumbers) && bundle.lineNumbers) {
            extensions.push(bundle.lineNumbers());
        }
        if (bundle.history) {
            extensions.push(bundle.history());
        }
        if (bundle.drawSelection) {
            extensions.push(bundle.drawSelection());
        }
        if (bundle.indentOnInput) {
            extensions.push(bundle.indentOnInput());
        }
        if (bundle.bracketMatching) {
            extensions.push(bundle.bracketMatching());
        }
        if (bundle.highlightActiveLine) {
            extensions.push(bundle.highlightActiveLine());
        }
        if (bundle.EditorView.lineWrapping) {
            extensions.push(bundle.EditorView.lineWrapping);
        }
        if (bundle.EditorState.tabSize) {
            extensions.push(bundle.EditorState.tabSize.of(toValue(options.tabSize) ?? 2));
        }

        const keyBindings: unknown[] = [
            ...(bundle.defaultKeymap ?? []),
            ...(bundle.historyKeymap ?? []),
        ];
        // Respect indentWithTab: false strictly (WCAG 2.1.2 keyboard trap avoidance).
        if (toValue(options.indentWithTab) === true && bundle.indentWithTab) {
            keyBindings.push(bundle.indentWithTab);
        }
        if (bundle.keymap && keyBindings.length > 0) {
            extensions.push(bundle.keymap.of(keyBindings));
        }

        const isReadOnly = toValue(options.readonly) === true || toValue(options.disabled) === true;
        if (isReadOnly) {
            if (bundle.EditorState.readOnly) {
                extensions.push(bundle.EditorState.readOnly.of(true));
            }
            if (bundle.EditorView.editable) {
                extensions.push(bundle.EditorView.editable.of(false));
            }
        }

        if (bundle.EditorView.contentAttributes) {
            const attrs: Record<string, string> = {
                'aria-multiline': 'true',
                'aria-invalid': toValue(options.ariaInvalid) ? 'true' : 'false',
                'aria-required': toValue(options.ariaRequired) ? 'true' : 'false',
            };
            const labelledBy = toValue(options.ariaLabelledBy);
            if (labelledBy) {
                attrs['aria-labelledby'] = labelledBy;
            }
            const describedBy = toValue(options.ariaDescribedBy);
            if (describedBy) {
                attrs['aria-describedby'] = describedBy;
            }
            extensions.push(bundle.EditorView.contentAttributes.of(attrs));
        }

        if (bundle.EditorView.theme) {
            extensions.push(
                bundle.EditorView.theme({
                    '&': {
                        backgroundColor: 'var(--color-fb-surface)',
                        color: 'var(--color-fb-foreground)',
                        borderRadius: 'var(--radius-fb-input)',
                    },
                    '.cm-content': {
                        fontFamily: 'ui-monospace, SFMono-Regular, Menlo, monospace',
                    },
                }),
            );
        }

        if (language.value === 'json' && bundle.linter) {
            extensions.push(
                bundle.linter((editorView) => {
                    const source = editorView.state.doc.toString();
                    return [...lintValue(source)];
                }),
            );
            if (bundle.lintGutter) {
                extensions.push(bundle.lintGutter());
            }
        }

        if (bundle.EditorView.updateListener) {
            extensions.push(
                bundle.EditorView.updateListener.of((update) => {
                    if (!update.docChanged) {
                        return;
                    }
                    const nextDoc = update.state.doc.toString();
                    if (!checkByteLimit(nextDoc)) {
                        return;
                    }
                    lastKnownDoc = nextDoc;
                    scheduleLint(nextDoc);
                    scheduleChange(nextDoc);
                }),
            );
        }

        if (bundle.EditorView.domEventHandlers) {
            extensions.push(
                bundle.EditorView.domEventHandlers({
                    blur: () => {
                        flushPendingChange();
                        lintValue(lastKnownDoc);
                        options.onBlur?.();
                    },
                    paste: (evt) => {
                        const clipEvt = evt as ClipboardEvent;
                        const pasted =
                            clipEvt.clipboardData?.getData('text/plain') ??
                            clipEvt.clipboardData?.getData('text') ??
                            '';
                        if (getUtf8ByteLength(`${lastKnownDoc}${pasted}`) > resolvedMaxBytes.value) {
                            evt.preventDefault();
                            byteError.value = `Maximum size of ${resolvedMaxBytes.value} bytes exceeded. Paste rejected.`;
                            return true;
                        }
                        byteError.value = null;
                        return false;
                    },
                }),
            );
        }

        if (disposed || seq !== mountSeq) {
            return false;
        }

        const state = bundle.EditorState.create({
            doc: lastKnownDoc,
            extensions,
        });
        view.value = new bundle.EditorView({
            state,
            parent: el,
        });
        isEnhanced.value = true;
        return true;
    }

    function syncExternalValue(nextDoc: string): void {
        if (nextDoc === lastKnownDoc) {
            return;
        }
        lastKnownDoc = nextDoc;
        byteLength.value = getUtf8ByteLength(nextDoc);
        lintValue(nextDoc);
        if (view.value) {
            const currentLen = view.value.state.doc.length;
            view.value.dispatch({
                changes: { from: 0, to: currentLen, insert: nextDoc },
            });
        }
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            destroy();
        });
    }

    return {
        view: computed(() => view.value),
        language,
        isEnhanced: readonly(isEnhanced),
        usingPlainFallback: readonly(usingPlainFallback),
        languageWarning: readonly(languageWarning),
        lintDiagnostics: readonly(lintDiagnostics),
        displayedDiagnostics,
        byteLength: readonly(byteLength),
        byteError: readonly(byteError),
        escapeHint,
        focus,
        mount,
        syncExternalValue,
        handlePlainInput,
        handlePlainPaste,
        flushPendingChange,
        syncAriaAttributes,
        lintValue,
        destroy,
    };
}

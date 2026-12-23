import type { Component } from 'vue';
import FormCodeEditor from './code-editor/FormCodeEditor.vue';
import {
    getUtf8ByteLength,
    lintJsonSource,
    useCodeEditor,
    type CodeMirrorBundle,
    type CodeMirrorEditorViewLike,
    type CodeMirrorLoader,
    type UseCodeEditorOptions,
    type UseCodeEditorReturn,
} from './code-editor/useCodeEditor';

export const codeEditorPluginComponents = {
    code: FormCodeEditor,
} satisfies Record<string, Component>;

export { FormCodeEditor, getUtf8ByteLength, lintJsonSource, useCodeEditor };
export type {
    CodeMirrorBundle,
    CodeMirrorEditorViewLike,
    CodeMirrorLoader,
    UseCodeEditorOptions,
    UseCodeEditorReturn,
};

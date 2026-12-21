import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick, ref } from 'vue';
import { FORM_RUNTIME_KEY } from '@/composables/context';
import { MarkdownEditorField } from '@/plugins/markdown';
import { RichTextField } from '@/plugins/rich-text';
import type { FieldSchema, FormBuilderRuntime } from '@/types';

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'rich-text',
        name: 'body',
        path: 'body',
        label: 'Body',
        placeholder: 'Write here…',
        hint: null,
        tooltip: null,
        prefix: null,
        suffix: null,
        icon: null,
        copyable: false,
        columnSpan: { default: 12 },
        columnStart: null,
        labelPosition: null,
        wrapperClass: null,
        inputClass: null,
        default: null,
        required: false,
        disabled: false,
        readonly: false,
        clearWhenHidden: null,
        validateOn: null,
        validationDebounceMs: null,
        errorDisplay: null,
        inputMask: null,
        unmaskOnSubmit: true,
        deprecated: null,
        conditions: {
            visible: null,
            disabled: null,
            readonly: null,
            required: null,
            fetch: null,
        },
        overrides: [],
        props: {},
        options: [],
        remote: null,
        ...overrides,
    };
}

function makeMinimalRuntime(token = 'tok_test_mentions'): FormBuilderRuntime {
    return {
        contextToken: ref(token),
        schema: ref({
            ui: {
                theme: 'default',
                density: 'comfortable',
                labelPosition: 'top',
                errorDisplay: { strategy: 'all', placement: 'inline' },
            },
        }),
        interpolate: (text: string | null | undefined) => text ?? '',
        getWarnings: () => [],
        getPositiveFeedback: () => null,
        getInfoFeedback: () => null,
        getActionableErrors: () => [],
    } as unknown as FormBuilderRuntime;
}

async function flush(): Promise<void> {
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
    await nextTick();
}

function setCaretAtEnd(el: Node): void {
    const selection = window.getSelection();
    if (!selection) {
        return;
    }
    const range = document.createRange();
    if (el.nodeType === 3) {
        const len = el.nodeValue?.length ?? 0;
        range.setStart(el, len);
        range.setEnd(el, len);
    } else {
        range.selectNodeContents(el);
        range.collapse(false);
    }
    selection.removeAllRanges();
    selection.addRange(range);
}

describe('MarkdownEditorField', () => {
    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    it('supports tab preview mode with keyboard navigation and escapes raw HTML by default', async () => {
        const wrapper = mount(MarkdownEditorField, {
            props: {
                field: makeField({
                    component: 'markdown',
                    props: { previewMode: 'tab', rows: 5, maxLength: 200, allowHtml: false },
                }),
                modelValue: '# Heading\n\n<script>alert(1)</script> **bold**',
                id: 'md-1',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });

        const tabs = wrapper.findAll('[role="tab"]');
        expect(tabs).toHaveLength(2);
        const writeTab = tabs[0];
        const previewTab = tabs[1];
        expect(writeTab?.attributes('aria-selected')).toBe('true');
        expect(previewTab?.attributes('aria-selected')).toBe('false');
        expect(wrapper.text()).toContain('/ 200');

        // Keyboard arrow switch to Preview
        await writeTab?.trigger('keydown', { key: 'ArrowRight' });
        await flush();

        expect(previewTab?.attributes('aria-selected')).toBe('true');
        const preview = wrapper.find('[data-slot="markdown-preview"]');
        expect(preview.html()).toContain('<h1>Heading</h1>');
        expect(preview.html()).toContain('<strong>bold</strong>');
        expect(preview.html()).not.toContain('<script');
        expect(preview.text()).toContain('<script>alert(1)</script>');

        wrapper.unmount();
    });

    it('renders split preview simultaneously and inserts toolbar snippets at cursor selection', async () => {
        const wrapper = mount(MarkdownEditorField, {
            props: {
                field: makeField({
                    component: 'markdown',
                    props: { previewMode: 'split', allowHtml: true },
                }),
                modelValue: 'hello world',
                id: 'md-split',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });

        expect(wrapper.find('[data-slot="markdown-split-container"]').exists()).toBe(true);
        const preview = wrapper.find('[data-slot="markdown-preview"]');
        expect(preview.text()).toContain('hello world');

        const textarea = wrapper.find('textarea').element as HTMLTextAreaElement;
        textarea.setSelectionRange(6, 11);

        const boldBtn = wrapper.find('[data-toolbar-action="bold"]');
        expect(boldBtn.classes()).toContain('fb-touch-target');
        await boldBtn.trigger('click');
        await flush();

        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['hello **world**']);

        // Raw script stripped even when allowHtml is true
        await wrapper.setProps({ modelValue: '<script>alert(1)</script><p onclick="x()">Safe</p>' });
        await flush();
        expect(preview.html()).not.toContain('<script');
        expect(preview.html()).not.toContain('onclick');
        expect(preview.html()).toContain('<p>Safe</p>');

        wrapper.unmount();
    });
});

describe('RichTextField', () => {
    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    it('renders accessible toolbar with aria-pressed and sanitizes incoming modelValue and paste', async () => {
        const wrapper = mount(RichTextField, {
            props: {
                field: makeField({
                    props: { allowImages: false },
                }),
                modelValue: '<img src="javascript:alert(1)" onerror="evil()"><p onclick="x()">Safe</p>',
                id: 'rt-1',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        await flush();

        const editor = wrapper.find('[role="textbox"]');
        expect(editor.attributes('aria-multiline')).toBe('true');
        expect(editor.attributes('aria-labelledby')).toBe('rt-1-label');
        expect(editor.element.innerHTML).toBe('<p>Safe</p>');
        expect(editor.element.innerHTML).not.toContain('onerror');
        expect(editor.element.innerHTML).not.toContain('onclick');

        const toolbar = wrapper.find('[role="toolbar"]');
        expect(toolbar.exists()).toBe(true);
        expect(wrapper.find('[data-toolbar-action="image"]').exists()).toBe(false);

        const boldBtn = wrapper.find('[data-toolbar-action="bold"]');
        expect(boldBtn.classes()).toContain('fb-touch-target');
        expect(boldBtn.attributes('aria-pressed')).toBe('false');
        await boldBtn.trigger('click');
        expect(boldBtn.attributes('aria-pressed')).toBe('true');

        // Paste XSS payload
        const pasteEvent = new Event('paste', { bubbles: true, cancelable: true }) as ClipboardEvent;
        Object.defineProperty(pasteEvent, 'clipboardData', {
            value: {
                getData: (type: string) =>
                    type === 'text/html'
                        ? '<script>alert(1)</script><strong onmouseover="evil()">Pasted</strong>'
                        : '',
            },
        });
        editor.element.dispatchEvent(pasteEvent);
        await flush();

        const emitted = wrapper.emitted('update:modelValue');
        const latest = emitted?.[emitted.length - 1]?.[0];
        expect(typeof latest).toBe('string');
        expect(latest).toContain('<strong>Pasted</strong>');
        expect(latest).not.toContain('<script');
        expect(latest).not.toContain('onmouseover');

        wrapper.unmount();
    });

    it('validates image URLs and preserves aspect ratio when resizing images', async () => {
        const wrapper = mount(RichTextField, {
            props: {
                field: makeField({
                    props: { allowImages: true, minImageWidth: 100, maxImageWidth: 800 },
                }),
                modelValue: '<img src="https://example.com/photo.png" alt="Photo" width="400" height="200">',
                id: 'rt-img',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        await flush();

        // Reject unsafe SVG data URL in inline image insertion panel
        await wrapper.find('[data-toolbar-action="image"]').trigger('click');
        await wrapper.find('#rt-img-image-url').setValue('data:image/svg+xml;base64,PHN2Zz4=');
        await wrapper.findAll('button').find((b) => b.text() === 'Insert image')?.trigger('click');
        expect(wrapper.find('[role="alert"]').text()).toContain('Enter a valid');
        await wrapper.find('#rt-img-image-url').trigger('keydown', { key: 'Escape' });

        // Select existing image and define natural dimensions (2:1 ratio)
        const img = wrapper.find('img');
        Object.defineProperty(img.element, 'naturalWidth', { value: 800, configurable: true });
        Object.defineProperty(img.element, 'naturalHeight', { value: 400, configurable: true });
        await img.trigger('click');
        await flush();

        const resizeBar = wrapper.find('[data-slot="richtext-image-resize"]');
        expect(resizeBar.exists()).toBe(true);

        const range = resizeBar.find('input[type="range"]');
        await range.setValue('600');
        await flush();

        expect(img.attributes('width')).toBe('600');
        expect(img.attributes('height')).toBe('300');

        const increaseBtn = resizeBar.find('button[aria-label="Increase image width"]');
        expect(increaseBtn.classes()).toContain('fb-touch-target');
        await increaseBtn.trigger('click');
        await flush();

        expect(img.attributes('width')).toBe('616');
        expect(img.attributes('height')).toBe('308');

        // Clamp above maxImageWidth
        await range.setValue('1200');
        await flush();
        expect(img.attributes('width')).toBe('800');
        expect(img.attributes('height')).toBe('400');

        wrapper.unmount();
    });

    it('supports keyboard-navigated @Mentions listbox with X-Form-Context-Token and blocks cross-origin endpoints', async () => {
        vi.useFakeTimers();
        const fetchMock = vi.fn().mockResolvedValue(
            new Response(
                JSON.stringify({
                    data: [
                        { value: 'u-1', label: 'Alice' },
                        { value: 'u-2', label: 'Aaron' },
                    ],
                    meta: { current_page: 1, per_page: 10, has_more: false, total: 2 },
                }),
                { status: 200, headers: { 'Content-Type': 'application/json' } },
            ),
        );
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(RichTextField, {
            props: {
                field: makeField({
                    props: {
                        mentions: {
                            endpoint: '/_form-builder/demo/options/body.__mentions',
                            trigger: '@',
                            minChars: 1,
                            debounceMs: 50,
                        },
                    },
                }),
                modelValue: null,
                id: 'rt-mention',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
            global: {
                provide: {
                    [FORM_RUNTIME_KEY as symbol]: makeMinimalRuntime('tok_mention_abc'),
                },
            },
        });
        await flush();

        const editor = wrapper.find('[role="textbox"]');
        const textNode = document.createTextNode('Hello @a');
        editor.element.appendChild(textNode);
        setCaretAtEnd(textNode);
        await editor.trigger('input');

        await vi.advanceTimersByTimeAsync(60);
        await flush();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const callArgs = fetchMock.mock.calls[0];
        expect(callArgs?.[0]).toBe('/_form-builder/demo/options/body.__mentions');
        const requestInit = callArgs?.[1] as RequestInit | undefined;
        const headers = requestInit?.headers as Record<string, string> | undefined;
        expect(headers?.['X-Form-Context-Token']).toBe('tok_mention_abc');

        const listbox = wrapper.find('[role="listbox"]');
        expect(listbox.exists()).toBe(true);
        expect(editor.attributes('aria-activedescendant')).toBe('rt-mention-mentions-listbox-opt-0');

        await editor.trigger('keydown', { key: 'ArrowDown' });
        await flush();
        expect(editor.attributes('aria-activedescendant')).toBe('rt-mention-mentions-listbox-opt-1');

        await editor.trigger('keydown', { key: 'Enter' });
        await flush();

        const chip = editor.find('span.fb-mention');
        expect(chip.exists()).toBe(true);
        expect(chip.attributes('data-mention-id')).toBe('u-2');
        expect(chip.attributes('data-mention-label')).toBe('Aaron');
        expect(chip.text()).toBe('@Aaron');
        expect(wrapper.find('[role="listbox"]').exists()).toBe(false);

        wrapper.unmount();

        // Cross-origin mention endpoint must be blocked without issuing fetch
        fetchMock.mockClear();
        const blockedWrapper = mount(RichTextField, {
            props: {
                field: makeField({
                    props: {
                        mentions: {
                            endpoint: 'https://evil.example/mentions',
                            trigger: '@',
                            minChars: 1,
                            debounceMs: 0,
                        },
                    },
                }),
                modelValue: null,
                id: 'rt-mention-blocked',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        await flush();
        const blockedEditor = blockedWrapper.find('[role="textbox"]');
        const blockedText = document.createTextNode('@a');
        blockedEditor.element.appendChild(blockedText);
        setCaretAtEnd(blockedText);
        await blockedEditor.trigger('input');
        await flush();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(blockedWrapper.find('[role="alert"]').text()).toContain('same-origin');
        blockedWrapper.unmount();
    });
});

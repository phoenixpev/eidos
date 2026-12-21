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
        await flush();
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

        const linkBtn = wrapper.find('[data-toolbar-action="link"]');
        expect(linkBtn.attributes('aria-pressed')).toBeUndefined();
        expect(linkBtn.attributes('aria-expanded')).toBe('false');

        const boldBtn = wrapper.find('[data-toolbar-action="bold"]');
        expect(boldBtn.classes()).toContain('fb-touch-target');
        expect(boldBtn.attributes('aria-pressed')).toBe('false');
        await boldBtn.trigger('click');
        expect(boldBtn.attributes('aria-pressed')).toBe('true');

        // Paste XSS payload + valid img when allowImages is false
        const pasteEvent = new Event('paste', { bubbles: true, cancelable: true }) as ClipboardEvent;
        Object.defineProperty(pasteEvent, 'clipboardData', {
            value: {
                getData: (type: string) =>
                    type === 'text/html'
                        ? '<script>alert(1)</script><img src="https://example.com/blocked.png" alt="no"><strong onmouseover="evil()">Pasted</strong>'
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
        expect(latest).not.toContain('<img');
        expect(latest).not.toContain('onmouseover');

        // Hydrated valid <img> must also be stripped when allowImages is false
        await wrapper.setProps({
            modelValue: '<p>Keep</p><img src="https://example.com/hydrated.png" alt="blocked">',
        });
        await flush();
        expect(editor.element.innerHTML).toBe('<p>Keep</p>');

        wrapper.unmount();
    });

    it('defaults allowImages to true and preserves live typing DOM nodes across self-emitted updates', async () => {
        const wrapper = mount(RichTextField, {
            props: {
                field: makeField({ props: {} }),
                modelValue: null,
                id: 'rt-live',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        await flush();

        expect(wrapper.find('[data-toolbar-action="image"]').exists()).toBe(true);
        const editor = wrapper.find('[role="textbox"]');
        const replaceSpy = vi.spyOn(editor.element, 'replaceChildren');

        const line1 = document.createElement('div');
        line1.textContent = 'First line';
        const line2 = document.createElement('div');
        line2.textContent = 'Second line';
        editor.element.appendChild(line1);
        editor.element.appendChild(line2);

        await editor.trigger('input');
        await flush();

        expect(replaceSpy).not.toHaveBeenCalled();
        expect(editor.element.contains(line1)).toBe(true);
        expect(editor.element.contains(line2)).toBe(true);

        const emitted = wrapper.emitted('update:modelValue');
        const lastEmitted = emitted?.[emitted.length - 1]?.[0] as string;
        expect(lastEmitted).toContain('First line');
        expect(lastEmitted).toContain('Second line');

        // Echoing back self-emitted modelValue short-circuits without rewriting live DOM
        await wrapper.setProps({ modelValue: lastEmitted });
        await flush();
        expect(replaceSpy).not.toHaveBeenCalled();
        expect(editor.element.contains(line1)).toBe(true);

        // External update rewrites DOM
        await wrapper.setProps({ modelValue: '<p>External update</p>' });
        await flush();
        expect(editor.element.innerHTML).toBe('<p>External update</p>');

        // Plain-text paste splits Unix \n newlines into <br>
        const pastePlain = new Event('paste', { bubbles: true, cancelable: true }) as ClipboardEvent;
        Object.defineProperty(pastePlain, 'clipboardData', {
            value: {
                getData: (type: string) => (type === 'text/plain' ? 'alpha\nbeta\r\ngamma\rdelta' : ''),
            },
        });
        editor.element.dispatchEvent(pastePlain);
        await flush();
        expect(editor.element.innerHTML).toContain('alpha<br>beta<br>gamma<br>delta');

        wrapper.unmount();
    });

    it('supports keyboard image selection and binds aria-valuetext without status chatter', async () => {
        const wrapper = mount(RichTextField, {
            props: {
                field: makeField({ props: {} }),
                modelValue: '<p>Before <img src="https://example.com/a.png" alt="Photo" width="240" height="120"> after</p>',
                id: 'rt-kbd-img',
                errors: [],
                warnings: ['Check image alt text'],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        await flush();

        expect(wrapper.text()).toContain('Check image alt text');

        const imageBtn = wrapper.find('[data-toolbar-action="image"]');
        expect(imageBtn.attributes('aria-pressed')).toBeUndefined();
        expect(imageBtn.attributes('aria-expanded')).toBe('false');

        const editor = wrapper.find('[role="textbox"]');
        const p = editor.element.querySelector('p')!;
        const img = editor.element.querySelector('img')!;
        const selection = window.getSelection();
        const range = document.createRange();
        const imgIdx = Array.from(p.childNodes).indexOf(img);
        range.setStart(p, imgIdx);
        range.collapse(true);
        selection?.removeAllRanges();
        selection?.addRange(range);

        await editor.trigger('keyup', { key: 'ArrowRight' });
        await flush();

        const resizeBar = wrapper.find('[data-slot="richtext-image-resize"]');
        expect(resizeBar.exists()).toBe(true);
        const slider = resizeBar.find('input[type="range"]');
        expect(slider.attributes('min')).toBe('120');
        expect(slider.attributes('aria-valuetext')).toBe('240 × 120 px');
        expect(resizeBar.find('[role="status"]').exists()).toBe(false);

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
        expect(editor.attributes('role')).toBe('combobox');
        expect(editor.attributes('aria-multiline')).toBeUndefined();
        expect(editor.attributes('aria-haspopup')).toBe('listbox');
        expect(editor.attributes('aria-autocomplete')).toBe('list');
        expect(editor.attributes('aria-expanded')).toBe('true');
        expect(editor.attributes('aria-controls')).toBe('rt-mention-mentions-listbox');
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
        expect(editor.attributes('role')).toBe('textbox');
        expect(editor.attributes('aria-multiline')).toBe('true');
        expect(editor.attributes('aria-expanded')).toBeUndefined();
        expect(editor.attributes('aria-controls')).toBeUndefined();
        expect(editor.attributes('aria-activedescendant')).toBeUndefined();

        wrapper.unmount();

        // Blur closes mentions and invalidates stale in-flight requests
        let resolveStale!: (res: Response) => void;
        fetchMock.mockImplementationOnce(
            () =>
                new Promise<Response>((resolve) => {
                    resolveStale = resolve;
                }),
        );
        const staleWrapper = mount(RichTextField, {
            props: {
                field: makeField({
                    props: {
                        mentions: {
                            endpoint: '/_form-builder/demo/options/body.__mentions',
                            trigger: '@',
                            minChars: 1,
                            debounceMs: 0,
                        },
                    },
                }),
                modelValue: null,
                id: 'rt-mention-stale',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
            global: {
                provide: {
                    [FORM_RUNTIME_KEY as symbol]: makeMinimalRuntime('tok_mention_stale'),
                },
            },
        });
        await flush();
        const staleEditor = staleWrapper.find('[role="textbox"]');
        const staleText = document.createTextNode('@z');
        staleEditor.element.appendChild(staleText);
        setCaretAtEnd(staleText);
        await staleEditor.trigger('input');
        await flush();

        expect(staleEditor.attributes('role')).toBe('combobox');
        await staleEditor.trigger('blur');
        await flush();
        expect(staleEditor.attributes('role')).toBe('textbox');
        expect(staleWrapper.find('[data-slot="richtext-mentions-popup"]').exists()).toBe(false);

        resolveStale(
            new Response(
                JSON.stringify({
                    data: [{ value: 'u-99', label: 'Zoe' }],
                    meta: { current_page: 1, per_page: 10, has_more: false, total: 1 },
                }),
                { status: 200, headers: { 'Content-Type': 'application/json' } },
            ),
        );
        await flush();
        expect(staleWrapper.find('[role="listbox"]').exists()).toBe(false);
        expect(staleEditor.attributes('role')).toBe('textbox');
        staleWrapper.unmount();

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

    it('preserves selection inside a div after Enter when opening the Link panel and blurring into the URL input', async () => {
        const wrapper = mount(RichTextField, {
            attachTo: document.body,
            props: {
                field: makeField({ props: {} }),
                modelValue: null,
                id: 'rt-link-sel',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        await flush();

        const editor = wrapper.find('[role="textbox"]');
        const div1 = document.createElement('div');
        const text1 = document.createTextNode('First target line');
        div1.appendChild(text1);
        const div2 = document.createElement('div');
        div2.textContent = 'Second trailing line';
        editor.element.appendChild(div1);
        editor.element.appendChild(div2);

        const selection = window.getSelection();
        const range = document.createRange();
        range.setStart(text1, 6);
        range.setEnd(text1, 12);
        selection?.removeAllRanges();
        selection?.addRange(range);

        const linkBtn = wrapper.find('[data-toolbar-action="link"]');
        const mousedownEvent = new MouseEvent('mousedown', { bubbles: true, cancelable: true });
        linkBtn.element.dispatchEvent(mousedownEvent);
        expect(mousedownEvent.defaultPrevented).toBe(true);

        await linkBtn.trigger('click');
        await flush();

        // Simulate blur moving focus into the Link URL input while the panel is open
        await editor.trigger('blur');
        await flush();

        // Live div node must remain attached so savedSelectionRange is not detached
        expect(editor.element.contains(div1)).toBe(true);

        const urlInput = wrapper.find('#rt-link-sel-link-url');
        expect(urlInput.exists()).toBe(true);
        await urlInput.setValue('https://example.com/docs');
        await wrapper.findAll('button').find((b) => b.text() === 'Apply')?.trigger('click');
        await flush();

        const emitted = wrapper.emitted('update:modelValue');
        const latest = emitted?.[emitted.length - 1]?.[0] as string;
        expect(latest).toBe(
            'First <a href="https://example.com/docs" target="_blank" rel="noopener noreferrer">target</a> lineSecond trailing line',
        );
        expect(editor.element.querySelector('div')).toBeNull();

        // Escape on an open link panel clears deferred div wrappers and scrubs DOM
        const div3 = document.createElement('div');
        div3.textContent = 'Deferred line';
        editor.element.appendChild(div3);
        await linkBtn.trigger('click');
        await flush();
        await editor.trigger('blur');
        await flush();
        expect(editor.element.contains(div3)).toBe(true);

        await wrapper.find('#rt-link-sel-link-url').trigger('keydown', { key: 'Escape' });
        await flush();
        expect(wrapper.find('#rt-link-sel-link-url').exists()).toBe(false);
        expect(editor.element.querySelector('div')).toBeNull();
        expect(editor.element.innerHTML).toContain('Deferred line');

        wrapper.unmount();
    });
});

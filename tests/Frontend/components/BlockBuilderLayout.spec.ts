import { mount, type VueWrapper } from '@vue/test-utils';
import { nextTick } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import FormNode from '@/components/core/FormNode.vue';
import FormProvider from '@/components/core/FormProvider.vue';
import FormView from '@/components/core/FormView.vue';
import FormModal from '@/components/core/FormModal.vue';
import type { ContainerSchema, FieldSchema, FormSchema } from '@/types';

function makeField(overrides: Partial<FieldSchema> & { name: string; label: string }): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        path: overrides.name,
        placeholder: null,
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

function makeBlockBuilderSchema(
    blockProps: Record<string, unknown> = {},
    initialValues: Record<string, unknown> = {},
    overrides: Partial<FormSchema> = {},
): FormSchema {
    const builderNode: ContainerSchema = {
        nodeType: 'container',
        component: 'block_builder',
        name: 'content',
        path: 'content',
        label: 'Page Content',
        description: 'Build page sections.',
        icon: null,
        columnSpan: { default: 12 },
        columnStart: null,
        disabled: false,
        readonly: false,
        conditions: { visible: null, disabled: null, readonly: null },
        props: {
            typeKey: 'type',
            dataKey: 'data',
            minItems: 0,
            maxItems: 4,
            reorderable: true,
            collapsible: false,
            cloneable: true,
            addLabel: 'Add block',
            emptyState: 'No blocks added yet.',
            blockNumbers: true,
            blocks: [
                {
                    type: 'hero',
                    label: 'Hero Banner',
                    description: 'Large header block',
                    icon: null,
                    maxInstances: 1,
                    conditions: { visible: null },
                    children: [
                        makeField({ name: 'heading', label: 'Heading', default: 'Welcome' }),
                    ],
                },
                {
                    type: 'text',
                    label: 'Text Block',
                    description: 'Rich copy',
                    icon: null,
                    maxInstances: null,
                    conditions: { visible: null },
                    children: [
                        makeField({ name: 'body', label: 'Body', default: '' }),
                    ],
                },
                {
                    type: 'promo',
                    label: 'Promo Banner',
                    description: 'Only when promos enabled',
                    icon: null,
                    maxInstances: null,
                    conditions: {
                        visible: { op: 'is_true', field: 'enable_promo' },
                    },
                    children: [
                        makeField({ name: 'code', label: 'Promo Code', default: 'SAVE10' }),
                    ],
                },
            ],
            ...blockProps,
        },
        children: [],
    };

    return {
        id: 'page-builder-form',
        version: 1,
        contextToken: 'tok_bb',
        errorBag: 'page-builder-form',
        mode: 'single_page',
        endpoint: { url: '/pages', method: 'POST' },
        ui: {
            theme: 'default',
            density: 'comfortable',
            columns: 12,
            gap: 4,
            labelPosition: 'top',
            showProgress: true,
            dirtyGuard: false,
            clearWhenHidden: 'on_submit',
            timezone: 'UTC',
            wizardNavigation: 'linear',
            errorDisplay: { strategy: 'first', placement: 'inline' },
            modal: { size: 'lg', side: 'right', hideTitle: false },
        },
        validation: {
            mode: 'on_submit',
            usePrecognition: false,
            endpoint: '',
            debounceMs: 350,
        },
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 1500,
            endpoint: null,
            ttlHours: 72,
            pendingRestore: null,
        },
        drafts: {
            enabled: false,
            activeDraftId: null,
            endpoint: null,
            availableDrafts: [],
        },
        initialValues: {
            enable_promo: false,
            content: [],
            ...initialValues,
        },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [builderNode],
        actions: { position: 'footer', align: 'end', items: [] },
        ...overrides,
    };
}

async function flush(): Promise<void> {
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
    await nextTick();
}

describe('BlockBuilderLayout', () => {
    const wrappers: VueWrapper[] = [];

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
    });

    it('renders empty state, filters picker options by visibleWhen and maxInstances, and adds blocks with defaults', async () => {
        const schema = makeBlockBuilderSchema();
        const mounted = track(
            mount(
                {
                    components: { FormProvider, FormNode },
                    props: { schema: { type: Object, required: true } },
                    template: `
                        <FormProvider ref="provider" :schema="schema">
                            <FormNode v-for="node in schema.schema" :key="node.path" :node="node" />
                        </FormProvider>
                    `,
                },
                {
                    props: { schema },
                    attachTo: document.body,
                },
            ),
        );
        await flush();

        expect(mounted.get('[data-slot="block-builder"]').text()).toContain('No blocks added yet.');

        // Open Add block popover (reka-ui PopoverContent loads asynchronously on first open)
        await mounted.get('button[data-repeater-action="add"]').trigger('click');
        await vi.waitFor(
            () => {
                expect(document.body.querySelector('[data-block-option="hero"]')).not.toBeNull();
            },
            { timeout: 3000 },
        );
        await flush();

        const heroOption = document.body.querySelector<HTMLButtonElement>('[data-block-option="hero"]');
        const textOption = document.body.querySelector<HTMLButtonElement>('[data-block-option="text"]');
        const promoOption = document.body.querySelector<HTMLButtonElement>('[data-block-option="promo"]');
        expect(heroOption).not.toBeNull();
        expect(textOption).not.toBeNull();
        expect(promoOption).toBeNull(); // hidden by visibleWhen enable_promo === false

        heroOption?.click();
        await flush();

        const provider = mounted.findComponent(FormProvider).vm;
        expect(provider.runtime.values.content).toEqual([
            { type: 'hero', data: { heading: 'Welcome' } },
        ]);

        // Focus moved to the new block's input
        const headingInput = mounted.get<HTMLInputElement>('input[name="content.0.data.heading"]');
        expect(document.activeElement).toBe(headingInput.element);

        // maxInstances: 1 disables hero in picker AND disables clone on the hero block
        const cloneBtn = mounted.get(
            '[data-repeater-index="0"] button[data-repeater-action="clone"]',
        );
        expect(cloneBtn.attributes('disabled')).toBeDefined();

        await mounted.get('button[data-repeater-action="add"]').trigger('click');
        await vi.waitFor(
            () => {
                expect(document.body.querySelector('[data-block-option="hero"]')).not.toBeNull();
            },
            { timeout: 3000 },
        );
        await flush();
        const heroOptionAfter =
            document.body.querySelector<HTMLButtonElement>('[data-block-option="hero"]');
        expect(heroOptionAfter?.disabled).toBe(true);
        expect(heroOptionAfter?.textContent).toContain('Limit reached (1)');

        // Enable promo -> promo appears in picker
        provider.runtime.setValue('enable_promo', true);
        await flush();
        expect(document.body.querySelector('[data-block-option="promo"]')).not.toBeNull();
    });

    it('supports reorder, clone, remove with error remapping and focus restoration', async () => {
        const schema = makeBlockBuilderSchema(
            { minItems: 1, maxItems: 3 },
            {
                content: [
                    { type: 'text', data: { body: 'First' } },
                    { type: 'text', data: { body: 'Second' } },
                ],
            },
        );
        const mounted = track(
            mount(
                {
                    components: { FormProvider, FormNode },
                    props: { schema: { type: Object, required: true } },
                    template: `
                        <FormProvider :schema="schema">
                            <FormNode v-for="node in schema.schema" :key="node.path" :node="node" />
                        </FormProvider>
                    `,
                },
                {
                    props: { schema },
                    attachTo: document.body,
                },
            ),
        );
        await flush();

        const provider = mounted.findComponent(FormProvider).vm;
        provider.runtime.setErrors({ 'content.1.data.body': ['Second block body invalid.'] });
        await flush();

        // Move block 1 up -> becomes block 0, error remaps from 1 -> 0
        await mounted
            .get('[data-repeater-index="1"] button[data-repeater-action="move-up"]')
            .trigger('click');
        await flush();

        expect(provider.runtime.values.content).toEqual([
            { type: 'text', data: { body: 'Second' } },
            { type: 'text', data: { body: 'First' } },
        ]);
        expect(provider.runtime.getErrors('content.0.data.body')).toEqual([
            'Second block body invalid.',
        ]);
        expect(provider.runtime.getErrors('content.1.data.body')).toEqual([]);

        // Clone block 0 -> inserts at index 1, maxItems=3 reached
        await mounted
            .get('[data-repeater-index="0"] button[data-repeater-action="clone"]')
            .trigger('click');
        await flush();
        expect((provider.runtime.values.content as unknown[]).length).toBe(3);
        expect(mounted.get('button[data-repeater-action="add"]').attributes('disabled')).toBeDefined();

        // Remove block 0 -> shifts to 2 items, focus restored cleanly
        await mounted
            .get('[data-repeater-index="0"] button[data-repeater-action="remove"]')
            .trigger('click');
        await flush();
        expect((provider.runtime.values.content as unknown[]).length).toBe(2);
        const removeButtons = mounted.findAll('button[data-repeater-action="remove"]');
        expect(removeButtons.some((btn) => btn.element === document.activeElement)).toBe(true);

        // Remove down to minItems=1 -> remove button disabled
        await mounted
            .get('[data-repeater-index="0"] button[data-repeater-action="remove"]')
            .trigger('click');
        await flush();
        expect(
            mounted
                .get('[data-repeater-index="0"] button[data-repeater-action="remove"]')
                .attributes('disabled'),
        ).toBeDefined();
    });

    it('renders collapsible blocks and read-only view mode without mutating controls', async () => {
        const collapsibleSchema = makeBlockBuilderSchema(
            { collapsible: true },
            {
                content: [{ type: 'hero', data: { heading: 'Hero Title' } }],
            },
        );
        const mountedCollapsible = track(
            mount(
                {
                    components: { FormProvider, FormNode },
                    props: { schema: { type: Object, required: true } },
                    template: `
                        <FormProvider :schema="schema">
                            <FormNode v-for="node in schema.schema" :key="node.path" :node="node" />
                        </FormProvider>
                    `,
                },
                {
                    props: { schema: collapsibleSchema },
                    attachTo: document.body,
                },
            ),
        );
        await flush();

        expect(mountedCollapsible.find('[data-slot="block-builder-item"]').attributes('data-block-type')).toBe('hero');
        expect(mountedCollapsible.find('input[name="content.0.data.heading"]').exists()).toBe(true);

        // View mode hides add/move/clone/remove controls
        const viewSchema = makeBlockBuilderSchema(
            { collapsible: true },
            {
                content: [{ type: 'hero', data: { heading: 'Read Only Hero' } }],
            },
            { mode: 'view' },
        );
        const mountedView = track(
            mount(FormView, {
                props: { schema: viewSchema },
                attachTo: document.body,
            }),
        );
        await flush();

        expect(mountedView.find('button[data-repeater-action="add"]').exists()).toBe(false);
        expect(mountedView.find('button[data-repeater-action="remove"]').exists()).toBe(false);
        expect(mountedView.find('button[data-repeater-action="move-up"]').exists()).toBe(false);
        const readOnlyHeading = mountedView.get<HTMLInputElement>('input[name="content.0.data.heading"]');
        expect(readOnlyHeading.attributes('readonly')).toBeDefined();
        expect(readOnlyHeading.element.value).toBe('Read Only Hero');
    });

    it('elevates picker popover z-index inside nested FormModal depth and avoids menu roles', async () => {
        const schema = makeBlockBuilderSchema({}, {}, { mode: 'modal' });
        track(
            mount(FormModal, {
                props: { open: true, schema },
                attachTo: document.body,
            }),
        );
        await flush();

        await document.body
            .querySelector<HTMLButtonElement>('button[data-repeater-action="add"]')
            ?.click();
        await vi.waitFor(
            () => {
                expect(document.body.querySelector('[data-block-option="hero"]')).not.toBeNull();
            },
            { timeout: 3000 },
        );
        await flush();

        expect(document.body.querySelector('[role="menu"]')).toBeNull();
        expect(document.body.querySelector('[role="menuitem"]')).toBeNull();
        const option = document.body.querySelector<HTMLButtonElement>('[data-block-option="hero"]');
        const popoverContent = option?.parentElement?.parentElement;
        expect(popoverContent?.style.zIndex).toBe('48');
    });

    it('preserves user collapse on unchanged blocks while auto-expanding newly replaced blocks', async () => {
        const schema = makeBlockBuilderSchema(
            { collapsible: true, defaultCollapsed: false },
            {
                content: [
                    { type: 'hero', data: { heading: 'Original Hero' } },
                    { type: 'text', data: { body: 'Original Text' } },
                ],
            },
        );
        const mounted = track(
            mount(
                {
                    components: { FormProvider, FormNode },
                    props: { schema: { type: Object, required: true } },
                    template: `
                        <FormProvider :schema="schema">
                            <FormNode v-for="node in schema.schema" :key="node.path" :node="node" />
                        </FormProvider>
                    `,
                },
                {
                    props: { schema },
                    attachTo: document.body,
                },
            ),
        );
        await flush();

        const triggers = mounted.findAll('[data-slot="block-builder-item"] button[aria-expanded]');
        expect(triggers[0]?.attributes('aria-expanded')).toBe('true');
        expect(triggers[1]?.attributes('aria-expanded')).toBe('true');

        // User collapses the first block
        await triggers[0]!.trigger('click');
        await flush();
        expect(triggers[0]?.attributes('aria-expanded')).toBe('false');

        // Updating an unrelated field keeps the first block collapsed
        const provider = mounted.findComponent(FormProvider).vm;
        provider.runtime.setValue('enable_promo', true);
        await flush();
        expect(triggers[0]?.attributes('aria-expanded')).toBe('false');

        // External array replacement (e.g. draft restore / reset) prunes stale keys and auto-expands new blocks
        provider.runtime.setValue('content', [
            { type: 'hero', data: { heading: 'Restored Hero' } },
        ]);
        await flush();
        const restoredTriggers = mounted.findAll('[data-slot="block-builder-item"] button[aria-expanded]');
        expect(restoredTriggers).toHaveLength(1);
        expect(restoredTriggers[0]?.attributes('aria-expanded')).toBe('true');
    });
});

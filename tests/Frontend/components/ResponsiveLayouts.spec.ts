import { mount, type VueWrapper } from '@vue/test-utils';
import { nextTick } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import FormRenderer from '@/components/core/FormRenderer.vue';
import { BREAKPOINT_MAX_WIDTH_PX } from '@/engine/theme';
import type { CollapseBreakpoint, ContainerSchema, FieldSchema, FormMode, FormSchema } from '@/types';

type MediaChangeListener = (event: MediaQueryListEvent) => void;

interface MockMediaQueryEntry {
    query: string;
    matches: boolean;
    listeners: Set<MediaChangeListener>;
    addEventListener: ReturnType<typeof vi.fn>;
    removeEventListener: ReturnType<typeof vi.fn>;
    mql: MediaQueryList;
}

interface MockMatchMediaController {
    matchMediaMock: ReturnType<typeof vi.fn>;
    entries: Map<string, MockMediaQueryEntry>;
    setMatches: (next: boolean, targetQuery?: string) => void;
}

function createMockMatchMedia(
    initialMatches: (query: string) => boolean = () => false,
): MockMatchMediaController {
    const entries = new Map<string, MockMediaQueryEntry>();

    const matchMediaMock = vi.fn((query: string): MediaQueryList => {
        const existing = entries.get(query);
        if (existing) {
            return existing.mql;
        }

        const listeners = new Set<MediaChangeListener>();
        const addEventListener = vi.fn();
        const removeEventListener = vi.fn();

        addEventListener.mockImplementation(
            (type: string, listener: EventListenerOrEventListenerObject) => {
                if (type === 'change' && typeof listener === 'function') {
                    listeners.add(listener);
                }
            },
        );
        removeEventListener.mockImplementation(
            (type: string, listener: EventListenerOrEventListenerObject) => {
                if (type === 'change' && typeof listener === 'function') {
                    listeners.delete(listener);
                }
            },
        );

        const entry: MockMediaQueryEntry = {
            query,
            matches: initialMatches(query),
            listeners,
            addEventListener,
            removeEventListener,
            mql: {
                get matches(): boolean {
                    return entry.matches;
                },
                media: query,
                onchange: null,
                addListener: vi.fn(),
                removeListener: vi.fn(),
                addEventListener,
                removeEventListener,
                dispatchEvent: vi.fn(() => true),
            },
        };

        entries.set(query, entry);
        return entry.mql;
    });

    function setMatches(next: boolean, targetQuery?: string): void {
        for (const [query, entry] of entries.entries()) {
            if (targetQuery !== undefined && query !== targetQuery) {
                continue;
            }
            entry.matches = next;
            const event =
                typeof MediaQueryListEvent === 'function'
                    ? new MediaQueryListEvent('change', { matches: next, media: query })
                    : Object.assign(new Event('change'), { matches: next, media: query });
            for (const listener of Array.from(entry.listeners)) {
                listener(event);
            }
        }
    }

    return { matchMediaMock, entries, setMatches };
}

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    const name = overrides.name ?? 'field';
    return {
        nodeType: 'field',
        component: 'text',
        name,
        path: overrides.path ?? name,
        label: overrides.label ?? name,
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

function makeBaseSchema(
    id: string,
    node: ContainerSchema,
    initialValues: Record<string, unknown> = {},
    mode: FormMode = 'single_page',
): FormSchema {
    return {
        id,
        version: 1,
        contextToken: 'tok_responsive',
        errorBag: id,
        mode,
        endpoint: { url: '/save', method: 'POST' },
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
        initialValues,
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [node],
        actions: { position: 'footer', align: 'end', items: [] },
    };
}

function makeTabsSchema(
    propsOverrides: Record<string, unknown> = {},
    mode: FormMode = 'single_page',
): FormSchema {
    const makeTab = (
        name: string,
        label: string,
        fieldName: string,
        fieldLabel: string,
    ): ContainerSchema => ({
        nodeType: 'container',
        component: 'tab',
        name,
        path: name,
        label,
        description: null,
        icon: null,
        columnSpan: { default: 12 },
        columnStart: null,
        disabled: false,
        readonly: false,
        conditions: { visible: null, disabled: null, readonly: null },
        props: {},
        children: [makeField({ name: fieldName, path: fieldName, label: fieldLabel })],
    });

    const tabs: ContainerSchema = {
        nodeType: 'container',
        component: 'tabs',
        name: 'account_tabs',
        path: 'account_tabs',
        label: 'Account Settings',
        description: null,
        icon: null,
        columnSpan: { default: 12 },
        columnStart: null,
        disabled: false,
        readonly: false,
        conditions: { visible: null, disabled: null, readonly: null },
        props: {
            activeTab: 'general',
            ...propsOverrides,
        },
        children: [
            makeTab('general', 'General', 'display_name', 'Display Name'),
            makeTab('billing', 'Billing', 'billing_tax_id', 'Tax ID'),
            makeTab('security', 'Security', 'security_pin', 'Security PIN'),
        ],
    };

    return makeBaseSchema(
        'tabs-responsive-form',
        tabs,
        {
            display_name: 'Ada',
            billing_tax_id: 'DE-123',
            security_pin: '4242',
        },
        mode,
    );
}

function makeTableRepeaterSchema(
    initialRows: Array<Record<string, unknown>>,
    propsOverrides: Record<string, unknown> = {},
    mode: FormMode = 'single_page',
): FormSchema {
    const repeater: ContainerSchema = {
        nodeType: 'container',
        component: 'table_repeater',
        name: 'items',
        path: 'items',
        label: 'Order Items',
        description: null,
        icon: null,
        columnSpan: { default: 12 },
        columnStart: null,
        disabled: false,
        readonly: false,
        conditions: { visible: null, disabled: null, readonly: null },
        props: {
            minItems: 0,
            maxItems: 5,
            cloneable: true,
            reorderable: true,
            addLabel: 'Add row',
            emptyMessage: 'No order items yet.',
            ...propsOverrides,
        },
        children: [
            makeField({ name: 'title', path: '$.title', label: 'Item Title', default: 'New Item' }),
            makeField({ name: 'sku', path: '$.sku', label: 'SKU', default: 'SKU-0' }),
        ],
    };

    return makeBaseSchema('table-responsive-form', repeater, { items: initialRows }, mode);
}

function collectDuplicateIds(wrapper: VueWrapper, selector = '[id]'): string[] {
    const ids = wrapper
        .findAll(selector)
        .map((node) => node.attributes('id'))
        .filter((id): id is string => typeof id === 'string' && id.length > 0);
    const seen = new Set<string>();
    const duplicates: string[] = [];
    for (const id of ids) {
        if (seen.has(id)) {
            duplicates.push(id);
        }
        seen.add(id);
    }
    return duplicates;
}

async function flush(): Promise<void> {
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
    await nextTick();
}

describe('ResponsiveLayouts (TabsLayout & TableRepeaterLayout)', () => {
    const wrappers: VueWrapper[] = [];
    const originalMatchMediaDescriptor = Object.getOwnPropertyDescriptor(window, 'matchMedia');

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    function installMatchMedia(mock: MockMatchMediaController['matchMediaMock'] | undefined): void {
        Object.defineProperty(window, 'matchMedia', {
            configurable: true,
            writable: true,
            value: mock,
        });
    }

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
        if (originalMatchMediaDescriptor) {
            Object.defineProperty(window, 'matchMedia', originalMatchMediaDescriptor);
        } else {
            Object.defineProperty(window, 'matchMedia', {
                configurable: true,
                writable: true,
                value: undefined,
            });
        }
    });

    describe('TabsLayout collapseToAccordionOn', () => {
        const breakpoints: CollapseBreakpoint[] = ['sm', 'md', 'lg', 'xl'];

        it.each(breakpoints)(
            'queries exact max-width media threshold for breakpoint "%s"',
            async (bp) => {
                const controller = createMockMatchMedia(() => false);
                installMatchMedia(controller.matchMediaMock);

                const wrapper = track(
                    mount(FormRenderer, {
                        props: { schema: makeTabsSchema({ collapseToAccordionOn: bp }) },
                    }),
                );
                await flush();

                const expectedQuery = `(max-width: ${BREAKPOINT_MAX_WIDTH_PX[bp]}px)`;
                expect(controller.matchMediaMock).toHaveBeenCalledWith(expectedQuery);
                expect(wrapper.find('[data-layout-mode="tabs"]').exists()).toBe(true);
                expect(wrapper.find('[data-layout-mode="accordion"]').exists()).toBe(false);

                controller.setMatches(true, expectedQuery);
                await flush();

                expect(wrapper.find('[data-layout-mode="accordion"]').exists()).toBe(true);
                expect(wrapper.find('[data-layout-mode="tabs"]').exists()).toBe(false);
            },
        );

        it('falls back safely to tabs mode when window.matchMedia is missing (SSR-safe)', async () => {
            installMatchMedia(undefined);

            const wrapper = track(
                mount(FormRenderer, {
                    props: { schema: makeTabsSchema({ collapseToAccordionOn: 'md' }) },
                }),
            );
            await flush();

            expect(wrapper.find('[data-layout-mode="tabs"]').exists()).toBe(true);
            expect(wrapper.find('[data-layout-mode="accordion"]').exists()).toBe(false);
            expect(collectDuplicateIds(wrapper)).toEqual([]);
        });

        it('keeps tabs mode and skips matchMedia when collapseToAccordionOn is unset or invalid', async () => {
            const controller = createMockMatchMedia(() => true);
            installMatchMedia(controller.matchMediaMock);

            const wrapper = track(
                mount(FormRenderer, {
                    props: { schema: makeTabsSchema({ collapseToAccordionOn: null }) },
                }),
            );
            await flush();

            expect(controller.matchMediaMock).not.toHaveBeenCalled();
            expect(wrapper.find('[data-layout-mode="tabs"]').exists()).toBe(true);
            expect(wrapper.find('[data-layout-mode="accordion"]').exists()).toBe(false);
        });

        it('morphs single DOM tree between tabs and accordion with zero duplicate field ids and preserves activeTab', async () => {
            const controller = createMockMatchMedia(() => false);
            installMatchMedia(controller.matchMediaMock);

            const wrapper = track(
                mount(FormRenderer, {
                    attachTo: document.body,
                    props: { schema: makeTabsSchema({ collapseToAccordionOn: 'md' }) },
                }),
            );
            await flush();

            // Initially in tabs mode with General active and exactly 3 unique field inputs
            expect(wrapper.find('[data-layout-mode="tabs"]').exists()).toBe(true);
            expect(wrapper.find('[data-layout-mode="accordion"]').exists()).toBe(false);
            expect(collectDuplicateIds(wrapper)).toEqual([]);
            const initialInputIds = wrapper
                .findAll('input[id]')
                .map((el) => el.attributes('id'));
            expect(initialInputIds).toHaveLength(3);

            // Switch to Billing tab on desktop
            const billingTab = wrapper
                .findAll('[role="tab"]')
                .find((btn) => btn.text().includes('Billing'));
            expect(billingTab).toBeDefined();
            await billingTab!.trigger('mousedown', { button: 0, ctrlKey: false });
            await flush();
            expect(billingTab!.attributes('data-state')).toBe('active');

            // Resize to mobile: morphs to accordion with Billing still open, zero duplicate ids
            controller.setMatches(true);
            await flush();

            expect(wrapper.find('[data-layout-mode="accordion"]').exists()).toBe(true);
            expect(wrapper.find('[data-layout-mode="tabs"]').exists()).toBe(false);
            expect(collectDuplicateIds(wrapper)).toEqual([]);
            expect(
                wrapper.findAll('input[id]').map((el) => el.attributes('id')),
            ).toEqual(initialInputIds);

            const billingAccordionTrigger = wrapper
                .findAll('[data-layout-mode="accordion"] button')
                .find((btn) => btn.text().includes('Billing'));
            const generalAccordionTrigger = wrapper
                .findAll('[data-layout-mode="accordion"] button')
                .find((btn) => btn.text().includes('General'));
            expect(billingAccordionTrigger?.attributes('data-state')).toBe('open');
            expect(billingAccordionTrigger?.classes()).toContain('fb-touch-target');
            expect(generalAccordionTrigger?.attributes('data-state')).toBe('closed');

            // Value inside Billing input remains intact
            expect(wrapper.get<HTMLInputElement>('input[name="billing_tax_id"]').element.value).toBe(
                'DE-123',
            );

            // Switch to Security in accordion mode, then resize back to desktop
            const securityAccordionTrigger = wrapper
                .findAll('[data-layout-mode="accordion"] button')
                .find((btn) => btn.text().includes('Security'));
            expect(securityAccordionTrigger).toBeDefined();
            await securityAccordionTrigger!.trigger('click');
            await flush();
            expect(securityAccordionTrigger!.attributes('data-state')).toBe('open');

            controller.setMatches(false);
            await flush();

            expect(wrapper.find('[data-layout-mode="tabs"]').exists()).toBe(true);
            expect(wrapper.find('[data-layout-mode="accordion"]').exists()).toBe(false);
            expect(collectDuplicateIds(wrapper)).toEqual([]);

            const securityTab = wrapper
                .findAll('[role="tab"]')
                .find((btn) => btn.text().includes('Security'));
            expect(securityTab?.attributes('data-state')).toBe('active');
        });

        it('restores defaultTab when resizing from a collapsed accordion back to tabs mode', async () => {
            const controller = createMockMatchMedia(() => true);
            installMatchMedia(controller.matchMediaMock);

            const wrapper = track(
                mount(FormRenderer, {
                    props: { schema: makeTabsSchema({ collapseToAccordionOn: 'sm' }) },
                }),
            );
            await flush();

            const generalTrigger = wrapper
                .findAll('[data-layout-mode="accordion"] button')
                .find((btn) => btn.text().includes('General'));
            expect(generalTrigger?.attributes('data-state')).toBe('open');

            // Collapse the open accordion item so activeTab becomes ''
            await generalTrigger!.trigger('click');
            await flush();
            expect(generalTrigger!.attributes('data-state')).toBe('closed');

            // Returning to desktop tabs mode restores defaultTab ('general')
            controller.setMatches(false);
            await flush();

            const generalTab = wrapper
                .findAll('[role="tab"]')
                .find((btn) => btn.text().includes('General'));
            expect(generalTab?.attributes('data-state')).toBe('active');
        });

        it('activates hidden tab via runtime.revealRequest in both tabs and accordion modes', async () => {
            const controller = createMockMatchMedia(() => false);
            installMatchMedia(controller.matchMediaMock);

            const wrapper = track(
                mount(FormRenderer, {
                    props: { schema: makeTabsSchema({ collapseToAccordionOn: 'md' }) },
                }),
            );
            await flush();

            // Reveal Billing while in tabs mode
            wrapper.vm.runtime.requestRevealPath('billing_tax_id');
            await flush();

            const billingTab = wrapper
                .findAll('[role="tab"]')
                .find((btn) => btn.text().includes('Billing'));
            expect(billingTab?.attributes('data-state')).toBe('active');

            // Morph to accordion mode and reveal Security
            controller.setMatches(true);
            await flush();

            wrapper.vm.runtime.requestRevealPath('security_pin');
            await flush();

            const securityTrigger = wrapper
                .findAll('[data-layout-mode="accordion"] button')
                .find((btn) => btn.text().includes('Security'));
            expect(securityTrigger?.attributes('data-state')).toBe('open');
        });

        it('cleans up matchMedia change listener on unmount', async () => {
            const controller = createMockMatchMedia(() => false);
            installMatchMedia(controller.matchMediaMock);

            const wrapper = mount(FormRenderer, {
                props: { schema: makeTabsSchema({ collapseToAccordionOn: 'lg' }) },
            });
            await flush();

            const query = `(max-width: ${BREAKPOINT_MAX_WIDTH_PX.lg}px)`;
            const entry = controller.entries.get(query);
            expect(entry).toBeDefined();
            expect(entry!.addEventListener).toHaveBeenCalledTimes(1);
            expect(entry!.addEventListener.mock.calls[0]?.[0]).toBe('change');
            const registeredHandler = entry!.addEventListener.mock.calls[0]?.[1];
            expect(typeof registeredHandler).toBe('function');

            wrapper.unmount();
            expect(entry!.removeEventListener).toHaveBeenCalledTimes(1);
            expect(entry!.removeEventListener).toHaveBeenCalledWith('change', registeredHandler);
            expect(entry!.listeners.size).toBe(0);
        });

        it('stays in read-only stacked view mode even when viewport matches collapse breakpoint', async () => {
            const controller = createMockMatchMedia(() => true);
            installMatchMedia(controller.matchMediaMock);

            const wrapper = track(
                mount(FormRenderer, {
                    props: { schema: makeTabsSchema({ collapseToAccordionOn: 'xl' }, 'view') },
                }),
            );
            await flush();

            expect(wrapper.find('[data-layout-mode="tabs"]').exists()).toBe(false);
            expect(wrapper.find('[data-layout-mode="accordion"]').exists()).toBe(false);
            expect(wrapper.findAll('section')).toHaveLength(3);
        });
    });

    describe('TableRepeaterLayout stackOnMobile', () => {
        const sampleRows = [
            { title: 'Widget A', sku: 'W-100' },
            { title: 'Widget B', sku: 'W-200' },
        ];

        it('defaults stackOnMobile: true to md (767px) breakpoint', async () => {
            const controller = createMockMatchMedia(() => false);
            installMatchMedia(controller.matchMediaMock);

            const wrapper = track(
                mount(FormRenderer, {
                    props: { schema: makeTableRepeaterSchema(sampleRows, { stackOnMobile: true }) },
                }),
            );
            await flush();

            expect(controller.matchMediaMock).toHaveBeenCalledWith(
                `(max-width: ${BREAKPOINT_MAX_WIDTH_PX.md}px)`,
            );
            expect(wrapper.find('[data-layout-mode="table"]').exists()).toBe(true);
            expect(wrapper.find('[data-layout-mode="stacked"]').exists()).toBe(false);

            controller.setMatches(true);
            await flush();

            expect(wrapper.find('[data-layout-mode="stacked"]').exists()).toBe(true);
            expect(wrapper.find('[data-layout-mode="table"]').exists()).toBe(false);
        });

        it.each<CollapseBreakpoint>(['sm', 'md', 'lg', 'xl'])(
            'supports explicit stackOnMobile breakpoint "%s"',
            async (bp) => {
                const controller = createMockMatchMedia(() => true);
                installMatchMedia(controller.matchMediaMock);

                const wrapper = track(
                    mount(FormRenderer, {
                        props: { schema: makeTableRepeaterSchema(sampleRows, { stackOnMobile: bp }) },
                    }),
                );
                await flush();

                expect(controller.matchMediaMock).toHaveBeenCalledWith(
                    `(max-width: ${BREAKPOINT_MAX_WIDTH_PX[bp]}px)`,
                );
                expect(wrapper.find('[data-layout-mode="stacked"]').exists()).toBe(true);
                expect(wrapper.find('table').exists()).toBe(false);
            },
        );

        it('disables stacking and skips matchMedia when stackOnMobile is false', async () => {
            const controller = createMockMatchMedia(() => true);
            installMatchMedia(controller.matchMediaMock);

            const wrapper = track(
                mount(FormRenderer, {
                    props: { schema: makeTableRepeaterSchema(sampleRows, { stackOnMobile: false }) },
                }),
            );
            await flush();

            expect(controller.matchMediaMock).not.toHaveBeenCalled();
            expect(wrapper.find('[data-layout-mode="table"]').exists()).toBe(true);
            expect(wrapper.find('[data-layout-mode="stacked"]').exists()).toBe(false);
        });

        it('falls back safely to table mode when window.matchMedia is missing (SSR-safe)', async () => {
            installMatchMedia(undefined);

            const wrapper = track(
                mount(FormRenderer, {
                    props: { schema: makeTableRepeaterSchema(sampleRows, { stackOnMobile: true }) },
                }),
            );
            await flush();

            expect(wrapper.find('[data-layout-mode="table"]').exists()).toBe(true);
            expect(wrapper.find('[data-layout-mode="stacked"]').exists()).toBe(false);
            expect(collectDuplicateIds(wrapper, 'input[id]')).toEqual([]);
        });

        it('morphs single DOM tree with zero duplicate input ids, preserves row values & error badges, and restores top labels on mobile', async () => {
            const controller = createMockMatchMedia(() => false);
            installMatchMedia(controller.matchMediaMock);

            const wrapper = track(
                mount(FormRenderer, {
                    attachTo: document.body,
                    props: { schema: makeTableRepeaterSchema(sampleRows, { stackOnMobile: true }) },
                }),
            );
            await flush();

            // Desktop table mode: hidden cell labels, unique input ids
            expect(wrapper.find('[data-layout-mode="table"]').exists()).toBe(true);
            expect(wrapper.find('[data-layout-mode="stacked"]').exists()).toBe(false);
            expect(wrapper.find('table').exists()).toBe(true);
            const desktopInputIds = wrapper
                .findAll('input[id]')
                .map((el) => el.attributes('id'));
            expect(desktopInputIds).toHaveLength(4);
            expect(collectDuplicateIds(wrapper)).toEqual([]);

            const desktopLabels = wrapper.findAll('tbody label');
            expect(desktopLabels).toHaveLength(4);
            for (const label of desktopLabels) {
                expect(label.element.closest('.sr-only')).not.toBeNull();
            }

            // Edit row 0 title and attach validation error before resize
            await wrapper.get('input[name="items.0.title"]').setValue('Updated Widget');
            wrapper.vm.runtime.setErrors({ 'items.0.sku': ['SKU is already taken.'] });
            await flush();

            // Resize to mobile: morphs to stacked cards
            controller.setMatches(true);
            await flush();

            expect(wrapper.find('[data-layout-mode="stacked"]').exists()).toBe(true);
            expect(wrapper.find('[data-layout-mode="table"]').exists()).toBe(false);
            expect(wrapper.find('table').exists()).toBe(false);

            // Single DOM tree: exact same unique input ids (no duplicates)
            const mobileInputIds = wrapper
                .findAll('input[id]')
                .map((el) => el.attributes('id'));
            expect(mobileInputIds).toEqual(desktopInputIds);
            expect(collectDuplicateIds(wrapper)).toEqual([]);

            // Values and row error/dirty indicators preserved
            expect(wrapper.get<HTMLInputElement>('input[name="items.0.title"]').element.value).toBe(
                'Updated Widget',
            );
            const row0Card = wrapper.get('[data-slot="repeater-item"][data-repeater-index="0"]');
            expect(row0Card.attributes('data-invalid')).toBe('true');
            expect(row0Card.attributes('data-dirty')).toBe('true');
            expect(row0Card.text()).toContain('Row 1');
            expect(row0Card.text()).toContain('1');
            expect(row0Card.text()).toContain('SKU is already taken.');

            // Mobile cards restore visible top labels (not wrapped in sr-only)
            const mobileLabels = wrapper.findAll('[data-layout-mode="stacked"] label');
            expect(mobileLabels).toHaveLength(4);
            for (const label of mobileLabels) {
                expect(label.element.closest('.sr-only')).toBeNull();
            }

            // Row action buttons have touch-target sizing class
            const actionButtons = row0Card.findAll('button');
            expect(actionButtons.length).toBeGreaterThanOrEqual(3);
            for (const button of actionButtons) {
                expect(button.classes()).toContain('fb-touch-target');
            }

            // Edit on mobile and resize back to desktop to verify round-trip reactivity
            await wrapper.get('input[name="items.1.sku"]').setValue('W-299');
            controller.setMatches(false);
            await flush();

            expect(wrapper.find('[data-layout-mode="table"]').exists()).toBe(true);
            expect(wrapper.find('[data-layout-mode="stacked"]').exists()).toBe(false);
            expect(collectDuplicateIds(wrapper)).toEqual([]);
            expect(wrapper.get<HTMLInputElement>('input[name="items.0.title"]').element.value).toBe(
                'Updated Widget',
            );
            expect(wrapper.get<HTMLInputElement>('input[name="items.1.sku"]').element.value).toBe(
                'W-299',
            );
            expect(
                wrapper
                    .get('[data-slot="repeater-item"][data-repeater-index="0"]')
                    .attributes('data-invalid'),
            ).toBe('true');
        });

        it('restores focus after add, reorder, and remove in stacked mobile mode', async () => {
            const controller = createMockMatchMedia(() => true);
            installMatchMedia(controller.matchMediaMock);

            const wrapper = track(
                mount(FormRenderer, {
                    attachTo: document.body,
                    props: { schema: makeTableRepeaterSchema([], { stackOnMobile: true }) },
                }),
            );
            await flush();

            // 1. Add first row -> focuses first input inside row 0 card
            await wrapper.get('button[data-repeater-action="add"]').trigger('click');
            await flush();
            expect(wrapper.find('[data-layout-mode="stacked"]').exists()).toBe(true);
            expect(document.activeElement).toBe(
                wrapper.get('[data-repeater-index="0"] input[name="items.0.title"]').element,
            );

            // 2. Add second row -> focuses first input inside row 1 card
            await wrapper.get('button[data-repeater-action="add"]').trigger('click');
            await flush();
            expect(document.activeElement).toBe(
                wrapper.get('[data-repeater-index="1"] input[name="items.1.title"]').element,
            );

            // 3. Move row 0 down to index 1 -> restores focus to move-down button (or fallback move-up) at index 1
            await wrapper
                .get('[data-repeater-index="0"] button[data-repeater-action="move-down"]')
                .trigger('click');
            await flush();
            const movedRowCard = wrapper.get('[data-repeater-index="1"]');
            expect(document.activeElement).toBe(
                movedRowCard.get('button[data-repeater-action="move-up"]').element,
            );

            // 4. Move row 1 up to index 0 -> restores focus to move-down fallback (since move-up disabled at index 0)
            await wrapper
                .get('[data-repeater-index="1"] button[data-repeater-action="move-up"]')
                .trigger('click');
            await flush();
            expect(document.activeElement).toBe(
                wrapper.get('[data-repeater-index="0"] button[data-repeater-action="move-down"]')
                    .element,
            );

            // 5. Remove row 0 -> restores focus to remaining row 0 remove button
            await wrapper
                .get('[data-repeater-index="0"] button[data-repeater-action="remove"]')
                .trigger('click');
            await flush();
            expect(wrapper.findAll('[data-slot="repeater-item"]')).toHaveLength(1);
            expect(document.activeElement).toBe(
                wrapper.get('[data-repeater-index="0"] button[data-repeater-action="remove"]')
                    .element,
            );

            // 6. Remove final row -> restores focus to primary Add button in empty state
            await wrapper
                .get('[data-repeater-index="0"] button[data-repeater-action="remove"]')
                .trigger('click');
            await flush();
            expect(wrapper.findAll('[data-slot="repeater-item"]')).toHaveLength(0);
            expect(document.activeElement).toBe(
                wrapper.get('button[data-repeater-action="add"]').element,
            );
        });

        it('cleans up matchMedia change listener on unmount', async () => {
            const controller = createMockMatchMedia(() => false);
            installMatchMedia(controller.matchMediaMock);

            const wrapper = mount(FormRenderer, {
                props: { schema: makeTableRepeaterSchema(sampleRows, { stackOnMobile: 'lg' }) },
            });
            await flush();

            const query = `(max-width: ${BREAKPOINT_MAX_WIDTH_PX.lg}px)`;
            const entry = controller.entries.get(query);
            expect(entry).toBeDefined();
            expect(entry!.addEventListener).toHaveBeenCalledTimes(1);
            expect(entry!.addEventListener.mock.calls[0]?.[0]).toBe('change');
            const registeredHandler = entry!.addEventListener.mock.calls[0]?.[1];
            expect(typeof registeredHandler).toBe('function');

            wrapper.unmount();
            expect(entry!.removeEventListener).toHaveBeenCalledTimes(1);
            expect(entry!.removeEventListener).toHaveBeenCalledWith('change', registeredHandler);
            expect(entry!.listeners.size).toBe(0);
        });

        it('does not switch to mobile stacked cards in view mode', async () => {
            const controller = createMockMatchMedia(() => true);
            installMatchMedia(controller.matchMediaMock);

            const wrapper = track(
                mount(FormRenderer, {
                    props: {
                        schema: makeTableRepeaterSchema(sampleRows, { stackOnMobile: true }, 'view'),
                    },
                }),
            );
            await flush();

            expect(wrapper.find('[data-layout-mode="stacked"]').exists()).toBe(false);
            expect(wrapper.find('[data-layout-mode="table"]').exists()).toBe(true);
            expect(wrapper.find('button[data-repeater-action="remove"]').exists()).toBe(false);
        });

        it('hides FieldReviewBadge inside table cells and renders it in stacked mobile cards', async () => {
            const controller = createMockMatchMedia(() => false);
            installMatchMedia(controller.matchMediaMock);

            const baseSchema = makeTableRepeaterSchema(sampleRows, { stackOnMobile: true });
            const schema: FormSchema = {
                ...baseSchema,
                reviews: {
                    enabled: true,
                    canReview: true,
                    endpoint: '/_forms/reviews',
                    lockApprovedOnChangesRequested: true,
                    lockedFields: [],
                    flaggedFields: ['items.0.title'],
                },
                reviewComments: {
                    'items.0.title': [
                        {
                            id: 'rev-row-0',
                            fieldPath: 'items.0.title',
                            authorName: 'Reviewer',
                            status: 'changes_requested',
                            body: 'Clarify item title.',
                            createdAt: '2026-12-20T12:00:00Z',
                            resolvedAt: null,
                        },
                    ],
                },
            };

            const wrapper = track(
                mount(FormRenderer, {
                    props: { schema },
                }),
            );
            await flush();

            expect(wrapper.find('[data-layout-mode="table"]').exists()).toBe(true);
            expect(wrapper.findAll('[data-slot="field-review-badge"]')).toHaveLength(0);

            controller.setMatches(true);
            await flush();

            expect(wrapper.find('[data-layout-mode="stacked"]').exists()).toBe(true);
            expect(wrapper.findAll('[data-slot="field-review-badge"]').length).toBeGreaterThan(0);

            controller.setMatches(false);
            await flush();

            expect(wrapper.find('[data-layout-mode="table"]').exists()).toBe(true);
            expect(wrapper.findAll('[data-slot="field-review-badge"]')).toHaveLength(0);
        });
    });
});

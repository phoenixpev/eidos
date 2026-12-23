import { readdirSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { nextTick } from 'vue';
import {
    buildDependencyGraph as buildCoreDependencyGraph,
    type FormSchemaLike,
} from '@eidos/form-builder-core';
import FormDependencyGraph from '@/components/dev/graph/FormDependencyGraph.vue';
import { buildDependencyGraph as buildAppDependencyGraph } from '@/engine/graph';
import type { FieldSchema, FormSchema } from '@/types/schema';

function makeField(overrides: Partial<FieldSchema>): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        name: 'field',
        path: 'field',
        label: 'Field',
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

function makeGraphSchema(): FormSchema {
    return {
        id: 'graph-parity-ui',
        version: 1,
        contextToken: 'tok_graph',
        errorBag: 'graph-parity-ui',
        mode: 'single_page',
        endpoint: { url: '/submit', method: 'POST' },
        ui: {
            theme: 'default',
            density: 'comfortable',
            columns: 12,
            gap: 4,
            labelPosition: 'top',
            showProgress: false,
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
            debounceMs: 150,
        },
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 1500,
            endpoint: null,
            ttlHours: 24,
            pendingRestore: null,
        },
        drafts: {
            enabled: false,
            activeDraftId: null,
            endpoint: null,
            availableDrafts: [],
        },
        initialValues: { net_amount: 0, apply_tax: false },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [
            makeField({
                name: 'net_amount',
                path: 'net_amount',
                label: 'Net amount',
                component: 'calculated',
                formula: {
                    expression: 'apply_tax * 100',
                    ast: {
                        type: 'binary',
                        op: '*',
                        left: { type: 'ref', path: 'apply_tax' },
                        right: { type: 'literal', value: 100 },
                    },
                    dependencies: { fields: ['apply_tax'], variables: [] },
                },
            }),
            makeField({
                name: 'apply_tax',
                path: 'apply_tax',
                label: 'Apply tax',
                component: 'toggle',
                conditions: {
                    visible: { op: 'gt', field: 'net_amount', value: 0 },
                    disabled: null,
                    readonly: null,
                    required: null,
                    fetch: null,
                },
            }),
            makeField({
                name: 'cond_a',
                path: 'cond_a',
                label: 'Cond A',
                conditions: {
                    visible: { op: 'filled', field: 'cond_b' },
                    disabled: null,
                    readonly: null,
                    required: null,
                    fetch: null,
                },
            }),
            makeField({
                name: 'cond_b',
                path: 'cond_b',
                label: 'Cond B',
                conditions: {
                    visible: { op: 'filled', field: 'cond_a' },
                    disabled: null,
                    readonly: null,
                    required: null,
                    fetch: null,
                },
            }),
            makeField({
                name: 'orphan_ref',
                path: 'orphan_ref',
                label: 'Orphan Ref',
                conditions: {
                    visible: { op: 'filled', field: 'pruned_secret' },
                    disabled: null,
                    readonly: null,
                    required: null,
                    fetch: null,
                },
            }),
        ],
        actions: {
            position: 'footer',
            align: 'end',
            items: [],
        },
    };
}

describe('FormDependencyGraph parity & accessibility', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('keeps @/engine/graph strictly identical to @eidos/form-builder-core across all 10 fixtures', () => {
        const fixturesDir = resolve(process.cwd(), 'tests/Fixtures/graph');
        const files = readdirSync(fixturesDir)
            .filter((file) => file.endsWith('.json'))
            .sort();

        expect(files).toHaveLength(10);
        for (const file of files) {
            const parsed = JSON.parse(readFileSync(resolve(fixturesDir, file), 'utf8')) as {
                schema: FormSchemaLike;
            };
            expect(buildAppDependencyGraph(parsed.schema)).toEqual(
                buildCoreDependencyGraph(parsed.schema),
            );
        }
    });

    it('renders SVG diagram + role="grid" table fallback with non-color cycle markers and keyboard nav', async () => {
        const schema = makeGraphSchema();
        const wrapper = mount(FormDependencyGraph, {
            attachTo: document.body,
            props: {
                schema,
                values: { net_amount: 0, apply_tax: false },
            },
        });

        // SVG diagram present with group role, title/desc, visible focus styles, and non-color cycle markers
        const svg = wrapper.find('svg[role="group"]');
        expect(svg.exists()).toBe(true);
        expect(svg.find('title').text()).toBe('Form dependency graph');
        expect(svg.find('desc').text()).toContain('Use the list table below');

        const nodeButtons = svg.findAll('[role="button"][tabindex="0"]');
        expect(nodeButtons.length).toBe(6);
        for (const nodeButton of nodeButtons) {
            expect(nodeButton.classes()).toContain('group');
            const rect = nodeButton.find('rect');
            expect(rect.exists()).toBe(true);
            expect(rect.classes()).toContain('group-focus-visible:stroke-fb-ring');
            expect(rect.classes()).toContain('group-focus-visible:stroke-[3]');
        }

        const errorNodes = svg.findAll('[data-state="cycle-error"]');
        const warningNodes = svg.findAll('[data-state="cycle-warning"]');
        expect(errorNodes.length).toBeGreaterThanOrEqual(2);
        expect(warningNodes.length).toBeGreaterThanOrEqual(2);
        expect(errorNodes[0]?.text()).toContain('!');
        expect(warningNodes[0]?.text()).toContain('△');

        // Cycle banners carry non-color symbols and semantic roles
        expect(wrapper.find('p[role="alert"][data-state="cycle-error"]').text()).toContain(
            '! Value-flow cycle (error):',
        );
        expect(wrapper.find('p[role="status"][data-state="cycle-warning"]').text()).toContain(
            '△ Condition cycle (warning):',
        );

        // role="grid" table fallback always present alongside SVG
        const grid = wrapper.find('table[role="grid"]');
        expect(grid.exists()).toBe(true);
        const rows = grid.findAll('tbody tr[role="row"]');
        expect(rows.length).toBe(6); // 5 real + 1 ghost node
        expect(grid.text()).toContain('! cycle error');
        expect(grid.text()).toContain('△ cycle warning');
        expect(grid.text()).toContain('not visible to you');

        // Keyboard navigation: ArrowDown, End, Home, Enter selects node and opens explain panel
        const firstRowEl = rows[0]?.element as HTMLTableRowElement;
        firstRowEl.focus();
        await rows[0]?.trigger('keydown', { key: 'ArrowDown' });
        expect(document.activeElement).toBe(rows[1]?.element);

        await rows[1]?.trigger('keydown', { key: 'End' });
        expect(document.activeElement).toBe(rows[rows.length - 1]?.element);

        await rows[rows.length - 1]?.trigger('keydown', { key: 'Home' });
        expect(document.activeElement).toBe(firstRowEl);

        const applyTaxRow = rows.find((row) => row.text().includes('apply_tax'));
        expect(applyTaxRow).toBeDefined();
        await applyTaxRow?.trigger('keydown', { key: 'Enter' });
        await nextTick();

        expect(wrapper.emitted('graph-node-selected')).toEqual([[{ nodeId: 'apply_tax' }]]);
        const explainPanel = wrapper.find('[data-slot="graph-explain"]');
        expect(explainPanel.exists()).toBe(true);
        expect(explainPanel.text()).toContain('Why is "apply_tax" in this state?');

        wrapper.unmount();
    });

    it('disables SVG diagram and forces accessible list view above maxRenderedNodes', () => {
        const wrapper = mount(FormDependencyGraph, {
            props: {
                schema: makeGraphSchema(),
                maxRenderedNodes: 2,
            },
        });

        expect(wrapper.find('svg[role="group"]').exists()).toBe(false);
        expect(wrapper.find('table[role="grid"]').exists()).toBe(true);
        const diagramBtn = wrapper
            .findAll('button')
            .find((btn) => btn.text().trim() === 'Diagram');
        expect(diagramBtn?.attributes('disabled')).toBeDefined();
        expect(wrapper.text()).toContain('Diagram disabled above 2 nodes');

        wrapper.unmount();
    });
});

<script setup lang="ts">
import {
    FieldPlayground,
    FormDebugInspector,
    FormDependencyGraph,
    type GraphNodeSelectedEventPayload,
    type PlaygroundPayload,
} from '@eidos/laravel-forms/dev';
import {
    FormRenderer,
    type FieldSchema,
    type FormSchema,
} from '@eidos/laravel-forms';
import { Head } from '@inertiajs/vue3';
import { computed, shallowRef, useTemplateRef } from 'vue';
import DemoLayout from '../../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

type DevTabId = 'graph' | 'playground' | 'inspector';

const props = defineProps<{
    form?: FormSchema | null;
    playground?: PlaygroundPayload | null;
}>();

function createField(partial: Pick<FieldSchema, 'component' | 'name' | 'path' | 'label'> & Partial<FieldSchema>): FieldSchema {
    return {
        nodeType: 'field',
        placeholder: null,
        hint: null,
        tooltip: null,
        prefix: null,
        suffix: null,
        icon: null,
        copyable: false,
        columnSpan: null,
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
        unmaskOnSubmit: false,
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
        ...partial,
    };
}

const DEFAULT_FORM: FormSchema = {
    id: 'dev-tooling-sample',
    version: 1,
    contextToken: 'demo-local-only',
    errorBag: 'devToolingSample',
    mode: 'single_page',
    endpoint: { url: '/demo/dev-tooling', method: 'POST' },
    ui: {
        theme: 'default',
        density: 'comfortable',
        columns: 2,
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
        mode: 'on_blur',
        usePrecognition: false,
        endpoint: '/demo/dev-tooling',
        debounceMs: 250,
    },
    autosave: {
        enabled: false,
        driver: 'null',
        debounceMs: 500,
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
    initialValues: {
        account_type: 'business',
        company_name: 'Acme Studio',
        seat_count: 5,
        unit_price: 49,
        estimated_total: 245,
    },
    readOnlyValues: {},
    deprecatedFields: {
        legacy_tier: 'Use plan_tier instead.',
    },
    dev: {
        inspectorEnabled: true,
        redactedPaths: ['tax_id'],
        fakeDataEndpoint: null,
        showPii: false,
    },
    schema: [
        createField({
            component: 'select',
            name: 'account_type',
            path: 'account_type',
            label: 'Account type',
            required: true,
            options: [
                { value: 'personal', label: 'Personal' },
                { value: 'business', label: 'Business' },
            ],
        }),
        createField({
            component: 'text',
            name: 'company_name',
            path: 'company_name',
            label: 'Company name',
            conditions: {
                visible: { op: 'equals', field: 'account_type', value: 'business' },
                disabled: null,
                readonly: null,
                required: { op: 'equals', field: 'account_type', value: 'business' },
                fetch: null,
            },
        }),
        createField({
            component: 'number',
            name: 'seat_count',
            path: 'seat_count',
            label: 'Seat count',
            default: 5,
        }),
        createField({
            component: 'number',
            name: 'unit_price',
            path: 'unit_price',
            label: 'Price per seat',
            default: 49,
        }),
        createField({
            component: 'calculated',
            name: 'estimated_total',
            path: 'estimated_total',
            label: 'Estimated total',
            readonly: true,
            formula: 'seat_count * unit_price',
        }),
    ],
    actions: {
        position: 'footer',
        align: 'end',
        items: [
            {
                type: 'reset',
                name: 'reset',
                label: 'Reset',
                loadingLabel: 'Resetting...',
                variant: 'outline',
                icon: null,
                disabled: false,
                conditions: { visible: null, disabled: null },
                confirm: null,
                url: null,
                postSubmit: null,
                preserveFields: [],
                reloadOnly: [],
            },
        ],
    },
};

const DEFAULT_PLAYGROUND: PlaygroundPayload = {
    environment: 'local',
    themes: ['default', 'minimal', 'bordered'],
    densities: ['compact', 'comfortable', 'spacious'],
    states: ['default', 'filled', 'disabled', 'readonly', 'loading', 'warning', 'error'],
    registeredForms: [
        {
            key: 'dev-tooling-sample',
            id: 'dev-tooling-sample',
            version: 1,
            fieldCount: 5,
            deprecatedCount: 1,
        },
    ],
    fields: [
        {
            key: 'text',
            label: 'TextInput',
            className: 'Eidos\\Forms\\Fields\\TextInput',
            category: 'built_in',
            isSensitive: false,
            sampleValue: 'Sample text value',
            states: ['default', 'filled', 'disabled', 'readonly', 'error'],
            schema: createField({
                component: 'text',
                name: 'playground_text',
                path: 'playground_text',
                label: 'Text input',
                placeholder: 'Enter text...',
                hint: 'Helper guidance rendered beneath the control.',
            }),
        },
        {
            key: 'select',
            label: 'Select',
            className: 'Eidos\\Forms\\Fields\\Select',
            category: 'built_in',
            isSensitive: false,
            sampleValue: 'business',
            states: ['default', 'filled', 'disabled', 'error'],
            schema: createField({
                component: 'select',
                name: 'playground_select',
                path: 'playground_select',
                label: 'Account tier',
                options: [
                    { value: 'starter', label: 'Starter' },
                    { value: 'business', label: 'Business' },
                    { value: 'enterprise', label: 'Enterprise' },
                ],
            }),
        },
        {
            key: 'toggle',
            label: 'Toggle',
            className: 'Eidos\\Forms\\Fields\\Toggle',
            category: 'built_in',
            isSensitive: false,
            sampleValue: true,
            states: ['default', 'filled', 'disabled'],
            schema: createField({
                component: 'toggle',
                name: 'playground_toggle',
                path: 'playground_toggle',
                label: 'Enable notifications',
            }),
        },
    ],
};

const activeTab = shallowRef<DevTabId>('graph');
const selectedNodeId = shallowRef<string | null>(null);
const formRef = useTemplateRef<InstanceType<typeof FormRenderer>>('formRef');
const graphTabRef = useTemplateRef<HTMLButtonElement>('graphTabEl');
const playgroundTabRef = useTemplateRef<HTMLButtonElement>('playgroundTabEl');
const inspectorTabRef = useTemplateRef<HTMLButtonElement>('inspectorTabEl');

const effectiveForm = computed<FormSchema>(() => props.form ?? DEFAULT_FORM);
const inspectorHostForm = computed<FormSchema>(() => ({
    ...effectiveForm.value,
    dev: {
        ...(effectiveForm.value.dev ?? {
            redactedPaths: [],
            fakeDataEndpoint: null,
        }),
        inspectorEnabled: false,
    },
}));
const effectivePlayground = computed<PlaygroundPayload>(
    () => props.playground ?? DEFAULT_PLAYGROUND,
);
const usingFallback = computed<boolean>(() => !props.form || !props.playground);

const TAB_ORDER: readonly DevTabId[] = ['graph', 'playground', 'inspector'];

function handleTabKeydown(event: KeyboardEvent): void {
    const idx = TAB_ORDER.indexOf(activeTab.value);
    if (idx === -1) {
        return;
    }
    let nextIdx = idx;
    if (event.key === 'ArrowRight') {
        nextIdx = (idx + 1) % TAB_ORDER.length;
    } else if (event.key === 'ArrowLeft') {
        nextIdx = (idx - 1 + TAB_ORDER.length) % TAB_ORDER.length;
    } else if (event.key === 'Home') {
        nextIdx = 0;
    } else if (event.key === 'End') {
        nextIdx = TAB_ORDER.length - 1;
    } else {
        return;
    }
    event.preventDefault();
    const next = TAB_ORDER[nextIdx] ?? 'graph';
    activeTab.value = next;
    if (next === 'graph') {
        graphTabRef.value?.focus();
    } else if (next === 'playground') {
        playgroundTabRef.value?.focus();
    } else {
        inspectorTabRef.value?.focus();
    }
}

function handleNodeSelected(payload: GraphNodeSelectedEventPayload): void {
    selectedNodeId.value = payload.nodeId;
}
</script>

<template>
    <Head title="Dev tooling" />

    <div class="space-y-8">
        <header class="space-y-2">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                Dev tooling
            </h1>
            <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                Interactive dependency graph, searchable field playground, and debug inspector
                imported directly from <code class="font-mono text-xs">@eidos/laravel-forms/dev</code>.
            </p>
        </header>

        <div
            v-if="usingFallback"
            role="note"
            class="rounded-lg border border-fb-border-subtle bg-white px-4 py-3 text-xs text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-400"
        >
            Using a built-in sample schema and field registry because no backend dev-tooling props
            were supplied for this request.
        </div>

        <div
            role="tablist"
            aria-label="Developer tooling views"
            class="flex flex-wrap gap-1 border-b border-slate-200 dark:border-slate-800"
            @keydown="handleTabKeydown"
        >
            <button
                id="dev-tab-graph"
                ref="graphTabEl"
                type="button"
                role="tab"
                :aria-selected="activeTab === 'graph'"
                aria-controls="dev-panel-graph"
                :tabindex="activeTab === 'graph' ? 0 : -1"
                class="fb-touch-target border-b-2 px-4 py-2 text-sm font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-fb-ring"
                :class="
                    activeTab === 'graph'
                        ? 'border-fb-primary text-fb-primary'
                        : 'border-transparent text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-slate-100'
                "
                @click="activeTab = 'graph'"
            >
                Dependency graph
            </button>
            <button
                id="dev-tab-playground"
                ref="playgroundTabEl"
                type="button"
                role="tab"
                :aria-selected="activeTab === 'playground'"
                aria-controls="dev-panel-playground"
                :tabindex="activeTab === 'playground' ? 0 : -1"
                class="fb-touch-target border-b-2 px-4 py-2 text-sm font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-fb-ring"
                :class="
                    activeTab === 'playground'
                        ? 'border-fb-primary text-fb-primary'
                        : 'border-transparent text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-slate-100'
                "
                @click="activeTab = 'playground'"
            >
                Field playground
            </button>
            <button
                id="dev-tab-inspector"
                ref="inspectorTabEl"
                type="button"
                role="tab"
                :aria-selected="activeTab === 'inspector'"
                aria-controls="dev-panel-inspector"
                :tabindex="activeTab === 'inspector' ? 0 : -1"
                class="fb-touch-target border-b-2 px-4 py-2 text-sm font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-fb-ring"
                :class="
                    activeTab === 'inspector'
                        ? 'border-fb-primary text-fb-primary'
                        : 'border-transparent text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-slate-100'
                "
                @click="activeTab = 'inspector'"
            >
                Debug inspector
            </button>
        </div>

        <p
            v-if="selectedNodeId"
            role="status"
            aria-live="polite"
            class="text-xs text-slate-600 dark:text-slate-400"
        >
            Selected dependency node: <code class="font-mono font-semibold text-slate-900 dark:text-slate-100">{{ selectedNodeId }}</code>
        </p>

        <section
            v-if="activeTab === 'graph'"
            id="dev-panel-graph"
            role="tabpanel"
            aria-labelledby="dev-tab-graph"
            class="rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
        >
            <FormDependencyGraph
                :schema="effectiveForm"
                :values="effectiveForm.initialValues"
                @graph-node-selected="handleNodeSelected"
            />
        </section>

        <section
            v-else-if="activeTab === 'playground'"
            id="dev-panel-playground"
            role="tabpanel"
            aria-labelledby="dev-tab-playground"
            class="rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
        >
            <FieldPlayground :payload="effectivePlayground" />
        </section>

        <section
            v-else
            id="dev-panel-inspector"
            role="tabpanel"
            aria-labelledby="dev-tab-inspector"
            class="space-y-4 rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800"
        >
            <p class="text-xs text-slate-600 dark:text-slate-400">
                Use the floating debug toggle button in the bottom corner to inspect live state,
                diffs, conditions, formulas, deprecations, and dependency graph traces for the form
                below.
            </p>
            <FormRenderer
                ref="formRef"
                :schema="inspectorHostForm"
                :base-heading-level="3"
            />
            <FormDebugInspector
                v-if="formRef"
                :runtime="formRef.runtime"
                :default-open="false"
                :force-enable="true"
            />
        </section>
    </div>
</template>

<script setup lang="ts">
import {
    CONDITION_AST_OPERATORS,
    ENGINE_LIMITS,
    ENGINE_VERSION,
    FORMULA_FUNCTIONS,
    evaluateConditionV2,
    evaluateFormulaV2,
    type ConditionAstV2,
    type EngineValue,
    type EvaluationContext,
} from '@eidos/form-builder-core';
import { FormRenderer, type FormSchema } from '@eidos/laravel-forms';
import { Head } from '@inertiajs/vue3';
import { computed, shallowRef, useId } from 'vue';
import DemoLayout from '../../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

interface SchemaPreviewSummary {
    id: string;
    fieldCount: number;
    botDetection?: string;
    guest?: boolean;
}

const props = defineProps<{
    form?: FormSchema | null;
    formKey?: string | null;
    headlessEnabled?: boolean;
    apiPrefix?: string | null;
    endpoints?: Record<string, string> | null;
    curlExamples?: Record<string, string> | null;
    schemaPreview?: SchemaPreviewSummary | null;
    sampleFormula?: string | null;
    initialState?: Record<string, unknown> | null;
}>();

const idBase = useId();
const formulaErrorId = `${idBase}-formula-error`;
const subtotal = shallowRef<number>(
    typeof props.initialState?.subtotal === 'number' ? props.initialState.subtotal : 240,
);
const discountPct = shallowRef<number>(
    typeof props.initialState?.discountPct === 'number' ? props.initialState.discountPct : 15,
);
const taxRate = shallowRef<number>(
    typeof props.initialState?.taxRate === 'number' ? props.initialState.taxRate : 8.5,
);
const country = shallowRef<string>(
    typeof props.initialState?.country === 'string' ? props.initialState.country : 'US',
);
const isVip = shallowRef<boolean>(
    typeof props.initialState?.isVip === 'boolean' ? props.initialState.isVip : true,
);
const formulaInput = shallowRef<string>(
    props.sampleFormula ?? 'round(subtotal * (1 - discountPct / 100) * (1 + taxRate / 100), 2)',
);

const evaluationContext = computed<EvaluationContext>(() => ({
    state: {
        subtotal: subtotal.value,
        discountPct: discountPct.value,
        taxRate: taxRate.value,
        country: country.value,
        isVip: isVip.value,
    },
    computed: {},
    variables: {
        context: {},
        user: { authenticated: true },
    },
    lookupTables: {},
    serverFlags: {},
    isHidden: () => false,
    engine: {
        timezone: 'UTC',
        locale: 'en',
        now: () => Date.now(),
    },
}));

const formulaOutcome = computed<{ value: EngineValue; error: string | null }>(() => {
    let capturedError: string | null = null;
    const value = evaluateFormulaV2(formulaInput.value, evaluationContext.value, {
        onError: (err) => {
            capturedError = err.message;
        },
    });
    return { value, error: capturedError };
});

interface SampleRule {
    id: string;
    label: string;
    ast: ConditionAstV2;
}

const SAMPLE_RULES: readonly SampleRule[] = [
    {
        id: 'vip-discount',
        label: 'VIP and subtotal >= 100',
        ast: {
            op: 'and',
            rules: [
                { op: 'is_true', field: 'isVip' },
                { op: 'gte', field: 'subtotal', value: 100 },
            ],
        },
    },
    {
        id: 'north-america',
        label: 'Country in [US, CA]',
        ast: {
            op: 'in',
            field: 'country',
            value: ['US', 'CA'],
        },
    },
    {
        id: 'high-value-or-vip',
        label: 'Subtotal > 500 or VIP',
        ast: {
            op: 'or',
            rules: [
                { op: 'gt', field: 'subtotal', value: 500 },
                { op: 'is_true', field: 'isVip' },
            ],
        },
    },
];

const ruleResults = computed(() =>
    SAMPLE_RULES.map((rule) => ({
        ...rule,
        passed: evaluateConditionV2(rule.ast, evaluationContext.value),
    })),
);

const limitEntries = computed(() => Object.entries(ENGINE_LIMITS));
const endpointEntries = computed<Array<[string, string]>>(() =>
    props.endpoints ? Object.entries(props.endpoints) : [],
);
const curlEntries = computed<Array<[string, string]>>(() =>
    props.curlExamples ? Object.entries(props.curlExamples) : [],
);
</script>

<template>
    <Head title="Headless core" />

    <div class="space-y-8">
        <header class="space-y-2">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                Headless core
            </h1>
            <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                Runs the framework-free, zero-dependency
                <code class="font-mono text-xs">@eidos/form-builder-core</code> engine (v{{
                    ENGINE_VERSION
                }}) directly in TypeScript to evaluate conditions and formulas with no DOM or Vue
                coupling.
            </p>
        </header>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-12">
            <section
                aria-labelledby="headless-inputs-heading"
                class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 lg:col-span-5 dark:border-slate-800 dark:bg-slate-900"
            >
                <h2
                    id="headless-inputs-heading"
                    class="text-base font-semibold text-slate-900 dark:text-slate-100"
                >
                    Evaluation state
                </h2>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div class="space-y-1">
                        <label
                            :for="`${idBase}-subtotal`"
                            class="block text-xs font-medium text-slate-700 dark:text-slate-300"
                        >
                            subtotal
                        </label>
                        <input
                            :id="`${idBase}-subtotal`"
                            v-model.number="subtotal"
                            type="number"
                            class="w-full rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-3 py-1.5 text-sm tabular-nums dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100"
                        />
                    </div>
                    <div class="space-y-1">
                        <label
                            :for="`${idBase}-discount`"
                            class="block text-xs font-medium text-slate-700 dark:text-slate-300"
                        >
                            discountPct
                        </label>
                        <input
                            :id="`${idBase}-discount`"
                            v-model.number="discountPct"
                            type="number"
                            class="w-full rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-3 py-1.5 text-sm tabular-nums dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100"
                        />
                    </div>
                    <div class="space-y-1">
                        <label
                            :for="`${idBase}-tax`"
                            class="block text-xs font-medium text-slate-700 dark:text-slate-300"
                        >
                            taxRate
                        </label>
                        <input
                            :id="`${idBase}-tax`"
                            v-model.number="taxRate"
                            type="number"
                            step="0.5"
                            class="w-full rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-3 py-1.5 text-sm tabular-nums dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100"
                        />
                    </div>
                    <div class="space-y-1">
                        <label
                            :for="`${idBase}-country`"
                            class="block text-xs font-medium text-slate-700 dark:text-slate-300"
                        >
                            country
                        </label>
                        <select
                            :id="`${idBase}-country`"
                            v-model="country"
                            class="w-full rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-3 py-1.5 text-sm dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100"
                        >
                            <option value="US">US</option>
                            <option value="CA">CA</option>
                            <option value="GB">GB</option>
                            <option value="DE">DE</option>
                        </select>
                    </div>
                </div>

                <label class="fb-touch-target flex cursor-pointer items-center gap-2 pt-1 text-sm text-slate-800 dark:text-slate-200">
                    <input
                        v-model="isVip"
                        type="checkbox"
                        class="size-4 rounded border-slate-300 accent-fb-primary"
                    />
                    <span>isVip</span>
                </label>
            </section>

            <section
                aria-labelledby="headless-evaluator-heading"
                class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 lg:col-span-7 dark:border-slate-800 dark:bg-slate-900"
            >
                <h2
                    id="headless-evaluator-heading"
                    class="text-base font-semibold text-slate-900 dark:text-slate-100"
                >
                    Formula &amp; condition evaluator
                </h2>

                <div class="space-y-1.5">
                    <label
                        :for="`${idBase}-formula`"
                        class="block text-xs font-medium text-slate-700 dark:text-slate-300"
                    >
                        Expression (parsed safely — never eval)
                    </label>
                    <input
                        :id="`${idBase}-formula`"
                        v-model="formulaInput"
                        type="text"
                        :aria-invalid="formulaOutcome.error ? 'true' : undefined"
                        :aria-describedby="formulaOutcome.error ? formulaErrorId : undefined"
                        class="w-full rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-3 py-2 font-mono text-xs text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100"
                    />
                </div>

                <div
                    v-if="formulaOutcome.error"
                    :id="formulaErrorId"
                    role="alert"
                    class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/10 px-3 py-2 text-xs text-fb-danger"
                >
                    {{ formulaOutcome.error }}
                </div>
                <div
                    v-else
                    role="status"
                    aria-live="polite"
                    class="flex items-center justify-between rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-slate-50 px-4 py-3 dark:bg-slate-800/60"
                >
                    <span class="text-xs font-medium text-slate-600 dark:text-slate-400">Result</span>
                    <span class="font-mono text-lg font-semibold tabular-nums text-slate-900 dark:text-slate-100">
                        {{ formulaOutcome.value === null ? 'null' : String(formulaOutcome.value) }}
                    </span>
                </div>

                <ul class="divide-y divide-slate-100 text-xs dark:divide-slate-800">
                    <li
                        v-for="rule in ruleResults"
                        :key="rule.id"
                        class="flex items-center justify-between gap-2 py-2"
                    >
                        <span class="text-slate-700 dark:text-slate-300">{{ rule.label }}</span>
                        <span
                            class="rounded-full border px-2 py-0.5 font-mono font-medium"
                            :class="
                                rule.passed
                                    ? 'border-fb-success/50 bg-fb-success/10 text-fb-foreground'
                                    : 'border-fb-border-subtle bg-fb-surface-muted text-fb-muted'
                            "
                        >
                            {{ rule.passed ? 'true' : 'false' }}
                        </span>
                    </li>
                </ul>
            </section>
        </div>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            <section
                aria-labelledby="headless-limits-heading"
                class="space-y-3 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
            >
                <h2
                    id="headless-limits-heading"
                    class="text-sm font-semibold text-slate-900 dark:text-slate-100"
                >
                    Engine limits
                </h2>
                <dl class="divide-y divide-slate-100 text-xs dark:divide-slate-800">
                    <div
                        v-for="[key, val] in limitEntries"
                        :key="key"
                        class="flex items-center justify-between gap-2 py-1.5"
                    >
                        <dt class="font-mono text-slate-600 dark:text-slate-400">{{ key }}</dt>
                        <dd class="font-medium tabular-nums text-slate-900 dark:text-slate-100">
                            {{ val }}
                        </dd>
                    </div>
                </dl>
            </section>

            <section
                aria-labelledby="headless-ops-heading"
                class="space-y-3 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
            >
                <h2
                    id="headless-ops-heading"
                    class="text-sm font-semibold text-slate-900 dark:text-slate-100"
                >
                    Condition operators ({{ CONDITION_AST_OPERATORS.length }})
                </h2>
                <ul class="flex flex-wrap gap-1.5">
                    <li
                        v-for="op in CONDITION_AST_OPERATORS"
                        :key="op"
                        class="rounded border border-fb-border-subtle bg-slate-50 px-2 py-0.5 font-mono text-[11px] text-slate-700 dark:bg-slate-800 dark:text-slate-300"
                    >
                        {{ op }}
                    </li>
                </ul>
            </section>

            <section
                aria-labelledby="headless-fns-heading"
                class="space-y-3 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
            >
                <h2
                    id="headless-fns-heading"
                    class="text-sm font-semibold text-slate-900 dark:text-slate-100"
                >
                    Formula functions ({{ FORMULA_FUNCTIONS.length }})
                </h2>
                <ul class="flex flex-wrap gap-1.5">
                    <li
                        v-for="fn in FORMULA_FUNCTIONS"
                        :key="fn"
                        class="rounded border border-fb-border-subtle bg-slate-50 px-2 py-0.5 font-mono text-[11px] text-slate-700 dark:bg-slate-800 dark:text-slate-300"
                    >
                        {{ fn }}
                    </li>
                </ul>
            </section>
        </div>

        <section
            v-if="endpointEntries.length > 0 || curlEntries.length > 0"
            aria-labelledby="headless-api-heading"
            class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="space-y-1">
                    <h2
                        id="headless-api-heading"
                        class="text-base font-semibold text-slate-900 dark:text-slate-100"
                    >
                        Headless JSON API endpoints
                    </h2>
                    <p class="text-xs text-slate-600 dark:text-slate-400">
                        <template v-if="props.formKey">
                            Form <code class="font-mono text-slate-900 dark:text-slate-100">{{ props.formKey }}</code>
                        </template>
                        <template v-if="props.apiPrefix">
                            · Prefix <code class="font-mono text-slate-900 dark:text-slate-100">{{ props.apiPrefix }}</code>
                        </template>
                        <template v-if="props.schemaPreview">
                            · {{ props.schemaPreview.fieldCount }} fields
                            <template v-if="props.schemaPreview.botDetection">
                                · bot detection: <code class="font-mono">{{ props.schemaPreview.botDetection }}</code>
                            </template>
                            <template v-if="props.schemaPreview.guest !== undefined">
                                · {{ props.schemaPreview.guest ? 'guest enabled' : 'auth required' }}
                            </template>
                        </template>
                    </p>
                </div>
                <span
                    class="rounded-full border px-2.5 py-0.5 text-xs font-medium"
                    :class="
                        props.headlessEnabled
                            ? 'border-fb-success/50 bg-fb-success/10 text-fb-foreground'
                            : 'border-fb-warning/50 bg-fb-warning/10 text-fb-foreground'
                    "
                >
                    {{ props.headlessEnabled ? 'API enabled' : 'API disabled' }}
                </span>
            </div>

            <dl
                v-if="endpointEntries.length > 0"
                class="divide-y divide-slate-100 text-xs dark:divide-slate-800"
            >
                <div
                    v-for="[name, route] in endpointEntries"
                    :key="name"
                    class="flex flex-col gap-1 py-2 sm:flex-row sm:items-center sm:justify-between sm:gap-4"
                >
                    <dt class="font-medium text-slate-700 dark:text-slate-300">{{ name }}</dt>
                    <dd class="min-w-0 break-all font-mono text-slate-900 dark:text-slate-100">
                        {{ route }}
                    </dd>
                </div>
            </dl>

            <div v-if="curlEntries.length > 0" class="space-y-3 pt-1">
                <div v-for="[name, cmd] in curlEntries" :key="`curl-${name}`" class="space-y-1">
                    <p class="text-xs font-medium text-slate-700 dark:text-slate-300">
                        cURL example ({{ name }})
                    </p>
                    <pre
                        tabindex="0"
                        role="region"
                        :aria-label="`cURL example for ${name}`"
                        class="overflow-x-auto rounded-[var(--radius-fb-input)] border border-slate-200 bg-slate-50 p-3 font-mono text-xs text-slate-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800/70 dark:text-slate-200"
                    ><code>{{ cmd }}</code></pre>
                </div>
            </div>
        </section>

        <section
            v-if="props.form"
            aria-labelledby="headless-renderer-heading"
            class="space-y-3 rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800"
        >
            <h2
                id="headless-renderer-heading"
                class="text-base font-semibold text-slate-900 dark:text-slate-100"
            >
                Optional FormRenderer preview
            </h2>
            <FormRenderer :schema="props.form" :base-heading-level="3" />
        </section>
    </div>
</template>

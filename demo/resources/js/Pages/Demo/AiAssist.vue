<script setup lang="ts">
import {
    FormAiConsentNotice,
    FormAiReviewDialog,
    FormAiSuggestion,
    FormRenderer,
    type AiExtractionMeta,
    type AiFieldState,
    type AiProposedFieldValue,
    type AiSuggestionItem,
    type FormSchema,
} from '@eidos/laravel-forms';
import { Head } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, shallowRef, useId } from 'vue';
import DemoLayout from '../../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

const props = defineProps<{
    form?: FormSchema | null;
    aiEnabled?: boolean;
    driver?: string | null;
    piiPolicyDefault?: string | null;
    blockedFields?: string[] | null;
    suggestedCategories?: Array<{ value: string | number; confidence?: number }> | null;
    extractedPreview?: Record<string, { value: unknown; confidence?: number }> | null;
    consentRequired?: boolean;
    disclosure?: string | null;
    providerName?: string | null;
    disclosureText?: string | null;
    noticeUrl?: string | null;
}>();

const idBase = useId();
const description = shallowRef<string>(
    'Customer cannot export their monthly invoice PDF after upgrading to the Business plan.',
);
const category = shallowRef<string>('');
const consentAccepted = shallowRef<boolean>(false);
const suggestionState = shallowRef<AiFieldState>('idle');
const suggestions = shallowRef<readonly AiSuggestionItem[]>([]);
const lastAppliedCategory = shallowRef<string | number | null>(null);
const reviewDialogOpen = shallowRef<boolean>(false);
const selectedPaths = shallowRef<ReadonlySet<string>>(new Set(['vendor_name', 'invoice_total']));
const auditLog = shallowRef<readonly string[]>([]);

let suggestTimer: ReturnType<typeof setTimeout> | null = null;
let isUnmounted = false;

onBeforeUnmount(() => {
    isUnmounted = true;
    if (suggestTimer !== null) {
        clearTimeout(suggestTimer);
        suggestTimer = null;
    }
});

const SAMPLE_PROPOSALS: readonly AiProposedFieldValue[] = [
    {
        path: 'vendor_name',
        label: 'Vendor name',
        currentValue: '',
        proposedValue: 'Northwind Cloud Ltd',
        confidence: 0.96,
    },
    {
        path: 'invoice_total',
        label: 'Invoice total (USD)',
        currentValue: '1200.00',
        proposedValue: '1490.00',
        confidence: 0.89,
        overwritesDirty: true,
    },
    {
        path: 'tax_registration_id',
        label: 'Tax registration ID',
        currentValue: '••••',
        proposedValue: 'GB-99182736',
        confidence: 0.92,
        blocked: true,
        blockedReason: 'Blocked sensitive/encrypted field — AI cannot overwrite.',
    },
];

const SAMPLE_META: AiExtractionMeta = {
    requiresConfirmation: true,
    runId: 'demo-extract-001',
    driver: 'local-preview',
    model: 'demo-classifier-v1',
    truncated: false,
    blockedPaths: ['tax_registration_id'],
};

const resolvedProvider = computed<string>(
    () => props.driver ?? props.providerName ?? 'Local demo simulator',
);
const resolvedDisclosure = computed<string | null>(
    () => props.disclosure ?? props.disclosureText ?? null,
);
const resolvedConsentRequired = computed<boolean>(() => props.consentRequired ?? true);

function appendAudit(entry: string): void {
    auditLog.value = [`${new Date().toLocaleTimeString()} — ${entry}`, ...auditLog.value.slice(0, 7)];
}

function handleSuggest(): void {
    if (!consentAccepted.value || suggestionState.value === 'loading') {
        return;
    }
    if (suggestTimer !== null) {
        clearTimeout(suggestTimer);
    }
    suggestionState.value = 'loading';
    suggestTimer = setTimeout(() => {
        suggestTimer = null;
        if (isUnmounted) {
            return;
        }
        const text = description.value.toLowerCase();
        const isBilling = text.includes('invoice') || text.includes('billing') || text.includes('pdf');
        suggestions.value = isBilling
            ? [
                  {
                      value: 'billing_exports',
                      label: 'Billing & PDF exports',
                      confidence: 0.94,
                      description: 'Matches invoice, PDF export, and plan upgrade terms.',
                  },
                  {
                      value: 'account_entitlements',
                      label: 'Plan entitlements',
                      confidence: 0.71,
                      description: 'Secondary match related to plan upgrade permissions.',
                  },
              ]
            : [
                  {
                      value: 'general_support',
                      label: 'General support triage',
                      confidence: 0.82,
                      description: 'Fallback routing category when no billing terms match.',
                  },
              ];
        suggestionState.value = 'ready';
        appendAudit(`Generated ${suggestions.value.length} simulated suggestion(s) for review.`);
    }, 350);
}

function handleApplySuggestion(item: AiSuggestionItem): void {
    category.value = String(item.label);
    lastAppliedCategory.value = item.value;
    suggestionState.value = 'applied';
    appendAudit(`Applied "${item.label}" to Category after explicit user click.`);
}

function handleDismissSuggestions(): void {
    suggestions.value = [];
    suggestionState.value = 'idle';
    appendAudit('Dismissed proposed suggestions without changing Category.');
}

function handleTogglePath(path: string): void {
    const next = new Set(selectedPaths.value);
    if (next.has(path)) {
        next.delete(path);
    } else {
        next.add(path);
    }
    selectedPaths.value = next;
}

function handleSelectAll(): void {
    selectedPaths.value = new Set(
        SAMPLE_PROPOSALS.filter((item) => !item.blocked).map((item) => item.path),
    );
}

function handleClearSelection(): void {
    selectedPaths.value = new Set();
}

function handleConfirmExtraction(paths: string[]): void {
    reviewDialogOpen.value = false;
    appendAudit(`Confirmed extraction review for: ${paths.join(', ')}.`);
}

function handleCancelExtraction(): void {
    reviewDialogOpen.value = false;
    appendAudit('Cancelled extraction review — no fields modified.');
}
</script>

<template>
    <Head title="AI assist" />

    <div class="space-y-8">
        <header class="space-y-2">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                AI assist
            </h1>
            <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                Human-in-the-loop AI suggestions and document extraction review. Sensitive and
                encrypted fields are blocked, explicit consent is required, and nothing mutates a
                field until confirmed.
            </p>
        </header>

        <div
            role="note"
            class="rounded-lg border border-fb-border-subtle bg-white px-4 py-3 text-xs text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-400"
        >
            {{
                resolvedDisclosure ??
                'Simulated local preview: clicking Suggest or opening Review extraction does not send data to an external AI provider.'
            }}
            <template v-if="props.piiPolicyDefault">
                · PII policy default: <code class="font-mono">{{ props.piiPolicyDefault }}</code>.
            </template>
            <template v-if="props.blockedFields && props.blockedFields.length > 0">
                · Blocked fields: <code class="font-mono">{{ props.blockedFields.join(', ') }}</code>.
            </template>
        </div>

        <section
            aria-labelledby="ai-consent-heading"
            class="space-y-3 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
        >
            <h2
                id="ai-consent-heading"
                class="text-base font-semibold text-slate-900 dark:text-slate-100"
            >
                1. Explicit consent gate
            </h2>
            <FormAiConsentNotice
                :accepted="consentAccepted"
                :provider-name="resolvedProvider"
                :disclosure-text="resolvedDisclosure"
                :notice-url="props.noticeUrl ?? null"
                @update:accepted="consentAccepted = $event"
            />
        </section>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <section
                aria-labelledby="ai-suggest-heading"
                class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
            >
                <h2
                    id="ai-suggest-heading"
                    class="text-base font-semibold text-slate-900 dark:text-slate-100"
                >
                    2. Field classification suggestions
                </h2>

                <div class="space-y-1.5">
                    <label
                        :for="`${idBase}-desc`"
                        class="block text-xs font-medium text-slate-700 dark:text-slate-300"
                    >
                        Ticket description
                    </label>
                    <textarea
                        :id="`${idBase}-desc`"
                        v-model="description"
                        rows="3"
                        class="w-full rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100"
                    />
                </div>

                <div class="space-y-1.5">
                    <label
                        :for="`${idBase}-category`"
                        class="block text-xs font-medium text-slate-700 dark:text-slate-300"
                    >
                        Category (applied only after clicking Apply)
                    </label>
                    <input
                        :id="`${idBase}-category`"
                        v-model="category"
                        type="text"
                        placeholder="Not selected yet"
                        class="w-full rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100"
                    />
                </div>

                <FormAiSuggestion
                    field-path="category"
                    :suggestions="suggestions"
                    :state="suggestionState"
                    button-label="Suggest category"
                    :consent-required="resolvedConsentRequired"
                    :consent-accepted="consentAccepted"
                    :provider-name="resolvedProvider"
                    :disclosure-text="resolvedDisclosure"
                    :notice-url="props.noticeUrl ?? null"
                    :last-applied-value="lastAppliedCategory"
                    @suggest="handleSuggest"
                    @apply="handleApplySuggestion"
                    @dismiss="handleDismissSuggestions"
                    @update:consent-accepted="consentAccepted = $event"
                />
            </section>

            <section
                aria-labelledby="ai-extract-heading"
                class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
            >
                <div class="space-y-1">
                    <h2
                        id="ai-extract-heading"
                        class="text-base font-semibold text-slate-900 dark:text-slate-100"
                    >
                        3. Document extraction review dialog
                    </h2>
                    <p class="text-xs leading-relaxed text-slate-600 dark:text-slate-400">
                        Opens <code class="font-mono">FormAiReviewDialog</code> showing proposed
                        diffs, confidence scores, a dirty-overwrite warning, and a blocked sensitive
                        field.
                    </p>
                </div>

                <button
                    type="button"
                    class="fb-touch-target inline-flex items-center rounded-[var(--radius-fb-input)] bg-fb-primary px-4 py-2 text-sm font-medium text-fb-primary-foreground hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2"
                    @click="reviewDialogOpen = true"
                >
                    Open extraction review
                </button>

                <div class="space-y-2 border-t border-slate-100 pt-4 dark:border-slate-800">
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">
                        Human-in-the-loop audit log
                    </h3>
                    <p
                        v-if="auditLog.length === 0"
                        class="text-xs text-slate-500 dark:text-slate-400"
                    >
                        No AI interactions recorded in this session yet.
                    </p>
                    <ul v-else class="space-y-1 text-xs text-slate-700 dark:text-slate-300">
                        <li v-for="(item, idx) in auditLog" :key="`audit-${idx}`">
                            {{ item }}
                        </li>
                    </ul>
                </div>
            </section>
        </div>

        <section
            v-if="props.form"
            aria-labelledby="ai-backend-form-heading"
            class="space-y-3 rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800"
        >
            <h2
                id="ai-backend-form-heading"
                class="text-base font-semibold text-slate-900 dark:text-slate-100"
            >
                Server-configured AI form
            </h2>
            <FormRenderer :schema="props.form" :base-heading-level="3" />
        </section>

        <FormAiReviewDialog
            :open="reviewDialogOpen"
            :proposals="SAMPLE_PROPOSALS"
            :selected-paths="selectedPaths"
            :meta="SAMPLE_META"
            :consent-required="resolvedConsentRequired"
            :consent-accepted="consentAccepted"
            :provider-name="resolvedProvider"
            :disclosure-text="resolvedDisclosure"
            :notice-url="props.noticeUrl ?? null"
            @update:open="reviewDialogOpen = $event"
            @update:consent-accepted="consentAccepted = $event"
            @toggle-path="handleTogglePath"
            @select-all="handleSelectAll"
            @clear-selection="handleClearSelection"
            @confirm="handleConfirmExtraction"
            @cancel="handleCancelExtraction"
        />
    </div>
</template>

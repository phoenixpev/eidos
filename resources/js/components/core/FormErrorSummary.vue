<script setup lang="ts">
import { computed, nextTick, useTemplateRef, watch } from 'vue';
import {
    useFormBuilderRegistry,
    useOptionalFormRuntime,
} from '../../composables/context';
import { buildFieldId } from '../../engine/id';
import { DATA_SLOT } from '../../registry/constants';
import type { SchemaNode } from '../../types';

interface SummaryEntry {
    path: string;
    label: string;
    messages: string[];
    stepName: string | null;
}

const props = defineProps<{
    errors?: Record<string, string[]>;
    title?: string;
}>();

const runtime = useOptionalFormRuntime();
const registry = useFormBuilderRegistry();
const summaryRef = useTemplateRef<HTMLDivElement>('summary');

const alertIcon = computed(() => registry.resolveIcon('alert-circle'));

function buildLabelIndex(nodes: SchemaNode[]): {
    labels: Map<string, string>;
    steps: Map<string, string>;
} {
    const labels = new Map<string, string>();
    const steps = new Map<string, string>();

    const walk = (list: SchemaNode[], currentStep: string | null): void => {
        for (const node of list) {
            if (node.nodeType === 'display') {
                continue;
            }
            if (node.nodeType === 'container') {
                const nextStep = node.component === 'step' ? node.name : currentStep;
                if (node.label) {
                    labels.set(node.path, node.label);
                }
                if (nextStep) {
                    steps.set(node.path, nextStep);
                }
                walk(node.children, nextStep);
                continue;
            }
            labels.set(node.path, node.label);
            if (currentStep) {
                steps.set(node.path, currentStep);
            }
        }
    };

    walk(nodes, null);
    return { labels, steps };
}

const indexData = computed(() => {
    const nodes = runtime?.schema.value.schema ?? [];
    return buildLabelIndex(nodes);
});

function resolveLabelAndStep(path: string): { label: string; stepName: string | null } {
    const { labels, steps } = indexData.value;
    const directLabel = labels.get(path);
    const directStep = steps.get(path) ?? null;
    if (directLabel) {
        return { label: directLabel, stepName: directStep };
    }

    // Handle concrete repeater paths such as `items.0.qty` -> template `items.qty` or `$.qty`
    const normalized = path.replace(/\.\d+(?=\.|$)/g, '');
    const normalizedLabel = labels.get(normalized);
    if (normalizedLabel) {
        return { label: normalizedLabel, stepName: steps.get(normalized) ?? directStep };
    }

    const leaf = path.split('.').pop() ?? path;
    const leafLabel = labels.get(`$.${leaf}`) ?? labels.get(leaf);
    if (leafLabel) {
        return { label: leafLabel, stepName: steps.get(`$.${leaf}`) ?? directStep };
    }

    return { label: path, stepName: directStep };
}

const entries = computed<SummaryEntry[]>(() => {
    const source = props.errors ?? runtime?.errors.value ?? {};
    const list: SummaryEntry[] = [];

    for (const [path, messages] of Object.entries(source)) {
        if (!Array.isArray(messages) || messages.length === 0) {
            continue;
        }
        const meta = resolveLabelAndStep(path);
        list.push({
            path,
            label: meta.label,
            messages,
            stepName: meta.stepName,
        });
    }

    return list;
});

watch(
    () => runtime?.submitting.value ?? false,
    (submittingNow, wasSubmitting) => {
        if (wasSubmitting && !submittingNow && entries.value.length > 0) {
            void nextTick(() => {
                summaryRef.value?.focus();
            });
        }
    },
);

watch(
    () => entries.value.length,
    (nextLen, prevLen) => {
        if (!runtime && nextLen > 0 && prevLen === 0) {
            void nextTick(() => {
                summaryRef.value?.focus();
            });
        }
    },
);

function getTargetHref(path: string): string {
    const formId = runtime?.schema.value.id;
    if (!formId) {
        return '#';
    }
    return `#${buildFieldId(formId, path)}`;
}

async function focusField(entry: SummaryEntry): Promise<void> {
    if (typeof document === 'undefined' || !runtime) {
        return;
    }
    if (entry.stepName && runtime.activeStep.value !== entry.stepName) {
        await runtime.goToStep(entry.stepName);
        await nextTick();
    }

    const fieldId = buildFieldId(runtime.schema.value.id, entry.path);
    const escapedPath =
        typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
            ? CSS.escape(entry.path)
            : entry.path.replace(/"/g, '\\"');
    const byId = document.getElementById(fieldId);
    const fieldWrapper = document.querySelector<HTMLElement>(
        `[data-form-field="${escapedPath}"]`,
    );
    const primarySelector =
        '[data-slot="field-input"]:not([disabled]):not([tabindex="-1"]):not(.sr-only), input:not([type="hidden"]):not([disabled]):not([tabindex="-1"]):not(.sr-only), select:not([disabled]):not([tabindex="-1"]):not(.sr-only), textarea:not([disabled]):not([tabindex="-1"]):not(.sr-only)';
    const fallbackSelector =
        'button:not([disabled]):not([tabindex="-1"]):not(.sr-only), [tabindex]:not([tabindex="-1"]):not([disabled]):not(.sr-only)';

    const directFocusable =
        byId &&
        !byId.matches('[tabindex="-1"], .sr-only, [disabled]') &&
        byId.matches(
            'input:not([type="hidden"]), select, textarea, [data-slot="field-input"], button, [tabindex]',
        )
            ? byId
            : null;

    const container = fieldWrapper ?? byId;
    if (!container) {
        return;
    }

    const focusTarget =
        directFocusable ??
        container.querySelector<HTMLElement>(primarySelector) ??
        container.querySelector<HTMLElement>(fallbackSelector) ??
        fieldWrapper ??
        container;

    const reduceMotion =
        typeof window !== 'undefined' &&
        window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

    if (typeof focusTarget.scrollIntoView === 'function') {
        focusTarget.scrollIntoView({
            behavior: reduceMotion ? 'auto' : 'smooth',
            block: 'center',
        });
    }
    focusTarget.focus();
}
</script>

<template>
    <div
        v-if="entries.length > 0"
        ref="summary"
        :data-slot="DATA_SLOT.errorSummary"
        role="alert"
        tabindex="-1"
        class="rounded-[var(--radius-fb-card)] border border-fb-danger/40 bg-fb-danger/5 p-4 text-start text-sm text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-danger print:hidden"
    >
        <div class="flex items-start gap-2.5">
            <component
                :is="alertIcon"
                v-if="alertIcon"
                class="mt-0.5 size-4 shrink-0 text-fb-danger"
                aria-hidden="true"
            />
            <svg
                v-else
                class="mt-0.5 size-4 shrink-0 text-fb-danger"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <circle cx="12" cy="12" r="9" />
                <path d="M12 8v4m0 4h.01" stroke-linecap="round" />
            </svg>
            <div class="min-w-0 flex-1 space-y-2">
                <p class="font-semibold text-fb-danger">
                    {{ props.title ?? 'Please fix the following errors:' }}
                </p>
                <ul class="list-disc space-y-1 ps-5">
                    <li v-for="entry in entries" :key="entry.path">
                        <a
                            :href="getTargetHref(entry.path)"
                            class="underline decoration-fb-danger/60 underline-offset-2 hover:text-fb-danger focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-danger"
                            @click.prevent="focusField(entry)"
                        >
                            <span class="font-medium">{{ entry.label }}:</span>
                            {{ entry.messages[0] }}
                        </a>
                    </li>
                </ul>
            </div>
        </div>
    </div>
</template>

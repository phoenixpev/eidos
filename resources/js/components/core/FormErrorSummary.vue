<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, shallowRef, useId, useTemplateRef, watch } from 'vue';
import {
    useFormBuilderRegistry,
    useOptionalFormRuntime,
} from '../../composables/context';
import { resolveSafeErrorAction, type ResolvedErrorAction } from '../../engine/http';
import { buildFieldId } from '../../engine/id';
import { DATA_SLOT } from '../../registry/constants';
import type { ActionableErrorPayload, SchemaNode } from '../../types';

interface SummaryEntry {
    path: string;
    label: string;
    message: string;
    stepName: string | null;
    isFormLevel: boolean;
    action: ResolvedErrorAction | null;
}

const props = withDefaults(
    defineProps<{
        errors?: Record<string, string[]>;
        title?: string;
        warnings?: Record<string, string[]>;
        requiredWarnings?: string[];
        warningsRequireAcknowledgement?: boolean;
        actionableErrors?: Record<string, ActionableErrorPayload[]>;
        showInformationalWarnings?: boolean;
        warningsTitle?: string;
        acknowledgeLabel?: string;
    }>(),
    {
        errors: undefined,
        title: undefined,
        warnings: undefined,
        requiredWarnings: undefined,
        warningsRequireAcknowledgement: undefined,
        actionableErrors: undefined,
        showInformationalWarnings: false,
        warningsTitle: 'Please review the following warnings:',
        acknowledgeLabel: 'I acknowledge these warnings and wish to proceed',
    },
);

const emit = defineEmits<{
    'error-action': [payload: { path: string; event: string; label: string }];
    'acknowledge-warnings': [acknowledged: boolean];
}>();

const BLOCKED_SUBMIT_ANNOUNCEMENT =
    'Submission blocked. Please review and acknowledge the warnings before submitting.';

const runtime = useOptionalFormRuntime();
const registry = useFormBuilderRegistry();
const summaryRef = useTemplateRef<HTMLDivElement>('summary');
const warningSummaryRef = useTemplateRef<HTMLDivElement>('warningSummary');
const warningHeadingId = useId();
const localAcknowledged = shallowRef(false);
const blockedSubmitAnnouncement = shallowRef('');
let announceSeq = 0;
let isUnmounted = false;

onBeforeUnmount(() => {
    isUnmounted = true;
});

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

const resolvedWarningsSource = computed<Record<string, string[]>>(
    () => props.warnings ?? runtime?.warnings.value ?? {},
);

const resolvedRequiredWarnings = computed<readonly string[]>(
    () => props.requiredWarnings ?? runtime?.requiredWarnings.value ?? [],
);

const resolvedWarningsRequireAck = computed<boolean>(
    () =>
        props.warningsRequireAcknowledgement ??
        runtime?.warningsRequireAcknowledgement.value ??
        false,
);

const resolvedActionableSource = computed<Record<string, ActionableErrorPayload[]>>(
    () => props.actionableErrors ?? runtime?.actionableErrors.value ?? {},
);

const hasFormLevelWarning = computed(() => {
    const formWarnings = resolvedWarningsSource.value._form;
    return (
        Array.isArray(formWarnings) &&
        formWarnings.some((msg) => typeof msg === 'string' && msg.trim().length > 0)
    );
});

const warningEntries = computed<SummaryEntry[]>(() => {
    const list: SummaryEntry[] = [];

    for (const [path, messages] of Object.entries(resolvedWarningsSource.value)) {
        if (!Array.isArray(messages) || messages.length === 0) {
            continue;
        }
        const validMessages = messages.filter(
            (msg): msg is string => typeof msg === 'string' && msg.trim().length > 0,
        );
        if (validMessages.length === 0) {
            continue;
        }
        if (path === '_form') {
            for (const message of validMessages) {
                list.push({
                    path,
                    label: 'Form warning',
                    message,
                    stepName: null,
                    isFormLevel: true,
                    action: null,
                });
            }
            continue;
        }
        const meta = resolveLabelAndStep(path);
        for (const message of validMessages) {
            list.push({
                path,
                label: meta.label,
                message,
                stepName: meta.stepName,
                isFormLevel: false,
                action: null,
            });
        }
    }

    return list;
});

const showWarningSummary = computed<boolean>(() => {
    if (resolvedRequiredWarnings.value.length > 0) {
        return true;
    }
    if (warningEntries.value.length === 0) {
        return false;
    }
    return hasFormLevelWarning.value || props.showInformationalWarnings;
});

const entries = computed<SummaryEntry[]>(() => {
    const source = props.errors ?? runtime?.errors.value ?? {};
    const actionableMap = resolvedActionableSource.value;
    const list: SummaryEntry[] = [];

    for (const [path, messages] of Object.entries(source)) {
        if (!Array.isArray(messages) || messages.length === 0) {
            continue;
        }
        if (path === '_warnings' && showWarningSummary.value) {
            continue;
        }
        const metaList = actionableMap[path] ?? [];
        const consumed = new Set<number>();

        const resolveActionForMessage = (message: string): ResolvedErrorAction | null => {
            const exactIdx = metaList.findIndex(
                (item, idx) => !consumed.has(idx) && item.message === message,
            );
            if (exactIdx >= 0) {
                consumed.add(exactIdx);
                return resolveSafeErrorAction(metaList[exactIdx]?.action);
            }
            return null;
        };

        if (path === '_form' || path === '_spam') {
            for (const msg of messages) {
                if (typeof msg !== 'string' || msg.length === 0) {
                    continue;
                }
                list.push({
                    path,
                    label: path === '_spam' ? 'Spam verification' : 'Form error',
                    message: msg,
                    stepName: null,
                    isFormLevel: true,
                    action: resolveActionForMessage(msg),
                });
            }
            continue;
        }

        const firstMessage = messages[0];
        if (typeof firstMessage !== 'string' || firstMessage.length === 0) {
            continue;
        }
        const meta = resolveLabelAndStep(path);
        list.push({
            path,
            label: meta.label,
            message: firstMessage,
            stepName: meta.stepName,
            isFormLevel: false,
            action: resolveActionForMessage(firstMessage),
        });
    }

    return list;
});

const allRequiredWarningsAcknowledged = computed<boolean>(() => {
    const required = resolvedRequiredWarnings.value;
    if (required.length === 0) {
        return false;
    }
    if (!runtime) {
        return localAcknowledged.value;
    }
    return required.every((token) => runtime.acknowledgedWarnings.value.has(token));
});

const warningLiveAnnouncement = computed<string>(() => {
    if (allRequiredWarningsAcknowledged.value) {
        return 'Warnings acknowledged. You may now submit the form.';
    }
    return blockedSubmitAnnouncement.value;
});

function focusWarningSummary(): void {
    const target = warningSummaryRef.value;
    if (!target) {
        return;
    }
    const reduceMotion =
        typeof window !== 'undefined' &&
        window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    if (typeof target.scrollIntoView === 'function') {
        target.scrollIntoView({
            behavior: reduceMotion ? 'auto' : 'smooth',
            block: 'center',
        });
    }
    target.focus();
}

watch(allRequiredWarningsAcknowledged, (acknowledged) => {
    if (acknowledged) {
        blockedSubmitAnnouncement.value = '';
    }
});

watch(
    () => resolvedRequiredWarnings.value.join('\0'),
    () => {
        if (!runtime) {
            localAcknowledged.value = false;
        }
    },
);

watch(
    () => runtime?.warningFocusSeq.value ?? 0,
    (seq, prevSeq) => {
        if (seq <= prevSeq) {
            return;
        }
        const currentAnnounce = ++announceSeq;
        blockedSubmitAnnouncement.value = '';
        void nextTick(() => {
            if (isUnmounted) {
                return;
            }
            if (showWarningSummary.value) {
                focusWarningSummary();
            }
            if (currentAnnounce === announceSeq && !allRequiredWarningsAcknowledged.value) {
                blockedSubmitAnnouncement.value = BLOCKED_SUBMIT_ANNOUNCEMENT;
            }
        });
    },
);

watch(
    () => runtime?.submitting.value ?? false,
    (submittingNow, wasSubmitting) => {
        if (wasSubmitting && !submittingNow) {
            void nextTick(() => {
                if (isUnmounted) {
                    return;
                }
                if (entries.value.length > 0) {
                    summaryRef.value?.focus();
                } else if (showWarningSummary.value && resolvedWarningsRequireAck.value) {
                    focusWarningSummary();
                }
            });
        }
    },
);

watch(resolvedWarningsRequireAck, (requiresAck, previouslyRequired) => {
    if (requiresAck && !previouslyRequired && showWarningSummary.value) {
        void nextTick(() => {
            if (!isUnmounted) {
                focusWarningSummary();
            }
        });
    }
});

watch(
    () => entries.value.length,
    (nextLen, prevLen) => {
        if (!runtime && nextLen > 0 && prevLen === 0) {
            void nextTick(() => {
                if (!isUnmounted) {
                    summaryRef.value?.focus();
                }
            });
        }
    },
);

watch(showWarningSummary, (shown, wasShown) => {
    if (!runtime && shown && !wasShown && resolvedRequiredWarnings.value.length > 0) {
        void nextTick(() => {
            if (!isUnmounted) {
                focusWarningSummary();
            }
        });
    }
});

function handleAcknowledgeChange(event: Event): void {
    const checked = (event.target as HTMLInputElement).checked;
    if (runtime) {
        if (checked) {
            runtime.acknowledgeWarnings();
        } else {
            runtime.clearWarningAcknowledgements();
        }
    } else {
        localAcknowledged.value = checked;
    }
    emit('acknowledge-warnings', checked);
}

function emitErrorAction(
    path: string,
    action: Extract<ResolvedErrorAction, { kind: 'event' }>,
): void {
    const payload = { path, event: action.event, label: action.label };
    if (runtime) {
        runtime.emitEvent('error-action', payload);
    } else {
        emit('error-action', payload);
    }
}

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
    <div v-if="entries.length > 0 || showWarningSummary" class="space-y-3 print:hidden">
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
                        <li v-for="(entry, idx) in entries" :key="`${entry.path}-${idx}`">
                            <span v-if="entry.isFormLevel">{{ entry.message }}</span>
                            <a
                                v-else
                                :href="getTargetHref(entry.path)"
                                class="underline decoration-fb-danger/60 underline-offset-2 hover:text-fb-danger focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-danger"
                                @click.prevent="focusField(entry)"
                            >
                                <span class="font-medium">{{ entry.label }}:</span>
                                {{ entry.message }}
                            </a>
                            <Link
                                v-if="entry.action && entry.action.kind === 'inertia'"
                                :href="entry.action.url"
                                :method="entry.action.method"
                                :as="entry.action.method === 'post' ? 'button' : 'a'"
                                :type="entry.action.method === 'post' ? 'button' : undefined"
                                :class="[
                                    'text-fb-danger hover:opacity-80 focus-visible:ring-fb-danger ms-1.5 rounded-sm font-medium underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2',
                                    entry.action.method === 'post'
                                        ? 'inline-flex min-h-6 min-w-6 cursor-pointer items-center'
                                        : 'inline',
                                ]"
                            >
                                {{ entry.action.label }}
                            </Link>
                            <a
                                v-else-if="entry.action && entry.action.kind === 'external'"
                                :href="entry.action.url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="text-fb-danger hover:opacity-80 focus-visible:ring-fb-danger ms-1.5 inline rounded-sm font-medium underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2"
                            >
                                {{ entry.action.label }}<span class="sr-only"> (opens in a new tab)</span>
                            </a>
                            <button
                                v-else-if="entry.action && entry.action.kind === 'event'"
                                type="button"
                                class="text-fb-danger hover:opacity-80 focus-visible:ring-fb-danger ms-1.5 inline-flex min-h-6 min-w-6 cursor-pointer items-center rounded-sm font-medium underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2"
                                @click="emitErrorAction(entry.path, entry.action)"
                            >
                                {{ entry.action.label }}
                            </button>
                        </li>
                    </ul>
                </div>
            </div>
        </div>

        <div
            v-if="showWarningSummary"
            ref="warningSummary"
            :data-slot="DATA_SLOT.warningSummary"
            role="region"
            :aria-labelledby="warningHeadingId"
            tabindex="-1"
            class="rounded-[var(--radius-fb-card)] border border-fb-warning/50 bg-fb-warning/10 p-4 text-start text-sm text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-warning print:hidden"
        >
            <div class="flex items-start gap-2.5">
                <svg
                    class="mt-0.5 size-4 shrink-0 text-fb-warning"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    aria-hidden="true"
                >
                    <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z" />
                    <path d="M12 9v4" />
                    <path d="M12 17h.01" />
                </svg>
                <div class="min-w-0 flex-1 space-y-2">
                    <p :id="warningHeadingId" class="font-semibold text-fb-warning">
                        {{ props.warningsTitle }}
                    </p>
                    <ul v-if="warningEntries.length > 0" class="list-disc space-y-1 ps-5">
                        <li v-for="(entry, idx) in warningEntries" :key="`${entry.path}-${idx}`">
                            <span v-if="entry.isFormLevel">{{ entry.message }}</span>
                            <a
                                v-else
                                :href="getTargetHref(entry.path)"
                                class="underline decoration-fb-warning/60 underline-offset-2 hover:text-fb-warning focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-warning"
                                @click.prevent="focusField(entry)"
                            >
                                <span class="font-medium">{{ entry.label }}:</span>
                                {{ entry.message }}
                            </a>
                        </li>
                    </ul>
                    <div v-if="resolvedRequiredWarnings.length > 0" class="pt-1">
                        <label class="fb-touch-target inline-flex cursor-pointer items-center gap-2 text-start text-sm font-medium">
                            <input
                                type="checkbox"
                                :checked="allRequiredWarningsAcknowledged"
                                class="size-4 rounded border-fb-border accent-fb-warning focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-warning"
                                @change="handleAcknowledgeChange"
                            />
                            <span>{{ props.acknowledgeLabel }}</span>
                        </label>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <span class="sr-only" role="status" aria-live="polite" aria-atomic="true">
        {{ warningLiveAnnouncement }}
    </span>
</template>

<script setup lang="ts">
import {
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogOverlay,
    AlertDialogPortal,
    AlertDialogRoot,
    AlertDialogTitle,
} from 'reka-ui';
import {
    computed,
    getCurrentInstance,
    inject,
    useId,
    type InjectionKey,
} from 'vue';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import type { AiExtractionMeta, AiProposedFieldValue } from '../../types/ai';
import FormAiConsentNotice from './FormAiConsentNotice.vue';

const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

const props = withDefaults(
    defineProps<{
        open: boolean;
        proposals: readonly AiProposedFieldValue[];
        selectedPaths: ReadonlySet<string>;
        meta?: AiExtractionMeta | null;
        title?: string;
        description?: string;
        loading?: boolean;
        consentRequired?: boolean;
        consentAccepted?: boolean;
        disclosureText?: string | null;
        noticeUrl?: string | null;
        providerName?: string | null;
    }>(),
    {
        meta: null,
        title: 'Review AI-extracted values',
        description: 'Review each proposed change and confidence score before applying. Nothing is modified until you confirm.',
        loading: false,
        consentRequired: true,
        consentAccepted: false,
        disclosureText: null,
        noticeUrl: null,
        providerName: null,
    },
);

const emit = defineEmits<{
    'update:open': [value: boolean];
    'toggle-path': [path: string];
    'select-all': [];
    'clear-selection': [];
    confirm: [paths: string[]];
    cancel: [];
    'update:consentAccepted': [value: boolean];
}>();

const titleId = useId();
const descriptionId = useId();
const parentModalDepth = getCurrentInstance() ? inject(FORM_MODAL_DEPTH_KEY, 0) : 0;
const modalZIndexStyle = computed(() => ({ zIndex: 50 + parentModalDepth * 10 }));

const applicableProposals = computed<AiProposedFieldValue[]>(() =>
    props.proposals.filter((item) => !item.blocked),
);

const chosenPaths = computed<string[]>(() =>
    applicableProposals.value
        .filter((item) => props.selectedPaths.has(item.path))
        .map((item) => item.path),
);

const needsConsent = computed<boolean>(
    () => props.consentRequired && !props.consentAccepted,
);

const canConfirm = computed<boolean>(
    () => !props.loading && !needsConsent.value && chosenPaths.value.length > 0,
);

function confidencePercent(value: number): number {
    return Math.round(Math.max(0, Math.min(1, value)) * 100);
}

function formatDiffValue(value: unknown): string {
    if (value === undefined || value === null || value === '') {
        return '—';
    }
    if (typeof value === 'string') {
        return value;
    }
    try {
        return JSON.stringify(value);
    } catch {
        return String(value);
    }
}

function handleOpenChange(nextOpen: boolean): void {
    if (props.loading && !nextOpen) {
        return;
    }
    emit('update:open', nextOpen);
    if (!nextOpen) {
        emit('cancel');
    }
}

function handleEscapeKeyDown(event: KeyboardEvent): void {
    event.preventDefault();
    if (!props.loading) {
        emit('update:open', false);
        emit('cancel');
    }
}

function handleCancel(): void {
    if (props.loading) {
        return;
    }
    emit('update:open', false);
    emit('cancel');
}

function handleConfirm(): void {
    if (!canConfirm.value) {
        return;
    }
    emit('confirm', [...chosenPaths.value]);
}
</script>

<template>
    <AlertDialogRoot :open="props.open" @update:open="handleOpenChange">
        <AlertDialogPortal>
            <AlertDialogOverlay
                :style="modalZIndexStyle"
                class="fixed inset-0 bg-black/50 backdrop-blur-[1px] motion-safe:transition-opacity"
            />
            <AlertDialogContent
                data-slot="ai-review-dialog"
                :aria-labelledby="titleId"
                :aria-describedby="descriptionId"
                :style="modalZIndexStyle"
                class="fixed start-1/2 top-1/2 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-2xl -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-5 text-start text-fb-foreground shadow-xl focus:outline-none sm:p-6 rtl:translate-x-1/2"
                @escape-key-down="handleEscapeKeyDown"
                @pointer-down-outside="(event) => event.preventDefault()"
            >
                <div class="space-y-1.5">
                    <AlertDialogTitle :id="titleId" class="text-base font-semibold text-fb-foreground">
                        {{ props.title }}
                    </AlertDialogTitle>
                    <AlertDialogDescription :id="descriptionId" class="text-xs text-fb-muted">
                        {{ props.description }}
                    </AlertDialogDescription>
                </div>

                <div class="mt-4 space-y-3">
                    <FormAiConsentNotice
                        v-if="props.consentRequired"
                        :accepted="props.consentAccepted"
                        :provider-name="props.providerName"
                        :disclosure-text="props.disclosureText"
                        :notice-url="props.noticeUrl"
                        :disabled="props.loading"
                        @update:accepted="emit('update:consentAccepted', $event)"
                    />

                    <p
                        v-if="props.meta?.truncated || (props.meta?.blockedPaths?.length ?? 0) > 0"
                        role="status"
                        class="rounded-[var(--radius-fb-input)] border border-fb-warning/50 bg-fb-warning/10 px-3 py-2 text-[11px] text-fb-foreground"
                    >
                        <span v-if="props.meta?.truncated">
                            Document input was truncated before extraction.
                        </span>
                        <span v-if="(props.meta?.blockedPaths?.length ?? 0) > 0">
                            Protected fields excluded: {{ props.meta?.blockedPaths?.join(', ') }}.
                        </span>
                    </p>

                    <div
                        v-if="applicableProposals.length > 0"
                        class="flex flex-wrap items-center justify-between gap-2 text-[11px]"
                    >
                        <span class="text-fb-muted">
                            {{ chosenPaths.length }} of {{ applicableProposals.length }} field(s) selected
                        </span>
                        <div class="flex items-center gap-2">
                            <button
                                type="button"
                                class="fb-touch-target rounded px-2 py-0.5 text-fb-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                @click="emit('select-all')"
                            >
                                Select all
                            </button>
                            <button
                                type="button"
                                class="fb-touch-target rounded px-2 py-0.5 text-fb-muted hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                @click="emit('clear-selection')"
                            >
                                Clear
                            </button>
                        </div>
                    </div>

                    <p
                        v-if="props.proposals.length === 0"
                        class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/40 px-3 py-6 text-center text-xs text-fb-muted"
                    >
                        No values were proposed for review.
                    </p>

                    <div
                        v-else
                        class="overflow-x-auto rounded-[var(--radius-fb-input)] border border-fb-border-subtle"
                    >
                        <table class="w-full border-collapse text-start text-xs">
                            <caption class="sr-only">
                                Comparison of current form values against AI-proposed values and confidence scores.
                            </caption>
                            <thead class="bg-fb-surface-muted text-[11px] text-fb-muted">
                                <tr>
                                    <th scope="col" class="px-2.5 py-2 text-start font-semibold">Apply</th>
                                    <th scope="col" class="px-2.5 py-2 text-start font-semibold">Field</th>
                                    <th scope="col" class="px-2.5 py-2 text-start font-semibold">Current</th>
                                    <th scope="col" class="px-2.5 py-2 text-start font-semibold">Proposed</th>
                                    <th scope="col" class="px-2.5 py-2 text-start font-semibold">Confidence</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-fb-border-subtle">
                                <tr
                                    v-for="item in props.proposals"
                                    :key="item.path"
                                    :class="item.blocked ? 'bg-fb-surface-muted/40 opacity-75' : ''"
                                >
                                    <td class="px-2.5 py-2 align-top">
                                        <span class="fb-touch-target inline-flex items-center justify-center">
                                            <input
                                                type="checkbox"
                                                :checked="!item.blocked && props.selectedPaths.has(item.path)"
                                                :disabled="item.blocked || props.loading"
                                                :aria-label="`Apply ${item.label ?? item.path}`"
                                                class="size-4 rounded border-fb-border text-fb-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed"
                                                @change="emit('toggle-path', item.path)"
                                            />
                                        </span>
                                    </td>
                                    <td class="px-2.5 py-2 align-top">
                                        <p class="font-medium text-fb-foreground">
                                            {{ item.label ?? item.path }}
                                        </p>
                                        <p class="font-mono text-[10px] text-fb-muted">
                                            {{ item.path }}
                                        </p>
                                        <span
                                            v-if="item.blocked"
                                            class="mt-1 inline-block rounded bg-fb-danger/15 px-1.5 py-0.5 text-[10px] font-semibold text-fb-danger"
                                        >
                                            Blocked
                                        </span>
                                        <span
                                            v-else-if="item.overwritesDirty"
                                            class="mt-1 inline-block rounded bg-fb-warning/20 px-1.5 py-0.5 text-[10px] font-semibold text-fb-foreground"
                                        >
                                            Overwrites edit
                                        </span>
                                    </td>
                                    <td class="max-w-[10rem] break-words px-2.5 py-2 align-top font-mono text-[11px] text-fb-muted">
                                        {{ formatDiffValue(item.currentValue) }}
                                    </td>
                                    <td class="max-w-[10rem] break-words px-2.5 py-2 align-top font-mono text-[11px] font-medium text-fb-primary">
                                        <span class="sr-only">changed to </span>
                                        <span aria-hidden="true" class="me-1 inline-block text-fb-muted rtl:scale-x-[-1]">→</span>
                                        <span>{{ formatDiffValue(item.proposedValue) }}</span>
                                    </td>
                                    <td class="px-2.5 py-2 align-top">
                                        <div class="space-y-1">
                                            <span class="font-mono text-[11px] tabular-nums text-fb-foreground">
                                                {{ confidencePercent(item.confidence) }}%
                                            </span>
                                            <div
                                                aria-hidden="true"
                                                class="h-1 w-14 overflow-hidden rounded-full bg-fb-border-subtle"
                                            >
                                                <div
                                                    class="h-full bg-fb-primary"
                                                    :style="{ width: `${confidencePercent(item.confidence)}%` }"
                                                />
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <p v-if="props.meta?.driver || props.meta?.model" class="text-[10px] text-fb-muted">
                        Source: {{ props.meta?.driver ?? 'ai' }}<span v-if="props.meta?.model"> / {{ props.meta.model }}</span>
                    </p>
                </div>

                <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button
                        type="button"
                        data-form-action="ai-review-cancel"
                        :disabled="props.loading"
                        :class="
                            cn(
                                'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-xs font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                                ACTION_VARIANT_CLASSES.outline,
                            )
                        "
                        @click="handleCancel"
                    >
                        Cancel
                    </button>
                    <button
                        type="button"
                        data-form-action="ai-review-confirm"
                        :disabled="!canConfirm"
                        :aria-busy="props.loading ? 'true' : undefined"
                        :class="
                            cn(
                                'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-xs font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                                ACTION_VARIANT_CLASSES.primary,
                            )
                        "
                        @click="handleConfirm"
                    >
                        {{ props.loading ? 'Applying…' : `Apply selected (${chosenPaths.length})` }}
                    </button>
                </div>
            </AlertDialogContent>
        </AlertDialogPortal>
    </AlertDialogRoot>
</template>

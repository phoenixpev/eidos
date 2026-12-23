<script setup lang="ts">
import { computed } from 'vue';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import type { AiErrorCode, AiFieldState, AiSuggestionItem } from '../../types/ai';
import FormAiConsentNotice from './FormAiConsentNotice.vue';

const props = withDefaults(
    defineProps<{
        fieldPath: string;
        suggestions?: readonly AiSuggestionItem[];
        state?: AiFieldState;
        buttonLabel?: string;
        truncated?: boolean;
        disabled?: boolean;
        readonly?: boolean;
        error?: string | null;
        errorCode?: AiErrorCode | null;
        consentRequired?: boolean;
        consentAccepted?: boolean;
        disclosureText?: string | null;
        noticeUrl?: string | null;
        providerName?: string | null;
        lastAppliedValue?: string | number | null;
        runId?: string | null;
    }>(),
    {
        suggestions: () => [],
        state: 'idle',
        buttonLabel: 'Suggest',
        truncated: false,
        disabled: false,
        readonly: false,
        error: null,
        errorCode: null,
        consentRequired: true,
        consentAccepted: false,
        disclosureText: null,
        noticeUrl: null,
        providerName: null,
        lastAppliedValue: null,
        runId: null,
    },
);

const emit = defineEmits<{
    suggest: [];
    apply: [item: AiSuggestionItem];
    dismiss: [];
    'update:consentAccepted': [value: boolean];
}>();

const needsConsent = computed<boolean>(
    () => props.consentRequired && !props.consentAccepted,
);

const isTriggerDisabled = computed<boolean>(
    () => props.disabled || props.readonly || props.state === 'loading' || needsConsent.value,
);

const statusAnnouncement = computed<string>(() => {
    switch (props.state) {
        case 'loading':
            return 'Generating AI suggestions for review…';
        case 'ready':
            return props.suggestions.length === 0
                ? 'No suggestions met the confidence threshold.'
                : `${props.suggestions.length} AI suggestion(s) ready for review. Nothing has been applied.`;
        case 'applied':
            return 'Selected suggestion applied.';
        case 'consent_required':
            return 'AI processing consent is required before requesting suggestions.';
        default:
            return '';
    }
});

function confidencePercent(value: number): number {
    return Math.round(Math.max(0, Math.min(1, value)) * 100);
}

function handleApply(item: AiSuggestionItem): void {
    if (props.disabled || props.readonly) {
        return;
    }
    emit('apply', item);
}
</script>

<template>
    <div
        data-slot="ai-suggestion"
        :data-form-ai-state="props.state"
        :data-field-path="props.fieldPath"
        class="space-y-2 text-start text-xs text-fb-foreground"
    >
        <FormAiConsentNotice
            v-if="props.consentRequired || props.state === 'consent_required'"
            :accepted="props.consentAccepted"
            :provider-name="props.providerName"
            :disclosure-text="props.disclosureText"
            :notice-url="props.noticeUrl"
            :disabled="props.disabled || props.readonly"
            @update:accepted="emit('update:consentAccepted', $event)"
        />

        <div class="flex flex-wrap items-center gap-2">
            <button
                type="button"
                data-form-action="ai-suggest"
                :disabled="isTriggerDisabled"
                :aria-busy="props.state === 'loading' ? 'true' : undefined"
                :class="
                    cn(
                        'fb-touch-target inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] px-2.5 py-1 text-xs font-medium motion-safe:transition-opacity focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                        ACTION_VARIANT_CLASSES.outline,
                    )
                "
                @click="emit('suggest')"
            >
                <svg
                    v-if="props.state === 'loading'"
                    aria-hidden="true"
                    class="size-3.5 motion-safe:animate-spin"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                >
                    <path d="M21 12a9 9 0 1 1-6.219-8.56" stroke-linecap="round" />
                </svg>
                <span>{{ props.state === 'loading' ? 'Suggesting…' : props.buttonLabel }}</span>
            </button>

            <button
                v-if="props.suggestions.length > 0"
                type="button"
                class="fb-touch-target rounded-[var(--radius-fb-input)] px-2 py-1 text-[11px] text-fb-muted hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                @click="emit('dismiss')"
            >
                Dismiss
            </button>
        </div>

        <p role="status" aria-live="polite" class="sr-only">
            {{ statusAnnouncement }}
        </p>

        <p
            v-if="props.error"
            role="alert"
            :data-error-code="props.errorCode ?? undefined"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/50 bg-fb-danger/10 px-2.5 py-1.5 text-[11px] text-fb-danger"
        >
            {{ props.error }}
        </p>

        <p v-if="props.truncated" class="text-[11px] text-fb-muted">
            Source text was truncated to the configured limit before generating suggestions.
        </p>

        <p
            v-if="props.state === 'ready' && props.suggestions.length === 0"
            class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/40 px-2.5 py-2 text-[11px] text-fb-muted"
        >
            No suggestions met the confidence threshold.
        </p>

        <ul
            v-if="props.suggestions.length > 0"
            aria-label="Proposed AI suggestions"
            class="space-y-1.5"
        >
            <li
                v-for="item in props.suggestions"
                :key="`${typeof item.value}:${String(item.value)}`"
                class="flex flex-wrap items-center justify-between gap-2 rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface px-2.5 py-2"
            >
                <div class="min-w-0 flex-1 space-y-1">
                    <div class="flex items-center gap-2">
                        <span class="truncate font-medium text-fb-foreground">{{ item.label }}</span>
                        <span class="shrink-0 rounded bg-fb-surface-muted px-1.5 py-0.5 font-mono text-[10px] text-fb-muted tabular-nums">
                            {{ confidencePercent(item.confidence) }}% confidence
                        </span>
                    </div>
                    <p v-if="item.description" class="truncate text-[11px] text-fb-muted">
                        {{ item.description }}
                    </p>
                    <div
                        aria-hidden="true"
                        class="h-1 w-full max-w-[10rem] overflow-hidden rounded-full bg-fb-border-subtle"
                    >
                        <div
                            class="h-full bg-fb-primary motion-safe:transition-[width]"
                            :style="{ width: `${confidencePercent(item.confidence)}%` }"
                        />
                    </div>
                </div>

                <button
                    type="button"
                    :disabled="props.disabled || props.readonly"
                    :aria-label="`Apply suggestion ${item.label}`"
                    :class="
                        cn(
                            'fb-touch-target inline-flex shrink-0 items-center rounded-[var(--radius-fb-input)] px-2.5 py-1 text-[11px] font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                            props.lastAppliedValue === item.value
                                ? ACTION_VARIANT_CLASSES.secondary
                                : ACTION_VARIANT_CLASSES.primary,
                        )
                    "
                    @click="handleApply(item)"
                >
                    {{ props.lastAppliedValue === item.value ? 'Applied' : 'Apply' }}
                </button>
            </li>
        </ul>
    </div>
</template>

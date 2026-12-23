<script setup lang="ts">
import { CheckboxIndicator, CheckboxRoot } from 'reka-ui';
import { computed, useId } from 'vue';
import { sanitizeSameOriginUrl } from '../../engine/urlSafety';

const props = withDefaults(
    defineProps<{
        accepted?: boolean;
        providerName?: string | null;
        disclosureText?: string | null;
        noticeUrl?: string | null;
        disabled?: boolean;
    }>(),
    {
        accepted: false,
        providerName: null,
        disclosureText: null,
        noticeUrl: null,
        disabled: false,
    },
);

const emit = defineEmits<{
    'update:accepted': [value: boolean];
}>();

const headingId = useId();
const descriptionId = useId();
const checkboxId = useId();

const resolvedDisclosure = computed<string>(() => {
    if (props.disclosureText && props.disclosureText.trim().length > 0) {
        return props.disclosureText.trim();
    }
    const providerClause = props.providerName
        ? `the configured AI provider (${props.providerName})`
        : 'the configured AI provider';
    return `Text or document content is sent to ${providerClause} to propose suggestions. Encrypted, sensitive, and blocked PII fields are excluded, and nothing is applied until you confirm it.`;
});

const safeNoticeUrl = computed<string | null>(() => sanitizeSameOriginUrl(props.noticeUrl));

function handleCheckedChange(value: unknown): void {
    emit('update:accepted', value === true);
}
</script>

<template>
    <div
        role="region"
        :aria-labelledby="headingId"
        :aria-describedby="descriptionId"
        data-slot="ai-consent-notice"
        class="space-y-2 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface-muted/50 p-3 text-start text-xs text-fb-foreground"
    >
        <p :id="headingId" class="font-semibold text-fb-foreground">
            AI processing notice
        </p>
        <p :id="descriptionId" class="text-[11px] leading-relaxed text-fb-muted">
            {{ resolvedDisclosure }}
            <a
                v-if="safeNoticeUrl"
                :href="safeNoticeUrl"
                class="ms-1 font-medium text-fb-primary underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
            >
                Learn more
            </a>
        </p>
        <div class="flex items-start gap-2 pt-0.5">
            <CheckboxRoot
                :id="checkboxId"
                :model-value="props.accepted"
                :disabled="props.disabled"
                class="fb-touch-target mt-0.5 flex shrink-0 items-center justify-center rounded border border-fb-border bg-fb-surface text-fb-primary-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50 data-[state=checked]:border-fb-primary data-[state=checked]:bg-fb-primary"
                @update:model-value="handleCheckedChange"
            >
                <CheckboxIndicator aria-hidden="true" class="flex items-center justify-center">
                    <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                        <path d="M20 6 9 17l-5-5" stroke-linecap="round" stroke-linejoin="round" />
                    </svg>
                </CheckboxIndicator>
            </CheckboxRoot>
            <label :for="checkboxId" class="fb-touch-target inline-flex cursor-pointer select-none items-center text-[11px] font-medium text-fb-foreground">
                I understand and want to generate AI suggestions for review
            </label>
        </div>
    </div>
</template>

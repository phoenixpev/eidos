<script setup lang="ts">
import { computed, nextTick, shallowRef, useTemplateRef, watch } from 'vue';
import { useFormBuilderRegistry } from '../../../composables/context';
import type { BotPayload } from '../../../composables/useBotDetection';
import {
    formatResendCountdown,
    useFieldVerification,
    type FieldVerificationSchema,
    type UseFieldVerificationReturn,
} from '../../../composables/useFieldVerification';
import type { FieldSchema } from '../../../types';

const props = withDefaults(
    defineProps<{
        fieldPath: string;
        fieldLabel?: string;
        verification: FieldVerificationSchema;
        value: string | null | undefined;
        contextToken?: string | null;
        hintId?: string;
        disabled?: boolean;
        controller?: UseFieldVerificationReturn | null;
        getBotPayload?: (endpoint: 'otp_send') => Promise<BotPayload | null>;
        fetchImpl?: typeof fetch;
        now?: () => number;
    }>(),
    {
        fieldLabel: 'Field',
        contextToken: null,
        hintId: undefined,
        disabled: false,
        controller: null,
        getBotPayload: undefined,
        fetchImpl: undefined,
        now: undefined,
    },
);

const emit = defineEmits<{
    verified: [payload: { fieldPath: string; token: string; alreadySubmitted: boolean }];
    tokenChange: [payload: { fieldPath: string; token: string | null }];
}>();

const registry = useFormBuilderRegistry();
const verifyButtonRef = useTemplateRef<HTMLButtonElement>('verifyButton');
const codeContainerRef = useTemplateRef<HTMLDivElement>('codeContainer');
const codeInputRef = useTemplateRef<HTMLInputElement>('codeInput');

const localCode = shallowRef('');

const ctrl: UseFieldVerificationReturn =
    props.controller ??
    useFieldVerification({
        fieldPath: props.fieldPath,
        fieldLabel: props.fieldLabel,
        config: () => props.verification,
        value: () => props.value,
        contextToken: () => props.contextToken,
        getBotPayload: props.getBotPayload,
        onTokenChange: (path, token) => {
            emit('tokenChange', { fieldPath: path, token });
        },
        fetchImpl: props.fetchImpl,
        now: props.now,
    });

// Optional enhancement via registry lookup — ZERO static or dynamic imports from plugins/.
const otpComponent = computed(() => registry.resolveField('otp'));

const codeLength = computed<number>(() => {
    const raw = props.verification.codeLength;
    return typeof raw === 'number' && Number.isFinite(raw)
        ? Math.min(12, Math.max(4, Math.round(raw)))
        : 6;
});

const safeIdSuffix = computed<string>(() =>
    props.fieldPath.replace(/[^A-Za-z0-9_-]/g, '-'),
);
const codeInputId = computed<string>(() => `fb-verify-${safeIdSuffix.value}-code`);
const errorId = computed<string>(() => `fb-verify-${safeIdSuffix.value}-error`);

const otpFieldSchema = computed<FieldSchema>(() => ({
    nodeType: 'field',
    component: 'otp',
    name: `${props.fieldPath}_code`,
    path: `${props.fieldPath}_code`,
    label: 'Verification code',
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
    required: true,
    disabled: props.disabled || ctrl.status.value === 'confirming',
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
    props: {
        length: codeLength.value,
        alphanumeric: false,
        maskInput: false,
    },
    options: [],
    remote: null,
}));

const isCodeEntryVisible = computed<boolean>(
    () =>
        ctrl.status.value === 'code_sent' ||
        ctrl.status.value === 'confirming' ||
        ctrl.status.value === 'locked',
);

const resendDisabled = computed<boolean>(
    () =>
        props.disabled ||
        ctrl.cooldownSecondsRemaining.value > 0 ||
        ctrl.sendsRemaining.value === 0 ||
        ctrl.status.value === 'sending' ||
        ctrl.status.value === 'confirming',
);

const resendLabel = computed<string>(() => {
    if (ctrl.cooldownSecondsRemaining.value > 0) {
        return `Resend in ${formatResendCountdown(ctrl.cooldownSecondsRemaining.value)}`;
    }
    return 'Resend code';
});

const sentToMessage = computed<string>(() =>
    ctrl.targetHint.value
        ? `We sent a code to ${ctrl.targetHint.value}.`
        : 'We sent you a verification code.',
);

const errorList = computed<string[]>(() => (ctrl.error.value ? [ctrl.error.value] : []));

watch(
    () => ctrl.otpCode.value,
    (nextCode) => {
        if (nextCode !== localCode.value) {
            localCode.value = nextCode;
        }
    },
);

watch(
    () => ctrl.status.value,
    async (nextStatus, prevStatus) => {
        if (nextStatus === 'code_sent' && prevStatus !== 'code_sent' && prevStatus !== 'confirming') {
            await nextTick();
            if (otpComponent.value) {
                const firstInput = codeContainerRef.value?.querySelector<HTMLInputElement>('input');
                firstInput?.focus();
            } else {
                codeInputRef.value?.focus();
            }
        } else if (nextStatus === 'verified' && ctrl.verificationToken.value) {
            emit('verified', {
                fieldPath: props.fieldPath,
                token: ctrl.verificationToken.value,
                alreadySubmitted: ctrl.alreadySubmitted.value,
            });
        }
    },
);

function handleSend(): void {
    if (props.disabled) {
        return;
    }
    localCode.value = '';
    void ctrl.send();
}

function handleCodeUpdate(nextValue: string | null): void {
    localCode.value = typeof nextValue === 'string' ? nextValue.replace(/[^0-9]/g, '').slice(0, codeLength.value) : '';
}

function handleNativeCodeInput(event: Event): void {
    const target = event.target;
    if (target instanceof HTMLInputElement) {
        const clean = target.value.replace(/[^0-9]/g, '').slice(0, codeLength.value);
        target.value = clean;
        localCode.value = clean;
    }
}

function handleConfirm(): void {
    if (props.disabled || localCode.value.length === 0 || ctrl.status.value === 'locked') {
        return;
    }
    void ctrl.confirm(localCode.value);
}

function handleChangeTarget(): void {
    localCode.value = '';
    ctrl.reset({ announce: `Enter a different ${props.fieldLabel.toLowerCase()} to verify.` });
}

function focusVerify(): void {
    verifyButtonRef.value?.focus();
}

defineExpose({
    focusVerify,
});
</script>

<template>
    <div
        data-slot="verification"
        :data-state="ctrl.status.value"
        class="mt-2 space-y-2 text-start"
    >
        <span
            role="status"
            aria-live="polite"
            aria-atomic="true"
            data-slot="verification-status"
            class="sr-only"
        >
            {{ ctrl.liveAnnouncement.value }}
        </span>

        <div
            v-if="ctrl.status.value === 'verified'"
            class="flex flex-wrap items-center gap-2 text-sm font-medium text-fb-success"
        >
            <svg
                class="size-4 shrink-0"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <path d="M20 6 9 17l-5-5" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
            <span>Verified</span>
            <span
                v-if="ctrl.alreadySubmitted.value"
                class="text-xs font-normal text-fb-warning"
            >
                This {{ props.fieldLabel.toLowerCase() }} has already submitted this form.
            </span>
        </div>

        <div
            v-else-if="isCodeEntryVisible"
            data-slot="verification-code"
            ref="codeContainer"
            class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface-muted p-3"
        >
            <p class="text-sm text-fb-foreground">
                {{ sentToMessage }}
            </p>

            <div class="flex flex-wrap items-end gap-2">
                <div class="min-w-0 flex-1">
                    <component
                        :is="otpComponent"
                        v-if="otpComponent"
                        :id="codeInputId"
                        :field="otpFieldSchema"
                        :model-value="localCode"
                        :errors="errorList"
                        :disabled="props.disabled || ctrl.status.value === 'confirming' || ctrl.status.value === 'locked'"
                        :readonly="false"
                        :required="true"
                        :loading="ctrl.status.value === 'confirming'"
                        @update:model-value="handleCodeUpdate"
                    />
                    <div v-else class="space-y-1">
                        <label :for="codeInputId" class="block text-xs font-medium text-fb-foreground">
                            Verification code
                        </label>
                        <input
                            :id="codeInputId"
                            ref="codeInput"
                            type="text"
                            inputmode="numeric"
                            autocomplete="one-time-code"
                            :maxlength="codeLength"
                            :value="localCode"
                            :disabled="props.disabled || ctrl.status.value === 'confirming' || ctrl.status.value === 'locked'"
                            :aria-invalid="ctrl.error.value ? 'true' : undefined"
                            :aria-describedby="ctrl.error.value ? errorId : undefined"
                            class="w-full max-w-[14rem] rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 font-mono text-sm tracking-widest text-fb-foreground tabular-nums focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-60"
                            @input="handleNativeCodeInput"
                            @keydown.enter.prevent="handleConfirm"
                        />
                    </div>
                </div>

                <button
                    type="button"
                    :disabled="
                        props.disabled ||
                        ctrl.status.value === 'confirming' ||
                        ctrl.status.value === 'locked' ||
                        localCode.length === 0
                    "
                    class="inline-flex shrink-0 items-center justify-center rounded-[var(--radius-fb-input)] bg-fb-primary px-3.5 py-2 text-sm font-medium text-fb-primary-foreground fb-touch-target motion-safe:transition-colors hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
                    @click="handleConfirm"
                >
                    {{ ctrl.status.value === 'confirming' ? 'Checking…' : 'Confirm' }}
                </button>
            </div>

            <p
                v-if="ctrl.error.value && !otpComponent"
                :id="errorId"
                role="alert"
                class="text-sm text-fb-danger"
            >
                {{ ctrl.error.value }}
            </p>

            <div class="flex flex-wrap items-center gap-3 text-xs">
                <button
                    type="button"
                    data-slot="verification-resend"
                    :disabled="resendDisabled"
                    :aria-disabled="resendDisabled ? 'true' : undefined"
                    class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-2 py-1 font-medium text-fb-primary underline-offset-2 fb-touch-target hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:text-fb-muted disabled:no-underline"
                    @click="handleSend"
                >
                    <span v-if="ctrl.cooldownSecondsRemaining.value > 0" aria-hidden="true">
                        {{ resendLabel }}
                    </span>
                    <span v-if="ctrl.cooldownSecondsRemaining.value > 0" class="sr-only">
                        Resend code unavailable during cooldown
                    </span>
                    <span v-else>{{ resendLabel }}</span>
                </button>

                <button
                    type="button"
                    :disabled="props.disabled"
                    class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-2 py-1 font-medium text-fb-muted underline-offset-2 fb-touch-target hover:text-fb-foreground hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50"
                    @click="handleChangeTarget"
                >
                    Change {{ props.fieldLabel.toLowerCase() }}
                </button>
            </div>
        </div>

        <div v-else class="flex flex-wrap items-center gap-2">
            <button
                ref="verifyButton"
                type="button"
                data-slot="verification-action"
                :data-form-action="`verify-${props.fieldPath}`"
                :aria-describedby="props.hintId"
                :disabled="props.disabled || ctrl.status.value === 'sending'"
                class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-sm font-medium text-fb-foreground fb-touch-target motion-safe:transition-colors hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
                @click="handleSend"
            >
                {{ ctrl.status.value === 'sending' ? 'Sending…' : 'Verify' }}
            </button>
            <p
                v-if="ctrl.error.value"
                :id="errorId"
                role="alert"
                class="text-sm text-fb-danger"
            >
                {{ ctrl.error.value }}
            </p>
        </div>
    </div>
</template>

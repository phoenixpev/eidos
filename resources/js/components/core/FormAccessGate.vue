<script setup lang="ts">
import { computed, nextTick, onMounted, shallowRef, useId, useTemplateRef, watch } from 'vue';
import { useHeadingLevel } from '../../composables/context';
import type { UseBotDetection } from '../../composables/useBotDetection';
import {
    useFormAccess,
    type FormAccessSchema,
    type ResendInvitationResult,
    type UnlockResult,
    type UseFormAccessReturn,
} from '../../composables/useFormAccess';
import FormBotDetection from './FormBotDetection.vue';

const props = withDefaults(
    defineProps<{
        access: FormAccessSchema;
        contextToken?: string | null;
        bot?: UseBotDetection | null;
        accessController?: UseFormAccessReturn | null;
        onReload?: () => void;
        onSchemaUnlocked?: (schema: Record<string, unknown>, csrfToken?: string) => void;
        fetchImpl?: typeof fetch;
        now?: () => number;
    }>(),
    {
        contextToken: null,
        bot: null,
        accessController: null,
        onReload: undefined,
        onSchemaUnlocked: undefined,
        fetchImpl: undefined,
        now: undefined,
    },
);

const emit = defineEmits<{
    unlocked: [result: UnlockResult];
    resent: [result: ResendInvitationResult];
}>();

const headingLevel = useHeadingLevel();
const headingTag = computed<string>(() => `h${headingLevel.value}`);

const headingRef = useTemplateRef<HTMLElement>('headingRef');
const passwordInputRef = useTemplateRef<HTMLInputElement>('passwordInput');
const resendEmailRef = useTemplateRef<HTMLInputElement>('resendEmailInput');
const resendStatusBoxRef = useTemplateRef<HTMLParagraphElement>('resendStatusBox');
const passwordValue = shallowRef('');
const showPassword = shallowRef(false);
const resendEmail = shallowRef('');

const controller: UseFormAccessReturn =
    props.accessController ??
    useFormAccess(() => props.access, {
        contextToken: () => props.contextToken,
        getBotPayload: (endpoint) =>
            props.bot && props.bot.enabled.value
                ? props.bot.getPayload(endpoint)
                : Promise.resolve(null),
        onBotError: (code, details) =>
            props.bot
                ? props.bot.handleError(code, details)
                : Promise.resolve('fail'),
        onReload: props.onReload,
        onSchemaUnlocked: props.onSchemaUnlocked,
        fetchImpl: props.fetchImpl,
        now: props.now,
    });

const isPasswordGate = computed<boolean>(() => controller.gate.value === 'password');
const isInvitationGate = computed<boolean>(() => controller.gate.value === 'invitation');

const dataState = computed<string>(() => {
    if (controller.isLockedOut.value) {
        return 'locked-out';
    }
    if (controller.pending.value) {
        return 'unlocking';
    }
    return controller.state.value;
});

const invitationReasonCopy = computed<string | null>(() => {
    if (!isInvitationGate.value) {
        return null;
    }
    switch (controller.reason.value) {
        case 'invitation_expired':
            return 'This invitation link has expired.';
        case 'invitation_used':
            return 'This invitation link has already been used.';
        case 'invitation_revoked':
            return 'This invitation link has been revoked.';
        case 'invitation_invalid':
            return 'This invitation link is not valid.';
        case 'invitation_required':
            return 'An invitation link is required to access this form.';
        default:
            return null;
    }
});

const idBase = useId();
const headingId = `${idBase}-heading`;
const passwordInputId = `${idBase}-password`;
const passwordErrorId = `${idBase}-password-error`;
const resendEmailId = `${idBase}-resend-email`;
const resendErrorId = `${idBase}-resend-error`;
const resendStatusId = `${idBase}-resend-status`;

const passwordDescribedBy = computed<string | undefined>(() =>
    controller.error.value ? passwordErrorId : undefined,
);

const canSubmitPassword = computed<boolean>(
    () =>
        Boolean(controller.unlockEndpoint.value) &&
        !controller.pending.value &&
        !controller.isLockedOut.value &&
        passwordValue.value.length > 0,
);

const canSubmitResend = computed<boolean>(
    () =>
        Boolean(controller.invitationResendEndpoint.value) &&
        !controller.resendPending.value &&
        resendEmail.value.trim().length > 0,
);

watch(
    () => controller.isLockedOut.value,
    async (lockedOut, wasLockedOut) => {
        if (lockedOut && !wasLockedOut) {
            await nextTick();
            headingRef.value?.focus();
        }
    },
);

onMounted(() => {
    if (isPasswordGate.value && !controller.isLockedOut.value && controller.state.value === 'locked') {
        passwordInputRef.value?.focus();
    }
});

async function handlePasswordSubmit(): Promise<void> {
    if (!canSubmitPassword.value) {
        return;
    }
    const result = await controller.unlock(passwordValue.value);
    if (result.granted) {
        passwordValue.value = '';
        emit('unlocked', result);
        return;
    }
    await nextTick();
    if (controller.isLockedOut.value) {
        headingRef.value?.focus();
    } else if (controller.state.value === 'locked') {
        passwordInputRef.value?.focus();
    }
}

async function handleResendSubmit(): Promise<void> {
    if (!canSubmitResend.value) {
        return;
    }
    const result = await controller.resendInvitation(resendEmail.value);
    if (result.accepted) {
        resendEmail.value = '';
        emit('resent', result);
        await nextTick();
        resendStatusBoxRef.value?.focus();
        return;
    }
    await nextTick();
    resendEmailRef.value?.focus();
}

function handleTogglePasswordVisibility(): void {
    if (controller.pending.value || controller.isLockedOut.value) {
        return;
    }
    showPassword.value = !showPassword.value;
}

function maybeLoadBotOnInteraction(): void {
    if (props.bot?.enabled.value && props.bot.loadMode?.value === 'interaction') {
        void props.bot.load();
    }
}

function handlePasswordInput(event: Event): void {
    if (controller.pending.value || controller.isLockedOut.value) {
        return;
    }
    maybeLoadBotOnInteraction();
    const target = event.target;
    if (target instanceof HTMLInputElement) {
        passwordValue.value = target.value;
        if (controller.error.value && !controller.isLockedOut.value) {
            controller.resetError();
        }
    }
}

function handleResendEmailInput(event: Event): void {
    if (controller.resendPending.value) {
        return;
    }
    maybeLoadBotOnInteraction();
    const target = event.target;
    if (target instanceof HTMLInputElement) {
        resendEmail.value = target.value;
    }
}
</script>

<template>
    <section
        data-slot="access-gate"
        :data-state="dataState"
        :data-form-access="controller.gate.value"
        :aria-labelledby="headingId"
        class="mx-auto w-full max-w-md space-y-5 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-5 text-start text-fb-foreground shadow-xs sm:p-6"
    >
        <div class="space-y-1.5">
            <component
                :is="headingTag"
                :id="headingId"
                ref="headingRef"
                tabindex="-1"
                class="text-lg font-semibold text-fb-foreground focus:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
            >
                {{ controller.title.value }}
            </component>
            <p class="text-sm text-fb-muted">
                {{ controller.message.value }}
            </p>
            <p
                v-if="invitationReasonCopy && invitationReasonCopy !== controller.message.value"
                class="text-sm font-medium text-fb-foreground"
            >
                {{ invitationReasonCopy }}
            </p>
        </div>

        <span role="status" aria-live="polite" aria-atomic="true" class="sr-only">
            {{ controller.lockoutAnnouncement.value }}
        </span>

        <span
            :id="resendStatusId"
            data-slot="access-resend-status"
            role="status"
            aria-live="polite"
            aria-atomic="true"
            class="sr-only"
        >
            {{ controller.resendMessage.value ?? '' }}
        </span>

        <form
            v-if="isPasswordGate && controller.state.value === 'locked'"
            class="space-y-4"
            novalidate
            @submit.prevent="handlePasswordSubmit"
        >
            <div class="space-y-1.5">
                <label :for="passwordInputId" class="block text-sm font-medium text-fb-foreground">
                    Password
                </label>
                <div class="relative flex items-center">
                    <input
                        :id="passwordInputId"
                        ref="passwordInput"
                        name="password"
                        :type="showPassword ? 'text' : 'password'"
                        :value="passwordValue"
                        :disabled="controller.isLockedOut.value"
                        :readonly="controller.pending.value"
                        :aria-disabled="controller.pending.value ? 'true' : undefined"
                        :aria-busy="controller.pending.value ? 'true' : undefined"
                        autocomplete="current-password"
                        :aria-invalid="controller.error.value ? 'true' : undefined"
                        :aria-describedby="passwordDescribedBy"
                        class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 pe-12 text-sm text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-60 aria-disabled:cursor-not-allowed aria-disabled:opacity-60"
                        @input="handlePasswordInput"
                    />
                    <button
                        type="button"
                        aria-label="Show password"
                        :aria-pressed="showPassword"
                        :disabled="controller.isLockedOut.value"
                        :aria-disabled="controller.pending.value ? 'true' : undefined"
                        class="absolute end-1 inline-flex items-center justify-center rounded-[var(--radius-fb-input)] p-1.5 text-fb-muted fb-touch-target motion-safe:transition-colors hover:bg-fb-surface-muted hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50 aria-disabled:cursor-not-allowed aria-disabled:opacity-50"
                        @click="handleTogglePasswordVisibility"
                    >
                        <svg
                            v-if="showPassword"
                            class="size-4"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            aria-hidden="true"
                        >
                            <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94" stroke-linecap="round" />
                            <path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19" stroke-linecap="round" />
                            <path d="M1 1l22 22" stroke-linecap="round" />
                        </svg>
                        <svg
                            v-else
                            class="size-4"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            aria-hidden="true"
                        >
                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z" />
                            <circle cx="12" cy="12" r="3" />
                        </svg>
                    </button>
                </div>

                <div
                    v-if="controller.error.value"
                    :id="passwordErrorId"
                    :role="controller.isLockedOut.value ? undefined : 'alert'"
                    class="flex items-start gap-2 text-sm text-fb-danger"
                >
                    <svg
                        class="mt-0.5 size-4 shrink-0"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        aria-hidden="true"
                    >
                        <circle cx="12" cy="12" r="9" />
                        <path d="M12 8v4m0 4h.01" stroke-linecap="round" />
                    </svg>
                    <div class="min-w-0 flex-1 space-y-0.5">
                        <p>{{ controller.error.value }}</p>
                        <p
                            v-if="
                                controller.attemptsRemaining.value !== null &&
                                !controller.isLockedOut.value
                            "
                            class="text-xs text-fb-muted"
                        >
                            {{ controller.attemptsRemaining.value }} attempt{{ controller.attemptsRemaining.value === 1 ? '' : 's' }} remaining.
                        </p>
                    </div>
                </div>
            </div>

            <FormBotDetection v-if="props.bot && props.bot.enabled.value" :bot="props.bot" />

            <div class="flex flex-wrap items-center justify-end gap-2">
                <button
                    type="submit"
                    :disabled="!controller.unlockEndpoint.value || controller.isLockedOut.value"
                    :aria-disabled="!canSubmitPassword ? 'true' : undefined"
                    :aria-busy="controller.pending.value ? 'true' : undefined"
                    class="inline-flex w-full items-center justify-center gap-2 rounded-[var(--radius-fb-input)] bg-fb-primary px-4 py-2 text-sm font-medium text-fb-primary-foreground fb-touch-target motion-safe:transition-colors hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 aria-disabled:cursor-not-allowed aria-disabled:opacity-50 sm:w-auto"
                >
                    <span>{{ controller.pending.value ? 'Unlocking…' : 'Unlock' }}</span>
                </button>
            </div>
        </form>

        <form
            v-else-if="isInvitationGate && controller.invitationResendEndpoint.value"
            class="space-y-4 border-t border-fb-border-subtle pt-4"
            novalidate
            @submit.prevent="handleResendSubmit"
        >
            <div class="space-y-1.5">
                <label :for="resendEmailId" class="block text-sm font-medium text-fb-foreground">
                    Email address
                </label>
                <input
                    :id="resendEmailId"
                    ref="resendEmailInput"
                    name="email"
                    type="email"
                    autocomplete="email"
                    :value="resendEmail"
                    :readonly="controller.resendPending.value"
                    :aria-disabled="controller.resendPending.value ? 'true' : undefined"
                    :aria-busy="controller.resendPending.value ? 'true' : undefined"
                    :aria-invalid="controller.error.value ? 'true' : undefined"
                    :aria-describedby="controller.error.value ? resendErrorId : undefined"
                    class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring aria-disabled:cursor-not-allowed aria-disabled:opacity-60"
                    @input="handleResendEmailInput"
                />
                <p
                    v-if="controller.error.value"
                    :id="resendErrorId"
                    role="alert"
                    class="text-sm text-fb-danger"
                >
                    {{ controller.error.value }}
                </p>
            </div>

            <FormBotDetection v-if="props.bot && props.bot.enabled.value" :bot="props.bot" />

            <div class="flex flex-wrap items-center justify-between gap-2">
                <button
                    type="submit"
                    :disabled="!controller.invitationResendEndpoint.value"
                    :aria-disabled="!canSubmitResend ? 'true' : undefined"
                    :aria-busy="controller.resendPending.value ? 'true' : undefined"
                    class="inline-flex w-full items-center justify-center rounded-[var(--radius-fb-input)] bg-fb-primary px-4 py-2 text-sm font-medium text-fb-primary-foreground fb-touch-target motion-safe:transition-colors hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 aria-disabled:cursor-not-allowed aria-disabled:opacity-50 sm:w-auto"
                >
                    {{ controller.resendPending.value ? 'Sending…' : 'Send new link' }}
                </button>
            </div>

            <p
                v-if="controller.resendMessage.value"
                ref="resendStatusBox"
                tabindex="-1"
                class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted px-3 py-2 text-sm text-fb-foreground focus:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
            >
                {{ controller.resendMessage.value }}
            </p>
        </form>

        <div
            v-else-if="controller.error.value"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3 py-2 text-sm text-fb-danger"
        >
            {{ controller.error.value }}
        </div>
    </section>
</template>

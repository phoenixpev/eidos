<script setup lang="ts">
import {
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogRoot,
    DialogTitle,
} from 'reka-ui';
import {
    computed,
    getCurrentInstance,
    inject,
    nextTick,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
    type InjectionKey,
} from 'vue';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import { sanitizeSameOriginUrl } from '../../engine/urlSafety';
import type { GuestResumeStatus } from '../../types/resume';

const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');
const SIMPLE_EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

const EXPIRES_AT_FORMATTER = (() => {
    try {
        return new Intl.DateTimeFormat(undefined, {
            year: 'numeric',
            month: 'short',
            day: 'numeric',
            hour: 'numeric',
            minute: '2-digit',
            timeZoneName: 'short',
        });
    } catch {
        return null;
    }
})();

const props = withDefaults(
    defineProps<{
        open: boolean;
        status?: GuestResumeStatus;
        maskedEmail?: string | null;
        expiresAt?: string | null;
        askReminderConsent?: boolean;
        errorMessage?: string | null;
        responseMessage?: string | null;
        resumeUrl?: string | null;
        privacyHint?: string;
        title?: string;
        description?: string;
        boundDescription?: string;
        submitLabel?: string;
        boundSubmitLabel?: string;
        consentLabel?: string;
        closeLabel?: string;
        successTitle?: string;
        returnFocusTo?: HTMLElement | null;
    }>(),
    {
        status: 'idle',
        maskedEmail: null,
        expiresAt: null,
        askReminderConsent: false,
        errorMessage: null,
        responseMessage: null,
        resumeUrl: null,
        privacyHint:
            "We'll only use your email to send your resume link. Your answers are encrypted in transit and stored securely.",
        title: 'Save and continue later',
        description:
            "Enter your email address and we'll send you a secure link to pick up where you left off.",
        boundDescription: undefined,
        submitLabel: 'Send resume link',
        boundSubmitLabel: 'Send new link',
        consentLabel: "Remind me if I don't finish",
        closeLabel: 'Close',
        successTitle: 'Check your email',
        returnFocusTo: null,
    },
);

const emit = defineEmits<{
    'update:open': [value: boolean];
    submit: [payload: { email: string; reminderConsent: boolean }];
    close: [];
    'use-different-email': [];
}>();

const emailInputRef = useTemplateRef<HTMLInputElement>('emailInput');
const submitButtonRef = useTemplateRef<HTMLButtonElement>('submitButton');
const successHeadingRef = useTemplateRef<HTMLHeadingElement>('successHeading');

const idBase = useId();
const emailInputId = `${idBase}-email`;
const emailErrorId = `${idBase}-email-error`;
const privacyHintId = `${idBase}-privacy-hint`;
const consentInputId = `${idBase}-reminder-consent`;

const email = shallowRef('');
const reminderConsent = shallowRef(false);
const localError = shallowRef<string | null>(null);
let lastTriggerEl: HTMLElement | null = null;

const parentModalDepth = getCurrentInstance() ? inject(FORM_MODAL_DEPTH_KEY, 0) : 0;
const modalZIndexStyle = computed(() => ({ zIndex: 50 + parentModalDepth * 10 }));

const isBound = computed<boolean>(
    () => typeof props.maskedEmail === 'string' && props.maskedEmail.trim().length > 0,
);
const isSending = computed<boolean>(() => props.status === 'sending');
const isSent = computed<boolean>(() => props.status === 'sent');

const resolvedDescription = computed<string>(() => {
    if (isSent.value) {
        return props.responseMessage && props.responseMessage.trim().length > 0
            ? props.responseMessage
            : 'Your progress has been saved.';
    }
    if (isBound.value) {
        return (
            props.boundDescription ??
            `We'll send a fresh link to ${props.maskedEmail}.`
        );
    }
    return props.description;
});

const statusAnnouncement = computed<string>(() => {
    if (!props.open) {
        return '';
    }
    if (isSent.value) {
        return props.maskedEmail
            ? `${props.successTitle}. A resume link was sent to ${props.maskedEmail}.`
            : `${props.successTitle}. ${resolvedDescription.value}`;
    }
    if (isSending.value) {
        return 'Sending resume link…';
    }
    return '';
});

const displayedError = computed<string | null>(() => {
    if (localError.value) {
        return localError.value;
    }
    if (props.status === 'error' && props.errorMessage && props.errorMessage.trim().length > 0) {
        return props.errorMessage;
    }
    return null;
});

const emailDescribedBy = computed<string>(() => {
    const ids = [privacyHintId];
    if (displayedError.value) {
        ids.push(emailErrorId);
    }
    return ids.join(' ');
});

const safeResumeUrl = computed<string | null>(() => sanitizeSameOriginUrl(props.resumeUrl));

const formattedExpiresAt = computed<string>(() => {
    if (typeof props.expiresAt !== 'string') {
        return '';
    }
    const raw = props.expiresAt.trim();
    if (raw.length === 0) {
        return '';
    }
    const parsed = new Date(raw);
    if (Number.isNaN(parsed.getTime()) || !EXPIRES_AT_FORMATTER) {
        return raw;
    }
    try {
        return EXPIRES_AT_FORMATTER.format(parsed);
    } catch {
        return raw;
    }
});

const buttonBase =
    'inline-flex items-center justify-center gap-2 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 aria-disabled:cursor-not-allowed aria-disabled:opacity-50';

watch(
    () => props.open,
    (nextOpen, prevOpen) => {
        if (nextOpen && !prevOpen) {
            if (
                typeof document !== 'undefined' &&
                document.activeElement instanceof HTMLElement &&
                document.activeElement !== document.body
            ) {
                lastTriggerEl = document.activeElement;
            }
            localError.value = null;
        } else if (!nextOpen && prevOpen) {
            email.value = '';
            reminderConsent.value = false;
            localError.value = null;
        }
    },
    { immediate: true },
);

watch(
    () => props.status,
    async (nextStatus, prevStatus) => {
        if (nextStatus === 'sent' && prevStatus !== 'sent' && props.open) {
            await nextTick();
            successHeadingRef.value?.focus();
        }
    },
);

function handleOpenAutoFocus(event: Event): void {
    event.preventDefault();
    void nextTick(() => {
        if (isSent.value) {
            successHeadingRef.value?.focus();
        } else if (isBound.value) {
            submitButtonRef.value?.focus();
        } else {
            emailInputRef.value?.focus();
        }
    });
}

function handleCloseAutoFocus(event: Event): void {
    const target = props.returnFocusTo ?? lastTriggerEl;
    lastTriggerEl = null;
    if (target && target.isConnected) {
        event.preventDefault();
        target.focus();
    }
}

function handleOpenChange(nextOpen: boolean): void {
    emit('update:open', nextOpen);
    if (!nextOpen) {
        emit('close');
    }
}

function handleEmailInput(event: Event): void {
    const target = event.target;
    if (target instanceof HTMLInputElement) {
        email.value = target.value;
        if (localError.value) {
            localError.value = null;
        }
    }
}

function handleSubmit(): void {
    if (isSending.value) {
        return;
    }

    if (!isBound.value) {
        const trimmed = email.value.trim();
        if (trimmed.length === 0) {
            localError.value = 'Please enter your email address.';
            emailInputRef.value?.focus();
            return;
        }
        if (!SIMPLE_EMAIL_RE.test(trimmed)) {
            localError.value = 'Please enter a valid email address.';
            emailInputRef.value?.focus();
            return;
        }
        localError.value = null;
        emit('submit', { email: trimmed, reminderConsent: reminderConsent.value });
        return;
    }

    localError.value = null;
    emit('submit', { email: '', reminderConsent: reminderConsent.value });
}

function handleUseDifferentEmail(): void {
    email.value = '';
    reminderConsent.value = false;
    localError.value = null;
    emit('use-different-email');
    void nextTick(() => {
        emailInputRef.value?.focus();
    });
}
</script>

<template>
    <DialogRoot :open="props.open" @update:open="handleOpenChange">
        <DialogPortal>
            <DialogOverlay
                :style="modalZIndexStyle"
                class="fixed inset-0 bg-black/50 backdrop-blur-[1px] motion-safe:transition-opacity"
            />
            <DialogContent
                data-slot="resume-later-dialog"
                :data-state="isSent ? 'sent' : isSending ? 'sending' : isBound ? 'bound' : 'unbound'"
                :style="modalZIndexStyle"
                class="fixed start-1/2 top-1/2 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-5 text-start text-fb-foreground shadow-xl focus:outline-none sm:p-6 rtl:translate-x-1/2 motion-safe:transition-opacity motion-safe:duration-150"
                @open-auto-focus="handleOpenAutoFocus"
                @close-auto-focus="handleCloseAutoFocus"
            >
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0 flex-1 space-y-1.5">
                        <DialogTitle class="text-base font-semibold text-fb-foreground">
                            {{ props.title }}
                        </DialogTitle>
                        <DialogDescription class="text-sm text-fb-muted">
                            {{ resolvedDescription }}
                        </DialogDescription>
                    </div>
                    <DialogClose as-child>
                        <button
                            type="button"
                            aria-label="Close dialog"
                            class="inline-flex shrink-0 items-center justify-center rounded-[var(--radius-fb-input)] p-1.5 text-fb-muted fb-touch-target motion-safe:transition-colors hover:bg-fb-surface-muted hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        >
                            <svg
                                class="size-4"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                aria-hidden="true"
                            >
                                <path d="M18 6 6 18M6 6l12 12" stroke-linecap="round" />
                            </svg>
                        </button>
                    </DialogClose>
                </div>

                <span
                    data-slot="resume-later-status"
                    class="sr-only"
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                >
                    {{ statusAnnouncement }}
                </span>

                <div
                    v-if="isSent"
                    data-slot="resume-later-success"
                    class="mt-5 space-y-4"
                >
                    <div class="flex items-start gap-3 rounded-[var(--radius-fb-input)] border border-fb-success/40 bg-fb-success/10 p-4">
                        <svg
                            class="mt-0.5 size-5 shrink-0 text-fb-success"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            aria-hidden="true"
                        >
                            <circle cx="12" cy="12" r="9" />
                            <path
                                d="m8.5 12 2.5 2.5 4.5-5"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            />
                        </svg>
                        <div class="min-w-0 flex-1 space-y-1">
                            <h3
                                ref="successHeading"
                                tabindex="-1"
                                class="text-sm font-semibold text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            >
                                {{ props.successTitle }}
                            </h3>
                            <p v-if="props.maskedEmail" class="text-sm text-fb-muted">
                                A resume link was sent to
                                <span class="font-medium text-fb-foreground">{{ props.maskedEmail }}</span>.
                            </p>
                            <p v-if="formattedExpiresAt" class="text-xs text-fb-muted">
                                Link expires
                                <time :datetime="props.expiresAt ?? undefined" class="tabular-nums">{{ formattedExpiresAt }}</time>.
                            </p>
                        </div>
                    </div>

                    <div v-if="safeResumeUrl" class="text-sm">
                        <a
                            :href="safeResumeUrl"
                            class="inline-flex items-center py-1 font-medium text-fb-primary underline underline-offset-4 fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        >
                            Open resume link
                        </a>
                    </div>

                    <div class="flex justify-end">
                        <DialogClose as-child>
                            <button
                                type="button"
                                data-slot="resume-later-close"
                                :class="cn(buttonBase, ACTION_VARIANT_CLASSES.primary)"
                            >
                                {{ props.closeLabel }}
                            </button>
                        </DialogClose>
                    </div>
                </div>

                <form v-else class="mt-5 space-y-4" novalidate @submit.prevent="handleSubmit">
                    <div v-if="!isBound" class="space-y-1.5">
                        <label
                            :for="emailInputId"
                            class="block text-sm font-medium text-fb-foreground"
                        >
                            Email address
                        </label>
                        <input
                            :id="emailInputId"
                            ref="emailInput"
                            type="email"
                            name="resume_email"
                            autocomplete="email"
                            inputmode="email"
                            :value="email"
                            :readonly="isSending"
                            aria-required="true"
                            :aria-invalid="displayedError ? 'true' : undefined"
                            :aria-describedby="emailDescribedBy"
                            class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring aria-[invalid=true]:border-fb-danger aria-[invalid=true]:focus-visible:ring-fb-danger"
                            @input="handleEmailInput"
                        />
                    </div>

                    <div v-else class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted px-3.5 py-2.5 text-sm text-fb-foreground">
                        <p>
                            Send a new link to
                            <span class="font-medium">{{ props.maskedEmail }}</span>?
                        </p>
                        <button
                            type="button"
                            class="mt-1.5 inline-flex items-center py-1 text-xs font-medium text-fb-primary underline-offset-4 fb-touch-target hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            @click="handleUseDifferentEmail"
                        >
                            Use a different email
                        </button>
                    </div>

                    <p :id="privacyHintId" data-slot="resume-privacy-hint" class="text-xs text-fb-muted">
                        {{ props.privacyHint }}
                    </p>

                    <div v-if="props.askReminderConsent" class="flex items-center gap-2.5">
                        <input
                            :id="consentInputId"
                            v-model="reminderConsent"
                            type="checkbox"
                            name="reminder_consent"
                            :disabled="isSending"
                            class="size-4 shrink-0 rounded-[4px] border border-fb-border text-fb-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        />
                        <label
                            :for="consentInputId"
                            class="inline-flex items-center py-1 text-sm text-fb-foreground select-none fb-touch-target"
                        >
                            {{ props.consentLabel }}
                        </label>
                    </div>

                    <div
                        v-if="displayedError"
                        :id="emailErrorId"
                        role="alert"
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
                        <p class="min-w-0 flex-1">{{ displayedError }}</p>
                    </div>

                    <div class="flex flex-wrap items-center justify-end gap-2 pt-1">
                        <DialogClose as-child>
                            <button
                                type="button"
                                :class="cn(buttonBase, ACTION_VARIANT_CLASSES.outline)"
                            >
                                Cancel
                            </button>
                        </DialogClose>
                        <button
                            ref="submitButton"
                            type="submit"
                            :aria-disabled="isSending ? 'true' : undefined"
                            :aria-busy="isSending ? 'true' : undefined"
                            data-slot="resume-later-submit"
                            :class="cn(buttonBase, ACTION_VARIANT_CLASSES.primary)"
                        >
                            {{
                                isSending
                                    ? 'Sending…'
                                    : isBound
                                      ? props.boundSubmitLabel
                                      : props.submitLabel
                            }}
                        </button>
                    </div>
                </form>
            </DialogContent>
        </DialogPortal>
    </DialogRoot>
</template>

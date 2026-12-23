<script lang="ts">
import type {
    MaskedReasonMode,
    MaskedRemaskCause,
} from '../../../composables/useMaskedField';

export interface FormMaskedValueProps {
    /** Concrete field path (e.g. `tax_id` or `items.2.passport_no`). */
    path: string;
    /** Accessible label used in aria-labels, dialog title, and live announcements. */
    label: string;
    /** Server-masked display string (e.g. `•••• 6789`). */
    display?: string;
    /** Encrypted mask token issued by the server. */
    maskToken?: string | null;
    /** Same-origin POST endpoint for audited reveal. */
    revealEndpoint?: string | null;
    /** Context token attached via `X-Form-Context-Token`. */
    contextToken?: string | null;
    /** Optional locale attached via `X-Form-Locale`. */
    locale?: string | null;
    /** Whether the current viewer may reveal this field. */
    revealable?: boolean;
    /** Whether the underlying record currently has a non-empty value. */
    hasValue?: boolean;
    /** Whether a justification reason modal is required prior to revealing. */
    reasonRequired?: boolean;
    /** Reason collection mode (`'none'`, `'optional'`, or `'required'`). Overrides `reasonRequired` when set. */
    reasonMode?: MaskedReasonMode;
    /** Minimum trimmed character length for a required reason (default 10). */
    reasonMinLength?: number;
    /** Seconds before an active reveal is automatically re-masked (default 30). */
    remaskAfterSeconds?: number;
    /** Maximum number of "Keep visible" extensions per reveal (default 10, WCAG 2.2.1). */
    maxExtensions?: number;
    /** Re-mask when `document.visibilityState === 'hidden'` (default true). */
    remaskOnHidden?: boolean;
    /** Re-mask on Inertia navigation (default true). */
    remaskOnNavigation?: boolean;
    /** Enable Edit-mode "Change" / "Cancel change" controls (default false). */
    editable?: boolean;
    /** Show a Copy button while plaintext is revealed (default false). */
    copyable?: boolean;
    /** Optional override for screen-reader description while masked (never plaintext). */
    srDescription?: string | null;
    /** Placeholder shown when `hasValue` is false (default `—`). */
    emptyText?: string;
    /** Optional DOM id forwarded to the fallback edit `<input>`. */
    inputId?: string;
    /** Optional `aria-labelledby` ID referencing the non-`<label>` field label while not editing. */
    labelledBy?: string;
    /** Optional `aria-describedby` forwarded to the fallback edit `<input>`. */
    describedBy?: string;
    /** Optional `aria-invalid` forwarded to the fallback edit `<input>`. */
    invalid?: 'true' | undefined;
    /** Optional `aria-required` forwarded to the fallback edit `<input>`. */
    required?: 'true' | undefined;
    /** Increment to exit edit mode when parent resets the field back to a `MaskedValue`. */
    resetChangeSeq?: number;
    /** Injectable clock for deterministic testing. */
    now?: () => number;
}

const BULLET_CHARS_RE = /^[\u2022\u00B7*\s]+$/;
const LEADING_BULLETS_SUFFIX_RE = /^[\u2022\u00B7*\s]+([^\u2022\u00B7*\s]+)$/;
const PREFIX_TRAILING_BULLETS_RE = /^([^\u2022\u00B7*\s]+)[\u2022\u00B7*\s]+$/;
const EMAIL_MASK_RE = /^[^\s@]*[\u2022\u00B7*]+[^\s@]*@([^\s@]+)$/;

function formatSeconds(seconds: number): string {
    return seconds === 1 ? '1 second' : `${seconds} seconds`;
}

function buildMaskedSrDescription(
    display: string,
    hasValue: boolean,
    override: string | null | undefined,
): string {
    if (!hasValue) {
        return 'Empty value';
    }
    const custom = override?.trim();
    if (custom && custom.length > 0) {
        return custom;
    }
    const trimmed = display.trim();
    if (trimmed.length === 0 || BULLET_CHARS_RE.test(trimmed)) {
        return 'Hidden value';
    }
    const emailMatch = EMAIL_MASK_RE.exec(trimmed);
    const domain = emailMatch?.[1];
    if (domain) {
        return `Hidden email address at ${domain}`;
    }
    const suffixMatch = LEADING_BULLETS_SUFFIX_RE.exec(trimmed);
    const suffix = suffixMatch?.[1];
    if (suffix) {
        return `Hidden value ending in ${suffix}`;
    }
    const prefixMatch = PREFIX_TRAILING_BULLETS_RE.exec(trimmed);
    const prefix = prefixMatch?.[1];
    if (prefix) {
        return `Hidden value starting with ${prefix}`;
    }
    return 'Hidden value';
}
</script>

<script setup lang="ts">
import {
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
    onBeforeUnmount,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
    type InjectionKey,
} from 'vue';
import {
    DEFAULT_MAX_EXTENSIONS,
    DEFAULT_REASON_MIN_LENGTH,
    DEFAULT_REMASK_SECONDS,
    useMaskedField,
} from '../../../composables/useMaskedField';
import { cn } from '../../../engine/cn';

// Shared via Symbol.for() so nested dialogs stack above FormModal.vue without circular imports.
const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

const props = withDefaults(defineProps<FormMaskedValueProps>(), {
    display: '••••••••',
    maskToken: null,
    revealEndpoint: null,
    contextToken: null,
    locale: null,
    revealable: true,
    hasValue: true,
    reasonRequired: false,
    reasonMode: undefined,
    reasonMinLength: DEFAULT_REASON_MIN_LENGTH,
    remaskAfterSeconds: DEFAULT_REMASK_SECONDS,
    maxExtensions: DEFAULT_MAX_EXTENSIONS,
    remaskOnHidden: true,
    remaskOnNavigation: true,
    editable: false,
    copyable: false,
    srDescription: null,
    emptyText: '—',
    inputId: undefined,
    labelledBy: undefined,
    describedBy: undefined,
    invalid: undefined,
    required: undefined,
    resetChangeSeq: 0,
    now: undefined,
});

const emit = defineEmits<{
    revealed: [payload: { path: string; accessLogId: string | null }];
    remasked: [payload: { path: string; cause: MaskedRemaskCause }];
    change: [];
    cancelChange: [];
    editInput: [value: string];
}>();

const rootEl = useTemplateRef<HTMLElement>('rootEl');
const revealBtnRef = useTemplateRef<HTMLButtonElement>('revealBtnRef');
const hideBtnRef = useTemplateRef<HTMLButtonElement>('hideBtnRef');
const changeBtnRef = useTemplateRef<HTMLButtonElement>('changeBtnRef');
const reasonTextareaRef = useTemplateRef<HTMLTextAreaElement>('reasonTextareaRef');
const editContainerRef = useTemplateRef<HTMLElement>('editContainerRef');
const editInputRef = useTemplateRef<HTMLInputElement>('editInputRef');

const reasonDialogOpen = shallowRef(false);
const reasonInput = shallowRef('');
const reasonError = shallowRef<string | null>(null);
const announcement = shallowRef('');
const copied = shallowRef(false);
const draftValue = shallowRef('');

let copyTimerId: ReturnType<typeof setTimeout> | null = null;
let pendingReasonSubmit = false;
let shouldRestoreRevealFocus = false;

const idBase = useId();
const reasonInputId = `${idBase}-reason`;
const reasonHintId = `${idBase}-reason-hint`;
const reasonErrorId = `${idBase}-reason-error`;

const parentModalDepth = getCurrentInstance() ? inject(FORM_MODAL_DEPTH_KEY, 0) : 0;
const modalZIndexStyle = { zIndex: 50 + parentModalDepth * 10 };

function clearCopyTimer(): void {
    if (copyTimerId !== null) {
        clearTimeout(copyTimerId);
        copyTimerId = null;
    }
    copied.value = false;
}

const effectiveReasonMode = computed<MaskedReasonMode>(() =>
    props.reasonMode ?? (props.reasonRequired ? 'required' : 'none'),
);
const isReasonRequired = computed<boolean>(() => effectiveReasonMode.value === 'required');
const showsReasonDialog = computed<boolean>(() => effectiveReasonMode.value !== 'none');

const masked = useMaskedField(() => props.path, {
    revealEndpoint: () => props.revealEndpoint,
    maskToken: () => props.maskToken,
    display: () => props.display,
    contextToken: () => props.contextToken,
    locale: () => props.locale,
    revealable: () => props.revealable,
    hasValue: () => props.hasValue,
    reasonRequired: () => isReasonRequired.value,
    reasonMode: () => effectiveReasonMode.value,
    reasonMinLength: () => props.reasonMinLength,
    remaskAfterSeconds: () => props.remaskAfterSeconds,
    maxExtensions: () => props.maxExtensions,
    remaskOnHidden: () => props.remaskOnHidden,
    remaskOnNavigation: () => props.remaskOnNavigation,
    now: props.now,
    onRevealed: ({ path, accessLogId, remaskAfterSeconds }) => {
        announcement.value = `${props.label} revealed. It will be hidden again in ${formatSeconds(remaskAfterSeconds)}.`;
        emit('revealed', { path, accessLogId });
    },
    onTenSecondsRemaining: () => {
        announcement.value = `${props.label} will be hidden again in 10 seconds.`;
    },
    onRemasked: ({ path, cause }) => {
        clearCopyTimer();
        announcement.value = `${props.label} hidden again.`;
        emit('remasked', { path, cause });
    },
});

const maskedDisplayText = computed<string>(() => {
    if (!props.hasValue) {
        return props.emptyText;
    }
    const text = masked.display.value.trim();
    return text.length > 0 ? text : '••••••••';
});

const srDescriptionText = computed<string>(() =>
    buildMaskedSrDescription(masked.display.value, props.hasValue, props.srDescription),
);

const isRequesting = computed<boolean>(() => masked.state.value === 'requesting');
const isRevealed = computed<boolean>(() => masked.state.value === 'revealed');

const showRevealButton = computed<boolean>(
    () =>
        props.revealable &&
        props.hasValue &&
        !isRevealed.value &&
        !masked.changing.value,
);

const minReasonLength = computed<number>(() =>
    Number.isFinite(props.reasonMinLength) && props.reasonMinLength >= 0
        ? Math.floor(props.reasonMinLength)
        : DEFAULT_REASON_MIN_LENGTH,
);

const reasonDescriptionText = computed<string>(() =>
    isReasonRequired.value
        ? 'Enter a reason to view this protected value. Your reason is recorded in the audit log.'
        : 'Optionally enter a reason to view this protected value. If provided, your reason is recorded in the audit log.',
);

const reasonLabelText = computed<string>(() =>
    isReasonRequired.value ? 'Reason' : 'Reason (optional)',
);

const reasonPlaceholderText = computed<string>(() =>
    isReasonRequired.value
        ? 'Describe why you need to view this value'
        : 'Describe why you need to view this value (optional)',
);

const reasonHintText = computed<string>(() =>
    isReasonRequired.value
        ? `Minimum ${minReasonLength.value} ${minReasonLength.value === 1 ? 'character' : 'characters'}. Your reason is recorded.`
        : 'Optional. If provided, your reason is recorded in the audit log.',
);

const reasonDescribedBy = computed<string>(() =>
    reasonError.value ? `${reasonHintId} ${reasonErrorId}` : reasonHintId,
);

const extendAriaLabel = computed<string>(() => {
    if (!masked.canExtend.value) {
        return `Keep visible: ${props.label} (extension limit reached)`;
    }
    const remaining = masked.maxExtensions.value - masked.extensionsUsed.value;
    return `Keep visible: ${props.label} (${remaining} ${remaining === 1 ? 'extension' : 'extensions'} remaining)`;
});

const copyAriaLabel = computed<string>(() =>
    copied.value ? `Copied: ${props.label}` : `Copy ${props.label}`,
);

const editInputAriaLabel = computed<string>(() => `New value for ${props.label}`);

function isFocusLost(): boolean {
    if (typeof document === 'undefined') {
        return false;
    }
    const active = document.activeElement;
    return !active || active === document.body || active === document.documentElement;
}

function focusRevealButton(): void {
    revealBtnRef.value?.focus();
}

watch(masked.state, (next, prev) => {
    if (prev === 'revealed' && next === 'masked') {
        const active = typeof document !== 'undefined' ? document.activeElement : null;
        const focusedInside =
            active instanceof Node && Boolean(rootEl.value?.contains(active));
        if (focusedInside || shouldRestoreRevealFocus || isFocusLost()) {
            shouldRestoreRevealFocus = false;
            void nextTick(focusRevealButton);
        }
    }
});

watch(
    () => props.resetChangeSeq,
    () => {
        if (masked.changing.value) {
            draftValue.value = '';
            masked.cancelChange();
        }
    },
);

watch(
    () => [props.path, props.maskToken],
    () => {
        clearCopyTimer();
        announcement.value = '';
        reasonDialogOpen.value = false;
        reasonInput.value = '';
        reasonError.value = null;
        draftValue.value = '';
        pendingReasonSubmit = false;
        shouldRestoreRevealFocus = false;
    },
);

async function runReveal(reason?: string): Promise<void> {
    await masked.reveal(reason);
    if (masked.state.value === 'revealed') {
        await nextTick();
        hideBtnRef.value?.focus();
    } else if (masked.state.value === 'error' && pendingReasonSubmit) {
        await nextTick();
        focusRevealButton();
    }
    pendingReasonSubmit = false;
}

function handleRevealClick(): void {
    if (isRequesting.value || !props.revealable || !props.hasValue) {
        return;
    }
    masked.clearError();
    if (showsReasonDialog.value) {
        reasonInput.value = '';
        reasonError.value = null;
        pendingReasonSubmit = false;
        reasonDialogOpen.value = true;
        return;
    }
    void runReveal();
}

function handleDialogOpenChange(nextOpen: boolean): void {
    reasonDialogOpen.value = nextOpen;
    if (!nextOpen) {
        reasonError.value = null;
        if (!pendingReasonSubmit) {
            reasonInput.value = '';
        }
    }
}

function handleDialogOpenAutoFocus(event: Event): void {
    event.preventDefault();
    void nextTick(() => {
        reasonTextareaRef.value?.focus();
    });
}

function handleDialogCloseAutoFocus(event: Event): void {
    event.preventDefault();
    if (pendingReasonSubmit) {
        return;
    }
    void nextTick(focusRevealButton);
}

function handleReasonCancel(): void {
    pendingReasonSubmit = false;
    reasonInput.value = '';
    reasonError.value = null;
    reasonDialogOpen.value = false;
    void nextTick(focusRevealButton);
}

function handleReasonSubmit(): void {
    const trimmed = reasonInput.value.trim();
    if (isReasonRequired.value) {
        if (trimmed.length === 0) {
            reasonError.value = 'Please provide a reason before revealing this value.';
            reasonTextareaRef.value?.focus();
            return;
        }
        if (trimmed.length < minReasonLength.value) {
            reasonError.value = `Please enter at least ${minReasonLength.value} characters.`;
            reasonTextareaRef.value?.focus();
            return;
        }
    }

    pendingReasonSubmit = true;
    reasonError.value = null;
    reasonInput.value = '';
    reasonDialogOpen.value = false;
    void runReveal(trimmed.length > 0 ? trimmed : undefined);
}

function handleExtend(): void {
    if (!masked.canExtend.value) {
        return;
    }
    masked.extend();
}

function handleHide(): void {
    shouldRestoreRevealFocus = true;
    masked.hide('manual');
}

async function handleCopy(): Promise<void> {
    const text = masked.revealed.value;
    if (text === null || text.length === 0) {
        return;
    }
    let succeeded = false;
    try {
        if (typeof navigator !== 'undefined' && typeof navigator.clipboard?.writeText === 'function') {
            await navigator.clipboard.writeText(text);
            succeeded = true;
        }
    } catch {
        succeeded = false;
    }
    if (!succeeded) {
        copied.value = false;
        return;
    }
    clearCopyTimer();
    copied.value = true;
    copyTimerId = setTimeout(() => {
        copied.value = false;
        copyTimerId = null;
    }, 2000);
}

function handleStartChange(): void {
    clearCopyTimer();
    draftValue.value = '';
    masked.startChange();
    emit('change');
    void nextTick(() => {
        if (editInputRef.value) {
            editInputRef.value.focus();
            return;
        }
        const firstInput = editContainerRef.value?.querySelector<HTMLElement>(
            'input, textarea, select, [tabindex]:not([tabindex="-1"])',
        );
        firstInput?.focus();
    });
}

function handleCancelChange(): void {
    draftValue.value = '';
    masked.cancelChange();
    emit('cancelChange');
    void nextTick(() => {
        changeBtnRef.value?.focus();
    });
}

function handleDraftInput(event: Event): void {
    const target = event.target as HTMLInputElement | null;
    const value = target ? target.value : '';
    draftValue.value = value;
    emit('editInput', value);
}

onBeforeUnmount(() => {
    clearCopyTimer();
});
</script>

<template>
    <div
        ref="rootEl"
        data-slot="masked-value"
        :data-state="masked.state.value"
        :data-form-field="props.path"
        :role="props.labelledBy && !masked.changing.value ? 'group' : undefined"
        :aria-labelledby="props.labelledBy && !masked.changing.value ? props.labelledBy : undefined"
        class="flex min-w-0 max-w-full flex-col gap-1.5 text-start"
    >
        <!-- Persistent polite live region: announces ONLY reveal, 10s warning, and re-mask. -->
        <span
            data-slot="masked-status"
            role="status"
            aria-live="polite"
            aria-atomic="true"
            class="sr-only"
        >{{ announcement }}</span>

        <!-- Edit mode replacement: never prefills revealed plaintext. -->
        <div
            v-if="props.editable && masked.changing.value"
            ref="editContainerRef"
            data-slot="masked-editor"
            class="flex min-w-0 max-w-full flex-wrap items-center gap-2"
        >
            <div class="min-w-0 flex-1 basis-40">
                <slot name="editor" :cancel="handleCancelChange">
                    <input
                        :id="props.inputId"
                        ref="editInputRef"
                        data-slot="masked-edit-input"
                        type="text"
                        :value="draftValue"
                        :aria-label="props.inputId ? undefined : editInputAriaLabel"
                        :aria-describedby="props.describedBy"
                        :aria-invalid="props.invalid"
                        :aria-required="props.required"
                        autocomplete="off"
                        class="w-full min-w-0 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm text-fb-foreground placeholder:text-fb-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        @input="handleDraftInput"
                    />
                </slot>
            </div>
            <button
                type="button"
                data-slot="masked-cancel-change"
                class="fb-touch-target inline-flex cursor-pointer items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1 text-xs font-medium text-fb-foreground motion-safe:transition-colors hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                @click="handleCancelChange"
            >
                Cancel change
            </button>
        </div>

        <!-- Masked or revealed display row -->
        <div
            v-else
            class="flex min-w-0 max-w-full flex-wrap items-center gap-2"
        >
            <!-- Revealed state -->
            <template v-if="isRevealed">
                <output
                    v-if="masked.revealed.value !== null"
                    data-slot="masked-revealed"
                    class="min-w-0 break-all font-mono text-sm text-fb-foreground"
                >{{ masked.revealed.value }}</output>

                <a
                    v-if="masked.revealedFile.value"
                    data-slot="masked-file-link"
                    :href="masked.revealedFile.value.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1 text-xs font-medium text-fb-primary underline-offset-4 hover:bg-fb-surface-muted hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                >
                    Open file<span class="sr-only"> for {{ props.label }} (opens in a new tab)</span>
                </a>

                <span
                    data-slot="masked-countdown"
                    aria-hidden="true"
                    class="shrink-0 tabular-nums text-xs text-fb-muted"
                >{{ masked.secondsLeft.value }}s</span>

                <div class="flex max-w-full flex-wrap items-center gap-1.5">
                    <button
                        v-if="props.copyable && masked.revealed.value !== null"
                        type="button"
                        data-slot="masked-copy"
                        :aria-label="copyAriaLabel"
                        class="fb-touch-target inline-flex cursor-pointer items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1 text-xs font-medium text-fb-foreground motion-safe:transition-colors hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        @click="handleCopy"
                    >
                        {{ copied ? 'Copied' : 'Copy' }}
                    </button>

                    <button
                        type="button"
                        data-slot="masked-extend"
                        :aria-disabled="!masked.canExtend.value ? 'true' : undefined"
                        :aria-label="extendAriaLabel"
                        class="fb-touch-target inline-flex cursor-pointer items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1 text-xs font-medium text-fb-foreground motion-safe:transition-colors hover:bg-fb-surface-muted aria-disabled:cursor-not-allowed aria-disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        @click="handleExtend"
                    >
                        Keep visible
                    </button>

                    <button
                        ref="hideBtnRef"
                        type="button"
                        data-slot="masked-hide"
                        :aria-label="`Hide now: ${props.label}`"
                        class="fb-touch-target inline-flex cursor-pointer items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1 text-xs font-medium text-fb-foreground motion-safe:transition-colors hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        @click="handleHide"
                    >
                        Hide now
                    </button>

                    <button
                        v-if="props.editable"
                        ref="changeBtnRef"
                        type="button"
                        data-slot="masked-change"
                        :aria-label="`Change ${props.label}`"
                        class="fb-touch-target inline-flex cursor-pointer items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1 text-xs font-medium text-fb-foreground motion-safe:transition-colors hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        @click="handleStartChange"
                    >
                        Change
                    </button>
                </div>
            </template>

            <!-- Masked / Requesting / Error state (zero plaintext in DOM) -->
            <template v-else>
                <span data-slot="masked-display" class="min-w-0 break-words text-sm text-fb-foreground">
                    <span
                        v-if="props.hasValue"
                        aria-hidden="true"
                        class="select-none font-mono tracking-wider"
                    >{{ maskedDisplayText }}</span>
                    <span v-else aria-hidden="true" class="text-fb-muted">{{ maskedDisplayText }}</span>
                    <span class="sr-only">{{ srDescriptionText }}</span>
                </span>

                <div class="flex max-w-full flex-wrap items-center gap-1.5">
                    <button
                        v-if="showRevealButton"
                        ref="revealBtnRef"
                        type="button"
                        data-slot="masked-reveal"
                        :aria-label="isRequesting ? `Revealing ${props.label}` : `Reveal ${props.label}`"
                        :aria-disabled="isRequesting ? 'true' : undefined"
                        :aria-busy="isRequesting ? 'true' : undefined"
                        class="fb-touch-target inline-flex cursor-pointer items-center justify-center gap-1.5 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1 text-xs font-medium text-fb-foreground motion-safe:transition-colors hover:bg-fb-surface-muted aria-disabled:cursor-not-allowed aria-disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        @click="handleRevealClick"
                    >
                        <svg
                            v-if="isRequesting"
                            aria-hidden="true"
                            class="size-3.5 shrink-0 text-fb-primary motion-safe:animate-spin"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                        >
                            <path d="M21 12a9 9 0 1 1-6.219-8.56" />
                        </svg>
                        <span>{{ isRequesting ? 'Revealing…' : 'Reveal' }}</span>
                    </button>

                    <button
                        v-if="props.editable"
                        ref="changeBtnRef"
                        type="button"
                        data-slot="masked-change"
                        :aria-label="`Change ${props.label}`"
                        class="fb-touch-target inline-flex cursor-pointer items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1 text-xs font-medium text-fb-foreground motion-safe:transition-colors hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        @click="handleStartChange"
                    >
                        Change
                    </button>
                </div>
            </template>
        </div>

        <!-- Inline error feedback (fail-closed, never renders HTML) -->
        <p
            v-if="masked.error.value && !masked.changing.value"
            data-slot="masked-error"
            role="alert"
            class="flex items-start gap-1.5 rounded-[var(--radius-fb-input)] border border-fb-danger/80 bg-fb-danger/10 px-2.5 py-1.5 text-xs text-fb-foreground"
        >
            <svg
                aria-hidden="true"
                class="mt-0.5 size-3.5 shrink-0 text-fb-danger"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
            >
                <circle cx="12" cy="12" r="9" />
                <path d="M12 8v4" />
                <path d="M12 16h.01" />
            </svg>
            <span class="min-w-0 break-words">{{ masked.error.value.message }}</span>
        </p>

        <!-- Reka UI Dialog for required justification reason -->
        <DialogRoot :open="reasonDialogOpen" @update:open="handleDialogOpenChange">
            <DialogPortal>
                <DialogOverlay
                    :style="modalZIndexStyle"
                    class="fixed inset-0 bg-black/50 backdrop-blur-[1px] motion-safe:transition-opacity"
                />
                <DialogContent
                    data-slot="masked-reason"
                    :data-state="reasonDialogOpen ? 'open' : 'closed'"
                    :style="modalZIndexStyle"
                    class="fixed start-1/2 top-1/2 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-start text-fb-foreground shadow-xl focus:outline-none rtl:translate-x-1/2"
                    @open-auto-focus="handleDialogOpenAutoFocus"
                    @close-auto-focus="handleDialogCloseAutoFocus"
                >
                    <form class="space-y-4" novalidate @submit.prevent="handleReasonSubmit">
                        <div class="space-y-1.5">
                            <DialogTitle class="text-base font-semibold text-fb-foreground">
                                Reveal {{ props.label }}
                            </DialogTitle>
                            <DialogDescription class="text-sm text-fb-muted">
                                {{ reasonDescriptionText }}
                            </DialogDescription>
                        </div>

                        <div class="space-y-1.5">
                            <label
                                :for="reasonInputId"
                                class="block text-sm font-medium text-fb-foreground"
                            >
                                {{ reasonLabelText }}
                            </label>
                            <textarea
                                :id="reasonInputId"
                                ref="reasonTextareaRef"
                                v-model="reasonInput"
                                rows="3"
                                :aria-describedby="reasonDescribedBy"
                                :aria-invalid="reasonError ? 'true' : undefined"
                                class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm text-fb-foreground placeholder:text-fb-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                :placeholder="reasonPlaceholderText"
                            />
                            <p :id="reasonHintId" class="text-xs text-fb-muted">
                                {{ reasonHintText }}
                            </p>
                            <p
                                v-if="reasonError"
                                :id="reasonErrorId"
                                role="alert"
                                class="rounded-[var(--radius-fb-input)] border border-fb-danger/80 bg-fb-danger/10 px-2.5 py-1.5 text-xs text-fb-foreground"
                            >
                                {{ reasonError }}
                            </p>
                        </div>

                        <div class="flex flex-wrap justify-end gap-2">
                            <button
                                type="button"
                                data-slot="masked-reason-cancel"
                                class="fb-touch-target inline-flex cursor-pointer items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-4 py-2 text-sm font-medium text-fb-foreground motion-safe:transition-colors hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                @click="handleReasonCancel"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                data-slot="masked-reason-submit"
                                :class="
                                    cn(
                                        'fb-touch-target inline-flex cursor-pointer items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2',
                                        'bg-fb-primary text-fb-primary-foreground hover:opacity-90',
                                    )
                                "
                            >
                                Reveal value
                            </button>
                        </div>
                    </form>
                </DialogContent>
            </DialogPortal>
        </DialogRoot>
    </div>
</template>

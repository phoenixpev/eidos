<script lang="ts">
import { defineAsyncComponent } from 'vue';
import type { ResolvedErrorAction } from '../../../engine/http';

export interface VisibleErrorItem {
    message: string;
    action: ResolvedErrorAction | null;
}

const AsyncFormFieldVerification = defineAsyncComponent(
    () => import('./FormFieldVerification.vue'),
);
const AsyncFormMaskedValue = defineAsyncComponent(
    () => import('./FormMaskedValue.vue'),
);
</script>

<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
    TooltipContent,
    TooltipPortal,
    TooltipProvider,
    TooltipRoot,
    TooltipTrigger,
} from 'reka-ui';
import {
    computed,
    inject,
    nextTick,
    onBeforeUnmount,
    shallowRef,
    useSlots,
    useTemplateRef,
    watch,
    type InjectionKey,
} from 'vue';
import {
    useFormBuilderRegistry,
    useInTableRepeaterCell,
    useOptionalFormRuntime,
    useRepeaterRow,
} from '../../../composables/context';
import { useLookup } from '../../../composables/useLookup';
import { isMaskedValue, type MaskedValue } from '../../../composables/useMaskedField';
import { cn } from '../../../engine/cn';
import { resolveSafeErrorAction } from '../../../engine/http';
import {
    buildFieldCountId,
    buildFieldErrorId,
    buildFieldFeedbackId,
    buildFieldHintId,
    buildFieldWarningId,
} from '../../../engine/id';
import { resolveFieldModelPath } from '../../../engine/path';
import {
    DENSITY_CLASSES,
    LABEL_POSITION_CLASSES,
    THEME_PRESET_CLASSES,
} from '../../../engine/theme';
import { DATA_SLOT } from '../../../registry/constants';
import type {
    ActionableErrorPayload,
    ErrorDisplayConfig,
    ErrorPlacement,
    FieldRemaskedEventPayload,
    FieldRevealedEventPayload,
    FieldSchema,
    FormBuilderEvents,
    FormBuilderRuntime,
    LabelPosition,
    ReviewCommentStatus,
} from '../../../types';
import FieldReviewBadge from './FieldReviewBadge.vue';

interface ViewMaskedEventBridge {
    onRevealed: (payload: FieldRevealedEventPayload) => void;
    onRemasked: (payload: FieldRemaskedEventPayload) => void;
}

const VIEW_MASKED_EVENTS_KEY: InjectionKey<ViewMaskedEventBridge> = Symbol.for(
    'eidos:form-builder:view-masked-events',
);

const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

const props = withDefaults(
    defineProps<{
        field: FieldSchema;
        id: string;
        errors?: string[];
        warnings?: string[];
        positive?: string | null;
        info?: string | null;
        actionableErrors?: ActionableErrorPayload[];
        disabled?: boolean;
        readonly?: boolean;
        required?: boolean;
        loading?: boolean;
        inlineLabel?: boolean;
        useFieldset?: boolean;
        hideChrome?: boolean;
        characterCount?: number | null;
        maxLength?: number | null;
        showCharacterCount?: boolean;
        copyValue?: string | number | null;
        label?: string;
        hint?: string | null;
        tooltip?: string | null;
        prefix?: string | null;
        suffix?: string | null;
        icon?: string | null;
        labelPosition?: LabelPosition;
        errorDisplay?: ErrorDisplayConfig;
    }>(),
    {
        errors: () => [],
        warnings: undefined,
        positive: undefined,
        info: undefined,
        actionableErrors: undefined,
        disabled: false,
        readonly: false,
        required: false,
        loading: false,
        inlineLabel: false,
        useFieldset: false,
        hideChrome: false,
        characterCount: null,
        maxLength: null,
        showCharacterCount: false,
        copyValue: undefined,
        label: undefined,
        hint: undefined,
        tooltip: undefined,
        prefix: undefined,
        suffix: undefined,
        icon: undefined,
        labelPosition: undefined,
        errorDisplay: undefined,
    },
);

const slots = useSlots();
defineSlots<{
    label?: (props: { id: string; labelId: string; label: string; required: boolean }) => unknown;
    default?: (props: {
        id: string;
        describedBy: string | undefined;
        invalid: 'true' | undefined;
        required: 'true' | undefined;
        inputClasses: string;
        inChrome: boolean;
        hasWarning: boolean;
    }) => unknown;
    error?: (props: {
        errors: string[];
        errorId: string;
        placement: ErrorPlacement;
        actionableErrors: VisibleErrorItem[];
    }) => unknown;
}>();
const runtime = useOptionalFormRuntime();
const registry = useFormBuilderRegistry();
const rowScope = useRepeaterRow();
const modalDepth = inject(FORM_MODAL_DEPTH_KEY, 0);
const viewMaskedEvents = inject(VIEW_MASKED_EVENTS_KEY, null);
const tooltipContentStyle = computed(() => ({ zIndex: 48 + Math.max(0, modalDepth - 1) * 10 }));

const emit = defineEmits<{
    'field-revealed': [payload: FieldRevealedEventPayload];
    'field-remasked': [payload: FieldRemaskedEventPayload];
}>();

const wrapperEl = useTemplateRef<HTMLElement>('wrapperEl');
const concretePath = computed(() => resolveFieldModelPath(props.field.path, rowScope.value));

const maskedConfig = computed(() => props.field.masked ?? null);
const currentRawFieldValue = computed<unknown>(() =>
    runtime && typeof runtime.getValue === 'function'
        ? runtime.getValue(concretePath.value)
        : null,
);
const maskedValuePayload = computed<MaskedValue | null>(() =>
    isMaskedValue(currentRawFieldValue.value) ? currentRawFieldValue.value : null,
);
const preservedMaskedPayload = shallowRef<MaskedValue | null>(null);
const isMaskedEditing = shallowRef(false);
const maskedResetSeq = shallowRef(0);
const labelId = computed(() => `${props.id}-label`);

watch(
    concretePath,
    () => {
        preservedMaskedPayload.value = maskedValuePayload.value;
        isMaskedEditing.value = false;
    },
    { immediate: true },
);

watch(maskedValuePayload, (next, prev) => {
    if (next) {
        preservedMaskedPayload.value = next;
        if (!prev && isMaskedEditing.value) {
            isMaskedEditing.value = false;
            maskedResetSeq.value += 1;
        }
    }
});

const isMaskedDisplayActive = computed<boolean>(() =>
    Boolean(
        maskedValuePayload.value ||
            preservedMaskedPayload.value ||
            (!rowScope.value && maskedConfig.value),
    ),
);
const effectiveHasValue = computed<boolean>(
    () =>
        maskedValuePayload.value !== null ||
        preservedMaskedPayload.value !== null ||
        (!rowScope.value && (maskedConfig.value?.hasValue ?? false)),
);
const resolvedMaskToken = computed<string | null>(
    () =>
        preservedMaskedPayload.value?.maskToken ??
        maskedValuePayload.value?.maskToken ??
        maskedConfig.value?.maskToken ??
        null,
);
const resolvedMaskedDisplay = computed<string>(
    () =>
        preservedMaskedPayload.value?.display ??
        maskedValuePayload.value?.display ??
        maskedConfig.value?.display ??
        '••••••••',
);
const resolvedRevealEndpoint = computed<string | null>(() => {
    const fromMasked = maskedConfig.value?.revealEndpoint;
    if (typeof fromMasked === 'string' && fromMasked.length > 0) {
        return fromMasked;
    }
    const template = maskedConfig.value?.revealEndpointTemplate;
    if (typeof template === 'string' && template.length > 0) {
        const encodedPath = encodeURIComponent(concretePath.value);
        return template
            .replace(/__FIELD_PATH__/g, encodedPath)
            .replace(/\{path\}/g, encodedPath);
    }
    const fromProps = props.field.props?.revealEndpoint;
    return typeof fromProps === 'string' && fromProps.length > 0 ? fromProps : null;
});
const resolvedReasonRequired = computed<boolean>(() =>
    maskedConfig.value?.reasonMode
        ? maskedConfig.value.reasonMode === 'required'
        : (maskedConfig.value?.reasonRequired ?? false),
);
const isEditableMasked = computed<boolean>(
    () => !props.readonly && !props.disabled && runtime?.schema?.value?.mode !== 'view',
);

function handleFieldRevealed(payload: FieldRevealedEventPayload): void {
    emit('field-revealed', payload);
    viewMaskedEvents?.onRevealed(payload);
    if (runtime && typeof runtime.emitEvent === 'function') {
        runtime.emitEvent('field-revealed', payload);
    }
}

function handleFieldRemasked(payload: FieldRemaskedEventPayload): void {
    emit('field-remasked', payload);
    viewMaskedEvents?.onRemasked(payload);
    if (runtime && typeof runtime.emitEvent === 'function') {
        runtime.emitEvent('field-remasked', payload);
    }
}

function handleMaskedEditInput(value: string): void {
    if (runtime && typeof runtime.setValue === 'function') {
        runtime.setValue(concretePath.value, value, props.field);
    }
}

function handleMaskedCancelChange(): void {
    isMaskedEditing.value = false;
    if (runtime && typeof runtime.setValue === 'function') {
        runtime.setValue(
            concretePath.value,
            preservedMaskedPayload.value ? { ...preservedMaskedPayload.value } : null,
            props.field,
            { source: 'system' },
        );
    }
}

const showFieldVerification = computed<boolean>(
    () =>
        Boolean(props.field.verification) &&
        !props.readonly &&
        runtime?.schema?.value?.mode !== 'view' &&
        !isMaskedDisplayActive.value,
);
const verificationFieldValue = computed<string>(() => {
    if (runtime && typeof runtime.getValue === 'function') {
        const raw = runtime.getValue(concretePath.value);
        return raw === null || raw === undefined ? '' : String(raw);
    }
    return props.copyValue === null || props.copyValue === undefined
        ? ''
        : String(props.copyValue);
});
const verificationGetBotPayload = computed(() => {
    const bot = runtime?.botDetection;
    if (!bot || !bot.enabled.value) {
        return undefined;
    }
    return (endpoint: 'otp_send') => bot.getPayload(endpoint);
});

function handleVerificationTokenChange(payload: { fieldPath: string; token: string | null }): void {
    if (runtime && typeof runtime.setVerificationToken === 'function') {
        runtime.setVerificationToken(payload.fieldPath, payload.token);
    }
}

const reviewsEnabled = computed<boolean>(
    () => runtime?.schema.value.reviews?.enabled === true,
);
const canReviewField = computed<boolean>(
    () => reviewsEnabled.value && runtime?.schema.value.reviews?.canReview === true,
);
const fieldReviewComments = computed(() =>
    reviewsEnabled.value && runtime
        ? (runtime.getFieldReviews?.(concretePath.value) ?? [])
        : [],
);
const isFieldReviewLocked = computed<boolean>(() =>
    reviewsEnabled.value && runtime
        ? (runtime.isFieldLocked?.(concretePath.value) ?? false)
        : false,
);
const inTableRepeaterCell = useInTableRepeaterCell();
const showReviewBadge = computed<boolean>(
    () =>
        reviewsEnabled.value &&
        !inTableRepeaterCell.value &&
        (isFieldReviewLocked.value ||
            fieldReviewComments.value.length > 0 ||
            canReviewField.value),
);

const DEFAULT_REVIEW_STATUS_BODIES: Record<ReviewCommentStatus, string> = {
    comment: 'Review comment',
    approved: 'Approved',
    changes_requested: 'Changes requested',
    resolved: 'Resolved',
};

async function handleReviewAddComment(payload: {
    fieldPath: string;
    body: string;
    status: ReviewCommentStatus;
}): Promise<boolean> {
    if (!runtime?.submitReviewComment) {
        return false;
    }
    const item = await runtime.submitReviewComment(
        payload.fieldPath,
        payload.body,
        payload.status,
    );
    return item !== null;
}

async function handleReviewUpdateStatus(payload: {
    fieldPath: string;
    commentId: string | null;
    status: ReviewCommentStatus;
    body?: string;
}): Promise<boolean> {
    if (payload.commentId !== null) {
        if (!runtime?.updateReviewStatus) {
            return false;
        }
        const item = await runtime.updateReviewStatus(payload.commentId, payload.status);
        return item !== null;
    }
    if (!runtime?.submitReviewComment) {
        return false;
    }
    const body = payload.body?.trim() || DEFAULT_REVIEW_STATUS_BODIES[payload.status];
    const item = await runtime.submitReviewComment(payload.fieldPath, body, payload.status);
    return item !== null;
}

const lookupConfig = computed(() => props.field.lookup ?? null);
const hasLookup = computed(() => Boolean(runtime && lookupConfig.value));
const lookupFallbackAnnouncement = shallowRef<string | null>(null);

function createLookupRuntime(baseRuntime: FormBuilderRuntime): FormBuilderRuntime {
    function emitLookupEvent<K extends keyof FormBuilderEvents>(
        event: K,
        ...args: FormBuilderEvents[K]
    ): void {
        if (event === 'lookup-completed') {
            const candidate: unknown = args[0];
            if (
                typeof candidate === 'object' &&
                candidate !== null &&
                'found' in candidate &&
                'appliedFields' in candidate &&
                'message' in candidate
            ) {
                const hasMessage =
                    typeof candidate.message === 'string' && candidate.message.trim().length > 0;
                lookupFallbackAnnouncement.value =
                    candidate.found === true &&
                    Array.isArray(candidate.appliedFields) &&
                    candidate.appliedFields.length > 0 &&
                    !hasMessage
                        ? 'Record found and fields updated.'
                        : null;
            } else {
                lookupFallbackAnnouncement.value = null;
            }
        }
        baseRuntime.emitEvent(event, ...args);
    }

    return {
        ...baseRuntime,
        emitEvent: emitLookupEvent,
    };
}

const lookupCtrl = runtime
    ? useLookup({
          path: () => concretePath.value,
          lookup: () => props.field.lookup,
          rowScope: () => rowScope.value,
          visible: () => true,
          disabled: () => props.disabled,
          readonly: () => props.readonly,
          runtime: createLookupRuntime(runtime),
      })
    : null;

if (lookupCtrl) {
    watch([() => lookupCtrl.loading.value, hasLookup], ([isLoading, enabled]) => {
        if (isLoading || !enabled) {
            lookupFallbackAnnouncement.value = null;
        }
    });
}

const lookupButtonLabel = computed<string>(() => {
    const raw = lookupConfig.value?.buttonLabel;
    return raw && raw.trim().length > 0 ? raw : 'Lookup';
});

const lookupFieldValue = computed(() => {
    if (!runtime || !lookupConfig.value) {
        return null;
    }
    return runtime.getValue(concretePath.value);
});

watch(lookupFieldValue, (nextValue, prevValue) => {
    if (!lookupCtrl || lookupConfig.value?.trigger !== 'debounced_change') {
        return;
    }
    if (nextValue === prevValue) {
        return;
    }
    lookupCtrl.onValueChangeLookup(nextValue);
});

const lookupFeedbackText = computed<string | null>(() => {
    if (!lookupCtrl) {
        return null;
    }
    if (lookupCtrl.error.value) {
        return lookupCtrl.error.value;
    }
    if (lookupCtrl.statusMessage.value) {
        return lookupCtrl.statusMessage.value;
    }
    if (lookupCtrl.notFound.value) {
        return 'No matching record found.';
    }
    return null;
});

const lookupLiveAnnouncement = computed<string>(() => {
    if (!lookupCtrl || lookupCtrl.loading.value) {
        return '';
    }
    if (lookupCtrl.error.value) {
        return lookupCtrl.error.value;
    }
    if (lookupCtrl.statusMessage.value && lookupCtrl.statusMessage.value.trim().length > 0) {
        return lookupCtrl.statusMessage.value;
    }
    if (lookupCtrl.notFound.value) {
        return 'No matching record found.';
    }
    return lookupFallbackAnnouncement.value ?? '';
});

function handleLookupClick(): void {
    if (!lookupCtrl || props.disabled || props.readonly || lookupCtrl.loading.value) {
        return;
    }
    void lookupCtrl.triggerLookup();
}

function handleControlFocusOut(event: FocusEvent): void {
    if (!lookupCtrl || lookupConfig.value?.trigger !== 'on_blur') {
        return;
    }
    const nextFocused = event.relatedTarget as Node | null;
    const currentTarget = event.currentTarget as HTMLElement | null;
    if (nextFocused && currentTarget?.contains(nextFocused)) {
        return;
    }
    lookupCtrl.onBlurLookup();
}

const hasResetAction = computed<boolean>(() =>
    Boolean(runtime && props.field.defaultFrom?.showResetAction === true),
);

const showResetToDefault = computed<boolean>(() => {
    if (!runtime || props.disabled || props.readonly) {
        return false;
    }
    if (props.field.defaultFrom?.showResetAction !== true) {
        return false;
    }
    return runtime.isTouchedByUser(concretePath.value);
});

const copied = shallowRef(false);
const errorTooltipOpen = shallowRef(false);
const resetAnnouncement = shallowRef('');
let copyTimer: ReturnType<typeof setTimeout> | null = null;
let resetAnnouncementTimer: ReturnType<typeof setTimeout> | null = null;
let isUnmounted = false;

watch(showResetToDefault, (shown) => {
    if (shown && resetAnnouncement.value !== '') {
        resetAnnouncement.value = '';
        if (resetAnnouncementTimer !== null) {
            clearTimeout(resetAnnouncementTimer);
            resetAnnouncementTimer = null;
        }
    }
});

onBeforeUnmount(() => {
    isUnmounted = true;
    if (copyTimer !== null) {
        clearTimeout(copyTimer);
        copyTimer = null;
    }
    if (resetAnnouncementTimer !== null) {
        clearTimeout(resetAnnouncementTimer);
        resetAnnouncementTimer = null;
    }
});

function isFocusableFieldControl(el: Element | null): el is HTMLElement {
    if (!(el instanceof HTMLElement)) {
        return false;
    }
    if (
        el.hasAttribute('disabled') ||
        el.getAttribute('aria-disabled') === 'true' ||
        el.getAttribute('tabindex') === '-1' ||
        el.classList.contains('sr-only') ||
        el.hidden ||
        (el instanceof HTMLInputElement && el.type === 'hidden')
    ) {
        return false;
    }
    return true;
}

function restoreFocusAfterReset(): void {
    void nextTick(() => {
        if (isUnmounted) {
            return;
        }
        const byId = typeof document !== 'undefined' ? document.getElementById(props.id) : null;
        if (isFocusableFieldControl(byId)) {
            byId.focus();
            return;
        }
        const candidates = wrapperEl.value?.querySelectorAll('[data-slot="field-input"]') ?? [];
        for (const candidate of candidates) {
            if (isFocusableFieldControl(candidate)) {
                candidate.focus();
                return;
            }
        }
    });
}

function handleResetToDefault(): void {
    if (!runtime) {
        return;
    }
    runtime.resetFieldToDefault(concretePath.value, props.field, rowScope.value);
    const fieldName = trimmedLabel.value;
    resetAnnouncement.value = fieldName
        ? `${fieldName} reset to default.`
        : 'Field reset to default.';
    if (resetAnnouncementTimer !== null) {
        clearTimeout(resetAnnouncementTimer);
    }
    resetAnnouncementTimer = setTimeout(() => {
        resetAnnouncement.value = '';
        resetAnnouncementTimer = null;
    }, 1800);
    restoreFocusAfterReset();
}

function interpolateText(text: string): string {
    return runtime ? runtime.interpolate(text, rowScope.value) : text;
}

const themePreset = computed(() => runtime?.schema.value.ui.theme ?? registry.theme.preset);
const density = computed(() => runtime?.schema.value.ui.density ?? registry.theme.density);

const presetStyles = computed(() => THEME_PRESET_CLASSES[themePreset.value]);
const densityStyles = computed(() => DENSITY_CLASSES[density.value]);

const resolvedLabel = computed(() => interpolateText(props.label ?? props.field.label));
const trimmedLabel = computed(() => resolvedLabel.value.trim());
const resolvedHint = computed(() => {
    const raw = props.hint !== undefined ? props.hint : props.field.hint;
    return raw === null ? null : interpolateText(raw);
});
const resolvedTooltip = computed(() => {
    const raw = props.tooltip !== undefined ? props.tooltip : props.field.tooltip;
    return raw === null ? null : interpolateText(raw);
});
const resolvedPrefix = computed(() => {
    const raw = props.prefix !== undefined ? props.prefix : props.field.prefix;
    return raw === null ? null : interpolateText(raw);
});
const resolvedSuffix = computed(() => {
    const raw = props.suffix !== undefined ? props.suffix : props.field.suffix;
    return raw === null ? null : interpolateText(raw);
});
const resolvedIconName = computed(() => (props.icon !== undefined ? props.icon : props.field.icon));
const resolvedIcon = computed(() => registry.resolveIcon(resolvedIconName.value));

const resolvedLabelPosition = computed<LabelPosition>(
    () =>
        props.labelPosition ??
        props.field.labelPosition ??
        runtime?.schema.value.ui.labelPosition ??
        registry.theme.labelPosition,
);

const positionStyles = computed(() => LABEL_POSITION_CLASSES[resolvedLabelPosition.value]);

const resolvedErrorDisplay = computed<ErrorDisplayConfig>(
    () =>
        props.errorDisplay ??
        props.field.errorDisplay ??
        runtime?.schema.value.ui.errorDisplay ??
        registry.theme.errorDisplay,
);

const visibleErrors = computed<string[]>(() => {
    if (props.errors.length === 0) {
        return [];
    }
    return resolvedErrorDisplay.value.strategy === 'first'
        ? props.errors.slice(0, 1)
        : props.errors;
});

const resolvedWarnings = computed<string[]>(() => {
    if (props.warnings !== undefined) {
        return props.warnings;
    }
    return runtime ? runtime.getWarnings(concretePath.value) : [];
});

const resolvedPositive = computed<string | null>(() => {
    if (props.positive !== undefined) {
        return props.positive;
    }
    return runtime ? runtime.getPositiveFeedback(concretePath.value) : null;
});

const resolvedInfo = computed<string | null>(() => {
    if (props.info !== undefined) {
        return props.info;
    }
    return runtime ? runtime.getInfoFeedback(concretePath.value) : null;
});

const resolvedActionableErrors = computed<ActionableErrorPayload[]>(() => {
    if (props.actionableErrors !== undefined) {
        return props.actionableErrors;
    }
    return runtime ? runtime.getActionableErrors(concretePath.value) : [];
});

const visibleErrorItems = computed<VisibleErrorItem[]>(() => {
    const messages = visibleErrors.value;
    if (messages.length === 0) {
        return [];
    }
    const metaList = resolvedActionableErrors.value;
    const consumed = new Set<number>();

    return messages.map((message) => {
        let matched: ActionableErrorPayload | undefined;
        const exactIdx = metaList.findIndex(
            (item, metaIdx) => !consumed.has(metaIdx) && item.message === message,
        );
        if (exactIdx >= 0) {
            consumed.add(exactIdx);
            matched = metaList[exactIdx];
        }
        return {
            message,
            action: matched ? resolveSafeErrorAction(matched.action) : null,
        };
    });
});

const hasError = computed(() => visibleErrorItems.value.length > 0);
const visibleWarnings = computed<string[]>(() => {
    if (hasError.value) {
        return [];
    }
    return resolvedWarnings.value.filter((msg) => msg.trim().length > 0);
});
const hasWarning = computed(() => visibleWarnings.value.length > 0);
const showPositive = computed(
    () => !hasError.value && !hasWarning.value && Boolean(resolvedPositive.value?.trim()),
);
const showInfo = computed(() => !hasError.value && Boolean(resolvedInfo.value?.trim()));
const showFeedback = computed(() => showPositive.value || showInfo.value);

const showInlineErrors = computed(
    () => hasError.value && resolvedErrorDisplay.value.placement === 'inline',
);
const showTooltipErrors = computed(
    () => hasError.value && resolvedErrorDisplay.value.placement === 'tooltip',
);
const hasActionableTooltipErrors = computed(() =>
    visibleErrorItems.value.some((item) => item.action !== null),
);

watch(showTooltipErrors, (shown) => {
    if (!shown) {
        errorTooltipOpen.value = false;
    }
});

const hintId = computed(() => buildFieldHintId(props.id));
const errorId = computed(() => buildFieldErrorId(props.id));
const warningId = computed(() => buildFieldWarningId(props.id));
const feedbackId = computed(() => buildFieldFeedbackId(props.id));
const countId = computed(() => buildFieldCountId(props.id));

const warningLiveAnnouncement = computed<string>(() =>
    hasWarning.value ? `Warning: ${visibleWarnings.value.join(' ')}` : '',
);

const feedbackLiveAnnouncement = computed<string>(() => {
    const parts: string[] = [];
    if (showPositive.value && resolvedPositive.value) {
        parts.push(resolvedPositive.value.trim());
    }
    if (showInfo.value && resolvedInfo.value) {
        parts.push(resolvedInfo.value.trim());
    }
    return parts.join(' ');
});

const shouldShowCount = computed(
    () => props.showCharacterCount && props.characterCount !== null,
);

const rendersErrorNode = computed(
    () => showInlineErrors.value || showTooltipErrors.value,
);

const describedBy = computed<string | undefined>(() => {
    const ids: string[] = [];
    if (resolvedHint.value) {
        ids.push(hintId.value);
    }
    if (rendersErrorNode.value) {
        ids.push(errorId.value);
    }
    if (hasWarning.value) {
        ids.push(warningId.value);
    }
    if (showFeedback.value) {
        ids.push(feedbackId.value);
    }
    if (shouldShowCount.value) {
        ids.push(countId.value);
    }
    return ids.length > 0 ? ids.join(' ') : undefined;
});

const dataState = computed(() => {
    if (hasError.value) {
        return 'invalid';
    }
    if (hasWarning.value) {
        return 'warning';
    }
    if (props.disabled) {
        return 'disabled';
    }
    if (props.readonly) {
        return 'readonly';
    }
    if (props.loading) {
        return 'loading';
    }
    if (showPositive.value) {
        return 'valid';
    }
    return 'default';
});

function emitErrorAction(action: Extract<ResolvedErrorAction, { kind: 'event' }>): void {
    runtime?.emitEvent('error-action', {
        path: concretePath.value,
        event: action.event,
        label: action.label,
    });
}

const hasAddonChrome = computed(
    () =>
        !props.hideChrome &&
        Boolean(resolvedIcon.value || resolvedPrefix.value || resolvedSuffix.value || props.field.copyable),
);

const showHeaderLabel = computed(
    () => !props.inlineLabel && (Boolean(resolvedLabel.value) || Boolean(slots.label)),
);

const showInlineReviewRow = computed<boolean>(
    () => showReviewBadge.value && props.inlineLabel && !props.useFieldset,
);

const wrapperClasses = computed(() =>
    cn(
        'w-full min-w-0',
        densityStyles.value.fieldGap,
        positionStyles.value.wrapper,
        props.field.wrapperClass,
    ),
);

const labelClasses = computed(() =>
    cn(
        'text-fb-foreground inline-flex items-center gap-1.5 text-start',
        densityStyles.value.labelSize,
        props.disabled && 'opacity-60',
    ),
);

const chromeClasses = computed(() =>
    cn(
        'flex w-full min-w-0 items-stretch overflow-hidden transition-colors motion-safe:duration-150',
        presetStyles.value.fieldInput,
        themePreset.value === 'minimal'
            ? 'focus-within:border-fb-primary focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-fb-ring'
            : 'focus-within:ring-2 focus-within:ring-fb-ring',
        hasError.value && 'border-fb-danger focus-within:ring-fb-danger',
        !hasError.value && hasWarning.value && 'border-fb-warning focus-within:ring-fb-warning',
        props.disabled && !hasError.value && !hasWarning.value && 'border-fb-border-subtle',
        props.disabled && 'cursor-not-allowed',
        (props.disabled || props.readonly) && 'bg-fb-surface-muted/60',
    ),
);

const inputClasses = computed(() =>
    cn(
        'w-full min-w-0 bg-transparent text-fb-foreground placeholder:text-fb-muted transition-colors motion-safe:duration-150',
        densityStyles.value.textSize,
        hasAddonChrome.value
            ? 'border-0 outline-none focus-visible:outline-none focus-visible:ring-0'
            : presetStyles.value.fieldInput,
        !hasAddonChrome.value && hasError.value && 'border-fb-danger focus-visible:ring-fb-danger',
        !hasAddonChrome.value &&
            !hasError.value &&
            hasWarning.value &&
            'border-fb-warning focus-visible:ring-fb-warning',
        props.disabled && 'cursor-not-allowed opacity-60',
        props.readonly && !hasAddonChrome.value && 'bg-fb-surface-muted/60',
        densityStyles.value.inputPadding,
        props.field.inputClass,
    ),
);

const countText = computed(() => {
    const current = props.characterCount ?? 0;
    return props.maxLength !== null ? `${current} / ${props.maxLength}` : String(current);
});

const countOverLimit = computed(
    () => props.maxLength !== null && props.characterCount !== null && props.characterCount > props.maxLength,
);

function getTextToCopy(): string {
    if (props.copyValue !== undefined) {
        return props.copyValue === null ? '' : String(props.copyValue);
    }
    if (runtime) {
        const current = runtime.getValue(props.field.path);
        return current === null || current === undefined ? '' : String(current);
    }
    return '';
}

function fallbackCopyText(text: string): boolean {
    if (typeof document === 'undefined') {
        return false;
    }
    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', '');
    textarea.style.position = 'fixed';
    textarea.style.opacity = '0';
    textarea.style.pointerEvents = 'none';
    document.body.appendChild(textarea);
    try {
        textarea.select();
        return document.execCommand('copy');
    } catch {
        return false;
    } finally {
        document.body.removeChild(textarea);
    }
}

async function handleCopy(): Promise<void> {
    const text = getTextToCopy();
    if (!text) {
        return;
    }

    let success = false;
    if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
        try {
            await navigator.clipboard.writeText(text);
            success = true;
        } catch {
            success = fallbackCopyText(text);
        }
    } else {
        success = fallbackCopyText(text);
    }

    if (!success) {
        return;
    }

    copied.value = true;
    if (copyTimer !== null) {
        clearTimeout(copyTimer);
    }
    copyTimer = setTimeout(() => {
        copied.value = false;
        copyTimer = null;
    }, 1800);
}
</script>

<template>
    <component
        :is="useFieldset ? 'fieldset' : 'div'"
        ref="wrapperEl"
        :data-slot="DATA_SLOT.fieldWrapper"
        :data-form-field="field.path"
        :data-form-component="field.component"
        :data-state="dataState"
        :class="wrapperClasses"
    >
        <!-- Keep <legend> as a direct child of <fieldset> for WCAG / screen-reader compatibility -->
        <legend
            v-if="useFieldset && showHeaderLabel"
            :id="labelId"
            :data-slot="DATA_SLOT.fieldLabel"
            :class="
                cn(
                    resolvedLabelPosition === 'hidden'
                        ? 'sr-only'
                        : cn(positionStyles.label, 'mb-1 flex w-full items-center justify-between gap-2 text-start'),
                )
            "
        >
            <span class="inline-flex min-w-0 items-center gap-1.5">
                <slot
                    name="label"
                    :id="id"
                    :label-id="labelId"
                    :label="resolvedLabel"
                    :required="required"
                >
                    <span :class="labelClasses">
                        <span>{{ resolvedLabel }}</span>
                        <span
                            v-if="required"
                            aria-hidden="true"
                            class="text-fb-danger font-semibold"
                        >*</span>
                    </span>
                </slot>

                <TooltipProvider v-if="resolvedTooltip && resolvedLabelPosition !== 'hidden'" :delay-duration="250">
                    <TooltipRoot>
                        <TooltipTrigger as-child>
                            <button
                                type="button"
                                class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-full focus-visible:outline-none focus-visible:ring-2"
                                :aria-label="`Help for ${resolvedLabel}`"
                            >
                                <svg
                                    aria-hidden="true"
                                    class="size-3.5"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                >
                                    <circle cx="12" cy="12" r="10" />
                                    <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3" />
                                    <path d="M12 17h.01" />
                                </svg>
                            </button>
                        </TooltipTrigger>
                        <TooltipPortal>
                            <TooltipContent
                                side="top"
                                :side-offset="6"
                                :style="tooltipContentStyle"
                                class="bg-fb-foreground text-fb-surface max-w-xs rounded-[var(--radius-fb-input)] px-2.5 py-1.5 text-xs shadow-md"
                            >
                                {{ resolvedTooltip }}
                            </TooltipContent>
                        </TooltipPortal>
                    </TooltipRoot>
                </TooltipProvider>
            </span>
        </legend>

        <div
            v-else-if="showHeaderLabel"
            :class="
                cn(
                    resolvedLabelPosition === 'hidden'
                        ? 'flex items-center justify-end gap-1'
                        : cn(positionStyles.label, 'flex items-center justify-between gap-2'),
                )
            "
        >
            <div
                :class="
                    resolvedLabelPosition === 'hidden'
                        ? 'sr-only'
                        : 'inline-flex min-w-0 items-center gap-1.5'
                "
            >
                <slot
                    name="label"
                    :id="id"
                    :label-id="labelId"
                    :label="resolvedLabel"
                    :required="required"
                >
                    <span
                        v-if="isMaskedDisplayActive && !isMaskedEditing"
                        :id="labelId"
                        :data-slot="DATA_SLOT.fieldLabel"
                        :class="labelClasses"
                    >
                        <span>{{ resolvedLabel }}</span>
                        <span
                            v-if="required"
                            aria-hidden="true"
                            class="text-fb-danger font-semibold"
                        >*</span>
                    </span>
                    <label
                        v-else
                        :id="labelId"
                        :for="id"
                        :data-slot="DATA_SLOT.fieldLabel"
                        :class="labelClasses"
                    >
                        <span>{{ resolvedLabel }}</span>
                        <span
                            v-if="required"
                            aria-hidden="true"
                            class="text-fb-danger font-semibold"
                        >*</span>
                    </label>
                </slot>

                <TooltipProvider v-if="resolvedTooltip && resolvedLabelPosition !== 'hidden'" :delay-duration="250">
                    <TooltipRoot>
                        <TooltipTrigger as-child>
                            <button
                                type="button"
                                class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-full focus-visible:outline-none focus-visible:ring-2"
                                :aria-label="`Help for ${resolvedLabel}`"
                            >
                                <svg
                                    aria-hidden="true"
                                    class="size-3.5"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                >
                                    <circle cx="12" cy="12" r="10" />
                                    <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3" />
                                    <path d="M12 17h.01" />
                                </svg>
                            </button>
                        </TooltipTrigger>
                        <TooltipPortal>
                            <TooltipContent
                                side="top"
                                :side-offset="6"
                                :style="tooltipContentStyle"
                                class="bg-fb-foreground text-fb-surface max-w-xs rounded-[var(--radius-fb-input)] px-2.5 py-1.5 text-xs shadow-md"
                            >
                                {{ resolvedTooltip }}
                            </TooltipContent>
                        </TooltipPortal>
                    </TooltipRoot>
                </TooltipProvider>
            </div>

            <div
                v-if="showReviewBadge || (showTooltipErrors && !inlineLabel)"
                class="inline-flex shrink-0 items-center gap-1.5"
            >
                <FieldReviewBadge
                    v-if="showReviewBadge"
                    :field-path="concretePath"
                    :field-label="resolvedLabel"
                    :comments="fieldReviewComments"
                    :can-review="canReviewField"
                    :locked="isFieldReviewLocked"
                    :submit-comment="handleReviewAddComment"
                    :update-status="handleReviewUpdateStatus"
                />

                <div
                    v-if="showTooltipErrors && !inlineLabel"
                    class="inline-flex shrink-0 items-center"
                >
                <PopoverRoot v-if="hasActionableTooltipErrors" v-model:open="errorTooltipOpen">
                    <PopoverTrigger as-child>
                        <button
                            type="button"
                            class="fb-touch-target text-fb-danger focus-visible:ring-fb-danger inline-flex items-center justify-center rounded-full focus-visible:outline-none focus-visible:ring-2"
                            :aria-label="`Validation error for ${resolvedLabel}`"
                        >
                            <svg
                                aria-hidden="true"
                                class="size-4"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >
                                <circle cx="12" cy="12" r="10" />
                                <path d="M12 8v4" />
                                <path d="M12 16h.01" />
                            </svg>
                        </button>
                    </PopoverTrigger>
                    <PopoverPortal>
                        <PopoverContent
                            side="top"
                            :side-offset="6"
                            :style="tooltipContentStyle"
                            class="bg-fb-danger text-fb-danger-foreground max-w-xs rounded-[var(--radius-fb-input)] px-2.5 py-1.5 text-xs shadow-md focus:outline-none"
                        >
                            <ul class="space-y-0.5">
                                <li v-for="(item, idx) in visibleErrorItems" :key="idx">
                                    <span>{{ item.message }}</span>
                                    <Link
                                        v-if="item.action && item.action.kind === 'inertia'"
                                        :href="item.action.url"
                                        :method="item.action.method"
                                        :as="item.action.method === 'post' ? 'button' : 'a'"
                                        :type="item.action.method === 'post' ? 'button' : undefined"
                                        :class="[
                                            'text-fb-danger-foreground focus-visible:ring-fb-danger-foreground ms-1 rounded-sm font-medium underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2',
                                            item.action.method === 'post'
                                                ? 'inline-flex min-h-6 min-w-6 cursor-pointer items-center'
                                                : 'inline',
                                        ]"
                                    >
                                        {{ item.action.label }}
                                    </Link>
                                    <a
                                        v-else-if="item.action && item.action.kind === 'external'"
                                        :href="item.action.url"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="text-fb-danger-foreground focus-visible:ring-fb-danger-foreground ms-1 inline rounded-sm font-medium underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2"
                                    >
                                        {{ item.action.label }}<span class="sr-only"> (opens in a new tab)</span>
                                    </a>
                                    <button
                                        v-else-if="item.action && item.action.kind === 'event'"
                                        type="button"
                                        class="text-fb-danger-foreground focus-visible:ring-fb-danger-foreground ms-1 inline-flex min-h-6 min-w-6 cursor-pointer items-center rounded-sm font-medium underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2"
                                        @click="emitErrorAction(item.action)"
                                    >
                                        {{ item.action.label }}
                                    </button>
                                </li>
                            </ul>
                        </PopoverContent>
                    </PopoverPortal>
                </PopoverRoot>
                <TooltipProvider v-else :delay-duration="150">
                    <TooltipRoot v-model:open="errorTooltipOpen">
                        <TooltipTrigger as-child>
                            <button
                                type="button"
                                class="fb-touch-target text-fb-danger focus-visible:ring-fb-danger inline-flex items-center justify-center rounded-full focus-visible:outline-none focus-visible:ring-2"
                                :aria-label="`Validation error for ${resolvedLabel}`"
                                @click="errorTooltipOpen = !errorTooltipOpen"
                            >
                                <svg
                                    aria-hidden="true"
                                    class="size-4"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                >
                                    <circle cx="12" cy="12" r="10" />
                                    <path d="M12 8v4" />
                                    <path d="M12 16h.01" />
                                </svg>
                            </button>
                        </TooltipTrigger>
                        <TooltipPortal>
                            <TooltipContent
                                side="top"
                                :side-offset="6"
                                :style="tooltipContentStyle"
                                class="bg-fb-danger text-fb-danger-foreground max-w-xs rounded-[var(--radius-fb-input)] px-2.5 py-1.5 text-xs shadow-md"
                            >
                                <ul class="space-y-0.5">
                                    <li v-for="(item, idx) in visibleErrorItems" :key="idx">
                                        <span>{{ item.message }}</span>
                                    </li>
                                </ul>
                            </TooltipContent>
                        </TooltipPortal>
                    </TooltipRoot>
                </TooltipProvider>
                <span :id="errorId" role="alert" class="sr-only">
                    {{ visibleErrors.join(' ') }}
                </span>
                </div>
            </div>
        </div>

        <div
            v-if="showReviewBadge && (useFieldset || (!showHeaderLabel && !inlineLabel))"
            class="flex items-center justify-end"
        >
            <FieldReviewBadge
                :field-path="concretePath"
                :field-label="resolvedLabel"
                :comments="fieldReviewComments"
                :can-review="canReviewField"
                :locked="isFieldReviewLocked"
                :submit-comment="handleReviewAddComment"
                :update-status="handleReviewUpdateStatus"
            />
        </div>

        <div
            v-if="showTooltipErrors && !inlineLabel && (useFieldset || !showHeaderLabel)"
            class="flex items-center justify-end"
        >
            <PopoverRoot v-if="hasActionableTooltipErrors" v-model:open="errorTooltipOpen">
                <PopoverTrigger as-child>
                    <button
                        type="button"
                        class="fb-touch-target text-fb-danger focus-visible:ring-fb-danger inline-flex items-center justify-center rounded-full focus-visible:outline-none focus-visible:ring-2"
                        :aria-label="`Validation error for ${resolvedLabel}`"
                    >
                        <svg
                            aria-hidden="true"
                            class="size-4"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        >
                            <circle cx="12" cy="12" r="10" />
                            <path d="M12 8v4" />
                            <path d="M12 16h.01" />
                        </svg>
                    </button>
                </PopoverTrigger>
                <PopoverPortal>
                    <PopoverContent
                        side="top"
                        :side-offset="6"
                        :style="tooltipContentStyle"
                        class="bg-fb-danger text-fb-danger-foreground max-w-xs rounded-[var(--radius-fb-input)] px-2.5 py-1.5 text-xs shadow-md focus:outline-none"
                    >
                        <ul class="space-y-0.5">
                            <li v-for="(item, idx) in visibleErrorItems" :key="idx">
                                <span>{{ item.message }}</span>
                                <Link
                                    v-if="item.action && item.action.kind === 'inertia'"
                                    :href="item.action.url"
                                    :method="item.action.method"
                                    :as="item.action.method === 'post' ? 'button' : 'a'"
                                    :type="item.action.method === 'post' ? 'button' : undefined"
                                    :class="[
                                        'text-fb-danger-foreground focus-visible:ring-fb-danger-foreground ms-1 rounded-sm font-medium underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2',
                                        item.action.method === 'post'
                                            ? 'inline-flex min-h-6 min-w-6 cursor-pointer items-center'
                                            : 'inline',
                                    ]"
                                >
                                    {{ item.action.label }}
                                </Link>
                                <a
                                    v-else-if="item.action && item.action.kind === 'external'"
                                    :href="item.action.url"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="text-fb-danger-foreground focus-visible:ring-fb-danger-foreground ms-1 inline rounded-sm font-medium underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2"
                                >
                                    {{ item.action.label }}<span class="sr-only"> (opens in a new tab)</span>
                                </a>
                                <button
                                    v-else-if="item.action && item.action.kind === 'event'"
                                    type="button"
                                    class="text-fb-danger-foreground focus-visible:ring-fb-danger-foreground ms-1 inline-flex min-h-6 min-w-6 cursor-pointer items-center rounded-sm font-medium underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2"
                                    @click="emitErrorAction(item.action)"
                                >
                                    {{ item.action.label }}
                                </button>
                            </li>
                        </ul>
                    </PopoverContent>
                </PopoverPortal>
            </PopoverRoot>
            <TooltipProvider v-else :delay-duration="150">
                <TooltipRoot v-model:open="errorTooltipOpen">
                    <TooltipTrigger as-child>
                        <button
                            type="button"
                            class="fb-touch-target text-fb-danger focus-visible:ring-fb-danger inline-flex items-center justify-center rounded-full focus-visible:outline-none focus-visible:ring-2"
                            :aria-label="`Validation error for ${resolvedLabel}`"
                            @click="errorTooltipOpen = !errorTooltipOpen"
                        >
                            <svg
                                aria-hidden="true"
                                class="size-4"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >
                                <circle cx="12" cy="12" r="10" />
                                <path d="M12 8v4" />
                                <path d="M12 16h.01" />
                            </svg>
                        </button>
                    </TooltipTrigger>
                    <TooltipPortal>
                        <TooltipContent
                            side="top"
                            :side-offset="6"
                            :style="tooltipContentStyle"
                            class="bg-fb-danger text-fb-danger-foreground max-w-xs rounded-[var(--radius-fb-input)] px-2.5 py-1.5 text-xs shadow-md"
                        >
                            <ul class="space-y-0.5">
                                <li v-for="(item, idx) in visibleErrorItems" :key="idx">
                                    <span>{{ item.message }}</span>
                                </li>
                            </ul>
                        </TooltipContent>
                    </TooltipPortal>
                </TooltipRoot>
            </TooltipProvider>
            <span :id="errorId" role="alert" class="sr-only">
                {{ visibleErrors.join(' ') }}
            </span>
        </div>

        <div :class="cn('flex min-w-0 flex-col gap-1', resolvedLabelPosition === 'left' && !inlineLabel && positionStyles.control)">
            <div :class="cn('min-w-0', showInlineReviewRow && 'flex flex-wrap items-start justify-between gap-2 sm:flex-nowrap')">
                <div :class="cn('min-w-0', showInlineReviewRow && 'flex-auto sm:flex-1')" @focusout="handleControlFocusOut">
                <AsyncFormMaskedValue
                    v-if="isMaskedDisplayActive"
                    :path="concretePath"
                    :label="resolvedLabel"
                    :display="resolvedMaskedDisplay"
                    :mask-token="resolvedMaskToken"
                    :reveal-endpoint="resolvedRevealEndpoint"
                    :context-token="runtime?.contextToken?.value ?? null"
                    :revealable="maskedConfig?.revealable ?? true"
                    :has-value="effectiveHasValue"
                    :reason-required="resolvedReasonRequired"
                    :reason-mode="maskedConfig?.reasonMode"
                    :reason-min-length="maskedConfig?.reasonMinLength"
                    :remask-after-seconds="maskedConfig?.remaskAfterSeconds"
                    :max-extensions="maskedConfig?.maxExtensions"
                    :editable="isEditableMasked"
                    :copyable="props.field.copyable"
                    :input-id="id"
                    :labelled-by="!useFieldset && showHeaderLabel ? labelId : undefined"
                    :described-by="describedBy"
                    :invalid="hasError ? 'true' : undefined"
                    :required="required ? 'true' : undefined"
                    :reset-change-seq="maskedResetSeq"
                    @revealed="handleFieldRevealed"
                    @remasked="handleFieldRemasked"
                    @change="isMaskedEditing = true"
                    @cancel-change="handleMaskedCancelChange"
                    @edit-input="handleMaskedEditInput"
                />

                <div v-else-if="hasAddonChrome" :class="chromeClasses">
                    <span
                        v-if="resolvedIcon"
                        aria-hidden="true"
                        class="text-fb-muted flex shrink-0 items-center ps-3"
                    >
                        <component :is="resolvedIcon" class="size-4" />
                    </span>

                    <span
                        v-if="resolvedPrefix"
                        class="border-fb-border bg-fb-surface-muted/60 text-fb-muted flex shrink-0 items-center border-e px-2.5 text-xs font-medium whitespace-nowrap"
                    >
                        {{ resolvedPrefix }}
                    </span>

                    <div class="min-w-0 flex-1">
                        <slot
                            :id="id"
                            :described-by="describedBy"
                            :invalid="hasError ? 'true' : undefined"
                            :required="required ? 'true' : undefined"
                            :input-classes="inputClasses"
                            :in-chrome="true"
                            :has-warning="hasWarning"
                        />
                    </div>

                    <span
                        v-if="resolvedSuffix"
                        class="border-fb-border bg-fb-surface-muted/60 text-fb-muted flex shrink-0 items-center border-s px-2.5 text-xs font-medium whitespace-nowrap"
                    >
                        {{ resolvedSuffix }}
                    </span>

                    <button
                        v-if="field.copyable"
                        type="button"
                        class="fb-touch-target border-fb-border text-fb-muted hover:bg-fb-surface-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex shrink-0 items-center justify-center border-s px-2.5 focus-visible:outline-none focus-visible:ring-2"
                        :aria-label="copied ? `Copied ${resolvedLabel}` : `Copy ${resolvedLabel}`"
                        @click="handleCopy"
                    >
                        <svg
                            v-if="copied"
                            aria-hidden="true"
                            class="text-fb-success size-4"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        >
                            <path d="M20 6 9 17l-5-5" />
                        </svg>
                        <svg
                            v-else
                            aria-hidden="true"
                            class="size-4"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        >
                            <rect width="14" height="14" x="8" y="8" rx="2" ry="2" />
                            <path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2" />
                        </svg>
                    </button>
                </div>

                <slot
                    v-else
                    :id="id"
                    :described-by="describedBy"
                    :invalid="hasError ? 'true' : undefined"
                    :required="required ? 'true' : undefined"
                    :input-classes="inputClasses"
                    :in-chrome="false"
                    :has-warning="hasWarning"
                />
                </div>

                <FieldReviewBadge
                    v-if="showInlineReviewRow"
                    class="shrink-0"
                    :field-path="concretePath"
                    :field-label="resolvedLabel"
                    :comments="fieldReviewComments"
                    :can-review="canReviewField"
                    :locked="isFieldReviewLocked"
                    :submit-comment="handleReviewAddComment"
                    :update-status="handleReviewUpdateStatus"
                />
            </div>

            <AsyncFormFieldVerification
                v-if="showFieldVerification && props.field.verification"
                :field-path="concretePath"
                :field-label="resolvedLabel"
                :verification="props.field.verification"
                :value="verificationFieldValue"
                :context-token="runtime?.contextToken?.value ?? null"
                :hint-id="resolvedHint ? hintId : undefined"
                :disabled="props.disabled || props.readonly"
                :get-bot-payload="verificationGetBotPayload"
                @token-change="handleVerificationTokenChange"
            />

            <div
                v-if="hasLookup || showResetToDefault"
                class="flex flex-wrap items-center justify-between gap-2"
            >
                <div v-if="hasLookup" class="flex flex-wrap items-center gap-2">
                    <button
                        v-if="lookupConfig && lookupConfig.trigger === 'action_button'"
                        type="button"
                        :disabled="disabled || readonly"
                        :aria-disabled="lookupCtrl?.loading.value ? 'true' : undefined"
                        :aria-busy="lookupCtrl?.loading.value ? 'true' : undefined"
                        :aria-label="trimmedLabel ? `${lookupButtonLabel} for ${trimmedLabel}` : undefined"
                        class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] border px-2.5 py-1 text-xs font-medium disabled:cursor-not-allowed disabled:opacity-60 aria-disabled:cursor-not-allowed aria-disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                        @click="handleLookupClick"
                    >
                        <svg
                            v-if="lookupCtrl?.loading.value"
                            aria-hidden="true"
                            class="size-3.5 shrink-0 motion-safe:animate-spin"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                        >
                            <path d="M21 12a9 9 0 1 1-6.219-8.56" />
                        </svg>
                        <span>{{ lookupButtonLabel }}</span>
                    </button>

                    <p
                        v-if="lookupFeedbackText"
                        :class="
                            cn(
                                'text-start text-xs leading-relaxed',
                                lookupCtrl?.error.value
                                    ? 'text-fb-danger'
                                    : lookupCtrl?.notFound.value
                                      ? 'text-fb-warning'
                                      : 'text-fb-muted',
                            )
                        "
                    >
                        {{ lookupFeedbackText }}
                    </p>
                </div>

                <button
                    v-if="showResetToDefault"
                    type="button"
                    :aria-label="trimmedLabel ? `Reset to default for ${trimmedLabel}` : undefined"
                    class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring ms-auto inline-flex items-center gap-1 rounded-[var(--radius-fb-input)] px-1.5 py-0.5 text-xs underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2"
                    @click="handleResetToDefault"
                >
                    Reset to default
                </button>
            </div>

            <span v-if="hasLookup" class="sr-only" aria-live="polite">
                {{ lookupLiveAnnouncement }}
            </span>

            <span v-if="hasResetAction" class="sr-only" aria-live="polite">
                {{ resetAnnouncement }}
            </span>

            <span v-if="field.copyable" class="sr-only" aria-live="polite">
                {{ copied ? 'Copied to clipboard' : '' }}
            </span>

            <span class="sr-only" role="status" aria-live="polite" aria-atomic="true">
                {{ warningLiveAnnouncement }}
            </span>

            <span class="sr-only" role="status" aria-live="polite" aria-atomic="true">
                {{ feedbackLiveAnnouncement }}
            </span>

            <div
                v-if="resolvedHint || shouldShowCount"
                class="flex items-start justify-between gap-2"
            >
                <p
                    v-if="resolvedHint"
                    :id="hintId"
                    :data-slot="DATA_SLOT.fieldHint"
                    class="text-fb-muted text-start text-xs leading-relaxed"
                >
                    {{ resolvedHint }}
                </p>
                <span v-else />

                <span
                    v-if="shouldShowCount"
                    :id="countId"
                    :data-slot="DATA_SLOT.fieldCount"
                    :class="
                        cn(
                            'shrink-0 text-end text-xs tabular-nums',
                            countOverLimit ? 'text-fb-danger font-medium' : 'text-fb-muted',
                        )
                    "
                >
                    {{ countText }}
                </span>
            </div>

            <slot
                v-if="showInlineErrors"
                name="error"
                :errors="visibleErrors"
                :error-id="errorId"
                :placement="resolvedErrorDisplay.placement"
                :actionable-errors="visibleErrorItems"
            >
                <div
                    :id="errorId"
                    :data-slot="DATA_SLOT.fieldError"
                    role="alert"
                    class="text-fb-danger flex flex-col gap-0.5 text-start text-xs"
                >
                    <p
                        v-for="(item, idx) in visibleErrorItems"
                        :key="idx"
                        class="flex items-start gap-1.5"
                    >
                        <svg
                            aria-hidden="true"
                            class="mt-0.5 size-3.5 shrink-0"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        >
                            <circle cx="12" cy="12" r="10" />
                            <path d="M12 8v4" />
                            <path d="M12 16h.01" />
                        </svg>
                        <span>
                            <span>{{ item.message }}</span>
                            <Link
                                v-if="item.action && item.action.kind === 'inertia'"
                                :href="item.action.url"
                                :method="item.action.method"
                                :as="item.action.method === 'post' ? 'button' : 'a'"
                                :type="item.action.method === 'post' ? 'button' : undefined"
                                :class="[
                                    'text-fb-danger hover:opacity-80 focus-visible:ring-fb-danger ms-1 rounded-sm font-medium underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2',
                                    item.action.method === 'post'
                                        ? 'inline-flex min-h-6 min-w-6 cursor-pointer items-center'
                                        : 'inline',
                                ]"
                            >
                                {{ item.action.label }}
                            </Link>
                            <a
                                v-else-if="item.action && item.action.kind === 'external'"
                                :href="item.action.url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="text-fb-danger hover:opacity-80 focus-visible:ring-fb-danger ms-1 inline rounded-sm font-medium underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2"
                            >
                                {{ item.action.label }}<span class="sr-only"> (opens in a new tab)</span>
                            </a>
                            <button
                                v-else-if="item.action && item.action.kind === 'event'"
                                type="button"
                                class="text-fb-danger hover:opacity-80 focus-visible:ring-fb-danger ms-1 inline-flex min-h-6 min-w-6 cursor-pointer items-center rounded-sm font-medium underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2"
                                @click="emitErrorAction(item.action)"
                            >
                                {{ item.action.label }}
                            </button>
                        </span>
                    </p>
                </div>
            </slot>

            <div
                v-if="showTooltipErrors && inlineLabel"
                :id="errorId"
                :data-slot="DATA_SLOT.fieldError"
                role="alert"
                class="text-fb-danger flex flex-col gap-0.5 text-start text-xs"
            >
                <p v-for="(item, idx) in visibleErrorItems" :key="idx">
                    <span>{{ item.message }}</span>
                    <Link
                        v-if="item.action && item.action.kind === 'inertia'"
                        :href="item.action.url"
                        :method="item.action.method"
                        :as="item.action.method === 'post' ? 'button' : 'a'"
                        :type="item.action.method === 'post' ? 'button' : undefined"
                        :class="[
                            'text-fb-danger hover:opacity-80 focus-visible:ring-fb-danger ms-1 rounded-sm font-medium underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2',
                            item.action.method === 'post'
                                ? 'inline-flex min-h-6 min-w-6 cursor-pointer items-center'
                                : 'inline',
                        ]"
                    >
                        {{ item.action.label }}
                    </Link>
                    <a
                        v-else-if="item.action && item.action.kind === 'external'"
                        :href="item.action.url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="text-fb-danger hover:opacity-80 focus-visible:ring-fb-danger ms-1 inline rounded-sm font-medium underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2"
                    >
                        {{ item.action.label }}<span class="sr-only"> (opens in a new tab)</span>
                    </a>
                    <button
                        v-else-if="item.action && item.action.kind === 'event'"
                        type="button"
                        class="text-fb-danger hover:opacity-80 focus-visible:ring-fb-danger ms-1 inline-flex min-h-6 min-w-6 cursor-pointer items-center rounded-sm font-medium underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2"
                        @click="emitErrorAction(item.action)"
                    >
                        {{ item.action.label }}
                    </button>
                </p>
            </div>

            <div
                v-if="hasWarning"
                :id="warningId"
                :data-slot="DATA_SLOT.fieldWarning"
                class="text-fb-warning flex flex-col gap-0.5 text-start text-xs"
            >
                <p
                    v-for="(warn, idx) in visibleWarnings"
                    :key="idx"
                    class="flex items-start gap-1.5"
                >
                    <svg
                        aria-hidden="true"
                        class="mt-0.5 size-3.5 shrink-0"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    >
                        <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z" />
                        <path d="M12 9v4" />
                        <path d="M12 17h.01" />
                    </svg>
                    <span>
                        <span class="sr-only">Warning: </span>{{ warn }}
                    </span>
                </p>
            </div>

            <div
                v-if="showPositive && showInfo"
                :id="feedbackId"
                class="flex flex-col gap-0.5 text-start text-xs"
            >
                <p :data-slot="DATA_SLOT.fieldPositive" class="text-fb-success flex items-start gap-1.5">
                    <svg
                        aria-hidden="true"
                        class="mt-0.5 size-3.5 shrink-0"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    >
                        <path d="M20 6 9 17l-5-5" />
                    </svg>
                    <span>{{ resolvedPositive }}</span>
                </p>
                <p :data-slot="DATA_SLOT.fieldInfo" class="text-fb-muted flex items-start gap-1.5">
                    <svg
                        aria-hidden="true"
                        class="mt-0.5 size-3.5 shrink-0"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    >
                        <circle cx="12" cy="12" r="10" />
                        <path d="M12 16v-4" />
                        <path d="M12 8h.01" />
                    </svg>
                    <span>{{ resolvedInfo }}</span>
                </p>
            </div>
            <p
                v-else-if="showPositive"
                :id="feedbackId"
                :data-slot="DATA_SLOT.fieldPositive"
                class="text-fb-success flex items-start gap-1.5 text-start text-xs"
            >
                <svg
                    aria-hidden="true"
                    class="mt-0.5 size-3.5 shrink-0"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                >
                    <path d="M20 6 9 17l-5-5" />
                </svg>
                <span>{{ resolvedPositive }}</span>
            </p>
            <p
                v-else-if="showInfo"
                :id="feedbackId"
                :data-slot="DATA_SLOT.fieldInfo"
                class="text-fb-muted flex items-start gap-1.5 text-start text-xs"
            >
                <svg
                    aria-hidden="true"
                    class="mt-0.5 size-3.5 shrink-0"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                >
                    <circle cx="12" cy="12" r="10" />
                    <path d="M12 16v-4" />
                    <path d="M12 8h.01" />
                </svg>
                <span>{{ resolvedInfo }}</span>
            </p>
        </div>
    </component>
</template>

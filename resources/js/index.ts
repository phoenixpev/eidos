export const PACKAGE_NAME = '@eidos/laravel-forms' as const;

// Types
export * from './types';

// Engine utilities
export * from './engine/cn';
export * from './engine/id';
export * from './engine/path';
export * from './engine/evaluateCondition';
export {
    evaluateFormula,
    parseFormula,
    collectFormulaDependencies,
    FormulaError,
    type EvaluateFormulaOptions,
    type FormulaErrorCode,
} from './engine/evaluateFormula';
export { ENGINE_VERSION, ENGINE_LIMITS } from './engine/version';
export {
    evaluateConditionV2,
    collectConditionV2Dependencies,
    conditionHasRelativeDate,
} from './engine/conditions';
export {
    evaluateFormulaV2,
    evaluateFormulaAst,
    parseFormula as parseFormulaV2,
    collectFormulaDependencies as collectFormulaV2Dependencies,
    FormulaCompileError,
    FORMULA_FUNCTION_META,
    listCanonicalFunctions,
    normalizeFunctionName,
    resolveFunctionMeta,
    type FormulaFunctionMeta,
    type ParseFormulaOptions,
} from './engine/formula';
export {
    getEngineRegistry,
    CONDITION_AST_OPERATORS,
    CONDITION_LEAF_OPERATORS,
    FORMULA_FUNCTIONS,
    FORMULA_ERROR_CODES,
} from './engine/engineRegistry';
export {
    getLocaleDataFile,
    getSupportedLocales,
    resolveLocaleKey,
    getLocaleData,
} from './engine/localeData';
export {
    eq,
    isBlank,
    isTruthy,
    toNumber,
    toBool,
    trimT,
    normalizeValue,
    codePointLength,
} from './engine/values';
export {
    roundHalfAway,
    formatNumber,
    formatDisplayValue,
    canonicalNumberToString,
    valueToCanonicalString,
} from './engine/numbers';
export {
    toDate,
    addDaysToValue,
    diffDaysBetween,
    diffYearsBetween,
    formatDateValue,
    compareTemporal,
    isValidDateFormatPattern,
} from './engine/dates';
export {
    compilePortableRegex,
    testPortableRegex,
    PortableRegexError,
} from './engine/regex';
export { interpolate, type InterpolateOptions } from './engine/interpolate';
export * from './engine/clearHidden';
export * from './engine/mask';
export * from './engine/theme';
export * from './engine/stepNavigation';
export * from './engine/urlSafety';
export {
    FormHttpError,
    DEFAULT_FETCH_TIMEOUT_MS,
    CONTEXT_TOKEN_HEADER,
    FORM_BUILDER_HEADER,
    BOT_CLEARANCE_HEADER,
    SESSION_EXPIRES_HEADER,
    LOCALE_HEADER,
    SERVER_TIME_HEADER,
    PRECOGNITION_FEEDBACK_HEADER,
    MAX_PRECOGNITION_FEEDBACK_HEADER_BYTES,
    isAbortError,
    getCsrfHeaders,
    getFormHeaders,
    formFetch,
    readResponseHeader,
    parseSessionExpiresHeader,
    readSessionExpiresHeader,
    decodePrecognitionFeedbackHeader,
    normalizePrecognitionFeedback,
    isSafeActionUrl,
    resolveSafeErrorAction,
    type FormFetchOptions,
    type ResolvedErrorAction,
} from './engine/http';
export {
    DEFAULT_VALIDATION_DEBOUNCE_MS,
    createValidationCoalescer,
    type ValidationCoalescer,
    type ValidationCoalescerOptions,
} from './engine/validationCoalescer';
export * from './engine/shortcuts';
export * from './engine/csvImport';
export * from './engine/units';
export * from './engine/calendarUnits';
export {
    REDACTED_MASK,
    collectRedactedPaths,
    isEncryptedEnvelope,
    isPathRedacted,
    redactValues,
    type EncryptedEnvelope,
    type FormSchemaWithDev,
} from './engine/redact';

// Autosave drivers
export * from './drivers';

// Registry
export * from './registry/constants';
export * from './registry/createRegistry';
export * from './registry/defaults';

// Composables
export * from './composables/context';
export * from './composables/useFormBuilder';
export * from './composables/useField';
export * from './composables/useConditions';
export * from './composables/useRemoteOptions';
export * from './composables/useLookup';
export * from './composables/useAutosave';
export * from './composables/useFormModal';
export * from './composables/useFieldSpotlight';
export * from './composables/useDirtyGuard';
export * from './composables/useFormShortcuts';
export {
    buildCrossTabChannelName,
    useCrossTabSync,
    type CrossTabBroadcastPayload,
    type CrossTabSyncController,
    type UseCrossTabSyncOptions,
} from './composables/useCrossTabSync';
export {
    useFormHistory,
    type UseFormHistoryOptions,
} from './composables/useFormHistory';
export * from './composables/useFormPresence';
export * from './composables/usePartialCapture';
export {
    RECOVERABLE_ERROR_CODES,
    NON_RETRYABLE_ERROR_CODES,
    isRecoverableSessionError,
    parseServerTimeHeader,
    useSessionRecovery,
    type UseSessionRecoveryOptions,
    type UseSessionRecoveryReturn,
} from './composables/useSessionRecovery';
export {
    useFormTelemetry,
    type UseFormTelemetryOptions,
    type UseFormTelemetryReturn,
} from './composables/useFormTelemetry';
export {
    DEFAULT_POLL_INITIAL_MS,
    DEFAULT_POLL_MAX_MS,
    DEFAULT_POLL_TIMEOUT_SECONDS,
    DEFAULT_RESCAN_NOT_ALLOWED_MESSAGE,
    DEFAULT_SCAN_TIMEOUT_MESSAGE,
    deriveUploadItemState,
    isTerminalUploadStatus,
    useUploadStatus,
    type UseUploadStatusOptions,
    type UseUploadStatusReturn,
} from './composables/useUploadStatus';
export {
    DEFAULT_RECAPTCHA_DISCLOSURE,
    registerBotDriver,
    resetBotClearanceCache,
    useBotDetection,
    type FormSchemaWithBotDetection,
    type UseBotDetection,
    type UseBotDetectionOptions,
} from './composables/useBotDetection';
export {
    useFormAccess,
    type UseFormAccessOptions,
    type UseFormAccessReturn,
} from './composables/useFormAccess';
export {
    formatResendCountdown,
    useFieldVerification,
    type UseFieldVerificationOptions,
    type UseFieldVerificationReturn,
} from './composables/useFieldVerification';
export {
    DEFAULT_MAX_EXTENSIONS,
    DEFAULT_REASON_MIN_LENGTH,
    DEFAULT_REMASK_SECONDS,
    TEN_SECOND_WARNING_THRESHOLD,
    isMaskedValue,
    useMaskedField,
} from './composables/useMaskedField';
export {
    DEFAULT_VIRTUAL_ESTIMATE_SIZE,
    DEFAULT_VIRTUAL_OVERSCAN,
    DEFAULT_VIRTUAL_THRESHOLD,
    registerVirtualizer,
    useVirtualOptions,
    type UseVirtualOptionsParams,
    type UseVirtualOptionsReturn,
    type UseVirtualizerFn,
    type VirtualItemSlice,
    type VirtualizerLike,
} from './composables/useVirtualOptions';
export {
    RESUME_SESSION_SUPERSEDED_CODE,
    DEFAULT_RESUME_ENDPOINT,
    DEFAULT_RESUME_RESEND_ENDPOINT,
    getBrowserTimezone,
    useGuestResume,
    type UseGuestResumeOptions,
    type GuestResumeSendOptions,
    type GuestResumeResendOptions,
    type UseGuestResumeReturn,
} from './composables/useGuestResume';
export {
    useServerConditions,
    type UseServerConditionsOptions,
    type ServerConditionEvaluateRequest,
    type ServerConditionEvaluateResponse,
    type ServerConditionDebugEntry,
} from './composables/useServerConditions';
export {
    useRepeaterCount,
    type RepeaterShrinkBehavior,
    type PendingRepeaterShrink,
    type RepeaterHydrationExcess,
    type RepeaterCountHistoryHook,
    type RepeaterCountChangedPayload,
    type UseRepeaterCountOptions,
} from './composables/useRepeaterCount';
export {
    useTreeOptions,
    type UseTreeOptionsOptions,
    type ReadonlyTreeOptionItem,
} from './composables/useTreeOptions';
export { useCalendarUnits } from './composables/useCalendarUnits';
export {
    useUnitNumber,
    type UseUnitNumberOptions,
} from './composables/useUnitNumber';
export {
    useMorphToSelect,
    type UseMorphToSelectOptions,
} from './composables/useMorphToSelect';
export {
    useChoice,
    type UseChoiceOptions,
    type UseChoiceReturn,
} from './composables/useChoice';
export {
    CAPACITY_BECAME_FULL_MESSAGE,
    formatHoldCountdown,
    isCapacityOptionFull,
    useCapacity,
    type EchoCapacityChannelLike,
    type EchoCapacityClientLike,
    type UseCapacityOptions,
    type UseCapacityReturn,
} from './composables/useCapacity';
export {
    formatQuizFeedbackAnnouncement,
    formatQuizOutcomeLabel,
    isBlankAnswer,
    useQuiz,
    type UseQuizOptions,
    type UseQuizReturn,
} from './composables/useQuiz';
export {
    FINAL_ASSERTIVE_THRESHOLD_SECONDS,
    MIN_EXTENSION_PROMPT_SECONDS,
    computeTimerVisualState,
    formatRemainingAnnouncement,
    formatTimerDuration,
    getEffectivePromptSeconds,
    useFormTimer,
    type UseFormTimerOptions,
    type UseFormTimerReturn,
} from './composables/useFormTimer';

// Plugin
export { createFormBuilder, createFormBuilderContext } from './plugin';

// Core components
export { default as FormRenderer } from './components/core/FormRenderer.vue';
export {
    default as FormProvider,
    FORM_SLOTS_KEY,
    FORM_VIEW_MODE_KEY,
    createMergedRegistry,
    type RegistryOverrideInput,
} from './components/core/FormProvider.vue';
export { default as FormField } from './components/core/FormField.vue';
export { default as FormNode } from './components/core/FormNode.vue';
export { default as FormWizard } from './components/core/FormWizard.vue';
export {
    default as FormModal,
    FORM_MODAL_DEPTH_KEY,
    MAX_MODAL_NESTING_DEPTH,
} from './components/core/FormModal.vue';
export { default as FormView } from './components/core/FormView.vue';
export {
    default as FormClosedView,
    type FormClosedViewProps,
} from './components/core/FormClosedView.vue';
export { default as FormPresenceBanner } from './components/core/FormPresenceBanner.vue';
export { default as AutosaveBanner } from './components/core/AutosaveBanner.vue';
export { default as AutosaveStatus } from './components/core/AutosaveStatus.vue';
export { default as FormErrorSummary } from './components/core/FormErrorSummary.vue';
export {
    default as FormSkeleton,
    type FormSkeletonProps,
    type SkeletonNodeHint,
} from './components/core/FormSkeleton.vue';
export { default as FormReceiptView } from './components/core/FormReceiptView.vue';
export {
    default as FormSpamField,
    CAPTCHA_FIELD_NAMES,
    DEFAULT_CUSTOM_CAPTCHA_FIELD,
    getCaptchaFieldName,
} from './components/core/FormSpamField.vue';
export { default as FormFieldInline } from './components/core/FormFieldInline.vue';
export { default as FormOutlineSidebar } from './components/core/FormOutlineSidebar.vue';
export { default as FormBotDetection } from './components/core/FormBotDetection.vue';
export { default as FormAccessGate } from './components/core/FormAccessGate.vue';
export { default as FormIdleWarning } from './components/core/FormIdleWarning.vue';
export { default as FormReauthModal } from './components/core/FormReauthModal.vue';
export {
    default as FormSessionBanner,
    type SessionBannerKind,
} from './components/core/FormSessionBanner.vue';
export { default as FormResumeLaterDialog } from './components/core/FormResumeLaterDialog.vue';
export { default as FormResumeSupersededBanner } from './components/core/FormResumeSupersededBanner.vue';
export { default as FormReferenceDisplay } from './components/core/FormReferenceDisplay.vue';
export { default as FormClientOnly } from './components/core/FormClientOnly.vue';
export { default as FormCapacityBadge } from './components/core/FormCapacityBadge.vue';
export { default as FormQuizFeedback } from './components/core/FormQuizFeedback.vue';
export { default as FormQuizResult } from './components/core/FormQuizResult.vue';
export { default as FormTimer } from './components/core/FormTimer.vue';
export { default as FormTimerStart } from './components/core/FormTimerStart.vue';
export { default as FormTimerPause } from './components/core/FormTimerPause.vue';

// Mode components
export { default as FormFilterBar } from './components/modes/FormFilterBar.vue';
export { default as ActiveFilterChips } from './components/modes/ActiveFilterChips.vue';
export { default as FormBulkEdit } from './components/modes/FormBulkEdit.vue';
export {
    default as FormComparisonView,
    type FormComparisonRow,
    type FormComparisonStatus,
    type FormComparisonViewProps,
} from './components/modes/FormComparisonView.vue';
export { default as FormConversational } from './components/modes/FormConversational.vue';
export { default as FormSplitPreview } from './components/modes/FormSplitPreview.vue';

// Action components
export { default as ActionArea, default as FormActions } from './components/actions/ActionArea.vue';
export { default as ActionButton } from './components/actions/ActionButton.vue';
export { default as ConfirmModal } from './components/actions/ConfirmModal.vue';

// Layout components
export { default as GridLayout } from './components/layouts/GridLayout.vue';
export { default as ColumnsLayout } from './components/layouts/ColumnsLayout.vue';
export { default as FlexLayout } from './components/layouts/FlexLayout.vue';
export { default as SectionLayout } from './components/layouts/SectionLayout.vue';
export { default as FieldsetLayout } from './components/layouts/FieldsetLayout.vue';
export { default as GroupLayout } from './components/layouts/GroupLayout.vue';
export { default as TabsLayout } from './components/layouts/TabsLayout.vue';
export { default as StepLayout } from './components/layouts/StepLayout.vue';
export { default as RepeaterLayout } from './components/layouts/RepeaterLayout.vue';
export { default as TableRepeaterLayout } from './components/layouts/TableRepeaterLayout.vue';
export { default as BlockBuilderLayout } from './components/layouts/BlockBuilderLayout.vue';
export { default as QuestionPoolLayout } from './components/layouts/QuestionPoolLayout.vue';

// Shared field UI
export { default as FieldWrapper } from './components/fields/shared/FieldWrapper.vue';
export {
    default as FieldReviewBadge,
    type FieldReviewBadgeProps,
} from './components/fields/shared/FieldReviewBadge.vue';
export {
    default as FormUploadScanStatus,
    type FormUploadScanDisplayState,
    type FormUploadScanStatusProps,
} from './components/fields/shared/FormUploadScanStatus.vue';
export { default as OptionTemplateRenderer } from './components/fields/shared/OptionTemplateRenderer.vue';
export { default as RemoteOptionsFooter } from './components/fields/shared/RemoteOptionsFooter.vue';
export { default as FormFieldVerification } from './components/fields/shared/FormFieldVerification.vue';
export {
    default as FormMaskedValue,
    type FormMaskedValueProps,
} from './components/fields/shared/FormMaskedValue.vue';
export { default as FormScale } from './components/fields/shared/FormScale.vue';

// Display elements
export { default as AlertElement } from './components/fields/display/AlertElement.vue';
export { default as HeadingElement } from './components/fields/display/HeadingElement.vue';
export { default as ParagraphElement } from './components/fields/display/ParagraphElement.vue';
export { default as DividerElement } from './components/fields/display/DividerElement.vue';
export { default as SummaryElement } from './components/fields/display/SummaryElement.vue';

// Field components
export { default as TextField } from './components/fields/TextField.vue';
export { default as PasswordField } from './components/fields/PasswordField.vue';
export { default as TextareaField } from './components/fields/TextareaField.vue';
export { default as NumberField } from './components/fields/NumberField.vue';
export { default as CurrencyField } from './components/fields/CurrencyField.vue';
export { default as HiddenField } from './components/fields/HiddenField.vue';
export { default as SelectField } from './components/fields/SelectField.vue';
export { default as MultiSelectField } from './components/fields/MultiSelectField.vue';
export { default as ComboboxField } from './components/fields/ComboboxField.vue';
export { default as CheckboxField } from './components/fields/CheckboxField.vue';
export { default as CheckboxGroupField } from './components/fields/CheckboxGroupField.vue';
export { default as RadioGroupField } from './components/fields/RadioGroupField.vue';
export { default as ToggleField } from './components/fields/ToggleField.vue';
export { default as SegmentedControlField } from './components/fields/SegmentedControlField.vue';
export { default as TagInputField } from './components/fields/TagInputField.vue';
export { default as DatePickerField } from './components/fields/DatePickerField.vue';
export { default as TimePickerField } from './components/fields/TimePickerField.vue';
export { default as DateTimePickerField } from './components/fields/DateTimePickerField.vue';
export { default as DateRangePickerField } from './components/fields/DateRangePickerField.vue';
export { default as FileUploadField } from './components/fields/FileUploadField.vue';
export { default as ImageUploadField } from './components/fields/ImageUploadField.vue';
export {
    default as CalculatedField,
    type CalculatedDisplayFormat,
    type CalculatedFieldProps,
} from './components/fields/CalculatedField.vue';
export { default as TreeSelectField } from './components/fields/TreeSelectField.vue';
export { default as DurationField } from './components/fields/DurationField.vue';
export { default as MonthPickerField } from './components/fields/MonthPickerField.vue';
export { default as YearPickerField } from './components/fields/YearPickerField.vue';
export { default as WeekPickerField } from './components/fields/WeekPickerField.vue';
export { default as UnitNumberField } from './components/fields/UnitNumberField.vue';
export { default as MorphToSelectField } from './components/fields/MorphToSelectField.vue';

// Wave 4F UX & AI composables
export * from './composables/useAiSuggestions';
export * from './composables/useAiExtraction';
export * from './composables/useTaskList';
export * from './composables/useReturnToReview';
export * from './composables/useDownstreamWarning';
export * from './composables/useEmbedBridge';
export * from './composables/useBranding';
export * from './composables/useLocale';
export * from './composables/useConflictResolution';
export * from './composables/useFilterPresets';
export * from './composables/useAnalytics';

// Wave 4F AI components
export { default as FormAiSuggestion } from './components/ai/FormAiSuggestion.vue';
export { default as FormAiReviewDialog } from './components/ai/FormAiReviewDialog.vue';
export { default as FormAiConsentNotice } from './components/ai/FormAiConsentNotice.vue';

// Wave 4F UX components
export { default as FormTaskList } from './components/ux/FormTaskList.vue';
export { default as FormTaskListItem } from './components/ux/FormTaskListItem.vue';
export { default as FormTaskStatusTag } from './components/ux/FormTaskStatusTag.vue';
export { default as FormTaskCheckAnswers } from './components/ux/FormTaskCheckAnswers.vue';
export { default as FormTaskCompletionQuestion } from './components/ux/FormTaskCompletionQuestion.vue';
export { default as FormReviewSummary } from './components/ux/FormReviewSummary.vue';
export { default as FormDownstreamClearDialog } from './components/ux/FormDownstreamClearDialog.vue';
export { default as FormBlankPrintButton } from './components/ux/FormBlankPrintButton.vue';
export { default as FormBrandLogo } from './components/ux/FormBrandLogo.vue';
export { default as FormLocaleSwitcher } from './components/ux/FormLocaleSwitcher.vue';
export { default as FormConflictResolver } from './components/ux/FormConflictResolver.vue';
export { default as FormFilterPresets } from './components/ux/FormFilterPresets.vue';
export { default as FormLazyNode } from './components/ux/FormLazyNode.vue';

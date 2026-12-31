<script lang="ts">
import { defineAsyncComponent } from 'vue';

const AsyncFormDebugInspector = defineAsyncComponent(
    () => import('../dev/FormDebugInspector.vue'),
);
const AsyncFormBotDetection = defineAsyncComponent(
    () => import('./FormBotDetection.vue'),
);
const AsyncFormIdleWarning = defineAsyncComponent(
    () => import('./FormIdleWarning.vue'),
);
const AsyncFormReauthModal = defineAsyncComponent(
    () => import('./FormReauthModal.vue'),
);
const AsyncFormSessionBanner = defineAsyncComponent(
    () => import('./FormSessionBanner.vue'),
);
</script>

<script setup lang="ts">
import {
    computed,
    nextTick,
    provide,
    shallowRef,
    useSlots,
    useTemplateRef,
    watch,
    type Component,
} from 'vue';
import {
    provideFormBuilderPlugin,
    provideFormRuntime,
    provideHeadingLevel,
    useFormBuilderRegistry,
} from '../../composables/context';
import { useFieldSpotlight } from '../../composables/useFieldSpotlight';
import { useFormBuilder } from '../../composables/useFormBuilder';
import { useFormShortcuts } from '../../composables/useFormShortcuts';
import { useTaskList } from '../../composables/useTaskList';
import { cn } from '../../engine/cn';
import { collectFieldNodes, isPlainObject } from '../../engine/path';
import {
    ACTION_VARIANT_CLASSES,
    DENSITY_CLASSES,
    THEME_PRESET_CLASSES,
    resolveGapClass,
    resolveGridColsClass,
} from '../../engine/theme';
import { DATA_SLOT, DEFAULT_BASE_HEADING_LEVEL } from '../../registry/constants';
import type {
    ContainerSchema,
    Density,
    FormBuilderEvents,
    FormOutlineSidebarConfig,
    FormSchema,
    FormSubmitMode,
    SchemaNode,
    ThemeConfig,
    ThemePreset,
} from '../../types';
import type { ResolvedTaskItem } from '../../types/ux';
import ActionArea from '../actions/ActionArea.vue';
import ConfirmModal from '../actions/ConfirmModal.vue';
import FormBulkEdit from '../modes/FormBulkEdit.vue';
import FormComparisonView from '../modes/FormComparisonView.vue';
import FormConversational from '../modes/FormConversational.vue';
import FormFilterBar from '../modes/FormFilterBar.vue';
import FormSplitPreview from '../modes/FormSplitPreview.vue';
import FormTaskList from '../ux/FormTaskList.vue';
import AutosaveBanner from './AutosaveBanner.vue';
import AutosaveStatus from './AutosaveStatus.vue';
import FormClosedView from './FormClosedView.vue';
import FormErrorSummary from './FormErrorSummary.vue';
import FormModal from './FormModal.vue';
import FormNode from './FormNode.vue';
import FormOutlineSidebar from './FormOutlineSidebar.vue';
import FormPresenceBanner from './FormPresenceBanner.vue';
import FormQuizResult from './FormQuizResult.vue';
import FormReceiptView from './FormReceiptView.vue';
import FormResumeLaterDialog from './FormResumeLaterDialog.vue';
import FormResumeSupersededBanner from './FormResumeSupersededBanner.vue';
import FormSpamField from './FormSpamField.vue';
import FormTimer from './FormTimer.vue';
import FormTimerPause from './FormTimerPause.vue';
import FormTimerStart from './FormTimerStart.vue';
import {
    FORM_SLOTS_KEY,
    FORM_VIEW_MODE_KEY,
    createMergedRegistry,
    handleFormSubmit,
} from './FormProvider.vue';
import FormView from './FormView.vue';
import FormWizard from './FormWizard.vue';

const props = withDefaults(
    defineProps<{
        schema: FormSchema;
        components?: Record<string, Component>;
        fields?: Record<string, Component>;
        display?: Record<string, Component>;
        layouts?: Record<string, Component>;
        actions?: Record<string, Component>;
        theme?: Partial<ThemeConfig>;
        baseHeadingLevel?: number;
        open?: boolean;
        title?: string;
        description?: string;
        referenceUpdatedAt?: string | null;
        recordIds?: (string | number)[];
        submitMode?: FormSubmitMode;
    }>(),
    {
        components: undefined,
        fields: undefined,
        display: undefined,
        layouts: undefined,
        actions: undefined,
        theme: undefined,
        baseHeadingLevel: DEFAULT_BASE_HEADING_LEVEL,
        open: undefined,
        title: undefined,
        description: undefined,
        referenceUpdatedAt: null,
        recordIds: () => [],
        submitMode: undefined,
    },
);

const emit = defineEmits<
    FormBuilderEvents & {
        'update:open': [value: boolean];
        close: [];
    }
>();

const slots = useSlots();
const parentRegistry = useFormBuilderRegistry();
const mergedRegistry = createMergedRegistry(parentRegistry, {
    components: props.components,
    fields: props.fields,
    display: props.display,
    layouts: props.layouts,
    actions: props.actions,
    theme: props.theme,
});

provideFormBuilderPlugin({ registry: mergedRegistry });
provide(FORM_SLOTS_KEY, slots);
provide(
    FORM_VIEW_MODE_KEY,
    computed(
        () =>
            props.schema.mode === 'view' ||
            props.schema.mode === 'comparison' ||
            props.schema.availability?.open === false,
    ),
);

provideHeadingLevel(
    () => props.baseHeadingLevel ?? props.theme?.baseHeadingLevel ?? DEFAULT_BASE_HEADING_LEVEL,
);

const internalOpen = shallowRef<boolean>(props.open ?? true);

watch(
    () => props.open,
    (next) => {
        if (next !== undefined) {
            internalOpen.value = next;
        }
    },
);

function handleModalOpenChange(nextOpen: boolean): void {
    internalOpen.value = nextOpen;
    emit('update:open', nextOpen);
    if (!nextOpen) {
        emit('close');
    }
}

const runtime = useFormBuilder(() => props.schema, {
    referenceUpdatedAt: () => props.referenceUpdatedAt ?? null,
    submitMode: () => props.submitMode ?? 'inertia',
    onCloseModal: () => handleModalOpenChange(false),
    onEvent: (event, ...args) => {
        switch (event) {
            case 'field-change':
                emit('field-change', args[0] as FormBuilderEvents['field-change'][0]);
                break;
            case 'step-change':
                emit('step-change', args[0] as FormBuilderEvents['step-change'][0]);
                break;
            case 'step-early-end':
                emit('step-early-end', args[0] as FormBuilderEvents['step-early-end'][0]);
                break;
            case 'validation-failed':
                emit('validation-failed', args[0] as FormBuilderEvents['validation-failed'][0]);
                break;
            case 'warnings-received':
                emit('warnings-received', args[0] as FormBuilderEvents['warnings-received'][0]);
                break;
            case 'error-action':
                emit('error-action', args[0] as FormBuilderEvents['error-action'][0]);
                break;
            case 'draft-saved':
                emit('draft-saved', args[0] as FormBuilderEvents['draft-saved'][0]);
                break;
            case 'autosave-status':
                emit('autosave-status', args[0] as FormBuilderEvents['autosave-status'][0]);
                break;
            case 'remote-loaded':
                emit('remote-loaded', args[0] as FormBuilderEvents['remote-loaded'][0]);
                break;
            case 'submit-success':
                emit('submit-success', args[0] as FormBuilderEvents['submit-success'][0]);
                break;
            case 'lookup-completed':
                emit('lookup-completed', args[0] as FormBuilderEvents['lookup-completed'][0]);
                break;
            case 'option-created':
                emit('option-created', args[0] as FormBuilderEvents['option-created'][0]);
                break;
            case 'submit-error':
                emit('submit-error', args[0] as FormBuilderEvents['submit-error'][0]);
                break;
            case 'shortcut-triggered':
                emit('shortcut-triggered', args[0] as FormBuilderEvents['shortcut-triggered'][0]);
                break;
            case 'cross-tab-update':
                emit('cross-tab-update', args[0] as FormBuilderEvents['cross-tab-update'][0]);
                break;
            case 'receipt-shown':
                emit('receipt-shown', args[0] as FormBuilderEvents['receipt-shown'][0]);
                break;
            case 'review-comment':
                emit('review-comment', args[0] as FormBuilderEvents['review-comment'][0]);
                break;
            case 'review-status':
                emit('review-status', args[0] as FormBuilderEvents['review-status'][0]);
                break;
            case 'field-revealed':
                emit('field-revealed', args[0] as FormBuilderEvents['field-revealed'][0]);
                break;
            case 'field-remasked':
                emit('field-remasked', args[0] as FormBuilderEvents['field-remasked'][0]);
                break;
            case 'bot-status':
                emit('bot-status', args[0] as FormBuilderEvents['bot-status'][0]);
                break;
            case 'bot-challenge':
                emit('bot-challenge', args[0] as FormBuilderEvents['bot-challenge'][0]);
                break;
            case 'bot-blocked':
                emit('bot-blocked', args[0] as FormBuilderEvents['bot-blocked'][0]);
                break;
            case 'session-expired':
                emit('session-expired', args[0] as FormBuilderEvents['session-expired'][0]);
                break;
            case 'engine-mismatch':
                emit('engine-mismatch', args[0] as FormBuilderEvents['engine-mismatch'][0]);
                break;
            case 'resume-link-sent':
                emit('resume-link-sent', args[0] as FormBuilderEvents['resume-link-sent'][0]);
                break;
            case 'resume-superseded':
                emit('resume-superseded', args[0] as FormBuilderEvents['resume-superseded'][0]);
                break;
            case 'payment-status':
                emit('payment-status', args[0] as FormBuilderEvents['payment-status'][0]);
                break;
            case 'capture-state':
                emit('capture-state', args[0] as FormBuilderEvents['capture-state'][0]);
                break;
            case 'capture-error':
                emit('capture-error', args[0] as FormBuilderEvents['capture-error'][0]);
                break;
            case 'annotation-saved':
                emit('annotation-saved', args[0] as FormBuilderEvents['annotation-saved'][0]);
                break;
            case 'upload-status':
                emit('upload-status', args[0] as FormBuilderEvents['upload-status'][0]);
                break;
            case 'exclusive-cleared':
                emit('exclusive-cleared', args[0] as FormBuilderEvents['exclusive-cleared'][0]);
                break;
            case 'capacity-updated':
                emit('capacity-updated', args[0] as FormBuilderEvents['capacity-updated'][0]);
                break;
            case 'capacity-hold-changed':
                emit(
                    'capacity-hold-changed',
                    args[0] as FormBuilderEvents['capacity-hold-changed'][0],
                );
                break;
            case 'quiz-answer-checked':
                emit(
                    'quiz-answer-checked',
                    args[0] as FormBuilderEvents['quiz-answer-checked'][0],
                );
                break;
            case 'quiz-graded':
                emit('quiz-graded', args[0] as FormBuilderEvents['quiz-graded'][0]);
                break;
            case 'timer-started':
                emit('timer-started', args[0] as FormBuilderEvents['timer-started'][0]);
                break;
            case 'timer-warning':
                emit('timer-warning', args[0] as FormBuilderEvents['timer-warning'][0]);
                break;
            case 'timer-extended':
                emit('timer-extended', args[0] as FormBuilderEvents['timer-extended'][0]);
                break;
            case 'timer-paused':
                emit('timer-paused', args[0] as FormBuilderEvents['timer-paused'][0]);
                break;
            case 'timer-resumed':
                emit('timer-resumed', args[0] as FormBuilderEvents['timer-resumed'][0]);
                break;
            case 'timer-expired':
                emit('timer-expired', args[0] as FormBuilderEvents['timer-expired'][0]);
                break;
        }
    },
});

provideFormRuntime(runtime);

const formEl = useTemplateRef<HTMLFormElement>('formEl');

useFormShortcuts({
    target: formEl,
    runtime,
});

useFieldSpotlight({
    runtime,
    root: formEl,
});

const activeReceipt = computed(() => runtime.receipt.value);
const primaryTimer = computed(() => runtime.timer?.primaryTimer.value ?? null);
const timerSpec = computed(() => {
    const raw = props.schema.timers;
    if (!raw || !runtime.timer) {
        return null;
    }
    return {
        startOn: raw.startOn ?? 'render',
        adjustable: raw.adjustable ?? null,
        timers: [...runtime.timer.timers.value],
        baseEndpoint: raw.baseEndpoint ?? raw.endpoint ?? null,
    };
});
const showTimerStartGate = computed<boolean>(() =>
    Boolean(
        timerSpec.value &&
            timerSpec.value.startOn === 'start_button' &&
            primaryTimer.value?.status === 'pending',
    ),
);
const showPrimaryTimer = computed<boolean>(() =>
    Boolean(
        primaryTimer.value &&
            primaryTimer.value.status !== 'pending' &&
            primaryTimer.value.status !== 'submitted',
    ),
);
const activeStepTimer = computed(() => {
    const stepName = runtime.activeStep.value;
    if (!stepName || !runtime.timer) {
        return null;
    }
    return runtime.timer.getTimer(`step:${stepName}`);
});
const showTimerPauseGate = computed<boolean>(() =>
    Boolean(primaryTimer.value && primaryTimer.value.status === 'paused'),
);

watch(showTimerPauseGate, async (paused, wasPaused) => {
    if (wasPaused && !paused) {
        await nextTick();
        const form = formEl.value;
        if (!form) {
            return;
        }
        const candidates = form.querySelectorAll<HTMLElement>(
            'input:not([disabled]):not([tabindex="-1"]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), button:not([disabled]), a[href]',
        );
        for (const candidate of candidates) {
            if (
                !candidate.closest('[data-slot="bot-honeypot"]') &&
                !candidate.closest('[data-slot="form-timer"]')
            ) {
                candidate.focus();
                return;
            }
        }
        form.focus();
    }
});
const remoteTabUpdate = computed(() => runtime.remoteTabUpdate.value);
const crossTabInfoIcon = computed(() => mergedRegistry.resolveIcon('info'));

const crossTabBannerMessage = computed<string>(() => {
    switch (remoteTabUpdate.value?.type) {
        case 'draft_saved':
            return 'A newer draft was saved in another tab.';
        case 'form_submitted':
            return 'This form was submitted in another tab.';
        default:
            return 'This form was updated in another tab.';
    }
});

const crossTabApplyLabel = computed<string>(() =>
    remoteTabUpdate.value?.type === 'draft_saved' ? 'Load draft' : 'Apply update',
);

const canApplyCrossTabUpdate = computed<boolean>(() => {
    const message = remoteTabUpdate.value;
    if (!message) {
        return false;
    }
    if (message.type === 'draft_saved') {
        return typeof message.draftId === 'string' && message.draftId.length > 0;
    }
    if (message.type === 'autosave_updated') {
        return isPlainObject(message.values);
    }
    return false;
});

const crossTabButtonBase =
    'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2';

function handleNewSubmission(): void {
    runtime.clearReceipt();
    runtime.reset();
}

const pendingConfirmAction = computed(() => runtime.pendingConfirmAction.value);

const isPendingConfirmLoading = computed<boolean>(() => {
    const action = pendingConfirmAction.value;
    if (!action) {
        return false;
    }
    if (action.type === 'submit' || (action.type === 'custom' && action.url)) {
        return runtime.submitting.value;
    }
    if (action.type === 'save_draft' || action.type === 'discard_draft') {
        return runtime.savingDraft.value;
    }
    if (action.type === 'next_step') {
        return runtime.validating.value;
    }
    return false;
});

function handleConfirmOpenChange(nextOpen: boolean): void {
    if (!nextOpen) {
        runtime.cancelPendingAction();
    }
}

function handleConfirmPendingAction(): void {
    void runtime.confirmPendingAction();
}

const effectivePreset = computed<ThemePreset>(
    () => props.theme?.preset ?? props.schema.ui.theme ?? 'default',
);

const effectiveDensity = computed<Density>(
    () => props.theme?.density ?? props.schema.ui.density ?? 'comfortable',
);

const rootClasses = computed<string>(() =>
    cn(
        THEME_PRESET_CLASSES[effectivePreset.value].root,
        DENSITY_CLASSES[effectiveDensity.value].textSize,
        DENSITY_CLASSES[effectiveDensity.value].formGap,
        'print:bg-white print:text-black',
    ),
);

const gridClasses = computed<string>(() =>
    cn(
        'grid',
        resolveGridColsClass(props.schema.ui.columns),
        resolveGapClass(props.schema.ui.gap),
    ),
);

const actionPosition = computed(() => props.schema.actions.position);
const showHeaderActions = computed(
    () => actionPosition.value === 'header' || actionPosition.value === 'both',
);
const showFooterActions = computed(
    () =>
        actionPosition.value === 'footer' ||
        actionPosition.value === 'footer_sticky' ||
        actionPosition.value === 'both',
);
const isCustomActions = computed(() => actionPosition.value === 'custom');

const formNoValidate = computed<boolean>(
    () => props.schema.validation?.validationMode !== 'browser',
);
const engineMismatch = computed<boolean>(() => runtime.engineMismatch?.value === true);
const resumeSuperseded = computed<boolean>(() => runtime.guestResume?.superseded.value === true);
const guestResumeEnabled = computed<boolean>(() => props.schema.guestResume?.enabled === true);

function handleResumeReload(): void {
    if (typeof window !== 'undefined' && typeof window.location?.reload === 'function') {
        window.location.reload();
    }
}

function handleResumeDialogOpenChange(nextOpen: boolean): void {
    if (!nextOpen) {
        runtime.guestResume?.closeDialog();
    }
}

function handleResumeDialogSubmit(payload: { email: string; reminderConsent: boolean }): void {
    void runtime.guestResume?.send(payload.email || undefined, {
        reminderConsent: payload.reminderConsent,
    });
}

function handleResumeDifferentEmail(): void {
    runtime.guestResume?.reset({ clearBound: true });
}

const closedAvailability = computed(() =>
    props.schema.availability && props.schema.availability.open === false
        ? props.schema.availability
        : null,
);

const hasSessionConfig = computed<boolean>(() => Boolean(props.schema.session));
const sessionBannerKind = computed(() => runtime.sessionRecovery?.bannerKind.value ?? null);
const sessionIdleOpen = computed<boolean>(() => runtime.sessionRecovery?.idleWarningOpen.value ?? false);
const sessionIdleSeconds = computed<number>(
    () => runtime.sessionRecovery?.idleSecondsRemaining.value ?? 0,
);
const sessionKeepalivePending = computed<boolean>(
    () => runtime.sessionRecovery?.keepalivePending.value ?? false,
);
const sessionReauthOpen = computed<boolean>(() => runtime.sessionRecovery?.reauthOpen.value ?? false);
const sessionPopupBlocked = computed<boolean>(
    () => runtime.sessionRecovery?.popupBlocked.value ?? false,
);
const sessionResubmitConfirm = computed<boolean>(
    () => runtime.sessionRecovery?.resubmitConfirm.value ?? false,
);

const idleDraftSaved = shallowRef(false);
const reauthReturnFocusTo = shallowRef<HTMLElement | null>(null);

watch(sessionIdleOpen, (isOpen) => {
    if (!isOpen) {
        idleDraftSaved.value = false;
    }
});

watch(sessionReauthOpen, (isOpen, wasOpen) => {
    if (isOpen && !wasOpen) {
        const active = typeof document !== 'undefined' ? document.activeElement : null;
        reauthReturnFocusTo.value =
            active instanceof HTMLElement &&
            active !== document.body &&
            active !== document.documentElement &&
            !active.hasAttribute('disabled')
                ? active
                : formEl.value;
    }
});

function handleSessionBannerAction(): void {
    if (
        (sessionBannerKind.value === 'schema-changed' || sessionBannerKind.value === 'mismatch') &&
        typeof window !== 'undefined'
    ) {
        window.location.reload();
    }
}

async function handleSessionBannerDismiss(): Promise<void> {
    runtime.sessionRecovery?.dismissBanner();
    await nextTick();
    const form = formEl.value;
    if (!form) {
        return;
    }
    const candidates = form.querySelectorAll<HTMLElement>(
        'input:not([disabled]):not([tabindex="-1"]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), button:not([disabled]), a[href]',
    );
    for (const candidate of candidates) {
        if (!candidate.closest('[data-slot="bot-honeypot"]')) {
            candidate.focus();
            return;
        }
    }
    form.focus();
}

async function handleIdleSaveDraft(): Promise<void> {
    idleDraftSaved.value = false;
    const saved = await runtime.saveDraft();
    if (saved !== null) {
        idleDraftSaved.value = true;
    }
}

function handleReauthOpenChange(nextOpen: boolean): void {
    if (!nextOpen) {
        runtime.sessionRecovery?.cancelReauth();
    }
}

function handleReauthSuccess(): void {
    void runtime.sessionRecovery?.completeReauth();
}

function handleReauthResubmit(): void {
    runtime.sessionRecovery?.dismissResubmit();
    void runtime.submit();
}

function handleReauthRetryPopup(): void {
    void runtime.sessionRecovery?.startReauth();
}

const isComparisonMode = computed<boolean>(() => props.schema.mode === 'comparison');

const isTaskListMode = computed<boolean>(() => props.schema.mode === 'task_list');

const requiredFieldPaths = computed<string[]>(() => {
    if (!isTaskListMode.value) {
        return [];
    }
    return collectFieldNodes(props.schema.schema)
        .filter((field) => field.required)
        .map((field) => field.path);
});

const taskList = useTaskList({
    schema: () => (isTaskListMode.value ? (props.schema.taskList ?? null) : null),
    values: () => runtime.values,
    initialValues: () => runtime.initialValues.value,
    requiredPaths: () => requiredFieldPaths.value,
    errors: () => runtime.errors.value,
    variables: () => runtime.computedVariables.value,
    validateTask: async (_taskName, fieldPaths) => {
        if (fieldPaths.length === 0) {
            return true;
        }
        return runtime.validateFields(fieldPaths);
    },
});

const taskContainerMap = computed<Map<string, ContainerSchema>>(() => {
    const map = new Map<string, ContainerSchema>();
    if (!isTaskListMode.value) {
        return map;
    }
    const visit = (nodes: readonly SchemaNode[]): void => {
        for (const node of nodes) {
            if (node.nodeType !== 'container') {
                continue;
            }
            if (node.component === 'task') {
                map.set(node.name, node);
            } else {
                visit(node.children);
            }
        }
    };
    visit(props.schema.schema);
    return map;
});

const activeTaskContainer = computed<ContainerSchema | null>(() => {
    const name = taskList.activeTask.value;
    if (!name) {
        return null;
    }
    return taskContainerMap.value.get(name) ?? null;
});

const activeTaskNodes = computed<SchemaNode[]>(() => {
    const task = activeTaskContainer.value;
    if (!task) {
        return [];
    }
    const pageName = taskList.activePage.value;
    if (pageName) {
        const matchedStep = task.children.find(
            (child) => child.nodeType === 'container' && child.component === 'step' && child.name === pageName,
        );
        if (matchedStep) {
            return [matchedStep];
        }
    }
    return task.children;
});

const incompleteTaskItems = computed<ResolvedTaskItem[]>(() => {
    const map = taskList.tasks.value;
    return taskList.incompleteRequired.value
        .map((name) => map[name])
        .filter((item): item is ResolvedTaskItem => Boolean(item));
});

async function handleTaskSaveAndReturn(): Promise<void> {
    const name = taskList.activeTask.value;
    if (!name) {
        return;
    }
    const ok = await taskList.markComplete(name, true);
    if (ok) {
        taskList.returnToHub();
    }
}

function handleTaskListSubmit(): void {
    const result = taskList.attemptSubmit();
    if (!result.allowed) {
        return;
    }
    handleFormSubmit(runtime);
}

const isViewOrComparisonMode = computed<boolean>(
    () => props.schema.mode === 'view' || props.schema.mode === 'comparison',
);

const comparisonLabels = computed<Record<string, string>>(() => {
    if (!isComparisonMode.value) {
        return {};
    }
    const labels: Record<string, string> = {};
    for (const field of collectFieldNodes(props.schema.schema, { includeRepeaters: false })) {
        if (field.path && field.label) {
            labels[field.path] = field.label;
        }
    }
    return labels;
});

const presencePeers = computed(() => runtime.presence?.peers.value ?? []);
const presenceSoftLockedFields = computed(() => runtime.softLockedFields?.value ?? []);
const presenceActiveEditors = computed(() => runtime.presence?.activeEditorsByField.value);
const presenceFieldLabels = computed<Record<string, string>>(() => {
    if (!props.schema.presence?.enabled) {
        return {};
    }
    const labels: Record<string, string> = {};
    for (const field of collectFieldNodes(props.schema.schema, { includeRepeaters: false })) {
        if (field.path && field.label) {
            labels[field.path] = field.label;
        }
    }
    return labels;
});

const isModalMode = computed<boolean>(
    () => props.schema.mode === 'modal' || props.schema.mode === 'slide_over',
);

const isSplitPreview = computed<boolean>(
    () => props.schema.ui.layout === 'split_preview',
);

const splitPreviewConfig = computed(() => props.schema.ui.splitPreview);

const outlineSidebarConfig = computed<FormOutlineSidebarConfig>(() => {
    const raw = props.schema.ui.outlineSidebar;
    if (typeof raw === 'boolean') {
        return { enabled: raw, position: 'right' };
    }
    if (raw && typeof raw === 'object') {
        return {
            enabled: raw.enabled === true,
            position: raw.position === 'left' ? 'left' : 'right',
        };
    }
    return { enabled: false, position: 'right' };
});

function hasVisibleSection(nodes: FormSchema['schema']): boolean {
    for (const node of nodes) {
        if (node.nodeType !== 'container') {
            continue;
        }
        if (
            node.component === 'repeater' ||
            node.component === 'table_repeater' ||
            node.component === 'block_builder' ||
            node.component === 'step'
        ) {
            continue;
        }
        if (node.component === 'section') {
            if (runtime.getContainerState(node).visible) {
                return true;
            }
            continue;
        }
        if (runtime.getContainerState(node).visible && hasVisibleSection(node.children)) {
            return true;
        }
    }
    return false;
}

const showOutlineSidebar = computed<boolean>(
    () =>
        props.schema.mode === 'single_page' &&
        outlineSidebarConfig.value.enabled &&
        !isSplitPreview.value &&
        hasVisibleSection(props.schema.schema),
);

const filterConfig = computed(() => props.schema.ui.filter);
const conversationalConfig = computed(() => props.schema.ui.conversational);
const hasPreviewSlot = computed<boolean>(() => Boolean(slots.preview));

function handleHoneypotUpdate(value: string): void {
    runtime.setHoneypotValue?.(value);
}

function handleCaptchaTokenUpdate(token: string): void {
    runtime.setCaptchaToken?.(token);
}

function hasStepContainer(nodes: FormSchema['schema']): boolean {
    for (const node of nodes) {
        if (node.nodeType === 'container') {
            if (node.component === 'step' || hasStepContainer(node.children)) {
                return true;
            }
        }
    }
    return false;
}

const hasSteps = computed<boolean>(() => hasStepContainer(props.schema.schema));

const isInspectorActive = computed<boolean>(
    () => props.schema.dev?.inspectorEnabled === true && !isComparisonMode.value,
);

const slotScope = computed(() => ({
    form: runtime,
    state: runtime.formState.value,
    submit: runtime.submit,
    processing: runtime.submitting.value,
    validating: runtime.validating.value,
    isDirty: runtime.isDirty.value,
    errors: runtime.errors.value,
    reset: runtime.reset,
    saveDraft: runtime.saveDraft,
}));

defineExpose({
    runtime,
    submit: runtime.submit,
    reset: runtime.reset,
    saveDraft: runtime.saveDraft,
});
</script>

<template>
    <div
        v-if="closedAvailability"
        :data-form-id="props.schema.id"
        :data-form-state="runtime.formState.value"
        :data-slot="DATA_SLOT.formRoot"
        :data-theme="effectivePreset"
        :data-density="effectiveDensity"
        :class="rootClasses"
    >
        <FormClosedView
            :availability="closedAvailability"
            :base-heading-level="props.baseHeadingLevel"
        />
    </div>

    <div
        v-else-if="isComparisonMode"
        :data-form-id="props.schema.id"
        :data-form-state="runtime.formState.value"
        :data-slot="DATA_SLOT.formRoot"
        :data-theme="effectivePreset"
        :data-density="effectiveDensity"
        :class="rootClasses"
    >
        <FormComparisonView
            :original-values="props.schema.originalValues ?? {}"
            :proposed-values="props.schema.proposedValues ?? {}"
            :labels="comparisonLabels"
            :base-heading-level="props.baseHeadingLevel"
        />
    </div>

    <div
        v-else-if="props.schema.mode === 'view'"
        :data-form-id="props.schema.id"
        :data-form-state="runtime.formState.value"
        :data-slot="DATA_SLOT.formRoot"
        :data-theme="effectivePreset"
        :data-density="effectiveDensity"
        :class="rootClasses"
    >
        <FormView />
    </div>

    <FormModal
        v-else-if="isModalMode"
        :open="internalOpen"
        :schema="props.schema"
        :mode="props.schema.mode === 'slide_over' ? 'slide_over' : 'modal'"
        :size="props.schema.ui.modal.size"
        :side="props.schema.ui.modal.side"
        :title="props.title"
        :description="props.description"
        :hide-title="props.schema.ui.modal.hideTitle"
        :dirty-guard="props.schema.ui.dirtyGuard"
        @update:open="handleModalOpenChange"
    >
        <div v-if="activeReceipt" :class="rootClasses">
            <FormQuizResult
                v-if="activeReceipt.quizResult"
                :result="activeReceipt.quizResult"
                :base-heading-level="props.baseHeadingLevel"
                :auto-focus="true"
                @retry="handleNewSubmission"
            />
            <FormReceiptView
                v-else
                :receipt="activeReceipt"
                :context-token="runtime.contextToken.value"
                @new-submission="handleNewSubmission"
            />
        </div>

        <form
            v-else
            ref="formEl"
            tabindex="-1"
            :data-form-id="props.schema.id"
            :data-form-state="runtime.formState.value"
            :data-slot="DATA_SLOT.formRoot"
            :data-theme="effectivePreset"
            :data-density="effectiveDensity"
            :class="rootClasses"
            :novalidate="formNoValidate"
            @submit.prevent="handleFormSubmit(runtime)"
        >
            <div
                v-if="engineMismatch"
                role="alert"
                data-slot="engine-mismatch-banner"
                class="flex flex-col gap-3 rounded-[var(--radius-fb-card)] border border-fb-warning/40 bg-fb-warning/10 px-4 py-3 text-start text-sm text-fb-foreground sm:flex-row sm:items-center sm:justify-between print:hidden"
            >
                <p class="font-medium">
                    This form has been updated and needs to reload before you continue.
                </p>
                <button
                    type="button"
                    data-slot="engine-mismatch-reload"
                    :class="cn(crossTabButtonBase, ACTION_VARIANT_CLASSES.outline, 'shrink-0')"
                    @click="handleResumeReload"
                >
                    Reload
                </button>
            </div>

            <FormResumeSupersededBanner
                v-if="resumeSuperseded"
                @reload="handleResumeReload"
            />

            <FormPresenceBanner
                v-if="props.schema.presence?.enabled"
                :peers="presencePeers"
                :soft-locked-fields="presenceSoftLockedFields"
                :active-editors-by-field="presenceActiveEditors"
                :field-labels="presenceFieldLabels"
            />

            <AsyncFormSessionBanner
                v-if="hasSessionConfig || sessionBannerKind !== null"
                :kind="sessionBannerKind"
                :dismissible="sessionBannerKind === 'error' || sessionBannerKind === 'popup-blocked'"
                @action="handleSessionBannerAction"
                @dismiss="handleSessionBannerDismiss"
            />

            <div
                v-if="remoteTabUpdate"
                :data-slot="DATA_SLOT.crossTabBanner"
                :data-event-type="remoteTabUpdate.type"
                role="status"
                aria-live="polite"
                class="flex flex-col gap-3 rounded-[var(--radius-fb-card)] border border-fb-primary/40 bg-fb-surface-muted px-4 py-3 text-sm text-fb-foreground sm:flex-row sm:items-center sm:justify-between print:hidden"
            >
                <div class="flex items-start gap-2.5 text-start">
                    <component
                        :is="crossTabInfoIcon"
                        v-if="crossTabInfoIcon"
                        class="mt-0.5 size-4 shrink-0 text-fb-primary"
                        aria-hidden="true"
                    />
                    <svg
                        v-else
                        class="mt-0.5 size-4 shrink-0 text-fb-primary"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        aria-hidden="true"
                    >
                        <circle cx="12" cy="12" r="9" />
                        <path d="M12 16v-4m0-4h.01" stroke-linecap="round" />
                    </svg>
                    <p class="font-medium">{{ crossTabBannerMessage }}</p>
                </div>
                <div class="flex shrink-0 items-center gap-2">
                    <button
                        v-if="canApplyCrossTabUpdate"
                        type="button"
                        data-cross-tab-action="apply"
                        :class="cn(crossTabButtonBase, ACTION_VARIANT_CLASSES.primary)"
                        @click="runtime.applyRemoteTabUpdate()"
                    >
                        {{ crossTabApplyLabel }}
                    </button>
                    <button
                        type="button"
                        data-cross-tab-action="dismiss"
                        :class="cn(crossTabButtonBase, ACTION_VARIANT_CLASSES.outline)"
                        @click="runtime.dismissRemoteTabUpdate()"
                    >
                        Dismiss
                    </button>
                </div>
            </div>

            <AutosaveBanner />

            <span
                v-if="runtime.quiz"
                data-slot="quiz-live-status"
                class="sr-only"
                role="status"
                aria-live="polite"
                aria-atomic="true"
            >
                {{ runtime.quiz.liveAnnouncement.value }}
            </span>

            <FormTimerStart
                v-if="showTimerStartGate && timerSpec"
                :spec="timerSpec"
                :pending="runtime.timer?.pendingAction.value"
                :error="runtime.timer?.error.value"
                :base-heading-level="props.baseHeadingLevel"
                @start="(p) => runtime.timer?.start(primaryTimer?.scope ?? 'form', p.adjustMultiplier)"
            />

            <template v-else>
                <FormTimer
                    v-if="showPrimaryTimer && primaryTimer && runtime.timer"
                    :timer="primaryTimer"
                    :remaining-ms="runtime.timer.remainingMs(primaryTimer.scope)"
                    :extension-prompt-open="runtime.timer.extensionPromptScope.value === primaryTimer.scope"
                    :pending-action="runtime.timer.pendingAction.value"
                    :polite-announcement="runtime.timer.politeAnnouncement.value"
                    :assertive-announcement="runtime.timer.assertiveAnnouncement.value"
                    @extend="(scope) => runtime.timer?.extend(scope)"
                    @dismiss-extend="(scope) => runtime.timer?.dismissExtensionPrompt(scope)"
                    @pause="(scope) => runtime.timer?.pause(scope)"
                    @resume="(scope) => runtime.timer?.resume(scope)"
                />

                <FormTimer
                    v-if="
                        activeStepTimer &&
                        activeStepTimer.status !== 'pending' &&
                        activeStepTimer.status !== 'submitted' &&
                        runtime.timer
                    "
                    :timer="activeStepTimer"
                    :remaining-ms="runtime.timer.remainingMs(activeStepTimer.scope)"
                    :secondary="true"
                    :suppress-live-regions="showPrimaryTimer"
                    :extension-prompt-open="runtime.timer.extensionPromptScope.value === activeStepTimer.scope"
                    :pending-action="runtime.timer.pendingAction.value"
                    :polite-announcement="runtime.timer.politeAnnouncement.value"
                    :assertive-announcement="runtime.timer.assertiveAnnouncement.value"
                    @extend="(scope) => runtime.timer?.extend(scope)"
                    @dismiss-extend="(scope) => runtime.timer?.dismissExtensionPrompt(scope)"
                    @pause="(scope) => runtime.timer?.pause(scope)"
                    @resume="(scope) => runtime.timer?.resume(scope)"
                />

                <FormTimerPause
                    v-if="showTimerPauseGate && primaryTimer"
                    :timer="primaryTimer"
                    :pending="runtime.timer?.pendingAction.value"
                    @pause="(scope) => runtime.timer?.pause(scope)"
                    @resume="(scope) => runtime.timer?.resume(scope)"
                />

                <template v-else>
                    <FormErrorSummary />

                    <ActionArea
                        v-if="showHeaderActions"
                        :actions="props.schema.actions"
                        :sticky="false"
                    />

                    <FormWizard v-if="hasSteps" />

                    <div v-else :class="gridClasses">
                        <FormNode
                            v-for="node in props.schema.schema"
                            :key="node.path || node.name"
                            :node="node"
                        />
                    </div>

                    <slot v-if="isCustomActions" name="actions" v-bind="slotScope" />

                    <FormSpamField
                        v-if="props.schema.spam"
                        :spam="props.schema.spam"
                        :honeypot-value="runtime.spamState?.honeypotValue ?? ''"
                        :captcha-token="runtime.spamState?.captchaToken ?? ''"
                        @update:honeypot-value="handleHoneypotUpdate"
                        @update:captcha-token="handleCaptchaTokenUpdate"
                    >
                        <template v-if="$slots.captcha" #captcha="captchaScope">
                            <slot name="captcha" v-bind="captchaScope" />
                        </template>
                    </FormSpamField>

                    <AsyncFormBotDetection
                        v-if="runtime.botDetection?.enabled.value"
                        :bot="runtime.botDetection"
                    />

                    <ActionArea
                        v-if="showFooterActions"
                        :actions="props.schema.actions"
                        :sticky="actionPosition === 'footer_sticky'"
                    />

                    <AutosaveStatus />
                </template>
            </template>
        </form>
    </FormModal>

    <div
        v-else-if="activeReceipt"
        :data-form-id="props.schema.id"
        :data-form-state="runtime.formState.value"
        :data-slot="DATA_SLOT.formRoot"
        :data-theme="effectivePreset"
        :data-density="effectiveDensity"
        :class="rootClasses"
    >
        <FormQuizResult
            v-if="activeReceipt.quizResult"
            :result="activeReceipt.quizResult"
            :base-heading-level="props.baseHeadingLevel"
            :auto-focus="true"
            @retry="handleNewSubmission"
        />
        <FormReceiptView
            v-else
            :receipt="activeReceipt"
            :context-token="runtime.contextToken.value"
            @new-submission="handleNewSubmission"
        />
    </div>

    <div
        v-else-if="props.schema.mode === 'filter'"
        :data-form-id="props.schema.id"
        :data-form-state="runtime.formState.value"
        :data-slot="DATA_SLOT.formRoot"
        :data-theme="effectivePreset"
        :data-density="effectiveDensity"
        :class="rootClasses"
    >
        <FormFilterBar
            :debounce-ms="filterConfig?.debounceMs"
            :sync-query="filterConfig?.syncQuery"
            :only="filterConfig?.only"
            :preserve-scroll="filterConfig?.preserveScroll"
            :auto-submit="filterConfig?.autoSubmit"
        />
    </div>

    <form
        v-else
        ref="formEl"
        tabindex="-1"
        :data-form-id="props.schema.id"
        :data-form-state="runtime.formState.value"
        :data-slot="DATA_SLOT.formRoot"
        :data-theme="effectivePreset"
        :data-density="effectiveDensity"
        :class="rootClasses"
        :novalidate="formNoValidate"
        @submit.prevent="handleFormSubmit(runtime)"
    >
        <div
            v-if="engineMismatch"
            role="alert"
            data-slot="engine-mismatch-banner"
            class="flex flex-col gap-3 rounded-[var(--radius-fb-card)] border border-fb-warning/40 bg-fb-warning/10 px-4 py-3 text-start text-sm text-fb-foreground sm:flex-row sm:items-center sm:justify-between print:hidden"
        >
            <p class="font-medium">
                This form has been updated and needs to reload before you continue.
            </p>
            <button
                type="button"
                data-slot="engine-mismatch-reload"
                :class="cn(crossTabButtonBase, ACTION_VARIANT_CLASSES.outline, 'shrink-0')"
                @click="handleResumeReload"
            >
                Reload
            </button>
        </div>

        <FormResumeSupersededBanner
            v-if="resumeSuperseded"
            @reload="handleResumeReload"
        />

        <FormPresenceBanner
            v-if="props.schema.presence?.enabled"
            :peers="presencePeers"
            :soft-locked-fields="presenceSoftLockedFields"
            :active-editors-by-field="presenceActiveEditors"
            :field-labels="presenceFieldLabels"
        />

        <AsyncFormSessionBanner
            v-if="hasSessionConfig || sessionBannerKind !== null"
            :kind="sessionBannerKind"
            :dismissible="sessionBannerKind === 'error' || sessionBannerKind === 'popup-blocked'"
            @action="handleSessionBannerAction"
            @dismiss="handleSessionBannerDismiss"
        />

        <div
            v-if="remoteTabUpdate"
            :data-slot="DATA_SLOT.crossTabBanner"
            :data-event-type="remoteTabUpdate.type"
            role="status"
            aria-live="polite"
            class="flex flex-col gap-3 rounded-[var(--radius-fb-card)] border border-fb-primary/40 bg-fb-surface-muted px-4 py-3 text-sm text-fb-foreground sm:flex-row sm:items-center sm:justify-between print:hidden"
        >
            <div class="flex items-start gap-2.5 text-start">
                <component
                    :is="crossTabInfoIcon"
                    v-if="crossTabInfoIcon"
                    class="mt-0.5 size-4 shrink-0 text-fb-primary"
                    aria-hidden="true"
                />
                <svg
                    v-else
                    class="mt-0.5 size-4 shrink-0 text-fb-primary"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    aria-hidden="true"
                >
                    <circle cx="12" cy="12" r="9" />
                    <path d="M12 16v-4m0-4h.01" stroke-linecap="round" />
                </svg>
                <p class="font-medium">{{ crossTabBannerMessage }}</p>
            </div>
            <div class="flex shrink-0 items-center gap-2">
                <button
                    v-if="canApplyCrossTabUpdate"
                    type="button"
                    data-cross-tab-action="apply"
                    :class="cn(crossTabButtonBase, ACTION_VARIANT_CLASSES.primary)"
                    @click="runtime.applyRemoteTabUpdate()"
                >
                    {{ crossTabApplyLabel }}
                </button>
                <button
                    type="button"
                    data-cross-tab-action="dismiss"
                    :class="cn(crossTabButtonBase, ACTION_VARIANT_CLASSES.outline)"
                    @click="runtime.dismissRemoteTabUpdate()"
                >
                    Dismiss
                </button>
            </div>
        </div>

        <span
            v-if="runtime.quiz"
            data-slot="quiz-live-status"
            class="sr-only"
            role="status"
            aria-live="polite"
            aria-atomic="true"
        >
            {{ runtime.quiz.liveAnnouncement.value }}
        </span>

        <FormTimerStart
            v-if="showTimerStartGate && timerSpec"
            :spec="timerSpec"
            :pending="runtime.timer?.pendingAction.value"
            :error="runtime.timer?.error.value"
            :base-heading-level="props.baseHeadingLevel"
            @start="(p) => runtime.timer?.start(primaryTimer?.scope ?? 'form', p.adjustMultiplier)"
        />

        <template v-else>
            <FormTimer
                v-if="showPrimaryTimer && primaryTimer && runtime.timer"
                :timer="primaryTimer"
                :remaining-ms="runtime.timer.remainingMs(primaryTimer.scope)"
                :extension-prompt-open="runtime.timer.extensionPromptScope.value === primaryTimer.scope"
                :pending-action="runtime.timer.pendingAction.value"
                :polite-announcement="runtime.timer.politeAnnouncement.value"
                :assertive-announcement="runtime.timer.assertiveAnnouncement.value"
                @extend="(scope) => runtime.timer?.extend(scope)"
                @dismiss-extend="(scope) => runtime.timer?.dismissExtensionPrompt(scope)"
                @pause="(scope) => runtime.timer?.pause(scope)"
                @resume="(scope) => runtime.timer?.resume(scope)"
            />

            <FormTimer
                v-if="
                    activeStepTimer &&
                    activeStepTimer.status !== 'pending' &&
                    activeStepTimer.status !== 'submitted' &&
                    runtime.timer
                "
                :timer="activeStepTimer"
                :remaining-ms="runtime.timer.remainingMs(activeStepTimer.scope)"
                :secondary="true"
                :suppress-live-regions="showPrimaryTimer"
                :extension-prompt-open="runtime.timer.extensionPromptScope.value === activeStepTimer.scope"
                :pending-action="runtime.timer.pendingAction.value"
                :polite-announcement="runtime.timer.politeAnnouncement.value"
                :assertive-announcement="runtime.timer.assertiveAnnouncement.value"
                @extend="(scope) => runtime.timer?.extend(scope)"
                @dismiss-extend="(scope) => runtime.timer?.dismissExtensionPrompt(scope)"
                @pause="(scope) => runtime.timer?.pause(scope)"
                @resume="(scope) => runtime.timer?.resume(scope)"
            />

            <FormTimerPause
                v-if="showTimerPauseGate && primaryTimer"
                :timer="primaryTimer"
                :pending="runtime.timer?.pendingAction.value"
                @pause="(scope) => runtime.timer?.pause(scope)"
                @resume="(scope) => runtime.timer?.resume(scope)"
            />

            <template v-else>
                <template v-if="props.schema.mode === 'bulk_edit'">
            <AutosaveBanner />

            <FormErrorSummary />

            <FormBulkEdit :record-ids="props.recordIds" />

            <FormSpamField
                v-if="props.schema.spam"
                :spam="props.schema.spam"
                :honeypot-value="runtime.spamState?.honeypotValue ?? ''"
                :captcha-token="runtime.spamState?.captchaToken ?? ''"
                @update:honeypot-value="handleHoneypotUpdate"
                @update:captcha-token="handleCaptchaTokenUpdate"
            >
                <template v-if="$slots.captcha" #captcha="captchaScope">
                    <slot name="captcha" v-bind="captchaScope" />
                </template>
            </FormSpamField>

            <AsyncFormBotDetection
                v-if="runtime.botDetection?.enabled.value"
                :bot="runtime.botDetection"
            />

            <slot v-if="isCustomActions" name="actions" v-bind="slotScope" />
        </template>

        <template v-else-if="props.schema.mode === 'conversational'">
            <FormSplitPreview
                v-if="isSplitPreview"
                :ratio="splitPreviewConfig?.ratio"
                :preview-position="splitPreviewConfig?.previewPosition"
                :sticky="splitPreviewConfig?.sticky"
            >
                <div :class="DENSITY_CLASSES[effectiveDensity].formGap">
                    <AutosaveBanner />
                    <FormErrorSummary />
                    <FormConversational
                        :show-progress="props.schema.ui.showProgress"
                        :show-question-numbers="conversationalConfig?.showQuestionNumbers"
                        :allow-keyboard-enter="conversationalConfig?.allowKeyboardEnter"
                    />
                    <FormSpamField
                        v-if="props.schema.spam"
                        :spam="props.schema.spam"
                        :honeypot-value="runtime.spamState?.honeypotValue ?? ''"
                        :captcha-token="runtime.spamState?.captchaToken ?? ''"
                        @update:honeypot-value="handleHoneypotUpdate"
                        @update:captcha-token="handleCaptchaTokenUpdate"
                    >
                        <template v-if="$slots.captcha" #captcha="captchaScope">
                            <slot name="captcha" v-bind="captchaScope" />
                        </template>
                    </FormSpamField>
                    <AsyncFormBotDetection
                        v-if="runtime.botDetection?.enabled.value"
                        :bot="runtime.botDetection"
                    />
                    <slot v-if="isCustomActions" name="actions" v-bind="slotScope" />
                    <AutosaveStatus />
                </div>
                <template v-if="hasPreviewSlot" #preview="previewScope">
                    <slot name="preview" v-bind="previewScope" />
                </template>
            </FormSplitPreview>
            <template v-else>
                <AutosaveBanner />
                <FormErrorSummary />
                <FormConversational
                    :show-progress="props.schema.ui.showProgress"
                    :show-question-numbers="conversationalConfig?.showQuestionNumbers"
                    :allow-keyboard-enter="conversationalConfig?.allowKeyboardEnter"
                />
                <FormSpamField
                    v-if="props.schema.spam"
                    :spam="props.schema.spam"
                    :honeypot-value="runtime.spamState?.honeypotValue ?? ''"
                    :captcha-token="runtime.spamState?.captchaToken ?? ''"
                    @update:honeypot-value="handleHoneypotUpdate"
                    @update:captcha-token="handleCaptchaTokenUpdate"
                >
                    <template v-if="$slots.captcha" #captcha="captchaScope">
                        <slot name="captcha" v-bind="captchaScope" />
                    </template>
                </FormSpamField>
                <AsyncFormBotDetection
                    v-if="runtime.botDetection?.enabled.value"
                    :bot="runtime.botDetection"
                />
                <slot v-if="isCustomActions" name="actions" v-bind="slotScope" />
                <AutosaveStatus />
            </template>
        </template>

        <template v-else-if="props.schema.mode === 'freeform'">
            <FormSplitPreview
                v-if="isSplitPreview"
                :ratio="splitPreviewConfig?.ratio"
                :preview-position="splitPreviewConfig?.previewPosition"
                :sticky="splitPreviewConfig?.sticky"
            >
                <slot v-bind="slotScope" />
                <template v-if="hasPreviewSlot" #preview="previewScope">
                    <slot name="preview" v-bind="previewScope" />
                </template>
            </FormSplitPreview>
            <slot v-else v-bind="slotScope" />
            <FormSpamField
                v-if="props.schema.spam"
                :spam="props.schema.spam"
                :honeypot-value="runtime.spamState?.honeypotValue ?? ''"
                :captcha-token="runtime.spamState?.captchaToken ?? ''"
                @update:honeypot-value="handleHoneypotUpdate"
                @update:captcha-token="handleCaptchaTokenUpdate"
            >
                <template v-if="$slots.captcha" #captcha="captchaScope">
                    <slot name="captcha" v-bind="captchaScope" />
                </template>
            </FormSpamField>
            <AsyncFormBotDetection
                v-if="runtime.botDetection?.enabled.value"
                :bot="runtime.botDetection"
            />
        </template>

        <template v-else-if="isTaskListMode && taskList.enabled.value">
            <AutosaveBanner />
            <FormErrorSummary />

            <div v-if="activeTaskContainer" class="space-y-5">
                <div>
                    <button
                        type="button"
                        class="fb-touch-target inline-flex items-center gap-1.5 text-sm font-medium text-fb-primary underline underline-offset-4 hover:opacity-80 focus-visible:rounded-[var(--radius-fb-input)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        @click="taskList.returnToHub()"
                    >
                        <span aria-hidden="true" class="inline-block rtl:scale-x-[-1]">←</span>
                        <span>Back to task list</span>
                    </button>
                </div>

                <h2 class="text-lg font-semibold text-fb-foreground">
                    {{ activeTaskContainer.label || activeTaskContainer.name }}
                </h2>

                <div :class="gridClasses">
                    <FormNode
                        v-for="node in activeTaskNodes"
                        :key="node.path || node.name"
                        :node="node"
                    />
                </div>

                <div class="flex flex-wrap items-center gap-3 pt-2">
                    <button
                        type="button"
                        :disabled="runtime.validating.value"
                        :class="
                            cn(
                                'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:opacity-60',
                                ACTION_VARIANT_CLASSES.primary,
                            )
                        "
                        @click="handleTaskSaveAndReturn"
                    >
                        {{ runtime.validating.value ? 'Validating…' : 'Save and return to task list' }}
                    </button>
                    <button
                        type="button"
                        :class="
                            cn(
                                'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                                ACTION_VARIANT_CLASSES.ghost,
                            )
                        "
                        @click="taskList.returnToHub()"
                    >
                        Return without completing
                    </button>
                </div>
            </div>

            <FormTaskList
                v-else
                :groups="taskList.groups.value"
                :progress-summary="taskList.progressSummary.value"
                :incomplete-tasks="incompleteTaskItems"
                :submit-attempted="taskList.submitAttempted.value"
                :submitting="runtime.submitting.value"
                :drafts-enabled="props.schema.drafts?.enabled === true"
                :show-progress-summary="props.schema.taskList?.showProgressSummary !== false"
                :url-sync="props.schema.taskList?.urlSync !== false"
                :announcement="taskList.announcement.value"
                :base-heading-level="props.baseHeadingLevel"
                @open="(name) => taskList.openTask(name)"
                @submit="handleTaskListSubmit"
            />

            <AutosaveStatus />
        </template>

        <template v-else-if="props.schema.mode === 'multi_step'">
            <FormSplitPreview
                v-if="isSplitPreview"
                :ratio="splitPreviewConfig?.ratio"
                :preview-position="splitPreviewConfig?.previewPosition"
                :sticky="splitPreviewConfig?.sticky"
            >
                <div :class="DENSITY_CLASSES[effectiveDensity].formGap">
                    <AutosaveBanner />
                    <FormErrorSummary />
                    <ActionArea
                        v-if="showHeaderActions"
                        :actions="props.schema.actions"
                        :sticky="false"
                    />
                    <FormWizard />
                    <slot v-if="isCustomActions" name="actions" v-bind="slotScope" />
                    <FormSpamField
                        v-if="props.schema.spam"
                        :spam="props.schema.spam"
                        :honeypot-value="runtime.spamState?.honeypotValue ?? ''"
                        :captcha-token="runtime.spamState?.captchaToken ?? ''"
                        @update:honeypot-value="handleHoneypotUpdate"
                        @update:captcha-token="handleCaptchaTokenUpdate"
                    >
                        <template v-if="$slots.captcha" #captcha="captchaScope">
                            <slot name="captcha" v-bind="captchaScope" />
                        </template>
                    </FormSpamField>
                    <AsyncFormBotDetection
                        v-if="runtime.botDetection?.enabled.value"
                        :bot="runtime.botDetection"
                    />
                    <ActionArea
                        v-if="showFooterActions"
                        :actions="props.schema.actions"
                        :sticky="actionPosition === 'footer_sticky'"
                    />
                    <AutosaveStatus />
                </div>
                <template v-if="hasPreviewSlot" #preview="previewScope">
                    <slot name="preview" v-bind="previewScope" />
                </template>
            </FormSplitPreview>
            <template v-else>
                <AutosaveBanner />
                <FormErrorSummary />
                <ActionArea
                    v-if="showHeaderActions"
                    :actions="props.schema.actions"
                    :sticky="false"
                />
                <FormWizard />
                <slot v-if="isCustomActions" name="actions" v-bind="slotScope" />
                <FormSpamField
                    v-if="props.schema.spam"
                    :spam="props.schema.spam"
                    :honeypot-value="runtime.spamState?.honeypotValue ?? ''"
                    :captcha-token="runtime.spamState?.captchaToken ?? ''"
                    @update:honeypot-value="handleHoneypotUpdate"
                    @update:captcha-token="handleCaptchaTokenUpdate"
                >
                    <template v-if="$slots.captcha" #captcha="captchaScope">
                        <slot name="captcha" v-bind="captchaScope" />
                    </template>
                </FormSpamField>
                <AsyncFormBotDetection
                    v-if="runtime.botDetection?.enabled.value"
                    :bot="runtime.botDetection"
                />
                <ActionArea
                    v-if="showFooterActions"
                    :actions="props.schema.actions"
                    :sticky="actionPosition === 'footer_sticky'"
                />
                <AutosaveStatus />
            </template>
        </template>

        <template v-else>
            <FormSplitPreview
                v-if="isSplitPreview"
                :ratio="splitPreviewConfig?.ratio"
                :preview-position="splitPreviewConfig?.previewPosition"
                :sticky="splitPreviewConfig?.sticky"
            >
                <div :class="DENSITY_CLASSES[effectiveDensity].formGap">
                    <AutosaveBanner />
                    <FormErrorSummary />
                    <ActionArea
                        v-if="showHeaderActions"
                        :actions="props.schema.actions"
                        :sticky="false"
                    />
                    <div :class="gridClasses">
                        <FormNode
                            v-for="node in props.schema.schema"
                            :key="node.path || node.name"
                            :node="node"
                        />
                    </div>
                    <slot v-if="isCustomActions" name="actions" v-bind="slotScope" />
                    <FormSpamField
                        v-if="props.schema.spam"
                        :spam="props.schema.spam"
                        :honeypot-value="runtime.spamState?.honeypotValue ?? ''"
                        :captcha-token="runtime.spamState?.captchaToken ?? ''"
                        @update:honeypot-value="handleHoneypotUpdate"
                        @update:captcha-token="handleCaptchaTokenUpdate"
                    >
                        <template v-if="$slots.captcha" #captcha="captchaScope">
                            <slot name="captcha" v-bind="captchaScope" />
                        </template>
                    </FormSpamField>
                    <AsyncFormBotDetection
                        v-if="runtime.botDetection?.enabled.value"
                        :bot="runtime.botDetection"
                    />
                    <ActionArea
                        v-if="showFooterActions"
                        :actions="props.schema.actions"
                        :sticky="actionPosition === 'footer_sticky'"
                    />
                    <AutosaveStatus />
                </div>
                <template v-if="hasPreviewSlot" #preview="previewScope">
                    <slot name="preview" v-bind="previewScope" />
                </template>
            </FormSplitPreview>

            <div
                v-else-if="showOutlineSidebar"
                class="grid grid-cols-1 items-start gap-6 lg:grid-cols-12"
            >
                <aside
                    v-if="outlineSidebarConfig.position === 'left'"
                    class="hidden w-full print:hidden lg:sticky lg:top-6 lg:col-span-3 lg:block"
                >
                    <FormOutlineSidebar :position="outlineSidebarConfig.position" />
                </aside>

                <div
                    :class="
                        cn(
                            'min-w-0 lg:col-span-9',
                            DENSITY_CLASSES[effectiveDensity].formGap,
                        )
                    "
                >
                    <AutosaveBanner />
                    <FormErrorSummary />
                    <ActionArea
                        v-if="showHeaderActions"
                        :actions="props.schema.actions"
                        :sticky="false"
                    />
                    <div :class="gridClasses">
                        <FormNode
                            v-for="node in props.schema.schema"
                            :key="node.path || node.name"
                            :node="node"
                        />
                    </div>
                    <slot v-if="isCustomActions" name="actions" v-bind="slotScope" />
                    <FormSpamField
                        v-if="props.schema.spam"
                        :spam="props.schema.spam"
                        :honeypot-value="runtime.spamState?.honeypotValue ?? ''"
                        :captcha-token="runtime.spamState?.captchaToken ?? ''"
                        @update:honeypot-value="handleHoneypotUpdate"
                        @update:captcha-token="handleCaptchaTokenUpdate"
                    >
                        <template v-if="$slots.captcha" #captcha="captchaScope">
                            <slot name="captcha" v-bind="captchaScope" />
                        </template>
                    </FormSpamField>
                    <AsyncFormBotDetection
                        v-if="runtime.botDetection?.enabled.value"
                        :bot="runtime.botDetection"
                    />
                    <ActionArea
                        v-if="showFooterActions"
                        :actions="props.schema.actions"
                        :sticky="actionPosition === 'footer_sticky'"
                    />
                    <AutosaveStatus />
                </div>

                <aside
                    v-if="outlineSidebarConfig.position !== 'left'"
                    class="hidden w-full print:hidden lg:sticky lg:top-6 lg:col-span-3 lg:block"
                >
                    <FormOutlineSidebar :position="outlineSidebarConfig.position" />
                </aside>
            </div>

            <template v-else>
                <AutosaveBanner />

                <FormErrorSummary />

                <ActionArea
                    v-if="showHeaderActions"
                    :actions="props.schema.actions"
                    :sticky="false"
                />

                <div :class="gridClasses">
                    <FormNode
                        v-for="node in props.schema.schema"
                        :key="node.path || node.name"
                        :node="node"
                    />
                </div>

                <slot v-if="isCustomActions" name="actions" v-bind="slotScope" />

                <FormSpamField
                    v-if="props.schema.spam"
                    :spam="props.schema.spam"
                    :honeypot-value="runtime.spamState?.honeypotValue ?? ''"
                    :captcha-token="runtime.spamState?.captchaToken ?? ''"
                    @update:honeypot-value="handleHoneypotUpdate"
                    @update:captcha-token="handleCaptchaTokenUpdate"
                >
                    <template v-if="$slots.captcha" #captcha="captchaScope">
                        <slot name="captcha" v-bind="captchaScope" />
                    </template>
                </FormSpamField>

                <AsyncFormBotDetection
                    v-if="runtime.botDetection?.enabled.value"
                    :bot="runtime.botDetection"
                />

                <ActionArea
                    v-if="showFooterActions"
                    :actions="props.schema.actions"
                    :sticky="actionPosition === 'footer_sticky'"
                />

                <AutosaveStatus />
            </template>
        </template>
            </template>
        </template>
    </form>

    <ConfirmModal
        v-if="!closedAvailability && !isViewOrComparisonMode"
        :open="pendingConfirmAction !== null"
        :title="pendingConfirmAction?.confirm?.title ?? ''"
        :description="pendingConfirmAction?.confirm?.description ?? ''"
        :confirm-label="pendingConfirmAction?.confirm?.confirmLabel ?? 'Confirm'"
        :cancel-label="pendingConfirmAction?.confirm?.cancelLabel ?? 'Cancel'"
        :destructive="pendingConfirmAction?.confirm?.destructive ?? false"
        :loading="isPendingConfirmLoading"
        @update:open="handleConfirmOpenChange"
        @confirm="handleConfirmPendingAction"
        @cancel="runtime.cancelPendingAction()"
    />

    <AsyncFormIdleWarning
        v-if="hasSessionConfig && !closedAvailability && !isViewOrComparisonMode"
        :open="sessionIdleOpen"
        :seconds-remaining="sessionIdleSeconds"
        :drafts-enabled="props.schema.session?.draftsEnabled ?? props.schema.drafts?.enabled ?? false"
        :pending="sessionKeepalivePending"
        :saving-draft="runtime.savingDraft.value"
        :draft-saved="idleDraftSaved"
        :guest="props.schema.session?.guest === true"
        @stay="runtime.sessionRecovery?.keepAlive()"
        @save-draft="handleIdleSaveDraft"
    />

    <AsyncFormReauthModal
        v-if="hasSessionConfig && !closedAvailability && !isViewOrComparisonMode"
        :open="sessionReauthOpen"
        :reauth-start-url="props.schema.session?.reauthStartUrl ?? null"
        :popup-blocked="sessionPopupBlocked"
        :resubmit-confirm="sessionResubmitConfirm"
        :return-focus-to="reauthReturnFocusTo"
        @update:open="handleReauthOpenChange"
        @success="handleReauthSuccess"
        @cancel="runtime.sessionRecovery?.cancelReauth()"
        @resubmit="handleReauthResubmit"
        @dismiss-resubmit="runtime.sessionRecovery?.dismissResubmit()"
        @retry-popup="handleReauthRetryPopup"
    />

    <FormResumeLaterDialog
        v-if="guestResumeEnabled && runtime.guestResume && !closedAvailability && !isViewOrComparisonMode"
        :open="runtime.guestResume.open.value"
        :status="runtime.guestResume.status.value"
        :masked-email="runtime.guestResume.maskedEmail.value"
        :expires-at="runtime.guestResume.expiresAt.value"
        :ask-reminder-consent="props.schema.guestResume?.askReminderConsent ?? false"
        :privacy-hint="props.schema.guestResume?.privacyHint ?? undefined"
        :error-message="runtime.guestResume.errorMessage.value"
        :response-message="runtime.guestResume.responseMessage.value"
        :resume-url="runtime.guestResume.resumeUrl.value"
        @update:open="handleResumeDialogOpenChange"
        @submit="handleResumeDialogSubmit"
        @use-different-email="handleResumeDifferentEmail"
    />

    <AsyncFormDebugInspector v-if="isInspectorActive" />
</template>

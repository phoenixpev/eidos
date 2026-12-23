<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import {
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import {
    computed,
    inject,
    nextTick,
    onScopeDispose,
    ref,
    shallowRef,
    useTemplateRef,
    watch,
} from 'vue';
import { useFormBuilderRegistry, useOptionalFormRuntime } from '../../composables/context';
import { isRecoverableSessionError } from '../../composables/useSessionRecovery';
import { cn } from '../../engine/cn';
import { evaluateCondition, isEmptyValue } from '../../engine/evaluateCondition';
import { formFetch, FormHttpError, isAbortError } from '../../engine/http';
import { buildFieldId } from '../../engine/id';
import {
    cloneValue,
    getByPath,
    isPlainObject,
    isSafeKey,
    setByPathMutable,
} from '../../engine/path';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import { sanitizeSameOriginUrl } from '../../engine/urlSafety';
import { DATA_SLOT } from '../../registry/constants';
import type {
    ContainerSchema,
    DateRangeValue,
    FieldSchema,
    FormSchema,
    SchemaNode,
} from '../../types';
import { FORM_MODAL_DEPTH_KEY } from './FormModal.vue';

const props = withDefaults(
    defineProps<{
        schema: FormSchema;
        field: string;
        endpoint?: string;
        method?: 'PATCH' | 'PUT' | 'POST';
        submitMode?: 'json' | 'inertia';
        displayValue?: string;
        emptyLabel?: string;
        saveLabel?: string;
        cancelLabel?: string;
        validateBeforeSave?: boolean;
        placement?: 'popover' | 'inline';
    }>(),
    {
        endpoint: undefined,
        method: 'PATCH',
        submitMode: 'json',
        displayValue: undefined,
        emptyLabel: '—',
        saveLabel: 'Save',
        cancelLabel: 'Cancel',
        validateBeforeSave: true,
        placement: 'popover',
    },
);

const emit = defineEmits<{
    saved: [payload: { field: string; value: unknown; response?: unknown }];
    error: [payload: { field: string; errors: string[]; status?: number }];
    cancel: [];
    'open-change': [open: boolean];
}>();

defineSlots<{
    display?: (scope: {
        value: unknown;
        displayText: string;
        field: FieldSchema;
        editable: boolean;
        open: boolean;
    }) => unknown;
}>();

const runtime = useOptionalFormRuntime();
const registry = useFormBuilderRegistry();
const modalDepth = inject(FORM_MODAL_DEPTH_KEY, 0);
const popoverStyle = computed(() => ({ zIndex: 48 + Math.max(0, modalDepth - 1) * 10 }));

const triggerEl = useTemplateRef<HTMLButtonElement>('triggerEl');
const editorContainerEl = useTemplateRef<HTMLElement>('editorContainerEl');

const NON_DESCENDING_CONTAINERS = new Set<string>(['repeater', 'table_repeater', 'block_builder']);

interface ResolvedFieldMatch {
    field: FieldSchema;
    ancestors: ContainerSchema[];
}

function findFieldNode(
    nodes: readonly SchemaNode[],
    target: string,
    ancestors: ContainerSchema[] = [],
): ResolvedFieldMatch | null {
    for (const node of nodes) {
        if (node.nodeType === 'field') {
            if (node.path === target || node.name === target) {
                return { field: node, ancestors };
            }
        } else if (node.nodeType === 'container') {
            if (NON_DESCENDING_CONTAINERS.has(node.component)) {
                continue;
            }
            const found = findFieldNode(node.children, target, [...ancestors, node]);
            if (found) {
                return found;
            }
        }
    }
    return null;
}

function isDateRange(value: unknown): value is DateRangeValue {
    return (
        isPlainObject(value) &&
        typeof value.start === 'string' &&
        typeof value.end === 'string'
    );
}

function resolveOptionLabel(field: FieldSchema, rawValue: unknown): string {
    const candidates = [
        ...field.options,
        ...(field.remote?.hydratedSelected ?? []),
    ];
    for (const option of candidates) {
        if (option.value === rawValue) {
            return option.label;
        }
    }
    const asString = String(rawValue);
    for (const option of candidates) {
        if (String(option.value) === asString) {
            return option.label;
        }
    }
    return asString;
}

function formatFieldValue(field: FieldSchema, raw: unknown, emptyLabel: string): string {
    if (isEmptyValue(raw)) {
        return emptyLabel;
    }
    if (Array.isArray(raw)) {
        const formatted = raw
            .filter((entry) => !isEmptyValue(entry) && typeof entry !== 'object')
            .map((entry) => resolveOptionLabel(field, entry));
        return formatted.length > 0 ? formatted.join(', ') : emptyLabel;
    }
    if (isDateRange(raw)) {
        const start = raw.start.trim();
        const end = raw.end.trim();
        return start || end ? `${start} – ${end}` : emptyLabel;
    }
    if (typeof raw === 'boolean') {
        if (field.options.length > 0) {
            return resolveOptionLabel(field, raw);
        }
        return raw ? 'Yes' : 'No';
    }
    if (typeof raw === 'object') {
        return emptyLabel;
    }
    return resolveOptionLabel(field, raw);
}

function extractInlineErrors(
    err: unknown,
    fieldPath: string,
): { messages: string[]; status?: number } {
    if (err instanceof FormHttpError) {
        if (isPlainObject(err.payload) && isPlainObject(err.payload.errors)) {
            const rawErrors = err.payload.errors;
            const fieldSpecific = rawErrors[fieldPath];
            if (Array.isArray(fieldSpecific)) {
                const list = fieldSpecific.filter(
                    (item): item is string => typeof item === 'string' && item.trim().length > 0,
                );
                if (list.length > 0) {
                    return { messages: list, status: err.status };
                }
            } else if (typeof fieldSpecific === 'string' && fieldSpecific.trim().length > 0) {
                return { messages: [fieldSpecific], status: err.status };
            }
            for (const entry of Object.values(rawErrors)) {
                if (Array.isArray(entry)) {
                    const list = entry.filter(
                        (item): item is string => typeof item === 'string' && item.trim().length > 0,
                    );
                    if (list.length > 0) {
                        return { messages: list, status: err.status };
                    }
                } else if (typeof entry === 'string' && entry.trim().length > 0) {
                    return { messages: [entry], status: err.status };
                }
            }
        }
        return { messages: [err.message], status: err.status };
    }
    if (err instanceof Error && err.message.trim().length > 0) {
        return { messages: [err.message] };
    }
    return { messages: ['Could not save changes.'] };
}

function normalizeInertiaErrors(
    errors: Record<string, string | string[] | undefined>,
    fieldPath: string,
): string[] {
    const specific = errors[fieldPath];
    if (Array.isArray(specific)) {
        const list = specific.filter((item): item is string => typeof item === 'string' && item.trim().length > 0);
        if (list.length > 0) {
            return list;
        }
    } else if (typeof specific === 'string' && specific.trim().length > 0) {
        return [specific];
    }
    for (const val of Object.values(errors)) {
        if (Array.isArray(val)) {
            const list = val.filter((item): item is string => typeof item === 'string' && item.trim().length > 0);
            if (list.length > 0) {
                return list;
            }
        } else if (typeof val === 'string' && val.trim().length > 0) {
            return [val];
        }
    }
    return ['Could not save changes.'];
}

function readRotatedToken(payload: unknown): string | null {
    if (!isPlainObject(payload)) {
        return null;
    }
    if (typeof payload.contextToken === 'string' && payload.contextToken.length > 0) {
        return payload.contextToken;
    }
    const propsObj = isPlainObject(payload.props) ? payload.props : null;
    const flashObj = propsObj && isPlainObject(propsObj.flash) ? propsObj.flash : null;
    const fbFlash = flashObj && isPlainObject(flashObj.formBuilder) ? flashObj.formBuilder : null;
    if (fbFlash && typeof fbFlash.contextToken === 'string' && fbFlash.contextToken.length > 0) {
        return fbFlash.contextToken;
    }
    return null;
}

const targetMatch = computed<ResolvedFieldMatch | null>(() =>
    findFieldNode(props.schema.schema, props.field),
);
const targetField = computed<FieldSchema | null>(() => targetMatch.value?.field ?? null);

const currentContextToken = shallowRef<string>(props.schema.contextToken);
const committedValue = ref<unknown>(
    targetField.value
        ? cloneValue(getByPath(props.schema.initialValues, targetField.value.path))
        : null,
);
const draftValue = ref<unknown>(cloneValue(committedValue.value));
const isOpen = shallowRef<boolean>(false);
const saving = shallowRef<boolean>(false);
const inlineErrors = ref<string[]>([]);
const savedAnnouncement = shallowRef<string>('');

let activeController: AbortController | null = null;
let activeInertiaCleanup: (() => void) | null = null;
let announcementTimer: ReturnType<typeof setTimeout> | null = null;
let isDisposed = false;

onScopeDispose(() => {
    isDisposed = true;
    activeController?.abort();
    activeController = null;
    activeInertiaCleanup?.();
    activeInertiaCleanup = null;
    if (announcementTimer !== null) {
        clearTimeout(announcementTimer);
        announcementTimer = null;
    }
});

watch(
    () => props.schema,
    (nextSchema) => {
        if (isOpen.value) {
            return;
        }
        currentContextToken.value = nextSchema.contextToken;
        const found = findFieldNode(nextSchema.schema, props.field);
        if (found) {
            const nextVal = cloneValue(getByPath(nextSchema.initialValues, found.field.path));
            committedValue.value = nextVal;
            draftValue.value = cloneValue(nextVal);
        }
    },
);

const isEditable = computed<boolean>(() => {
    const match = targetMatch.value;
    if (!match || props.schema.mode === 'view') {
        return false;
    }
    const { field, ancestors } = match;
    for (const ancestor of ancestors) {
        if (ancestor.disabled || ancestor.readonly) {
            return false;
        }
        const ancestorVisible = evaluateCondition(
            ancestor.conditions.visible,
            props.schema.initialValues,
            null,
            true,
        );
        if (!ancestorVisible) {
            return false;
        }
        const ancestorDisabled = evaluateCondition(
            ancestor.conditions.disabled,
            props.schema.initialValues,
            null,
            false,
        );
        const ancestorReadonly = evaluateCondition(
            ancestor.conditions.readonly,
            props.schema.initialValues,
            null,
            false,
        );
        if (ancestorDisabled || ancestorReadonly) {
            return false;
        }
    }
    if (field.disabled || field.readonly) {
        return false;
    }
    const fieldVisible = evaluateCondition(
        field.conditions.visible,
        props.schema.initialValues,
        null,
        true,
    );
    if (!fieldVisible) {
        return false;
    }
    const condDisabled = evaluateCondition(
        field.conditions.disabled,
        props.schema.initialValues,
        null,
        false,
    );
    const condReadonly = evaluateCondition(
        field.conditions.readonly,
        props.schema.initialValues,
        null,
        false,
    );
    return !condDisabled && !condReadonly;
});

const isRequired = computed<boolean>(() => {
    const field = targetField.value;
    if (!field) {
        return false;
    }
    return evaluateCondition(
        field.conditions.required,
        props.schema.initialValues,
        null,
        field.required,
    );
});

const displayText = computed<string>(() => {
    if (props.displayValue !== undefined) {
        return props.displayValue;
    }
    if (!targetField.value) {
        return props.emptyLabel;
    }
    return formatFieldValue(targetField.value, committedValue.value, props.emptyLabel);
});

const fieldComponent = computed(() => {
    if (!targetField.value) {
        return null;
    }
    return registry.resolveField(targetField.value.component);
});

// Render inline errors once in the popover/panel alert block so 422/409 errors
// are always visible regardless of the schema's errorDisplay.placement setting.
const inlineFieldSchema = computed<FieldSchema | null>(() => {
    if (!targetField.value) {
        return null;
    }
    return {
        ...targetField.value,
        required: isRequired.value,
        errorDisplay: {
            strategy: 'all',
            placement: 'summary_only',
        },
    };
});

const fieldId = computed<string>(() =>
    buildFieldId(`${props.schema.id}-inline`, targetField.value?.path ?? props.field),
);

const editIcon = computed(() => registry.resolveIcon('pencil'));
const targetEndpoint = computed<string>(() => props.endpoint ?? props.schema.endpoint.url);

function clearAnnouncementTimer(): void {
    if (announcementTimer !== null) {
        clearTimeout(announcementTimer);
        announcementTimer = null;
    }
}

function announceSaved(): void {
    clearAnnouncementTimer();
    savedAnnouncement.value = 'Saved';
    announcementTimer = setTimeout(() => {
        savedAnnouncement.value = '';
        announcementTimer = null;
    }, 2000);
}

async function focusEditorInput(): Promise<void> {
    await nextTick();
    if (isDisposed || !editorContainerEl.value) {
        return;
    }
    const target = editorContainerEl.value.querySelector<HTMLElement>(
        '[data-slot="field-input"]:not([disabled]):not([tabindex="-1"]):not(.sr-only), input:not([type="hidden"]):not([disabled]):not([tabindex="-1"]):not(.sr-only), select:not([disabled]):not([tabindex="-1"]):not(.sr-only), textarea:not([disabled]):not([tabindex="-1"]):not(.sr-only)',
    );
    target?.focus();
}

async function restoreTriggerFocus(): Promise<void> {
    await nextTick();
    if (isDisposed) {
        return;
    }
    triggerEl.value?.focus();
}

function openEditor(): void {
    if (!isEditable.value || !targetField.value) {
        return;
    }
    clearAnnouncementTimer();
    savedAnnouncement.value = '';
    draftValue.value = cloneValue(committedValue.value);
    inlineErrors.value = [];
    isOpen.value = true;
    emit('open-change', true);
    void focusEditorInput();
}

function cancelEdit(): void {
    activeController?.abort();
    activeController = null;
    activeInertiaCleanup?.();
    activeInertiaCleanup = null;
    saving.value = false;
    draftValue.value = cloneValue(committedValue.value);
    inlineErrors.value = [];
    if (isOpen.value) {
        isOpen.value = false;
        emit('cancel');
        emit('open-change', false);
        void restoreTriggerFocus();
    }
}

function handlePopoverOpenChange(nextOpen: boolean): void {
    if (nextOpen) {
        openEditor();
    } else {
        cancelEdit();
    }
}

function handleDraftUpdate(nextVal: unknown): void {
    draftValue.value = nextVal;
    if (inlineErrors.value.length > 0) {
        inlineErrors.value = [];
    }
}

type InertiaScalar = string | number | boolean | null | undefined | Date | Blob;
type InertiaValue = InertiaScalar | InertiaValue[] | { [key: string]: InertiaValue };

function toInertiaValue(value: unknown): InertiaValue {
    if (
        value === null ||
        value === undefined ||
        typeof value === 'string' ||
        typeof value === 'number' ||
        typeof value === 'boolean' ||
        value instanceof Date ||
        (typeof Blob !== 'undefined' && value instanceof Blob)
    ) {
        return value;
    }
    if (Array.isArray(value)) {
        return value.map((item) => toInertiaValue(item));
    }
    if (isPlainObject(value)) {
        const record: { [key: string]: InertiaValue } = {};
        for (const [k, v] of Object.entries(value)) {
            if (isSafeKey(k)) {
                record[k] = toInertiaValue(v);
            }
        }
        return record;
    }
    return String(value);
}

function toInertiaPayload(payload: Record<string, unknown>): { [key: string]: InertiaValue } {
    const record: { [key: string]: InertiaValue } = {};
    for (const [k, v] of Object.entries(payload)) {
        if (isSafeKey(k)) {
            record[k] = toInertiaValue(v);
        }
    }
    return record;
}

function buildInlinePayload(fieldPath: string): Record<string, unknown> {
    const payload: Record<string, unknown> = {
        contextToken: currentContextToken.value,
    };
    const segments = fieldPath.split('.');
    if (segments.length > 0 && segments.every((segment) => isSafeKey(segment))) {
        setByPathMutable(payload, fieldPath, cloneValue(draftValue.value));
    }
    return payload;
}

async function save(): Promise<void> {
    const field = targetField.value;
    if (!isEditable.value || !field || saving.value) {
        return;
    }

    const fieldPath = field.path;
    if (props.validateBeforeSave && isRequired.value && isEmptyValue(draftValue.value)) {
        const message = `${field.label.trim() || field.name} is required.`;
        inlineErrors.value = [message];
        emit('error', { field: fieldPath, errors: [message] });
        return;
    }

    const rawUrl = targetEndpoint.value;
    if (!rawUrl) {
        const message = 'No endpoint configured for inline editing.';
        inlineErrors.value = [message];
        emit('error', { field: fieldPath, errors: [message] });
        return;
    }

    const url = sanitizeSameOriginUrl(rawUrl);
    if (!url) {
        const message = 'Invalid endpoint URL for inline editing.';
        inlineErrors.value = [message];
        emit('error', { field: fieldPath, errors: [message] });
        return;
    }

    const payload = buildInlinePayload(fieldPath);
    const headers: Record<string, string> = {
        'X-Form-Inline-Field': fieldPath,
    };

    saving.value = true;
    inlineErrors.value = [];

    if (props.submitMode === 'inertia') {
        const inertiaMethod =
            props.method === 'PATCH' ? 'patch' : props.method === 'PUT' ? 'put' : 'post';
        const executeInertiaSave = (retriedSession = false): Promise<void> =>
            new Promise<void>((resolve) => {
                let settled = false;
                let handlingInvalid = false;
                let started = false;

                const cleanup = (): void => {
                    if (typeof document !== 'undefined') {
                        document.removeEventListener('inertia:invalid', onInertiaInvalid);
                    }
                    if (activeInertiaCleanup === cleanup) {
                        activeInertiaCleanup = null;
                    }
                };

                const finish = (): void => {
                    if (settled) {
                        return;
                    }
                    settled = true;
                    cleanup();
                    if (!isDisposed) {
                        saving.value = false;
                    }
                    resolve();
                };

                const emitInvalidError = (message: string, status: number): void => {
                    if (isDisposed) {
                        finish();
                        return;
                    }
                    inlineErrors.value = [message];
                    emit('error', { field: fieldPath, errors: [message], status });
                    finish();
                };

                const retryWithUpdatedToken = (): void => {
                    cleanup();
                    settled = true;
                    const refreshedToken = runtime?.sessionRecovery?.contextToken.value;
                    if (refreshedToken) {
                        currentContextToken.value = refreshedToken;
                    }
                    void executeInertiaSave(true).then(resolve);
                };

                const onInertiaInvalid = (event: Event): void => {
                    if (settled || isDisposed || !started) {
                        return;
                    }
                    const response = (
                        event as CustomEvent<{
                            response?: { status?: number; data?: unknown };
                        }>
                    ).detail?.response;
                    const status = response?.status;
                    const rawData = response?.data;
                    let parsed: unknown = rawData;
                    if (typeof rawData === 'string') {
                        try {
                            parsed = JSON.parse(rawData);
                        } catch {
                            parsed = null;
                        }
                    }
                    const record = isPlainObject(parsed) ? parsed : null;
                    const rawCode =
                        typeof record?.code === 'string'
                            ? record.code
                            : typeof record?.error === 'string'
                              ? record.error
                              : null;
                    const serverMessage =
                        typeof record?.message === 'string' && record.message.trim().length > 0
                            ? record.message.trim()
                            : null;

                    if (status === 409 && rawCode === 'context_user_mismatch') {
                        event.preventDefault();
                        handlingInvalid = true;
                        runtime?.sessionRecovery?.triggerAuthMismatch();
                        emitInvalidError(
                            serverMessage ??
                                "You're signed in as a different user. Reload to continue.",
                            409,
                        );
                        return;
                    }

                    if (status === 401) {
                        event.preventDefault();
                        handlingInvalid = true;
                        const sessionRecovery = runtime?.sessionRecovery;
                        const reauthMode =
                            runtime?.schema?.value?.session?.reauthMode ?? 'none';
                        if (sessionRecovery && reauthMode !== 'none' && !retriedSession) {
                            void sessionRecovery.startReauth().then((reauthed) => {
                                if (isDisposed) {
                                    finish();
                                    return;
                                }
                                if (
                                    reauthed &&
                                    !sessionRecovery.resubmitConfirm.value &&
                                    !sessionRecovery.authMismatch.value
                                ) {
                                    retryWithUpdatedToken();
                                    return;
                                }
                                emitInvalidError(
                                    serverMessage ??
                                        'Your session has expired. Please sign in and try again.',
                                    401,
                                );
                            });
                            return;
                        }
                        if (sessionRecovery && reauthMode === 'none') {
                            void sessionRecovery.startReauth();
                        }
                        emitInvalidError(
                            serverMessage ??
                                'Your session has expired. Please sign in and try again.',
                            401,
                        );
                        return;
                    }

                    if (
                        status !== undefined &&
                        isRecoverableSessionError({
                            status,
                            code: rawCode,
                            payload: parsed,
                        })
                    ) {
                        event.preventDefault();
                        handlingInvalid = true;
                        const sessionRecovery = runtime?.sessionRecovery;
                        if (retriedSession || !sessionRecovery) {
                            emitInvalidError(
                                serverMessage ??
                                    'Your session has expired. Please reload the page and try again.',
                                status,
                            );
                            return;
                        }

                        const isCsrfMismatch =
                            status === 419 && rawCode === 'csrf_token_mismatch';
                        const csrfEndpoint = runtime?.schema?.value?.session?.csrfEndpoint;
                        const refreshEndpoint = runtime?.schema?.value?.contextRefreshEndpoint;
                        const runRecover = async (): Promise<boolean> => {
                            if (isCsrfMismatch && csrfEndpoint) {
                                const refreshed = await sessionRecovery.refreshCsrf();
                                return (
                                    Boolean(refreshed) &&
                                    !isDisposed &&
                                    !sessionRecovery.authMismatch.value
                                );
                            }
                            let refreshed: string | null = null;
                            if (status === 419 && csrfEndpoint) {
                                refreshed = await sessionRecovery.refreshCsrf();
                                if (isDisposed || sessionRecovery.authMismatch.value) {
                                    return false;
                                }
                            }
                            if (refreshEndpoint) {
                                return await sessionRecovery.recover();
                            }
                            return Boolean(refreshed);
                        };

                        void runRecover().then((recovered) => {
                            if (isDisposed) {
                                finish();
                                return;
                            }
                            if (recovered && !sessionRecovery.authMismatch.value) {
                                retryWithUpdatedToken();
                                return;
                            }
                            emitInvalidError(
                                serverMessage ??
                                    'Your session has expired. Please reload the page and try again.',
                                status,
                            );
                        });
                    }
                };

                activeInertiaCleanup?.();
                activeInertiaCleanup = cleanup;
                if (typeof document !== 'undefined') {
                    document.addEventListener('inertia:invalid', onInertiaInvalid);
                }

                const visitPayload = buildInlinePayload(fieldPath);
                const inertiaHeaders: Record<string, string> = {
                    'X-Form-Builder': '1',
                    ...headers,
                    ...(currentContextToken.value
                        ? { 'X-Form-Context-Token': currentContextToken.value }
                        : {}),
                };

                router.visit(url, {
                    method: inertiaMethod,
                    data: toInertiaPayload(visitPayload),
                    headers: inertiaHeaders,
                    preserveScroll: true,
                    preserveState: true,
                    onStart: () => {
                        started = true;
                    },
                    onSuccess: (page) => {
                        if (isDisposed) {
                            return;
                        }
                        const rotated = readRotatedToken(page);
                        if (rotated) {
                            currentContextToken.value = rotated;
                        }
                        committedValue.value = cloneValue(draftValue.value);
                        inlineErrors.value = [];
                        isOpen.value = false;
                        announceSaved();
                        emit('saved', {
                            field: fieldPath,
                            value: cloneValue(committedValue.value),
                            response: page,
                        });
                        emit('open-change', false);
                        void restoreTriggerFocus();
                    },
                    onError: (errors) => {
                        if (isDisposed) {
                            return;
                        }
                        const messages = normalizeInertiaErrors(errors, fieldPath);
                        inlineErrors.value = messages;
                        emit('error', { field: fieldPath, errors: messages, status: 422 });
                    },
                    onCancel: () => {
                        if (!handlingInvalid) {
                            finish();
                        }
                    },
                    onFinish: () => {
                        if (!handlingInvalid) {
                            finish();
                        }
                    },
                });
            });

        await executeInertiaSave(false);
        return;
    }

    activeController?.abort();
    const controller = new AbortController();
    activeController = controller;

    try {
        const response = await formFetch<unknown>(url, {
            method: props.method,
            body: payload,
            contextToken: currentContextToken.value,
            headers,
            signal: controller.signal,
        });

        if (isDisposed || activeController !== controller) {
            return;
        }

        const rotated = readRotatedToken(response);
        if (rotated) {
            currentContextToken.value = rotated;
        }

        committedValue.value = cloneValue(draftValue.value);
        inlineErrors.value = [];
        isOpen.value = false;
        announceSaved();
        emit('saved', {
            field: fieldPath,
            value: cloneValue(committedValue.value),
            response,
        });
        emit('open-change', false);
        void restoreTriggerFocus();
    } catch (err) {
        if (isAbortError(err) || isDisposed || activeController !== controller) {
            return;
        }
        const extracted = extractInlineErrors(err, fieldPath);
        inlineErrors.value = extracted.messages;
        emit('error', {
            field: fieldPath,
            errors: extracted.messages,
            ...(extracted.status !== undefined ? { status: extracted.status } : {}),
        });
    } finally {
        if (activeController === controller) {
            activeController = null;
        }
        if (!isDisposed) {
            saving.value = false;
        }
    }
}

function handleEditorKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        cancelEdit();
        return;
    }
    if (event.key !== 'Enter') {
        return;
    }
    if (event.isComposing || event.keyCode === 229) {
        return;
    }
    if (event.shiftKey || event.ctrlKey || event.metaKey || event.altKey) {
        return;
    }
    const target = event.target;
    if (
        target instanceof Element &&
        target.closest(
            'textarea, button, [role="listbox"], [role="combobox"][aria-expanded="true"], [contenteditable="true"], [contenteditable=""]',
        ) !== null
    ) {
        return;
    }
    if (target instanceof HTMLElement && target.isContentEditable) {
        return;
    }
    event.preventDefault();
    void save();
}

defineExpose({
    open: openEditor,
    cancel: cancelEdit,
    save,
    isOpen,
    contextToken: currentContextToken,
});
</script>

<template>
    <div
        v-if="targetField"
        :data-slot="DATA_SLOT.fieldInline"
        :data-form-field="targetField.path"
        :data-editable="isEditable ? 'true' : 'false'"
        :data-placement="props.placement"
        class="inline-flex max-w-full flex-col gap-1"
    >
        <template v-if="!isEditable">
            <slot
                name="display"
                :value="committedValue"
                :display-text="displayText"
                :field="targetField"
                :editable="false"
                :open="false"
            >
                <span class="text-sm text-fb-foreground">{{ displayText }}</span>
            </slot>
        </template>

        <PopoverRoot
            v-else-if="props.placement === 'popover'"
            :open="isOpen"
            @update:open="handlePopoverOpenChange"
        >
            <PopoverTrigger as-child>
                <button
                    ref="triggerEl"
                    type="button"
                    data-inline-trigger
                    :aria-label="`Edit ${targetField.label || targetField.name}: ${displayText}`"
                    class="group inline-flex max-w-full items-center gap-1.5 rounded-[var(--radius-fb-input)] px-1.5 py-0.5 text-start text-sm text-fb-foreground fb-touch-target motion-safe:transition-colors hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                >
                    <slot
                        name="display"
                        :value="committedValue"
                        :display-text="displayText"
                        :field="targetField"
                        :editable="true"
                        :open="isOpen"
                    >
                        <span class="truncate">{{ displayText }}</span>
                    </slot>
                    <component
                        :is="editIcon"
                        v-if="editIcon"
                        class="size-3.5 shrink-0 text-fb-muted opacity-70 group-hover:opacity-100"
                        aria-hidden="true"
                    />
                    <svg
                        v-else
                        class="size-3.5 shrink-0 text-fb-muted opacity-70 group-hover:opacity-100"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        aria-hidden="true"
                    >
                        <path
                            d="M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        />
                    </svg>
                </button>
            </PopoverTrigger>

            <PopoverPortal>
                <PopoverContent
                    side="bottom"
                    align="start"
                    :side-offset="6"
                    :style="popoverStyle"
                    data-inline-popover
                    class="w-72 space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-3 text-fb-foreground shadow-lg focus:outline-none"
                    @escape-key-down.prevent="cancelEdit"
                >
                    <div
                        ref="editorContainerEl"
                        class="space-y-2.5"
                        @keydown="handleEditorKeydown"
                    >
                        <component
                            :is="fieldComponent"
                            v-if="fieldComponent && inlineFieldSchema"
                            :id="fieldId"
                            :field="inlineFieldSchema"
                            :model-value="draftValue"
                            :errors="inlineErrors"
                            :disabled="saving"
                            :readonly="false"
                            :required="isRequired"
                            :loading="saving"
                            @update:model-value="handleDraftUpdate"
                        />
                        <p v-else class="text-xs text-fb-muted">
                            Unregistered field component: {{ targetField.component }}
                        </p>

                        <div
                            v-if="inlineErrors.length > 0"
                            :data-slot="DATA_SLOT.fieldError"
                            role="alert"
                            class="space-y-0.5 text-xs text-fb-danger"
                        >
                            <p v-for="(err, idx) in inlineErrors" :key="idx">{{ err }}</p>
                        </div>

                        <div class="flex items-center justify-end gap-2 pt-1">
                            <button
                                type="button"
                                data-inline-cancel
                                :disabled="saving"
                                :class="
                                    cn(
                                        'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-2.5 py-1 text-xs font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:opacity-50',
                                        ACTION_VARIANT_CLASSES.ghost,
                                    )
                                "
                                @click="cancelEdit"
                            >
                                {{ props.cancelLabel }}
                            </button>
                            <button
                                type="button"
                                data-inline-save
                                :disabled="saving || !fieldComponent"
                                :class="
                                    cn(
                                        'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-3 py-1 text-xs font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50',
                                        ACTION_VARIANT_CLASSES.primary,
                                    )
                                "
                                @click="save"
                            >
                                {{ saving ? 'Saving...' : props.saveLabel }}
                            </button>
                        </div>
                    </div>
                </PopoverContent>
            </PopoverPortal>
        </PopoverRoot>

        <template v-else>
            <button
                v-if="!isOpen"
                ref="triggerEl"
                type="button"
                data-inline-trigger
                :aria-expanded="isOpen ? 'true' : 'false'"
                :aria-label="`Edit ${targetField.label || targetField.name}: ${displayText}`"
                class="group inline-flex max-w-full items-center gap-1.5 rounded-[var(--radius-fb-input)] px-1.5 py-0.5 text-start text-sm text-fb-foreground fb-touch-target motion-safe:transition-colors hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                @click="openEditor"
            >
                <slot
                    name="display"
                    :value="committedValue"
                    :display-text="displayText"
                    :field="targetField"
                    :editable="true"
                    :open="false"
                >
                    <span class="truncate">{{ displayText }}</span>
                </slot>
                <component
                    :is="editIcon"
                    v-if="editIcon"
                    class="size-3.5 shrink-0 text-fb-muted opacity-70 group-hover:opacity-100"
                    aria-hidden="true"
                />
                <svg
                    v-else
                    class="size-3.5 shrink-0 text-fb-muted opacity-70 group-hover:opacity-100"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    aria-hidden="true"
                >
                    <path
                        d="M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    />
                </svg>
            </button>

            <div
                v-else
                ref="editorContainerEl"
                data-inline-panel
                class="space-y-2 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-2.5"
                @keydown="handleEditorKeydown"
            >
                <component
                    :is="fieldComponent"
                    v-if="fieldComponent && inlineFieldSchema"
                    :id="fieldId"
                    :field="inlineFieldSchema"
                    :model-value="draftValue"
                    :errors="inlineErrors"
                    :disabled="saving"
                    :readonly="false"
                    :required="isRequired"
                    :loading="saving"
                    @update:model-value="handleDraftUpdate"
                />
                <p v-else class="text-xs text-fb-muted">
                    Unregistered field component: {{ targetField.component }}
                </p>

                <div
                    v-if="inlineErrors.length > 0"
                    :data-slot="DATA_SLOT.fieldError"
                    role="alert"
                    class="space-y-0.5 text-xs text-fb-danger"
                >
                    <p v-for="(err, idx) in inlineErrors" :key="idx">{{ err }}</p>
                </div>

                <div class="flex items-center justify-end gap-2">
                    <button
                        type="button"
                        data-inline-cancel
                        :disabled="saving"
                        :class="
                            cn(
                                'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-2.5 py-1 text-xs font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:opacity-50',
                                ACTION_VARIANT_CLASSES.ghost,
                            )
                        "
                        @click="cancelEdit"
                    >
                        {{ props.cancelLabel }}
                    </button>
                    <button
                        type="button"
                        data-inline-save
                        :disabled="saving || !fieldComponent"
                        :class="
                            cn(
                                'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-3 py-1 text-xs font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50',
                                ACTION_VARIANT_CLASSES.primary,
                            )
                        "
                        @click="save"
                    >
                        {{ saving ? 'Saving...' : props.saveLabel }}
                    </button>
                </div>
            </div>
        </template>

        <span
            class="sr-only"
            role="status"
            aria-live="polite"
            aria-atomic="true"
        >
            {{ savedAnnouncement }}
        </span>
    </div>
</template>

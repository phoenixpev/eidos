<script setup lang="ts">
import {
    computed,
    effectScope,
    nextTick,
    onBeforeUnmount,
    ref,
    shallowRef,
    useTemplateRef,
    watch,
    watchPostEffect,
    type EffectScope,
} from 'vue';
import { useFormBuilderRegistry, useOptionalFormRuntime } from '../../composables/context';
import {
    DEFAULT_POLL_INITIAL_MS,
    DEFAULT_POLL_MAX_MS,
    DEFAULT_POLL_TIMEOUT_SECONDS,
    deriveUploadItemState,
    isTerminalUploadStatus,
    useUploadStatus,
    type UseUploadStatusReturn,
} from '../../composables/useUploadStatus';
import { cn } from '../../engine/cn';
import { formFetch, isAbortError } from '../../engine/http';
import type {
    FieldComponentProps,
    FileFieldScanSchema,
    TempUploadStatusResponse,
    TempUploadWireStatus,
    UploadItemState,
    UploadScanState,
    UploadedFilePayload,
} from '../../types';
import FieldWrapper from './shared/FieldWrapper.vue';
import FormUploadScanStatus from './shared/FormUploadScanStatus.vue';

type UploadModelValue = UploadedFilePayload | UploadedFilePayload[] | null;

interface PendingUpload {
    id: string;
    name: string;
    size: number;
    controller: AbortController;
}

interface ManagedScanEntry {
    scope: EffectScope;
    controller: UseUploadStatusReturn;
}

interface DisplayUploadItem {
    item: UploadedFilePayload;
    inModel: boolean;
    itemState: UploadItemState;
    message: string | null;
    retrying: boolean;
    showRetry: boolean;
    previewUrl: string | null;
}

const SUBMIT_BUTTON_SELECTOR =
    'button[type="submit"], button:not([type]), input[type="submit"]';
const PENDING_UPLOAD_SELECTOR =
    '[data-slot="upload-item"][data-state="uploading"], [data-slot="upload-item"][data-state="processing"], [data-slot="upload-item"][data-state="scanning"]';
const ENCODED_TOKEN_PLACEHOLDER_RE = /%7btoken%7d/gi;

function parseScanConfig(raw: unknown): FileFieldScanSchema | null {
    if (typeof raw !== 'object' || raw === null || Array.isArray(raw)) {
        return null;
    }
    if (!('enabled' in raw) || raw.enabled !== true) {
        return null;
    }
    const statusEndpoint =
        'statusEndpoint' in raw && typeof raw.statusEndpoint === 'string'
            ? raw.statusEndpoint.trim()
            : '';
    const rescanEndpoint =
        'rescanEndpoint' in raw && typeof raw.rescanEndpoint === 'string'
            ? raw.rescanEndpoint.trim()
            : '';
    const pollInitialMs =
        'pollInitialMs' in raw &&
        typeof raw.pollInitialMs === 'number' &&
        Number.isFinite(raw.pollInitialMs) &&
        raw.pollInitialMs > 0
            ? raw.pollInitialMs
            : DEFAULT_POLL_INITIAL_MS;
    const pollMaxMs =
        'pollMaxMs' in raw &&
        typeof raw.pollMaxMs === 'number' &&
        Number.isFinite(raw.pollMaxMs) &&
        raw.pollMaxMs > 0
            ? raw.pollMaxMs
            : DEFAULT_POLL_MAX_MS;
    const timeoutSeconds =
        'timeoutSeconds' in raw &&
        typeof raw.timeoutSeconds === 'number' &&
        Number.isFinite(raw.timeoutSeconds) &&
        raw.timeoutSeconds > 0
            ? raw.timeoutSeconds
            : DEFAULT_POLL_TIMEOUT_SECONDS;
    return {
        enabled: true,
        statusEndpoint,
        rescanEndpoint,
        pollInitialMs,
        pollMaxMs,
        timeoutSeconds,
    };
}

function resolveTokenEndpoint(
    template: string,
    token: string,
    fallbackSuffix: 'status' | 'rescan',
    baseUploadEndpoint: string,
): string {
    const encodedToken = encodeURIComponent(token);
    const trimmed = template.trim();
    if (trimmed.length > 0) {
        if (trimmed.includes('{token}')) {
            return trimmed.replaceAll('{token}', encodedToken);
        }
        const replacedEncoded = trimmed.replace(ENCODED_TOKEN_PLACEHOLDER_RE, encodedToken);
        if (replacedEncoded !== trimmed) {
            return replacedEncoded;
        }
        const withoutTrailingSlash = trimmed.replace(/\/+$/, '');
        return `${withoutTrailingSlash}/${encodedToken}/${fallbackSuffix}`;
    }
    if (baseUploadEndpoint.length > 0) {
        const withoutTrailingSlash = baseUploadEndpoint.replace(/\/+$/, '');
        return `${withoutTrailingSlash}/${encodedToken}/${fallbackSuffix}`;
    }
    return '';
}

function isBlockedUploadPayload(
    status: TempUploadWireStatus | null | undefined,
    scan: Readonly<UploadScanState> | null | undefined,
): boolean {
    return (
        status === 'infected' ||
        status === 'quarantined' ||
        status === 'rejected' ||
        scan?.status === 'infected' ||
        (status === 'uploaded' && scan?.status === 'unscannable')
    );
}

function isPendingItemState(state: UploadItemState): boolean {
    return state === 'uploading' || state === 'processing' || state === 'scanning';
}

function hasStatusRemoveAction(state: UploadItemState): boolean {
    return (
        state === 'infected' ||
        state === 'scan_failed' ||
        state === 'rejected' ||
        state === 'error'
    );
}

function shouldManageScanEntry(item: UploadedFilePayload): boolean {
    if (item.status === undefined) {
        return false;
    }
    if (!isTerminalUploadStatus(item.status, item.scan ?? null)) {
        return true;
    }
    return (
        item.status === 'scan_failed' ||
        (item.status === 'uploaded' && item.scan?.status === 'error')
    );
}

const props = defineProps<FieldComponentProps<UploadModelValue>>();

const emit = defineEmits<{
    'update:modelValue': [value: UploadModelValue];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const registry = useFormBuilderRegistry();
const resumableComponent = computed(() => registry.resolveComponent('resumable-uploader') ?? null);
const resumableConfig = computed<Record<string, unknown> | null>(() => {
    const raw = props.field.resumable ?? props.field.props.resumable;
    return raw && typeof raw === 'object' && !Array.isArray(raw)
        ? (raw as Record<string, unknown>)
        : raw === true
          ? {}
          : null;
});
const isNativeOff = computed(() => runtime?.schema.value.validation?.validationMode === 'off');
const nativeRequired = computed<boolean | undefined>(() =>
    isNativeOff.value
        ? undefined
        : (props.nativeAttrs?.required ?? props.required) && items.value.length === 0,
);
const rootEl = useTemplateRef<HTMLElement>('rootEl');
const fileInputRef = useTemplateRef<HTMLInputElement>('fileInput');

const isDragging = shallowRef(false);
const uploadError = shallowRef<string | null>(null);
const pendingUploads = ref<PendingUpload[]>([]);
const retainedItems = shallowRef<UploadedFilePayload[]>([]);
const scanRegistryVersion = shallowRef(0);
const managedScanEntries = new Map<string, ManagedScanEntry>();
let pendingCounter = 0;
let singleUploadSeq = 0;
let multiUploadSeq = 0;
let isUnmounted = false;
let activeSingleUploadController: AbortController | null = null;
let attachedForm: HTMLFormElement | null = null;

function disposeScanEntry(token: string): void {
    const entry = managedScanEntries.get(token);
    if (!entry) {
        return;
    }
    managedScanEntries.delete(token);
    entry.controller.dispose();
    entry.scope.stop();
    scanRegistryVersion.value += 1;
}

function disposeAllScanEntries(): void {
    if (managedScanEntries.size === 0) {
        return;
    }
    const entries = Array.from(managedScanEntries.values());
    managedScanEntries.clear();
    for (const entry of entries) {
        entry.controller.dispose();
        entry.scope.stop();
    }
    scanRegistryVersion.value += 1;
}

function disposeScanEntriesNotIn(activeTokens: ReadonlySet<string>): void {
    let removed = false;
    for (const [token, entry] of managedScanEntries) {
        if (!activeTokens.has(token)) {
            managedScanEntries.delete(token);
            entry.controller.dispose();
            entry.scope.stop();
            removed = true;
        }
    }
    if (removed) {
        scanRegistryVersion.value += 1;
    }
}

function focusFirstPendingItem(form: HTMLFormElement): void {
    const firstPending = form.querySelector<HTMLElement>(PENDING_UPLOAD_SELECTOR);
    if (!firstPending) {
        return;
    }
    if (!firstPending.hasAttribute('tabindex')) {
        firstPending.setAttribute('tabindex', '-1');
    }
    firstPending.focus();
}

function handleFormSubmitGuard(event: Event): void {
    if (!hasPendingScans.value) {
        return;
    }
    event.preventDefault();
    event.stopPropagation();
    if (attachedForm) {
        focusFirstPendingItem(attachedForm);
    }
}

function handleSubmitButtonClickGuard(event: MouseEvent): void {
    if (!hasPendingScans.value || !attachedForm) {
        return;
    }
    const target = event.target;
    if (!(target instanceof Element)) {
        return;
    }
    const submitControl = target.closest(SUBMIT_BUTTON_SELECTOR);
    if (!submitControl || !attachedForm.contains(submitControl)) {
        return;
    }
    event.preventDefault();
    event.stopPropagation();
    focusFirstPendingItem(attachedForm);
}

function releasePendingFormGuard(): void {
    if (attachedForm === null) {
        return;
    }
    const form = attachedForm;
    attachedForm = null;
    form.removeEventListener('submit', handleFormSubmitGuard, true);
    form.removeEventListener('click', handleSubmitButtonClickGuard, true);
    const root = rootEl.value;
    const othersPending = Array.from(
        form.querySelectorAll<HTMLElement>(PENDING_UPLOAD_SELECTOR),
    ).some((el) => !root?.contains(el));
    if (!othersPending) {
        form.removeAttribute('data-pending-scans');
        for (const btn of form.querySelectorAll<HTMLElement>(
            '[data-fb-pending-scan-disabled="true"]',
        )) {
            btn.removeAttribute('aria-disabled');
            btn.removeAttribute('data-fb-pending-scan-disabled');
        }
    }
}

function acquirePendingFormGuard(): void {
    const form = rootEl.value?.closest('form') ?? null;
    if (!form) {
        return;
    }
    if (attachedForm !== form) {
        releasePendingFormGuard();
        attachedForm = form;
        form.addEventListener('submit', handleFormSubmitGuard, true);
        form.addEventListener('click', handleSubmitButtonClickGuard, true);
    }
    form.setAttribute('data-pending-scans', 'true');
    for (const btn of form.querySelectorAll<HTMLElement>(SUBMIT_BUTTON_SELECTOR)) {
        if (btn.getAttribute('aria-disabled') !== 'true') {
            btn.setAttribute('aria-disabled', 'true');
            btn.setAttribute('data-fb-pending-scan-disabled', 'true');
        }
    }
}

onBeforeUnmount(() => {
    isUnmounted = true;
    singleUploadSeq += 1;
    multiUploadSeq += 1;
    activeSingleUploadController = null;
    for (const item of pendingUploads.value) {
        item.controller.abort();
    }
    pendingUploads.value = [];
    releasePendingFormGuard();
    disposeAllScanEntries();
    retainedItems.value = [];
});

const isMultiple = computed(() => props.field.props.multiple === true);
const scanConfig = computed<FileFieldScanSchema | null>(() =>
    parseScanConfig(props.field.props.scanning),
);
const scanningEnabled = computed<boolean>(() => scanConfig.value !== null);
const accept = computed(() => {
    const raw = props.field.props.accept;
    if (Array.isArray(raw)) {
        return raw.filter((item): item is string => typeof item === 'string').join(',');
    }
    return typeof raw === 'string' && raw.length > 0 ? raw : undefined;
});

const maxFiles = computed<number | null>(() => {
    const raw = props.field.props.maxFiles;
    return typeof raw === 'number' && Number.isFinite(raw) && raw > 0 ? raw : null;
});

const maxSizeBytes = computed<number | null>(() => {
    const bytes = props.field.props.maxSizeBytes;
    if (typeof bytes === 'number' && Number.isFinite(bytes) && bytes > 0) {
        return bytes;
    }
    const kb =
        props.field.props.maxFileSize ??
        props.field.props.maxSizeKb ??
        props.field.props.maxSize;
    if (typeof kb === 'number' && Number.isFinite(kb) && kb > 0) {
        return kb * 1024;
    }
    return null;
});

const uploadFieldPath = computed<string>(() =>
    typeof props.field.props?.uploadFieldPath === 'string' &&
    props.field.props.uploadFieldPath !== ''
        ? props.field.props.uploadFieldPath
        : props.field.path,
);

const uploadEndpoint = computed<string>(() => {
    const explicit = props.field.props.uploadEndpoint ?? props.field.props.endpoint;
    if (typeof explicit === 'string' && explicit.trim().length > 0) {
        return explicit.trim();
    }
    const validationEndpoint = runtime?.schema.value.validation.endpoint;
    if (typeof validationEndpoint === 'string' && validationEndpoint.endsWith('/validate')) {
        return `${validationEndpoint.slice(0, -'/validate'.length)}/uploads/temp`;
    }
    if (runtime?.schema.value.id) {
        return `/_form-builder/${encodeURIComponent(runtime.schema.value.id)}/uploads/temp`;
    }
    return '';
});

const items = computed<UploadedFilePayload[]>(() => {
    if (Array.isArray(props.modelValue)) {
        return props.modelValue;
    }
    if (props.modelValue && typeof props.modelValue === 'object') {
        return [props.modelValue];
    }
    return [];
});

const isBusy = computed(() => props.loading || pendingUploads.value.length > 0);
const isControlDisabled = computed(() => props.disabled || props.readonly);

const displayItems = computed<DisplayUploadItem[]>(() => {
    if (!scanningEnabled.value) {
        return [];
    }
    // Track additions and disposals inside the imperative controller map.
    void scanRegistryVersion.value;

    const modelList = items.value;
    const seen = new Set<string>();
    const combined: Array<{ item: UploadedFilePayload; inModel: boolean }> = [];

    for (const item of modelList) {
        seen.add(item.token);
        combined.push({ item, inModel: true });
    }
    for (const item of retainedItems.value) {
        if (!seen.has(item.token)) {
            seen.add(item.token);
            combined.push({ item, inModel: false });
        }
    }

    return combined.map(({ item, inModel }) => {
        const managed = managedScanEntries.get(item.token);
        const itemState: UploadItemState = managed
            ? managed.controller.itemState.value
            : item.status !== undefined
              ? deriveUploadItemState(item.status, item.scan ?? null)
              : 'ready';
        const message = managed
            ? (managed.controller.error.value ??
              managed.controller.scan.value?.message ??
              item.scan?.message ??
              null)
            : (item.scan?.message ?? null);
        const retrying = managed ? managed.controller.rescanning.value : false;
        const showRetry = managed ? !managed.controller.rescanBlocked.value : true;
        const previewUrl =
            itemState !== 'ready'
                ? null
                : managed
                  ? managed.controller.previewUrl.value
                  : (item.previewUrl ?? null);

        return {
            item,
            inModel,
            itemState,
            message,
            retrying,
            showRetry,
            previewUrl,
        };
    });
});

const hasPendingScans = computed<boolean>(() => {
    if (!scanningEnabled.value) {
        return false;
    }
    if (pendingUploads.value.length > 0) {
        return true;
    }
    return displayItems.value.some((entry) => isPendingItemState(entry.itemState));
});

function retainBlockedItem(item: UploadedFilePayload): void {
    const sanitized: UploadedFilePayload = {
        ...item,
        previewUrl: null,
    };
    const idx = retainedItems.value.findIndex((entry) => entry.token === item.token);
    if (idx >= 0) {
        const next = [...retainedItems.value];
        next[idx] = sanitized;
        retainedItems.value = next;
    } else {
        retainedItems.value = [...retainedItems.value, sanitized];
    }
}

function clearRetainedItems(exceptToken?: string): void {
    const next: UploadedFilePayload[] = [];
    for (const entry of retainedItems.value) {
        if (exceptToken !== undefined && entry.token === exceptToken) {
            next.push(entry);
        } else if (!items.value.some((modelItem) => modelItem.token === entry.token)) {
            disposeScanEntry(entry.token);
        }
    }
    retainedItems.value = next;
}

function handleScanStatusUpdate(
    token: string,
    response: TempUploadStatusResponse,
): void {
    if (isUnmounted || !scanningEnabled.value) {
        return;
    }
    const modelMatch = items.value.find((entry) => entry.token === token);
    const retainedMatch = retainedItems.value.find((entry) => entry.token === token);
    const base = modelMatch ?? retainedMatch;
    if (!base) {
        return;
    }

    const blocked = isBlockedUploadPayload(response.status, response.scan);
    const updated: UploadedFilePayload = {
        ...base,
        status: response.status,
        scan: response.scan,
        previewUrl: blocked ? null : response.previewUrl,
    };

    if (blocked) {
        retainBlockedItem(updated);
        if (modelMatch) {
            commitList(items.value.filter((entry) => entry.token !== token));
        }
        return;
    }

    if (retainedMatch) {
        retainedItems.value = retainedItems.value.map((entry) =>
            entry.token === token ? updated : entry,
        );
    }

    if (modelMatch) {
        commitList(items.value.map((entry) => (entry.token === token ? updated : entry)));
    }
}

function ensureScanEntry(item: UploadedFilePayload): ManagedScanEntry | null {
    const cfg = scanConfig.value;
    if (!cfg || isUnmounted) {
        return null;
    }
    const existing = managedScanEntries.get(item.token);
    if (existing) {
        return existing;
    }

    const token = item.token;
    const initialState =
        item.status !== undefined
            ? deriveUploadItemState(item.status, item.scan ?? null)
            : 'ready';
    const scope = effectScope();
    const controller = scope.run(() =>
        useUploadStatus({
            statusEndpoint: () => {
                const current = scanConfig.value;
                return current
                    ? resolveTokenEndpoint(
                          current.statusEndpoint,
                          token,
                          'status',
                          uploadEndpoint.value,
                      )
                    : '';
            },
            rescanEndpoint: () => {
                const current = scanConfig.value;
                return current
                    ? resolveTokenEndpoint(
                          current.rescanEndpoint,
                          token,
                          'rescan',
                          uploadEndpoint.value,
                      )
                    : '';
            },
            contextToken: () => runtime?.contextToken.value ?? null,
            initialStatus: item.status ?? null,
            initialScan: item.scan ?? null,
            initialPreviewUrl: initialState === 'ready' ? (item.previewUrl ?? null) : null,
            pollInitialMs: cfg.pollInitialMs,
            pollMaxMs: cfg.pollMaxMs,
            timeoutSeconds: cfg.timeoutSeconds,
            onStatus: (response) => handleScanStatusUpdate(token, response),
        }),
    );

    if (!controller) {
        scope.stop();
        return null;
    }

    const entry: ManagedScanEntry = { scope, controller };
    managedScanEntries.set(token, entry);
    scanRegistryVersion.value += 1;
    return entry;
}

function syncScanState(): void {
    if (!scanningEnabled.value) {
        disposeAllScanEntries();
        if (retainedItems.value.length > 0) {
            retainedItems.value = [];
        }
        return;
    }

    const modelList = items.value;
    const modelTokens = new Set(modelList.map((entry) => entry.token));

    if (!isMultiple.value && modelList.length > 0 && retainedItems.value.length > 0) {
        retainedItems.value = retainedItems.value.filter((entry) =>
            modelTokens.has(entry.token),
        );
    }

    const blockedInModel = modelList.filter((entry) =>
        isBlockedUploadPayload(entry.status, entry.scan),
    );
    if (blockedInModel.length > 0) {
        for (const blocked of blockedInModel) {
            retainBlockedItem(blocked);
        }
        commitList(modelList.filter((entry) => !isBlockedUploadPayload(entry.status, entry.scan)));
    }

    const activeTokens = new Set<string>();
    for (const entry of modelList) {
        activeTokens.add(entry.token);
        if (shouldManageScanEntry(entry)) {
            ensureScanEntry(entry);
        }
    }
    for (const entry of retainedItems.value) {
        activeTokens.add(entry.token);
        if (shouldManageScanEntry(entry)) {
            ensureScanEntry(entry);
        }
    }

    disposeScanEntriesNotIn(activeTokens);
}

watch([scanConfig, items], syncScanState, { immediate: true });

watchPostEffect(() => {
    if (hasPendingScans.value) {
        acquirePendingFormGuard();
    } else {
        releasePendingFormGuard();
    }
});

function formatBytes(bytes: number): string {
    if (!Number.isFinite(bytes) || bytes <= 0) {
        return '0 B';
    }
    const units = ['B', 'KB', 'MB', 'GB'];
    let value = bytes;
    let unitIndex = 0;
    while (value >= 1024 && unitIndex < units.length - 1) {
        value /= 1024;
        unitIndex += 1;
    }
    return `${value < 10 && unitIndex > 0 ? value.toFixed(1) : Math.round(value)} ${units[unitIndex] ?? 'B'}`;
}

function commitList(next: UploadedFilePayload[]): void {
    if (isMultiple.value) {
        emit('update:modelValue', next);
    } else {
        emit('update:modelValue', next[0] ?? null);
    }
}

function openFilePicker(): void {
    if (isControlDisabled.value) {
        return;
    }
    fileInputRef.value?.click();
}

function validateFileClientSide(file: File): string | null {
    if (maxSizeBytes.value !== null && file.size > maxSizeBytes.value) {
        return `"${file.name}" exceeds the maximum size of ${formatBytes(maxSizeBytes.value)}.`;
    }
    return null;
}

async function uploadSingleFile(
    file: File,
    onControllerCreated?: (controller: AbortController) => void,
): Promise<UploadedFilePayload | null> {
    if (!uploadEndpoint.value) {
        uploadError.value = 'Upload endpoint is not configured.';
        return null;
    }

    const clientError = validateFileClientSide(file);
    if (clientError) {
        uploadError.value = clientError;
        return null;
    }

    const controller = new AbortController();
    onControllerCreated?.(controller);
    const pendingId = `upload-${++pendingCounter}`;
    pendingUploads.value = [
        ...pendingUploads.value,
        { id: pendingId, name: file.name, size: file.size, controller },
    ];

    try {
        const formData = new FormData();
        formData.append('file', file);
        formData.append('field', uploadFieldPath.value);
        const token = runtime?.contextToken.value;
        if (token) {
            formData.append('contextToken', token);
        }

        const shouldFetchClearance =
            runtime?.botDetection?.enabled.value === true &&
            runtime.botDetection.endpointMode('uploads') === 'clearance';
        let botClearance: string | null = null;
        if (shouldFetchClearance) {
            botClearance = runtime?.getBotClearance
                ? await runtime.getBotClearance('uploads')
                : await runtime!.botDetection!.getClearance();
            if (isUnmounted || controller.signal.aborted) {
                return null;
            }
        }

        const result = await formFetch<UploadedFilePayload>(uploadEndpoint.value, {
            method: 'POST',
            contextToken: token,
            botClearance,
            body: formData,
            signal: controller.signal,
        });

        if (result?.token) {
            runtime?.emitEvent?.('upload-status', {
                path: uploadFieldPath.value,
                token: result.token,
                status: result.status ?? 'uploaded',
                progress: 100,
            });
        }

        return result;
    } catch (err) {
        if (isAbortError(err)) {
            return null;
        }
        uploadError.value =
            err instanceof Error ? err.message : `Failed to upload "${file.name}".`;
        return null;
    } finally {
        if (activeSingleUploadController === controller) {
            activeSingleUploadController = null;
        }
        pendingUploads.value = pendingUploads.value.filter((item) => item.id !== pendingId);
    }
}

async function processFiles(fileList: FileList | File[]): Promise<void> {
    if (isControlDisabled.value) {
        return;
    }
    const incoming = Array.from(fileList);
    if (incoming.length === 0) {
        return;
    }

    uploadError.value = null;

    if (!isMultiple.value) {
        const firstFile = incoming[0];
        if (!firstFile) {
            return;
        }
        activeSingleUploadController?.abort();
        const seq = ++singleUploadSeq;
        const result = await uploadSingleFile(firstFile, (controller) => {
            activeSingleUploadController = controller;
        });
        if (isUnmounted || seq !== singleUploadSeq) {
            if (result) {
                void deleteTempUploadBestEffort(result.token);
            }
            return;
        }
        if (!result) {
            return;
        }
        const previous = items.value[0];
        if (scanningEnabled.value && isBlockedUploadPayload(result.status, result.scan)) {
            clearRetainedItems(result.token);
            if (previous?.token && previous.token !== result.token) {
                disposeScanEntry(previous.token);
            }
            retainBlockedItem(result);
            if (previous) {
                commitList([]);
                if (previous.token && previous.token !== result.token && uploadEndpoint.value) {
                    void deleteTempUploadBestEffort(previous.token);
                }
            }
            return;
        }
        if (scanningEnabled.value) {
            clearRetainedItems(result.token);
            if (previous?.token && previous.token !== result.token) {
                disposeScanEntry(previous.token);
            }
        }
        commitList([result]);
        if (previous?.token && previous.token !== result.token && uploadEndpoint.value) {
            void deleteTempUploadBestEffort(previous.token);
        }
        await nextTick();
        if (isUnmounted || seq !== singleUploadSeq) {
            return;
        }
        if (scanningEnabled.value && shouldManageScanEntry(result)) {
            ensureScanEntry(result);
        }
        return;
    }

    let selected: File[];
    if (maxFiles.value !== null) {
        const remaining = maxFiles.value - items.value.length - pendingUploads.value.length;
        if (remaining <= 0) {
            uploadError.value = `Maximum of ${maxFiles.value} files reached.`;
            return;
        }
        selected = incoming.slice(0, remaining);
        if (incoming.length > remaining) {
            uploadError.value = `Only ${remaining} additional file(s) allowed.`;
        }
    } else {
        selected = incoming;
    }

    const seq = ++multiUploadSeq;
    const isStale = (): boolean => isUnmounted || seq !== multiUploadSeq;
    for (const file of selected) {
        if (isStale()) {
            return;
        }
        if (maxFiles.value !== null && items.value.length >= maxFiles.value) {
            uploadError.value = `Maximum of ${maxFiles.value} files reached.`;
            return;
        }
        const res = await uploadSingleFile(file);
        if (isUnmounted || isStale()) {
            if (res) {
                void deleteTempUploadBestEffort(res.token);
            }
            return;
        }
        if (!res) {
            continue;
        }
        if (maxFiles.value !== null && items.value.length >= maxFiles.value) {
            void deleteTempUploadBestEffort(res.token);
            uploadError.value = `Maximum of ${maxFiles.value} files reached.`;
            return;
        }
        if (scanningEnabled.value && isBlockedUploadPayload(res.status, res.scan)) {
            retainBlockedItem(res);
            continue;
        }
        commitList([...items.value, res]);
        await nextTick();
        if (isUnmounted || isStale()) {
            return;
        }
        if (scanningEnabled.value && shouldManageScanEntry(res)) {
            ensureScanEntry(res);
        }
    }
}

async function deleteTempUploadBestEffort(token: string): Promise<void> {
    if (!uploadEndpoint.value || !token.startsWith('tmp_')) {
        return;
    }
    try {
        await formFetch(`${uploadEndpoint.value}/${encodeURIComponent(token)}`, {
            method: 'DELETE',
            contextToken: runtime?.contextToken.value,
        });
    } catch {
        // Best-effort cleanup; expired temp uploads are pruned server-side.
    }
}

async function handleResumableUploaded(result: UploadedFilePayload): Promise<void> {
    if (isUnmounted || isControlDisabled.value || !result?.token) {
        return;
    }
    uploadError.value = null;
    runtime?.emitEvent?.('upload-status', {
        path: uploadFieldPath.value,
        token: result.token,
        status: result.status ?? 'uploaded',
        progress: 100,
    });
    if (!isMultiple.value) {
        const previous = items.value[0];
        if (scanningEnabled.value && isBlockedUploadPayload(result.status, result.scan)) {
            clearRetainedItems(result.token);
            if (previous?.token && previous.token !== result.token) {
                disposeScanEntry(previous.token);
            }
            retainBlockedItem(result);
            if (previous) {
                commitList([]);
                if (previous.token && previous.token !== result.token && uploadEndpoint.value) {
                    void deleteTempUploadBestEffort(previous.token);
                }
            }
            return;
        }
        if (scanningEnabled.value) {
            clearRetainedItems(result.token);
            if (previous?.token && previous.token !== result.token) {
                disposeScanEntry(previous.token);
            }
        }
        commitList([result]);
        if (previous?.token && previous.token !== result.token && uploadEndpoint.value) {
            void deleteTempUploadBestEffort(previous.token);
        }
        await nextTick();
        if (!isUnmounted && scanningEnabled.value && shouldManageScanEntry(result)) {
            ensureScanEntry(result);
        }
        return;
    }
    if (maxFiles.value !== null && items.value.length >= maxFiles.value) {
        void deleteTempUploadBestEffort(result.token);
        uploadError.value = `Maximum of ${maxFiles.value} files reached.`;
        return;
    }
    if (scanningEnabled.value && isBlockedUploadPayload(result.status, result.scan)) {
        retainBlockedItem(result);
        return;
    }
    if (items.value.some((entry) => entry.token === result.token)) {
        return;
    }
    commitList([...items.value, result]);
    await nextTick();
    if (!isUnmounted && scanningEnabled.value && shouldManageScanEntry(result)) {
        ensureScanEntry(result);
    }
}

function handleFileInputChange(event: Event): void {
    const target = event.target as HTMLInputElement;
    if (target.files) {
        void processFiles(target.files);
    }
    target.value = '';
}

function handleDragOver(event: DragEvent): void {
    if (isControlDisabled.value) {
        return;
    }
    event.preventDefault();
    isDragging.value = true;
}

function handleDragLeave(event: DragEvent): void {
    const target = event.currentTarget as HTMLElement | null;
    const related = event.relatedTarget as Node | null;
    if (!target || !related || !target.contains(related)) {
        isDragging.value = false;
    }
}

function handleDrop(event: DragEvent): void {
    event.preventDefault();
    isDragging.value = false;
    if (isControlDisabled.value) {
        return;
    }
    if (event.dataTransfer?.files?.length) {
        void processFiles(event.dataTransfer.files);
    }
}

function handlePaste(event: ClipboardEvent): void {
    if (isControlDisabled.value) {
        return;
    }
    const files = event.clipboardData?.files;
    if (files && files.length > 0) {
        event.preventDefault();
        void processFiles(files);
    }
}

function retryItem(token: string): void {
    if (isControlDisabled.value || !scanningEnabled.value) {
        return;
    }
    const existing =
        items.value.find((entry) => entry.token === token) ??
        retainedItems.value.find((entry) => entry.token === token);
    if (!existing) {
        return;
    }
    const managed = managedScanEntries.get(token) ?? ensureScanEntry(existing);
    if (!managed || managed.controller.rescanBlocked.value) {
        return;
    }
    void managed.controller.rescan();
}

function removeDisplayItem(token: string): void {
    if (isControlDisabled.value) {
        return;
    }
    const inModel = items.value.some((entry) => entry.token === token);
    const inRetained = retainedItems.value.some((entry) => entry.token === token);
    if (!inModel && !inRetained) {
        return;
    }

    const root = rootEl.value;
    const activeEl = typeof document !== 'undefined' ? document.activeElement : null;
    const itemsBefore = root
        ? Array.from(root.querySelectorAll<HTMLElement>('[data-slot="upload-item"]'))
        : [];
    const removedIndex = itemsBefore.findIndex(
        (el) => el.getAttribute('data-form-upload') === token,
    );
    const removedEl = removedIndex >= 0 ? (itemsBefore[removedIndex] ?? null) : null;
    const shouldRestoreFocus =
        removedEl !== null && activeEl instanceof Node && removedEl.contains(activeEl);
    const fallbackNeighborToken = shouldRestoreFocus
        ? (itemsBefore[removedIndex + 1]?.getAttribute('data-form-upload') ??
              itemsBefore[removedIndex - 1]?.getAttribute('data-form-upload') ??
              null)
        : null;

    disposeScanEntry(token);
    if (inRetained) {
        retainedItems.value = retainedItems.value.filter((entry) => entry.token !== token);
    }
    if (inModel) {
        commitList(items.value.filter((entry) => entry.token !== token));
    }
    void deleteTempUploadBestEffort(token);

    if (shouldRestoreFocus) {
        void nextTick(() => {
            if (isUnmounted) {
                return;
            }
            const currentRoot = rootEl.value;
            if (!currentRoot) {
                return;
            }
            if (fallbackNeighborToken) {
                const neighbor = Array.from(
                    currentRoot.querySelectorAll<HTMLElement>('[data-slot="upload-item"]'),
                ).find((el) => el.getAttribute('data-form-upload') === fallbackNeighborToken);
                if (neighbor) {
                    if (!neighbor.hasAttribute('tabindex')) {
                        neighbor.setAttribute('tabindex', '-1');
                    }
                    neighbor.focus();
                    return;
                }
            }
            currentRoot.querySelector<HTMLElement>('[data-slot="field-input"]')?.focus();
        });
    }
}

function removeItem(index: number): void {
    if (isControlDisabled.value) {
        return;
    }
    const target = items.value[index];
    if (!target) {
        return;
    }
    removeDisplayItem(target.token);
}

function moveItem(index: number, delta: -1 | 1): void {
    if (!isMultiple.value || isControlDisabled.value) {
        return;
    }
    const targetIndex = index + delta;
    if (targetIndex < 0 || targetIndex >= items.value.length) {
        return;
    }
    const next = [...items.value];
    const current = next[index];
    const swap = next[targetIndex];
    if (!current || !swap) {
        return;
    }
    next[index] = swap;
    next[targetIndex] = current;
    commitList(next);
}

const formattedAccept = computed(() => {
    if (!accept.value) {
        return '';
    }
    return accept.value
        .split(',')
        .map((part) => part.trim())
        .filter((part) => part.length > 0)
        .join(', ');
});

const pendingAnnouncement = computed(() => {
    const count = pendingUploads.value.length;
    if (count === 0) {
        return '';
    }
    return count === 1
        ? `Uploading ${pendingUploads.value[0]?.name ?? 'file'}...`
        : `Uploading ${count} files...`;
});

const helperMetaId = computed(() => `${props.id}-meta`);

const helperMeta = computed(() => {
    const parts: string[] = [];
    if (formattedAccept.value) {
        parts.push(`Accepted: ${formattedAccept.value}`);
    }
    if (maxSizeBytes.value !== null) {
        parts.push(`Max size: ${formatBytes(maxSizeBytes.value)}`);
    }
    if (isMultiple.value && maxFiles.value !== null) {
        parts.push(`Up to ${maxFiles.value} files`);
    }
    return parts.join(' • ');
});

function mergeDescribedBy(base: string | undefined): string | undefined {
    const ids = [base, helperMeta.value ? helperMetaId.value : undefined].filter(
        (item): item is string => Boolean(item),
    );
    return ids.length > 0 ? ids.join(' ') : undefined;
}
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :warnings="warnings"
        :positive="positiveMessage"
        :info="infoMessage"
        :actionable-errors="actionableErrors"
        :disabled="disabled"
        :readonly="readonly"
        :required="required"
        :loading="isBusy"
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired }">
            <div ref="rootEl" class="space-y-2.5">
                <div
                    :class="
                        cn(
                            'flex flex-col items-center justify-center gap-2 rounded-[var(--radius-fb-card)] border-2 border-dashed px-4 py-6 text-center transition-colors motion-safe:duration-150',
                            isControlDisabled
                                ? 'bg-fb-surface-muted/60 cursor-not-allowed'
                                : 'bg-fb-surface-muted/30',
                            isDragging && 'bg-fb-primary/5',
                            invalid
                                ? 'border-fb-danger'
                                : isDragging
                                  ? 'border-fb-primary'
                                  : isControlDisabled
                                    ? 'border-fb-border-subtle'
                                    : 'border-fb-border',
                            'focus-within:ring-fb-ring focus-within:ring-2',
                        )
                    "
                    @dragenter.prevent="handleDragOver"
                    @dragover="handleDragOver"
                    @dragleave="handleDragLeave"
                    @drop="handleDrop"
                    @paste="handlePaste"
                >
                    <input
                        :id="id"
                        ref="fileInput"
                        type="file"
                        tabindex="-1"
                        class="sr-only"
                        :name="field.path"
                        :accept="props.nativeAttrs?.accept ?? accept"
                        :multiple="isMultiple"
                        :disabled="isControlDisabled"
                        :required="nativeRequired"
                        :aria-describedby="mergeDescribedBy(describedBy)"
                        :aria-invalid="invalid"
                        :aria-required="ariaRequired"
                        @change="handleFileInputChange"
                    />

                    <span class="sr-only" aria-live="polite">
                        {{ pendingAnnouncement }}
                    </span>

                    <svg
                        aria-hidden="true"
                        :class="cn('text-fb-muted size-6', isControlDisabled && 'opacity-60')"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="1.75"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    >
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
                        <polyline points="17 8 12 3 7 8" />
                        <line x1="12" x2="12" y1="3" y2="15" />
                    </svg>

                    <div class="space-y-1">
                        <p class="text-fb-foreground text-sm">
                            Drop {{ isMultiple ? 'files' : 'a file' }} here, paste, or
                            <button
                                type="button"
                                :disabled="isControlDisabled"
                                :aria-label="
                                    isMultiple
                                        ? `Browse files for ${field.label}`
                                        : `Browse file for ${field.label}`
                                "
                                :aria-describedby="mergeDescribedBy(describedBy)"
                                :aria-invalid="invalid"
                                data-slot="field-input"
                                class="fb-touch-target text-fb-primary focus-visible:ring-fb-ring rounded-sm font-medium underline-offset-4 enabled:hover:underline disabled:cursor-not-allowed disabled:no-underline disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                                @click="openFilePicker"
                                @blur="emit('blur', $event)"
                                @focus="emit('focus', $event)"
                            >
                                browse
                            </button>
                        </p>
                        <p v-if="helperMeta" :id="helperMetaId" class="text-fb-muted text-xs">
                            {{ helperMeta }}
                        </p>
                    </div>
                </div>

                <div
                    v-if="uploadError"
                    role="alert"
                    class="border-fb-danger/30 bg-fb-danger/5 text-fb-danger rounded-[var(--radius-fb-input)] border px-3 py-2 text-start text-xs"
                >
                    {{ uploadError }}
                </div>

                <slot
                    v-if="resumableConfig"
                    name="resumable"
                    :field="field"
                    :config="resumableConfig"
                    :upload-endpoint="uploadEndpoint"
                    :context-token="runtime?.contextToken.value ?? ''"
                    :disabled="isControlDisabled"
                    :on-uploaded="handleResumableUploaded"
                >
                    <component
                        :is="resumableComponent"
                        v-if="resumableComponent"
                        :field="field"
                        :config="resumableConfig"
                        :upload-endpoint="uploadEndpoint"
                        :context-token="runtime?.contextToken.value ?? ''"
                        :disabled="isControlDisabled"
                        :on-uploaded="handleResumableUploaded"
                    />
                </slot>

                <template v-if="scanningEnabled">
                    <ul v-if="pendingUploads.length > 0" class="space-y-1.5">
                        <li
                            v-for="pending in pendingUploads"
                            :key="pending.id"
                            data-slot="upload-item"
                            data-state="uploading"
                            :data-form-upload="pending.id"
                            tabindex="-1"
                            class="border-fb-border bg-fb-surface-muted/40 focus:ring-fb-ring scroll-mt-6 scroll-mb-20 flex flex-col gap-2 rounded-[var(--radius-fb-input)] border px-3 py-2 text-sm focus:ring-2 focus-visible:outline-none"
                        >
                            <div class="flex items-center gap-2.5">
                                <span class="min-w-0 flex-1 truncate text-start">{{ pending.name }}</span>
                                <span class="text-fb-muted shrink-0 text-xs tabular-nums">
                                    {{ formatBytes(pending.size) }}
                                </span>
                            </div>
                            <FormUploadScanStatus
                                state="uploading"
                                :file-name="pending.name"
                                :show-remove="false"
                            />
                        </li>
                    </ul>

                    <ul v-if="displayItems.length > 0" class="space-y-1.5">
                        <li
                            v-for="(entry, idx) in displayItems"
                            :key="entry.item.token"
                            data-slot="upload-item"
                            :data-state="entry.itemState"
                            :data-form-upload="entry.item.token"
                            :tabindex="isPendingItemState(entry.itemState) ? -1 : undefined"
                            class="border-fb-border bg-fb-surface focus:ring-fb-ring scroll-mt-6 scroll-mb-20 flex flex-col gap-2 rounded-[var(--radius-fb-input)] border px-3 py-2 text-sm focus:ring-2 focus-visible:outline-none"
                        >
                            <div class="flex items-center gap-2.5">
                                <svg
                                    aria-hidden="true"
                                    class="text-fb-muted size-4 shrink-0"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                >
                                    <path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z" />
                                    <polyline points="14 2 14 8 20 8" />
                                </svg>

                                <div class="min-w-0 flex-1 text-start">
                                    <p class="text-fb-foreground truncate font-medium">{{ entry.item.name }}</p>
                                    <p class="text-fb-muted text-xs tabular-nums">
                                        {{ formatBytes(entry.item.size) }}
                                    </p>
                                </div>

                                <div v-if="!isControlDisabled" class="flex shrink-0 items-center gap-1">
                                    <button
                                        v-if="isMultiple && items.length > 1 && entry.inModel"
                                        type="button"
                                        :disabled="idx === 0"
                                        :aria-label="`Move ${entry.item.name} up`"
                                        class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-[var(--radius-fb-input)] p-1 disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2"
                                        @click="moveItem(idx, -1)"
                                    >
                                        <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="m18 15-6-6-6 6" />
                                        </svg>
                                    </button>
                                    <button
                                        v-if="isMultiple && items.length > 1 && entry.inModel"
                                        type="button"
                                        :disabled="idx === items.length - 1"
                                        :aria-label="`Move ${entry.item.name} down`"
                                        class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-[var(--radius-fb-input)] p-1 disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2"
                                        @click="moveItem(idx, 1)"
                                    >
                                        <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="m6 9 6 6 6-6" />
                                        </svg>
                                    </button>
                                    <button
                                        v-if="!hasStatusRemoveAction(entry.itemState)"
                                        type="button"
                                        :aria-label="`Remove ${entry.item.name}`"
                                        class="fb-touch-target text-fb-muted hover:text-fb-danger focus-visible:ring-fb-danger inline-flex items-center justify-center rounded-[var(--radius-fb-input)] p-1 focus-visible:outline-none focus-visible:ring-2"
                                        @click="removeDisplayItem(entry.item.token)"
                                    >
                                        <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M3 6h18" />
                                            <path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6" />
                                            <path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2" />
                                        </svg>
                                    </button>
                                </div>
                            </div>

                            <FormUploadScanStatus
                                :state="entry.itemState"
                                :file-name="entry.item.name"
                                :message="entry.message"
                                :retrying="entry.retrying"
                                :show-retry="entry.showRetry"
                                :disabled="isControlDisabled"
                                @retry="retryItem(entry.item.token)"
                                @remove="removeDisplayItem(entry.item.token)"
                            />
                        </li>
                    </ul>
                </template>

                <template v-else>
                    <ul v-if="pendingUploads.length > 0" class="space-y-1.5">
                        <li
                            v-for="pending in pendingUploads"
                            :key="pending.id"
                            class="border-fb-border bg-fb-surface-muted/40 flex items-center gap-2.5 rounded-[var(--radius-fb-input)] border px-3 py-2 text-sm"
                        >
                            <svg
                                aria-hidden="true"
                                class="text-fb-primary size-4 shrink-0 motion-safe:animate-spin"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                            >
                                <path d="M21 12a9 9 0 1 1-6.219-8.56" />
                            </svg>
                            <span class="min-w-0 flex-1 truncate text-start">{{ pending.name }}</span>
                            <span class="text-fb-muted shrink-0 text-xs tabular-nums">
                                Uploading ({{ formatBytes(pending.size) }})
                            </span>
                        </li>
                    </ul>

                    <ul v-if="items.length > 0" class="space-y-1.5">
                        <li
                            v-for="(item, idx) in items"
                            :key="item.token"
                            class="border-fb-border bg-fb-surface flex items-center gap-2.5 rounded-[var(--radius-fb-input)] border px-3 py-2 text-sm"
                        >
                            <svg
                                aria-hidden="true"
                                class="text-fb-muted size-4 shrink-0"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >
                                <path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z" />
                                <polyline points="14 2 14 8 20 8" />
                            </svg>

                            <div class="min-w-0 flex-1 text-start">
                                <p class="text-fb-foreground truncate font-medium">{{ item.name }}</p>
                                <p class="text-fb-muted text-xs tabular-nums">
                                    {{ formatBytes(item.size) }}
                                </p>
                            </div>

                            <div v-if="!isControlDisabled" class="flex shrink-0 items-center gap-1">
                                <button
                                    v-if="isMultiple && items.length > 1"
                                    type="button"
                                    :disabled="idx === 0"
                                    :aria-label="`Move ${item.name} up`"
                                    class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-[var(--radius-fb-input)] p-1 disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2"
                                    @click="moveItem(idx, -1)"
                                >
                                    <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="m18 15-6-6-6 6" />
                                    </svg>
                                </button>
                                <button
                                    v-if="isMultiple && items.length > 1"
                                    type="button"
                                    :disabled="idx === items.length - 1"
                                    :aria-label="`Move ${item.name} down`"
                                    class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-[var(--radius-fb-input)] p-1 disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2"
                                    @click="moveItem(idx, 1)"
                                >
                                    <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="m6 9 6 6 6-6" />
                                    </svg>
                                </button>
                                <button
                                    type="button"
                                    :aria-label="`Remove ${item.name}`"
                                    class="fb-touch-target text-fb-muted hover:text-fb-danger focus-visible:ring-fb-danger inline-flex items-center justify-center rounded-[var(--radius-fb-input)] p-1 focus-visible:outline-none focus-visible:ring-2"
                                    @click="removeItem(idx)"
                                >
                                    <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M3 6h18" />
                                        <path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6" />
                                        <path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2" />
                                    </svg>
                                </button>
                            </div>
                        </li>
                    </ul>
                </template>
            </div>
        </template>
        <template v-if="$slots.label" #label="slotProps">
            <slot name="label" v-bind="slotProps" />
        </template>
        <template v-if="$slots.error" #error="slotProps">
            <slot name="error" v-bind="slotProps" />
        </template>
    </FieldWrapper>
</template>

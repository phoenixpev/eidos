import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    watch,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { isPlainObject } from '../engine/path';

export type CrossTabEventType = 'autosave_updated' | 'draft_saved' | 'form_submitted';

export interface CrossTabMessage {
    v: 1;
    type: CrossTabEventType;
    tabId: string;
    formId: string;
    timestamp: string;
    lastActiveStep?: string | null;
    draftId?: string | null;
    values?: Record<string, unknown> | null;
}

export interface CrossTabBroadcastPayload {
    lastActiveStep?: string | null;
    draftId?: string | null;
    values?: Record<string, unknown> | null;
}

export interface UseCrossTabSyncOptions {
    formId: MaybeRefOrGetter<string>;
    enabled?: MaybeRefOrGetter<boolean>;
    storageScope?: MaybeRefOrGetter<string | null | undefined>;
    subjectKey?: MaybeRefOrGetter<string | null | undefined>;
    tabId?: string;
    onMessage?: (message: CrossTabMessage) => void;
}

export interface CrossTabSyncController {
    supported: Readonly<Ref<boolean>>;
    channelName: Readonly<Ref<string>>;
    tabId: string;
    lastMessage: Readonly<Ref<CrossTabMessage | null>>;
    broadcast: (type: CrossTabEventType, payload?: CrossTabBroadcastPayload) => void;
    clearLastMessage: () => void;
    close: () => void;
}

const VALID_EVENT_TYPES = new Set<string>(['autosave_updated', 'draft_saved', 'form_submitted']);

export function buildCrossTabChannelName(
    formId: string,
    storageScope?: string | null,
    subjectKey?: string | null,
): string {
    const scope = storageScope && storageScope.length > 0 ? storageScope : 'default';
    const subject = subjectKey && subjectKey.length > 0 ? subjectKey : 'new';
    return `fb:sync:${scope}:${formId}:${subject}`;
}

function createTabId(): string {
    if (typeof window === 'undefined') {
        return 'tab-ssr';
    }
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }
    return `tab-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;
}

function hasBroadcastChannel(): boolean {
    if (typeof window === 'undefined') {
        return false;
    }
    return typeof window.BroadcastChannel === 'function';
}

function cloneValuesForMessage(
    values: Record<string, unknown> | null | undefined,
): Record<string, unknown> | null {
    if (values === null || values === undefined) {
        return null;
    }
    const serialized = JSON.stringify(values);
    if (serialized === undefined) {
        return null;
    }
    const parsed: unknown = JSON.parse(serialized);
    return isPlainObject(parsed) ? parsed : null;
}

function isValidCrossTabMessage(
    data: unknown,
    expectedFormId: string,
    ownTabId: string,
): data is CrossTabMessage {
    if (!isPlainObject(data)) {
        return false;
    }
    if (data.v !== 1) {
        return false;
    }
    if (typeof data.type !== 'string' || !VALID_EVENT_TYPES.has(data.type)) {
        return false;
    }
    if (typeof data.tabId !== 'string' || data.tabId.length === 0 || data.tabId === ownTabId) {
        return false;
    }
    if (typeof data.formId !== 'string' || data.formId !== expectedFormId) {
        return false;
    }
    if (typeof data.timestamp !== 'string' || data.timestamp.length === 0) {
        return false;
    }
    if (
        data.lastActiveStep !== undefined &&
        data.lastActiveStep !== null &&
        typeof data.lastActiveStep !== 'string'
    ) {
        return false;
    }
    if (data.draftId !== undefined && data.draftId !== null && typeof data.draftId !== 'string') {
        return false;
    }
    if (data.values !== undefined && data.values !== null && !isPlainObject(data.values)) {
        return false;
    }
    return true;
}

export function useCrossTabSync(options: UseCrossTabSyncOptions): CrossTabSyncController {
    const tabId = options.tabId && options.tabId.length > 0 ? options.tabId : createTabId();
    const supported = shallowRef<boolean>(hasBroadcastChannel());
    const lastMessage = shallowRef<CrossTabMessage | null>(null);

    const channelName = computed<string>(() =>
        buildCrossTabChannelName(
            toValue(options.formId),
            toValue(options.storageScope),
            toValue(options.subjectKey),
        ),
    );

    let channel: BroadcastChannel | null = null;
    let disposed = false;

    function detachChannel(): void {
        if (!channel) {
            return;
        }
        const active = channel;
        channel = null;
        try {
            active.onmessage = null;
            active.close();
        } catch {
            // Ignore close errors in restricted environments
        }
    }

    function handleMessage(event: MessageEvent<unknown>): void {
        if (disposed || !(toValue(options.enabled) ?? true)) {
            return;
        }
        const expectedFormId = toValue(options.formId);
        if (!isValidCrossTabMessage(event.data, expectedFormId, tabId)) {
            return;
        }

        const message: CrossTabMessage = {
            v: 1,
            type: event.data.type,
            tabId: event.data.tabId,
            formId: event.data.formId,
            timestamp: event.data.timestamp,
            ...(event.data.lastActiveStep !== undefined
                ? { lastActiveStep: event.data.lastActiveStep }
                : {}),
            ...(event.data.draftId !== undefined ? { draftId: event.data.draftId } : {}),
            ...(event.data.values !== undefined ? { values: event.data.values } : {}),
        };

        lastMessage.value = message;
        options.onMessage?.(message);
    }

    function connectChannel(name: string, enabled: boolean): void {
        detachChannel();

        if (disposed || !enabled) {
            return;
        }

        if (!hasBroadcastChannel()) {
            supported.value = false;
            return;
        }

        try {
            const next = new window.BroadcastChannel(name);
            next.onmessage = handleMessage;
            channel = next;
            supported.value = true;
        } catch {
            supported.value = false;
            channel = null;
        }
    }

    watch(
        () => [toValue(options.enabled) ?? true, channelName.value] as const,
        ([enabled, name]) => {
            connectChannel(name, enabled);
        },
        { immediate: true },
    );

    function broadcast(type: CrossTabEventType, payload?: CrossTabBroadcastPayload): void {
        if (disposed || !(toValue(options.enabled) ?? true) || !channel) {
            return;
        }

        let safeValues: Record<string, unknown> | null | undefined;
        if (payload?.values !== undefined) {
            try {
                safeValues = cloneValuesForMessage(payload.values);
            } catch {
                safeValues = null;
            }
        }

        const message: CrossTabMessage = {
            v: 1,
            type,
            tabId,
            formId: toValue(options.formId),
            timestamp: new Date().toISOString(),
            ...(payload?.lastActiveStep !== undefined
                ? { lastActiveStep: payload.lastActiveStep }
                : {}),
            ...(payload?.draftId !== undefined ? { draftId: payload.draftId } : {}),
            ...(safeValues !== undefined ? { values: safeValues } : {}),
        };

        try {
            channel.postMessage(message);
        } catch {
            // Swallow postMessage errors when channel closes or payload cannot be cloned
        }
    }

    function clearLastMessage(): void {
        lastMessage.value = null;
    }

    function close(): void {
        disposed = true;
        detachChannel();
    }

    if (getCurrentScope()) {
        onScopeDispose(close);
    }

    return {
        supported: readonly(supported),
        channelName,
        tabId,
        lastMessage: readonly(lastMessage),
        broadcast,
        clearLastMessage,
        close,
    };
}

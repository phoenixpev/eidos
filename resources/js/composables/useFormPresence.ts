import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { getPathSegments, isSafeKey } from '../engine/path';

const DEFAULT_LOCK_TTL_MS = 30_000;
const MAX_FIELD_PATH_LENGTH = 256;

export interface FormPresenceConfig {
    enabled: boolean;
    channel: string;
    softLock: boolean;
    currentUserId: string | number | null;
}

export interface PresencePeer {
    id: string | number;
    name: string;
    avatar?: string | null;
}

export interface PresenceEditor {
    userId: string;
    userName: string;
    fieldPath: string;
    expiresAt: number;
}

export interface PresenceWhisperPayload {
    userId: string | number | null;
    userName: string;
    fieldPath: string | null;
}

export interface EchoPresenceChannelLike {
    here(callback: (users: unknown[]) => void): unknown;
    joining(callback: (user: unknown) => void): unknown;
    leaving(callback: (user: unknown) => void): unknown;
    listenForWhisper?(event: string, callback: (payload: unknown) => void): unknown;
    whisper?(event: string, data: PresenceWhisperPayload): unknown;
}

export interface EchoLike {
    join(channel: string): EchoPresenceChannelLike;
    leave(channel: string): void;
}

export interface UseFormPresenceOptions {
    currentUserName?: MaybeRefOrGetter<string | null | undefined>;
    lockTtlMs?: number;
}

export interface UseFormPresenceReturn {
    peers: Readonly<Ref<readonly PresencePeer[]>>;
    connected: Readonly<Ref<boolean>>;
    activeEditorsByField: ComputedRef<Record<string, PresenceEditor>>;
    isFieldSoftLocked: (fieldPath: string) => boolean;
    announceEditing: (fieldPath: string | null) => void;
    leave: () => void;
}

function resolveEcho(): EchoLike | null {
    if (typeof window === 'undefined') {
        return null;
    }
    const candidate = (globalThis as { Echo?: unknown }).Echo;
    if (
        typeof candidate !== 'object' ||
        candidate === null ||
        typeof (candidate as Partial<EchoLike>).join !== 'function' ||
        typeof (candidate as Partial<EchoLike>).leave !== 'function'
    ) {
        return null;
    }
    return candidate as EchoLike;
}

function normalizeId(value: unknown): string | null {
    if (typeof value === 'string' && value.length > 0) {
        return value;
    }
    if (typeof value === 'number' && Number.isFinite(value)) {
        return String(value);
    }
    return null;
}

function normalizeDisplayName(value: unknown, fallback = 'Someone'): string {
    if (typeof value === 'string') {
        const trimmed = value.trim();
        if (trimmed.length > 0) {
            return trimmed;
        }
    }
    return fallback;
}

function normalizePeer(raw: unknown): PresencePeer | null {
    if (typeof raw !== 'object' || raw === null) {
        return null;
    }
    const record = raw as Record<string, unknown>;
    const rawId = record.id;
    if (normalizeId(rawId) === null) {
        return null;
    }
    const peer: PresencePeer = {
        id: rawId as string | number,
        name: normalizeDisplayName(record.name),
    };
    if (typeof record.avatar === 'string' && record.avatar.length > 0) {
        peer.avatar = record.avatar;
    }
    return peer;
}

function isSafeFieldPath(path: string): boolean {
    if (path.length === 0 || path.length > MAX_FIELD_PATH_LENGTH || path.trim() !== path) {
        return false;
    }
    const segments = getPathSegments(path);
    return segments.length > 0 && segments.every(isSafeKey);
}

function resolveLockTtlMs(value: number | undefined): number {
    if (typeof value === 'number' && Number.isFinite(value) && value > 0) {
        return value;
    }
    return DEFAULT_LOCK_TTL_MS;
}

export function useFormPresence(
    config: MaybeRefOrGetter<FormPresenceConfig | null | undefined>,
    options: UseFormPresenceOptions = {},
): UseFormPresenceReturn {
    const initialConfig = toValue(config);
    const echo = resolveEcho();

    if (!initialConfig?.enabled || !initialConfig.channel || typeof window === 'undefined' || !echo) {
        return {
            peers: readonly(shallowRef<readonly PresencePeer[]>([])),
            connected: readonly(shallowRef(false)),
            activeEditorsByField: computed<Record<string, PresenceEditor>>(() => ({})),
            isFieldSoftLocked: () => false,
            announceEditing: () => {},
            leave: () => {},
        };
    }

    const activeEcho: EchoLike = echo;
    const channelName = initialConfig.channel;
    const softLockEnabled = initialConfig.softLock === true;
    const currentUserId = initialConfig.currentUserId;
    const currentIdStr = normalizeId(currentUserId);
    const lockTtlMs = resolveLockTtlMs(options.lockTtlMs);

    const peers = shallowRef<PresencePeer[]>([]);
    const connected = shallowRef(false);
    const locksSnapshot = shallowRef<Map<string, PresenceEditor>>(new Map());

    const locks = new Map<string, PresenceEditor>();
    const lockTimers = new Map<string, ReturnType<typeof setTimeout>>();

    let channel: EchoPresenceChannelLike | null = null;
    let hasLeft = false;

    function syncLocks(): void {
        locksSnapshot.value = new Map(locks);
    }

    function clearFieldLock(fieldPath: string): boolean {
        const timer = lockTimers.get(fieldPath);
        if (timer !== undefined) {
            clearTimeout(timer);
            lockTimers.delete(fieldPath);
        }
        return locks.delete(fieldPath);
    }

    function clearLocksForUser(userId: string, exceptFieldPath?: string): boolean {
        let changed = false;
        for (const [fieldPath, entry] of Array.from(locks.entries())) {
            if (entry.userId === userId && fieldPath !== exceptFieldPath) {
                if (clearFieldLock(fieldPath)) {
                    changed = true;
                }
            }
        }
        return changed;
    }

    function clearAllLocks(): void {
        for (const timer of lockTimers.values()) {
            clearTimeout(timer);
        }
        lockTimers.clear();
        locks.clear();
        syncLocks();
    }

    function isSelf(idStr: string): boolean {
        return currentIdStr !== null && idStr === currentIdStr;
    }

    function upsertPeer(raw: unknown): void {
        if (hasLeft) {
            return;
        }
        const peer = normalizePeer(raw);
        if (!peer) {
            return;
        }
        const peerIdStr = normalizeId(peer.id);
        if (peerIdStr === null || isSelf(peerIdStr)) {
            return;
        }
        const existingIndex = peers.value.findIndex((item) => normalizeId(item.id) === peerIdStr);
        if (existingIndex === -1) {
            peers.value = [...peers.value, peer];
            return;
        }
        const next = peers.value.slice();
        next[existingIndex] = peer;
        peers.value = next;
    }

    function removePeer(raw: unknown): void {
        if (hasLeft) {
            return;
        }
        const rawId =
            typeof raw === 'object' && raw !== null
                ? (raw as Record<string, unknown>).id
                : raw;
        const peerIdStr = normalizeId(rawId);
        if (peerIdStr === null) {
            return;
        }
        const nextPeers = peers.value.filter((item) => normalizeId(item.id) !== peerIdStr);
        if (nextPeers.length !== peers.value.length) {
            peers.value = nextPeers;
        }
        if (clearLocksForUser(peerIdStr)) {
            syncLocks();
        }
    }

    function handleHere(users: unknown): void {
        if (hasLeft) {
            return;
        }
        connected.value = true;
        if (!Array.isArray(users)) {
            peers.value = [];
            return;
        }
        const deduped = new Map<string, PresencePeer>();
        for (const raw of users) {
            const peer = normalizePeer(raw);
            if (!peer) {
                continue;
            }
            const peerIdStr = normalizeId(peer.id);
            if (peerIdStr === null || isSelf(peerIdStr)) {
                continue;
            }
            deduped.set(peerIdStr, peer);
        }
        peers.value = Array.from(deduped.values());
    }

    function handleEditingWhisper(payload: unknown): void {
        if (hasLeft || !softLockEnabled || typeof payload !== 'object' || payload === null) {
            return;
        }
        const record = payload as Record<string, unknown>;
        const senderId = normalizeId(record.userId);
        if (senderId === null || isSelf(senderId)) {
            return;
        }

        const rawFieldPath = record.fieldPath;
        if (rawFieldPath === null || rawFieldPath === '') {
            if (clearLocksForUser(senderId)) {
                syncLocks();
            }
            return;
        }

        if (typeof rawFieldPath !== 'string' || !isSafeFieldPath(rawFieldPath)) {
            return;
        }

        clearLocksForUser(senderId, rawFieldPath);

        const knownPeer = peers.value.find((item) => normalizeId(item.id) === senderId);
        const userName = normalizeDisplayName(record.userName, knownPeer?.name ?? 'Someone');

        const existingTimer = lockTimers.get(rawFieldPath);
        if (existingTimer !== undefined) {
            clearTimeout(existingTimer);
            lockTimers.delete(rawFieldPath);
        }

        const expiresAt = Date.now() + lockTtlMs;
        locks.set(rawFieldPath, {
            userId: senderId,
            userName,
            fieldPath: rawFieldPath,
            expiresAt,
        });

        const timer = setTimeout(() => {
            lockTimers.delete(rawFieldPath);
            const current = locks.get(rawFieldPath);
            if (current && current.expiresAt <= Date.now()) {
                locks.delete(rawFieldPath);
                syncLocks();
            }
        }, lockTtlMs);
        lockTimers.set(rawFieldPath, timer);

        syncLocks();
    }

    const activeEditorsByField = computed<Record<string, PresenceEditor>>(() => {
        if (!softLockEnabled || hasLeft) {
            return {};
        }
        const now = Date.now();
        const result: Record<string, PresenceEditor> = {};
        for (const [fieldPath, entry] of locksSnapshot.value.entries()) {
            if (isSafeFieldPath(fieldPath) && entry.expiresAt > now) {
                result[fieldPath] = { ...entry };
            }
        }
        return result;
    });

    function isFieldSoftLocked(fieldPath: string): boolean {
        if (!softLockEnabled || hasLeft || !isSafeFieldPath(fieldPath)) {
            return false;
        }
        const entry = locksSnapshot.value.get(fieldPath);
        return entry !== undefined && entry.expiresAt > Date.now();
    }

    function announceEditing(fieldPath: string | null): void {
        if (hasLeft || !channel || typeof channel.whisper !== 'function') {
            return;
        }
        if (fieldPath !== null && !isSafeFieldPath(fieldPath)) {
            return;
        }
        const userName = normalizeDisplayName(toValue(options.currentUserName));
        try {
            channel.whisper('editing', {
                userId: currentUserId,
                userName,
                fieldPath,
            });
        } catch {
            // Presence whispers are advisory; swallow transient socket errors.
        }
    }

    function leave(): void {
        if (hasLeft) {
            return;
        }
        hasLeft = true;
        clearAllLocks();
        peers.value = [];
        connected.value = false;
        channel = null;
        try {
            activeEcho.leave(channelName);
        } catch {
            // Ignore Echo teardown errors during unmount.
        }
    }

    try {
        const joined = activeEcho.join(channelName);
        channel = joined;
        joined.here(handleHere);
        joined.joining(upsertPeer);
        joined.leaving(removePeer);
        if (typeof joined.listenForWhisper === 'function') {
            joined.listenForWhisper('editing', handleEditingWhisper);
        }
    } catch {
        hasLeft = true;
        channel = null;
        connected.value = false;
        peers.value = [];
    }

    if (getCurrentScope()) {
        onScopeDispose(leave);
    }

    return {
        peers: readonly(peers),
        connected: readonly(connected),
        activeEditorsByField,
        isFieldSoftLocked,
        announceEditing,
        leave,
    };
}

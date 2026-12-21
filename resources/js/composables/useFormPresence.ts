import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    watch,
    type MaybeRefOrGetter,
} from 'vue';
import { getPathSegments, isSafeKey } from '../engine/path';
import type {
    FormPresenceConfig,
    FormPresenceController,
    PresenceEditor,
    PresencePeer,
} from '../types';

export type { FormPresenceConfig, PresenceEditor, PresencePeer };

const DEFAULT_LOCK_TTL_MS = 30_000;
const MAX_FIELD_PATH_LENGTH = 256;
const MAX_SOFT_LOCKS = 100;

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
    error?(callback: (err: unknown) => void): unknown;
}

export interface EchoLike {
    join(channel: string): EchoPresenceChannelLike;
    leave(channel: string): void;
}

export interface UseFormPresenceOptions {
    currentUserName?: MaybeRefOrGetter<string | null | undefined>;
    lockTtlMs?: number;
    onError?: (error: unknown) => void;
}

export type UseFormPresenceReturn = FormPresenceController;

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

interface NormalizedPresenceConfig {
    enabled: boolean;
    channel: string;
    softLock: boolean;
    currentUserId: string | number | null;
    currentIdStr: string | null;
}

function normalizeConfig(
    raw: FormPresenceConfig | null | undefined,
): NormalizedPresenceConfig {
    const channel = typeof raw?.channel === 'string' ? raw.channel.trim() : '';
    const currentUserId = raw?.currentUserId ?? null;
    return {
        enabled: raw?.enabled === true && channel.length > 0,
        channel,
        softLock: raw?.softLock === true,
        currentUserId,
        currentIdStr: normalizeId(currentUserId),
    };
}

export function useFormPresence(
    config: MaybeRefOrGetter<FormPresenceConfig | null | undefined>,
    options: UseFormPresenceOptions = {},
): UseFormPresenceReturn {
    const lockTtlMs = resolveLockTtlMs(options.lockTtlMs);

    const peers = shallowRef<PresencePeer[]>([]);
    const connected = shallowRef(false);
    const isActive = shallowRef(false);
    const softLockEnabled = shallowRef(false);
    const locksSnapshot = shallowRef<Map<string, PresenceEditor>>(new Map());

    const locks = new Map<string, PresenceEditor>();
    const lockTimers = new Map<string, ReturnType<typeof setTimeout>>();

    let activeEcho: EchoLike | null = null;
    let activeChannelName: string | null = null;
    let activeCurrentUserId: string | number | null = null;
    let activeCurrentIdStr: string | null = null;
    let channel: EchoPresenceChannelLike | null = null;
    let currentGeneration = 0;
    let disposed = false;

    function reportError(err: unknown): void {
        try {
            options.onError?.(err);
        } catch {
            // Presence error callbacks must never interrupt form UX.
        }
    }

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
        return activeCurrentIdStr !== null && idStr === activeCurrentIdStr;
    }

    function isCurrentGeneration(generation: number): boolean {
        return !disposed && isActive.value && generation === currentGeneration;
    }

    function leave(): void {
        if (!isActive.value && channel === null && activeEcho === null) {
            return;
        }
        currentGeneration += 1;
        isActive.value = false;
        clearAllLocks();
        peers.value = [];
        connected.value = false;

        const echoToLeave = activeEcho;
        const channelToLeave = activeChannelName;
        activeEcho = null;
        activeChannelName = null;
        activeCurrentUserId = null;
        activeCurrentIdStr = null;
        channel = null;

        if (echoToLeave && channelToLeave) {
            try {
                echoToLeave.leave(channelToLeave);
            } catch {
                // Ignore Echo teardown errors during unmount or channel swap.
            }
        }
    }

    function connect(next: NormalizedPresenceConfig): void {
        if (disposed || typeof window === 'undefined' || !next.enabled || !next.channel) {
            return;
        }
        const echo = resolveEcho();
        if (!echo) {
            return;
        }

        const generation = ++currentGeneration;
        activeEcho = echo;
        activeChannelName = next.channel;
        activeCurrentUserId = next.currentUserId;
        activeCurrentIdStr = next.currentIdStr;
        softLockEnabled.value = next.softLock;
        isActive.value = true;

        function upsertPeer(raw: unknown): void {
            if (!isCurrentGeneration(generation)) {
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
            const existingIndex = peers.value.findIndex(
                (item) => normalizeId(item.id) === peerIdStr,
            );
            if (existingIndex === -1) {
                peers.value = [...peers.value, peer];
                return;
            }
            const nextPeers = peers.value.slice();
            nextPeers[existingIndex] = peer;
            peers.value = nextPeers;
        }

        function removePeer(raw: unknown): void {
            if (!isCurrentGeneration(generation)) {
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
            if (!isCurrentGeneration(generation)) {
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
            if (
                !isCurrentGeneration(generation) ||
                !softLockEnabled.value ||
                typeof payload !== 'object' ||
                payload === null
            ) {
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

            const clearedPrevious = clearLocksForUser(senderId, rawFieldPath);
            if (!locks.has(rawFieldPath) && locks.size >= MAX_SOFT_LOCKS) {
                if (clearedPrevious) {
                    syncLocks();
                }
                return;
            }

            const knownPeer = peers.value.find((item) => normalizeId(item.id) === senderId);
            const userName = normalizeDisplayName(record.userName, knownPeer?.name ?? 'Someone');

            const existingTimer = lockTimers.get(rawFieldPath);
            if (existingTimer !== undefined) {
                clearTimeout(existingTimer);
                lockTimers.delete(rawFieldPath);
            }

            const entry: PresenceEditor = {
                userId: senderId,
                userName,
                fieldPath: rawFieldPath,
                expiresAt: Date.now() + lockTtlMs,
            };
            locks.set(rawFieldPath, entry);

            const timer = setTimeout(() => {
                if (!isCurrentGeneration(generation)) {
                    return;
                }
                if (locks.get(rawFieldPath) === entry) {
                    lockTimers.delete(rawFieldPath);
                    locks.delete(rawFieldPath);
                    syncLocks();
                }
            }, lockTtlMs);
            lockTimers.set(rawFieldPath, timer);

            syncLocks();
        }

        function handleError(err: unknown): void {
            if (!isCurrentGeneration(generation)) {
                return;
            }
            connected.value = false;
            reportError(err);
        }

        try {
            const joined = echo.join(next.channel);
            if (!isCurrentGeneration(generation)) {
                try {
                    echo.leave(next.channel);
                } catch {
                    // Ignore late teardown errors.
                }
                return;
            }
            channel = joined;
            joined.here(handleHere);
            joined.joining(upsertPeer);
            joined.leaving(removePeer);
            if (typeof joined.listenForWhisper === 'function') {
                joined.listenForWhisper('editing', handleEditingWhisper);
            }
            if (typeof joined.error === 'function') {
                joined.error(handleError);
            }
        } catch (err) {
            isActive.value = false;
            activeEcho = null;
            activeChannelName = null;
            activeCurrentUserId = null;
            activeCurrentIdStr = null;
            channel = null;
            connected.value = false;
            peers.value = [];
            reportError(err);
        }
    }

    const activeEditorsByField = computed<Record<string, PresenceEditor>>(() => {
        if (!softLockEnabled.value || !isActive.value) {
            return {};
        }
        const result: Record<string, PresenceEditor> = {};
        for (const [fieldPath, entry] of locksSnapshot.value.entries()) {
            if (isSafeFieldPath(fieldPath)) {
                result[fieldPath] = { ...entry };
            }
        }
        return result;
    });

    function isFieldSoftLocked(fieldPath: string): boolean {
        if (!softLockEnabled.value || !isActive.value || !isSafeFieldPath(fieldPath)) {
            return false;
        }
        return locksSnapshot.value.has(fieldPath);
    }

    function announceEditing(fieldPath: string | null): void {
        if (disposed || !isActive.value || !channel || typeof channel.whisper !== 'function') {
            return;
        }
        if (fieldPath !== null && !isSafeFieldPath(fieldPath)) {
            return;
        }
        const userName = normalizeDisplayName(toValue(options.currentUserName));
        try {
            channel.whisper('editing', {
                userId: activeCurrentUserId,
                userName,
                fieldPath,
            });
        } catch {
            // Presence whispers are advisory; swallow transient socket errors.
        }
    }

    watch(
        () => {
            const norm = normalizeConfig(toValue(config));
            return [norm.enabled, norm.channel, norm.softLock, norm.currentUserId] as const;
        },
        ([enabled, channelName, softLock, currentUserId]) => {
            if (disposed) {
                return;
            }
            const nextIdStr = normalizeId(currentUserId);
            if (!enabled || !channelName) {
                leave();
                softLockEnabled.value = softLock;
                return;
            }
            const needsReconnect =
                !isActive.value ||
                activeChannelName !== channelName ||
                activeCurrentIdStr !== nextIdStr;
            if (needsReconnect) {
                leave();
                connect({
                    enabled,
                    channel: channelName,
                    softLock,
                    currentUserId,
                    currentIdStr: nextIdStr,
                });
                return;
            }
            if (softLockEnabled.value !== softLock) {
                softLockEnabled.value = softLock;
                if (!softLock) {
                    clearAllLocks();
                }
            }
        },
        { immediate: true },
    );

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            leave();
        });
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

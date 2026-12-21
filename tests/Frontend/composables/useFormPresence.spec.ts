import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, effectScope, h, nextTick, ref } from 'vue';
import FormPresenceBanner from '@/components/core/FormPresenceBanner.vue';
import {
    useFormPresence,
    type EchoLike,
    type EchoPresenceChannelLike,
    type FormPresenceConfig,
    type PresenceWhisperPayload,
    type UseFormPresenceReturn,
} from '@/composables/useFormPresence';

interface MockChannelRecord {
    channel: EchoPresenceChannelLike;
    emitHere: (users: unknown[]) => void;
    emitJoining: (user: unknown) => void;
    emitLeaving: (user: unknown) => void;
    emitWhisper: (event: string, payload: unknown) => void;
    emitError: (err: unknown) => void;
}

interface MockEchoHarness {
    echo: EchoLike;
    join: ReturnType<typeof vi.fn<(channel: string) => EchoPresenceChannelLike>>;
    leave: ReturnType<typeof vi.fn<(channel: string) => void>>;
    whisper: ReturnType<typeof vi.fn<(event: string, data: PresenceWhisperPayload) => void>>;
    channels: Map<string, MockChannelRecord>;
    emitHere: (users: unknown[]) => void;
    emitJoining: (user: unknown) => void;
    emitLeaving: (user: unknown) => void;
    emitWhisper: (event: string, payload: unknown) => void;
    emitError: (err: unknown) => void;
}

function createMockEcho(): MockEchoHarness {
    const channels = new Map<string, MockChannelRecord>();
    let latestRecord: MockChannelRecord | null = null;
    const whisper = vi.fn<(event: string, data: PresenceWhisperPayload) => void>();

    const join = vi.fn<(channelName: string) => EchoPresenceChannelLike>((channelName) => {
        let hereHandler: ((users: unknown[]) => void) | null = null;
        let joiningHandler: ((user: unknown) => void) | null = null;
        let leavingHandler: ((user: unknown) => void) | null = null;
        let errorHandler: ((err: unknown) => void) | null = null;
        const whisperHandlers = new Map<string, (payload: unknown) => void>();

        const channel: EchoPresenceChannelLike = {
            here(cb) {
                hereHandler = cb;
                return channel;
            },
            joining(cb) {
                joiningHandler = cb;
                return channel;
            },
            leaving(cb) {
                leavingHandler = cb;
                return channel;
            },
            listenForWhisper(event, cb) {
                whisperHandlers.set(event, cb);
                return channel;
            },
            whisper(event, data) {
                whisper(event, data);
                return channel;
            },
            error(cb) {
                errorHandler = cb;
                return channel;
            },
        };

        const record: MockChannelRecord = {
            channel,
            emitHere: (users) => hereHandler?.(users),
            emitJoining: (user) => joiningHandler?.(user),
            emitLeaving: (user) => leavingHandler?.(user),
            emitWhisper: (event, payload) => whisperHandlers.get(event)?.(payload),
            emitError: (err) => errorHandler?.(err),
        };
        channels.set(channelName, record);
        latestRecord = record;
        return channel;
    });
    const leave = vi.fn<(channelName: string) => void>();

    return {
        echo: { join, leave },
        join,
        leave,
        whisper,
        channels,
        emitHere: (users) => latestRecord?.emitHere(users),
        emitJoining: (user) => latestRecord?.emitJoining(user),
        emitLeaving: (user) => latestRecord?.emitLeaving(user),
        emitWhisper: (event, payload) => latestRecord?.emitWhisper(event, payload),
        emitError: (err) => latestRecord?.emitError(err),
    };
}

function installEcho(echo: EchoLike | undefined): void {
    Object.defineProperty(globalThis, 'Echo', {
        value: echo,
        writable: true,
        configurable: true,
    });
}

function deleteEcho(): void {
    delete (globalThis as { Echo?: unknown }).Echo;
}

const BASE_CONFIG: FormPresenceConfig = {
    enabled: true,
    channel: 'form-builder.presence.invoice.42',
    softLock: true,
    currentUserId: 1,
};

describe('useFormPresence', () => {
    afterEach(() => {
        deleteEcho();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('is a zero-error, zero-warning, zero-network no-op when window.Echo is absent', () => {
        deleteEcho();
        const errorSpy = vi.spyOn(console, 'error').mockImplementation(() => {});
        const warnSpy = vi.spyOn(console, 'warn').mockImplementation(() => {});
        const fetchMock = vi.fn<typeof fetch>();
        vi.stubGlobal('fetch', fetchMock);

        const presence = useFormPresence(BASE_CONFIG);

        expect(presence.peers.value).toEqual([]);
        expect(presence.connected.value).toBe(false);
        expect(presence.activeEditorsByField.value).toEqual({});
        expect(presence.isFieldSoftLocked('email')).toBe(false);

        expect(() => presence.announceEditing('email')).not.toThrow();
        expect(() => presence.leave()).not.toThrow();

        expect(errorSpy).not.toHaveBeenCalled();
        expect(warnSpy).not.toHaveBeenCalled();
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('does not join Echo when disabled, missing channel, or in SSR', () => {
        const harness = createMockEcho();
        installEcho(harness.echo);

        const disabled = useFormPresence({ ...BASE_CONFIG, enabled: false });
        expect(disabled.connected.value).toBe(false);
        expect(disabled.peers.value).toEqual([]);

        const noChannel = useFormPresence({ ...BASE_CONFIG, channel: '' });
        expect(noChannel.connected.value).toBe(false);
        expect(noChannel.peers.value).toEqual([]);

        vi.stubGlobal('window', undefined);
        const ssr = useFormPresence(BASE_CONFIG);
        expect(ssr.connected.value).toBe(false);
        expect(ssr.peers.value).toEqual([]);

        expect(harness.join).not.toHaveBeenCalled();
        expect(harness.leave).not.toHaveBeenCalled();
    });

    it('subscribes to here/joining/leaving, excludes currentUserId across string/number ids, and deduplicates peers', () => {
        const harness = createMockEcho();
        installEcho(harness.echo);

        const scope = effectScope();
        let presence!: UseFormPresenceReturn;
        scope.run(() => {
            presence = useFormPresence(BASE_CONFIG, { currentUserName: 'Me' });
        });

        expect(harness.join).toHaveBeenCalledWith(BASE_CONFIG.channel);
        expect(presence.connected.value).toBe(false);

        harness.emitHere([
            { id: '1', name: 'Me (self string id)' },
            { id: 2, name: 'Alice' },
            { id: 2, name: 'Alice Updated' },
            { id: 3, name: '  ' },
            null,
        ]);

        expect(presence.connected.value).toBe(true);
        expect(presence.peers.value).toEqual([
            { id: 2, name: 'Alice Updated' },
            { id: 3, name: 'Someone' },
        ]);

        harness.emitJoining({ id: 1, name: 'Me (self number id)' });
        harness.emitJoining({ id: 4, name: 'Bob' });
        expect(presence.peers.value).toHaveLength(3);
        expect(presence.peers.value[2]).toEqual({ id: 4, name: 'Bob' });

        // Updating an existing peer does not duplicate
        harness.emitJoining({ id: '4', name: 'Bob Jr.' });
        expect(presence.peers.value).toHaveLength(3);
        expect(presence.peers.value[2]).toEqual({ id: '4', name: 'Bob Jr.' });

        harness.emitLeaving({ id: 2, name: 'Alice Updated' });
        expect(presence.peers.value.map((p) => String(p.id))).toEqual(['3', '4']);

        scope.stop();
        expect(harness.leave).toHaveBeenCalledTimes(1);
        expect(harness.leave).toHaveBeenCalledWith(BASE_CONFIG.channel);
    });

    it('tracks whisper soft-locks, switches fields, clears on null/leaving, ignores self and unsafe paths, and expires after TTL', () => {
        vi.useFakeTimers();
        const harness = createMockEcho();
        installEcho(harness.echo);

        const scope = effectScope();
        let presence!: UseFormPresenceReturn;
        scope.run(() => {
            presence = useFormPresence(BASE_CONFIG, {
                currentUserName: 'Taylor',
                lockTtlMs: 30_000,
            });
        });

        harness.emitHere([
            { id: 1, name: 'Taylor' },
            { id: 2, name: 'Alice' },
            { id: 3, name: 'Bob' },
        ]);

        // Self whisper ignored
        harness.emitWhisper('editing', { userId: '1', userName: 'Taylor', fieldPath: 'title' });
        expect(presence.isFieldSoftLocked('title')).toBe(false);

        // Prototype-pollution field paths ignored
        harness.emitWhisper('editing', { userId: 2, userName: 'Alice', fieldPath: '__proto__.x' });
        harness.emitWhisper('editing', { userId: 2, userName: 'Alice', fieldPath: 'constructor' });
        expect(presence.activeEditorsByField.value).toEqual({});

        // Peer locks a field
        harness.emitWhisper('editing', { userId: 2, userName: 'Alice', fieldPath: 'email' });
        expect(presence.isFieldSoftLocked('email')).toBe(true);
        expect(presence.activeEditorsByField.value.email?.userName).toBe('Alice');

        // Moving to another field releases the previous field lock immediately
        harness.emitWhisper('editing', { userId: 2, userName: 'Alice', fieldPath: 'address.city' });
        expect(presence.isFieldSoftLocked('email')).toBe(false);
        expect(presence.isFieldSoftLocked('address.city')).toBe(true);

        // Another peer locks a second field
        harness.emitWhisper('editing', { userId: 3, userName: 'Bob', fieldPath: 'phone' });
        expect(presence.isFieldSoftLocked('phone')).toBe(true);

        // Explicit fieldPath: null clears sender's lock only
        harness.emitWhisper('editing', { userId: 2, userName: 'Alice', fieldPath: null });
        expect(presence.isFieldSoftLocked('address.city')).toBe(false);
        expect(presence.isFieldSoftLocked('phone')).toBe(true);

        // Leaving clears remaining lock
        harness.emitLeaving({ id: 3, name: 'Bob' });
        expect(presence.isFieldSoftLocked('phone')).toBe(false);

        // TTL expiry clears lock after 30s
        harness.emitWhisper('editing', { userId: 2, userName: 'Alice', fieldPath: 'notes' });
        expect(presence.isFieldSoftLocked('notes')).toBe(true);

        vi.advanceTimersByTime(29_999);
        expect(presence.isFieldSoftLocked('notes')).toBe(true);

        vi.advanceTimersByTime(1);
        expect(presence.isFieldSoftLocked('notes')).toBe(false);
        expect(presence.activeEditorsByField.value).toEqual({});

        // Outgoing announceEditing sends expected whisper payload
        presence.announceEditing('company');
        expect(harness.whisper).toHaveBeenCalledWith('editing', {
            userId: 1,
            userName: 'Taylor',
            fieldPath: 'company',
        });

        presence.announceEditing('__proto__');
        expect(harness.whisper).toHaveBeenCalledTimes(1);

        // leave() is idempotent across manual call and scope dispose
        presence.leave();
        scope.stop();
        expect(harness.leave).toHaveBeenCalledTimes(1);
        expect(presence.connected.value).toBe(false);
        expect(presence.peers.value).toEqual([]);
    });

    it('ignores soft-locks when config.softLock is false', () => {
        const harness = createMockEcho();
        installEcho(harness.echo);

        const scope = effectScope();
        let presence!: UseFormPresenceReturn;
        scope.run(() => {
            presence = useFormPresence({ ...BASE_CONFIG, softLock: false });
        });

        harness.emitHere([{ id: 2, name: 'Alice' }]);
        harness.emitWhisper('editing', { userId: 2, userName: 'Alice', fieldPath: 'email' });

        expect(presence.isFieldSoftLocked('email')).toBe(false);
        expect(presence.activeEditorsByField.value).toEqual({});

        scope.stop();
    });

    it('cleans up via onScopeDispose inside a mounted component', () => {
        const harness = createMockEcho();
        installEcho(harness.echo);

        const Host = defineComponent({
            setup() {
                useFormPresence(BASE_CONFIG);
                return () => h('div');
            },
        });

        const wrapper = mount(Host);
        expect(harness.join).toHaveBeenCalledTimes(1);
        wrapper.unmount();
        expect(harness.leave).toHaveBeenCalledTimes(1);
    });

    it('reacts to channel, enabled, softLock, and currentUserId changes and ignores stale channel events', async () => {
        const harness = createMockEcho();
        installEcho(harness.echo);

        const cfg = ref<FormPresenceConfig | null>({ ...BASE_CONFIG, channel: 'room.a' });
        const scope = effectScope();
        let presence!: UseFormPresenceReturn;
        scope.run(() => {
            presence = useFormPresence(cfg);
        });

        expect(harness.join).toHaveBeenCalledWith('room.a');
        harness.channels.get('room.a')?.emitHere([{ id: 2, name: 'Alice' }]);
        harness.channels
            .get('room.a')
            ?.emitWhisper('editing', { userId: 2, userName: 'Alice', fieldPath: 'email' });
        expect(presence.peers.value).toHaveLength(1);
        expect(presence.isFieldSoftLocked('email')).toBe(true);

        // Switch channel: leaves room.a, joins room.b, clears old peers/locks
        cfg.value = { ...BASE_CONFIG, channel: 'room.b' };
        await nextTick();

        expect(harness.leave).toHaveBeenCalledWith('room.a');
        expect(harness.join).toHaveBeenCalledWith('room.b');
        expect(presence.peers.value).toEqual([]);
        expect(presence.isFieldSoftLocked('email')).toBe(false);

        // Stale events from room.a are ignored
        harness.channels.get('room.a')?.emitJoining({ id: 9, name: 'Ghost' });
        expect(presence.peers.value).toEqual([]);

        // Toggle softLock off clears active locks without rejoining
        harness.channels.get('room.b')?.emitHere([{ id: 3, name: 'Bob' }]);
        harness.channels
            .get('room.b')
            ?.emitWhisper('editing', { userId: 3, userName: 'Bob', fieldPath: 'notes' });
        expect(presence.isFieldSoftLocked('notes')).toBe(true);

        cfg.value = { ...BASE_CONFIG, channel: 'room.b', softLock: false };
        await nextTick();
        expect(presence.isFieldSoftLocked('notes')).toBe(false);
        expect(presence.activeEditorsByField.value).toEqual({});

        // Changing currentUserId leaves and rejoins
        const joinCountBeforeUserChange = harness.join.mock.calls.length;
        cfg.value = { ...BASE_CONFIG, channel: 'room.b', softLock: true, currentUserId: 99 };
        await nextTick();
        expect(harness.join.mock.calls.length).toBe(joinCountBeforeUserChange + 1);
        expect(harness.leave).toHaveBeenCalledWith('room.b');

        // Closing availability (config -> null) leaves cleanly
        cfg.value = null;
        await nextTick();
        expect(presence.connected.value).toBe(false);
        expect(presence.peers.value).toEqual([]);

        scope.stop();
    });

    it('uses clock-skew-safe entry identity for lock expiry', () => {
        vi.useFakeTimers();
        const nowSpy = vi.spyOn(Date, 'now').mockReturnValue(1_000_000);
        const harness = createMockEcho();
        installEcho(harness.echo);

        const scope = effectScope();
        let presence!: UseFormPresenceReturn;
        scope.run(() => {
            presence = useFormPresence(BASE_CONFIG, { lockTtlMs: 30_000 });
        });

        harness.emitWhisper('editing', { userId: 2, userName: 'Alice', fieldPath: 'email' });
        expect(presence.isFieldSoftLocked('email')).toBe(true);

        // Clock skew jump forward does not drop active lock before timer fires
        nowSpy.mockReturnValue(9_000_000);
        expect(presence.isFieldSoftLocked('email')).toBe(true);
        expect(presence.activeEditorsByField.value.email?.userName).toBe('Alice');

        // Refresh lock on same field replaces entry and resets timer
        vi.advanceTimersByTime(20_000);
        harness.emitWhisper('editing', { userId: 3, userName: 'Bob', fieldPath: 'email' });
        nowSpy.mockReturnValue(500_000); // Clock skew jump backward

        vi.advanceTimersByTime(15_000);
        expect(presence.isFieldSoftLocked('email')).toBe(true);
        expect(presence.activeEditorsByField.value.email?.userName).toBe('Bob');

        // Even with clock jumped backward, timer expiry deletes the matching entry
        vi.advanceTimersByTime(15_000);
        expect(presence.isFieldSoftLocked('email')).toBe(false);
        expect(presence.activeEditorsByField.value).toEqual({});

        scope.stop();
    });

    it('caps soft-locks at MAX_SOFT_LOCKS (100)', () => {
        vi.useFakeTimers();
        const harness = createMockEcho();
        installEcho(harness.echo);

        const scope = effectScope();
        let presence!: UseFormPresenceReturn;
        scope.run(() => {
            presence = useFormPresence(BASE_CONFIG, { lockTtlMs: 30_000 });
        });

        for (let i = 1; i <= 105; i += 1) {
            harness.emitWhisper('editing', {
                userId: 1000 + i,
                userName: `Peer ${i}`,
                fieldPath: `field_${i}`,
            });
        }

        expect(Object.keys(presence.activeEditorsByField.value)).toHaveLength(100);
        expect(presence.isFieldSoftLocked('field_1')).toBe(true);
        expect(presence.isFieldSoftLocked('field_100')).toBe(true);
        expect(presence.isFieldSoftLocked('field_101')).toBe(false);

        // Updating an already-locked field still succeeds
        harness.emitWhisper('editing', {
            userId: 2001,
            userName: 'Refresher',
            fieldPath: 'field_1',
        });
        expect(presence.activeEditorsByField.value.field_1?.userName).toBe('Refresher');
        expect(Object.keys(presence.activeEditorsByField.value)).toHaveLength(100);

        scope.stop();
    });

    it('forwards channel.error and synchronous join errors to onError', () => {
        const harness = createMockEcho();
        installEcho(harness.echo);
        const onError = vi.fn();

        const scope = effectScope();
        let presence!: UseFormPresenceReturn;
        scope.run(() => {
            presence = useFormPresence(BASE_CONFIG, { onError });
        });

        harness.emitHere([{ id: 2, name: 'Alice' }]);
        expect(presence.connected.value).toBe(true);

        const socketErr = new Error('Channel auth failed');
        harness.emitError(socketErr);
        expect(presence.connected.value).toBe(false);
        expect(onError).toHaveBeenCalledWith(socketErr);
        scope.stop();

        // Synchronous echo.join throw
        const joinErr = new Error('Join failed');
        installEcho({
            join: () => {
                throw joinErr;
            },
            leave: vi.fn(),
        });
        const onJoinError = vi.fn();
        useFormPresence(BASE_CONFIG, { onError: onJoinError });
        expect(onJoinError).toHaveBeenCalledWith(joinErr);
    });
});

describe('FormPresenceBanner', () => {
    it('renders no visual banner when peers is empty while keeping the persistent sr-only live region', () => {
        const wrapper = mount(FormPresenceBanner, {
            props: { peers: [] },
        });
        expect(wrapper.find('[data-slot="presence-banner"]').exists()).toBe(false);
        const liveRegion = wrapper.find('[role="status"][aria-live="polite"]');
        expect(liveRegion.exists()).toBe(true);
        expect(liveRegion.attributes('aria-atomic')).toBe('true');
        expect(liveRegion.classes()).toContain('sr-only');
        expect(liveRegion.text()).toBe('');
    });

    it('renders accessible live status text for 1, 2, and 3+ peers plus optional soft-locked fields', async () => {
        const wrapper = mount(FormPresenceBanner, {
            props: {
                peers: [{ id: 2, name: 'Alice' }],
            },
        });

        const visualBanner = wrapper.find('[data-slot="presence-banner"]');
        const liveRegion = wrapper.find('[role="status"][aria-live="polite"]');
        expect(visualBanner.exists()).toBe(true);
        expect(visualBanner.attributes('role')).toBeUndefined();
        expect(visualBanner.find('svg').attributes('aria-hidden')).toBe('true');
        expect(visualBanner.text()).toContain('Alice is also viewing this form');
        expect(liveRegion.exists()).toBe(true);
        expect(liveRegion.classes()).toContain('sr-only');
        expect(liveRegion.text()).toContain('Alice is also viewing this form');

        await wrapper.setProps({
            peers: [
                { id: 2, name: 'Alice' },
                { id: 3, name: 'Bob' },
            ],
        });
        await nextTick();
        expect(visualBanner.text()).toContain('Alice and Bob are viewing this form');
        expect(liveRegion.text()).toContain('Alice and Bob are viewing this form');

        await wrapper.setProps({
            peers: [
                { id: 2, name: 'Alice' },
                { id: 3, name: 'Bob' },
                { id: 4, name: 'Carol' },
            ],
            softLockedFields: ['email', 'phone'],
        });
        await nextTick();
        expect(visualBanner.text()).toContain('Alice and 2 others are viewing this form');
        expect(visualBanner.text()).toContain('email, phone');
        expect(liveRegion.text()).toContain('Alice and 2 others are viewing this form');
        expect(liveRegion.text()).toContain('email, phone');
    });
});

import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, effectScope, h, nextTick } from 'vue';
import FormPresenceBanner from '@/components/core/FormPresenceBanner.vue';
import {
    useFormPresence,
    type EchoLike,
    type EchoPresenceChannelLike,
    type FormPresenceConfig,
    type PresenceWhisperPayload,
    type UseFormPresenceReturn,
} from '@/composables/useFormPresence';

interface MockEchoHarness {
    echo: EchoLike;
    join: ReturnType<typeof vi.fn<(channel: string) => EchoPresenceChannelLike>>;
    leave: ReturnType<typeof vi.fn<(channel: string) => void>>;
    whisper: ReturnType<typeof vi.fn<(event: string, data: PresenceWhisperPayload) => void>>;
    emitHere: (users: unknown[]) => void;
    emitJoining: (user: unknown) => void;
    emitLeaving: (user: unknown) => void;
    emitWhisper: (event: string, payload: unknown) => void;
}

function createMockEcho(): MockEchoHarness {
    let hereHandler: ((users: unknown[]) => void) | null = null;
    let joiningHandler: ((user: unknown) => void) | null = null;
    let leavingHandler: ((user: unknown) => void) | null = null;
    const whisperHandlers = new Map<string, (payload: unknown) => void>();

    const whisper = vi.fn<(event: string, data: PresenceWhisperPayload) => void>();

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
    };

    const join = vi.fn<(channelName: string) => EchoPresenceChannelLike>(() => channel);
    const leave = vi.fn<(channelName: string) => void>();

    return {
        echo: { join, leave },
        join,
        leave,
        whisper,
        emitHere: (users) => hereHandler?.(users),
        emitJoining: (user) => joiningHandler?.(user),
        emitLeaving: (user) => leavingHandler?.(user),
        emitWhisper: (event, payload) => whisperHandlers.get(event)?.(payload),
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
});

describe('FormPresenceBanner', () => {
    it('renders nothing when peers is empty', () => {
        const wrapper = mount(FormPresenceBanner, {
            props: { peers: [] },
        });
        expect(wrapper.find('[data-slot="presence-banner"]').exists()).toBe(false);
        expect(wrapper.html()).toBe('<!--v-if-->');
    });

    it('renders accessible live status text for 1, 2, and 3+ peers plus optional soft-locked fields', async () => {
        const wrapper = mount(FormPresenceBanner, {
            props: {
                peers: [{ id: 2, name: 'Alice' }],
            },
        });

        const banner = wrapper.find('[role="status"]');
        expect(banner.exists()).toBe(true);
        expect(banner.attributes('aria-live')).toBe('polite');
        expect(banner.find('svg').attributes('aria-hidden')).toBe('true');
        expect(banner.text()).toContain('Alice is also viewing this form');

        await wrapper.setProps({
            peers: [
                { id: 2, name: 'Alice' },
                { id: 3, name: 'Bob' },
            ],
        });
        await nextTick();
        expect(banner.text()).toContain('Alice and Bob are viewing this form');

        await wrapper.setProps({
            peers: [
                { id: 2, name: 'Alice' },
                { id: 3, name: 'Bob' },
                { id: 4, name: 'Carol' },
            ],
            softLockedFields: ['email', 'phone'],
        });
        await nextTick();
        expect(banner.text()).toContain('Alice and 2 others are viewing this form');
        expect(banner.text()).toContain('email, phone');
    });
});

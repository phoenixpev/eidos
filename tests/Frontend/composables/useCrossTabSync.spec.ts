import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive, ref } from 'vue';
import {
    buildCrossTabChannelName,
    useCrossTabSync,
    type CrossTabMessage,
    type CrossTabSyncController,
    type UseCrossTabSyncOptions,
} from '@/composables/useCrossTabSync';

class MockBroadcastChannel {
    static instances = new Map<string, Set<MockBroadcastChannel>>();

    static reset(): void {
        MockBroadcastChannel.instances.clear();
    }

    readonly name: string;
    onmessage: ((event: MessageEvent<unknown>) => void) | null = null;
    closed = false;
    close = vi.fn(() => {
        this.closed = true;
        MockBroadcastChannel.instances.get(this.name)?.delete(this);
    });

    constructor(name: string) {
        this.name = name;
        let bucket = MockBroadcastChannel.instances.get(name);
        if (!bucket) {
            bucket = new Set<MockBroadcastChannel>();
            MockBroadcastChannel.instances.set(name, bucket);
        }
        bucket.add(this);
    }

    postMessage(data: unknown): void {
        if (this.closed) {
            throw new DOMException('Channel is closed.', 'InvalidStateError');
        }
        const payload = structuredClone(data);
        const peers = MockBroadcastChannel.instances.get(this.name);
        if (!peers) {
            return;
        }
        for (const peer of peers) {
            if (!peer.closed) {
                peer.onmessage?.({ data: payload } as MessageEvent<unknown>);
            }
        }
    }

    deliverRaw(data: unknown): void {
        if (!this.closed) {
            this.onmessage?.({ data } as MessageEvent<unknown>);
        }
    }
}

function mountSync(options: UseCrossTabSyncOptions): {
    sync: CrossTabSyncController;
    unmount: () => void;
} {
    let sync!: CrossTabSyncController;
    const Host = defineComponent({
        setup() {
            sync = useCrossTabSync(options);
            return () => h('div');
        },
    });
    const wrapper = mount(Host);
    return {
        sync,
        unmount: () => wrapper.unmount(),
    };
}

describe('useCrossTabSync', () => {
    const originalDescriptor = Object.getOwnPropertyDescriptor(window, 'BroadcastChannel');

    function setBroadcastChannel(ctor: typeof BroadcastChannel | undefined): void {
        Object.defineProperty(window, 'BroadcastChannel', {
            configurable: true,
            writable: true,
            value: ctor,
        });
    }

    beforeEach(() => {
        MockBroadcastChannel.reset();
        setBroadcastChannel(MockBroadcastChannel as unknown as typeof BroadcastChannel);
    });

    afterEach(() => {
        MockBroadcastChannel.reset();
        if (originalDescriptor) {
            Object.defineProperty(window, 'BroadcastChannel', originalDescriptor);
        } else {
            delete (window as { BroadcastChannel?: typeof BroadcastChannel }).BroadcastChannel;
        }
    });

    it('builds channel names scoped by storageScope, formId, and subjectKey', () => {
        expect(buildCrossTabChannelName('order-form')).toBe('fb:sync:default:order-form:new');
        expect(buildCrossTabChannelName('order-form', 'tenant-a', '42')).toBe(
            'fb:sync:tenant-a:order-form:42',
        );
        expect(buildCrossTabChannelName('order-form', '', null)).toBe(
            'fb:sync:default:order-form:new',
        );
    });

    it('broadcasts autosave_updated, draft_saved, and form_submitted to peer tabs on the same channel', () => {
        const receivedB: CrossTabMessage[] = [];
        const tabA = mountSync({
            formId: 'order-form',
            storageScope: 'tenant-1',
            subjectKey: '7',
            tabId: 'tab-a',
        });
        const tabB = mountSync({
            formId: 'order-form',
            storageScope: 'tenant-1',
            subjectKey: '7',
            tabId: 'tab-b',
            onMessage: (msg) => receivedB.push(msg),
        });
        const otherSubject = mountSync({
            formId: 'order-form',
            storageScope: 'tenant-1',
            subjectKey: '8',
            tabId: 'tab-c',
        });
        const otherTenant = mountSync({
            formId: 'order-form',
            storageScope: 'tenant-2',
            subjectKey: '7',
            tabId: 'tab-d',
        });

        const reactiveValues = reactive({ note: 'Updated in tab A' });
        tabA.sync.broadcast('autosave_updated', {
            lastActiveStep: 'shipping',
            values: reactiveValues,
        });
        tabA.sync.broadcast('draft_saved', { draftId: 'draft-123' });
        tabA.sync.broadcast('form_submitted');

        expect(receivedB.map((m) => m.type)).toEqual([
            'autosave_updated',
            'draft_saved',
            'form_submitted',
        ]);
        expect(receivedB[0]?.values).toEqual({ note: 'Updated in tab A' });
        expect(receivedB[0]?.lastActiveStep).toBe('shipping');
        expect(receivedB[1]?.draftId).toBe('draft-123');

        // Own tab ignores its own messages
        expect(tabA.sync.lastMessage.value).toBeNull();
        // Isolated scopes receive nothing
        expect(otherSubject.sync.lastMessage.value).toBeNull();
        expect(otherTenant.sync.lastMessage.value).toBeNull();

        tabB.sync.clearLastMessage();
        expect(tabB.sync.lastMessage.value).toBeNull();

        tabA.unmount();
        tabB.unmount();
        otherSubject.unmount();
        otherTenant.unmount();
    });

    it('ignores invalid schema version, mismatched formId, malformed payloads, and own tabId', () => {
        const onMessage = vi.fn();
        const tab = mountSync({
            formId: 'invoice-form',
            storageScope: 'scope-x',
            subjectKey: '10',
            tabId: 'tab-self',
            onMessage,
        });

        const channelSet = MockBroadcastChannel.instances.get('fb:sync:scope-x:invoice-form:10');
        const channel = channelSet ? Array.from(channelSet)[0] : undefined;
        expect(channel).toBeDefined();

        channel?.deliverRaw(null);
        channel?.deliverRaw('not-an-object');
        channel?.deliverRaw({
            v: 2,
            type: 'autosave_updated',
            tabId: 'tab-other',
            formId: 'invoice-form',
            timestamp: '2026-12-21T00:00:00.000Z',
        });
        channel?.deliverRaw({
            v: 1,
            type: 'unknown_event',
            tabId: 'tab-other',
            formId: 'invoice-form',
            timestamp: '2026-12-21T00:00:00.000Z',
        });
        channel?.deliverRaw({
            v: 1,
            type: 'autosave_updated',
            tabId: 'tab-other',
            formId: 'different-form',
            timestamp: '2026-12-21T00:00:00.000Z',
        });
        channel?.deliverRaw({
            v: 1,
            type: 'autosave_updated',
            tabId: 'tab-self',
            formId: 'invoice-form',
            timestamp: '2026-12-21T00:00:00.000Z',
        });
        channel?.deliverRaw({
            v: 1,
            type: 'autosave_updated',
            tabId: 'tab-other',
            formId: 'invoice-form',
            timestamp: '2026-12-21T00:00:00.000Z',
            values: ['not-a-plain-object'],
        });

        expect(onMessage).not.toHaveBeenCalled();
        expect(tab.sync.lastMessage.value).toBeNull();

        tab.unmount();
    });

    it('degrades silently when BroadcastChannel is unavailable', () => {
        setBroadcastChannel(undefined);

        const tab = mountSync({
            formId: 'order-form',
            tabId: 'tab-a',
        });

        expect(tab.sync.supported.value).toBe(false);
        expect(() => tab.sync.broadcast('form_submitted')).not.toThrow();
        tab.unmount();
    });

    it('closes old channel when scope changes and disposes on scope unmount', async () => {
        const subjectKey = ref<string | null>('1');
        const tab = mountSync({
            formId: 'order-form',
            storageScope: 'tenant-1',
            subjectKey,
            tabId: 'tab-a',
        });

        const firstChannel = Array.from(
            MockBroadcastChannel.instances.get('fb:sync:tenant-1:order-form:1') ?? [],
        )[0];
        expect(firstChannel).toBeDefined();
        expect(firstChannel?.closed).toBe(false);

        subjectKey.value = '2';
        await Promise.resolve();

        expect(firstChannel?.closed).toBe(true);
        const secondChannel = Array.from(
            MockBroadcastChannel.instances.get('fb:sync:tenant-1:order-form:2') ?? [],
        )[0];
        expect(secondChannel).toBeDefined();
        expect(secondChannel?.closed).toBe(false);

        tab.unmount();
        expect(secondChannel?.closed).toBe(true);
    });
});

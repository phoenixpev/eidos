import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, ref } from 'vue';
import {
    useFormHistory,
    type FormHistoryController,
    type UseFormHistoryOptions,
} from '@/composables/useFormHistory';

function mountHistory(options: UseFormHistoryOptions): {
    history: FormHistoryController;
    unmount: () => void;
} {
    let history!: FormHistoryController;
    const Host = defineComponent({
        setup() {
            history = useFormHistory(options);
            return () => h('div');
        },
    });
    const wrapper = mount(Host);
    return {
        history,
        unmount: () => wrapper.unmount(),
    };
}

describe('useFormHistory', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('coalesces rapid debounced record() calls and deduplicates unchanged states', async () => {
        const state = ref<Record<string, unknown>>({ title: 'Initial' });
        const { history, unmount } = mountHistory({
            getSnapshot: () => state.value,
            applySnapshot: (snapshot) => {
                state.value = snapshot;
            },
            debounceMs: 300,
        });

        state.value = { title: 'A' };
        history.record();
        await vi.advanceTimersByTimeAsync(150);

        state.value = { title: 'AB' };
        history.record();
        await vi.advanceTimersByTimeAsync(150);

        state.value = { title: 'ABC' };
        history.record();
        await vi.advanceTimersByTimeAsync(299);
        expect(history.undoCount.value).toBe(0);

        await vi.advanceTimersByTimeAsync(1);
        expect(history.undoCount.value).toBe(1);
        expect(history.canUndo.value).toBe(true);

        // Recording identical state is deduplicated
        history.recordImmediate();
        expect(history.undoCount.value).toBe(1);

        expect(history.undo()).toBe(true);
        expect(state.value).toEqual({ title: 'Initial' });
        expect(history.canUndo.value).toBe(false);
        expect(history.canRedo.value).toBe(true);

        unmount();
    });

    it('flushes pending debounce before undo() and recordImmediate()', () => {
        const state = ref<Record<string, unknown>>({ name: 'Start' });
        const { history, unmount } = mountHistory({
            getSnapshot: () => state.value,
            applySnapshot: (snapshot) => {
                state.value = snapshot;
            },
            debounceMs: 500,
        });

        // Pending debounce followed immediately by recordImmediate()
        state.value = { name: 'Step 1' };
        history.record();
        history.recordImmediate();
        expect(history.undoCount.value).toBe(1);

        // Pending debounce followed immediately by undo()
        state.value = { name: 'Step 2' };
        history.record();
        expect(history.undo()).toBe(true);
        expect(state.value).toEqual({ name: 'Step 1' });
        expect(history.redoCount.value).toBe(1);

        expect(history.redo()).toBe(true);
        expect(state.value).toEqual({ name: 'Step 2' });

        unmount();
    });

    it('clears future redo stack when a new edit is committed', () => {
        const state = ref<Record<string, unknown>>({ count: 0 });
        const { history, unmount } = mountHistory({
            getSnapshot: () => state.value,
            applySnapshot: (snapshot) => {
                state.value = snapshot;
            },
        });

        state.value = { count: 1 };
        history.recordImmediate();
        state.value = { count: 2 };
        history.recordImmediate();

        expect(history.undo()).toBe(true);
        expect(state.value).toEqual({ count: 1 });
        expect(history.canRedo.value).toBe(true);

        state.value = { count: 99 };
        history.recordImmediate();
        expect(history.canRedo.value).toBe(false);
        expect(history.redoCount.value).toBe(0);
        expect(history.redo()).toBe(false);

        unmount();
    });

    it('clamps maxEntries into [1, 200] and performs FIFO eviction', () => {
        const state = ref<Record<string, unknown>>({ v: 0 });
        const small = mountHistory({
            getSnapshot: () => state.value,
            applySnapshot: (snapshot) => {
                state.value = snapshot;
            },
            maxEntries: 0, // clamped to 1
        });

        state.value = { v: 1 };
        small.history.recordImmediate();
        state.value = { v: 2 };
        small.history.recordImmediate();

        expect(small.history.undoCount.value).toBe(1);
        expect(small.history.undo()).toBe(true);
        expect(state.value).toEqual({ v: 1 });
        expect(small.history.undo()).toBe(false);
        small.unmount();

        const hugeState = ref<Record<string, unknown>>({ v: 0 });
        const large = mountHistory({
            getSnapshot: () => hugeState.value,
            applySnapshot: (snapshot) => {
                hugeState.value = snapshot;
            },
            maxEntries: 500, // clamped to 200
        });
        for (let i = 1; i <= 210; i += 1) {
            hugeState.value = { v: i };
            large.history.recordImmediate();
        }
        expect(large.history.undoCount.value).toBe(200);
        large.unmount();
    });

    it('guards re-entrancy when applySnapshot triggers record() or recordImmediate()', () => {
        const state = ref<Record<string, unknown>>({ text: 'v0' });
        let history!: FormHistoryController;
        const Host = defineComponent({
            setup() {
                history = useFormHistory({
                    getSnapshot: () => state.value,
                    applySnapshot: (snapshot) => {
                        state.value = snapshot;
                        history.recordImmediate();
                        history.record();
                    },
                });
                return () => h('div');
            },
        });
        const wrapper = mount(Host);

        state.value = { text: 'v1' };
        history.recordImmediate();
        expect(history.undoCount.value).toBe(1);

        expect(history.undo()).toBe(true);
        expect(state.value).toEqual({ text: 'v0' });
        expect(history.undoCount.value).toBe(0);
        expect(history.redoCount.value).toBe(1);

        wrapper.unmount();
    });

    it('deep-clones snapshots so later mutations do not corrupt history', () => {
        const state = ref<Record<string, unknown>>({ items: [{ name: 'Alpha' }] });
        const { history, unmount } = mountHistory({
            getSnapshot: () => state.value,
            applySnapshot: (snapshot) => {
                state.value = snapshot;
            },
        });

        state.value = { items: [{ name: 'Beta' }] };
        history.recordImmediate();

        // Mutate in place
        (state.value.items as Array<{ name: string }>)[0]!.name = 'Mutated';
        expect(history.undo()).toBe(true);
        expect(state.value).toEqual({ items: [{ name: 'Alpha' }] });
        expect(history.redo()).toBe(true);
        expect(state.value).toEqual({ items: [{ name: 'Beta' }] });

        unmount();
    });

    it('clears stacks with optional baseline and cancels pending timer on dispose', async () => {
        const state = ref<Record<string, unknown>>({ step: 1 });
        const getSnapshot = vi.fn(() => state.value);
        const { history, unmount } = mountHistory({
            getSnapshot,
            applySnapshot: (snapshot) => {
                state.value = snapshot;
            },
            debounceMs: 400,
        });

        state.value = { step: 2 };
        history.recordImmediate();
        expect(history.undoCount.value).toBe(1);

        history.clear({ step: 10 });
        expect(history.undoCount.value).toBe(0);
        expect(history.redoCount.value).toBe(0);

        state.value = { step: 11 };
        history.record();
        const callsBeforeDispose = getSnapshot.mock.calls.length;
        unmount();

        await vi.advanceTimersByTimeAsync(1000);
        expect(getSnapshot.mock.calls.length).toBe(callsBeforeDispose);
    });
});

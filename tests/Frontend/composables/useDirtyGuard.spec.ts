import { router } from '@inertiajs/vue3';
import { effectScope, ref } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useDirtyGuard } from '@/composables/useDirtyGuard';

describe('useDirtyGuard', () => {
    const confirmMock = vi.fn<(message?: string) => boolean>(() => true);

    beforeEach(() => {
        confirmMock.mockReset();
        confirmMock.mockReturnValue(true);
        Object.defineProperty(window, 'confirm', {
            writable: true,
            configurable: true,
            value: confirmMock,
        });
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('blocks window beforeunload when enabled and dirty, and allows it when clean or disabled', () => {
        const enabled = ref(true);
        const isDirty = ref(false);
        const scope = effectScope();
        scope.run(() => useDirtyGuard({ enabled, isDirty }));

        const cleanEvent = new Event('beforeunload', { cancelable: true }) as BeforeUnloadEvent;
        window.dispatchEvent(cleanEvent);
        expect(cleanEvent.defaultPrevented).toBe(false);

        isDirty.value = true;
        const dirtyEvent = new Event('beforeunload', { cancelable: true }) as BeforeUnloadEvent;
        window.dispatchEvent(dirtyEvent);
        expect(dirtyEvent.defaultPrevented).toBe(true);

        enabled.value = false;
        const disabledEvent = new Event('beforeunload', { cancelable: true }) as BeforeUnloadEvent;
        window.dispatchEvent(disabledEvent);
        expect(disabledEvent.defaultPrevented).toBe(false);

        scope.stop();
    });

    it('intercepts Inertia router.on("before") using window.confirm', () => {
        let beforeCallback: (() => boolean | void) | null = null;
        const unsubscribe = vi.fn();
        vi.spyOn(router, 'on').mockImplementation((event, callback) => {
            if (event === 'before') {
                beforeCallback = callback as () => boolean | void;
            }
            return unsubscribe;
        });
        const isDirty = ref(true);
        const scope = effectScope();
        const guard = scope.run(() =>
            useDirtyGuard({
                enabled: true,
                isDirty,
                message: 'Leave without saving?',
            }),
        )!;

        expect(beforeCallback).not.toBeNull();

        confirmMock.mockReturnValueOnce(false);
        expect(beforeCallback!()).toBe(false);
        expect(confirmMock).toHaveBeenCalledWith('Leave without saving?');

        confirmMock.mockReturnValueOnce(true);
        expect(beforeCallback!()).toBeUndefined();

        expect(guard.confirmLeave()).toBe(true);
        scope.stop();
    });

    it('bypasses guards after bypass() and restores interception after resetBypass()', () => {
        let beforeCallback: (() => boolean | void) | null = null;
        vi.spyOn(router, 'on').mockImplementation((event, callback) => {
            if (event === 'before') {
                beforeCallback = callback as () => boolean | void;
            }
            return vi.fn();
        });
        confirmMock.mockReturnValue(false);

        const scope = effectScope();
        const guard = scope.run(() =>
            useDirtyGuard({
                enabled: true,
                isDirty: true,
            }),
        )!;

        expect(guard.shouldBlock()).toBe(true);

        guard.bypass();
        expect(guard.shouldBlock()).toBe(false);
        expect(beforeCallback!()).toBeUndefined();

        const bypassedEvent = new Event('beforeunload', { cancelable: true }) as BeforeUnloadEvent;
        window.dispatchEvent(bypassedEvent);
        expect(bypassedEvent.defaultPrevented).toBe(false);
        expect(confirmMock).not.toHaveBeenCalled();

        guard.resetBypass();
        expect(guard.shouldBlock()).toBe(true);
        expect(beforeCallback!()).toBe(false);
        expect(confirmMock).toHaveBeenCalledTimes(1);
        scope.stop();
    });

    it('removes beforeunload and Inertia router listeners on scope dispose', () => {
        const unsubscribe = vi.fn();
        const removeSpy = vi.spyOn(window, 'removeEventListener');
        vi.spyOn(router, 'on').mockReturnValue(unsubscribe);

        const scope = effectScope();
        scope.run(() => useDirtyGuard({ enabled: true, isDirty: true }));
        scope.stop();

        expect(unsubscribe).toHaveBeenCalledTimes(1);
        expect(removeSpy).toHaveBeenCalledWith('beforeunload', expect.any(Function));
    });

    it('shares a single router.on("before") listener across multiple dirty guards, confirms at most once, and detaches only when the last guard disposes', () => {
        let beforeCallback: (() => boolean | void) | null = null;
        const unsubscribe = vi.fn();
        const routerOnSpy = vi.spyOn(router, 'on').mockImplementation((event, callback) => {
            if (event === 'before') {
                beforeCallback = callback as () => boolean | void;
            }
            return unsubscribe;
        });

        const scopeA = effectScope();
        const scopeB = effectScope();
        try {
            scopeA.run(() =>
                useDirtyGuard({
                    enabled: true,
                    isDirty: true,
                    message: 'Leave form A?',
                }),
            );
            scopeB.run(() =>
                useDirtyGuard({
                    enabled: true,
                    isDirty: true,
                    message: 'Leave form B?',
                }),
            );

            expect(routerOnSpy).toHaveBeenCalledTimes(1);
            expect(routerOnSpy).toHaveBeenCalledWith('before', expect.any(Function));
            expect(beforeCallback).not.toBeNull();

            // Declining prompts once and blocks navigation
            confirmMock.mockReturnValueOnce(false);
            expect(beforeCallback!()).toBe(false);
            expect(confirmMock).toHaveBeenCalledTimes(1);
            expect(confirmMock).toHaveBeenCalledWith('Leave form A?');

            // Accepting prompts once and allows navigation without prompting for guard B
            confirmMock.mockClear();
            confirmMock.mockReturnValueOnce(true);
            expect(beforeCallback!()).toBeUndefined();
            expect(confirmMock).toHaveBeenCalledTimes(1);
            expect(confirmMock).toHaveBeenCalledWith('Leave form A?');

            // Disposing one guard leaves the shared listener active for the remaining guard
            scopeA.stop();
            expect(unsubscribe).not.toHaveBeenCalled();

            confirmMock.mockClear();
            confirmMock.mockReturnValueOnce(false);
            expect(beforeCallback!()).toBe(false);
            expect(confirmMock).toHaveBeenCalledTimes(1);
            expect(confirmMock).toHaveBeenCalledWith('Leave form B?');

            confirmMock.mockReturnValueOnce(true);
            expect(beforeCallback!()).toBeUndefined();
            expect(confirmMock).toHaveBeenCalledTimes(2);

            // Disposing the last guard detaches the shared listener
            scopeB.stop();
            expect(unsubscribe).toHaveBeenCalledTimes(1);
        } finally {
            scopeA.stop();
            scopeB.stop();
        }
    });

    it('returns early on non-GET before events when any sibling guard bypasses, while still prompting on GET', () => {
        let beforeCallback:
            | ((event?: { detail?: { visit?: { method?: string } } }) => boolean | void)
            | null = null;
        const routerOnSpy = vi.spyOn(router, 'on').mockImplementation((event, callback) => {
            if (event === 'before') {
                beforeCallback = callback as (event?: {
                    detail?: { visit?: { method?: string } };
                }) => boolean | void;
            }
            return vi.fn();
        });

        const scopeA = effectScope();
        const scopeB = effectScope();
        try {
            scopeA.run(() =>
                useDirtyGuard({
                    enabled: true,
                    isDirty: true,
                    message: 'Leave form A?',
                    shouldBypass: () => false,
                }),
            );
            scopeB.run(() =>
                useDirtyGuard({
                    enabled: true,
                    isDirty: true,
                    message: 'Leave form B?',
                    shouldBypass: () => true,
                }),
            );

            expect(routerOnSpy).toHaveBeenCalledTimes(1);
            expect(beforeCallback).not.toBeNull();

            // POST bypasses all guards when sibling Guard B signals bypass
            expect(beforeCallback!({ detail: { visit: { method: 'POST' } } })).toBeUndefined();
            expect(confirmMock).not.toHaveBeenCalled();

            // GET navigation still prompts once for dirty Guard A
            confirmMock.mockReturnValueOnce(false);
            expect(beforeCallback!({ detail: { visit: { method: 'GET' } } })).toBe(false);
            expect(confirmMock).toHaveBeenCalledTimes(1);
            expect(confirmMock).toHaveBeenCalledWith('Leave form A?');

            confirmMock.mockClear();
            confirmMock.mockReturnValueOnce(true);
            expect(beforeCallback!({ detail: { visit: { method: 'GET' } } })).toBeUndefined();
            expect(confirmMock).toHaveBeenCalledTimes(1);
            expect(confirmMock).toHaveBeenCalledWith('Leave form A?');
        } finally {
            scopeA.stop();
            scopeB.stop();
        }
    });
});

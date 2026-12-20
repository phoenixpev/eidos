import { router } from '@inertiajs/vue3';
import { getCurrentScope, onScopeDispose, shallowRef, toValue, type MaybeRefOrGetter } from 'vue';

export interface UseDirtyGuardOptions {
    enabled: MaybeRefOrGetter<boolean>;
    isDirty: MaybeRefOrGetter<boolean>;
    message?: MaybeRefOrGetter<string>;
    shouldBypass?: () => boolean;
}

const DEFAULT_MESSAGE = 'You have unsaved changes. Are you sure you want to leave?';

export function useDirtyGuard(options: UseDirtyGuardOptions) {
    const bypassed = shallowRef(false);

    function shouldBlock(): boolean {
        if (bypassed.value) {
            return false;
        }
        if (options.shouldBypass?.()) {
            return false;
        }
        return Boolean(toValue(options.enabled)) && Boolean(toValue(options.isDirty));
    }

    function getMessage(): string {
        return toValue(options.message) ?? DEFAULT_MESSAGE;
    }

    function confirmLeave(customMessage?: string): boolean {
        if (!shouldBlock()) {
            return true;
        }
        if (typeof window === 'undefined') {
            return true;
        }
        return window.confirm(customMessage ?? getMessage());
    }

    function bypass(): void {
        bypassed.value = true;
    }

    function resetBypass(): void {
        bypassed.value = false;
    }

    const handleBeforeUnload = (event: BeforeUnloadEvent): void => {
        if (!shouldBlock()) {
            return;
        }
        event.preventDefault();
        event.returnValue = '';
    };

    let removeRouterListener: VoidFunction | null = null;

    if (typeof window !== 'undefined') {
        window.addEventListener('beforeunload', handleBeforeUnload);
    }

    if (typeof router?.on === 'function') {
        removeRouterListener = router.on('before', (event) => {
            const method = event?.detail?.visit?.method?.toLowerCase();
            if (method && method !== 'get' && options.shouldBypass?.()) {
                return;
            }
            if (!shouldBlock()) {
                return;
            }
            if (typeof window !== 'undefined' && !window.confirm(getMessage())) {
                return false;
            }
        });
    }

    function stop(): void {
        if (typeof window !== 'undefined') {
            window.removeEventListener('beforeunload', handleBeforeUnload);
        }
        if (removeRouterListener) {
            removeRouterListener();
            removeRouterListener = null;
        }
    }

    if (getCurrentScope()) {
        onScopeDispose(stop);
    }

    return {
        shouldBlock,
        confirmLeave,
        bypass,
        resetBypass,
        stop,
    };
}

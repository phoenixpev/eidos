import { router } from '@inertiajs/vue3';
import { getCurrentScope, onScopeDispose, shallowRef, toValue, type MaybeRefOrGetter } from 'vue';

export interface UseDirtyGuardOptions {
    enabled: MaybeRefOrGetter<boolean>;
    isDirty: MaybeRefOrGetter<boolean>;
    message?: MaybeRefOrGetter<string>;
    shouldBypass?: () => boolean;
}

const DEFAULT_MESSAGE = 'You have unsaved changes. Are you sure you want to leave?';

type DirtyGuardBeforeEvent = {
    detail?: {
        visit?: {
            method?: string;
        };
    };
};

interface ActiveGuardEntry {
    shouldBlock: () => boolean;
    shouldBypassNonGet: () => boolean;
    getMessage: () => string;
}

const activeGuards = new Set<ActiveGuardEntry>();
let removeSharedRouterListener: VoidFunction | null = null;
let registeredRouterOn: typeof router.on | null = null;

function handleSharedBefore(event?: DirtyGuardBeforeEvent): boolean | void {
    const method = event?.detail?.visit?.method?.toLowerCase();
    const isNonGet = Boolean(method && method !== 'get');

    if (isNonGet) {
        for (const guard of activeGuards) {
            if (guard.shouldBypassNonGet()) {
                return;
            }
        }
    }

    for (const guard of activeGuards) {
        if (!guard.shouldBlock()) {
            continue;
        }
        if (typeof window !== 'undefined' && !window.confirm(guard.getMessage())) {
            return false;
        }
        return;
    }
}

function attachSharedRouterListener(): void {
    if (typeof router?.on !== 'function') {
        return;
    }
    if (removeSharedRouterListener && registeredRouterOn === router.on) {
        return;
    }
    if (removeSharedRouterListener) {
        removeSharedRouterListener();
        removeSharedRouterListener = null;
        registeredRouterOn = null;
    }
    registeredRouterOn = router.on;
    removeSharedRouterListener = router.on('before', handleSharedBefore);
}

function detachSharedRouterListener(): void {
    if (removeSharedRouterListener) {
        removeSharedRouterListener();
        removeSharedRouterListener = null;
    }
    registeredRouterOn = null;
}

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

    const guardEntry: ActiveGuardEntry = {
        shouldBlock,
        shouldBypassNonGet: () => Boolean(options.shouldBypass?.()),
        getMessage,
    };

    if (typeof window !== 'undefined') {
        window.addEventListener('beforeunload', handleBeforeUnload);
        activeGuards.add(guardEntry);
        attachSharedRouterListener();
    }

    function stop(): void {
        if (typeof window !== 'undefined') {
            window.removeEventListener('beforeunload', handleBeforeUnload);
        }
        activeGuards.delete(guardEntry);
        if (activeGuards.size === 0) {
            detachSharedRouterListener();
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

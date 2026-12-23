<script setup lang="ts">
import {
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogRoot,
    DialogTitle,
} from 'reka-ui';
import { onBeforeUnmount, shallowRef, useId } from 'vue';
import { useEndpointHealth } from '../../composables/useEndpointHealth';
import FormEndpointHealthBadge from './FormEndpointHealthBadge.vue';

const props = withDefaults(
    defineProps<{
        endpointId: string;
        endpointBase?: string;
        canManage?: boolean;
    }>(),
    {
        endpointBase: undefined,
        canManage: false,
    },
);

const idBase = useId();
const state = useEndpointHealth(() => props.endpointId, {
    endpointBase: props.endpointBase,
});

const disableDialogOpen = shallowRef(false);
const secretDialogOpen = shallowRef(false);
const copied = shallowRef(false);
const announcement = shallowRef('');
let copyResetTimer: ReturnType<typeof setTimeout> | null = null;

async function handleRotateSecret(): Promise<void> {
    const secret = await state.rotateSecret();
    if (secret) {
        copied.value = false;
        secretDialogOpen.value = true;
    }
}

async function copySecret(): Promise<void> {
    const value = state.rotatedSecret.value;
    if (!value || typeof navigator === 'undefined' || !navigator.clipboard) {
        return;
    }
    try {
        await navigator.clipboard.writeText(value);
        copied.value = true;
        announcement.value = 'Signing secret copied.';
        if (copyResetTimer) {
            clearTimeout(copyResetTimer);
        }
        copyResetTimer = setTimeout(() => {
            copied.value = false;
            copyResetTimer = null;
        }, 2500);
    } catch {
        announcement.value = 'Could not copy signing secret.';
    }
}

function handleSecretDialogClose(open: boolean): void {
    secretDialogOpen.value = open;
    if (!open) {
        state.clearRotatedSecret();
        copied.value = false;
    }
}

async function confirmDisable(): Promise<void> {
    const ok = await state.disable('Disabled by administrator');
    if (ok) {
        disableDialogOpen.value = false;
        announcement.value = 'Endpoint disabled.';
    }
}

onBeforeUnmount(() => {
    if (copyResetTimer) {
        clearTimeout(copyResetTimer);
        copyResetTimer = null;
    }
    state.clearRotatedSecret();
});
</script>

<template>
    <section
        data-slot="endpoint-panel"
        class="space-y-4 rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-5 text-fb-foreground"
        aria-label="Endpoint health and controls"
    >
        <span role="status" aria-live="polite" class="sr-only">{{ announcement }}</span>

        <div v-if="state.loading.value" class="space-y-2" aria-hidden="true">
            <div class="h-5 w-48 rounded bg-fb-surface-muted motion-safe:animate-pulse" />
            <div class="h-4 w-72 rounded bg-fb-surface-muted motion-safe:animate-pulse" />
        </div>

        <div
            v-else-if="state.error.value"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3.5 py-2.5 text-sm text-fb-danger"
        >
            {{ state.error.value }}
        </div>

        <template v-else-if="state.endpoint.value">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="text-base font-semibold">
                            {{ state.endpoint.value.label ?? state.endpoint.value.key }}
                        </h2>
                        <FormEndpointHealthBadge :health="state.endpoint.value.health" />
                    </div>
                    <p class="text-xs text-fb-muted">
                        {{ state.endpoint.value.driver }} · {{ state.endpoint.value.urlHost ?? 'Managed provider' }}
                        · Consecutive failures: {{ state.endpoint.value.consecutiveFailures }}
                    </p>
                </div>

                <div v-if="props.canManage" class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        :disabled="state.acting.value"
                        class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-xs font-medium fb-touch-target hover:bg-fb-surface-muted disabled:opacity-50"
                        @click="state.testPing()"
                    >
                        Test ping
                    </button>
                    <button
                        type="button"
                        :disabled="state.acting.value"
                        class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-xs font-medium fb-touch-target hover:bg-fb-surface-muted disabled:opacity-50"
                        @click="handleRotateSecret"
                    >
                        Rotate secret
                    </button>
                    <button
                        v-if="state.endpoint.value.enabled"
                        type="button"
                        :disabled="state.acting.value"
                        class="rounded-[var(--radius-fb-input)] border border-fb-danger bg-fb-surface px-3 py-1.5 text-xs font-medium text-fb-danger fb-touch-target hover:bg-fb-danger/10 disabled:opacity-50"
                        @click="disableDialogOpen = true"
                    >
                        Disable
                    </button>
                    <button
                        v-else
                        type="button"
                        :disabled="state.acting.value"
                        class="rounded-[var(--radius-fb-input)] bg-fb-primary px-3 py-1.5 text-xs font-medium text-fb-primary-foreground fb-touch-target disabled:opacity-50"
                        @click="state.enable()"
                    >
                        Enable
                    </button>
                </div>
            </div>

            <p v-if="state.endpoint.value.secretRotationPending" role="note" class="text-xs text-fb-warning">
                Secret rotation is in progress. The previous secret remains temporarily valid.
            </p>
        </template>

        <DialogRoot :open="secretDialogOpen" @update:open="handleSecretDialogClose">
            <DialogPortal>
                <DialogOverlay class="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px]" />
                <DialogContent
                    class="fixed start-1/2 top-1/2 z-50 w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-fb-foreground shadow-xl focus:outline-none rtl:translate-x-1/2"
                >
                    <DialogTitle class="text-base font-semibold">New signing secret</DialogTitle>
                    <DialogDescription class="mt-1 text-sm text-fb-warning">
                        Copy this secret now. It will not be shown again and cannot be retrieved later.
                    </DialogDescription>
                    <div class="mt-4 space-y-2">
                        <label :for="`${idBase}-secret`" class="block text-xs font-medium text-fb-muted">
                            Signing secret
                        </label>
                        <div class="flex gap-2">
                            <input
                                :id="`${idBase}-secret`"
                                type="text"
                                readonly
                                :value="state.rotatedSecret.value ?? ''"
                                class="min-w-0 flex-1 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface-muted px-3 py-2 font-mono text-xs"
                            />
                            <button
                                type="button"
                                class="rounded-[var(--radius-fb-input)] bg-fb-primary px-3 py-2 text-xs font-medium text-fb-primary-foreground fb-touch-target"
                                @click="copySecret"
                            >
                                {{ copied ? 'Copied' : 'Copy' }}
                            </button>
                        </div>
                    </div>
                    <div class="mt-5 flex justify-end">
                        <DialogClose as-child>
                            <button type="button" class="rounded-[var(--radius-fb-input)] border border-fb-border px-4 py-2 text-sm fb-touch-target">
                                Done
                            </button>
                        </DialogClose>
                    </div>
                </DialogContent>
            </DialogPortal>
        </DialogRoot>

        <DialogRoot v-model:open="disableDialogOpen">
            <DialogPortal>
                <DialogOverlay class="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px]" />
                <DialogContent
                    class="fixed start-1/2 top-1/2 z-50 w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-fb-foreground shadow-xl focus:outline-none rtl:translate-x-1/2"
                >
                    <DialogTitle class="text-base font-semibold">Disable endpoint</DialogTitle>
                    <DialogDescription class="mt-1 text-sm text-fb-muted">
                        Future deliveries to this endpoint will be paused until it is re-enabled.
                    </DialogDescription>
                    <div class="mt-5 flex justify-end gap-2">
                        <DialogClose as-child>
                            <button type="button" class="rounded-[var(--radius-fb-input)] border border-fb-border px-3.5 py-2 text-sm fb-touch-target">
                                Cancel
                            </button>
                        </DialogClose>
                        <button
                            type="button"
                            class="rounded-[var(--radius-fb-input)] bg-fb-danger px-3.5 py-2 text-sm font-medium text-fb-danger-foreground fb-touch-target"
                            @click="confirmDisable"
                        >
                            Disable endpoint
                        </button>
                    </div>
                </DialogContent>
            </DialogPortal>
        </DialogRoot>
    </section>
</template>

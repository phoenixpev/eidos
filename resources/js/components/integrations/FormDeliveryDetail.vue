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
import { computed, shallowRef, useId } from 'vue';
import type { AttemptRecord, DeliveryDetail } from '../../types/integrations';

const props = withDefaults(
    defineProps<{
        delivery: DeliveryDetail | null;
        attempts?: AttemptRecord[];
        canReplay?: boolean;
        acting?: boolean;
    }>(),
    {
        attempts: () => [],
        canReplay: false,
        acting: false,
    },
);

const emit = defineEmits<{
    replay: [id: string, mode: 'original' | 'latest'];
    cancel: [id: string];
    close: [];
}>();

const idBase = useId();
const replayDialogOpen = shallowRef(false);
const replayMode = shallowRef<'original' | 'latest'>('original');

const formattedBody = computed<string>(() => {
    const raw = props.delivery?.requestBody;
    if (raw === null || raw === undefined) {
        return 'No request body recorded.';
    }
    try {
        return JSON.stringify(raw, null, 2);
    } catch {
        return String(raw);
    }
});

const formattedHeaders = computed<string>(() => {
    const raw = props.delivery?.requestHeaders;
    if (!raw || Object.keys(raw).length === 0) {
        return '—';
    }
    return JSON.stringify(raw, null, 2);
});

const canCancel = computed<boolean>(() => {
    const status = props.delivery?.status;
    return status === 'pending' || status === 'retrying';
});

function confirmReplay(): void {
    if (!props.delivery) {
        return;
    }
    replayDialogOpen.value = false;
    emit('replay', props.delivery.id, replayMode.value);
}
</script>

<template>
    <section
        v-if="props.delivery"
        data-slot="delivery-detail"
        class="space-y-5 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-5 text-fb-foreground"
        aria-label="Delivery details"
    >
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="space-y-1">
                <h2 class="text-base font-semibold">
                    {{ props.delivery.endpointKey }}
                    <span class="ms-2 text-xs font-normal text-fb-muted">({{ props.delivery.driver }})</span>
                </h2>
                <p class="text-xs text-fb-muted">
                    {{ props.delivery.requestMethod }} {{ props.delivery.requestTarget }}
                    · Status: {{ props.delivery.status }}
                    · Triggered by: {{ props.delivery.triggeredBy }}
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <button
                    v-if="props.canReplay"
                    type="button"
                    :disabled="props.acting"
                    class="rounded-[var(--radius-fb-input)] bg-fb-primary px-3 py-1.5 text-xs font-medium text-fb-primary-foreground fb-touch-target hover:opacity-90 disabled:opacity-50"
                    @click="replayDialogOpen = true"
                >
                    Replay
                </button>
                <button
                    v-if="canCancel && props.canReplay"
                    type="button"
                    :disabled="props.acting"
                    class="rounded-[var(--radius-fb-input)] border border-fb-danger px-3 py-1.5 text-xs font-medium text-fb-danger fb-touch-target hover:bg-fb-danger/10 disabled:opacity-50"
                    @click="emit('cancel', props.delivery.id)"
                >
                    Cancel
                </button>
                <button
                    type="button"
                    class="rounded-[var(--radius-fb-input)] border border-fb-border px-3 py-1.5 text-xs font-medium fb-touch-target hover:bg-fb-surface-muted"
                    @click="emit('close')"
                >
                    Close
                </button>
            </div>
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
            <div class="space-y-1.5">
                <h3 class="text-xs font-semibold uppercase tracking-wide text-fb-muted">
                    Request headers
                </h3>
                <pre
                    tabindex="0"
                    class="max-h-56 overflow-auto rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted p-3 font-mono text-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                >{{ formattedHeaders }}</pre>
            </div>
            <div class="space-y-1.5">
                <h3 class="text-xs font-semibold uppercase tracking-wide text-fb-muted">
                    Request body
                </h3>
                <pre
                    tabindex="0"
                    class="max-h-56 overflow-auto rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted p-3 font-mono text-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                >{{ formattedBody }}</pre>
            </div>
        </div>

        <div class="space-y-2">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-fb-muted">
                Attempts ({{ props.attempts.length }})
            </h3>
            <p v-if="props.attempts.length === 0" class="text-sm text-fb-muted">
                No delivery attempts recorded yet.
            </p>
            <ol v-else class="space-y-2">
                <li
                    v-for="attempt in props.attempts"
                    :key="attempt.attemptNumber"
                    class="space-y-1.5 rounded-[var(--radius-fb-input)] border border-fb-border-subtle p-3 text-xs"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="font-semibold">
                            Attempt {{ attempt.attemptNumber }} — {{ attempt.outcome }}
                        </span>
                        <span class="text-fb-muted tabular-nums">
                            HTTP {{ attempt.httpStatus ?? '—' }} · {{ attempt.durationMs }} ms ·
                            <time :datetime="attempt.startedAt">{{ attempt.startedAt }}</time>
                        </span>
                    </div>
                    <p v-if="attempt.errorMessage" class="text-fb-danger">
                        {{ attempt.errorMessage }}
                    </p>
                    <pre
                        v-if="attempt.responseExcerpt"
                        tabindex="0"
                        class="max-h-32 overflow-auto rounded bg-fb-surface-muted p-2 font-mono text-[11px] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    >{{ attempt.responseExcerpt }}</pre>
                </li>
            </ol>
        </div>

        <DialogRoot v-model:open="replayDialogOpen">
            <DialogPortal>
                <DialogOverlay class="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px]" />
                <DialogContent
                    class="fixed start-1/2 top-1/2 z-50 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-fb-foreground shadow-xl focus:outline-none rtl:translate-x-1/2"
                >
                    <DialogTitle class="text-base font-semibold">Replay delivery</DialogTitle>
                    <DialogDescription class="mt-1 text-sm text-fb-muted">
                        Choose which payload snapshot to re-send.
                    </DialogDescription>
                    <form class="mt-4 space-y-4" @submit.prevent="confirmReplay">
                        <fieldset class="space-y-2">
                            <legend class="text-sm font-medium">Replay mode</legend>
                            <label :for="`${idBase}-orig`" class="flex items-start gap-2 text-sm fb-touch-target">
                                <input :id="`${idBase}-orig`" v-model="replayMode" type="radio" value="original" class="mt-1 size-4" />
                                <span>Original payload snapshot</span>
                            </label>
                            <label :for="`${idBase}-latest`" class="flex items-start gap-2 text-sm fb-touch-target">
                                <input :id="`${idBase}-latest`" v-model="replayMode" type="radio" value="latest" class="mt-1 size-4" />
                                <span>Rebuild using latest submission & mapping</span>
                            </label>
                        </fieldset>
                        <div class="flex justify-end gap-2">
                            <DialogClose as-child>
                                <button type="button" class="rounded-[var(--radius-fb-input)] border border-fb-border px-3.5 py-2 text-sm fb-touch-target">
                                    Cancel
                                </button>
                            </DialogClose>
                            <button
                                type="submit"
                                class="rounded-[var(--radius-fb-input)] bg-fb-primary px-3.5 py-2 text-sm font-medium text-fb-primary-foreground fb-touch-target"
                            >
                                Confirm replay
                            </button>
                        </div>
                    </form>
                </DialogContent>
            </DialogPortal>
        </DialogRoot>
    </section>
</template>

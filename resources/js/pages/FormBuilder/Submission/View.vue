<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import {
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogRoot,
    DialogTitle,
} from 'reka-ui';
import { computed, shallowRef } from 'vue';
import FormRenderer from '../../../components/core/FormRenderer.vue';
import FormHistoricalNotice from '../../../components/submissions/FormHistoricalNotice.vue';
import FormSubmissionDocuments from '../../../components/submissions/FormSubmissionDocuments.vue';
import FormSubmissionStatusBadge from '../../../components/submissions/FormSubmissionStatusBadge.vue';
import FormValueDisplay from '../../../components/submissions/FormValueDisplay.vue';
import { FormHttpError, formFetch } from '../../../engine/http';
import { sanitizeSameOriginUrl } from '../../../engine/urlSafety';
import type { SubmissionViewPageProps } from '../../../types/submissions';

const props = defineProps<SubmissionViewPageProps>();

const withdrawing = shallowRef(false);
const withdrawDialogOpen = shallowRef(false);
const error = shallowRef<string | null>(null);

const safeEditUrl = computed<string | null>(() =>
    props.editUrl ? sanitizeSameOriginUrl(props.editUrl) : null,
);

const removedSet = computed<Set<string>>(
    () => new Set(props.form.historical?.removedFields ?? []),
);

const displayEntries = computed<Array<{ path: string; label: string; value: unknown; removed: boolean }>>(() => {
    const out: Array<{ path: string; label: string; value: unknown; removed: boolean }> = [];
    const seen = new Set<string>();
    for (const node of props.form.nodes ?? []) {
        const path = typeof node.path === 'string'
            ? node.path
            : typeof node.name === 'string'
              ? node.name
              : '';
        if (!path || seen.has(path)) {
            continue;
        }
        seen.add(path);
        const label = typeof node.label === 'string' && node.label.length > 0 ? node.label : path;
        out.push({
            path,
            label,
            value: props.form.values[path],
            removed: removedSet.value.has(path),
        });
    }
    for (const [key, value] of Object.entries(props.form.values ?? {})) {
        if (!seen.has(key)) {
            out.push({
                path: key,
                label: key,
                value,
                removed: removedSet.value.has(key),
            });
        }
    }
    return out;
});

async function handleWithdraw(): Promise<void> {
    if (!props.withdrawUrl || withdrawing.value) {
        return;
    }
    const safeUrl = sanitizeSameOriginUrl(props.withdrawUrl);
    if (!safeUrl) {
        error.value = 'Withdraw URL is unavailable.';
        return;
    }
    withdrawing.value = true;
    error.value = null;
    try {
        await formFetch(safeUrl, {
            method: 'POST',
            contextToken: props.contextToken ?? null,
            body: {
                lockVersion: props.submission.lockVersion,
            },
        });
        router.reload();
        withdrawDialogOpen.value = false;
    } catch (cause) {
        error.value = cause instanceof FormHttpError ? cause.message : 'Unable to withdraw submission.';
    } finally {
        withdrawing.value = false;
    }
}
</script>

<template>
    <Head :title="`Submission ${props.submission.reference}`" />

    <main class="mx-auto max-w-3xl space-y-5 p-6 text-fb-foreground">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div class="space-y-1">
                <h1 class="font-mono text-2xl font-semibold tabular-nums">
                    {{ props.submission.reference }}
                </h1>
                <FormSubmissionStatusBadge :status="props.submission.status" />
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <a
                    v-if="safeEditUrl"
                    :href="safeEditUrl"
                    class="rounded-[var(--radius-fb-input)] bg-fb-primary px-4 py-2 text-sm font-medium text-fb-primary-foreground fb-touch-target hover:opacity-90"
                >
                    Edit
                </a>
                <button
                    v-if="props.withdrawUrl"
                    type="button"
                    :disabled="withdrawing"
                    class="rounded-[var(--radius-fb-input)] border border-fb-danger px-4 py-2 text-sm font-medium text-fb-danger fb-touch-target hover:bg-fb-danger/10 disabled:opacity-50"
                    @click="withdrawDialogOpen = true"
                >
                    {{ withdrawing ? 'Withdrawing…' : 'Withdraw' }}
                </button>
            </div>
        </header>

        <div
            v-if="error"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 p-3.5 text-sm text-fb-danger"
        >
            {{ error }}
        </div>

        <FormHistoricalNotice
            v-if="props.form.historical"
            :historical="props.form.historical"
        />

        <FormRenderer v-if="props.schema" :schema="props.schema" />

        <dl v-else class="grid gap-3">
            <FormValueDisplay
                v-for="entry in displayEntries"
                :key="entry.path"
                :path="entry.path"
                :label="entry.label"
                :value="entry.value"
                :removed="entry.removed"
            />
        </dl>

        <FormSubmissionDocuments
            v-if="props.documents && props.documents.length > 0"
            :documents="props.documents"
            read-only
        />

        <DialogRoot
            :open="withdrawDialogOpen"
            @update:open="(v) => { if (!v && withdrawing) return; withdrawDialogOpen = v; }"
        >
            <DialogPortal>
                <DialogOverlay class="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px]" />
                <DialogContent
                    class="fixed start-1/2 top-1/2 z-50 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-start text-fb-foreground shadow-xl focus:outline-none rtl:translate-x-1/2"
                    @escape-key-down="(event) => { if (withdrawing) event.preventDefault(); }"
                    @pointer-down-outside="(event) => { if (withdrawing) event.preventDefault(); }"
                >
                    <DialogTitle class="text-base font-semibold text-fb-foreground">
                        Withdraw submission?
                    </DialogTitle>
                    <DialogDescription class="mt-1.5 text-sm text-fb-muted">
                        Withdrawing "{{ props.submission.reference }}" cancels review of this submission. This action cannot be undone.
                    </DialogDescription>
                    <div class="mt-5 flex justify-end gap-2">
                        <DialogClose as-child>
                            <button
                                type="button"
                                :disabled="withdrawing"
                                class="rounded-[var(--radius-fb-input)] border border-fb-border px-3.5 py-2 text-sm font-medium fb-touch-target hover:bg-fb-surface-muted disabled:opacity-50"
                            >
                                Cancel
                            </button>
                        </DialogClose>
                        <button
                            type="button"
                            :disabled="withdrawing"
                            class="rounded-[var(--radius-fb-input)] bg-fb-danger px-3.5 py-2 text-sm font-medium text-fb-danger-foreground fb-touch-target hover:opacity-90 disabled:opacity-50"
                            @click="handleWithdraw"
                        >
                            {{ withdrawing ? 'Withdrawing…' : 'Withdraw submission' }}
                        </button>
                    </div>
                </DialogContent>
            </DialogPortal>
        </DialogRoot>
    </main>
</template>

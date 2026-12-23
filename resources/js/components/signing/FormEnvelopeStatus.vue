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
import { shallowRef, useId } from 'vue';
import { FormHttpError, formFetch } from '../../engine/http';
import { sanitizeSameOriginUrl } from '../../engine/urlSafety';
import type { EnvelopeSignerSummary, EnvelopeSummary } from '../../types/signing';

const props = withDefaults(
    defineProps<{
        envelopes: EnvelopeSummary[];
        loading?: boolean;
        baseUrl?: string;
    }>(),
    {
        loading: false,
        baseUrl: undefined,
    },
);

const emit = defineEmits<{
    updated: [envelope: EnvelopeSummary];
    refresh: [];
}>();

const idBase = useId();
const acting = shallowRef(false);
const error = shallowRef<string | null>(null);
const announcement = shallowRef('');

const voidDialogOpen = shallowRef(false);
const voidTarget = shallowRef<EnvelopeSummary | null>(null);
const voidReason = shallowRef('');

const reassignDialogOpen = shallowRef(false);
const reassignTarget = shallowRef<{ envelope: EnvelopeSummary; signer: EnvelopeSignerSummary } | null>(null);
const reassignName = shallowRef('');
const reassignEmail = shallowRef('');

function safeHref(url: string | null): string | null {
    return url ? sanitizeSameOriginUrl(url) : null;
}

function envelopeUrl(envelopeId: string, suffix: string): string | null {
    if (!props.baseUrl) {
        return null;
    }
    return sanitizeSameOriginUrl(
        `${props.baseUrl.replace(/\/+$/, '')}/${encodeURIComponent(envelopeId)}${suffix}`,
    );
}

function openVoid(envelope: EnvelopeSummary): void {
    voidTarget.value = envelope;
    voidReason.value = '';
    error.value = null;
    voidDialogOpen.value = true;
}

async function confirmVoid(): Promise<void> {
    if (!voidTarget.value || voidReason.value.trim().length === 0) {
        error.value = 'A void reason is required.';
        return;
    }
    const url = envelopeUrl(voidTarget.value.id, '/void');
    if (!url) {
        error.value = 'Envelope action URL is not configured.';
        return;
    }
    acting.value = true;
    error.value = null;
    try {
        const res = await formFetch<{ envelope?: EnvelopeSummary }>(url, {
            method: 'POST',
            body: { reason: voidReason.value.trim() },
        });
        voidDialogOpen.value = false;
        announcement.value = 'Signing envelope voided.';
        if (res?.envelope) {
            emit('updated', res.envelope);
        } else {
            emit('refresh');
        }
    } catch (cause) {
        error.value = cause instanceof FormHttpError ? cause.message : 'Unable to void envelope.';
    } finally {
        acting.value = false;
    }
}

async function handleResend(envelope: EnvelopeSummary, signer: EnvelopeSignerSummary): Promise<void> {
    const url = envelopeUrl(envelope.id, `/signers/${encodeURIComponent(signer.id)}/resend`);
    if (!url) {
        error.value = 'Envelope action URL is not configured.';
        return;
    }
    acting.value = true;
    error.value = null;
    try {
        await formFetch(url, { method: 'POST' });
        announcement.value = `Signing link resent to ${signer.label}.`;
        emit('refresh');
    } catch (cause) {
        error.value = cause instanceof FormHttpError ? cause.message : 'Unable to resend link.';
    } finally {
        acting.value = false;
    }
}

function openReassign(envelope: EnvelopeSummary, signer: EnvelopeSignerSummary): void {
    reassignTarget.value = { envelope, signer };
    reassignName.value = '';
    reassignEmail.value = '';
    error.value = null;
    reassignDialogOpen.value = true;
}

async function confirmReassign(): Promise<void> {
    if (!reassignTarget.value) {
        return;
    }
    if (reassignName.value.trim().length === 0 || reassignEmail.value.trim().length === 0) {
        error.value = 'Name and email are required to reassign.';
        return;
    }
    const { envelope, signer } = reassignTarget.value;
    const url = envelopeUrl(envelope.id, `/signers/${encodeURIComponent(signer.id)}/reassign`);
    if (!url) {
        error.value = 'Envelope action URL is not configured.';
        return;
    }
    acting.value = true;
    error.value = null;
    try {
        const res = await formFetch<{ envelope?: EnvelopeSummary }>(url, {
            method: 'POST',
            body: {
                name: reassignName.value.trim(),
                email: reassignEmail.value.trim(),
            },
        });
        reassignDialogOpen.value = false;
        announcement.value = `Signer reassigned for ${signer.label}.`;
        if (res?.envelope) {
            emit('updated', res.envelope);
        } else {
            emit('refresh');
        }
    } catch (cause) {
        error.value = cause instanceof FormHttpError ? cause.message : 'Unable to reassign signer.';
    } finally {
        acting.value = false;
    }
}
</script>

<template>
    <section
        data-slot="envelope-status"
        class="space-y-4 rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-4"
        aria-label="Signing envelopes"
    >
        <div class="flex items-center justify-between gap-2">
            <h2 class="text-sm font-semibold text-fb-foreground">Signing</h2>
            <span role="status" aria-live="polite" class="sr-only">
                {{ announcement }}
            </span>
        </div>

        <div
            v-if="error"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3 py-2 text-xs text-fb-danger"
        >
            {{ error }}
        </div>

        <div v-if="props.loading" class="space-y-2" aria-hidden="true">
            <div class="h-4 w-2/3 rounded bg-fb-surface-muted motion-safe:animate-pulse" />
            <div class="h-10 w-full rounded bg-fb-surface-muted motion-safe:animate-pulse" />
        </div>

        <p v-else-if="props.envelopes.length === 0" class="text-sm text-fb-muted">
            No signing envelopes for this submission.
        </p>

        <div
            v-for="envelope in props.envelopes"
            :key="envelope.id"
            class="space-y-3 rounded-[var(--radius-fb-input)] border border-fb-border-subtle p-3.5"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 class="text-sm font-semibold text-fb-foreground">
                        {{ envelope.label }}
                    </h3>
                    <p class="text-xs text-fb-muted">
                        Status: {{ envelope.status }} · Expires
                        <time :datetime="envelope.expiresAt">{{ envelope.expiresAt }}</time>
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <a
                        v-if="safeHref(envelope.finalDocumentUrl)"
                        :href="safeHref(envelope.finalDocumentUrl)!"
                        class="rounded-[var(--radius-fb-input)] border border-fb-border px-2.5 py-1 text-xs font-medium fb-touch-target hover:bg-fb-surface-muted"
                    >
                        Signed PDF
                    </a>
                    <a
                        v-if="safeHref(envelope.certificateUrl)"
                        :href="safeHref(envelope.certificateUrl)!"
                        class="rounded-[var(--radius-fb-input)] border border-fb-border px-2.5 py-1 text-xs font-medium fb-touch-target hover:bg-fb-surface-muted"
                    >
                        Certificate
                    </a>
                    <button
                        v-if="envelope.can.void && props.baseUrl"
                        type="button"
                        :disabled="acting"
                        class="rounded-[var(--radius-fb-input)] border border-fb-danger px-2.5 py-1 text-xs font-medium text-fb-danger fb-touch-target hover:bg-fb-danger/10 disabled:opacity-50"
                        @click="openVoid(envelope)"
                    >
                        Void
                    </button>
                </div>
            </div>

            <ol class="space-y-2">
                <li
                    v-for="signer in envelope.signers"
                    :key="signer.id"
                    class="flex flex-wrap items-center justify-between gap-2 rounded-[var(--radius-fb-input)] bg-fb-surface-muted/50 px-3 py-2 text-xs"
                >
                    <div class="min-w-0 flex-1">
                        <p class="font-medium text-fb-foreground">
                            {{ signer.order }}. {{ signer.label }}
                            <span class="font-normal text-fb-muted">({{ signer.recipient }})</span>
                        </p>
                        <p class="text-fb-muted">
                            Status: {{ signer.status }}
                            <template v-if="signer.signedAt">
                                · Signed <time :datetime="signer.signedAt">{{ signer.signedAt }}</time>
                            </template>
                        </p>
                    </div>
                    <div
                        v-if="props.baseUrl && signer.status !== 'signed' && signer.status !== 'declined'"
                        class="flex items-center gap-1.5"
                    >
                        <button
                            v-if="envelope.can.resend"
                            type="button"
                            :disabled="acting"
                            class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1 font-medium fb-touch-target hover:bg-fb-surface-muted disabled:opacity-50"
                            @click="handleResend(envelope, signer)"
                        >
                            Resend
                        </button>
                        <button
                            v-if="envelope.can.reassign"
                            type="button"
                            :disabled="acting"
                            class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1 font-medium fb-touch-target hover:bg-fb-surface-muted disabled:opacity-50"
                            @click="openReassign(envelope, signer)"
                        >
                            Reassign
                        </button>
                    </div>
                </li>
            </ol>
        </div>

        <DialogRoot v-model:open="voidDialogOpen">
            <DialogPortal>
                <DialogOverlay class="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px]" />
                <DialogContent
                    class="fixed start-1/2 top-1/2 z-50 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-fb-foreground shadow-xl focus:outline-none rtl:translate-x-1/2"
                >
                    <DialogTitle class="text-base font-semibold">Void signing envelope</DialogTitle>
                    <DialogDescription class="mt-1 text-sm text-fb-muted">
                        Pending signing links for "{{ voidTarget?.label }}" will stop working immediately.
                    </DialogDescription>
                    <form class="mt-4 space-y-4" @submit.prevent="confirmVoid">
                        <div class="space-y-1.5">
                            <label :for="`${idBase}-void-reason`" class="block text-sm font-medium">
                                Reason (required)
                            </label>
                            <textarea
                                :id="`${idBase}-void-reason`"
                                v-model="voidReason"
                                rows="3"
                                required
                                class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm"
                            />
                        </div>
                        <div class="flex justify-end gap-2">
                            <DialogClose as-child>
                                <button type="button" class="rounded-[var(--radius-fb-input)] border border-fb-border px-3.5 py-2 text-sm fb-touch-target">
                                    Cancel
                                </button>
                            </DialogClose>
                            <button
                                type="submit"
                                :disabled="acting"
                                class="rounded-[var(--radius-fb-input)] bg-fb-danger px-3.5 py-2 text-sm font-medium text-fb-danger-foreground fb-touch-target disabled:opacity-50"
                            >
                                Void envelope
                            </button>
                        </div>
                    </form>
                </DialogContent>
            </DialogPortal>
        </DialogRoot>

        <DialogRoot v-model:open="reassignDialogOpen">
            <DialogPortal>
                <DialogOverlay class="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px]" />
                <DialogContent
                    class="fixed start-1/2 top-1/2 z-50 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-fb-foreground shadow-xl focus:outline-none rtl:translate-x-1/2"
                >
                    <DialogTitle class="text-base font-semibold">Reassign signer</DialogTitle>
                    <DialogDescription class="mt-1 text-sm text-fb-muted">
                        Replace the recipient for "{{ reassignTarget?.signer.label }}". The previous link will be revoked.
                    </DialogDescription>
                    <form class="mt-4 space-y-4" @submit.prevent="confirmReassign">
                        <div class="space-y-1.5">
                            <label :for="`${idBase}-reassign-name`" class="block text-sm font-medium">Name</label>
                            <input
                                :id="`${idBase}-reassign-name`"
                                v-model="reassignName"
                                type="text"
                                required
                                class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm"
                            />
                        </div>
                        <div class="space-y-1.5">
                            <label :for="`${idBase}-reassign-email`" class="block text-sm font-medium">Email</label>
                            <input
                                :id="`${idBase}-reassign-email`"
                                v-model="reassignEmail"
                                type="email"
                                required
                                class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm"
                            />
                        </div>
                        <div class="flex justify-end gap-2">
                            <DialogClose as-child>
                                <button type="button" class="rounded-[var(--radius-fb-input)] border border-fb-border px-3.5 py-2 text-sm fb-touch-target">
                                    Cancel
                                </button>
                            </DialogClose>
                            <button
                                type="submit"
                                :disabled="acting"
                                class="rounded-[var(--radius-fb-input)] bg-fb-primary px-3.5 py-2 text-sm font-medium text-fb-primary-foreground fb-touch-target disabled:opacity-50"
                            >
                                Reassign signer
                            </button>
                        </div>
                    </form>
                </DialogContent>
            </DialogPortal>
        </DialogRoot>
    </section>
</template>

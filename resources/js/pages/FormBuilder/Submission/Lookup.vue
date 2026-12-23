<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { shallowRef, useId } from 'vue';
import { FormHttpError, formFetch } from '../../../engine/http';
import { sanitizeSameOriginUrl } from '../../../engine/urlSafety';
import type { SubmissionLookupPageProps } from '../../../types/submissions';

const props = defineProps<SubmissionLookupPageProps>();

const idBase = useId();
const referenceId = `${idBase}-reference`;
const emailId = `${idBase}-email`;
const errorId = `${idBase}-error`;

const reference = shallowRef('');
const email = shallowRef('');
const submitting = shallowRef(false);
const submittedMessage = shallowRef<string | null>(null);
const error = shallowRef<string | null>(null);

function resolveEndpoint(): string | null {
    if (props.endpoint) {
        return sanitizeSameOriginUrl(props.endpoint);
    }
    if (typeof window !== 'undefined' && window.location) {
        return sanitizeSameOriginUrl(window.location.pathname);
    }
    return sanitizeSameOriginUrl(`/_form-builder/${encodeURIComponent(props.formKey)}/submissions/lookup`);
}

async function handleSubmit(): Promise<void> {
    if (submitting.value) {
        return;
    }
    const trimmedRef = reference.value.trim();
    const trimmedEmail = email.value.trim();
    if (!trimmedRef || !trimmedEmail) {
        error.value = 'Please enter both your reference code and email address.';
        return;
    }

    const url = resolveEndpoint();
    if (!url) {
        error.value = 'Lookup endpoint is unavailable.';
        return;
    }

    submitting.value = true;
    error.value = null;

    try {
        const res = await formFetch<{ message?: string }>(url, {
            method: 'POST',
            contextToken: props.contextToken,
            body: {
                contextToken: props.contextToken,
                reference: trimmedRef,
                email: trimmedEmail,
            },
        });
        submittedMessage.value =
            res?.message ?? "If the details match a submission, we've emailed a link.";
    } catch (cause) {
        error.value =
            cause instanceof FormHttpError
                ? cause.message
                : 'Unable to submit lookup request.';
    } finally {
        submitting.value = false;
    }
}
</script>

<template>
    <Head title="Find your submission" />

    <main class="mx-auto max-w-md space-y-5 p-6 text-fb-foreground">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold">Find your submission</h1>
            <p class="text-sm text-fb-muted">
                Enter your reference number and email address to receive an access link.
            </p>
        </header>

        <div
            v-if="submittedMessage"
            role="status"
            aria-live="polite"
            class="rounded-[var(--radius-fb-card)] border border-fb-success/40 bg-fb-success/10 p-5 text-sm text-fb-foreground"
        >
            {{ submittedMessage }}
        </div>

        <form
            v-else
            class="space-y-4 rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-5 shadow-xs"
            novalidate
            @submit.prevent="handleSubmit"
        >
            <div
                v-if="error"
                :id="errorId"
                role="alert"
                class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3 py-2 text-sm text-fb-danger"
            >
                {{ error }}
            </div>

            <div class="space-y-1.5">
                <label :for="referenceId" class="block text-sm font-medium">
                    Reference number
                </label>
                <input
                    :id="referenceId"
                    v-model="reference"
                    type="text"
                    autocomplete="off"
                    inputmode="text"
                    spellcheck="false"
                    required
                    :aria-invalid="error ? 'true' : undefined"
                    :aria-describedby="error ? errorId : undefined"
                    class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 font-mono text-sm uppercase focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                />
            </div>

            <div class="space-y-1.5">
                <label :for="emailId" class="block text-sm font-medium">
                    Email address
                </label>
                <input
                    :id="emailId"
                    v-model="email"
                    type="email"
                    autocomplete="email"
                    required
                    :aria-invalid="error ? 'true' : undefined"
                    :aria-describedby="error ? errorId : undefined"
                    class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                />
            </div>

            <button
                type="submit"
                :disabled="submitting"
                class="w-full rounded-[var(--radius-fb-input)] bg-fb-primary px-4 py-2 text-sm font-medium text-fb-primary-foreground fb-touch-target hover:opacity-90 disabled:opacity-50"
            >
                {{ submitting ? 'Sending…' : 'Email access link' }}
            </button>
        </form>
    </main>
</template>

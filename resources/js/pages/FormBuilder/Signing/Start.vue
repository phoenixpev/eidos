<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { shallowRef } from 'vue';
import { sanitizeSameOriginUrl } from '../../../engine/urlSafety';
import type { SigningStartPageProps } from '../../../types/signing';

const props = defineProps<SigningStartPageProps>();

const opening = shallowRef(false);

function handleContinue(): void {
    if (opening.value) {
        return;
    }
    const rawTarget =
        props.actionUrl ??
        (typeof window !== 'undefined' && window.location ? window.location.pathname : '');
    const safeTarget = sanitizeSameOriginUrl(rawTarget);
    if (!safeTarget) {
        return;
    }
    opening.value = true;
    router.post(
        safeTarget,
        {},
        {
            onFinish: () => {
                opening.value = false;
            },
        },
    );
}
</script>

<template>
    <Head :title="`Review and sign: ${props.envelopeLabel}`" />

    <main class="mx-auto max-w-md space-y-5 p-6 text-fb-foreground">
        <section class="space-y-4 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 shadow-xs">
            <h1 class="text-xl font-semibold">{{ props.envelopeLabel }}</h1>
            <p class="text-sm text-fb-muted">
                <strong class="font-medium text-fb-foreground">{{ props.senderLabel }}</strong>
                has requested your signature. Click below to open the document securely.
            </p>
            <button
                type="button"
                :disabled="opening"
                class="w-full rounded-[var(--radius-fb-input)] bg-fb-primary px-4 py-2.5 text-sm font-medium text-fb-primary-foreground fb-touch-target hover:opacity-90 disabled:opacity-50"
                @click="handleContinue"
            >
                {{ opening ? 'Opening…' : 'Review & sign' }}
            </button>
        </section>
    </main>
</template>

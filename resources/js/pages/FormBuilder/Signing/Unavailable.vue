<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { SigningUnavailablePageProps } from '../../../types/signing';

const props = defineProps<SigningUnavailablePageProps>();

const copy = computed<{ title: string; body: string }>(() => {
    switch (props.reason) {
        case 'expired':
            return {
                title: 'This signing link has expired',
                body: 'Please contact the sender if you need a new signing link.',
            };
        case 'signed':
            return {
                title: 'Already signed',
                body: 'You have already completed your signature for this document.',
            };
        case 'voided':
            return {
                title: 'Request withdrawn',
                body: 'The sender has cancelled this signing request.',
            };
        case 'declined':
            return {
                title: 'Signing declined',
                body: 'This signing request is no longer active because it was declined.',
            };
        case 'not_your_turn':
            return {
                title: 'Not yet ready for your signature',
                body: 'Another signer needs to finish first. We will email you when it is your turn.',
            };
        default:
            return {
                title: 'Signing link unavailable',
                body: 'This link is invalid or is no longer active.',
            };
    }
});
</script>

<template>
    <Head :title="copy.title" />

    <main class="mx-auto max-w-md p-6 text-fb-foreground">
        <section
            role="status"
            class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-center shadow-xs"
        >
            <h1 class="text-xl font-semibold text-fb-foreground">{{ copy.title }}</h1>
            <p class="text-sm text-fb-muted">{{ copy.body }}</p>
        </section>
    </main>
</template>

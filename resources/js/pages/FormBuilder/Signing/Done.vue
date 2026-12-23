<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import type { SigningDonePageProps } from '../../../types/signing';

const props = defineProps<SigningDonePageProps>();
</script>

<template>
    <Head title="Document signed" />

    <main class="mx-auto max-w-md p-6 text-fb-foreground">
        <section
            role="status"
            class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-success/40 bg-fb-surface p-6 text-center shadow-xs"
        >
            <h1 class="text-xl font-semibold text-fb-foreground">Thank you for signing</h1>
            <p class="text-sm text-fb-muted">
                Your signature for <span class="font-medium text-fb-foreground">{{ props.envelopeKey }}</span>
                has been recorded.
            </p>
        </section>
    </main>
</template>

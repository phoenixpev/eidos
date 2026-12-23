<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import type { SigningDeclinedPageProps } from '../../../types/signing';

const props = defineProps<SigningDeclinedPageProps>();
</script>

<template>
    <Head title="Signing declined" />

    <main class="mx-auto max-w-md p-6 text-fb-foreground">
        <section
            role="status"
            class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-center shadow-xs"
        >
            <h1 class="text-xl font-semibold text-fb-foreground">Signing declined</h1>
            <p class="text-sm text-fb-muted">
                You declined to sign <span class="font-medium text-fb-foreground">{{ props.envelopeKey }}</span>.
                The sender has been notified.
            </p>
        </section>
    </main>
</template>

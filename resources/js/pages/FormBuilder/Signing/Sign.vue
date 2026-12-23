<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import FormRenderer from '../../../components/core/FormRenderer.vue';
import FormSigningPanel from '../../../components/signing/FormSigningPanel.vue';
import { sanitizeSameOriginUrl } from '../../../engine/urlSafety';
import type { FormSchema } from '../../../types/schema';
import type { SigningSessionProps } from '../../../types/signing';

const props = defineProps<{
    signing: SigningSessionProps;
}>();

const safeDocumentUrl = computed<string | null>(() =>
    props.signing.documentUrl ? sanitizeSameOriginUrl(props.signing.documentUrl) : null,
);

const submissionViewSchema = computed<FormSchema | null>(() => {
    const candidate = props.signing.submissionView;
    if (
        candidate &&
        typeof candidate === 'object' &&
        'id' in candidate &&
        'schema' in candidate &&
        Array.isArray((candidate as FormSchema).schema)
    ) {
        return candidate as FormSchema;
    }
    return null;
});

function handleCompleted(): void {
    router.reload();
}
</script>

<template>
    <Head :title="`Sign: ${props.signing.envelope.label}`" />

    <main class="mx-auto max-w-5xl space-y-6 p-6 text-fb-foreground">
        <header class="space-y-1">
            <h1 class="text-2xl font-semibold">{{ props.signing.envelope.label }}</h1>
            <p class="text-sm text-fb-muted">
                Signing as <strong class="font-medium text-fb-foreground">{{ props.signing.signer.label }}</strong>
                <span v-if="props.signing.signer.name"> ({{ props.signing.signer.name }})</span>
                · Expires <time :datetime="props.signing.envelope.expiresAt">{{ props.signing.envelope.expiresAt }}</time>
            </p>
        </header>

        <section
            v-if="safeDocumentUrl"
            aria-label="Document preview"
            class="space-y-2"
        >
            <div class="flex items-center justify-between gap-2">
                <h2 class="text-sm font-semibold">Document</h2>
                <a
                    :href="safeDocumentUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="text-xs font-medium text-fb-primary underline underline-offset-4 fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                >
                    Download PDF
                </a>
            </div>
            <iframe
                :src="safeDocumentUrl"
                title="Document to sign"
                class="h-[32rem] w-full rounded-[var(--radius-fb-card)] border border-fb-border bg-white"
            />
        </section>

        <section
            v-else-if="submissionViewSchema"
            aria-label="Submission details"
            class="rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-5"
        >
            <FormRenderer :schema="submissionViewSchema" />
        </section>

        <FormSigningPanel
            :signing="props.signing"
            :sign-url="props.signing.signUrl ?? undefined"
            :decline-url="props.signing.declineUrl ?? undefined"
            @signed="handleCompleted"
            @declined="handleCompleted"
        />
    </main>
</template>

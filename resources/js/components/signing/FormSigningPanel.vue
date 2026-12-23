<script setup lang="ts">
import { computed, shallowRef, useId } from 'vue';
import { useSigningSession } from '../../composables/useSigningSession';
import type { FormSchema } from '../../types/schema';
import type { SigningSessionProps } from '../../types/signing';
import FormRenderer from '../core/FormRenderer.vue';
import FormDeclineDialog from './FormDeclineDialog.vue';

const props = defineProps<{
    signing: SigningSessionProps;
    signUrl?: string;
    declineUrl?: string;
}>();

const emit = defineEmits<{
    signed: [];
    declined: [];
}>();

const idBase = useId();
const consentId = `${idBase}-consent`;
const signerNameId = `${idBase}-signer-name`;
const consentErrorId = `${idBase}-consent-error`;

const consentChecked = shallowRef(false);
const consentError = shallowRef<string | null>(null);
const declineOpen = shallowRef(false);
const typedSignature = shallowRef(props.signing.signer.name || '');

const session = useSigningSession(() => props.signing, {
    signUrl: props.signUrl,
    declineUrl: props.declineUrl,
    onSigned: () => emit('signed'),
    onDeclined: () => {
        declineOpen.value = false;
        emit('declined');
    },
});

const fullSignerSchema = computed<FormSchema | null>(() => {
    const candidate = props.signing.signerForm;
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

async function handleSignSubmit(): Promise<void> {
    if (session.envelopeChanged.value || session.expired.value || session.processing.value) {
        return;
    }
    if (!consentChecked.value) {
        consentError.value = 'You must agree to the consent statement before signing.';
        return;
    }
    consentError.value = null;
    await session.sign(
        typedSignature.value.trim().length > 0
            ? { signature_name: typedSignature.value.trim() }
            : {},
        true,
    );
}

async function handleDecline(reason: string): Promise<void> {
    await session.decline(reason);
}
</script>

<template>
    <section
        data-slot="signing-panel"
        class="space-y-5 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-5 text-fb-foreground shadow-xs sm:p-6"
        aria-label="Signature controls"
    >
        <div
            v-if="session.envelopeChanged.value || session.expired.value"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/50 bg-fb-danger/10 p-4 text-sm font-medium text-fb-danger"
        >
            {{ session.error.value }}
        </div>

        <template v-else>
            <div v-if="fullSignerSchema" class="space-y-4">
                <FormRenderer :schema="fullSignerSchema" />
            </div>

            <div v-else class="space-y-1.5">
                <label :for="signerNameId" class="block text-sm font-medium text-fb-foreground">
                    Full name (typed signature)
                </label>
                <input
                    :id="signerNameId"
                    v-model="typedSignature"
                    type="text"
                    autocomplete="name"
                    class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                />
            </div>

            <div
                v-if="session.error.value || consentError"
                :id="consentErrorId"
                role="alert"
                class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3.5 py-2.5 text-sm text-fb-danger"
            >
                {{ consentError || session.error.value }}
            </div>

            <form class="space-y-5" novalidate @submit.prevent="handleSignSubmit">
                <div class="flex items-start gap-3 rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/50 p-3.5">
                    <input
                        :id="consentId"
                        v-model="consentChecked"
                        type="checkbox"
                        required
                        aria-required="true"
                        :aria-invalid="consentError ? 'true' : undefined"
                        :aria-describedby="consentError ? consentErrorId : undefined"
                        class="mt-0.5 size-4 shrink-0 rounded-[4px] border border-fb-border text-fb-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        @change="consentError = null"
                    />
                    <label :for="consentId" class="text-sm text-fb-foreground leading-snug">
                        {{ props.signing.consentText }}
                    </label>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3">
                    <button
                        type="button"
                        :disabled="session.processing.value"
                        class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-4 py-2 text-sm font-medium text-fb-foreground fb-touch-target hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:opacity-50"
                        @click="declineOpen = true"
                    >
                        Decline to sign
                    </button>

                    <button
                        type="submit"
                        data-slot="signing-submit"
                        :disabled="session.processing.value"
                        class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] bg-fb-primary px-5 py-2 text-sm font-medium text-fb-primary-foreground fb-touch-target hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2 disabled:opacity-50"
                    >
                        {{ session.processing.value ? 'Signing…' : 'Sign' }}
                    </button>
                </div>
            </form>
        </template>

        <FormDeclineDialog
            v-model:open="declineOpen"
            :reason-required="props.signing.declineReasonRequired"
            :processing="session.processing.value"
            :error="session.error.value"
            @decline="handleDecline"
        />
    </section>
</template>

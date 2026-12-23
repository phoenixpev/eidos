<script setup lang="ts">
import { computed, shallowRef, useId, useTemplateRef } from 'vue';
import { useSigningSession } from '../../composables/useSigningSession';
import { cloneValue } from '../../engine/path';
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
const validating = shallowRef(false);
const typedSignature = shallowRef(props.signing.signer.name || '');
const signerFormRef = useTemplateRef<InstanceType<typeof FormRenderer>>('signerFormRef');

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

const fieldErrorEntries = computed<Array<{ path: string; message: string }>>(() => {
    const entries: Array<{ path: string; message: string }> = [];
    for (const [path, messages] of Object.entries(session.fieldErrors.value)) {
        if (messages.length > 0 && messages[0]) {
            entries.push({ path, message: messages[0] });
        }
    }
    return entries;
});

async function handleSignSubmit(): Promise<void> {
    if (
        validating.value ||
        session.envelopeChanged.value ||
        session.expired.value ||
        session.processing.value
    ) {
        return;
    }
    if (!consentChecked.value) {
        consentError.value = 'You must agree to the consent statement before signing.';
        return;
    }
    consentError.value = null;

    let payloadValues: Record<string, unknown>;
    if (fullSignerSchema.value) {
        const runtime = signerFormRef.value?.runtime;
        if (!runtime) {
            consentError.value = 'Signer form is still loading. Please try again.';
            return;
        }
        validating.value = true;
        let valid: boolean;
        try {
            valid = await runtime.validateFields();
        } finally {
            validating.value = false;
        }
        if (!valid) {
            consentError.value = 'Please correct the highlighted fields before signing.';
            return;
        }
        payloadValues = cloneValue(runtime.values);
    } else {
        payloadValues =
            typedSignature.value.trim().length > 0
                ? { signature_name: typedSignature.value.trim() }
                : {};
    }

    const ok = await session.sign(payloadValues, true);
    if (!ok && fullSignerSchema.value && Object.keys(session.fieldErrors.value).length > 0) {
        signerFormRef.value?.runtime?.setErrors(session.fieldErrors.value);
    }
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
                <FormRenderer ref="signerFormRef" :schema="fullSignerSchema" />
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
                v-if="session.error.value || consentError || fieldErrorEntries.length > 0"
                :id="consentErrorId"
                role="alert"
                class="space-y-1.5 rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3.5 py-2.5 text-sm text-fb-danger"
            >
                <p>{{ consentError || session.error.value }}</p>
                <ul v-if="fieldErrorEntries.length > 0" class="list-disc space-y-0.5 ps-5 text-xs">
                    <li v-for="entry in fieldErrorEntries" :key="entry.path">
                        <span class="font-medium">{{ entry.path }}:</span> {{ entry.message }}
                    </li>
                </ul>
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
                        :disabled="validating || session.processing.value"
                        class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-4 py-2 text-sm font-medium text-fb-foreground fb-touch-target hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:opacity-50"
                        @click="declineOpen = true"
                    >
                        Decline to sign
                    </button>

                    <button
                        type="submit"
                        data-slot="signing-submit"
                        :disabled="validating || session.processing.value"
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

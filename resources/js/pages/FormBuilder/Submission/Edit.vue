<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { shallowRef } from 'vue';
import FormRenderer from '../../../components/core/FormRenderer.vue';
import FormEditWindowNotice from '../../../components/submissions/FormEditWindowNotice.vue';
import { FormHttpError, formFetch } from '../../../engine/http';
import { sanitizeSameOriginUrl } from '../../../engine/urlSafety';
import type { SubmissionEditPageProps } from '../../../types/submissions';

const props = defineProps<SubmissionEditPageProps>();

const saving = shallowRef(false);
const error = shallowRef<string | null>(null);
const locked = shallowRef(false);
const editableValues = shallowRef<Record<string, unknown>>({ ...props.values });

function resolveUpdateUrl(): string | null {
    if (props.updateUrl) {
        return sanitizeSameOriginUrl(props.updateUrl);
    }
    if (typeof window !== 'undefined' && window.location) {
        return sanitizeSameOriginUrl(window.location.pathname.replace(/\/edit\/?$/, ''));
    }
    return null;
}

function updateField(key: string, value: string): void {
    editableValues.value = {
        ...editableValues.value,
        [key]: value,
    };
}

async function handleSave(): Promise<void> {
    if (saving.value || locked.value) {
        return;
    }
    const url = resolveUpdateUrl();
    if (!url) {
        error.value = 'Update endpoint is unavailable.';
        return;
    }

    saving.value = true;
    error.value = null;

    try {
        await formFetch(url, {
            method: 'PUT',
            contextToken: props.contextToken,
            body: {
                lockVersion: props.submission.lockVersion,
                values: editableValues.value,
            },
        });
        if (props.viewUrl) {
            const safeView = sanitizeSameOriginUrl(props.viewUrl);
            if (safeView) {
                router.visit(safeView);
                return;
            }
        }
        router.reload();
    } catch (cause) {
        if (cause instanceof FormHttpError && cause.status === 409) {
            locked.value = true;
            error.value = 'This submission is now under review and can no longer be edited. Your unsaved values remain shown below.';
            return;
        }
        error.value = cause instanceof FormHttpError ? cause.message : 'Unable to save changes.';
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <Head :title="`Edit submission ${props.submission.reference}`" />

    <main class="mx-auto max-w-3xl space-y-5 p-6 text-fb-foreground">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold">
                Edit submission
                <code class="ms-2 font-mono text-lg tabular-nums">{{ props.submission.reference }}</code>
            </h1>
        </header>

        <FormEditWindowNotice
            :editable-until="props.submission.editableUntil"
            :reference="props.submission.reference"
        />

        <div
            v-if="props.reviewComments && props.reviewComments.length > 0"
            role="note"
            class="space-y-2 rounded-[var(--radius-fb-card)] border border-fb-warning/50 bg-fb-warning/10 p-4 text-sm"
        >
            <h2 class="font-semibold">Requested changes</h2>
            <ul class="space-y-1.5 text-xs">
                <li v-for="(comment, idx) in props.reviewComments" :key="`rc-${idx}`">
                    <strong class="font-medium">{{ comment.path }}:</strong> {{ comment.body }}
                </li>
            </ul>
        </div>

        <div
            v-if="error"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/50 bg-fb-danger/10 p-4 text-sm text-fb-danger"
        >
            {{ error }}
        </div>

        <FormRenderer v-if="props.schema" :schema="props.schema" />

        <form v-else class="space-y-4 rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-5" @submit.prevent="handleSave">
            <div v-for="(value, key) in editableValues" :key="key" class="space-y-1">
                <label :for="`edit-${key}`" class="block text-sm font-medium text-fb-foreground">
                    {{ key }}
                </label>
                <input
                    :id="`edit-${key}`"
                    type="text"
                    :value="typeof value === 'object' ? JSON.stringify(value) : String(value ?? '')"
                    :readonly="locked"
                    class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm text-fb-foreground read-only:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    @input="updateField(String(key), ($event.target as HTMLInputElement).value)"
                />
            </div>

            <div class="flex justify-end gap-2 pt-2">
                <button
                    type="submit"
                    :disabled="saving || locked"
                    class="rounded-[var(--radius-fb-input)] bg-fb-primary px-4 py-2 text-sm font-medium text-fb-primary-foreground fb-touch-target hover:opacity-90 disabled:opacity-50"
                >
                    {{ saving ? 'Saving…' : 'Save changes' }}
                </button>
            </div>
        </form>
    </main>
</template>

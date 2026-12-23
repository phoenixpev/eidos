<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import FormEnvelopeStatus from '../../../components/signing/FormEnvelopeStatus.vue';
import FormHistoricalNotice from '../../../components/submissions/FormHistoricalNotice.vue';
import FormStageProgress from '../../../components/submissions/FormStageProgress.vue';
import FormSubmissionDocuments from '../../../components/submissions/FormSubmissionDocuments.vue';
import FormSubmissionStatusBadge from '../../../components/submissions/FormSubmissionStatusBadge.vue';
import FormSubmissionTimeline from '../../../components/submissions/FormSubmissionTimeline.vue';
import FormSubmissionTransitions from '../../../components/submissions/FormSubmissionTransitions.vue';
import FormValueDisplay from '../../../components/submissions/FormValueDisplay.vue';
import { sanitizeSameOriginUrl } from '../../../engine/urlSafety';
import type { InboxShowPageProps } from '../../../types/submissions';

const props = defineProps<InboxShowPageProps>();

const resolvedFormKey = computed<string>(() => {
    if (props.formKey) {
        return props.formKey;
    }
    if (typeof window !== 'undefined' && window.location) {
        const match = /\/inbox\/([^/]+)\/submissions\//.exec(window.location.pathname);
        if (match?.[1]) {
            return decodeURIComponent(match[1]);
        }
    }
    return '';
});

const backUrl = computed<string>(() => {
    const raw = props.endpoints?.back ?? (resolvedFormKey.value
        ? `/form-builder/admin/inbox/${encodeURIComponent(resolvedFormKey.value)}`
        : '/form-builder/admin/inbox');
    return sanitizeSameOriginUrl(raw) ?? '/form-builder/admin/inbox';
});

const removedSet = computed<Set<string>>(
    () => new Set(props.form.historical?.removedFields ?? []),
);

const displayEntries = computed<Array<{ path: string; label: string; value: unknown; removed: boolean }>>(() => {
    const out: Array<{ path: string; label: string; value: unknown; removed: boolean }> = [];
    const seen = new Set<string>();
    for (const node of props.form.nodes ?? []) {
        const path = typeof node.path === 'string'
            ? node.path
            : typeof node.name === 'string'
              ? node.name
              : '';
        if (!path || seen.has(path)) {
            continue;
        }
        seen.add(path);
        const label = typeof node.label === 'string' && node.label.length > 0 ? node.label : path;
        out.push({
            path,
            label,
            value: props.form.values[path],
            removed: removedSet.value.has(path),
        });
    }
    for (const [key, value] of Object.entries(props.form.values ?? {})) {
        if (!seen.has(key)) {
            out.push({
                path: key,
                label: key,
                value,
                removed: removedSet.value.has(key),
            });
        }
    }
    return out;
});

const stageItems = computed(() => {
    const stage = props.submission.stage;
    if (!stage) {
        return [];
    }
    return [
        {
            name: stage.name,
            label: stage.label,
            status: 'active' as const,
            dueAt: stage.dueAt,
            overdue: stage.overdue,
        },
    ];
});

function reloadPage(): void {
    router.reload();
}
</script>

<template>
    <Head :title="`Submission ${props.submission.reference}`" />

    <main class="mx-auto max-w-6xl space-y-6 p-6 text-fb-foreground">
        <header class="flex flex-wrap items-start justify-between gap-4">
            <div class="space-y-1.5">
                <Link
                    :href="backUrl"
                    class="inline-flex items-center gap-1 text-xs font-medium text-fb-primary underline-offset-4 fb-touch-target hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                >
                    <span aria-hidden="true" class="inline-block rtl:scale-x-[-1]">←</span>
                    <span>Back to inbox</span>
                </Link>
                <div class="flex flex-wrap items-center gap-3">
                    <h1 class="font-mono text-2xl font-semibold tabular-nums">
                        {{ props.submission.reference }}
                    </h1>
                    <FormSubmissionStatusBadge
                        :status="props.submission.status"
                        :label="props.submission.statusLabel"
                        :overdue="props.submission.stage?.overdue === true"
                    />
                </div>
                <p class="text-xs text-fb-muted">
                    Submitted <time :datetime="props.submission.submittedAt">{{ props.submission.submittedAt }}</time>
                    <span v-if="props.submission.submitter"> · {{ props.submission.submitter.label }}</span>
                </p>
            </div>

            <FormSubmissionTransitions
                :detail="props.submission"
                :transitions="props.transitions"
                :form-key="resolvedFormKey"
                :endpoint="props.endpoints?.transitions"
                :available-fields="displayEntries.map((entry) => ({ path: entry.path, label: entry.label }))"
                @transitioned="reloadPage"
                @reload="reloadPage"
            />
        </header>

        <div
            v-if="props.submission.decryptionFailed"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/50 bg-fb-danger/10 p-4 text-sm text-fb-danger"
        >
            Some encrypted values in this submission could not be decrypted.
        </div>

        <FormHistoricalNotice
            v-if="props.form.historical"
            :historical="props.form.historical"
        />

        <FormStageProgress v-if="stageItems.length > 0" :stages="stageItems" />

        <div class="grid gap-6 lg:grid-cols-3">
            <section class="space-y-3 lg:col-span-2" aria-label="Submitted answers">
                <h2 class="text-sm font-semibold">Submitted values</h2>
                <p v-if="displayEntries.length === 0" class="rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-6 text-sm text-fb-muted">
                    No answers recorded for this submission.
                </p>
                <dl v-else class="grid gap-3">
                    <FormValueDisplay
                        v-for="entry in displayEntries"
                        :key="entry.path"
                        :path="entry.path"
                        :label="entry.label"
                        :value="entry.value"
                        :removed="entry.removed"
                    />
                </dl>
            </section>

            <aside class="space-y-5">
                <FormSubmissionTimeline :entries="props.timeline" />

                <FormSubmissionDocuments
                    v-if="props.documents"
                    :documents="props.documents"
                    :form-key="resolvedFormKey"
                    :submission-id="props.submission.id"
                    :base-url="props.endpoints?.documentsBase"
                    :can-regenerate="props.canManageDocuments === true"
                />

                <FormEnvelopeStatus
                    v-if="props.envelopes"
                    :envelopes="props.envelopes"
                    :base-url="props.endpoints?.envelopes"
                    @updated="reloadPage"
                    @refresh="reloadPage"
                />
            </aside>
        </div>
    </main>
</template>

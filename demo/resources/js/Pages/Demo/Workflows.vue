<script setup lang="ts">
import {
    FormRenderer,
    sanitizeSameOriginUrl,
    type FormBuilderEvents,
    type FormSchema,
} from '@eidos/laravel-forms';
import { Head } from '@inertiajs/vue3';
import { Check, Copy, ExternalLink } from '@lucide/vue';
import { computed, onBeforeUnmount, shallowRef } from 'vue';
import DemoLayout from '../../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

const props = defineProps<{
    comparisonForm: FormSchema;
    reviewForm: FormSchema;
    guestForm: FormSchema;
    guestUrl?: string | null;
}>();

const copyState = shallowRef<'idle' | 'copied' | 'error'>('idle');
const reviewActivity = shallowRef<string>('No review events recorded in this session yet.');
const guestActivity = shallowRef<string | null>(null);
let copyResetTimer: ReturnType<typeof setTimeout> | null = null;
let isUnmounted = false;

onBeforeUnmount(() => {
    isUnmounted = true;
    if (copyResetTimer !== null) {
        clearTimeout(copyResetTimer);
        copyResetTimer = null;
    }
});

const rawGuestUrl = computed<string | null>(() => {
    const raw = props.guestUrl;
    if (typeof raw !== 'string') {
        return null;
    }
    const trimmed = raw.trim();
    return trimmed.length > 0 ? trimmed : null;
});

const safeGuestHref = computed<string | null>(() => sanitizeSameOriginUrl(rawGuestUrl.value));

const reviewBadgeSummary = computed<string[]>(() => {
    const badges: string[] = [];
    if (props.reviewForm.reviews?.enabled) {
        badges.push(props.reviewForm.reviews.canReview ? 'Reviewer mode' : 'Author mode');
    }
    if (props.reviewForm.handoff?.enabled) {
        badges.push(
            props.reviewForm.handoff.stage
                ? `Handoff: ${props.reviewForm.handoff.stage}`
                : 'Handoff enabled',
        );
    }
    if (props.reviewForm.availability) {
        badges.push(`Availability: ${props.reviewForm.availability.status.replace(/_/g, ' ')}`);
    }
    return badges;
});

const copyButtonLabel = computed<string>(() => {
    if (copyState.value === 'copied') {
        return 'Copied';
    }
    if (copyState.value === 'error') {
        return 'Copy failed';
    }
    return 'Copy link';
});

const copyButtonAriaLabel = computed<string>(() => {
    if (copyState.value === 'copied') {
        return 'Copied guest URL';
    }
    if (copyState.value === 'error') {
        return 'Copy failed — retry guest URL';
    }
    return 'Copy link for guest URL';
});

function fallbackCopy(text: string): boolean {
    if (typeof document === 'undefined') {
        return false;
    }
    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', '');
    textarea.style.position = 'fixed';
    textarea.style.opacity = '0';
    textarea.style.pointerEvents = 'none';
    document.body.appendChild(textarea);
    try {
        textarea.select();
        return document.execCommand('copy');
    } catch {
        return false;
    } finally {
        document.body.removeChild(textarea);
    }
}

async function copyGuestUrl(): Promise<void> {
    const value = safeGuestHref.value;
    if (!value) {
        return;
    }

    const fullUrl =
        typeof window !== 'undefined' && window.location?.origin
            ? new URL(value, window.location.origin).toString()
            : value;

    let ok = false;
    if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
        try {
            await navigator.clipboard.writeText(fullUrl);
            ok = true;
        } catch {
            ok = fallbackCopy(fullUrl);
        }
    } else {
        ok = fallbackCopy(fullUrl);
    }

    if (isUnmounted) {
        return;
    }
    copyState.value = ok ? 'copied' : 'error';
    if (copyResetTimer !== null) {
        clearTimeout(copyResetTimer);
    }
    copyResetTimer = setTimeout(() => {
        copyState.value = 'idle';
        copyResetTimer = null;
    }, ok ? 2000 : 5000);
}

function handleReviewComment(payload: FormBuilderEvents['review-comment'][0]): void {
    reviewActivity.value = `Review comment added on "${payload.fieldPath}" (${payload.comment.status.replace(/_/g, ' ')}).`;
}

function handleReviewStatus(payload: FormBuilderEvents['review-status'][0]): void {
    reviewActivity.value = `Review status updated on "${payload.fieldPath}" to ${payload.status.replace(/_/g, ' ')}.`;
}

function handleReviewSubmitSuccess(): void {
    reviewActivity.value = 'Review workflow form submitted successfully.';
}

function handleGuestSubmitSuccess(): void {
    guestActivity.value = 'Guest intake form submitted successfully.';
}
</script>

<template>
    <Head title="Workflows" />

    <div class="space-y-10">
        <header class="space-y-2">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                Workflows
            </h1>
            <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                Explore Phase 3 collaboration modes: side-by-side value comparison, field-level
                review comments with handoff and consent, and signed guest intake links.
            </p>
        </header>

        <section aria-labelledby="comparison-heading" class="space-y-4">
            <div class="space-y-1">
                <h2
                    id="comparison-heading"
                    class="text-base font-semibold text-slate-900 dark:text-slate-100"
                >
                    Side-by-side comparison
                </h2>
                <p class="text-xs text-slate-600 dark:text-slate-400">
                    Compares original and proposed record snapshots in comparison mode with change
                    filtering and accessible row statuses.
                </p>
            </div>

            <div class="rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800">
                <FormRenderer :schema="props.comparisonForm" :base-heading-level="3" />
            </div>
        </section>

        <section
            aria-labelledby="review-handoff-heading"
            class="space-y-4 border-t border-slate-200 pt-8 dark:border-slate-800"
        >
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="space-y-1">
                    <h2
                        id="review-handoff-heading"
                        class="text-base font-semibold text-slate-900 dark:text-slate-100"
                    >
                        Review, handoff, and consent
                    </h2>
                    <p class="text-xs text-slate-600 dark:text-slate-400">
                        Demonstrates field-level review badges, workflow handoff metadata, and
                        explicit consent capture before submission.
                    </p>
                </div>

                <ul
                    v-if="reviewBadgeSummary.length > 0"
                    aria-label="Workflow status badges"
                    class="flex flex-wrap items-center gap-1.5"
                >
                    <li
                        v-for="badge in reviewBadgeSummary"
                        :key="badge"
                        class="rounded-full border border-fb-border-subtle bg-fb-surface-muted px-2.5 py-0.5 text-xs font-medium text-fb-foreground"
                    >
                        {{ badge }}
                    </li>
                </ul>
            </div>

            <div class="space-y-4 rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800">
                <FormRenderer
                    :schema="props.reviewForm"
                    :base-heading-level="3"
                    @review-comment="handleReviewComment"
                    @review-status="handleReviewStatus"
                    @submit-success="handleReviewSubmitSuccess"
                />

                <p
                    role="status"
                    aria-live="polite"
                    class="border-t border-slate-100 pt-3 text-xs text-slate-600 dark:border-slate-800 dark:text-slate-400"
                >
                    {{ reviewActivity }}
                </p>
            </div>
        </section>

        <section
            aria-labelledby="guest-intake-heading"
            class="space-y-4 border-t border-slate-200 pt-8 dark:border-slate-800"
        >
            <div class="space-y-1">
                <h2
                    id="guest-intake-heading"
                    class="text-base font-semibold text-slate-900 dark:text-slate-100"
                >
                    Guest intake
                </h2>
                <p class="text-xs text-slate-600 dark:text-slate-400">
                    Allows unauthenticated recipients to complete an intake form directly or via a
                    signed guest URL.
                </p>
            </div>

            <div
                v-if="safeGuestHref"
                class="flex flex-col gap-3 rounded-lg border border-slate-200 bg-white p-4 sm:flex-row sm:items-center sm:justify-between dark:border-slate-800 dark:bg-slate-900"
            >
                <div class="min-w-0 space-y-1">
                    <p class="text-xs font-medium text-slate-700 dark:text-slate-300">
                        Signed guest URL
                    </p>
                    <code class="block select-all break-all rounded bg-slate-100 px-2.5 py-1.5 font-mono text-xs text-slate-800 dark:bg-slate-800 dark:text-slate-200">
                        {{ rawGuestUrl }}
                    </code>
                </div>

                <div class="flex shrink-0 flex-wrap items-center gap-2">
                    <button
                        type="button"
                        :aria-label="copyButtonAriaLabel"
                        class="fb-touch-target inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-800 motion-safe:transition-colors hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 dark:hover:bg-slate-700"
                        @click="copyGuestUrl"
                    >
                        <Check v-if="copyState === 'copied'" class="size-3.5 text-fb-success" aria-hidden="true" />
                        <Copy v-else class="size-3.5" aria-hidden="true" />
                        <span>{{ copyButtonLabel }}</span>
                    </button>

                    <a
                        :href="safeGuestHref"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="fb-touch-target inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] bg-fb-primary px-3 py-1.5 text-xs font-medium text-fb-primary-foreground motion-safe:transition-colors hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2"
                    >
                        <span>Open guest link</span>
                        <ExternalLink class="size-3.5" aria-hidden="true" />
                        <span class="sr-only"> (opens in a new tab)</span>
                    </a>
                </div>
            </div>

            <div
                v-else-if="rawGuestUrl"
                role="alert"
                class="rounded-lg border border-fb-warning/50 bg-fb-warning/10 px-4 py-3 text-xs text-slate-900 dark:text-slate-100"
            >
                The provided guest URL was blocked because it is not a safe same-origin link.
            </div>

            <div
                v-else
                class="rounded-lg border border-dashed border-slate-300 bg-white px-4 py-3 text-xs text-slate-600 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-400"
            >
                No signed guest URL was provided for this session.
            </div>

            <span class="sr-only" role="status" aria-live="polite" aria-atomic="true">
                {{ copyState === 'copied' ? 'Guest URL copied to clipboard.' : copyState === 'error' ? 'Failed to copy guest URL.' : '' }}
            </span>

            <div class="space-y-4 rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800">
                <FormRenderer
                    :schema="props.guestForm"
                    :base-heading-level="3"
                    @submit-success="handleGuestSubmitSuccess"
                />

                <p
                    v-if="guestActivity"
                    class="border-t border-slate-100 pt-3 text-xs text-fb-success dark:border-slate-800"
                >
                    {{ guestActivity }}
                </p>

                <span class="sr-only" role="status" aria-live="polite" aria-atomic="true">
                    {{ guestActivity ?? '' }}
                </span>
            </div>
        </section>
    </div>
</template>

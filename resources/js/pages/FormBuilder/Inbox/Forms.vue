<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import type { InboxFormsPageProps } from '../../../types/submissions';

const props = defineProps<InboxFormsPageProps>();

function inboxUrl(formKey: string): string {
    return `/form-builder/admin/inbox/${encodeURIComponent(formKey)}`;
}
</script>

<template>
    <Head title="Form Inboxes" />

    <main class="mx-auto max-w-5xl space-y-6 p-6 text-fb-foreground">
        <header class="space-y-1">
            <h1 class="text-2xl font-semibold">Submission Inboxes</h1>
            <p class="text-sm text-fb-muted">Select a form to review and manage submissions.</p>
        </header>

        <p
            v-if="props.forms.length === 0"
            class="rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-8 text-center text-sm text-fb-muted"
        >
            No form inboxes are available for your account.
        </p>

        <ul v-else class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <li
                v-for="form in props.forms"
                :key="form.key"
                class="rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-5 shadow-xs"
            >
                <Link
                    :href="inboxUrl(form.key)"
                    class="block space-y-2 rounded-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                >
                    <h2 class="text-base font-semibold text-fb-primary">{{ form.label }}</h2>
                    <p class="text-xs font-mono text-fb-muted">{{ form.key }}</p>
                    <p class="text-sm text-fb-foreground tabular-nums">
                        {{ form.count }} {{ form.count === 1 ? 'submission' : 'submissions' }}
                    </p>
                </Link>
            </li>
        </ul>
    </main>
</template>

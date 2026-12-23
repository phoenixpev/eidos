<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import FormSubmissionInbox from '../../../components/submissions/FormSubmissionInbox.vue';
import type { InboxPageProps } from '../../../types/submissions';

const props = defineProps<{
    inbox: InboxPageProps;
}>();
</script>

<template>
    <Head :title="`${props.inbox.form.label} — Inbox`" />

    <main class="mx-auto max-w-7xl p-6">
        <FormSubmissionInbox :inbox="props.inbox" />
    </main>
</template>

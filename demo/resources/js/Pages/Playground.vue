<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
// Wave 2D.5a switches this import to `@eidos/laravel-forms/dev` once the ./dev export & demo alias are wired.
import FieldPlayground, {
    type PlaygroundPayload,
} from '../../../../resources/js/components/dev/FieldPlayground.vue';
import DemoLayout from '../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

const props = defineProps<{
    playground: PlaygroundPayload;
}>();
</script>

<template>
    <Head title="Field playground" />

    <div class="space-y-6">
        <header class="space-y-2">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                Field playground
            </h1>
            <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                Explore built-in and custom registered field components across theme presets,
                spacing densities, scoped dark mode, and visual states.
            </p>
        </header>

        <FieldPlayground :payload="props.playground" />
    </div>
</template>

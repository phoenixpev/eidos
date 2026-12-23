<script setup lang="ts">
import { FormBlankPrintButton, FormRenderer, type FormSchema } from '@eidos/laravel-forms';
import { Head, Link } from '@inertiajs/vue3';
import { computed, shallowRef, watch } from 'vue';
import DemoLayout from '../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

type WizardNavigationMode = 'linear' | 'free';

const NAVIGATION_MODES: readonly { value: WizardNavigationMode; label: string; href: string }[] = [
    { value: 'linear', label: 'Linear', href: '/demo/wizard?navigation=linear' },
    { value: 'free', label: 'Free navigation', href: '/demo/wizard?navigation=free' },
];

const props = defineProps<{
    form: FormSchema;
    wizardNavigation?: WizardNavigationMode;
}>();

const effectiveNavigation = computed<WizardNavigationMode>(
    () => props.wizardNavigation ?? props.form.ui.wizardNavigation,
);

const currentStepLabel = shallowRef<string | null>(null);

watch(effectiveNavigation, () => {
    currentStepLabel.value = null;
});

function handleStepChange(payload: { from: string | null; to: string; index: number }): void {
    currentStepLabel.value = `Step ${payload.index + 1}: ${payload.to}`;
}
</script>

<template>
    <Head title="Multi-step wizard" />

    <div class="space-y-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div class="space-y-2">
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                    Multi-step wizard
                </h1>
                <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                    In Linear mode, each step validates through Precognition before advancing; in Free
                    navigation mode, you can click freely between steps without step validation. Full
                    validation always runs on submit, conditional steps skip when rules do not match,
                    and the form prompts before final submission or leaving with unsaved changes.
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <div
                    role="group"
                    aria-label="Wizard navigation mode"
                    class="inline-flex rounded-md border border-slate-200 bg-slate-50 p-0.5 dark:border-slate-700 dark:bg-slate-800"
                >
                    <Link
                        v-for="mode in NAVIGATION_MODES"
                        :key="mode.value"
                        :href="mode.href"
                        :aria-current="effectiveNavigation === mode.value ? 'true' : undefined"
                        class="inline-flex min-h-8 items-center whitespace-nowrap rounded px-3 py-1.5 text-xs font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-1 dark:focus-visible:ring-offset-slate-800"
                        :class="
                            effectiveNavigation === mode.value
                                ? 'bg-fb-primary text-fb-primary-foreground'
                                : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-300 dark:hover:bg-slate-700/70 dark:hover:text-slate-100'
                        "
                    >
                        {{ mode.label }}
                    </Link>
                </div>

                <FormBlankPrintButton
                    :url="props.form.print?.blankUrl"
                    :label="props.form.print?.label"
                />

                <p
                    v-if="currentStepLabel"
                    class="rounded-md border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium tabular-nums text-slate-700 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300"
                >
                    {{ currentStepLabel }}
                </p>
            </div>
        </header>

        <section
            class="rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800"
        >
            <FormRenderer
                :key="effectiveNavigation"
                :schema="props.form"
                @step-change="handleStepChange"
            />
        </section>
    </div>
</template>

<script setup lang="ts">
import { FormRenderer, type FormSchema } from '@eidos/laravel-forms';
import { Head, Link } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import DemoLayout from '../Layouts/DemoLayout.vue';
import type { ValidationModeOption } from '../types/demo';

defineOptions({ layout: DemoLayout });

interface ModeMetadata {
    value: ValidationModeOption;
    label: string;
    description: string;
}

const MODES: readonly ModeMetadata[] = [
    {
        value: 'on_submit',
        label: 'On submit',
        description: 'Validates only when the form is submitted.',
    },
    {
        value: 'per_field',
        label: 'Per field',
        description: 'Runs debounced Precognition validation as you type.',
    },
    {
        value: 'on_blur',
        label: 'On blur',
        description: 'Validates each field via Precognition when focus leaves it.',
    },
    {
        value: 'blur_then_live',
        label: 'Blur then live',
        description: 'Waits for the first blur, then validates live until the error clears.',
    },
];

const props = defineProps<{
    activeMode: ValidationModeOption;
    primaryForm: FormSchema;
    secondaryForm: FormSchema;
}>();

const activeMeta = computed(
    () => MODES.find((mode) => mode.value === props.activeMode) ?? MODES[0]!,
);

const panelStatus = reactive<Record<'primary' | 'secondary', string>>({
    primary: 'No validation events yet.',
    secondary: 'No validation events yet.',
});

watch(
    () => props.activeMode,
    () => {
        panelStatus.primary = 'No validation events yet.';
        panelStatus.secondary = 'No validation events yet.';
    },
);

function handleValidationFailed(
    target: 'primary' | 'secondary',
    payload: { errors: Record<string, string[]>; source: 'precognition' | 'submit' },
): void {
    const count = Object.keys(payload.errors).length;
    panelStatus[target] = `${count} error${count === 1 ? '' : 's'} from ${payload.source}`;
}

function handleSubmitSuccess(target: 'primary' | 'secondary'): void {
    panelStatus[target] = 'Submitted successfully.';
}

function handleSubmitError(
    target: 'primary' | 'secondary',
    payload: { errors: Record<string, string[]> },
): void {
    const count = Object.keys(payload.errors).length;
    panelStatus[target] = `${count} submit error${count === 1 ? '' : 's'}`;
}
</script>

<template>
    <Head title="Validation modes" />

    <div class="space-y-6">
        <header class="space-y-2">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                Validation modes
            </h1>
            <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                Switch validation strategies and test both forms side by side. Each form uses its own
                Inertia error bag so Precognition checks and submit errors stay isolated.
            </p>
        </header>

        <section
            aria-label="Validation mode selector"
            class="flex flex-col gap-3 rounded-lg border border-slate-200 bg-white px-4 py-3 sm:flex-row sm:items-center sm:justify-between dark:border-slate-800 dark:bg-slate-900"
        >
            <nav aria-label="Validation strategies" class="flex flex-wrap gap-1.5">
                <Link
                    v-for="mode in MODES"
                    :key="mode.value"
                    :href="`/demo/validation-modes?mode=${mode.value}`"
                    :aria-current="props.activeMode === mode.value ? 'page' : undefined"
                    class="rounded-md border px-3 py-1.5 text-xs font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    :class="
                        props.activeMode === mode.value
                            ? 'border-fb-primary bg-fb-primary text-fb-primary-foreground'
                            : 'border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-300 dark:hover:bg-slate-700'
                    "
                >
                    {{ mode.label }}
                </Link>
            </nav>

            <p class="text-xs text-slate-600 dark:text-slate-400">
                {{ activeMeta.description }}
            </p>
        </section>

        <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
            <section
                aria-labelledby="primary-form-heading"
                class="flex flex-col gap-4 rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800"
            >
                <div class="flex flex-wrap items-baseline justify-between gap-2 border-b border-slate-200 pb-3 dark:border-slate-800">
                    <h2
                        id="primary-form-heading"
                        class="text-base font-semibold text-slate-900 dark:text-slate-100"
                    >
                        Primary form
                    </h2>
                    <span class="text-xs text-slate-500 dark:text-slate-400">
                        Bag: {{ props.primaryForm.errorBag }}
                    </span>
                </div>

                <FormRenderer
                    :key="`${props.activeMode}-${props.primaryForm.id}`"
                    :schema="props.primaryForm"
                    @validation-failed="handleValidationFailed('primary', $event)"
                    @submit-success="handleSubmitSuccess('primary')"
                    @submit-error="handleSubmitError('primary', $event)"
                />

                <p class="border-t border-slate-100 pt-3 text-xs text-slate-500 dark:border-slate-800 dark:text-slate-400">
                    {{ panelStatus.primary }}
                </p>
            </section>

            <section
                aria-labelledby="secondary-form-heading"
                class="flex flex-col gap-4 rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800"
            >
                <div class="flex flex-wrap items-baseline justify-between gap-2 border-b border-slate-200 pb-3 dark:border-slate-800">
                    <h2
                        id="secondary-form-heading"
                        class="text-base font-semibold text-slate-900 dark:text-slate-100"
                    >
                        Secondary form
                    </h2>
                    <span class="text-xs text-slate-500 dark:text-slate-400">
                        Bag: {{ props.secondaryForm.errorBag }}
                    </span>
                </div>

                <FormRenderer
                    :key="`${props.activeMode}-${props.secondaryForm.id}`"
                    :schema="props.secondaryForm"
                    @validation-failed="handleValidationFailed('secondary', $event)"
                    @submit-success="handleSubmitSuccess('secondary')"
                    @submit-error="handleSubmitError('secondary', $event)"
                />

                <p class="border-t border-slate-100 pt-3 text-xs text-slate-500 dark:border-slate-800 dark:text-slate-400">
                    {{ panelStatus.secondary }}
                </p>
            </section>
        </div>
    </div>
</template>

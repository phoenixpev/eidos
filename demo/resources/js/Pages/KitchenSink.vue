<script setup lang="ts">
import {
    FormBlankPrintButton,
    FormRenderer,
    type Density,
    type FormSchema,
    type ThemePreset,
} from '@eidos/laravel-forms';
import { Head } from '@inertiajs/vue3';
import { Moon, Sun } from '@lucide/vue';
import { computed, shallowRef } from 'vue';
import { useDemoTheme } from '../composables/useDemoTheme';
import DemoLayout from '../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

const props = defineProps<{
    form: FormSchema;
}>();

const PRESETS: readonly ThemePreset[] = ['default', 'minimal', 'bordered'];
const DENSITIES: readonly Density[] = ['compact', 'comfortable', 'spacious'];

const selectedPreset = shallowRef<ThemePreset>(props.form.ui.theme ?? 'default');
const selectedDensity = shallowRef<Density>(props.form.ui.density ?? 'comfortable');

const { isDark, toggleDark } = useDemoTheme();

const themeOverride = computed(() => ({
    preset: selectedPreset.value,
    density: selectedDensity.value,
}));
</script>

<template>
    <Head title="Kitchen sink" />

    <div class="space-y-6">
        <header class="space-y-2">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                Kitchen sink
            </h1>
            <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                Renders all 26 Tier 1 field and display elements. Switch theme preset, spacing density,
                or color scheme to verify styling tokens and responsive layout rules in real time.
            </p>
        </header>

        <section
            aria-label="Appearance controls"
            class="flex flex-wrap items-center gap-4 rounded-lg border border-slate-200 bg-white px-4 py-3 dark:border-slate-800 dark:bg-slate-900"
        >
            <div class="flex items-center gap-2">
                <span class="text-xs font-medium text-slate-600 dark:text-slate-400">Preset</span>
                <div
                    role="group"
                    aria-label="Theme preset"
                    class="inline-flex rounded-md border border-slate-200 bg-slate-50 p-0.5 dark:border-slate-700 dark:bg-slate-800"
                >
                    <button
                        v-for="preset in PRESETS"
                        :key="preset"
                        type="button"
                        :aria-pressed="selectedPreset === preset"
                        class="rounded px-2.5 py-1 text-xs font-medium capitalize motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        :class="
                            selectedPreset === preset
                                ? 'bg-white text-slate-900 shadow-xs dark:bg-slate-900 dark:text-slate-100'
                                : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-slate-100'
                        "
                        @click="selectedPreset = preset"
                    >
                        {{ preset }}
                    </button>
                </div>
            </div>

            <div class="flex items-center gap-2">
                <span class="text-xs font-medium text-slate-600 dark:text-slate-400">Density</span>
                <div
                    role="group"
                    aria-label="Form density"
                    class="inline-flex rounded-md border border-slate-200 bg-slate-50 p-0.5 dark:border-slate-700 dark:bg-slate-800"
                >
                    <button
                        v-for="density in DENSITIES"
                        :key="density"
                        type="button"
                        :aria-pressed="selectedDensity === density"
                        class="rounded px-2.5 py-1 text-xs font-medium capitalize motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        :class="
                            selectedDensity === density
                                ? 'bg-white text-slate-900 shadow-xs dark:bg-slate-900 dark:text-slate-100'
                                : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-slate-100'
                        "
                        @click="selectedDensity = density"
                    >
                        {{ density }}
                    </button>
                </div>
            </div>

            <FormBlankPrintButton
                :url="props.form.print?.blankUrl"
                :label="props.form.print?.label"
            />

            <button
                type="button"
                :aria-pressed="isDark"
                class="ms-auto inline-flex items-center gap-1.5 rounded-md border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700"
                @click="toggleDark"
            >
                <Sun v-if="isDark" class="size-3.5" aria-hidden="true" />
                <Moon v-else class="size-3.5" aria-hidden="true" />
                <span>{{ isDark ? 'Dark mode on' : 'Dark mode off' }}</span>
            </button>
        </section>

        <section
            class="rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800"
        >
            <FormRenderer :schema="props.form" :theme="themeOverride" />
        </section>
    </div>
</template>

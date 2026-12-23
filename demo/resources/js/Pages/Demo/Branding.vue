<script setup lang="ts">
import {
    FormBrandLogo,
    FormRenderer,
    useBranding,
    type FormBrandingSchema,
    type FormSchema,
} from '@eidos/laravel-forms';
import { Head, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, shallowRef, useTemplateRef, watch } from 'vue';
import DemoLayout from '../../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

interface BrandPreset {
    key: string;
    label: string;
    description?: string;
    primary?: string;
    branding?: FormBrandingSchema | null;
}

const props = defineProps<{
    form?: FormSchema | null;
    branding?: FormBrandingSchema | null;
    activePreset?: string | null;
    presets?: BrandPreset[] | null;
}>();

const SVG_INDIGO_LOGO =
    'data:image/svg+xml;charset=utf-8,' +
    encodeURIComponent(
        '<svg xmlns="http://www.w3.org/2000/svg" width="140" height="32" viewBox="0 0 140 32"><rect width="32" height="32" rx="8" fill="#4f46e5"/><circle cx="16" cy="16" r="6" fill="#ffffff"/><text x="42" y="21" font-family="system-ui,sans-serif" font-size="14" font-weight="600" fill="#0f172a">Eidos Forms</text></svg>',
    );

const SVG_TEAL_LOGO =
    'data:image/svg+xml;charset=utf-8,' +
    encodeURIComponent(
        '<svg xmlns="http://www.w3.org/2000/svg" width="140" height="32" viewBox="0 0 140 32"><rect width="32" height="32" rx="8" fill="#0f766e"/><path d="M10 16l4 4 8-8" stroke="#ffffff" stroke-width="2.5" fill="none" stroke-linecap="round"/><text x="42" y="21" font-family="system-ui,sans-serif" font-size="14" font-weight="600" fill="#0f172a">Harbor Care</text></svg>',
    );

const BUILT_IN_PRESETS: readonly BrandPreset[] = [
    {
        key: 'indigo',
        label: 'Civic Indigo',
        branding: {
            logo: {
                url: SVG_INDIGO_LOGO,
                alt: 'Eidos Forms logo',
                height: 32,
            },
            fontFamily: 'system-ui',
            cssVars: {
                '--color-fb-primary': 'oklch(0.511 0.262 276.966)',
                '--color-fb-primary-foreground': 'oklch(0.985 0 0)',
                '--color-fb-ring': 'oklch(0.585 0.233 277.117)',
                '--radius-fb-input': '0.5rem',
                '--radius-fb-card': '0.75rem',
            },
            cssVarsDark: {
                '--color-fb-primary': 'oklch(0.673 0.182 276.935)',
                '--color-fb-primary-foreground': 'oklch(0.145 0 0)',
            },
            contrastReport: {
                pass: true,
                pairs: [
                    {
                        fg: 'oklch(0.985 0 0)',
                        bg: 'oklch(0.511 0.262 276.966)',
                        ratio: 6.29,
                        required: 4.5,
                        pass: true,
                    },
                    {
                        fg: 'oklch(0.145 0 0)',
                        bg: 'oklch(0.673 0.182 276.935)',
                        ratio: 7.42,
                        required: 4.5,
                        pass: true,
                    },
                ],
            },
        },
    },
    {
        key: 'teal',
        label: 'Harbor Teal',
        branding: {
            logo: {
                url: SVG_TEAL_LOGO,
                alt: 'Harbor Care logo',
                height: 32,
            },
            fontFamily: 'Georgia',
            cssVars: {
                '--color-fb-primary': 'oklch(0.495 0.095 186)',
                '--color-fb-primary-foreground': 'oklch(0.985 0 0)',
                '--color-fb-ring': 'oklch(0.555 0.105 186)',
                '--radius-fb-input': '0.375rem',
                '--radius-fb-card': '0.5rem',
            },
            cssVarsDark: {
                '--color-fb-primary': 'oklch(0.71 0.11 186)',
                '--color-fb-primary-foreground': 'oklch(0.145 0 0)',
            },
            contrastReport: {
                pass: true,
                pairs: [
                    {
                        fg: 'oklch(0.985 0 0)',
                        bg: 'oklch(0.495 0.095 186)',
                        ratio: 5.42,
                        required: 4.5,
                        pass: true,
                    },
                    {
                        fg: 'oklch(0.145 0 0)',
                        bg: 'oklch(0.71 0.11 186)',
                        ratio: 8.15,
                        required: 4.5,
                        pass: true,
                    },
                ],
            },
        },
    },
    {
        key: 'slate',
        label: 'Sharp Slate',
        branding: {
            logo: null,
            fontFamily: 'system-ui',
            cssVars: {
                '--color-fb-primary': 'oklch(0.279 0.041 260.031)',
                '--color-fb-primary-foreground': 'oklch(0.985 0 0)',
                '--color-fb-ring': 'oklch(0.446 0.043 257.281)',
                '--radius-fb-input': '0.125rem',
                '--radius-fb-card': '0.25rem',
            },
            cssVarsDark: {
                '--color-fb-primary': 'oklch(0.929 0.013 255.508)',
                '--color-fb-primary-foreground': 'oklch(0.208 0.042 265.755)',
            },
            contrastReport: {
                pass: true,
                pairs: [
                    {
                        fg: 'oklch(0.985 0 0)',
                        bg: 'oklch(0.279 0.041 260.031)',
                        ratio: 13.8,
                        required: 4.5,
                        pass: true,
                    },
                ],
            },
        },
    },
];

const availablePresets = computed<readonly BrandPreset[]>(() => {
    if (props.presets && props.presets.length > 0) {
        return props.presets;
    }
    if (props.branding) {
        return [{ key: 'server', label: 'Active tenant', branding: props.branding }, ...BUILT_IN_PRESETS];
    }
    return BUILT_IN_PRESETS;
});

const selectedPresetKey = shallowRef<string>(
    props.activePreset ?? availablePresets.value[0]?.key ?? 'indigo',
);
const isSwitchingPreset = shallowRef<boolean>(false);
const switchError = shallowRef<string | null>(null);
const previewRef = useTemplateRef<HTMLElement>('previewEl');
let disposed = false;
let activePresetRequestId = 0;

onBeforeUnmount(() => {
    disposed = true;
});

watch(
    () => props.activePreset,
    (next) => {
        if (next) {
            selectedPresetKey.value = next;
        }
    },
);

const activeBranding = computed<FormBrandingSchema | null>(() => {
    const match = availablePresets.value.find(
        (preset) => preset.key === selectedPresetKey.value,
    );
    if (match?.branding) {
        return match.branding;
    }
    if (
        props.branding &&
        (!props.activePreset || selectedPresetKey.value === props.activePreset)
    ) {
        return props.branding;
    }
    const builtIn = BUILT_IN_PRESETS.find(
        (preset) => preset.key === selectedPresetKey.value,
    );
    return (
        builtIn?.branding ??
        props.branding ??
        availablePresets.value[0]?.branding ??
        BUILT_IN_PRESETS[0]?.branding ??
        null
    );
});

function selectPreset(preset: BrandPreset): void {
    if (preset.key === selectedPresetKey.value) {
        return;
    }
    switchError.value = null;
    if (preset.branding || typeof window === 'undefined') {
        selectedPresetKey.value = preset.key;
        return;
    }
    activePresetRequestId += 1;
    const requestId = activePresetRequestId;
    isSwitchingPreset.value = true;
    router.get(
        window.location.pathname,
        { preset: preset.key },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['form', 'activePreset', 'branding'],
            onSuccess: () => {
                if (!disposed && requestId === activePresetRequestId) {
                    selectedPresetKey.value = props.activePreset ?? preset.key;
                }
            },
            onError: () => {
                if (!disposed && requestId === activePresetRequestId) {
                    switchError.value = `Could not load brand preset "${preset.label}". Please try again.`;
                }
            },
            onFinish: () => {
                if (!disposed && requestId === activePresetRequestId) {
                    isSwitchingPreset.value = false;
                }
            },
        },
    );
}

const brandState = useBranding({
    branding: () => activeBranding.value,
    rootEl: () => previewRef.value,
});

const activeTokenEntries = computed<Array<[string, string]>>(() =>
    Object.entries(brandState.cssVars.value),
);
</script>

<template>
    <Head title="Branding" />

    <div class="space-y-8">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div class="space-y-2">
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                    Branding
                </h1>
                <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                    Runtime branding tokens filtered strictly to allowlisted OKLCH colors, bounded
                    radii, sanitized font families, and <code class="font-mono text-xs">&lt;img&gt;</code>-only
                    logos (SVG is never inlined).
                </p>
            </div>

            <div
                role="group"
                aria-label="Brand preset"
                :aria-busy="isSwitchingPreset ? 'true' : undefined"
                class="inline-flex flex-wrap rounded-md border border-slate-200 bg-slate-50 p-0.5 dark:border-slate-700 dark:bg-slate-800"
            >
                <button
                    v-for="preset in availablePresets"
                    :key="preset.key"
                    type="button"
                    :title="preset.description"
                    :aria-pressed="selectedPresetKey === preset.key"
                    class="fb-touch-target rounded px-3 py-1.5 text-xs font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    :class="
                        selectedPresetKey === preset.key
                            ? 'bg-white text-slate-900 shadow-xs dark:bg-slate-900 dark:text-slate-100'
                            : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-slate-100'
                    "
                    @click="selectPreset(preset)"
                >
                    {{ preset.label }}
                </button>
            </div>
        </header>

        <p
            v-if="switchError"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/50 bg-fb-danger/10 px-4 py-2.5 text-xs text-fb-foreground"
        >
            {{ switchError }}
        </p>

        <section
            ref="previewEl"
            aria-labelledby="branding-preview-heading"
            :aria-busy="isSwitchingPreset ? 'true' : undefined"
            :style="brandState.rootStyle.value"
            class="space-y-5 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-5 sm:p-6"
        >
            <div class="flex flex-wrap items-center justify-between gap-4 border-b border-fb-border-subtle pb-4">
                <div class="flex items-center gap-3">
                    <div
                        v-if="brandState.logo.value"
                        class="inline-flex items-center rounded-lg bg-white px-3 py-1.5 shadow-xs ring-1 ring-slate-900/10 dark:ring-white/10"
                    >
                        <FormBrandLogo :logo="brandState.logo.value" :above-fold="true" />
                    </div>
                    <span
                        v-else
                        class="text-sm font-semibold text-fb-foreground"
                    >
                        Text-only brand header
                    </span>
                </div>
                <h2
                    id="branding-preview-heading"
                    class="text-sm font-medium text-fb-muted"
                >
                    Scoped runtime theme preview
                </h2>
            </div>

            <FormRenderer
                v-if="props.form"
                :schema="props.form"
                :base-heading-level="3"
            />

            <div v-else class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div class="space-y-1.5">
                    <label
                        for="brand-sample-name"
                        class="block text-sm font-medium text-fb-foreground"
                    >
                        Applicant name
                    </label>
                    <input
                        id="brand-sample-name"
                        type="text"
                        placeholder="Alex Morgan"
                        class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    />
                </div>
                <div class="space-y-1.5">
                    <label
                        for="brand-sample-email"
                        class="block text-sm font-medium text-fb-foreground"
                    >
                        Work email
                    </label>
                    <input
                        id="brand-sample-email"
                        type="email"
                        placeholder="alex@example.org"
                        class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    />
                </div>
                <div class="flex flex-wrap items-center gap-3 sm:col-span-2">
                    <button
                        type="button"
                        class="fb-touch-target rounded-[var(--radius-fb-input)] bg-fb-primary px-4 py-2 text-sm font-medium text-fb-primary-foreground hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2"
                    >
                        Primary action
                    </button>
                    <button
                        type="button"
                        class="fb-touch-target rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-4 py-2 text-sm font-medium text-fb-foreground hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    >
                        Secondary action
                    </button>
                </div>
            </div>
        </section>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <section
                aria-labelledby="branding-tokens-heading"
                class="space-y-3 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
            >
                <h2
                    id="branding-tokens-heading"
                    class="text-base font-semibold text-slate-900 dark:text-slate-100"
                >
                    Sanitized CSS variables
                </h2>
                <dl class="divide-y divide-slate-100 text-xs dark:divide-slate-800">
                    <div
                        v-for="[token, value] in activeTokenEntries"
                        :key="token"
                        class="flex flex-wrap items-center justify-between gap-2 py-2"
                    >
                        <dt class="font-mono text-slate-600 dark:text-slate-400">{{ token }}</dt>
                        <dd class="font-mono font-medium text-slate-900 dark:text-slate-100">
                            {{ value }}
                        </dd>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <dt class="font-mono text-slate-600 dark:text-slate-400">font-family</dt>
                        <dd class="font-mono font-medium text-slate-900 dark:text-slate-100">
                            {{ brandState.fontFamily.value ?? 'inherited' }}
                        </dd>
                    </div>
                </dl>
            </section>

            <section
                aria-labelledby="branding-contrast-heading"
                class="space-y-3 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
            >
                <h2
                    id="branding-contrast-heading"
                    class="text-base font-semibold text-slate-900 dark:text-slate-100"
                >
                    WCAG contrast report
                </h2>

                <div
                    v-if="brandState.contrastReport.value"
                    class="overflow-x-auto"
                >
                    <table class="min-w-full border-collapse text-start text-xs">
                        <caption class="sr-only">Computed foreground and background contrast ratios</caption>
                        <thead class="border-b border-slate-200 text-slate-500 dark:border-slate-800 dark:text-slate-400">
                            <tr>
                                <th scope="col" class="py-2 pe-3 text-start font-medium">Foreground</th>
                                <th scope="col" class="py-2 pe-3 text-start font-medium">Background</th>
                                <th scope="col" class="py-2 pe-3 text-end font-medium">Ratio</th>
                                <th scope="col" class="py-2 text-end font-medium">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr
                                v-for="(pair, idx) in brandState.contrastReport.value.pairs"
                                :key="`${pair.fg}-${pair.bg}-${idx}`"
                            >
                                <td class="py-2 pe-3 font-mono text-slate-700 dark:text-slate-300">
                                    {{ pair.fg }}
                                </td>
                                <td class="py-2 pe-3 font-mono text-slate-700 dark:text-slate-300">
                                    {{ pair.bg }}
                                </td>
                                <td class="py-2 pe-3 text-end tabular-nums text-slate-900 dark:text-slate-100">
                                    {{ pair.ratio.toFixed(2) }}:1
                                </td>
                                <td class="py-2 text-end">
                                    <span
                                        class="rounded-full border px-2 py-0.5 font-medium"
                                        :class="
                                            pair.pass
                                                ? 'border-fb-success/50 bg-fb-success/10 text-fb-foreground'
                                                : 'border-fb-danger/50 bg-fb-danger/10 text-fb-danger'
                                        "
                                    >
                                        {{ pair.pass ? 'Pass' : 'Fail' }}
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <p v-else class="text-xs text-slate-500 dark:text-slate-400">
                    No contrast report was supplied for this brand configuration.
                </p>
            </section>
        </div>
    </div>
</template>

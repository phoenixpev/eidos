<script lang="ts">
import type {
    Density,
    PlaygroundFieldEntry,
    PlaygroundPayload,
    PlaygroundRegisteredFormSummary,
    PlaygroundVisualState,
    ThemePreset,
} from '../../types';

export type {
    PlaygroundFieldEntry,
    PlaygroundPayload,
    PlaygroundRegisteredFormSummary,
    PlaygroundVisualState,
};
</script>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, shallowRef, useTemplateRef, watch } from 'vue';
import {
    provideFormBuilderPlugin,
    useFormBuilderRegistry,
} from '../../composables/context';
import { cn } from '../../engine/cn';
import { cloneValue } from '../../engine/path';
import { REDACTED_MASK, redactValues } from '../../engine/redact';
import { DENSITY_CLASSES, THEME_PRESET_CLASSES } from '../../engine/theme';
import { MULTI_VALUE_COMPONENTS } from '../../registry/constants';
import type { FormBuilderRegistry, ThemeConfig } from '../../types';

type CategoryFilter = 'all' | 'built_in' | 'custom';

const DEFAULT_THEMES: readonly ThemePreset[] = ['default', 'minimal', 'bordered'];
const DEFAULT_DENSITIES: readonly Density[] = ['compact', 'comfortable', 'spacious'];
const DEFAULT_STATES: readonly PlaygroundVisualState[] = [
    'default',
    'filled',
    'disabled',
    'readonly',
    'loading',
    'warning',
    'error',
];

const STATE_BADGE_CLASSES: Record<PlaygroundVisualState, string> = {
    default: 'bg-fb-surface-muted text-fb-foreground',
    filled: 'bg-fb-primary/15 text-fb-primary',
    disabled: 'bg-fb-surface-muted text-fb-muted',
    readonly: 'bg-fb-surface-muted text-fb-muted',
    loading: 'bg-fb-primary/15 text-fb-primary',
    warning: 'bg-fb-warning/15 text-fb-warning',
    error: 'bg-fb-danger/15 text-fb-danger',
};

const props = defineProps<{
    payload: PlaygroundPayload;
}>();

const parentRegistry = useFormBuilderRegistry();

const availableThemes = computed<readonly ThemePreset[]>(() =>
    props.payload.themes.length > 0 ? props.payload.themes : DEFAULT_THEMES,
);
const availableDensities = computed<readonly Density[]>(() =>
    props.payload.densities.length > 0 ? props.payload.densities : DEFAULT_DENSITIES,
);
const availableStates = computed<readonly PlaygroundVisualState[]>(() =>
    props.payload.states.length > 0 ? props.payload.states : DEFAULT_STATES,
);

const searchQuery = shallowRef<string>('');
const selectedCategory = shallowRef<CategoryFilter>('all');
const selectedTheme = shallowRef<ThemePreset>(availableThemes.value[0] ?? 'default');
const selectedDensity = shallowRef<Density>(availableDensities.value[1] ?? availableDensities.value[0] ?? 'comfortable');
const selectedState = shallowRef<'all' | PlaygroundVisualState>('all');
const darkPreview = shallowRef<boolean>(false);

// Scoped reactive theme override so previewed built-in fields update live without mutating global registry.
const previewTheme = reactive<ThemeConfig>({
    preset: selectedTheme.value,
    density: selectedDensity.value,
    labelPosition: parentRegistry.theme.labelPosition,
    errorDisplay: { ...parentRegistry.theme.errorDisplay },
    baseHeadingLevel: parentRegistry.theme.baseHeadingLevel,
});

watch(
    [selectedTheme, selectedDensity],
    ([preset, density]) => {
        previewTheme.preset = preset;
        previewTheme.density = density;
    },
    { immediate: true },
);

const scopedRegistry: FormBuilderRegistry = {
    components: parentRegistry.components,
    fields: parentRegistry.fields,
    display: parentRegistry.display,
    layouts: parentRegistry.layouts,
    actions: parentRegistry.actions,
    autosaveDrivers: parentRegistry.autosaveDrivers,
    mapAdapters: parentRegistry.mapAdapters,
    iconResolver: parentRegistry.iconResolver,
    theme: previewTheme,
    registerComponent: (name, component) => parentRegistry.registerComponent(name, component),
    registerField: (name, component) => parentRegistry.registerField(name, component),
    registerDisplay: (name, component) => parentRegistry.registerDisplay(name, component),
    registerLayout: (name, component) => parentRegistry.registerLayout(name, component),
    registerAction: (name, component) => parentRegistry.registerAction(name, component),
    registerAutosaveDriver: (name, driver) => parentRegistry.registerAutosaveDriver(name, driver),
    registerMapAdapter: (name, adapter) => parentRegistry.registerMapAdapter(name, adapter),
    resolveComponent: (name) => parentRegistry.resolveComponent(name),
    resolveField: (name) => parentRegistry.resolveField(name),
    resolveDisplay: (name) => parentRegistry.resolveDisplay(name),
    resolveLayout: (name) => parentRegistry.resolveLayout(name),
    resolveAction: (name) => parentRegistry.resolveAction(name),
    resolveAutosaveDriver: (name) => parentRegistry.resolveAutosaveDriver(name),
    resolveMapAdapter: (name) => parentRegistry.resolveMapAdapter(name),
    resolveIcon: (name) => parentRegistry.resolveIcon(name),
};

provideFormBuilderPlugin({ registry: scopedRegistry });

const localValues = reactive<Record<string, unknown>>({});
const searchInputEl = useTemplateRef<HTMLInputElement>('searchInputEl');
const playgroundReady = shallowRef<boolean>(false);
let isUnmounted = false;

onMounted(() => {
    if (typeof window !== 'undefined') {
        const params = new URLSearchParams(window.location.search);
        const qParam = params.get('q');
        if (qParam !== null) {
            searchQuery.value = qParam;
        }
        const categoryParam = params.get('category');
        if (categoryParam === 'all' || categoryParam === 'built_in' || categoryParam === 'custom') {
            selectedCategory.value = categoryParam;
        }
        const stateParam = params.get('state');
        if (stateParam === 'all') {
            selectedState.value = 'all';
        } else if (
            stateParam !== null &&
            availableStates.value.includes(stateParam as PlaygroundVisualState)
        ) {
            selectedState.value = stateParam as PlaygroundVisualState;
        }
        const themeParam = params.get('theme');
        if (
            themeParam !== null &&
            availableThemes.value.includes(themeParam as ThemePreset)
        ) {
            selectedTheme.value = themeParam as ThemePreset;
        }
        const densityParam = params.get('density');
        if (
            densityParam !== null &&
            availableDensities.value.includes(densityParam as Density)
        ) {
            selectedDensity.value = densityParam as Density;
        }
        const darkParam = params.get('dark');
        if (darkParam === '1' || darkParam === 'true') {
            darkPreview.value = true;
        } else if (darkParam === '0' || darkParam === 'false') {
            darkPreview.value = false;
        }
    }
    playgroundReady.value = true;
});

onBeforeUnmount(() => {
    isUnmounted = true;
});

function cellKey(entryKey: string, state: PlaygroundVisualState): string {
    return `${entryKey}::${state}`;
}

function getEmptyValue(entry: PlaygroundFieldEntry): unknown {
    const isMulti =
        MULTI_VALUE_COMPONENTS.has(entry.schema.component) ||
        entry.schema.props.multiple === true;
    if (isMulti) {
        return [];
    }
    if (entry.schema.component === 'checkbox' || entry.schema.component === 'toggle') {
        return false;
    }
    return null;
}

function getCellValue(entry: PlaygroundFieldEntry, state: PlaygroundVisualState): unknown {
    const key = cellKey(entry.key, state);
    if (Object.prototype.hasOwnProperty.call(localValues, key)) {
        return localValues[key];
    }
    if (state === 'default' || state === 'loading') {
        return getEmptyValue(entry);
    }
    return cloneValue(entry.sampleValue);
}

function setCellValue(entry: PlaygroundFieldEntry, state: PlaygroundVisualState, value: unknown): void {
    localValues[cellKey(entry.key, state)] = value;
}

function sanitizeDomId(raw: string): string {
    return raw.toLowerCase().replace(/[^a-z0-9_-]+/g, '-');
}

function getFieldDomId(entry: PlaygroundFieldEntry, state: PlaygroundVisualState): string {
    return `playground-${sanitizeDomId(entry.key)}-${state}`;
}

function resolveFieldComponent(componentName: string) {
    return parentRegistry.resolveField(componentName);
}

function getStatesForEntry(entry: PlaygroundFieldEntry): PlaygroundVisualState[] {
    const entryStates = entry.states.length > 0 ? entry.states : availableStates.value;
    if (selectedState.value === 'all') {
        return [...entryStates];
    }
    return entryStates.includes(selectedState.value) ? [selectedState.value] : [];
}

function formatSampleJson(entry: PlaygroundFieldEntry): string {
    if (entry.isSensitive || entry.schema.component === 'password') {
        return REDACTED_MASK;
    }
    const masked = redactValues(entry.sampleValue, []);
    try {
        return JSON.stringify(masked, null, 2);
    } catch {
        return String(masked);
    }
}

const filteredFields = computed<PlaygroundFieldEntry[]>(() => {
    const q = searchQuery.value.trim().toLowerCase();
    return props.payload.fields.filter((entry) => {
        if (selectedCategory.value !== 'all' && entry.category !== selectedCategory.value) {
            return false;
        }
        if (!q) {
            return true;
        }
        return (
            entry.key.toLowerCase().includes(q) ||
            entry.label.toLowerCase().includes(q) ||
            entry.className.toLowerCase().includes(q) ||
            entry.schema.component.toLowerCase().includes(q)
        );
    });
});

function resetFilters(): void {
    searchQuery.value = '';
    selectedCategory.value = 'all';
    selectedState.value = 'all';
    void nextTick(() => {
        if (isUnmounted) {
            return;
        }
        searchInputEl.value?.focus();
    });
}

const previewSurfaceClasses = computed<string>(() =>
    cn(
        'space-y-6 rounded-[var(--radius-fb-card)] border border-fb-border-subtle p-4 sm:p-6 motion-safe:transition-colors',
        THEME_PRESET_CLASSES[selectedTheme.value].root,
        darkPreview.value ? 'dark' : '',
    ),
);
</script>

<template>
    <div
        data-slot="field-playground"
        :data-playground-ready="playgroundReady ? 'true' : undefined"
        class="space-y-6"
    >
        <!-- Toolbar -->
        <section
            aria-label="Playground filters"
            class="flex flex-col gap-4 rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-4"
        >
            <div class="flex flex-wrap items-end gap-3">
                <label class="flex min-w-[14rem] flex-1 flex-col gap-1 text-xs font-medium text-fb-muted">
                    <span>Search fields</span>
                    <input
                        ref="searchInputEl"
                        v-model="searchQuery"
                        type="search"
                        placeholder="Filter by key, label, or class…"
                        data-slot="playground-search"
                        class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-sm text-fb-foreground placeholder:text-fb-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    />
                </label>

                <label class="flex flex-col gap-1 text-xs font-medium text-fb-muted">
                    <span>Category</span>
                    <select
                        v-model="selectedCategory"
                        data-slot="playground-category"
                        class="fb-touch-target rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1.5 text-sm text-fb-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-fb-ring"
                    >
                        <option value="all">All categories</option>
                        <option value="built_in">Built-in</option>
                        <option value="custom">Custom</option>
                    </select>
                </label>

                <label class="flex flex-col gap-1 text-xs font-medium text-fb-muted">
                    <span>State</span>
                    <select
                        v-model="selectedState"
                        data-slot="playground-state-filter"
                        class="fb-touch-target rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1.5 text-sm text-fb-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-fb-ring"
                    >
                        <option value="all">All states</option>
                        <option v-for="state in availableStates" :key="state" :value="state">
                            {{ state }}
                        </option>
                    </select>
                </label>
            </div>

            <div class="flex flex-wrap items-center gap-4">
                <div class="flex items-center gap-2">
                    <span class="text-xs font-medium text-fb-muted">Theme</span>
                    <div
                        role="group"
                        aria-label="Theme preset"
                        class="inline-flex rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted p-0.5"
                    >
                        <button
                            v-for="theme in availableThemes"
                            :key="theme"
                            type="button"
                            :aria-pressed="selectedTheme === theme"
                            :class="
                                cn(
                                    'fb-touch-target rounded px-2.5 py-1 text-xs font-medium capitalize motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                                    selectedTheme === theme
                                        ? 'bg-fb-surface text-fb-foreground shadow-xs'
                                        : 'text-fb-muted hover:text-fb-foreground',
                                )
                            "
                            @click="selectedTheme = theme"
                        >
                            {{ theme }}
                        </button>
                    </div>
                </div>

                <div class="flex items-center gap-2">
                    <span class="text-xs font-medium text-fb-muted">Density</span>
                    <div
                        role="group"
                        aria-label="Field density"
                        class="inline-flex rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted p-0.5"
                    >
                        <button
                            v-for="density in availableDensities"
                            :key="density"
                            type="button"
                            :aria-pressed="selectedDensity === density"
                            :class="
                                cn(
                                    'fb-touch-target rounded px-2.5 py-1 text-xs font-medium capitalize motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                                    selectedDensity === density
                                        ? 'bg-fb-surface text-fb-foreground shadow-xs'
                                        : 'text-fb-muted hover:text-fb-foreground',
                                )
                            "
                            @click="selectedDensity = density"
                        >
                            {{ density }}
                        </button>
                    </div>
                </div>

                <button
                    type="button"
                    data-slot="playground-dark-toggle"
                    :aria-pressed="darkPreview"
                    class="fb-touch-target ms-auto inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-xs font-medium text-fb-foreground hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    @click="darkPreview = !darkPreview"
                >
                    <span>{{ darkPreview ? 'Dark preview on' : 'Dark preview off' }}</span>
                </button>
            </div>
        </section>

        <!-- Scoped Preview Surface -->
        <div
            data-slot="playground-preview-surface"
            :data-theme-preset="selectedTheme"
            :data-density="selectedDensity"
            :class="previewSurfaceClasses"
        >
            <div class="flex items-center justify-between text-xs text-fb-muted">
                <span>
                    Showing <strong class="text-fb-foreground">{{ filteredFields.length }}</strong> of
                    {{ props.payload.fields.length }} field(s)
                </span>
                <span class="uppercase tracking-wide">env: {{ props.payload.environment }}</span>
            </div>

            <div
                v-if="filteredFields.length === 0"
                class="flex flex-col items-center justify-center gap-3 rounded-[var(--radius-fb-card)] border border-dashed border-fb-border py-12 text-center"
            >
                <p class="text-sm text-fb-muted">No fields match your current filters.</p>
                <button
                    type="button"
                    class="fb-touch-target rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-xs font-medium text-fb-foreground hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    @click="resetFilters"
                >
                    Reset filters
                </button>
            </div>

            <div v-else class="space-y-6">
                <article
                    v-for="entry in filteredFields"
                    :key="entry.key"
                    :data-slot="`playground-field-${entry.key}`"
                    :data-playground-field="entry.key"
                    :class="cn('space-y-4', THEME_PRESET_CLASSES[selectedTheme].card, DENSITY_CLASSES[selectedDensity].sectionPadding)"
                >
                    <header class="flex flex-wrap items-start justify-between gap-2 border-b border-fb-border-subtle pb-3">
                        <div class="min-w-0">
                            <h2 class="text-sm font-semibold text-fb-foreground">
                                {{ entry.label }}
                            </h2>
                            <p class="truncate font-mono text-[11px] text-fb-muted">
                                {{ entry.className }}
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5 text-[11px]">
                            <span class="rounded-full bg-fb-surface-muted px-2 py-0.5 font-medium text-fb-foreground">
                                {{ entry.category === 'built_in' ? 'Built-in' : 'Custom' }}
                            </span>
                            <span class="rounded-full border border-fb-border-subtle px-2 py-0.5 font-mono text-fb-muted">
                                {{ entry.schema.component }}
                            </span>
                            <span
                                v-if="entry.isSensitive || entry.schema.component === 'password'"
                                class="rounded-full bg-fb-warning/15 px-2 py-0.5 font-medium text-fb-warning"
                            >
                                Sensitive
                            </span>
                        </div>
                    </header>

                    <div
                        v-if="!resolveFieldComponent(entry.schema.component)"
                        role="note"
                        data-slot="playground-unregistered-badge"
                        class="rounded-[var(--radius-fb-input)] border border-fb-warning/40 bg-fb-warning/10 px-3 py-2 text-xs text-fb-foreground"
                    >
                        Unregistered Vue component:
                        <strong class="font-mono">{{ entry.schema.component }}</strong>.
                        Register it via <span class="font-mono">createFormBuilder({ fields })</span> to preview interactively.
                    </div>

                    <div v-else class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div
                            v-for="state in getStatesForEntry(entry)"
                            :key="`${entry.key}-${state}`"
                            :data-playground-state="state"
                            class="space-y-2 rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface p-3"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <span
                                    :class="
                                        cn(
                                            'rounded px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide',
                                            STATE_BADGE_CLASSES[state],
                                        )
                                    "
                                >
                                    {{ state }}
                                </span>
                                <span
                                    v-if="entry.schema.component === 'hidden'"
                                    class="text-[10px] text-fb-muted"
                                >
                                    Hidden input (no visible control)
                                </span>
                            </div>

                            <component
                                :is="resolveFieldComponent(entry.schema.component)"
                                :id="getFieldDomId(entry, state)"
                                :field="entry.schema"
                                :model-value="getCellValue(entry, state)"
                                :errors="state === 'error' ? ['Sample validation error message.'] : []"
                                :warnings="state === 'warning' ? ['Sample warning message for preview.'] : []"
                                :disabled="state === 'disabled'"
                                :readonly="state === 'readonly'"
                                :required="entry.schema.required"
                                :loading="state === 'loading'"
                                @update:model-value="setCellValue(entry, state, $event)"
                            />
                        </div>
                    </div>

                    <details class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/50 px-3 py-2 text-xs">
                        <summary class="cursor-pointer font-medium text-fb-muted hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring">
                            Sample JSON
                        </summary>
                        <pre
                            data-slot="playground-sample-json"
                            class="mt-2 overflow-x-auto font-mono text-[11px] leading-relaxed text-fb-foreground"
                        >{{ formatSampleJson(entry) }}</pre>
                    </details>
                </article>
            </div>
        </div>

        <!-- Registered Forms Summary -->
        <section
            v-if="props.payload.registeredForms.length > 0"
            aria-label="Registered forms"
            class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-4"
        >
            <h2 class="text-sm font-semibold text-fb-foreground">Registered Forms</h2>
            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-start text-xs">
                    <thead class="border-b border-fb-border-subtle text-fb-muted">
                        <tr>
                            <th scope="col" class="px-2.5 py-2 text-start font-semibold">Key</th>
                            <th scope="col" class="px-2.5 py-2 text-start font-semibold">ID</th>
                            <th scope="col" class="px-2.5 py-2 text-start font-semibold">Version</th>
                            <th scope="col" class="px-2.5 py-2 text-start font-semibold">Fields</th>
                            <th scope="col" class="px-2.5 py-2 text-start font-semibold">Deprecated</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-fb-border-subtle">
                        <tr v-for="formSummary in props.payload.registeredForms" :key="formSummary.key">
                            <td class="px-2.5 py-2 font-mono text-fb-foreground">{{ formSummary.key }}</td>
                            <td class="px-2.5 py-2 font-mono text-fb-muted">{{ formSummary.id }}</td>
                            <td class="px-2.5 py-2 text-fb-foreground">v{{ formSummary.version }}</td>
                            <td class="px-2.5 py-2 text-fb-foreground">{{ formSummary.fieldCount }}</td>
                            <td
                                :class="
                                    cn(
                                        'px-2.5 py-2 font-medium',
                                        formSummary.deprecatedCount > 0 ? 'text-fb-warning' : 'text-fb-muted',
                                    )
                                "
                            >
                                {{ formSummary.deprecatedCount }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>

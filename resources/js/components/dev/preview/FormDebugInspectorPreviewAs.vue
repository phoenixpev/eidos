<script setup lang="ts">
import {
    ComboboxAnchor,
    ComboboxContent,
    ComboboxEmpty,
    ComboboxGroup,
    ComboboxInput,
    ComboboxItem,
    ComboboxItemIndicator,
    ComboboxLabel,
    ComboboxPortal,
    ComboboxRoot,
    ComboboxTrigger,
    ComboboxViewport,
} from 'reka-ui';
import {
    computed,
    onBeforeUnmount,
    readonly,
    shallowRef,
    useId,
    watch,
} from 'vue';
import { useOptionalFormRuntime } from '../../../composables/context';
import { usePreviewAs, type UsePreviewAsReturn } from '../../../composables/usePreviewAs';
import { cn } from '../../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../../engine/theme';
import type {
    PreviewAsChangedEventPayload,
    PreviewSubjectOption,
    PreviewTarget,
} from '../../../types/dev-tooling';
import type { FormBuilderRuntime } from '../../../types/runtime';

const SEARCH_DEBOUNCE_MS = 250;

const props = withDefaults(
    defineProps<{
        runtime?: FormBuilderRuntime | null;
        controller?: UsePreviewAsReturn | null;
        endpoint?: string | null;
        subjectsEndpoint?: string | null;
        personas?: readonly PreviewSubjectOption[];
        allowRealUsers?: boolean;
    }>(),
    {
        runtime: null,
        controller: null,
        endpoint: null,
        subjectsEndpoint: null,
        personas: () => [],
        allowRealUsers: true,
    },
);

const emit = defineEmits<{
    'preview-as-changed': [payload: PreviewAsChangedEventPayload];
    'focus-field': [path: string];
}>();

const injectedRuntime = useOptionalFormRuntime();
const effectiveRuntime = computed<FormBuilderRuntime | null>(
    () => props.runtime ?? injectedRuntime,
);
const inputId = useId();
const labelId = `${inputId}-label`;

const noopRef = readonly(shallowRef<string | null>(null));
const noopBoolRef = readonly(shallowRef(false));
const noopSubjectsRef = readonly(shallowRef<readonly PreviewSubjectOption[]>([]));
const noopDiffRef = readonly(shallowRef(null));
const noopSchemaRef = readonly(shallowRef(null));

const fallbackController: UsePreviewAsReturn = {
    personas: computed(() => props.personas),
    allowRealUsers: computed(() => props.allowRealUsers),
    subjects: noopSubjectsRef,
    searching: noopBoolRef,
    loading: noopBoolRef,
    active: noopBoolRef,
    isReadOnlyPreview: computed(() => false),
    targetKey: noopRef,
    targetLabel: noopRef,
    previewToken: noopRef,
    previewSchema: noopSchemaRef,
    diff: noopDiffRef,
    error: readonly(shallowRef<string | null>('Preview-as requires an active form runtime.')),
    errorCode: readonly(shallowRef<string | null>('preview_invalid_target')),
    searchSubjects: async () => [],
    start: async () => null,
    exit: () => undefined,
};

const internalController =
    props.controller ??
    (effectiveRuntime.value
        ? usePreviewAs(effectiveRuntime.value, {
              endpoint: () => props.endpoint,
              subjectsEndpoint: () => props.subjectsEndpoint,
              personas: () => props.personas,
              allowRealUsers: () => props.allowRealUsers,
              onPreviewChange: (payload) => emit('preview-as-changed', payload),
          })
        : fallbackController);

const preview = computed<UsePreviewAsReturn>(() => props.controller ?? internalController);

const comboOpen = shallowRef(false);
const searchText = shallowRef('');
const selectedValue = shallowRef<string>('');
let searchTimer: ReturnType<typeof setTimeout> | null = null;
let isUnmounted = false;

onBeforeUnmount(() => {
    isUnmounted = true;
    if (searchTimer !== null) {
        clearTimeout(searchTimer);
        searchTimer = null;
    }
});

interface PickerOption {
    encodedValue: string;
    kind: 'persona' | 'subject';
    id: string;
    label: string;
    description?: string;
}

const personaOptions = computed<PickerOption[]>(() =>
    preview.value.personas.value.map((persona) => ({
        encodedValue: `persona:${persona.id}`,
        kind: 'persona',
        id: persona.id,
        label: persona.label,
        description: persona.description,
    })),
);

const subjectOptions = computed<PickerOption[]>(() =>
    preview.value.subjects.value.map((subject) => ({
        encodedValue: `subject:${subject.id}`,
        kind: 'subject',
        id: subject.id,
        label: subject.label,
        description: subject.description,
    })),
);

const allOptions = computed<PickerOption[]>(() => [
    ...personaOptions.value,
    ...subjectOptions.value,
]);

const selectedOption = computed<PickerOption | null>(
    () => allOptions.value.find((opt) => opt.encodedValue === selectedValue.value) ?? null,
);

const canSearchRealUsers = computed<boolean>(
    () => preview.value.allowRealUsers.value && Boolean(props.subjectsEndpoint),
);

const hasAnyDiff = computed<boolean>(() => {
    const diff = preview.value.diff.value;
    if (!diff) {
        return false;
    }
    return (
        diff.hiddenForSubject.length > 0 ||
        diff.visibleOnlyForSubject.length > 0 ||
        diff.readonlyForSubject.length > 0 ||
        Object.keys(diff.featureDifferences).length > 0 ||
        (diff.notes?.length ?? 0) > 0
    );
});

const featureDiffEntries = computed<Array<{ key: string; viewer: string; subject: string }>>(() => {
    const diffs = preview.value.diff.value?.featureDifferences ?? {};
    return Object.entries(diffs).map(([key, pair]) => ({
        key,
        viewer: formatValue(pair.viewer),
        subject: formatValue(pair.subject),
    }));
});

function formatValue(value: unknown): string {
    if (value === undefined) {
        return 'undefined';
    }
    if (value === null) {
        return 'null';
    }
    if (typeof value === 'string') {
        return value;
    }
    try {
        return JSON.stringify(value);
    } catch {
        return String(value);
    }
}

function formatDisplayValue(value: unknown): string {
    if (typeof value !== 'string') {
        return '';
    }
    return allOptions.value.find((opt) => opt.encodedValue === value)?.label ?? '';
}

function handleModelUpdate(value: unknown): void {
    selectedValue.value = typeof value === 'string' ? value : '';
}

watch(searchText, (query) => {
    if (!canSearchRealUsers.value) {
        return;
    }
    if (searchTimer !== null) {
        clearTimeout(searchTimer);
    }
    const trimmed = query.trim();
    if (trimmed.length === 0) {
        return;
    }
    searchTimer = setTimeout(() => {
        searchTimer = null;
        if (!isUnmounted) {
            void preview.value.searchSubjects(trimmed);
        }
    }, SEARCH_DEBOUNCE_MS);
});

function buildTarget(option: PickerOption): PreviewTarget {
    if (option.kind === 'persona') {
        return { persona: option.id };
    }
    return { subjectId: option.id };
}

async function handleStartPreview(): Promise<void> {
    const option = selectedOption.value;
    if (!option || preview.value.loading.value) {
        return;
    }
    await preview.value.start(buildTarget(option), option.label);
}

function handleExitPreview(): void {
    preview.value.exit();
}

function handleFocusField(path: string): void {
    emit('focus-field', path);
}
</script>

<template>
    <div class="space-y-3" data-slot="preview-as-panel">
        <!-- Read-only preview banner -->
        <div
            v-if="preview.active.value"
            role="status"
            aria-live="polite"
            data-slot="preview-banner"
            class="flex flex-wrap items-center justify-between gap-2 rounded-[var(--radius-fb-input)] border border-fb-warning/60 bg-fb-warning/15 px-3 py-2 text-xs text-fb-foreground"
        >
            <div class="min-w-0 space-y-0.5">
                <p class="font-semibold">
                    Previewing as {{ preview.targetLabel.value ?? 'subject' }} — read-only. Submissions disabled.
                </p>
                <p class="text-[11px] text-fb-muted">
                    Feature flags evaluated in isolation. Local edits are discarded on exit.
                </p>
            </div>
            <button
                type="button"
                data-form-action="preview-exit"
                :class="
                    cn(
                        'fb-touch-target inline-flex shrink-0 items-center rounded-[var(--radius-fb-input)] px-2.5 py-1 text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                        ACTION_VARIANT_CLASSES.outline,
                    )
                "
                @click="handleExitPreview"
            >
                Exit preview
            </button>
        </div>

        <!-- Subject picker -->
        <div class="space-y-1.5">
            <label :id="labelId" :for="inputId" class="block text-xs font-medium text-fb-foreground">
                Preview as persona or user
            </label>
            <div class="flex flex-wrap items-center gap-2">
                <div class="min-w-[12rem] flex-1">
                    <ComboboxRoot
                        v-model:open="comboOpen"
                        :model-value="selectedValue"
                        :ignore-filter="canSearchRealUsers"
                        @update:model-value="handleModelUpdate"
                    >
                        <ComboboxAnchor class="relative flex w-full items-center">
                            <ComboboxInput
                                :id="inputId"
                                v-model="searchText"
                                :display-value="formatDisplayValue"
                                :aria-labelledby="labelId"
                                placeholder="Choose persona or search users…"
                                class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface py-1.5 ps-2.5 pe-8 text-xs text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            />
                            <ComboboxTrigger
                                type="button"
                                aria-label="Toggle preview subjects"
                                class="fb-touch-target absolute end-1 inline-flex items-center justify-center rounded p-1 text-fb-muted hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            >
                                <svg
                                    v-if="preview.searching.value"
                                    aria-hidden="true"
                                    class="size-3.5 motion-safe:animate-spin"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                >
                                    <path d="M21 12a9 9 0 1 1-6.219-8.56" />
                                </svg>
                                <svg
                                    v-else
                                    aria-hidden="true"
                                    class="size-3.5"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                >
                                    <path d="m6 9 6 6 6-6" />
                                </svg>
                            </ComboboxTrigger>
                        </ComboboxAnchor>

                        <ComboboxPortal>
                            <ComboboxContent
                                position="popper"
                                :side-offset="4"
                                class="z-[70] max-h-64 w-[var(--reka-combobox-trigger-width)] min-w-52 overflow-hidden rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface text-fb-foreground shadow-lg"
                            >
                                <ComboboxViewport class="max-h-56 overflow-y-auto p-1">
                                    <ComboboxEmpty class="px-3 py-2 text-center text-xs text-fb-muted">
                                        {{ preview.searching.value ? 'Searching subjects…' : 'No matching personas or users.' }}
                                    </ComboboxEmpty>

                                    <ComboboxGroup v-if="personaOptions.length > 0">
                                        <ComboboxLabel class="px-2 py-1 text-[10px] font-semibold uppercase tracking-wide text-fb-muted">
                                            Personas
                                        </ComboboxLabel>
                                        <ComboboxItem
                                            v-for="opt in personaOptions"
                                            :key="opt.encodedValue"
                                            :value="opt.encodedValue"
                                            :text-value="opt.label"
                                            class="fb-touch-target relative flex cursor-pointer items-center gap-2 rounded-[var(--radius-fb-input)] py-1.5 ps-2.5 pe-7 text-xs outline-none select-none data-[highlighted]:bg-fb-surface-muted data-[state=checked]:text-fb-primary"
                                        >
                                            <div class="min-w-0 flex-1">
                                                <p class="truncate font-medium">{{ opt.label }}</p>
                                                <p v-if="opt.description" class="truncate text-[10px] text-fb-muted">
                                                    {{ opt.description }}
                                                </p>
                                            </div>
                                            <ComboboxItemIndicator aria-hidden="true" class="absolute end-2 text-fb-primary">
                                                <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                    <path d="M20 6 9 17l-5-5" stroke-linecap="round" stroke-linejoin="round" />
                                                </svg>
                                            </ComboboxItemIndicator>
                                        </ComboboxItem>
                                    </ComboboxGroup>

                                    <ComboboxGroup v-if="subjectOptions.length > 0">
                                        <ComboboxLabel class="px-2 py-1 text-[10px] font-semibold uppercase tracking-wide text-fb-muted">
                                            Users
                                        </ComboboxLabel>
                                        <ComboboxItem
                                            v-for="opt in subjectOptions"
                                            :key="opt.encodedValue"
                                            :value="opt.encodedValue"
                                            :text-value="opt.label"
                                            class="fb-touch-target relative flex cursor-pointer items-center gap-2 rounded-[var(--radius-fb-input)] py-1.5 ps-2.5 pe-7 text-xs outline-none select-none data-[highlighted]:bg-fb-surface-muted data-[state=checked]:text-fb-primary"
                                        >
                                            <div class="min-w-0 flex-1">
                                                <p class="truncate font-medium">{{ opt.label }}</p>
                                                <p v-if="opt.description" class="truncate text-[10px] text-fb-muted">
                                                    {{ opt.description }}
                                                </p>
                                            </div>
                                            <ComboboxItemIndicator aria-hidden="true" class="absolute end-2 text-fb-primary">
                                                <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                    <path d="M20 6 9 17l-5-5" stroke-linecap="round" stroke-linejoin="round" />
                                                </svg>
                                            </ComboboxItemIndicator>
                                        </ComboboxItem>
                                    </ComboboxGroup>
                                </ComboboxViewport>
                            </ComboboxContent>
                        </ComboboxPortal>
                    </ComboboxRoot>
                </div>

                <button
                    type="button"
                    data-form-action="preview-start"
                    :disabled="!selectedOption || preview.loading.value"
                    :aria-busy="preview.loading.value ? 'true' : undefined"
                    :class="
                        cn(
                            'fb-touch-target inline-flex items-center rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium motion-safe:transition-opacity focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                            ACTION_VARIANT_CLASSES.primary,
                        )
                    "
                    @click="handleStartPreview"
                >
                    {{ preview.loading.value ? 'Loading…' : 'Preview' }}
                </button>
            </div>
        </div>

        <!-- Empty state -->
        <p
            v-if="personaOptions.length === 0 && !canSearchRealUsers"
            class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/40 px-3 py-4 text-center text-xs text-fb-muted"
        >
            No preview personas or subject search endpoints are configured for this form.
        </p>

        <!-- Error state -->
        <p
            v-if="preview.error.value"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/50 bg-fb-danger/10 px-3 py-2 text-xs text-fb-danger"
        >
            {{ preview.error.value }}
        </p>

        <!-- Diff summary -->
        <div v-if="preview.diff.value" class="space-y-2.5" data-slot="preview-diff">
            <p v-if="!hasAnyDiff" class="py-3 text-center text-xs text-fb-muted">
                No visibility, read-only, or feature-flag differences for this subject.
            </p>

            <section v-if="preview.diff.value.hiddenForSubject.length > 0" class="space-y-1">
                <h3 class="text-[11px] font-semibold uppercase tracking-wide text-fb-muted">
                    Hidden for subject ({{ preview.diff.value.hiddenForSubject.length }})
                </h3>
                <ul class="flex flex-wrap gap-1.5">
                    <li v-for="path in preview.diff.value.hiddenForSubject" :key="`hidden-${path}`">
                        <button
                            type="button"
                            class="fb-touch-target rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/10 px-2 py-0.5 font-mono text-[11px] text-fb-foreground hover:bg-fb-danger/20 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            @click="handleFocusField(path)"
                        >
                            {{ path }}
                        </button>
                    </li>
                </ul>
            </section>

            <section v-if="preview.diff.value.visibleOnlyForSubject.length > 0" class="space-y-1">
                <h3 class="text-[11px] font-semibold uppercase tracking-wide text-fb-muted">
                    Visible only for subject ({{ preview.diff.value.visibleOnlyForSubject.length }})
                </h3>
                <ul class="flex flex-wrap gap-1.5">
                    <li v-for="path in preview.diff.value.visibleOnlyForSubject" :key="`visible-${path}`">
                        <button
                            type="button"
                            class="fb-touch-target rounded-[var(--radius-fb-input)] border border-fb-success/40 bg-fb-success/10 px-2 py-0.5 font-mono text-[11px] text-fb-foreground hover:bg-fb-success/20 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            @click="handleFocusField(path)"
                        >
                            {{ path }}
                        </button>
                    </li>
                </ul>
            </section>

            <section v-if="preview.diff.value.readonlyForSubject.length > 0" class="space-y-1">
                <h3 class="text-[11px] font-semibold uppercase tracking-wide text-fb-muted">
                    Read-only for subject ({{ preview.diff.value.readonlyForSubject.length }})
                </h3>
                <ul class="flex flex-wrap gap-1.5">
                    <li v-for="path in preview.diff.value.readonlyForSubject" :key="`ro-${path}`">
                        <button
                            type="button"
                            class="fb-touch-target rounded-[var(--radius-fb-input)] border border-fb-warning/40 bg-fb-warning/10 px-2 py-0.5 font-mono text-[11px] text-fb-foreground hover:bg-fb-warning/20 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            @click="handleFocusField(path)"
                        >
                            {{ path }}
                        </button>
                    </li>
                </ul>
            </section>

            <section v-if="featureDiffEntries.length > 0" class="space-y-1">
                <h3 class="text-[11px] font-semibold uppercase tracking-wide text-fb-muted">
                    Feature flag differences
                </h3>
                <div class="overflow-x-auto rounded-[var(--radius-fb-input)] border border-fb-border-subtle">
                    <table class="w-full border-collapse text-start text-[11px]">
                        <thead class="bg-fb-surface-muted text-fb-muted">
                            <tr>
                                <th scope="col" class="px-2 py-1 text-start font-semibold">Flag</th>
                                <th scope="col" class="px-2 py-1 text-start font-semibold">Viewer</th>
                                <th scope="col" class="px-2 py-1 text-start font-semibold">Subject</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-fb-border-subtle">
                            <tr v-for="entry in featureDiffEntries" :key="entry.key">
                                <td class="px-2 py-1 font-mono font-medium">{{ entry.key }}</td>
                                <td class="px-2 py-1 font-mono text-fb-muted">{{ entry.viewer }}</td>
                                <td class="px-2 py-1 font-mono text-fb-foreground">{{ entry.subject }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <ul v-if="(preview.diff.value.notes?.length ?? 0) > 0" class="space-y-1 text-[11px] text-fb-muted">
                <li
                    v-for="(note, idx) in preview.diff.value.notes"
                    :key="`note-${idx}`"
                    class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/40 px-2.5 py-1.5"
                >
                    {{ note }}
                </li>
            </ul>
        </div>
    </div>
</template>

<script lang="ts">
import { defineAsyncComponent } from 'vue';

const AsyncFormAccessGate = defineAsyncComponent(
    () => import('./FormAccessGate.vue'),
);
</script>

<script setup lang="ts">
import {
    computed,
    onMounted,
    shallowRef,
    useTemplateRef,
    watch,
    type Component,
} from 'vue';
import {
    provideFormBuilderPlugin,
    provideHeadingLevel,
    useFormBuilderRegistry,
} from '../../composables/context';
import { useBotDetection } from '../../composables/useBotDetection';
import { cn } from '../../engine/cn';
import { isPlainObject } from '../../engine/path';
import { DENSITY_CLASSES, THEME_PRESET_CLASSES } from '../../engine/theme';
import { DATA_SLOT, DEFAULT_BASE_HEADING_LEVEL } from '../../registry/constants';
import type {
    ActionSchema,
    Density,
    FormBuilderEvents,
    FormBuilderRuntime,
    FormSchema,
    FormSubmitMode,
    ThemeConfig,
    ThemePreset,
} from '../../types';
import { createMergedRegistry } from './FormProvider.vue';
import FormRendererBody from './FormRendererBody.vue';

const props = withDefaults(
    defineProps<{
        schema: FormSchema;
        components?: Record<string, Component>;
        fields?: Record<string, Component>;
        display?: Record<string, Component>;
        layouts?: Record<string, Component>;
        actions?: Record<string, Component>;
        theme?: Partial<ThemeConfig>;
        baseHeadingLevel?: number;
        open?: boolean;
        title?: string;
        description?: string;
        referenceUpdatedAt?: string | null;
        recordIds?: (string | number)[];
        submitMode?: FormSubmitMode;
    }>(),
    {
        components: undefined,
        fields: undefined,
        display: undefined,
        layouts: undefined,
        actions: undefined,
        theme: undefined,
        baseHeadingLevel: DEFAULT_BASE_HEADING_LEVEL,
        open: undefined,
        title: undefined,
        description: undefined,
        referenceUpdatedAt: null,
        recordIds: () => [],
        submitMode: undefined,
    },
);

const emit = defineEmits<
    FormBuilderEvents & {
        'update:open': [value: boolean];
        close: [];
    }
>();

const parentRegistry = useFormBuilderRegistry();
const mergedRegistry = createMergedRegistry(parentRegistry, {
    components: props.components,
    fields: props.fields,
    display: props.display,
    layouts: props.layouts,
    actions: props.actions,
    theme: props.theme,
});

provideFormBuilderPlugin({ registry: mergedRegistry });
provideHeadingLevel(
    () => props.baseHeadingLevel ?? props.theme?.baseHeadingLevel ?? DEFAULT_BASE_HEADING_LEVEL,
);

const unlockedSchema = shallowRef<FormSchema | null>(null);
const unlockVersion = shallowRef(0);

watch(
    () =>
        [
            props.schema.id,
            props.schema.version,
            props.schema.access?.state ?? null,
            props.schema.access?.reason ?? null,
        ] as const,
    () => {
        unlockedSchema.value = null;
    },
);

const activeSchema = computed<FormSchema>(() => unlockedSchema.value ?? props.schema);

const lockedAccess = computed(() =>
    activeSchema.value.access &&
    (activeSchema.value.access.state === 'locked' ||
        activeSchema.value.access.state === 'denied')
        ? activeSchema.value.access
        : null,
);

const lockedBot = useBotDetection(() => (lockedAccess.value ? activeSchema.value : null), {
    onStatusChange: (payload) => {
        emit('bot-status', payload);
    },
    onChallenge: (payload) => {
        emit('bot-challenge', payload);
    },
    onBlocked: (payload) => {
        emit('bot-blocked', payload);
    },
});

function maybeEagerLoadLockedBot(): void {
    if (
        lockedAccess.value &&
        lockedBot.enabled.value &&
        activeSchema.value.botDetection?.load === 'eager'
    ) {
        void lockedBot.load();
    }
}

onMounted(maybeEagerLoadLockedBot);
watch(
    () =>
        [
            Boolean(lockedAccess.value),
            lockedBot.enabled.value,
            activeSchema.value.botDetection?.load ?? null,
        ] as const,
    maybeEagerLoadLockedBot,
);

const effectivePreset = computed<ThemePreset>(
    () => props.theme?.preset ?? activeSchema.value.ui.theme ?? 'default',
);

const effectiveDensity = computed<Density>(
    () => props.theme?.density ?? activeSchema.value.ui.density ?? 'comfortable',
);

const rootClasses = computed<string>(() =>
    cn(
        THEME_PRESET_CLASSES[effectivePreset.value].root,
        DENSITY_CLASSES[effectiveDensity.value].textSize,
        DENSITY_CLASSES[effectiveDensity.value].formGap,
        'print:bg-white print:text-black',
    ),
);

const unlockKey = computed<string>(() => `${activeSchema.value.id}:${unlockVersion.value}`);

function isUnlockedFormSchema(raw: unknown): raw is FormSchema {
    return (
        isPlainObject(raw) &&
        typeof raw.id === 'string' &&
        Array.isArray(raw.schema) &&
        isPlainObject(raw.ui) &&
        isPlainObject(raw.actions)
    );
}

function handleSchemaUnlocked(nextSchema: Record<string, unknown>, csrfToken?: string): void {
    if (csrfToken && typeof document !== 'undefined') {
        const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
        if (meta) {
            meta.content = csrfToken;
        }
    }
    if (isUnlockedFormSchema(nextSchema)) {
        unlockedSchema.value = nextSchema;
        unlockVersion.value += 1;
    }
}

const bodyRef = useTemplateRef<{
    runtime: FormBuilderRuntime;
    submit: FormBuilderRuntime['submit'];
    reset: FormBuilderRuntime['reset'];
    saveDraft: FormBuilderRuntime['saveDraft'];
}>('bodyRef');

defineExpose({
    // Preserve pre-4C FormBuilderRuntime typing for unlocked callers without throwing while locked.
    get runtime(): FormBuilderRuntime {
        return bodyRef.value?.runtime as FormBuilderRuntime;
    },
    submit: (action?: ActionSchema | null) =>
        bodyRef.value?.submit(action) ?? Promise.resolve(),
    reset: (preserveFields?: string[]) => bodyRef.value?.reset(preserveFields),
    saveDraft: (label?: string) =>
        bodyRef.value?.saveDraft(label) ?? Promise.resolve(null),
});
</script>

<template>
    <div
        v-if="lockedAccess"
        :data-form-id="activeSchema.id"
        data-form-state="idle"
        :data-slot="DATA_SLOT.formRoot"
        :data-theme="effectivePreset"
        :data-density="effectiveDensity"
        :class="rootClasses"
    >
        <AsyncFormAccessGate
            :access="lockedAccess"
            :context-token="activeSchema.contextToken"
            :bot="lockedBot.enabled.value ? lockedBot : null"
            :on-schema-unlocked="handleSchemaUnlocked"
        />
    </div>

    <FormRendererBody
        v-else
        :key="unlockKey"
        ref="bodyRef"
        :schema="activeSchema"
        :components="props.components"
        :fields="props.fields"
        :display="props.display"
        :layouts="props.layouts"
        :actions="props.actions"
        :theme="props.theme"
        :base-heading-level="props.baseHeadingLevel"
        :open="props.open"
        :title="props.title"
        :description="props.description"
        :reference-updated-at="props.referenceUpdatedAt"
        :record-ids="props.recordIds"
        :submit-mode="props.submitMode"
        @update:open="emit('update:open', $event)"
        @close="emit('close')"
        @field-change="emit('field-change', $event)"
        @step-change="emit('step-change', $event)"
        @step-early-end="emit('step-early-end', $event)"
        @validation-failed="emit('validation-failed', $event)"
        @warnings-received="emit('warnings-received', $event)"
        @error-action="emit('error-action', $event)"
        @draft-saved="emit('draft-saved', $event)"
        @autosave-status="emit('autosave-status', $event)"
        @remote-loaded="emit('remote-loaded', $event)"
        @submit-success="emit('submit-success', $event)"
        @lookup-completed="emit('lookup-completed', $event)"
        @option-created="emit('option-created', $event)"
        @submit-error="emit('submit-error', $event)"
        @shortcut-triggered="emit('shortcut-triggered', $event)"
        @cross-tab-update="emit('cross-tab-update', $event)"
        @receipt-shown="emit('receipt-shown', $event)"
        @review-comment="emit('review-comment', $event)"
        @review-status="emit('review-status', $event)"
        @field-revealed="emit('field-revealed', $event)"
        @field-remasked="emit('field-remasked', $event)"
        @bot-status="emit('bot-status', $event)"
        @bot-challenge="emit('bot-challenge', $event)"
        @bot-blocked="emit('bot-blocked', $event)"
        @session-expired="emit('session-expired', $event)"
        @engine-mismatch="emit('engine-mismatch', $event)"
        @resume-link-sent="emit('resume-link-sent', $event)"
        @resume-superseded="emit('resume-superseded', $event)"
        @payment-status="emit('payment-status', $event)"
        @capture-state="emit('capture-state', $event)"
        @capture-error="emit('capture-error', $event)"
        @annotation-saved="emit('annotation-saved', $event)"
        @upload-status="emit('upload-status', $event)"
        @exclusive-cleared="emit('exclusive-cleared', $event)"
        @capacity-updated="emit('capacity-updated', $event)"
        @capacity-hold-changed="emit('capacity-hold-changed', $event)"
        @quiz-answer-checked="emit('quiz-answer-checked', $event)"
        @quiz-graded="emit('quiz-graded', $event)"
        @timer-started="emit('timer-started', $event)"
        @timer-warning="emit('timer-warning', $event)"
        @timer-extended="emit('timer-extended', $event)"
        @timer-paused="emit('timer-paused', $event)"
        @timer-resumed="emit('timer-resumed', $event)"
        @timer-expired="emit('timer-expired', $event)"
    >
        <template v-for="(_, slotName) in $slots" #[slotName]="slotProps">
            <slot :name="slotName" v-bind="slotProps ?? {}" />
        </template>
    </FormRendererBody>
</template>

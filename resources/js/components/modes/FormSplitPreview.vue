<script setup lang="ts">
import { computed } from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import { SPLIT_PREVIEW_RATIO_CLASSES } from '../../engine/theme';
import { DATA_SLOT } from '../../registry/constants';
import type {
    FormBuilderRuntime,
    FormSchema,
    FormState,
    SplitPreviewPosition,
    SplitPreviewRatio,
} from '../../types';
import FormView from '../core/FormView.vue';

const props = withDefaults(
    defineProps<{
        ratio?: SplitPreviewRatio;
        previewPosition?: SplitPreviewPosition;
        sticky?: boolean;
        previewLabel?: string;
    }>(),
    {
        ratio: undefined,
        previewPosition: undefined,
        sticky: undefined,
        previewLabel: 'Live preview',
    },
);

defineSlots<{
    default?: () => unknown;
    preview?: (scope: {
        state: FormState;
        values: Record<string, unknown>;
        form: FormBuilderRuntime | null;
        schema: FormSchema | null;
        isDirty: boolean;
        errors: Record<string, string[]>;
    }) => unknown;
}>();

const runtime = useOptionalFormRuntime();

const effectiveRatio = computed<SplitPreviewRatio>(
    () => props.ratio ?? runtime?.schema.value.ui.splitPreview?.ratio ?? '50/50',
);

const effectivePosition = computed<SplitPreviewPosition>(
    () =>
        props.previewPosition ??
        runtime?.schema.value.ui.splitPreview?.previewPosition ??
        'right',
);

const effectiveSticky = computed<boolean>(
    () => props.sticky ?? runtime?.schema.value.ui.splitPreview?.sticky ?? true,
);

const ratioClasses = computed(
    () =>
        SPLIT_PREVIEW_RATIO_CLASSES[effectiveRatio.value] ??
        SPLIT_PREVIEW_RATIO_CLASSES['50/50'],
);

const formPaneClasses = computed<string>(() =>
    cn(
        'min-w-0',
        ratioClasses.value.form,
        effectivePosition.value === 'left' ? 'lg:order-2' : 'lg:order-1',
    ),
);

const previewPaneClasses = computed<string>(() =>
    cn(
        'min-w-0',
        ratioClasses.value.preview,
        effectivePosition.value === 'left' ? 'lg:order-1' : 'lg:order-2',
        effectiveSticky.value ? 'lg:sticky lg:top-6' : '',
    ),
);

const previewSlotScope = computed(() => {
    const state: FormState = runtime ? runtime.formState.value : 'idle';
    return {
        state,
        values: runtime?.values ?? {},
        form: runtime,
        schema: runtime?.schema.value ?? null,
        isDirty: runtime?.isDirty.value ?? false,
        errors: runtime?.errors.value ?? {},
    };
});
</script>

<template>
    <div
        :data-slot="DATA_SLOT.splitPreview"
        :data-ratio="effectiveRatio"
        :data-preview-position="effectivePosition"
        class="grid grid-cols-1 gap-6 lg:grid-cols-12 lg:items-start"
    >
        <div :class="formPaneClasses">
            <slot />
        </div>

        <aside
            :aria-label="props.previewLabel"
            :class="previewPaneClasses"
        >
            <slot name="preview" v-bind="previewSlotScope">
                <FormView />
            </slot>
        </aside>
    </div>
</template>
